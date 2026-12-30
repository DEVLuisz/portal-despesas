<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tabelas do Portal de Despesas e Compras.
 * Colunas legado_* guardam o ID de origem no HumHub (banco "ravanet") para conferência da migração.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('unidades', function (Blueprint $table) {
            $table->id();
            $table->string('nome')->unique();
            $table->boolean('ativo')->default(true);
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('unidade_id')->nullable()->after('email')->constrained('unidades')->nullOnDelete();
            // solicitante: vê só a própria unidade | matriz e financeiro: veem tudo | admin: tudo + cadastros
            $table->string('perfil', 20)->default('solicitante')->after('unidade_id')->index();
            $table->boolean('ativo')->default(true)->after('perfil');
            $table->unsignedInteger('legado_user_id')->nullable()->unique();
        });

        Schema::create('fornecedores', function (Blueprint $table) {
            $table->id();
            $table->string('nome');
            $table->string('cnpj', 18)->nullable()->unique();
            $table->boolean('ativo')->default(true);
            $table->timestamps();
            $table->index('nome');
        });

        Schema::create('centros_custo', function (Blueprint $table) {
            $table->id();
            $table->string('nome')->unique();
            $table->boolean('ativo')->default(true);
            $table->timestamps();
        });

        Schema::create('solicitacoes', function (Blueprint $table) {
            $table->id();
            $table->string('tipo', 10)->index();            // despesa | compra
            $table->foreignId('unidade_id')->constrained('unidades');
            $table->string('titulo', 500);
            $table->text('descricao')->nullable();
            $table->string('status', 20)->default('aberta')->index(); // aberta | em_andamento | em_revisao | concluida | cancelada
            $table->boolean('requer_revisao')->default(false);
            $table->timestamp('prazo')->nullable()->index();
            $table->foreignId('solicitante_id')->constrained('users');
            $table->timestamp('concluido_em')->nullable();
            $table->foreignId('concluido_por')->nullable()->constrained('users');
            $table->timestamps();
            $table->unsignedInteger('legado_task_id')->nullable()->unique();
            $table->index(['unidade_id', 'status']);
            $table->index('created_at');
        });

        Schema::create('solicitacao_itens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('solicitacao_id')->constrained('solicitacoes')->cascadeOnDelete();
            $table->foreignId('fornecedor_id')->nullable()->constrained('fornecedores');
            $table->string('descricao', 500);               // texto livre (no legado: título do item do checklist)
            $table->string('nf_numero', 30)->nullable();
            $table->foreignId('centro_custo_id')->nullable()->constrained('centros_custo');
            $table->decimal('valor', 12, 2)->nullable();
            $table->date('vencimento')->nullable()->index();
            $table->string('forma_pagamento', 20)->nullable(); // boleto | pix | transferencia | outro
            $table->string('chave_pix')->nullable();
            $table->boolean('concluido')->default(false);   // despesa: enviado p/ pagamento | compra: item comprado
            $table->timestamp('concluido_em')->nullable();
            $table->foreignId('concluido_por')->nullable()->constrained('users');
            $table->unsignedInteger('ordem')->default(0);
            $table->timestamps();
            $table->unsignedInteger('legado_task_item_id')->nullable()->unique();
        });

        Schema::create('solicitacao_participantes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('solicitacao_id')->constrained('solicitacoes')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users');
            $table->string('papel', 15);                    // responsavel | acompanha
            $table->timestamps();
            $table->unique(['solicitacao_id', 'user_id', 'papel']);
            $table->index('user_id');
        });

        Schema::create('comentarios', function (Blueprint $table) {
            $table->id();
            $table->foreignId('solicitacao_id')->constrained('solicitacoes')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('parent_id')->nullable()->constrained('comentarios')->cascadeOnDelete(); // resposta a comentário
            $table->text('mensagem');
            $table->timestamps();
            $table->unsignedInteger('legado_comment_id')->nullable()->unique();
        });

        Schema::create('anexos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('solicitacao_id')->constrained('solicitacoes')->cascadeOnDelete();
            $table->foreignId('item_id')->nullable()->constrained('solicitacao_itens')->nullOnDelete();
            $table->foreignId('comentario_id')->nullable()->constrained('comentarios')->cascadeOnDelete();
            $table->string('nome_original');
            $table->string('caminho');                       // relativo ao disco "anexos"
            $table->string('mime', 150)->nullable();
            $table->unsignedBigInteger('tamanho')->default(0);
            $table->string('sha1', 40)->nullable()->index();
            $table->foreignId('enviado_por')->constrained('users');
            $table->timestamps();
            $table->string('legado_file_guid', 45)->nullable()->unique();
        });

        Schema::create('historico', function (Blueprint $table) {
            $table->id();
            $table->foreignId('solicitacao_id')->constrained('solicitacoes')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users');
            // criada | iniciada | concluida | reaberta | revisada | comentada | item_concluido | anexo_incluido | editada
            $table->string('acao', 30)->index();
            $table->string('status_de', 20)->nullable();
            $table->string('status_para', 20)->nullable();
            $table->jsonb('detalhe')->nullable();
            $table->timestamp('created_at')->index();
            $table->unsignedInteger('legado_activity_id')->nullable()->unique();
            $table->index(['user_id', 'acao']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('historico');
        Schema::dropIfExists('anexos');
        Schema::dropIfExists('comentarios');
        Schema::dropIfExists('solicitacao_participantes');
        Schema::dropIfExists('solicitacao_itens');
        Schema::dropIfExists('solicitacoes');
        Schema::dropIfExists('centros_custo');
        Schema::dropIfExists('fornecedores');
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('unidade_id');
            $table->dropColumn(['perfil', 'ativo', 'legado_user_id']);
        });
        Schema::dropIfExists('unidades');
    }
};
