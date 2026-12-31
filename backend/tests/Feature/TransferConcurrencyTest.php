<?php

namespace Tests\Feature;

use App\Models\Transaction;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use PDOException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Concorrência real: dois processos PHP, cada um com sua conexão MySQL.
 *
 * Não usa RefreshDatabase porque ele mantém tudo em uma transação aberta: os
 * outros processos não enxergariam os dados, e o problema ficaria escondido.
 * DatabaseMigrations confirma os dados e recria o banco a cada teste.
 */
class TransferConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    protected function tearDown(): void
    {
        // Se o teste falhar segurando o lock, solta antes do rollback das migrations.
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        parent::tearDown();
    }

    public function test_simultaneous_transfers_cannot_spend_the_same_balance_twice(): void
    {
        $sender = $this->userWithBalance('100.00');
        $recipient = $this->userWithBalance('0.00');

        $responses = $this->transferSimultaneously([
            [$sender, $recipient, '100.00'],
            [$sender, $recipient, '100.00'],
        ]);

        $this->assertSame([
            'statuses' => [200, 422],
            'sender' => '0.00',
            'recipient' => '100.00',
            'total' => '100.00',
            'ledger_entries' => 2,
        ], $this->outcome($responses, $sender, $recipient));
    }

    public function test_simultaneous_crossed_transfers_both_complete(): void
    {
        $alice = $this->userWithBalance('100.00');
        $bob = $this->userWithBalance('100.00');

        $responses = $this->transferSimultaneously([
            [$alice, $bob, '30.00'],
            [$bob, $alice, '50.00'],
        ]);

        $this->assertSame([
            'statuses' => [200, 200],
            'sender' => '120.00',
            'recipient' => '80.00',
            'total' => '200.00',
            'ledger_entries' => 4,
        ], $this->outcome($responses, $alice, $bob));
    }

    /**
     * A ordem fixa evita deadlock entre transferências, mas outra rotina ainda pode causar um.
     */
    public function test_transfer_is_retried_after_deadlock_without_being_duplicated(): void
    {
        $sender = $this->userWithBalance('100.00');
        $recipient = $this->userWithBalance('0.00');

        $attempts = 0;
        Transaction::creating(function (Transaction $entry) use (&$attempts) {
            if ($entry->type === 'received' && ++$attempts === 1) {
                throw new PDOException('SQLSTATE[40001]: Deadlock found when trying to get lock');
            }
        });

        $this->actingAs($sender)
            ->postJson('/api/transfers', ['recipient_email' => $recipient->email, 'amount' => '60.00'])
            ->assertOk();

        $this->assertSame(2, $attempts);
        $this->assertSame('40.00', $sender->wallet()->first()->balance);
        $this->assertSame('60.00', $recipient->wallet()->first()->balance);
        $this->assertSame(2, Transaction::count());
    }

    private function userWithBalance(string $balance): User
    {
        $user = User::factory()->create();
        Wallet::create(['user_id' => $user->id, 'balance' => $balance]);

        return $user;
    }

    /**
     * Segura o lock das carteiras até que todos os processos estejam comprovadamente
     * parados à espera dele, e só então libera. A disputa acontece em toda execução,
     * sem depender de sleep nem de sorte no agendamento.
     *
     * @param  array<int, array{User, User, string}>  $transfers
     * @return array<int, array{status: int, body: array<string, mixed>}>
     */
    private function transferSimultaneously(array $transfers): array
    {
        $processes = array_map(function (array $transfer) {
            [$sender, $recipient, $amount] = $transfer;

            return new Process(
                [
                    PHP_BINARY,
                    base_path('tests/Support/transfer_worker.php'),
                    $sender->createToken('test')->plainTextToken,
                    $recipient->email,
                    $amount,
                ],
                base_path(),
                $this->workerEnvironment(),
                timeout: 60
            );
        }, $transfers);

        DB::beginTransaction();
        Wallet::orderBy('id')->lockForUpdate()->get();

        foreach ($processes as $process) {
            $process->start();
        }

        $this->waitUntilBlocked($processes);
        DB::commit();

        return array_map(function (Process $process) {
            $process->wait();
            $result = json_decode($process->getOutput(), true);
            $this->assertIsArray($result, $process->getOutput().$process->getErrorOutput());

            return $result;
        }, $processes);
    }

    /**
     * @param  array<int, Process>  $processes
     */
    private function waitUntilBlocked(array $processes): void
    {
        $deadline = microtime(true) + 40;

        do {
            $blocked = DB::scalar(
                "SELECT COUNT(*) FROM information_schema.innodb_trx WHERE trx_state = 'LOCK WAIT'"
            );

            if ((int) $blocked === count($processes)) {
                return;
            }

            foreach ($processes as $process) {
                if (! $process->isRunning()) {
                    $this->fail('Um processo terminou sem disputar o lock: '.$process->getOutput().$process->getErrorOutput());
                }
            }

            // O MySQL só atualiza innodb_trx após 100 ms sem leituras: polling mais rápido
            // que isso devolveria para sempre a primeira resposta.
            usleep(200_000);
        } while (microtime(true) < $deadline);

        $this->fail("Só {$blocked} processo(s) chegaram a esperar pelo lock.");
    }

    /**
     * O processo filho não passa pelo phpunit.xml, então recebe explicitamente a
     * mesma configuração de banco já validada neste processo.
     *
     * @return array<string, string>
     */
    private function workerEnvironment(): array
    {
        $database = config('database.connections.mysql');

        return [
            'APP_ENV' => 'testing',
            'APP_KEY' => config('app.key'),
            'CACHE_DRIVER' => 'array',
            'SESSION_DRIVER' => 'array',
            'DATABASE_URL' => '',
            'DB_CONNECTION' => 'mysql',
            'DB_HOST' => $database['host'],
            'DB_PORT' => (string) $database['port'],
            'DB_DATABASE' => $database['database'],
            'DB_USERNAME' => $database['username'],
            'DB_PASSWORD' => $database['password'],
        ];
    }

    /**
     * @param  array<int, array{status: int, body: array<string, mixed>}>  $responses
     * @return array<string, mixed>
     */
    private function outcome(array $responses, User $first, User $second): array
    {
        return [
            'statuses' => collect($responses)->pluck('status')->sort()->values()->all(),
            'sender' => $first->wallet()->first()->balance,
            'recipient' => $second->wallet()->first()->balance,
            // SUM no banco: soma DECIMAL exata, sem passar por float.
            'total' => (string) DB::table('wallets')->sum('balance'),
            'ledger_entries' => Transaction::count(),
        ];
    }
}
