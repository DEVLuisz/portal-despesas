{{-- Itens do portal no menu lateral (layout vertical e menu do celular no layout horizontal) --}}
<flux:navlist variant="outline">
    <flux:navlist.group heading="Portal" class="grid">
        <flux:navlist.item icon="home" :href="route('home')" :current="request()->routeIs('home')" wire:navigate>Início</flux:navlist.item>
        <flux:navlist.item icon="inbox-stack" :href="route('solicitacoes.index')" :current="request()->routeIs('solicitacoes.index', 'solicitacoes.show', 'solicitacoes.edit')" wire:navigate>Solicitações</flux:navlist.item>
        <flux:navlist.item icon="plus-circle" :href="route('solicitacoes.create')" :current="request()->routeIs('solicitacoes.create')" wire:navigate>Nova solicitação</flux:navlist.item>
        <flux:navlist.item icon="chart-bar" :href="route('painel')" :current="request()->routeIs('painel')" wire:navigate>Painel</flux:navlist.item>
        <flux:navlist.item icon="bell" :href="route('notificacoes')" :current="request()->routeIs('notificacoes')" wire:navigate>Notificações</flux:navlist.item>
    </flux:navlist.group>

    @can('admin')
        <flux:navlist.group heading="Administração" class="mt-4 grid">
            <flux:navlist.item icon="users" :href="route('admin.usuarios')" :current="request()->routeIs('admin.usuarios')" wire:navigate>Usuários</flux:navlist.item>
            <flux:navlist.item icon="rectangle-stack" :href="route('admin.cadastros')" :current="request()->routeIs('admin.cadastros')" wire:navigate>Cadastros</flux:navlist.item>
        </flux:navlist.group>
    @endcan
</flux:navlist>
