<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Etapas 1 a 6 do portal:
 *  - usuários "excluídos" ficam guardados (soft delete), para não perder quem abriu, concluiu ou comentou;
 *  - tipo "adiantamento" (adiantamento a fornecedor) não cabia em 10 caracteres;
 *  - índices das chaves estrangeiras que ainda faltavam (o PostgreSQL não cria sozinho).
 */
return new class extends Migration
{
    private array $indices = [
        'solicitacao_itens' => ['fornecedor_id', 'centro_custo_id', 'concluido_por'],
        'anexos' => ['item_id', 'enviado_por'],
    ];

    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->softDeletes();
        });

        Schema::table('solicitacoes', function (Blueprint $table) {
            $table->string('tipo', 20)->change();
        });

        foreach ($this->indices as $tabela => $colunas) {
            Schema::table($tabela, function (Blueprint $table) use ($colunas) {
                foreach ($colunas as $coluna) {
                    $table->index($coluna);
                }
            });
        }
    }

    public function down(): void
    {
        foreach ($this->indices as $tabela => $colunas) {
            Schema::table($tabela, function (Blueprint $table) use ($colunas) {
                foreach ($colunas as $coluna) {
                    $table->dropIndex([$coluna]);
                }
            });
        }

        Schema::table('solicitacoes', function (Blueprint $table) {
            $table->string('tipo', 10)->change();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropSoftDeletes();
        });
    }
};
