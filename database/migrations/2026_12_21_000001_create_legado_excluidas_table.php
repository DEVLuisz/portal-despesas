<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tarefas do HumHub excluídas no portal novo. Enquanto o portal antigo é sincronizado
 * (legado:importar), o importador não as traz de volta.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('legado_excluidas', function (Blueprint $table) {
            $table->unsignedInteger('legado_task_id')->primary();
            $table->timestamp('excluida_em');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('legado_excluidas');
    }
};
