<?php

use App\Models\Solicitacao;
use App\Models\SolicitacaoItem;
use App\Models\Unidade;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

new #[Title('Painel')] class extends Component {
    /** Mês no formato AAAA-MM */
    #[Url]
    public string $mes = '';

    /** Se o campo de mês for apagado, volta para o mês atual. */
    public function updatedMes(): void
    {
        if (! preg_match('/^\d{4}-\d{2}$/', $this->mes)) {
            $this->mes = now()->format('Y-m');
        }
    }

    #[Url(except: '')]
    public string $unidade = '';

    public function mount(): void
    {
        if (! preg_match('/^\d{4}-\d{2}$/', $this->mes)) {
            $this->mes = now()->format('Y-m');
        }
    }

    #[Computed]
    public function inicio(): Carbon
    {
        return $this->mes !== '' ? Carbon::createFromFormat('Y-m-d', $this->mes.'-01')->startOfDay() : now()->startOfMonth();
    }

    #[Computed]
    public function fim(): Carbon
    {
        return $this->inicio->copy()->endOfMonth();
    }

    #[Computed]
    public function unidades(): Collection
    {
        return Unidade::orderBy('nome')->get(['id', 'nome']);
    }

    /** Base: o que o usuário pode ver, filtrado pela unidade escolhida. */
    private function base(): Builder
    {
        return Solicitacao::query()
            ->visivelPara(auth()->user())
            ->when(ctype_digit($this->unidade), fn (Builder $q) => $q->where('unidade_id', (int) $this->unidade));
    }

    #[Computed]
    public function numeros(): array
    {
        [$ini, $fim] = [$this->inicio, $this->fim];

        $concluidas = $this->base()->where('status', 'concluida')->whereBetween('concluido_em', [$ini, $fim])
            ->get(['created_at', 'concluido_em']);
        $horas = $concluidas->map(fn ($s) => $s->created_at->diffInMinutes($s->concluido_em) / 60)->filter(fn ($h) => $h >= 0);

        $doMes = $this->base()->whereBetween('created_at', [$ini, $fim])->select('id');

        return [
            'abertas' => $this->base()->whereBetween('created_at', [$ini, $fim])->count(),
            'concluidas' => $concluidas->count(),
            'em_aberto' => $this->base()->emAberto()->count(),
            'atrasadas' => $this->base()->emAberto()->where('prazo', '<', now())->count(),
            'horas' => $horas->isEmpty() ? null : $horas->avg(),
            'mediana' => $horas->isEmpty() ? null : $horas->median(),
            'valor' => (float) SolicitacaoItem::whereIn('solicitacao_id', $doMes)->sum('valor'),
            'itens_com_valor' => SolicitacaoItem::whereIn('solicitacao_id', $doMes)->whereNotNull('valor')->count(),
            'itens' => SolicitacaoItem::whereIn('solicitacao_id', $doMes)->count(),
        ];
    }

    #[Computed]
    public function porUnidade(): Collection
    {
        [$ini, $fim] = [$this->inicio, $this->fim];
        $nomes = Unidade::pluck('nome', 'id');

        $abertas = $this->base()->whereBetween('created_at', [$ini, $fim])->selectRaw('unidade_id, COUNT(*) AS n')->groupBy('unidade_id')->pluck('n', 'unidade_id');
        $concluidas = $this->base()->where('status', 'concluida')->whereBetween('concluido_em', [$ini, $fim])->selectRaw('unidade_id, COUNT(*) AS n')->groupBy('unidade_id')->pluck('n', 'unidade_id');
        $emAberto = $this->base()->emAberto()->selectRaw('unidade_id, COUNT(*) AS n')->groupBy('unidade_id')->pluck('n', 'unidade_id');

        return $abertas->keys()->concat($concluidas->keys())->concat($emAberto->keys())->unique()
            ->map(fn ($id) => (object) [
                'nome' => $nomes[$id] ?? '?',
                'abertas' => (int) ($abertas[$id] ?? 0),
                'concluidas' => (int) ($concluidas[$id] ?? 0),
                'em_aberto' => (int) ($emAberto[$id] ?? 0),
            ])
            ->sortByDesc('abertas')->values();
    }

    /** Solicitações em aberto por responsável (quem tem que agir). */
    #[Computed]
    public function pendenciasPorPessoa(): Collection
    {
        $abertas = $this->base()->emAberto()
            ->with('participantes.usuario:id,name')
            ->get(['id', 'prazo', 'created_at']);

        $linhas = [];
        foreach ($abertas as $s) {
            $responsaveis = $s->participantes->where('papel', 'responsavel');
            $nomes = $responsaveis->isEmpty() ? ['— sem responsável'] : $responsaveis->map(fn ($p) => $p->usuario->name)->all();
            foreach (array_unique($nomes) as $nome) {
                $l = $linhas[$nome] ??= (object) ['nome' => $nome, 'total' => 0, 'atrasadas' => 0, 'mais_antiga' => null];
                $l->total++;
                if ($s->prazo && $s->prazo->isPast()) {
                    $l->atrasadas++;
                }
                if (! $l->mais_antiga || $s->created_at->lt($l->mais_antiga)) {
                    $l->mais_antiga = $s->created_at;
                }
            }
        }

        return collect($linhas)->sortByDesc('total')->values();
    }

    #[Computed]
    public function conclusoesPorPessoa(): Collection
    {
        return $this->base()->where('status', 'concluida')->whereBetween('concluido_em', [$this->inicio, $this->fim])
            ->whereNotNull('concluido_por')
            ->selectRaw('concluido_por, COUNT(*) AS n')->groupBy('concluido_por')
            ->with('concluidoPor:id,name')
            ->orderByDesc('n')
            ->get()
            ->map(fn ($r) => (object) ['nome' => $r->concluidoPor?->name ?? '?', 'n' => (int) $r->n]);
    }

    /** Abertas e concluídas nos 12 meses até o mês escolhido. */
    #[Computed]
    public function meses(): Collection
    {
        $fim = $this->fim;
        $ini = $this->inicio->copy()->subMonths(11)->startOfMonth();

        $abertas = $this->base()->whereBetween('created_at', [$ini, $fim])->pluck('created_at')
            ->countBy(fn ($d) => $d->format('Y-m'));
        $concluidas = $this->base()->where('status', 'concluida')->whereBetween('concluido_em', [$ini, $fim])->pluck('concluido_em')
            ->countBy(fn ($d) => $d->format('Y-m'));

        return collect(range(0, 11))->map(function ($i) use ($ini, $abertas, $concluidas) {
            $m = $ini->copy()->addMonths($i);

            return (object) [
                'chave' => $m->format('Y-m'),
                'rotulo' => ucfirst($m->translatedFormat('M/y')),
                'abertas' => $abertas[$m->format('Y-m')] ?? 0,
                'concluidas' => $concluidas[$m->format('Y-m')] ?? 0,
            ];
        });
    }

    public function horas(?float $h): string
    {
        if ($h === null) {
            return '-';
        }

        return $h >= 48 ? number_format($h / 24, 1, ',', '.').' dias' : number_format($h, 0, ',', '.').' h';
    }
}; ?>

