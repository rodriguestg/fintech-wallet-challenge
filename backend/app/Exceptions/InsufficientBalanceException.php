<?php

namespace App\Exceptions;

class InsufficientBalanceException extends TransferException
{
    protected $message = 'Saldo insuficiente para realizar a transferência.';
}
