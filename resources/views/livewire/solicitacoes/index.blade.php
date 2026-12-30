<?php

use App\Enums\StatusSolicitacao;
use App\Enums\TipoSolicitacao;
use App\Models\Solicitacao;
use App\Models\Unidade;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

new #[Title('Solicitações')] class extends Component {
    use WithPagination;

    #[Url(as: 'q', except: '')]
    public string $busca = '';

    #[Url(except: '')]
    public string $tipo = '';

    #[Url(except: '')]
    public string $status = '';

    #[Url(except: '')]
    public string $unidade = '';

    #[Url(except: '')]
    public string $de = '';

    #[Url(except: '')]
    public string $ate = '';

    #[Url(except: false)]
    public bool $minhas = false;

    #[Url(except: 'created_at')]
    public string $ordem = 'created_at';

    #[Url(except: 'desc')]
    public string $direcao = 'desc';

    private const ORDENAVEIS = ['id', 'created_at', 'prazo', 'concluido_em', 'titulo'];

    public function updated(string $prop): void
    {
        if ($prop !== 'page') {
            $this->resetPage();
        }
    }

    public function ordenar(string $coluna): void
    {
        if (! in_array($coluna, self::ORDENAVEIS, true)) {
            return;
        }
        $this->direcao = $this->ordem === $coluna && $this->direcao === 'desc' ? 'asc' : 'desc';
        $this->ordem = $coluna;
        $this->resetPage();
    }

    public function limpar(): void
    {
        $this->reset('busca', 'tipo', 'status', 'unidade', 'de', 'ate', 'minhas');
        $this->resetPage();
    }

    #[Computed]
    public function unidades()
    {
        return Unidade::where('ativo', true)->orderBy('nome')->get(['id', 'nome']);
    }

    #[Computed]
    public function unidadeFiltrada(): ?string
    {
        return ctype_digit($this->unidade) ? Unidade::whereKey((int) $this->unidade)->value('nome') : null;
    }

    #[Computed]
    public function veTodas(): bool
    {
        return auth()->user()->perfil->veTodasUnidades();
    }

    #[Computed]
    public function solicitacoes()
    {
        $user = auth()->user();
        $ordem = in_array($this->ordem, self::ORDENAVEIS, true) ? $this->ordem : 'created_at';

        return Solicitacao::query()
            ->visivelPara($user)
            ->with(['unidade:id,nome', 'solicitante:id,name', 'concluidoPor:id,name'])
            ->withCount(['itens', 'anexos'])
            ->when(trim($this->busca) !== '', function (Builder $q) {
                $termo = trim($this->busca);
                if (preg_match('/^#?0*(\d+)$/', $termo, $m)) {
                    return $q->whereKey((int) $m[1]);
                }
                $like = '%'.mb_strtolower($termo).'%';
                $q->where(fn (Builder $w) => $w
                    ->whereRaw('lower(titulo) like ?', [$like])
                    ->orWhereRaw('lower(descricao) like ?', [$like])
                    ->orWhereHas('itens', fn (Builder $i) => $i
                        ->whereRaw('lower(descricao) like ?', [$like])
                        ->orWhereRaw('lower(nf_numero) like ?', [$like])
                        ->orWhereHas('fornecedor', fn (Builder $f) => $f->whereRaw('lower(nome) like ?', [$like]))));
            })
            ->when(TipoSolicitacao::tryFrom($this->tipo), fn (Builder $q, $t) => $q->where('tipo', $t))
            ->when($this->status === 'em_aberto', fn (Builder $q) => $q->whereIn('status', ['aberta', 'em_andamento', 'em_revisao']))
            ->when(StatusSolicitacao::tryFrom($this->status), fn (Builder $q, $s) => $q->where('status', $s))
            ->when(ctype_digit($this->unidade), fn (Builder $q) => $q->where('unidade_id', (int) $this->unidade))
            ->when($this->dataValida($this->de), fn (Builder $q, $d) => $q->where('created_at', '>=', $d->startOfDay()))
            ->when($this->dataValida($this->ate), fn (Builder $q, $d) => $q->where('created_at', '<=', $d->endOfDay()))
            ->when($this->minhas, fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->where('solicitante_id', $user->id)
                ->orWhereHas('participantes', fn (Builder $p) => $p->where('user_id', $user->id))))
            ->orderBy($ordem, $this->direcao === 'asc' ? 'asc' : 'desc')
            ->orderByDesc('id')
            ->paginate(25);
    }

    private function dataValida(string $data): ?Carbon
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $data) ? Carbon::createFromFormat('Y-m-d', $data) : null;
    }

    public function filtrosAtivos(): bool
    {
        return $this->busca !== '' || $this->tipo !== '' || $this->status !== '' || $this->unidade !== ''
            || $this->de !== '' || $this->ate !== '' || $this->minhas;
    }
}; ?>

