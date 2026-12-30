<?php

use App\Enums\StatusSolicitacao;
use App\Models\Solicitacao;
use App\Models\Unidade;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

new #[Title('Início')] class extends Component {
    /** Filtro das pendências: todas | abri | responsavel | atribuido */
    #[Url(except: 'todas')]
    public string $papel = 'todas';

    #[Computed]
    public function unidades(): Collection
    {
        $user = auth()->user();
        $abertas = StatusSolicitacao::valoresEmAberto();
        $inicioMes = now()->startOfMonth();

        $numeros = Solicitacao::query()
            ->visivelPara($user)
            ->selectRaw('unidade_id')
            ->selectRaw('SUM(CASE WHEN status IN (?, ?, ?) THEN 1 ELSE 0 END) AS em_aberto', $abertas)
            ->selectRaw('SUM(CASE WHEN status IN (?, ?, ?) AND prazo < ? THEN 1 ELSE 0 END) AS atrasadas', [...$abertas, now()])
            ->selectRaw('SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END) AS no_mes', [$inicioMes])
            ->selectRaw('MAX(created_at) AS ultima')
            ->groupBy('unidade_id')
            ->get()
            ->keyBy('unidade_id');

        // Solicitante: a própria unidade (e as do mesmo grupo) e as unidades onde tem solicitações visíveis
        $ids = $user->eGestor()
            ? Unidade::where('ativo', true)->pluck('id')
            : $numeros->keys()->concat($user->unidadesVisiveis())->filter()->unique();

        return Unidade::whereIn('id', $ids)->orderBy('nome')->get()->map(function (Unidade $u) use ($numeros) {
            $n = $numeros->get($u->id);
            $u->em_aberto = (int) ($n->em_aberto ?? 0);
            $u->atrasadas = (int) ($n->atrasadas ?? 0);
            $u->no_mes = (int) ($n->no_mes ?? 0);
            $u->ultima = $n?->ultima ? \Illuminate\Support\Carbon::parse($n->ultima) : null;

            return $u;
        });
    }

    #[Computed]
    public function pendencias(): Collection
    {
        $user = auth()->user();

        return Solicitacao::query()
            ->pendentesDe($user)
            ->when($this->papel === 'abri', fn (Builder $q) => $q->where('solicitante_id', $user->id))
            ->when(in_array($this->papel, ['responsavel', 'atribuido'], true), fn (Builder $q) => $q
                ->whereHas('participantes', fn (Builder $p) => $p->where('user_id', $user->id)->where('papel', $this->papel)))
            ->with(['unidade:id,nome', 'solicitante:id,name', 'participantes:id,solicitacao_id,user_id,papel'])
            ->withCount(['itens', 'itens as itens_pendentes_count' => fn (Builder $q) => $q->where('concluido', false)])
            ->withSum(['itens as valor_pendente' => fn (Builder $q) => $q->where('concluido', false)], 'valor')
            ->orderByRaw('CASE WHEN prazo IS NULL THEN 1 ELSE 0 END')
            ->orderBy('prazo')
            ->orderByDesc('created_at')
            ->limit(200)
            ->get();
    }

    #[Computed]
    public function contagemPorPapel(): array
    {
        $user = auth()->user();
        $base = fn () => Solicitacao::query()->pendentesDe($user);

        return [
            'todas' => $base()->count(),
            'abri' => $base()->where('solicitante_id', $user->id)->count(),
            'responsavel' => $base()->whereHas('participantes', fn ($p) => $p->where('user_id', $user->id)->where('papel', 'responsavel'))->count(),
            'atribuido' => $base()->whereHas('participantes', fn ($p) => $p->where('user_id', $user->id)->where('papel', 'atribuido'))->count(),
        ];
    }

    /** Como o usuário está ligado à solicitação. */
    public function vinculos(Solicitacao $s): array
    {
        $id = auth()->id();
        $v = [];
        if ($s->solicitante_id === $id) {
            $v[] = 'Você abriu';
        }
        foreach ($s->participantes->where('user_id', $id) as $p) {
            $v[] = $p->papel === 'responsavel' ? 'Responsável' : 'Atribuído';
        }

        return array_values(array_unique($v));
    }
}; ?>

