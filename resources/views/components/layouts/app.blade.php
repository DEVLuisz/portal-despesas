{{-- Menu horizontal (padrão, como no Ravanet) ou vertical, conforme a escolha do usuário --}}
@if (auth()->user()?->menuVertical())
    <x-layouts.app.sidebar :title="$title ?? null">
        <flux:main>
            {{ $slot }}
        </flux:main>
    </x-layouts.app.sidebar>
@else
    <x-layouts.app.header :title="$title ?? null">
        <flux:main container>
            {{ $slot }}
        </flux:main>
    </x-layouts.app.header>
@endif
