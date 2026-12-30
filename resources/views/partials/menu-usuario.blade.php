{{-- Conteúdo do menu do usuário (foto/nome no canto), igual nos dois layouts --}}
@php $eu = auth()->user(); @endphp
<flux:menu class="w-[250px]">
    <div class="flex items-center gap-3 px-2 py-2 text-left text-sm">
        <x-avatar :user="$eu" size="md" />
        <div class="grid flex-1 leading-tight">
            <span class="truncate font-semibold">{{ $eu->name }}</span>
            <span class="truncate text-xs text-zinc-500">{{ $eu->perfil->label() }}@if ($eu->unidade) · {{ $eu->unidade->nome }}@endif</span>
        </div>
    </div>

    <flux:menu.separator />

    <flux:menu.item :href="route('settings.profile')" icon="user-circle" wire:navigate>Minha conta e foto</flux:menu.item>
    <flux:menu.item :href="route('notificacoes')" icon="bell" wire:navigate>Notificações</flux:menu.item>
    <form method="POST" action="{{ route('preferencias.menu') }}" class="w-full">
        @csrf
        <input type="hidden" name="menu" value="{{ $eu->menuVertical() ? 'horizontal' : 'vertical' }}">
        <flux:menu.item as="button" type="submit" :icon="$eu->menuVertical() ? 'bars-3' : 'bars-3-bottom-left'" class="w-full">
            {{ $eu->menuVertical() ? 'Menu no topo' : 'Menu na lateral' }}
        </flux:menu.item>
    </form>

    <flux:menu.separator />

    <form method="POST" action="{{ route('logout') }}" class="w-full">
        @csrf
        <flux:menu.item as="button" type="submit" icon="arrow-right-start-on-rectangle" class="w-full">Sair</flux:menu.item>
    </form>
</flux:menu>
