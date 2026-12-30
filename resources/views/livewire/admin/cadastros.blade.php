<?php

use App\Models\CentroCusto;
use App\Models\Fornecedor;
use App\Models\Unidade;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

new #[Title('Cadastros')] class extends Component {
    use WithPagination;

    /** unidades | fornecedores | centros */
    #[Url(except: 'fornecedores')]
    public string $aba = 'fornecedores';

    #[Url(as: 'q', except: '')]
    public string $busca = '';

    #[Url(except: false)]
    public bool $inativos = false;

    public ?int $editandoId = null;
    public string $nome = '';
    public string $cnpj = '';
    public bool $ativo = true;

    // Juntar duplicados
    public ?int $mesclarDe = null;
    public string $mesclarPara = '';

    private const ABAS = [
        'fornecedores' => ['Fornecedores', Fornecedor::class, 'fornecedores', 'solicitacao_itens', 'fornecedor_id'],
        'centros' => ['Centros de custo', CentroCusto::class, 'centros_custo', 'solicitacao_itens', 'centro_custo_id'],
        'unidades' => ['Unidades', Unidade::class, 'unidades', 'solicitacoes', 'unidade_id'],
    ];

    public function mount(): void
    {
        if (! isset(self::ABAS[$this->aba])) {
            $this->aba = 'fornecedores';
        }
    }

    public function updated(string $prop): void
    {
        if (in_array($prop, ['aba', 'busca', 'inativos'], true)) {
            if ($prop === 'aba' && ! isset(self::ABAS[$this->aba])) {
                $this->aba = 'fornecedores';
            }
            $this->resetPage();
        }
    }

    private function cfg(): array
    {
        return self::ABAS[$this->aba];
    }

    #[Computed]
    public function registros()
    {
        [, $classe, $tabela, $uso, $fk] = $this->cfg();

        return $classe::query()
            ->select("{$tabela}.*")
            ->selectSub(DB::table($uso)->selectRaw('COUNT(*)')->whereColumn("{$uso}.{$fk}", "{$tabela}.id"), 'uso')
            ->when(! $this->inativos, fn (Builder $q) => $q->where('ativo', true))
            ->when(trim($this->busca) !== '', fn (Builder $q) => $q->whereRaw('lower(nome) like ?', ['%'.mb_strtolower(trim($this->busca)).'%']))
            ->orderBy('nome')
            ->paginate(40);
    }

    /** Opções para "juntar com" (mesma aba, menos o próprio). */
    #[Computed]
    public function destinos()
    {
        if (! $this->mesclarDe) {
            return collect();
        }

        return $this->cfg()[1]::where('id', '!=', $this->mesclarDe)->where('ativo', true)->orderBy('nome')->get(['id', 'nome']);
    }

    #[Computed]
    public function nomeMesclarDe(): string
    {
        return $this->mesclarDe ? (string) $this->cfg()[1]::whereKey($this->mesclarDe)->value('nome') : '';
    }

    public function novo(): void
    {
        $this->resetErrorBag();
        $this->reset('editandoId', 'nome', 'cnpj');
        $this->ativo = true;
        Flux::modal('cadastro')->show();
    }

    public function editar(int $id): void
    {
        $r = $this->cfg()[1]::findOrFail($id);
        $this->resetErrorBag();
        $this->editandoId = $r->id;
        $this->nome = $r->nome;
        $this->cnpj = (string) ($r->cnpj ?? '');
        $this->ativo = $r->ativo;
        Flux::modal('cadastro')->show();
    }

    public function salvar(): void
    {
        $this->authorize('admin');
        [, $classe, $tabela] = $this->cfg();

        $regras = [
            'nome' => ['required', 'string', 'max:255', Rule::unique($tabela, 'nome')->ignore($this->editandoId)],
            'ativo' => ['boolean'],
        ];
        if ($this->aba === 'fornecedores') {
            $this->cnpj = preg_replace('/\D/', '', $this->cnpj);
            $regras['cnpj'] = ['nullable', 'digits_between:11,14', Rule::unique($tabela, 'cnpj')->ignore($this->editandoId)];
        }
        $dados = $this->validate($regras, [], ['cnpj' => 'CNPJ/CPF']);

        $nome = $this->aba === 'fornecedores' ? Fornecedor::normalizarNome($dados['nome']) : trim($dados['nome']);
        $r = $this->editandoId ? $classe::findOrFail($this->editandoId) : new $classe;
        $r->fill(['nome' => $nome, 'ativo' => $dados['ativo']] + ($this->aba === 'fornecedores' ? ['cnpj' => $this->cnpj ?: null] : []));
        $r->save();

        Flux::modal('cadastro')->close();
        unset($this->registros);
    }

    /** Excluir só o que nunca foi usado; o que já foi usado é desativado. */
    public function excluir(int $id): void
    {
        $this->authorize('admin');
        [, $classe, , $uso, $fk] = $this->cfg();
        $r = $classe::findOrFail($id);

        if (DB::table($uso)->where($fk, $id)->exists()) {
            $r->update(['ativo' => false]);
        } else {
            $r->delete();
        }
        unset($this->registros);
    }

    public function prepararMescla(int $id): void
    {
        $this->resetErrorBag();
        $this->mesclarDe = $id;
        $this->mesclarPara = '';
        unset($this->destinos, $this->nomeMesclarDe);
        Flux::modal('mesclar')->show();
    }

    /** Junta um cadastro duplicado no outro: os itens passam para o destino e o duplicado é apagado. */
    public function mesclar(): void
    {
        $this->authorize('admin');
        abort_if($this->aba === 'unidades', 403);
        [, $classe, , $uso, $fk] = $this->cfg();

        $this->validate(['mesclarPara' => ['required', 'integer', 'different:mesclarDe']], [], ['mesclarPara' => 'destino']);
        $de = $classe::findOrFail($this->mesclarDe);
        $para = $classe::findOrFail((int) $this->mesclarPara);

        DB::transaction(function () use ($de, $para, $uso, $fk) {
            DB::table($uso)->where($fk, $de->id)->update([$fk => $para->id]);
            if ($de instanceof Fornecedor && ! $para->cnpj && $de->cnpj) {
                $cnpj = $de->cnpj;
                $de->delete();
                $para->update(['cnpj' => $cnpj]);
            } else {
                $de->delete();
            }
        });

        $this->reset('mesclarDe', 'mesclarPara');
        Flux::modal('mesclar')->close();
        unset($this->registros);
    }
}; ?>

