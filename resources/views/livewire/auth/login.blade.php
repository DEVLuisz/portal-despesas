<?php

use Illuminate\Auth\Events\Lockout;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Validate;
use Livewire\Volt\Component;

new #[Layout('components.layouts.auth')] class extends Component {
    // Não pode se chamar "login": o Livewire confundiria com o método login() no navegador.
    #[Validate('required|string', as: 'e-mail ou usuário')]
    public string $usuario = '';

    #[Validate('required|string')]
    public string $password = '';

    public bool $remember = false;

    /**
     * Handle an incoming authentication request.
     */
    public function login(): void
    {
        $this->validate();

        $this->ensureIsNotRateLimited();

        // A credencial "login" aceita e-mail ou nome de usuário (ver App\Auth\LegadoUserProvider)
        if (! Auth::attempt(['login' => $this->usuario, 'password' => $this->password], $this->remember)) {
            RateLimiter::hit($this->throttleKey());

            throw ValidationException::withMessages([
                'usuario' => 'Usuário ou senha incorretos.',
            ]);
        }

        RateLimiter::clear($this->throttleKey());
        Session::regenerate();

        $this->redirectIntended(default: route('home', absolute: false), navigate: true);
    }

    /**
     * Ensure the authentication request is not rate limited.
     */
    protected function ensureIsNotRateLimited(): void
    {
        if (! RateLimiter::tooManyAttempts($this->throttleKey(), 5)) {
            return;
        }

        event(new Lockout(request()));

        $seconds = RateLimiter::availableIn($this->throttleKey());

        throw ValidationException::withMessages([
            'usuario' => "Muitas tentativas. Tente novamente em {$seconds} segundos.",
        ]);
    }

    /**
     * Get the authentication rate limiting throttle key.
     */
    protected function throttleKey(): string
    {
        return Str::transliterate(Str::lower($this->usuario).'|'.request()->ip());
    }
}; ?>

<div class="flex flex-col gap-6">
    <x-auth-header title="Portal de Despesas e Compras" description="Entre com seu e-mail ou usuário e a mesma senha que você já usava" />

    <!-- Session Status -->
    <x-auth-session-status class="text-center" :status="session('status')" />

    <form wire:submit="login" class="flex flex-col gap-6">
        <flux:input wire:model="usuario" label="E-mail ou usuário" type="text" name="usuario" required autofocus autocomplete="username" />

        <div class="relative">
            <flux:input
                wire:model="password"
                label="Senha"
                type="password"
                name="password"
                required
                autocomplete="current-password"
                viewable
            />

            @if (Route::has('password.request'))
                <x-text-link class="absolute right-0 top-0" href="{{ route('password.request') }}">
                    Esqueci minha senha
                </x-text-link>
            @endif
        </div>

        <flux:checkbox wire:model="remember" label="Manter conectado" />

        <flux:button variant="primary" type="submit" class="w-full">Entrar</flux:button>
    </form>
</div>
