<?php

namespace App\Services;

use App\Exceptions\InsufficientBalanceException;
use App\Exceptions\InvalidTransferAmountException;
use App\Exceptions\SelfTransferException;
use App\Exceptions\WalletNotFoundException;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Support\Facades\DB;

class TransferService
{
    private const MAX_ATTEMPTS = 3;

    /**
     * @param  string  $amount  Valor decimal positivo com até duas casas. String, e não float,
     *                          para que nenhum centavo dependa de arredondamento binário.
     *
     * @throws \App\Exceptions\TransferException
     */
    public function transferUser(User $sender, User $recipient, string $amount): array
    {
        if ($sender->is($recipient)) {
            throw new SelfTransferException();
        }

        if (! preg_match('/^\d+(\.\d{1,2})?$/D', $amount) || bccomp($amount, '0', 2) <= 0) {
            throw new InvalidTransferAmountException();
        }

        $senderWalletId = $this->walletIdOf($sender);
        $recipientWalletId = $this->walletIdOf($recipient);

        // Em deadlock, o MySQL desfaz a transação inteira e o Laravel executa a closure de
        // novo. É seguro repetir porque os saldos são relidos a cada tentativa.
        return DB::transaction(function () use ($sender, $recipient, $senderWalletId, $recipientWalletId, $amount) {
            $wallets = $this->lockWallets($senderWalletId, $recipientWalletId);
            $senderWallet = $wallets[$senderWalletId];
            $recipientWallet = $wallets[$recipientWalletId];

            // Só aqui o saldo é confiável: ninguém mais pode alterá-lo até o commit.
            if (bccomp($senderWallet->balance, $amount, 2) < 0) {
                throw new InsufficientBalanceException();
            }

            $senderWallet->update(['balance' => bcsub($senderWallet->balance, $amount, 2)]);
            $recipientWallet->update(['balance' => bcadd($recipientWallet->balance, $amount, 2)]);

            $this->recordEntry($sender, $sender, $recipient, $amount, 'sent');
            $this->recordEntry($recipient, $sender, $recipient, $amount, 'received');

            return [
                'success' => true,
                'message' => sprintf(
                    'Transferência de R$ %s realizada com sucesso.',
                    str_replace('.', ',', bcadd($amount, '0', 2))
                ),
                'sender_balance' => $senderWallet->balance,
            ];
        }, self::MAX_ATTEMPTS);
    }

    private function walletIdOf(User $user): int
    {
        return Wallet::where('user_id', $user->id)->value('id')
            ?? throw new WalletNotFoundException();
    }

    /**
     * Trava as carteiras sempre em ordem crescente de id. Assim, A→B e B→A disputam primeiro
     * a mesma linha, e uma espera a outra em vez de cada uma segurar o que a outra precisa.
     *
     * Uma consulta por carteira é intencional: em um único SELECT, a ordem dos locks segue o
     * índice que o MySQL escolher percorrer, e não o ORDER BY.
     *
     * @return array<int, Wallet> carteiras indexadas por id
     */
    private function lockWallets(int ...$ids): array
    {
        sort($ids);

        $wallets = [];

        foreach ($ids as $id) {
            $wallets[$id] = Wallet::whereKey($id)->lockForUpdate()->first()
                ?? throw new WalletNotFoundException();
        }

        return $wallets;
    }

    private function recordEntry(User $owner, User $sender, User $recipient, string $amount, string $type): void
    {
        Transaction::create([
            'user_id' => $owner->id,
            'sender_id' => $sender->id,
            'recipient_id' => $recipient->id,
            'amount' => $amount,
            'type' => $type,
        ]);
    }
}
