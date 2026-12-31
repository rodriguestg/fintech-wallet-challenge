<?php

namespace App\Exceptions;

class WalletNotFoundException extends TransferException
{
    protected $message = 'Carteira do remetente ou do destinatário não encontrada.';
}
