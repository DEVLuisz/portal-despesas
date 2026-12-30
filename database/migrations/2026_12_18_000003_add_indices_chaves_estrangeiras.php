<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * O PostgreSQL não indexa chaves estrangeiras automaticamente (o MySQL/MariaDB sim).
 * Sem estes índices, contagens de itens/anexos e o carregamento do detalhe varrem as tabelas inteiras.
 */
return new class extends Migration
{
    private array $indices = [
        'solicitacoes' => ['solicitante_id', 'concluido_por'],
        'solicitacao_itens' => ['solicitacao_id'],
        'comentarios' => ['solicitacao_id', 'parent_id', 'user_id'],
        'anexos' => ['solicitacao_id', 'comentario_id'],
        'historico' => ['solicitacao_id'],
        'users' => ['unidade_id'],
    ];

    public function up(): void
    {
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
    }
};