<div class="flex flex-col gap-6 p-6 lg:p-8">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">Cadastros</flux:heading>
            <flux:subheading>Unidades, fornecedores e centros de custo usados nas solicitações</flux:subheading>
        </div>
        <flux:button variant="primary" icon="plus" wire:click="novo">Novo</flux:button>
    </div>

    <flux:radio.group wire:model.live="aba" variant="segmented">
        <flux:radio value="fornecedores" label="Fornecedores" />
        <flux:radio value="centros" label="Centros de custo" />
        <flux:radio value="unidades" label="Unidades" />
    </flux:radio.group>

    <div class="flex flex-wrap items-end gap-4">
        <div class="w-full max-w-sm">
            <flux:input wire:model.live.debounce.300ms="busca" icon="magnifying-glass" placeholder="Buscar pelo nome" clearable />
        </div>
        <flux:switch wire:model.live="inativos" label="Mostrar inativos" align="left" />
    </div>

    <div class="cartao rounded-xl border border-zinc-200 px-4 pb-2 dark:border-zinc-700">
        <flux:table :paginate="$this->registros">
            <flux:table.columns>
                <flux:table.column>Nome</flux:table.column>
                @if ($aba === 'fornecedores')
                    <flux:table.column>CNPJ/CPF</flux:table.column>
                @endif
                <flux:table.column align="end">{{ $aba === 'unidades' ? 'Solicitações' : 'Itens' }}</flux:table.column>
                <flux:table.column>Situação</flux:table.column>
                <flux:table.column align="end"><span class="sr-only">Ações</span></flux:table.column>
            </flux:table.columns>
            <flux:table.rows>
                @forelse ($this->registros as $r)
                    <flux:table.row :key="$aba.'-'.$r->id">
                        <flux:table.cell class="font-medium">{{ $r->nome }}</flux:table.cell>
                        @if ($aba === 'fornecedores')
                            <flux:table.cell>{{ $r->cnpj ?? '-' }}</flux:table.cell>
                        @endif
                        <flux:table.cell align="end" class="tabular-nums">{{ number_format($r->uso, 0, ',', '.') }}</flux:table.cell>
                        <flux:table.cell>
                            @if ($r->ativo)
                                <flux:badge size="sm" color="green" icon="check">Ativo</flux:badge>
                            @else
                                <flux:badge size="sm" color="zinc" icon="pause">Inativo</flux:badge>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell align="end">
                            <div class="flex justify-end gap-1">
                                <flux:button size="sm" variant="ghost" icon="pencil-square" wire:click="editar({{ $r->id }})" aria-label="Editar {{ $r->nome }}" />
                                @if ($aba !== 'unidades')
                                    <flux:button size="sm" variant="ghost" icon="arrows-pointing-in" wire:click="prepararMescla({{ $r->id }})" aria-label="Juntar {{ $r->nome }} com outro" title="Juntar com outro (duplicado)" />
                                @endif
                                @if ($r->ativo || ! $r->uso)
                                    <flux:button size="sm" variant="ghost" icon="trash" wire:click="excluir({{ $r->id }})" aria-label="Excluir {{ $r->nome }}"
                                                 wire:confirm="{{ $r->uso ? 'Já foi usado em '.$r->uso.' registro(s): será apenas desativado. Continuar?' : 'Excluir '.$r->nome.'?' }}" />
                                @endif
                            </div>
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="5" class="py-8 text-center text-zinc-500">Nada cadastrado.</flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </div>

    <flux:modal name="cadastro" class="w-full max-w-md">
        <form wire:submit="salvar" class="flex flex-col gap-4">
            <flux:heading size="lg">{{ $editandoId ? 'Editar' : 'Novo' }}: {{ ['fornecedores' => 'fornecedor', 'centros' => 'centro de custo', 'unidades' => 'unidade'][$aba] }}</flux:heading>
            <flux:input wire:model="nome" label="Nome" required />
            @if ($aba === 'fornecedores')
                <flux:input wire:model="cnpj" label="CNPJ ou CPF (opcional)" placeholder="Só números" />
            @endif
            <flux:switch wire:model="ativo" label="Ativo" align="left" />
            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">Cancelar</flux:button></flux:modal.close>
                <flux:button type="submit" variant="primary">Salvar</flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal name="mesclar" class="w-full max-w-md">
        <form wire:submit="mesclar" class="flex flex-col gap-4">
            <flux:heading size="lg">Juntar cadastros duplicados</flux:heading>
            <flux:text>
                Todos os itens de <strong>{{ $this->nomeMesclarDe }}</strong>
                passam para o cadastro escolhido abaixo, e este é apagado.
            </flux:text>
            <flux:select wire:model="mesclarPara" label="Manter este">
                <flux:select.option value="">Escolha…</flux:select.option>
                @foreach ($this->destinos as $d)
                    <flux:select.option value="{{ $d->id }}">{{ $d->nome }}</flux:select.option>
                @endforeach
            </flux:select>
            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">Cancelar</flux:button></flux:modal.close>
                <flux:button type="submit" variant="primary">Juntar</flux:button>
            </div>
        </form>
    </flux:modal>
</div>
