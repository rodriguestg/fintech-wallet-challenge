<?php

namespace App\Exceptions;

class SelfTransferException extends TransferException
{
    protected $message = 'Não é possível transferir para si mesmo.';
}
