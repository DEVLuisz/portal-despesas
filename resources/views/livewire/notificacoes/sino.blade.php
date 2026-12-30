<?php

use App\Models\User;
use Livewire\Attributes\Computed;
use Livewire\Volt\Component;

/**
 * Sino de notificações (como no Ravanet): contador de não lidas e as mais recentes.
 * Atualiza sozinho a cada 30 s enquanto a aba está visível.
 */
new class extends Component {
    #[Computed]
    public function naoLidas(): int
    {
        return auth()->user()->unreadNotifications()->count();
    }

    #[Computed]
    public function recentes()
    {
        return auth()->user()->notifications()->latest()->limit(10)->get();
    }

    #[Computed]
    public function autores(): array
    {
        $ids = $this->recentes->pluck('data.autor_id')->filter()->unique();

        return User::withTrashed()->whereIn('id', $ids)->get(['id', 'name', 'foto'])->keyBy('id')->all();
    }

    public function abrir(string $id): void
    {
        $n = auth()->user()->notifications()->findOrFail($id);
        $n->markAsRead();

        $this->redirectRoute('solicitacoes.show', ['solicitacao' => (int) $n->data['solicitacao']], navigate: true);
    }

    public function marcarTodas(): void
    {
        auth()->user()->unreadNotifications()->update(['read_at' => now()]);
        unset($this->naoLidas, $this->recentes);
    }
}; ?>

<div wire:poll.30s.visible>
    <flux:dropdown position="bottom" align="end">
        <button type="button" aria-label="Notificações" title="Notificações"
            class="relative flex size-10 items-center justify-center rounded-lg text-zinc-500 hover:bg-zinc-100 hover:text-zinc-800 dark:text-zinc-400 dark:hover:bg-zinc-700 dark:hover:text-white">
            <flux:icon.bell class="size-5" />
            @if ($this->naoLidas)
                <span class="absolute right-0.5 top-0.5 min-w-[18px] rounded-full bg-[var(--color-accent)] px-1 text-center text-[11px] font-semibold leading-[18px] text-white">
                    {{ $this->naoLidas > 99 ? '99+' : $this->naoLidas }}
                </span>
            @endif
        </button>

        <flux:menu class="w-[380px] max-w-[calc(100vw-1rem)] !p-0">
            <div class="flex items-center justify-between border-b border-zinc-200 px-4 py-3 dark:border-zinc-700">
                <span class="text-sm font-semibold">Notificações</span>
                @if ($this->naoLidas)
                    <button type="button" wire:click="marcarTodas" class="text-xs text-[var(--color-accent-content)] hover:underline">Marcar todas como lidas</button>
                @endif
            </div>

            <div class="max-h-[60vh] divide-y divide-zinc-100 overflow-y-auto dark:divide-zinc-700">
                @forelse ($this->recentes as $n)
                    @include('notificacoes.item', ['n' => $n, 'autores' => $this->autores])
                @empty
                    <p class="px-4 py-8 text-center text-sm text-zinc-500">Nenhuma notificação por enquanto.</p>
                @endforelse
            </div>

            <a href="{{ route('notificacoes') }}" wire:navigate
                class="block border-t border-zinc-200 px-4 py-2.5 text-center text-sm text-zinc-600 hover:bg-zinc-100 dark:border-zinc-700 dark:text-zinc-300 dark:hover:bg-zinc-700/50">
                Ver todas
            </a>
        </flux:menu>
    </flux:dropdown>
</div>
