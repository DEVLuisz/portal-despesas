@php
    $icone = match (true) {
        $anexo->mime === 'application/pdf' => 'document-text',
        str_starts_with((string) $anexo->mime, 'image/') => 'photo',
        default => 'document',
    };
@endphp
<li class="flex items-center gap-3 py-2" wire:key="anexo-{{ $anexo->id }}">
    <flux:icon :name="$icone" class="size-5 shrink-0 text-zinc-400" />
    <div class="min-w-0 flex-1">
        <a href="{{ route('anexos.show', $anexo) }}" target="_blank" rel="noopener" class="block truncate text-sm font-medium hover:underline" title="{{ $anexo->nome_original }}">
            {{ $anexo->nome_original }}
        </a>
        <div class="text-xs text-zinc-500">
            {{ $anexo->tamanhoLegivel() }} · {{ $anexo->enviadoPor?->name }} · {{ $anexo->created_at?->format('d/m/Y H:i') }}
        </div>
    </div>
    <flux:button size="sm" variant="ghost" icon="arrow-down-tray" :href="route('anexos.show', ['anexo' => $anexo, 'baixar' => 1])" aria-label="Baixar {{ $anexo->nome_original }}" />
</li>
