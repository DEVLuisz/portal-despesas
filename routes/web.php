<?php

use App\Http\Controllers\AnexoController;
use App\Http\Controllers\FotoController;
use App\Http\Controllers\PreferenciaMenuController;
use Illuminate\Support\Facades\Route;
use Livewire\Volt\Volt;

Route::middleware(['auth'])->group(function () {
    // Tela inicial depois do login: unidades e, abaixo, as pendências do usuário
    Volt::route('/', 'inicio')->name('home');
    Route::redirect('dashboard', '/')->name('dashboard');

    Volt::route('solicitacoes', 'solicitacoes.index')->name('solicitacoes.index');
    Volt::route('solicitacoes/nova', 'solicitacoes.form')->name('solicitacoes.create');
    Volt::route('solicitacoes/{solicitacao}', 'solicitacoes.show')->whereNumber('solicitacao')->name('solicitacoes.show');
    Volt::route('solicitacoes/{solicitacao}/editar', 'solicitacoes.form')->whereNumber('solicitacao')->name('solicitacoes.edit');

    Volt::route('painel', 'painel')->name('painel');

    Route::get('anexos/{anexo}', AnexoController::class)->whereNumber('anexo')->name('anexos.show');
    Route::get('fotos/{user}', FotoController::class)->whereNumber('user')->name('fotos.show');

    Volt::route('notificacoes', 'notificacoes.index')->name('notificacoes');
    Route::post('preferencias/menu', PreferenciaMenuController::class)->name('preferencias.menu');

    Route::middleware('can:admin')->prefix('admin')->name('admin.')->group(function () {
        Volt::route('usuarios', 'admin.usuarios')->name('usuarios');
        Volt::route('cadastros', 'admin.cadastros')->name('cadastros');
    });

    Route::redirect('settings', 'settings/profile');
    Volt::route('settings/profile', 'settings.profile')->name('settings.profile');
    Volt::route('settings/password', 'settings.password')->name('settings.password');
    Volt::route('settings/appearance', 'settings.appearance')->name('settings.appearance');
});

require __DIR__.'/auth.php';
