<?php

use App\Models\User;
use App\Support\Fotos;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\Rule;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

new class extends Component {
    use WithFileUploads;

    public $foto = null;

    public string $name = '';
    public string $email = '';

    /**
     * Mount the component.
     */
    public function mount(): void
    {
        $this->name = Auth::user()->name;
        $this->email = Auth::user()->email;
    }

    /** A foto é gravada assim que o arquivo termina de subir. */
    public function updatedFoto(): void
    {
        $this->validate(['foto' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:'.Fotos::TAMANHO_MAXIMO_KB]], [
            'foto.image' => 'Escolha uma imagem (JPG, PNG ou WEBP).',
            'foto.mimes' => 'Escolha uma imagem JPG, PNG ou WEBP.',
            'foto.max' => 'A imagem pode ter até 8 MB.',
        ]);

        Fotos::salvarEnvio(Auth::user(), $this->foto->getRealPath());
        $this->foto = null;

        // Recarrega para a foto nova aparecer também no topo da página
        $this->redirectRoute('settings.profile', navigate: true);
    }

    public function removerFoto(): void
    {
        Fotos::remover(Auth::user());
        $this->redirectRoute('settings.profile', navigate: true);
    }

    /**
     * Update the profile information for the currently authenticated user.
     */
    public function updateProfileInformation(): void
    {
        $user = Auth::user();

        $validated = $this->validate([
            'name' => ['required', 'string', 'max:255'],

            'email' => [
                'required',
                'string',
                'lowercase',
                'email',
                'max:255',
                Rule::unique(User::class)->ignore($user->id)
            ],
        ]);

        $user->fill($validated);

        if ($user->isDirty('email')) {
            $user->email_verified_at = null;
        }

        $user->save();

        $this->dispatch('profile-updated', name: $user->name);
    }

    /**
     * Send an email verification notification to the current user.
     */
    public function resendVerificationNotification(): void
    {
        $user = Auth::user();

        if ($user->hasVerifiedEmail()) {
            $this->redirectIntended(default: route('home', absolute: false));

            return;
        }

        $user->sendEmailVerificationNotification();

        Session::flash('status', 'verification-link-sent');
    }
}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    <x-settings.layout heading="Perfil" subheading="Sua foto, nome e e-mail (o e-mail também serve para entrar e receber os avisos)">
        <div class="mt-6 flex items-center gap-5">
            <div class="relative">
                <x-avatar :user="auth()->user()" size="xl" class="!size-20 text-xl" />
                <div wire:loading wire:target="foto" class="absolute inset-0 flex items-center justify-center rounded-full bg-white/70 dark:bg-zinc-900/70">
                    <flux:icon.loading class="size-6" />
                </div>
            </div>
            <div class="flex flex-col gap-2">
                <div class="flex flex-wrap items-center gap-2">
                    <label class="inline-flex cursor-pointer items-center gap-2 rounded-lg border border-zinc-200 bg-white px-3 py-1.5 text-sm font-medium shadow-xs hover:bg-zinc-50 dark:border-zinc-600 dark:bg-zinc-700 dark:hover:bg-zinc-600">
                        <flux:icon.camera variant="micro" />
                        {{ auth()->user()->fotoUrl() ? 'Trocar foto' : 'Enviar foto' }}
                        <input type="file" wire:model="foto" accept="image/jpeg,image/png,image/webp" class="sr-only">
                    </label>
                    @if (auth()->user()->fotoUrl())
                        <flux:button size="sm" variant="ghost" icon="trash" wire:click="removerFoto">Remover</flux:button>
                    @endif
                </div>
                <flux:text class="text-xs">JPG, PNG ou WEBP, até 8 MB. A foto é recortada em quadrado.</flux:text>
                @error('foto') <flux:text class="text-xs !text-red-600">{{ $message }}</flux:text> @enderror
            </div>
        </div>

        <form wire:submit="updateProfileInformation" class="my-6 w-full space-y-6">
            <flux:input wire:model="name" label="Nome" type="text" name="name" required autofocus autocomplete="name" />

            <div>
                <flux:input wire:model="email" label="E-mail" type="email" name="email" required autocomplete="email" />

                @if (auth()->user() instanceof \Illuminate\Contracts\Auth\MustVerifyEmail &&! auth()->user()->hasVerifiedEmail())
                    <div>
                        <p class="mt-2 text-sm text-gray-800">
                            Seu e-mail ainda não foi confirmado.

                            <button
                                wire:click.prevent="resendVerificationNotification"
                                class="rounded-md text-sm text-gray-600 underline hover:text-gray-900 focus:outline-hidden focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2"
                            >
                                Clique aqui para reenviar o e-mail de confirmação.
                            </button>
                        </p>

                        @if (session('status') === 'verification-link-sent')
                            <p class="mt-2 text-sm font-medium text-green-600">
                                Enviamos um novo link de confirmação para o seu e-mail.
                            </p>
                        @endif
                    </div>
                @endif
            </div>

            <div class="flex items-center gap-4">
                <div class="flex items-center justify-end">
                    <flux:button variant="primary" type="submit" class="w-full">Salvar</flux:button>
                </div>

                <x-action-message class="me-3" on="profile-updated">
                    Salvo.
                </x-action-message>
            </div>
        </form>
    </x-settings.layout>
</section>
