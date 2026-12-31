<?php

namespace Tests\Support;

use Illuminate\Contracts\Foundation\Application;
use RuntimeException;

/**
 * Última barreira contra rodar testes destrutivos no banco errado.
 *
 * Confere a configuração já resolvida pelo Laravel (inclusive DATABASE_URL e
 * config em cache), e não apenas o que o phpunit.xml pretendia definir.
 */
final class TestDatabaseGuard
{
    public static function ensureSafe(Application $app): void
    {
        $database = $app->make('db')->connection()->getDatabaseName();

        if (! $app->environment('testing') || ! str_ends_with((string) $database, '_test')) {
            throw new RuntimeException(sprintf(
                'Testes abortados: ambiente "%s", banco "%s". Só é permitido APP_ENV=testing com banco terminado em "_test".',
                $app->environment(),
                $database
            ));
        }
    }
}
