<?php

/**
 * Executa um POST /api/transfers em um processo PHP próprio, com conexão própria,
 * passando por rotas, autenticação e validação reais.
 *
 * Uso: php transfer_worker.php <token> <email do destinatário> <valor>
 * Saída: {"status": 200, "body": {...}}
 */

use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Tests\Support\TestDatabaseGuard;

require __DIR__.'/../../vendor/autoload.php';

[, $token, $recipientEmail, $amount] = $argv;

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();

TestDatabaseGuard::ensureSafe($app);

$request = Request::create('/api/transfers', 'POST', server: [
    'HTTP_ACCEPT' => 'application/json',
    'HTTP_AUTHORIZATION' => "Bearer {$token}",
    'CONTENT_TYPE' => 'application/json',
], content: json_encode(['recipient_email' => $recipientEmail, 'amount' => $amount]));

$response = $app->make(HttpKernel::class)->handle($request);

echo json_encode([
    'status' => $response->getStatusCode(),
    'body' => json_decode($response->getContent(), true),
]);
