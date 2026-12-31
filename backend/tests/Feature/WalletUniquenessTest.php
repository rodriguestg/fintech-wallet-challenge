<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Wallet;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * DatabaseMigrations porque DDL no MySQL confirma a transação do RefreshDatabase.
 */
class WalletUniquenessTest extends TestCase
{
    use DatabaseMigrations;

    private const MIGRATION = 'database/migrations/2026_12_31_000000_add_unique_user_id_to_wallets_table.php';

    public function test_user_cannot_have_two_wallets(): void
    {
        $user = User::factory()->create();
        Wallet::create(['user_id' => $user->id, 'balance' => 10]);

        $this->expectException(UniqueConstraintViolationException::class);

        Wallet::create(['user_id' => $user->id, 'balance' => 20]);
    }

    public function test_migration_aborts_and_preserves_data_when_there_are_duplicates(): void
    {
        $this->artisan('migrate:rollback', ['--path' => self::MIGRATION])->assertSuccessful();

        $user = User::factory()->create();
        Wallet::create(['user_id' => $user->id, 'balance' => 10]);
        Wallet::create(['user_id' => $user->id, 'balance' => 20]);

        try {
            $this->artisan('migrate')->run();
            $this->fail('A migration deveria ter abortado.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString("user_id: {$user->id}", $e->getMessage());
        }

        $this->assertSame(['10.00', '20.00'], Wallet::orderBy('id')->pluck('balance')->all());

        // Resolvida a duplicata, a mesma migration conclui.
        Wallet::orderByDesc('id')->first()->delete();
        $this->artisan('migrate')->assertSuccessful();
        $this->assertTrue($this->hasUniqueIndex());
    }

    public function test_migration_can_be_rolled_back_repeatedly(): void
    {
        $this->artisan('migrate:rollback', ['--path' => self::MIGRATION])->assertSuccessful();
        $original = $this->walletsSchema();
        $this->assertFalse($this->hasUniqueIndex());

        $this->artisan('migrate')->assertSuccessful();
        $this->assertTrue($this->hasUniqueIndex());

        $this->artisan('migrate:rollback', ['--path' => self::MIGRATION])->assertSuccessful();
        $this->assertSame($original, $this->walletsSchema());
    }

    private function walletsSchema(): string
    {
        return Schema::getConnection()->selectOne('SHOW CREATE TABLE wallets')->{'Create Table'};
    }

    private function hasUniqueIndex(): bool
    {
        return collect(Schema::getConnection()->select('SHOW INDEX FROM wallets'))
            ->contains(fn ($index) => $index->Column_name === 'user_id' && (int) $index->Non_unique === 0);
    }
}
