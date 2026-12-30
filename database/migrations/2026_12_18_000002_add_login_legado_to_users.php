<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Login por usuário (como no HumHub) e senha herdada do HumHub.
 * Na primeira entrada com sucesso a senha é convertida para bcrypt do Laravel e os campos legado_senha_* são apagados.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('username', 100)->nullable()->unique()->after('name');
            $table->string('password')->nullable()->change();
            $table->string('legado_senha_algoritmo', 20)->nullable();
            $table->text('legado_senha_hash')->nullable();
            $table->string('legado_senha_salt', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['username', 'legado_senha_algoritmo', 'legado_senha_hash', 'legado_senha_salt']);
        });
    }
};