<div class="flex flex-col gap-6 p-6 lg:p-8">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">Solicitações</flux:heading>
            <flux:subheading>
                Despesas, boletos, adiantamentos e compras
                @if ($this->unidadeFiltrada)
                    · {{ $this->unidadeFiltrada }}
                @elseif (! $this->veTodas)
                    · {{ auth()->user()->unidade?->nome ?? 'suas solicitações' }}
                @endif
            </flux:subheading>
        </div>
        <flux:button variant="primary" icon="plus" :href="route('solicitacoes.create')" wire:navigate>Nova solicitação</flux:button>
    </div>

    {{-- Filtros --}}
    <div class="grid gap-3 cartao rounded-xl border border-zinc-200 p-4 sm:grid-cols-2 lg:grid-cols-4 dark:border-zinc-700">
        <div class="sm:col-span-2">
            <flux:input wire:model.live.debounce.400ms="busca" icon="magnifying-glass" placeholder="Nº, título, fornecedor, NF..." label="Buscar" clearable />
        </div>

        <flux:select wire:model.live="tipo" label="Tipo">
            <flux:select.option value="">Todos</flux:select.option>
            @foreach (TipoSolicitacao::cases() as $t)
                <flux:select.option value="{{ $t->value }}">{{ $t->label() }}</flux:select.option>
            @endforeach
        </flux:select>

        <flux:select wire:model.live="status" label="Status">
            <flux:select.option value="">Todos</flux:select.option>
            <flux:select.option value="em_aberto">Em aberto (não concluídas)</flux:select.option>
            @foreach (StatusSolicitacao::cases() as $s)
                <flux:select.option value="{{ $s->value }}">{{ $s->label() }}</flux:select.option>
            @endforeach
        </flux:select>

        @if ($this->veTodas)
            <flux:select wire:model.live="unidade" label="Unidade">
                <flux:select.option value="">Todas</flux:select.option>
                @foreach ($this->unidades as $u)
                    <flux:select.option value="{{ $u->id }}">{{ $u->nome }}</flux:select.option>
                @endforeach
            </flux:select>
        @endif

        <flux:input type="date" wire:model.live="de" label="Aberta de" />
        <flux:input type="date" wire:model.live="ate" label="Aberta até" />

        <div class="flex items-center justify-between gap-4 sm:col-span-2 lg:col-span-4">
            <div class="flex flex-wrap items-center gap-4">
                <flux:switch wire:model.live="minhas" label="Só as que eu abri ou participo" align="left" />
                @if (! $this->veTodas && $this->unidadeFiltrada)
                    <flux:badge color="zinc">Unidade: {{ $this->unidadeFiltrada }}
                        <flux:badge.close wire:click="$set('unidade', '')" />
                    </flux:badge>
                @endif
            </div>
            @if ($this->filtrosAtivos())
                <flux:button size="sm" variant="ghost" icon="x-mark" wire:click="limpar">Limpar filtros</flux:button>
            @endif
        </div>
    </div>

    <div class="flex items-center justify-between text-sm text-zinc-500 dark:text-zinc-400">
        <span>{{ number_format($this->solicitacoes->total(), 0, ',', '.') }} solicitação(ões)</span>
        <span wire:loading class="text-zinc-400">Carregando…</span>
    </div>

    <div class="cartao rounded-xl border border-zinc-200 px-4 pb-2 dark:border-zinc-700">
        <flux:table :paginate="$this->solicitacoes">
            <flux:table.columns>
                <flux:table.column sortable :sorted="$ordem === 'id'" :direction="$direcao" wire:click="ordenar('id')">Nº</flux:table.column>
                <flux:table.column sortable :sorted="$ordem === 'titulo'" :direction="$direcao" wire:click="ordenar('titulo')">Solicitação</flux:table.column>
                <flux:table.column>Status</flux:table.column>
                <flux:table.column>Aberta por</flux:table.column>
                <flux:table.column sortable :sorted="$ordem === 'created_at'" :direction="$direcao" wire:click="ordenar('created_at')">Aberta em</flux:table.column>
                <flux:table.column sortable :sorted="$ordem === 'prazo'" :direction="$direcao" wire:click="ordenar('prazo')">Prazo</flux:table.column>
                <flux:table.column sortable :sorted="$ordem === 'concluido_em'" :direction="$direcao" wire:click="ordenar('concluido_em')">Concluída</flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($this->solicitacoes as $s)
                    <flux:table.row :key="$s->id">
                        <flux:table.cell class="whitespace-nowrap font-mono text-xs text-zinc-500">
                            <a href="{{ route('solicitacoes.show', $s) }}" wire:navigate class="hover:underline">{{ $s->numero }}</a>
                        </flux:table.cell>

                        <flux:table.cell class="max-w-sm">
                            <a href="{{ route('solicitacoes.show', $s) }}" wire:navigate class="block truncate font-medium text-zinc-800 hover:underline dark:text-white" title="{{ $s->titulo }}">
                                {{ $s->titulo }}
                            </a>
                            <div class="mt-0.5 flex flex-wrap items-center gap-x-2 text-xs text-zinc-500">
                                <span>{{ $s->unidade->nome }}</span>
                                <span>·</span>
                                <span>{{ $s->tipo->label() }}</span>
                                @if ($s->itens_count)
                                    <span>·</span><span>{{ $s->itens_count }} {{ $s->itens_count === 1 ? 'item' : 'itens' }}</span>
                                @endif
                                @if ($s->anexos_count)
                                    <span>·</span>
                                    <span class="inline-flex items-center gap-0.5"><flux:icon.paper-clip class="size-3" />{{ $s->anexos_count }}</span>
                                @endif
                            </div>
                        </flux:table.cell>

                        <flux:table.cell>
                            <flux:badge size="sm" :color="$s->status->cor()" inset="top bottom">{{ $s->status->label() }}</flux:badge>
                        </flux:table.cell>

                        <flux:table.cell class="max-w-[10rem] truncate" title="{{ $s->solicitante->name }}">{{ $s->solicitante->name }}</flux:table.cell>

                        <flux:table.cell class="whitespace-nowrap">
                            <div>{{ $s->created_at->format('d/m/Y') }}</div>
                            <div class="text-xs text-zinc-500">{{ $s->created_at->format('H:i') }}</div>
                        </flux:table.cell>

                        <flux:table.cell class="whitespace-nowrap">
                            @if ($s->prazo)
                                <span @class(['font-medium text-red-600 dark:text-red-400' => $s->status->emAberto() && $s->prazo->isPast()])>
                                    {{ $s->prazo->format('d/m/Y') }}
                                </span>
                            @else
                                <span class="text-zinc-400">-</span>
                            @endif
                        </flux:table.cell>

                        <flux:table.cell class="max-w-[10rem]">
                            @if ($s->concluido_em)
                                <div class="whitespace-nowrap">{{ $s->concluido_em->format('d/m/Y') }}</div>
                                @if ($s->concluidoPor)
                                    <div class="truncate text-xs text-zinc-500" title="{{ $s->concluidoPor->name }}">{{ $s->concluidoPor->name }}</div>
                                @endif
                            @else
                                <span class="text-zinc-400">-</span>
                            @endif
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="7" class="py-10 text-center text-zinc-500">
                            Nenhuma solicitação encontrada com esses filtros.
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </div>
</div>
