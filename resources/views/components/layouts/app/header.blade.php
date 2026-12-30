{{-- Layout com o menu no topo (horizontal), como no Ravanet. É o padrão; o usuário pode trocar para o vertical. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        @include('partials.head')
    </head>
    <body class="min-h-screen bg-fundo dark:bg-zinc-800">
        <flux:header container class="border-b border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
            <flux:sidebar.toggle class="lg:hidden" icon="bars-2" inset="left" />

            <a href="{{ route('home') }}" class="ml-2 mr-6 flex items-center space-x-2 lg:ml-0" wire:navigate>
                <x-app-logo class="size-8" href="#"></x-app-logo>
            </a>

            <flux:navbar class="-mb-px gap-1 max-lg:hidden">
                <flux:navbar.item icon="home" :href="route('home')" :current="request()->routeIs('home')" wire:navigate>Início</flux:navbar.item>
                <flux:navbar.item icon="inbox-stack" :href="route('solicitacoes.index')" :current="request()->routeIs('solicitacoes.index', 'solicitacoes.show', 'solicitacoes.edit')" wire:navigate>Solicitações</flux:navbar.item>
                <flux:navbar.item icon="plus-circle" :href="route('solicitacoes.create')" :current="request()->routeIs('solicitacoes.create')" wire:navigate>Nova solicitação</flux:navbar.item>
                <flux:navbar.item icon="chart-bar" :href="route('painel')" :current="request()->routeIs('painel')" wire:navigate>Painel</flux:navbar.item>

                @can('admin')
                    <flux:dropdown position="bottom" align="start">
                        <flux:navbar.item icon="cog-6-tooth" icon-trailing="chevron-down" :current="request()->routeIs('admin.*')">Administração</flux:navbar.item>
                        <flux:navmenu>
                            <flux:navmenu.item icon="users" :href="route('admin.usuarios')" wire:navigate>Usuários</flux:navmenu.item>
                            <flux:navmenu.item icon="rectangle-stack" :href="route('admin.cadastros')" wire:navigate>Cadastros</flux:navmenu.item>
                        </flux:navmenu>
                    </flux:dropdown>
                @endcan
            </flux:navbar>

            <flux:spacer />

            <livewire:notificacoes.sino />

            <flux:dropdown position="bottom" align="end">
                <flux:profile class="cursor-pointer" :avatar="auth()->user()->fotoUrl()" :initials="auth()->user()->initials()" circle />
                @include('partials.menu-usuario')
            </flux:dropdown>
        </flux:header>

        {{-- Celular: os mesmos itens numa gaveta lateral --}}
        <flux:sidebar stashable sticky class="border-r border-zinc-200 bg-white lg:hidden dark:border-zinc-700 dark:bg-zinc-900">
            <flux:sidebar.toggle class="lg:hidden" icon="x-mark" />
            <a href="{{ route('home') }}" class="ml-1 flex items-center space-x-2" wire:navigate>
                <x-app-logo class="size-8" href="#"></x-app-logo>
            </a>
            @include('partials.menu-lateral')
        </flux:sidebar>

        {{ $slot }}

        @fluxScripts
    </body>
</html>
