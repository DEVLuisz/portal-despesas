<?php

namespace App\Providers;

use App\Auth\LegadoUserProvider;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Auth::provider('legado', fn ($app, array $config) => new LegadoUserProvider($app['hash'], $config['model']));

        // Administradores: cadastros (usuários, unidades, fornecedores, centros de custo)
        Gate::define('admin', fn (User $user) => $user->ativo && $user->isAdmin());
    }
}
