<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * O TI tem dois espaços no Ravanet, que estavam juntos na unidade "T.I":
 *  - TI Despesas (Space 9): despesas internas do setor de TI;
 *  - TI Compras (Space 15): compras e envio de boleto e nota que o TI faz para as unidades.
 *
 * Unidades do mesmo "grupo" se enxergam: quem é de uma vê as solicitações da outra e pode abrir em qualquer
 * das duas (era assim quando eram uma unidade só).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('unidades', function (Blueprint $table) {
            $table->string('grupo', 60)->nullable()->index();
        });

        $ti = DB::table('unidades')->where('nome', 'T.I')->first();
        if (! $ti) {
            return; // banco novo: o importador já cria as duas (config/legado.php)
        }

        $agora = now();
        DB::table('unidades')->where('id', $ti->id)->update(['nome' => 'TI Despesas', 'grupo' => 'TI', 'updated_at' => $agora]);
        $compras = DB::table('unidades')->insertGetId([
            'nome' => 'TI Compras', 'grupo' => 'TI', 'ativo' => true, 'created_at' => $agora, 'updated_at' => $agora,
        ]);

        DB::table('solicitacoes')->where('unidade_id', $ti->id)->where('tipo', 'compra')->update(['unidade_id' => $compras]);

        // Usuários do TI: a unidade onde mais abriram solicitações (como no importador)
        $usuarios = DB::table('users')->where('unidade_id', $ti->id)->pluck('id');
        foreach ($usuarios as $id) {
            $n = DB::table('solicitacoes')->where('solicitante_id', $id)->whereIn('unidade_id', [$ti->id, $compras])
                ->selectRaw('unidade_id, COUNT(*) AS n')->groupBy('unidade_id')->pluck('n', 'unidade_id');
            if (($n[$compras] ?? 0) > ($n[$ti->id] ?? 0)) {
                DB::table('users')->where('id', $id)->update(['unidade_id' => $compras]);
            }
        }
    }

    public function down(): void
    {
        $despesas = DB::table('unidades')->where('nome', 'TI Despesas')->value('id');
        $compras = DB::table('unidades')->where('nome', 'TI Compras')->value('id');
        if ($despesas && $compras) {
            DB::table('solicitacoes')->where('unidade_id', $compras)->update(['unidade_id' => $despesas]);
            DB::table('users')->where('unidade_id', $compras)->update(['unidade_id' => $despesas]);
            DB::table('unidades')->where('id', $compras)->delete();
            DB::table('unidades')->where('id', $despesas)->update(['nome' => 'T.I']);
        }

        Schema::table('unidades', function (Blueprint $table) {
            $table->dropColumn('grupo');
        });
    }
};
