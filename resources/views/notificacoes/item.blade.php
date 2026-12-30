{{-- Uma notificação (sino e página de notificações). $n = DatabaseNotification, $autores = [id => User] --}}
@php $d = $n->data; $autor = $autores[$d['autor_id'] ?? 0] ?? null; @endphp
<button type="button" wire:click="abrir('{{ $n->id }}')" wire:key="nt-{{ $n->id }}"
    @class([
        'flex w-full items-start gap-3 px-4 py-3 text-left transition hover:bg-zinc-100 dark:hover:bg-zinc-700/50',
        'bg-red-50/60 dark:bg-red-950/20' => ! $n->read_at,
    ])>
    <x-avatar :user="$autor" :nome="$d['autor'] ?? '?'" size="sm" class="mt-0.5 shrink-0" />
    <span class="min-w-0 flex-1 text-sm">
        <span class="block text-zinc-800 dark:text-zinc-100">{{ $d['frase'] ?? 'Solicitação atualizada.' }}</span>
        @if (! empty($d['texto']))
            <span class="block truncate text-zinc-500">“{{ $d['texto'] }}”</span>
        @endif
        <span class="block truncate text-xs text-zinc-500">{{ $d['numero'] ?? '' }} · {{ $d['titulo'] ?? '' }}@if (! empty($d['unidade'])) · {{ $d['unidade'] }}@endif</span>
        <span class="block text-xs text-zinc-400">{{ $n->created_at->diffForHumans() }}</span>
    </span>
    @unless ($n->read_at)
        <span class="mt-2 size-2 shrink-0 rounded-full bg-[var(--color-accent)]" title="Não lida"></span>
    @endunless
</button>
