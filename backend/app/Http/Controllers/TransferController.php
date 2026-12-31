<?php

namespace App\Http\Controllers;

use App\Exceptions\TransferException;
use App\Http\Requests\TransferRequest;
use App\Services\TransferService;
use App\Models\User;
use Throwable;

class TransferController extends Controller
{
    private TransferService $transferService;

    public function __construct(TransferService $transferService)
    {
        $this->transferService = $transferService;
        $this->middleware('auth:sanctum');
    }

    public function store(TransferRequest $request)
    {
        $sender = auth()->user();
        $recipient = User::where('email', $request->recipient_email)->firstOrFail();

        try {
            $result = $this->transferService->transferUser(
                $sender,
                $recipient,
                (string) $request->validated('amount')
            );

            return response()->json($result, 200);
        } catch (TransferException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        } catch (Throwable $e) {
            // O detalhe fica no log. A resposta é genérica mesmo com APP_DEBUG=true.
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Não foi possível concluir a transferência. Tente novamente mais tarde.',
            ], 500);
        }
    }
}
