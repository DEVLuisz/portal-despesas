<?php

use App\Models\User;
use Illuminate\Validation\Rule;
use Livewire\Volt\Component;

new class extends Component {
    public string $menu = 'horizontal';

    public function mount(): void
    {
        $this->menu = auth()->user()->menu ?: 'horizontal';
    }

    /** Grava e recarrega a página, para o menu já aparecer na posição escolhida. */
    public function updatedMenu(): void
    {
        $this->validate(['menu' => ['required', Rule::in(array_keys(User::MENUS))]]);
        auth()->user()->forceFill(['menu' => $this->menu])->save();

        $this->redirectRoute('settings.appearance');
    }
}; ?>

<div class="flex flex-col items-start">
    @include('partials.settings-heading')

    <x-settings.layout heading="Aparência" subheading="Tema e posição do menu">
        <div class="flex flex-col gap-8">
            <flux:field>
                <flux:label>Tema</flux:label>
                <flux:radio.group x-data variant="segmented" x-model="$flux.appearance">
                    <flux:radio value="light" icon="sun">Claro</flux:radio>
                    <flux:radio value="dark" icon="moon">Escuro</flux:radio>
                    <flux:radio value="system" icon="computer-desktop">Sistema</flux:radio>
                </flux:radio.group>
            </flux:field>

            <flux:field>
                <flux:label>Menu</flux:label>
                <flux:description>No topo, como no Ravanet, ou na lateral. Também dá para trocar pelo menu da sua foto.</flux:description>
                <flux:radio.group wire:model.live="menu" variant="segmented">
                    <flux:radio value="horizontal" icon="bars-3">No topo</flux:radio>
                    <flux:radio value="vertical" icon="bars-3-bottom-left">Na lateral</flux:radio>
                </flux:radio.group>
            </flux:field>
        </div>
    </x-settings.layout>
</div>
