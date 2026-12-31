<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $duplicated = DB::table('wallets')
            ->groupBy('user_id')
            ->havingRaw('COUNT(*) > 1')
            ->orderBy('user_id')
            ->pluck('user_id');

        // Decidir qual saldo vale é uma decisão de negócio: a migration não soma nem apaga carteiras.
        if ($duplicated->isNotEmpty()) {
            throw new RuntimeException(
                'Há usuários com mais de uma carteira (user_id: '.$duplicated->implode(', ').'). '
                .'Nada foi alterado. Resolva as duplicatas e execute a migration novamente.'
            );
        }

        Schema::table('wallets', function (Blueprint $table) {
            $table->unique('user_id');
        });
    }

    public function down(): void
    {
        // A chave estrangeira precisa de um índice em user_id, e o único passou a cumprir esse papel:
        // o MySQL recusa removê-lo enquanto ela existir. Recriá-la restaura o esquema original.
        Schema::table('wallets', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
            $table->dropUnique(['user_id']);
            $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
        });
    }
};