<div class="flex flex-col gap-8 p-6 lg:p-8">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">Olá, {{ str(auth()->user()->name)->before(' ') }}</flux:heading>
            <flux:subheading>Unidades e o que está pendente com você</flux:subheading>
        </div>
        <flux:button variant="primary" icon="plus" :href="route('solicitacoes.create')" wire:navigate>Nova solicitação</flux:button>
    </div>

    {{-- Unidades --}}
    <section aria-labelledby="titulo-unidades">
        <flux:heading size="lg" id="titulo-unidades" class="mb-3">Unidades</flux:heading>

        @if ($this->unidades->isEmpty())
            <flux:text>Você ainda não está ligado a nenhuma unidade. Fale com um administrador.</flux:text>
        @else
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
                @foreach ($this->unidades as $u)
                    <a href="{{ route('solicitacoes.index', ['unidade' => $u->id]) }}" wire:navigate wire:key="un-{{ $u->id }}"
                       class="group flex flex-col gap-3 cartao rounded-xl border border-zinc-200 p-4 transition hover:border-zinc-400 hover:bg-zinc-50 dark:border-zinc-700 dark:hover:border-zinc-500 dark:hover:bg-zinc-900">
                        <div class="flex items-center justify-between gap-2">
                            <span class="flex items-center gap-2 font-semibold text-zinc-800 dark:text-white">
                                <flux:icon.building-storefront class="size-5 text-zinc-400" />
                                {{ $u->nome }}
                            </span>
                            <flux:icon.chevron-right class="size-4 text-zinc-300 group-hover:text-zinc-500" />
                        </div>
                        <dl class="grid grid-cols-3 gap-2 text-center">
                            <div>
                                <dt class="text-xs text-zinc-500">Em aberto</dt>
                                <dd class="text-lg font-semibold tabular-nums">{{ $u->em_aberto }}</dd>
                            </div>
                            <div>
                                <dt class="text-xs text-zinc-500">Atrasadas</dt>
                                <dd @class(['text-lg font-semibold tabular-nums', 'text-red-600 dark:text-red-400' => $u->atrasadas > 0])>{{ $u->atrasadas }}</dd>
                            </div>
                            <div>
                                <dt class="text-xs text-zinc-500">No mês</dt>
                                <dd class="text-lg font-semibold tabular-nums">{{ $u->no_mes }}</dd>
                            </div>
                        </dl>
                        <div class="text-xs text-zinc-500">
                            {{ $u->ultima ? 'Última solicitação em '.$u->ultima->format('d/m/Y') : 'Nenhuma solicitação ainda' }}
                        </div>
                    </a>
                @endforeach
            </div>
        @endif
    </section>

    {{-- Pendências --}}
    <section aria-labelledby="titulo-pendencias" class="flex flex-col gap-3">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <flux:heading size="lg" id="titulo-pendencias">Suas pendências</flux:heading>
                <flux:text class="text-sm">Solicitações em aberto que você abriu ou em que é responsável ou atribuído.</flux:text>
            </div>
            <flux:radio.group wire:model.live="papel" variant="segmented" size="sm">
                <flux:radio value="todas" label="Todas ({{ $this->contagemPorPapel['todas'] }})" />
                <flux:radio value="abri" label="Abri ({{ $this->contagemPorPapel['abri'] }})" />
                <flux:radio value="responsavel" label="Responsável ({{ $this->contagemPorPapel['responsavel'] }})" />
                <flux:radio value="atribuido" label="Atribuído ({{ $this->contagemPorPapel['atribuido'] }})" />
            </flux:radio.group>
        </div>

        @if ($this->pendencias->isEmpty())
            <div class="cartao rounded-xl border border-dashed border-zinc-300 p-8 text-center dark:border-zinc-600">
                <flux:icon.check-circle class="mx-auto mb-2 size-8 text-green-600 dark:text-green-400" />
                <flux:text>Nada pendente por aqui.</flux:text>
            </div>
        @else
            <ul class="divide-y divide-zinc-200 cartao rounded-xl border border-zinc-200 dark:divide-zinc-700 dark:border-zinc-700">
                @foreach ($this->pendencias as $s)
                    @php $atrasada = $s->prazo && $s->prazo->isPast(); @endphp
                    <li wire:key="pd-{{ $s->id }}">
                        <a href="{{ route('solicitacoes.show', $s) }}" wire:navigate class="flex flex-col gap-2 p-4 hover:bg-zinc-50 sm:flex-row sm:items-center sm:gap-4 dark:hover:bg-zinc-900">
                            <div class="min-w-0 flex-1">
                                <div class="flex items-center gap-2">
                                    <span class="font-mono text-xs text-zinc-500">{{ $s->numero }}</span>
                                    <span class="truncate font-medium text-zinc-800 dark:text-white" title="{{ $s->titulo }}">{{ $s->titulo }}</span>
                                </div>
                                <div class="mt-1 flex flex-wrap items-center gap-1.5 text-xs text-zinc-500">
                                    <flux:badge size="sm" :color="$s->status->cor()">{{ $s->status->label() }}</flux:badge>
                                    <flux:badge size="sm" color="zinc" :icon="$s->tipo->icone()">{{ $s->tipo->label() }}</flux:badge>
                                    <span>{{ $s->unidade->nome }}</span>
                                    <span>·</span>
                                    <span>aberta por {{ $s->solicitante->name }} em {{ $s->created_at->format('d/m/Y') }}</span>
                                    @foreach ($this->vinculos($s) as $v)
                                        <flux:badge size="sm" color="sky">{{ $v }}</flux:badge>
                                    @endforeach
                                </div>
                            </div>
                            <div class="flex shrink-0 items-center gap-6 text-sm sm:text-right">
                                @if ($s->itens_count)
                                    <div>
                                        <div class="text-xs text-zinc-500">Itens pendentes</div>
                                        <div class="tabular-nums">{{ $s->itens_pendentes_count }} de {{ $s->itens_count }}</div>
                                    </div>
                                @endif
                                @if ($s->valor_pendente)
                                    <div>
                                        <div class="text-xs text-zinc-500">Valor pendente</div>
                                        <div class="tabular-nums">R$ {{ number_format((float) $s->valor_pendente, 2, ',', '.') }}</div>
                                    </div>
                                @endif
                                <div class="min-w-[5.5rem]">
                                    <div class="text-xs text-zinc-500">Prazo</div>
                                    <div @class(['tabular-nums', 'font-semibold text-red-600 dark:text-red-400' => $atrasada])>
                                        {{ $s->prazo?->format('d/m/Y') ?? 'Sem prazo' }}
                                    </div>
                                </div>
                            </div>
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif

        @if (auth()->user()->eGestor())
            <div>
                <flux:button size="sm" variant="ghost" icon="inbox-stack" :href="route('solicitacoes.index', ['status' => 'em_aberto'])" wire:navigate>
                    Ver todas as solicitações em aberto
                </flux:button>
            </div>
        @endif
    </section>
</div>
