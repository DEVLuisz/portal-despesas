<div class="flex gap-3">
    <x-avatar :user="$c->autor" nome="Usuário removido" size="sm" class="mt-0.5 shrink-0" />
    <div class="min-w-0 flex-1">
    <div class="flex items-baseline gap-2 text-sm">
        <span class="font-medium">{{ $c->autor?->name ?? 'Usuário removido' }}</span>
        <span class="text-xs text-zinc-500">{{ $c->created_at->format('d/m/Y \à\s H:i') }}</span>
    </div>
    @if (trim((string) $c->mensagem) !== '')
        <div class="texto-rico mt-1 rounded-lg bg-zinc-50 px-3 py-2 text-sm dark:bg-zinc-900">{{ \App\Support\TextoRico::render($c->mensagem, $guids) }}</div>
    @endif
    @if ($anexos->isNotEmpty())
        <ul class="mt-1 divide-y divide-zinc-200 dark:divide-zinc-700">
            @foreach ($anexos as $anexo)
                @include('solicitacoes.partials.anexo', ['anexo' => $anexo])
            @endforeach
        </ul>
    @endif
    </div>
</div>
