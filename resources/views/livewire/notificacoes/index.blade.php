<?php

use App\Models\User;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;
use Livewire\WithPagination;

new #[Title('Notificações')] class extends Component {
    use WithPagination;

    public bool $soNaoLidas = false;

    public function updatedSoNaoLidas(): void
    {
        $this->resetPage();
    }

    #[Computed]
    public function notificacoes()
    {
        return auth()->user()->notifications()
            ->when($this->soNaoLidas, fn ($q) => $q->whereNull('read_at'))
            ->latest()->paginate(30);
    }

    #[Computed]
    public function autores(): array
    {
        $ids = collect($this->notificacoes->items())->pluck('data.autor_id')->filter()->unique();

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
        unset($this->notificacoes);
    }
}; ?>

<div class="mx-auto flex w-full max-w-3xl flex-col gap-4">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <flux:heading size="xl">Notificações</flux:heading>
        <div class="flex items-center gap-4">
            <flux:switch wire:model.live="soNaoLidas" label="Só não lidas" align="left" />
            <flux:button size="sm" wire:click="marcarTodas" icon="check">Marcar todas como lidas</flux:button>
        </div>
    </div>

    <div class="cartao divide-y divide-zinc-100 overflow-hidden rounded-xl border border-zinc-200 dark:divide-zinc-700 dark:border-zinc-700">
        @forelse ($this->notificacoes as $n)
            @include('notificacoes.item', ['n' => $n, 'autores' => $this->autores])
        @empty
            <p class="px-4 py-10 text-center text-sm text-zinc-500">Nenhuma notificação.</p>
        @endforelse
    </div>

    {{ $this->notificacoes->links() }}
</div>
