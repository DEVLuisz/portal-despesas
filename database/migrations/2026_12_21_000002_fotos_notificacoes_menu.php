<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Como no Ravanet: foto do usuário e notificações no sino.
 * E a escolha do menu (horizontal, como no Ravanet, ou vertical), por usuário.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Caminho no disco "fotos": legado/<guid>.jpg (importada do HumHub) ou portal/<id>-<hash>.<ext> (enviada aqui)
            $table->string('foto')->nullable();
            $table->string('menu', 12)->default('horizontal');
        });

        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->morphs('notifiable');
            $table->json('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
            $table->index(['notifiable_type', 'notifiable_id', 'read_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['foto', 'menu']);
        });
    }
};
