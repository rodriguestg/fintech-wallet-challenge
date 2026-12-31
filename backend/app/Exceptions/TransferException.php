<?php

namespace App\Exceptions;

use DomainException;

/**
 * Regra de negócio que impede uma transferência.
 *
 * A mensagem é escrita para o usuário final e pode ser devolvida pela API.
 */
abstract class TransferException extends DomainException
{
}