@php
    $n = $this->numeros;
    $nomeMes = ucfirst($this->inicio->translatedFormat('F \d\e Y'));
@endphp

<div class="painel flex flex-col gap-6 p-6 lg:p-8">
    <style>
        .painel { --serie-1: #257de0; --trilho: #e5e5e5; }
        .dark .painel { --serie-1: #338ced; --trilho: #404040; }
        .painel .barra { height: 12px; background: var(--serie-1); border-radius: 0 4px 4px 0; min-width: 2px; }
    </style>

    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">Painel</flux:heading>
            <flux:subheading>{{ $nomeMes }}@if (! auth()->user()->eGestor()) · solicitações que você pode ver @endif</flux:subheading>
        </div>
        <div class="flex flex-wrap items-end gap-3">
            <flux:input type="month" wire:model.live="mes" label="Mês" :max="now()->format('Y-m')" />
            @if (auth()->user()->eGestor())
                <flux:select wire:model.live="unidade" label="Unidade">
                    <flux:select.option value="">Todas</flux:select.option>
                    @foreach ($this->unidades as $u)
                        <flux:select.option value="{{ $u->id }}">{{ $u->nome }}</flux:select.option>
                    @endforeach
                </flux:select>
            @endif
        </div>
    </div>

    {{-- Números do mês --}}
    <section class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3" aria-label="Números do mês">
        @foreach ([
            ['Abertas no mês', number_format($n['abertas'], 0, ',', '.'), null],
            ['Concluídas no mês', number_format($n['concluidas'], 0, ',', '.'), null],
            ['Em aberto agora', number_format($n['em_aberto'], 0, ',', '.'), null],
            ['Atrasadas agora', number_format($n['atrasadas'], 0, ',', '.'), $n['atrasadas'] > 0 ? 'atraso' : null],
            ['Tempo até concluir (mediana)', $this->horas($n['mediana']), 'Média: '.$this->horas($n['horas'])],
            ['Valor dos itens abertos no mês', 'R$ '.number_format($n['valor'], 2, ',', '.'), $n['itens'] ? "{$n['itens_com_valor']} de {$n['itens']} itens com valor" : null],
        ] as [$rotulo, $valor, $nota])
            <div class="cartao rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                <div class="text-sm text-zinc-500 dark:text-zinc-400">{{ $rotulo }}</div>
                <div class="mt-1 whitespace-nowrap text-2xl font-semibold tabular-nums text-zinc-800 dark:text-white">{{ $valor }}</div>
                @if ($nota === 'atraso')
                    <div class="mt-1 flex items-center gap-1 text-xs text-red-700 dark:text-red-400">
                        <flux:icon.exclamation-triangle variant="micro" /> Prazo vencido
                    </div>
                @elseif ($nota)
                    <div class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ $nota }}</div>
                @endif
            </div>
        @endforeach
    </section>

    <div class="grid gap-6 xl:grid-cols-2">
        {{-- Por unidade --}}
        <section class="cartao rounded-xl border border-zinc-200 p-5 dark:border-zinc-700">
            <flux:heading size="lg" class="mb-3">Por unidade</flux:heading>
            @php $maxU = max(1, $this->porUnidade->max('abertas') ?? 1); @endphp
            @if ($this->porUnidade->isEmpty())
                <flux:text>Nenhuma solicitação no período.</flux:text>
            @else
                <table class="w-full text-sm">
                    <thead class="text-left text-xs text-zinc-500">
                        <tr><th class="py-1 font-medium">Unidade</th><th class="w-2/5 py-1 font-medium">Abertas no mês</th><th class="py-1 text-right font-medium">Concluídas</th><th class="py-1 text-right font-medium">Em aberto</th></tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                        @foreach ($this->porUnidade as $l)
                            <tr title="{{ $l->nome }}: {{ $l->abertas }} abertas, {{ $l->concluidas }} concluídas no mês, {{ $l->em_aberto }} em aberto">
                                <td class="py-2 pr-2">{{ $l->nome }}</td>
                                <td class="py-2 pr-2">
                                    <div class="flex items-center gap-2">
                                        @if ($l->abertas)<div class="barra" style="width: {{ round($l->abertas / $maxU * 80, 1) }}%"></div>@endif
                                        <span class="tabular-nums">{{ $l->abertas }}</span>
                                    </div>
                                </td>
                                <td class="py-2 text-right tabular-nums">{{ $l->concluidas }}</td>
                                <td class="py-2 text-right tabular-nums">{{ $l->em_aberto }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </section>

        {{-- Últimos 12 meses --}}
        <section class="cartao rounded-xl border border-zinc-200 p-5 dark:border-zinc-700">
            <flux:heading size="lg" class="mb-3">Últimos 12 meses</flux:heading>
            @php $maxM = max(1, $this->meses->max('abertas')); @endphp
            <table class="w-full text-sm">
                <thead class="text-left text-xs text-zinc-500">
                    <tr><th class="py-1 font-medium">Mês</th><th class="w-3/5 py-1 font-medium">Abertas</th><th class="py-1 text-right font-medium">Concluídas</th></tr>
                </thead>
                <tbody>
                    @foreach ($this->meses as $m)
                        <tr title="{{ $m->rotulo }}: {{ $m->abertas }} abertas, {{ $m->concluidas }} concluídas" @class(['font-semibold' => $m->chave === $this->inicio->format('Y-m')])>
                            <td class="py-1 pr-2 whitespace-nowrap">{{ $m->rotulo }}</td>
                            <td class="py-1 pr-2">
                                <div class="flex items-center gap-2">
                                    @if ($m->abertas)<div class="barra" style="width: {{ round($m->abertas / $maxM * 85, 1) }}%"></div>@endif
                                    <span class="tabular-nums">{{ $m->abertas }}</span>
                                </div>
                            </td>
                            <td class="py-1 text-right tabular-nums">{{ $m->concluidas }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </section>

        {{-- Pendências por pessoa --}}
        <section class="cartao rounded-xl border border-zinc-200 p-5 dark:border-zinc-700">
            <flux:heading size="lg">Pendências por responsável</flux:heading>
            <flux:text class="mb-3 text-sm">Solicitações em aberto agora. Uma solicitação com dois responsáveis conta para os dois.</flux:text>
            @php $maxP = max(1, $this->pendenciasPorPessoa->max('total') ?? 1); @endphp
            @if ($this->pendenciasPorPessoa->isEmpty())
                <flux:text>Nenhuma pendência.</flux:text>
            @else
                <table class="w-full text-sm">
                    <thead class="text-left text-xs text-zinc-500">
                        <tr><th class="py-1 font-medium">Pessoa</th><th class="w-2/5 py-1 font-medium">Em aberto</th><th class="py-1 text-right font-medium">Atrasadas</th><th class="py-1 text-right font-medium">Mais antiga</th></tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                        @foreach ($this->pendenciasPorPessoa as $l)
                            <tr>
                                <td class="py-2 pr-2">{{ $l->nome }}</td>
                                <td class="py-2 pr-2">
                                    <div class="flex items-center gap-2">
                                        <div class="barra" style="width: {{ round($l->total / $maxP * 80, 1) }}%"></div>
                                        <span class="tabular-nums">{{ $l->total }}</span>
                                    </div>
                                </td>
                                <td class="py-2 text-right tabular-nums">
                                    @if ($l->atrasadas)
                                        <span class="inline-flex items-center gap-1 text-red-700 dark:text-red-400"><flux:icon.exclamation-triangle variant="micro" />{{ $l->atrasadas }}</span>
                                    @else
                                        0
                                    @endif
                                </td>
                                <td class="py-2 text-right whitespace-nowrap text-zinc-600 dark:text-zinc-300">{{ $l->mais_antiga?->diffForHumans(short: true) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </section>

        {{-- Quem concluiu --}}
        <section class="cartao rounded-xl border border-zinc-200 p-5 dark:border-zinc-700">
            <flux:heading size="lg" class="mb-3">Concluídas no mês, por pessoa</flux:heading>
            @php $maxC = max(1, $this->conclusoesPorPessoa->max('n') ?? 1); @endphp
            @if ($this->conclusoesPorPessoa->isEmpty())
                <flux:text>Nenhuma conclusão no período.</flux:text>
            @else
                <table class="w-full text-sm">
                    <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                        @foreach ($this->conclusoesPorPessoa as $l)
                            <tr>
                                <td class="py-2 pr-2">{{ $l->nome }}</td>
                                <td class="w-3/5 py-2">
                                    <div class="flex items-center gap-2">
                                        <div class="barra" style="width: {{ round($l->n / $maxC * 85, 1) }}%"></div>
                                        <span class="tabular-nums">{{ $l->n }}</span>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </section>
    </div>
</div>
