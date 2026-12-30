{{-- Foto do usuário ou, sem foto, as iniciais (como no Ravanet). Ex.: <x-avatar :user="$c->autor" size="sm" /> --}}
@props(['user' => null, 'size' => 'sm', 'nome' => null])

<flux:avatar circle :size="$size" :src="$user?->fotoUrl()" :name="$user?->name ?? $nome ?? '?'" {{ $attributes }} />
