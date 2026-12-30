{{-- Layout com o menu na lateral (vertical). Escolhido pelo usuário em Aparência ou no menu do usuário. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        @include('partials.head')
    </head>
    <body class="min-h-screen bg-fundo dark:bg-zinc-800">
        <flux:sidebar sticky stashable class="border-r border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
            <flux:sidebar.toggle class="lg:hidden" icon="x-mark" />

            <div class="flex items-center gap-1">
                <a href="{{ route('home') }}" class="mr-auto flex min-w-0 items-center space-x-2" wire:navigate>
                    <x-app-logo class="size-8" href="#"></x-app-logo>
                </a>
                <div class="max-lg:hidden"><livewire:notificacoes.sino /></div>
            </div>

            @include('partials.menu-lateral')

            <flux:spacer />

            <flux:dropdown position="top" align="start">
                <flux:profile :name="auth()->user()->name" :avatar="auth()->user()->fotoUrl()" :initials="auth()->user()->initials()" circle icon-trailing="chevrons-up-down" />
                @include('partials.menu-usuario')
            </flux:dropdown>
        </flux:sidebar>

        {{-- Celular --}}
        <flux:header class="border-b border-zinc-200 bg-white lg:hidden dark:border-zinc-700 dark:bg-zinc-900">
            <flux:sidebar.toggle class="lg:hidden" icon="bars-2" inset="left" />
            <flux:spacer />
            <livewire:notificacoes.sino />
            <flux:dropdown position="top" align="end">
                <flux:profile :avatar="auth()->user()->fotoUrl()" :initials="auth()->user()->initials()" circle icon-trailing="chevron-down" />
                @include('partials.menu-usuario')
            </flux:dropdown>
        </flux:header>

        {{ $slot }}

        @fluxScripts
    </body>
</html>
