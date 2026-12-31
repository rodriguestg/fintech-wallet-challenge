<?php

namespace App\Exceptions;

class InvalidTransferAmountException extends TransferException
{
    protected $message = 'O valor da transferência é inválido.';
}
