<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class TransferTest extends TestCase
{
    /**
     * A basic feature test example.
     */
    use RefreshDatabase;
    
    public function test_user_can_transfer_money_to_another_user()
    {
        $sender = User::factory()->create();
        $recipient = User::factory()->create();

        Wallet::create(['user_id' => $sender->id, 'balance' => 1000]);
        Wallet::create(['user_id' => $recipient->id, 'balance' => 0]);

        $response = $this->actingAs($sender)->postJson('/api/transfers', [
            'recipient_email' => $recipient->email,
            'amount' => 100,
        ]);

        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
        $this->assertEquals(900, $sender->wallet->fresh()->balance);
        $this->assertEquals(100, $recipient->wallet->fresh()->balance);
    }

    public function test_transfer_fails_insufficient_balance()
    {
        $sender = User::factory()->create();
        $recipient = User::factory()->create();

        Wallet::create(['user_id' => $sender->id, 'balance' => 50]);
        Wallet::create(['user_id' => $recipient->id, 'balance' => 0]);

        $response = $this->actingAs($sender)->postJson('/api/transfers', [
            'recipient_email' => $recipient->email,
            'amount' => 100,
        ]);

        $response->assertStatus(422);
        $response->assertJson([
            'success' => false,
            'message' => 'Saldo insuficiente para realizar a transferência.',
        ]);
        $this->assertEquals(50, $sender->wallet->fresh()->balance);
        $this->assertEquals(0, $recipient->wallet->fresh()->balance);
    }

    public function test_user_not_authenticated_transfer(){
        $response = $this->postJson('/api/transfers', [
            'recipient_email' => 'recipient@example.com',
            'amount' => 100,
        ]);

        $response->assertStatus(401);
    }

    public function test_user_cannot_transfer_to_self(): void
    {
        $user = $this->userWithBalance('100.00');

        $this->transfer($user, $user, '10.00')
            ->assertStatus(422)
            ->assertExactJson([
                'success' => false,
                'message' => 'Não é possível transferir para si mesmo.',
            ]);

        $this->assertSame('100.00', $user->wallet()->first()->balance);
        $this->assertSame(0, Transaction::count());
    }

    /**
     * @dataProvider invalidAmounts
     */
    public function test_invalid_amount_is_rejected(mixed $amount): void
    {
        $sender = $this->userWithBalance('9999999999999.99');
        $recipient = $this->userWithBalance('0.00');

        $this->transfer($sender, $recipient, $amount)
            ->assertStatus(422)
            ->assertJsonValidationErrors('amount');

        $this->assertSame('9999999999999.99', $sender->wallet()->first()->balance);
        $this->assertSame(0, Transaction::count());
    }

    public static function invalidAmounts(): array
    {
        return [
            'três casas, texto' => ['10.001'],
            'três casas, número' => [10.001],
            // Convertido com (string), viraria 123456789012.35 e seria aceito.
            'três casas, número grande' => [123456789012.345],
            'acima da coluna' => ['10000000000000.00'],
            'zero' => [0],
            'negativo' => ['-5.00'],
            'notação científica' => ['1e2'],
            'lista' => [[10]],
        ];
    }

    /**
     * @dataProvider validAmounts
     */
    public function test_cents_are_exact(string $balance, mixed $amount, string $senderBalance, string $recipientBalance): void
    {
        $sender = $this->userWithBalance($balance);
        $recipient = $this->userWithBalance('0.00');

        $this->transfer($sender, $recipient, $amount)
            ->assertOk()
            ->assertJsonPath('sender_balance', $senderBalance);

        $this->assertSame($senderBalance, $sender->wallet()->first()->balance);
        $this->assertSame($recipientBalance, $recipient->wallet()->first()->balance);
    }

    public static function validAmounts(): array
    {
        return [
            'número, como o frontend envia' => ['0.30', 0.1, '0.20', '0.10'],
            'texto' => ['100.00', '99.99', '0.01', '99.99'],
            'teto da coluna, número' => ['9999999999999.99', 9999999999999.99, '0.00', '9999999999999.99'],
        ];
    }

    public function test_response_does_not_expose_recipient_balance(): void
    {
        $sender = $this->userWithBalance('100.00');
        $recipient = $this->userWithBalance('777.77');

        // assertExactJson: qualquer campo novo na resposta também quebra este teste.
        $this->transfer($sender, $recipient, '10.00')
            ->assertOk()
            ->assertExactJson([
                'success' => true,
                'message' => 'Transferência de R$ 10,00 realizada com sucesso.',
                'sender_balance' => '90.00',
            ]);
    }

    public function test_missing_wallet_is_reported_explicitly(): void
    {
        $sender = $this->userWithBalance('100.00');
        $recipient = User::factory()->create();

        $this->transfer($sender, $recipient, '10.00')
            ->assertStatus(422)
            ->assertExactJson([
                'success' => false,
                'message' => 'Carteira do remetente ou do destinatário não encontrada.',
            ]);

        $this->assertSame('100.00', $sender->wallet()->first()->balance);
    }

    public function test_unexpected_failure_midway_rolls_back_everything_and_hides_details(): void
    {
        config(['app.debug' => true]);
        Log::spy();

        $sender = $this->userWithBalance('100.00');
        $recipient = $this->userWithBalance('0.00');

        // Falha no último passo: os dois saldos e o primeiro lançamento já foram gravados.
        Transaction::creating(function (Transaction $entry) {
            if ($entry->type === 'received') {
                throw new RuntimeException('detalhe interno');
            }
        });

        $this->transfer($sender, $recipient, '10.00')
            ->assertStatus(500)
            ->assertExactJson([
                'success' => false,
                'message' => 'Não foi possível concluir a transferência. Tente novamente mais tarde.',
            ]);

        $this->assertSame('100.00', $sender->wallet()->first()->balance);
        $this->assertSame('0.00', $recipient->wallet()->first()->balance);
        $this->assertSame(0, Transaction::count());
        Log::shouldHaveReceived('error')->withArgs(fn ($message) => $message === 'detalhe interno')->once();
    }

    private function userWithBalance(string $balance): User
    {
        $user = User::factory()->create();
        Wallet::create(['user_id' => $user->id, 'balance' => $balance]);

        return $user;
    }

    private function transfer(User $sender, User $recipient, mixed $amount)
    {
        return $this->actingAs($sender)->postJson('/api/transfers', [
            'recipient_email' => $recipient->email,
            'amount' => $amount,
        ]);
    }
}
