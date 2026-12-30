<?php

use App\Models\Solicitacao;
use Flux\Flux;
use App\Models\SolicitacaoItem;
use App\Services\FluxoSolicitacao;
use App\Support\Arquivos;
use App\Support\TextoRico;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

new class extends Component {
    use WithFileUploads;

    public Solicitacao $solicitacao;

    // Comentário
    public string $mensagem = '';
    public array $arquivosComentario = [];
    public ?int $respondendoA = null;

    // Anexos avulsos
    public array $novosAnexos = [];

    // Reabrir / cancelar
    public string $motivo = '';

    public function mount(Solicitacao $solicitacao): void
    {
        $this->authorize('view', $solicitacao);
        $this->solicitacao = $solicitacao;
        $this->carregar();

        // Abriu a solicitação: as notificações dela deixam de contar no sino
        auth()->user()->unreadNotifications()
            ->where('data->solicitacao', (string) $solicitacao->id)
            ->update(['read_at' => now()]);
    }

    private function carregar(): void
    {
        $this->solicitacao->refresh()->load([
            'unidade:id,nome',
            'solicitante:id,name,foto',
            'concluidoPor:id,name,foto',
            'itens.fornecedor:id,nome',
            'itens.centroCusto:id,nome',
            'itens.concluidoPor:id,name',
            'participantes.usuario:id,name,foto',
            'anexos.enviadoPor:id,name',
        ]);
        unset($this->guids, $this->anexosPrincipais, $this->linhaDoTempo, $this->totalItens);
    }

    public function rendering($view): void
    {
        $view->title($this->solicitacao->numero.' · '.str($this->solicitacao->titulo)->limit(60));
    }

    // ---- Ações -----------------------------------------------------------

    public function iniciar(FluxoSolicitacao $fluxo): void
    {
        $this->authorize('iniciar', $this->solicitacao);
        $fluxo->iniciar($this->solicitacao, auth()->user());
        $this->carregar();
    }

    public function concluir(FluxoSolicitacao $fluxo): void
    {
        $this->authorize('concluir', $this->solicitacao);
        $fluxo->concluir($this->solicitacao, auth()->user());
        $this->carregar();
    }

    public function alternarItem(int $itemId, FluxoSolicitacao $fluxo): void
    {
        $this->authorize('atender', $this->solicitacao);
        $item = SolicitacaoItem::where('solicitacao_id', $this->solicitacao->id)->findOrFail($itemId);
        $fluxo->alternarItem($item, auth()->user());
        $this->carregar();
    }

    public function reabrir(FluxoSolicitacao $fluxo): void
    {
        $this->authorize('reabrir', $this->solicitacao);
        $this->validate(['motivo' => ['nullable', 'string', 'max:1000']]);
        $fluxo->reabrir($this->solicitacao, auth()->user(), $this->motivo);
        $this->reset('motivo');
        Flux::modal('reabrir')->close();
        $this->carregar();
    }

    public function cancelar(FluxoSolicitacao $fluxo): void
    {
        $this->authorize('cancelar', $this->solicitacao);
        $this->validate(['motivo' => ['required', 'string', 'max:1000']], attributes: ['motivo' => 'motivo']);
        $fluxo->cancelar($this->solicitacao, auth()->user(), $this->motivo);
        $this->reset('motivo');
        Flux::modal('cancelar')->close();
        $this->carregar();
    }

    public function excluir(FluxoSolicitacao $fluxo)
    {
        $this->authorize('excluir', $this->solicitacao);
        $numero = $this->solicitacao->numero;
        $fluxo->excluir($this->solicitacao);
        session()->flash('sucesso', "Solicitação {$numero} excluída.");

        return $this->redirectRoute('solicitacoes.index', navigate: true);
    }

    public function responder(int $comentarioId): void
    {
        $this->respondendoA = $comentarioId;
    }

    public function comentar(FluxoSolicitacao $fluxo): void
    {
        $this->authorize('comentar', $this->solicitacao);
        $this->validate([
            'mensagem' => ['required_without:arquivosComentario', 'nullable', 'string', 'max:10000'],
            'arquivosComentario' => ['array', 'max:20'],
            'arquivosComentario.*' => ['file', 'max:'.Arquivos::MAX_KB, 'mimes:'.Arquivos::EXTENSOES],
        ], [
            'mensagem.required_without' => 'Escreva um comentário ou anexe um arquivo.',
        ], ['arquivosComentario.*' => 'anexo']);

        $fluxo->comentar($this->solicitacao, auth()->user(), $this->mensagem, array_values($this->arquivosComentario), $this->respondendoA);
        $this->reset('mensagem', 'arquivosComentario', 'respondendoA');
        $this->carregar();
    }

    public function anexar(FluxoSolicitacao $fluxo): void
    {
        $this->authorize('comentar', $this->solicitacao);
        $this->validate([
            'novosAnexos' => ['required', 'array', 'max:30'],
            'novosAnexos.*' => ['file', 'max:'.Arquivos::MAX_KB, 'mimes:'.Arquivos::EXTENSOES],
        ], [], ['novosAnexos' => 'anexos', 'novosAnexos.*' => 'anexo']);

        $fluxo->anexar($this->solicitacao, auth()->user(), array_values($this->novosAnexos));
        $this->reset('novosAnexos');
        $this->carregar();
    }

    // ---- Dados da tela -----------------------------------------------------

    /** legado_file_guid → id do anexo, para as imagens embutidas no texto do HumHub */
    #[Computed]
    public function guids(): array
    {
        return $this->solicitacao->anexos->whereNotNull('legado_file_guid')->pluck('id', 'legado_file_guid')->all();
    }

    #[Computed]
    public function anexosPrincipais(): Collection
    {
        return $this->solicitacao->anexos->whereNull('comentario_id')->whereNull('item_id')->sortBy('created_at')->values();
    }

    /** Eventos do histórico + comentários (com respostas), em ordem cronológica. */
    #[Computed]
    public function linhaDoTempo(): Collection
    {
        $anexosPorComentario = $this->solicitacao->anexos->whereNotNull('comentario_id')->groupBy('comentario_id');

        $comentarios = $this->solicitacao->comentarios()
            ->whereNull('parent_id')
            ->with(['autor:id,name,foto', 'respostas.autor:id,name,foto'])
            ->get()
            ->map(fn ($c) => [
                'tipo' => 'comentario',
                'data' => $c->created_at,
                'comentario' => $c,
                'anexos' => $anexosPorComentario->get($c->id, collect()),
                'respostas' => $c->respostas->map(fn ($r) => [
                    'comentario' => $r,
                    'anexos' => $anexosPorComentario->get($r->id, collect()),
                ]),
            ]);

        $eventos = $this->solicitacao->historico()
            ->where('acao', '!=', 'comentada')
            ->with('usuario:id,name,foto')
            ->get()
            ->map(fn ($h) => ['tipo' => 'evento', 'data' => $h->created_at, 'evento' => $h]);

        return $eventos->concat($comentarios)->sortBy(fn ($i) => $i['data']->timestamp)->values();
    }

    #[Computed]
    public function totalItens(): ?float
    {
        $valores = $this->solicitacao->itens->whereNotNull('valor');

        return $valores->isEmpty() ? null : (float) $valores->sum('valor');
    }

    public function texto(?string $markdown)
    {
        return TextoRico::render($markdown, $this->guids);
    }
}; ?>

@php
    $s = $solicitacao;
    $user = auth()->user();
    $podeAtender = $user->can('atender', $s);
    $iconeEvento = [
        'criada' => 'plus-circle', 'iniciada' => 'play-circle', 'concluida' => 'check-circle',
        'reaberta' => 'arrow-uturn-left', 'revisada' => 'eye', 'editada' => 'pencil-square',
        'item_concluido' => 'check', 'item_reaberto' => 'minus-circle', 'anexo_incluido' => 'paper-clip',
        'cancelada' => 'x-circle',
    ];
    $corEvento = [
        'concluida' => 'text-green-600 dark:text-green-400', 'reaberta' => 'text-amber-600 dark:text-amber-400',
        'cancelada' => 'text-red-600 dark:text-red-400',
    ];
    $nomesCampos = [
        'tipo' => 'tipo', 'unidade_id' => 'unidade', 'titulo' => 'título', 'descricao' => 'descrição',
        'prazo' => 'prazo', 'itens' => 'itens', 'anexos' => 'anexos',
    ];
@endphp

<div class="flex flex-col gap-6 p-6 lg:p-8">
    {{-- Cabeçalho --}}
    <div class="flex flex-col gap-3">
        <flux:breadcrumbs>
            <flux:breadcrumbs.item :href="route('solicitacoes.index')" wire:navigate>Solicitações</flux:breadcrumbs.item>
            <flux:breadcrumbs.item>{{ $s->numero }}</flux:breadcrumbs.item>
        </flux:breadcrumbs>

        @if (session('sucesso'))
            <flux:callout variant="success" icon="check-circle" :heading="session('sucesso')" />
        @endif

        <div class="flex flex-wrap items-start justify-between gap-4">
            <div class="min-w-0">
                <flux:heading size="xl" level="1" class="break-words">{{ $s->titulo }}</flux:heading>
                <div class="mt-2 flex flex-wrap items-center gap-2 text-sm text-zinc-500">
                    <flux:badge :color="$s->status->cor()">{{ $s->status->label() }}</flux:badge>
                    <flux:badge color="zinc" :icon="$s->tipo->icone()">{{ $s->tipo->label() }}</flux:badge>
                    <flux:badge color="zinc" icon="building-storefront">{{ $s->unidade->nome }}</flux:badge>
                    <span class="font-mono text-xs">{{ $s->numero }}</span>
                </div>
            </div>

            {{-- Ações --}}
            <div class="flex flex-wrap items-center gap-2">
                @can('iniciar', $s)
                    <flux:button icon="play" wire:click="iniciar">Iniciar</flux:button>
                @endcan
                @can('concluir', $s)
                    @if ($s->status === \App\Enums\StatusSolicitacao::EmRevisao)
                        <flux:button variant="primary" icon="check-badge" wire:click="concluir"
                                     wire:confirm="Aprovar a revisão e concluir a solicitação?">
                            Aprovar
                        </flux:button>
                    @else
                        <flux:button variant="primary" icon="check" wire:click="concluir"
                                     wire:confirm="{{ $s->requer_revisao ? 'Concluir o atendimento e enviar para revisão? Os itens ainda pendentes serão marcados como concluídos.' : 'Concluir a solicitação? Os itens ainda pendentes serão marcados como concluídos.' }}">
                            {{ $s->requer_revisao ? 'Concluir e enviar para revisão' : 'Concluir' }}
                        </flux:button>
                    @endif
                @endcan
                @can('reabrir', $s)
                    <flux:modal.trigger name="reabrir">
                        <flux:button icon="arrow-uturn-left">{{ $s->status === \App\Enums\StatusSolicitacao::EmRevisao ? 'Devolver' : 'Reabrir' }}</flux:button>
                    </flux:modal.trigger>
                @endcan
                @if ($user->can('editar', $s) || $user->can('cancelar', $s) || $user->can('excluir', $s))
                    <flux:dropdown align="end">
                        <flux:button icon="ellipsis-horizontal" aria-label="Mais ações" />
                        <flux:menu>
                            @can('editar', $s)
                                <flux:menu.item icon="pencil-square" :href="route('solicitacoes.edit', $s)" wire:navigate>Editar</flux:menu.item>
                            @endcan
                            @can('cancelar', $s)
                                <flux:modal.trigger name="cancelar">
                                    <flux:menu.item icon="x-circle">Cancelar solicitação</flux:menu.item>
                                </flux:modal.trigger>
                            @endcan
                            @can('excluir', $s)
                                <flux:menu.separator />
                                <flux:menu.item icon="trash" variant="danger" wire:click="excluir"
                                                wire:confirm="Excluir definitivamente a solicitação {{ $s->numero }}, com itens, comentários, histórico e anexos? Não dá para desfazer.">
                                    Excluir
                                </flux:menu.item>
                            @endcan
                        </flux:menu>
                    </flux:dropdown>
                @endif
            </div>
        </div>
    </div>

    <div class="grid gap-6 lg:grid-cols-3">
        {{-- Coluna principal --}}
        <div class="flex min-w-0 flex-col gap-6 lg:col-span-2">
            @if (trim((string) $s->descricao) !== '')
                <section class="cartao rounded-xl border border-zinc-200 p-5 dark:border-zinc-700">
                    <flux:heading size="lg" class="mb-3">Descrição</flux:heading>
                    <div class="texto-rico">{{ $this->texto($s->descricao) }}</div>
                </section>
            @endif

            {{-- Itens --}}
            <section class="cartao rounded-xl border border-zinc-200 p-5 dark:border-zinc-700">
                <div class="mb-3 flex items-center justify-between">
                    <flux:heading size="lg">Itens <span class="text-zinc-400">({{ $s->itens->count() }})</span></flux:heading>
                    @if ($s->itens->isNotEmpty())
                        <span class="text-sm text-zinc-500">{{ $s->itens->where('concluido', true)->count() }} de {{ $s->itens->count() }} concluídos</span>
                    @endif
                </div>

                @if ($s->itens->isEmpty())
                    <flux:text>Nenhum item cadastrado.</flux:text>
                @else
                    <flux:table>
                        <flux:table.columns>
                            <flux:table.column class="w-8"><span class="sr-only">Concluído</span></flux:table.column>
                            <flux:table.column>Fornecedor / descrição</flux:table.column>
                            <flux:table.column>NF</flux:table.column>
                            <flux:table.column>Vencimento</flux:table.column>
                            <flux:table.column align="end">Valor</flux:table.column>
                        </flux:table.columns>
                        <flux:table.rows>
                            @foreach ($s->itens as $item)
                                @php
                                    $anexosItem = $s->anexos->where('item_id', $item->id);
                                    $dicaConclusao = $item->concluido
                                        ? 'Concluído'.($item->concluidoPor ? ' por '.$item->concluidoPor->name : '').($item->concluido_em ? ' em '.$item->concluido_em->format('d/m/Y H:i') : '')
                                        : 'Pendente';
                                @endphp
                                <flux:table.row :key="'item-'.$item->id">
                                    <flux:table.cell>
                                        @if ($podeAtender)
                                            <button type="button" wire:click="alternarItem({{ $item->id }})" wire:loading.attr="disabled"
                                                    class="rounded-full focus:outline-none focus-visible:ring-2 focus-visible:ring-accent"
                                                    title="{{ $item->concluido ? 'Desmarcar' : 'Marcar como concluído' }}"
                                                    aria-label="{{ $item->concluido ? 'Desmarcar' : 'Marcar como concluído' }}: {{ $item->nomeFornecedor() }}">
                                                @if ($item->concluido)
                                                    <flux:icon.check-circle variant="solid" class="size-6 text-green-600 dark:text-green-400" />
                                                @else
                                                    <span class="block size-6 rounded-full border-2 border-zinc-300 hover:border-green-500 dark:border-zinc-500"></span>
                                                @endif
                                            </button>
                                        @else
                                            <span title="{{ $dicaConclusao }}">
                                                @if ($item->concluido)
                                                    <flux:icon.check-circle variant="solid" class="size-5 text-green-600 dark:text-green-400" />
                                                @else
                                                    <flux:icon.minus-circle class="size-5 text-zinc-300 dark:text-zinc-600" />
                                                @endif
                                            </span>
                                        @endif
                                    </flux:table.cell>
                                    <flux:table.cell class="whitespace-normal">
                                        <div class="font-medium">{{ $item->nomeFornecedor() }}</div>
                                        @if ($item->fornecedor && $item->descricao !== $item->fornecedor->nome)
                                            <div class="text-xs text-zinc-500">{{ $item->descricao }}</div>
                                        @endif
                                        <div class="mt-0.5 flex flex-wrap gap-x-2 text-xs text-zinc-500">
                                            @if ($item->centroCusto)<span>CC: {{ $item->centroCusto->nome }}</span>@endif
                                            @if ($item->forma_pagamento)<span>{{ $item->forma_pagamento->label() }}@if ($item->chave_pix): {{ $item->chave_pix }}@endif</span>@endif
                                            @if ($item->concluido && $item->concluidoPor)<span class="text-green-700 dark:text-green-400">{{ $dicaConclusao }}</span>@endif
                                        </div>
                                        @foreach ($anexosItem as $anexo)
                                            <a href="{{ route('anexos.show', $anexo) }}" target="_blank" rel="noopener" class="mt-1 inline-flex items-center gap-1 text-xs text-sky-700 hover:underline dark:text-sky-400">
                                                <flux:icon.paper-clip class="size-3" />{{ $anexo->nome_original }}
                                            </a>
                                        @endforeach
                                    </flux:table.cell>
                                    <flux:table.cell>{{ $item->nf_numero ?? '-' }}</flux:table.cell>
                                    <flux:table.cell>{{ $item->vencimento?->format('d/m/Y') ?? '-' }}</flux:table.cell>
                                    <flux:table.cell align="end" class="tabular-nums">
                                        {{ $item->valor !== null ? 'R$ '.number_format((float) $item->valor, 2, ',', '.') : '-' }}
                                    </flux:table.cell>
                                </flux:table.row>
                            @endforeach
                        </flux:table.rows>
                    </flux:table>
                    @if ($this->totalItens !== null)
                        <div class="mt-3 text-right text-sm font-semibold tabular-nums">Total: R$ {{ number_format($this->totalItens, 2, ',', '.') }}</div>
                    @endif
                    @if ($podeAtender && $s->itens->every->concluido)
                        <flux:callout class="mt-3" variant="success" icon="check-circle" heading="Todos os itens estão concluídos.">
                            <flux:callout.text>Se não falta mais nada, conclua a solicitação.</flux:callout.text>
                        </flux:callout>
                    @endif
                @endif
            </section>

            {{-- Anexos --}}
            <section class="cartao rounded-xl border border-zinc-200 p-5 dark:border-zinc-700">
                <flux:heading size="lg" class="mb-3">Anexos <span class="text-zinc-400">({{ $this->anexosPrincipais->count() }})</span></flux:heading>
                @if ($this->anexosPrincipais->isEmpty())
                    <flux:text>Nenhum anexo geral.</flux:text>
                @else
                    <ul class="divide-y divide-zinc-200 dark:divide-zinc-700">
                        @foreach ($this->anexosPrincipais as $anexo)
                            @include('solicitacoes.partials.anexo', ['anexo' => $anexo])
                        @endforeach
                    </ul>
                @endif

                @can('comentar', $s)
                    <form wire:submit="anexar" class="mt-4 flex flex-wrap items-center gap-3 border-t border-zinc-200 pt-4 dark:border-zinc-700">
                        <input type="file" multiple wire:model="novosAnexos" aria-label="Escolher arquivos para anexar"
                               class="block min-w-0 flex-1 text-sm text-zinc-600 file:mr-3 file:rounded-md file:border-0 file:bg-zinc-200 file:px-3 file:py-1.5 file:text-sm dark:text-zinc-300 dark:file:bg-zinc-700" />
                        <flux:button size="sm" type="submit" icon="paper-clip" wire:loading.attr="disabled" wire:target="novosAnexos,anexar">Anexar</flux:button>
                        <div class="w-full"><flux:error name="novosAnexos" /><flux:error name="novosAnexos.*" /></div>
                    </form>
                @endcan
            </section>

            {{-- Linha do tempo --}}
            <section class="cartao rounded-xl border border-zinc-200 p-5 dark:border-zinc-700">
                <flux:heading size="lg" class="mb-4">Histórico e comentários</flux:heading>
                <ol class="relative flex flex-col gap-5 border-l border-zinc-200 pl-6 dark:border-zinc-700">
                    @foreach ($this->linhaDoTempo as $i)
                        @if ($i['tipo'] === 'evento')
                            @php $h = $i['evento']; $d = $h->detalhe ?? []; @endphp
                            <li class="relative" wire:key="ev-{{ $h->id }}">
                                <span class="absolute -left-[33px] flex size-5 items-center justify-center rounded-full bg-white dark:bg-zinc-800">
                                    <flux:icon :name="$iconeEvento[$h->acao] ?? 'clock'" variant="mini" class="size-5 {{ $corEvento[$h->acao] ?? 'text-zinc-400' }}" />
                                </span>
                                <div class="text-sm">
                                    <span class="font-medium">{{ $h->usuario?->name ?? 'Sistema' }}</span>
                                    <span class="text-zinc-600 dark:text-zinc-300">{{ $h->descricaoAcao() }}</span>
                                    @if (! empty($d['item']))
                                        <span class="text-zinc-600 dark:text-zinc-300">: {{ $d['item'] }}</span>
                                    @endif
                                    @if ($h->acao === 'anexo_incluido' && ! empty($d['quantidade']))
                                        <span class="text-zinc-500">({{ $d['quantidade'] }})</span>
                                    @endif
                                    @if ($h->acao === 'editada' && ! empty($d['campos']))
                                        <span class="text-zinc-500">({{ collect($d['campos'])->map(fn ($c) => $nomesCampos[$c] ?? $c)->implode(', ') }})</span>
                                    @endif
                                </div>
                                @if (! empty($d['motivo']))
                                    <div class="mt-1 rounded-lg bg-zinc-50 px-3 py-2 text-sm text-zinc-700 dark:bg-zinc-900 dark:text-zinc-200">{{ $d['motivo'] }}</div>
                                @endif
                                <div class="text-xs text-zinc-500">{{ $h->created_at->format('d/m/Y \à\s H:i') }}</div>
                            </li>
                        @else
                            @php $c = $i['comentario']; @endphp
                            <li class="relative" wire:key="cm-{{ $c->id }}">
                                <span class="absolute -left-[33px] flex size-5 items-center justify-center rounded-full bg-white dark:bg-zinc-800">
                                    <flux:icon.chat-bubble-left variant="mini" class="size-5 text-sky-600 dark:text-sky-400" />
                                </span>
                                @include('solicitacoes.partials.comentario', ['c' => $c, 'anexos' => $i['anexos'], 'guids' => $this->guids])
                                @foreach ($i['respostas'] as $r)
                                    <div class="ml-6 mt-3 border-l-2 border-zinc-200 pl-4 dark:border-zinc-700" wire:key="cm-{{ $r['comentario']->id }}">
                                        @include('solicitacoes.partials.comentario', ['c' => $r['comentario'], 'anexos' => $r['anexos'], 'guids' => $this->guids])
                                    </div>
                                @endforeach
                                @can('comentar', $s)
                                    <button type="button" wire:click="responder({{ $c->id }})" class="mt-1 text-xs text-zinc-500 hover:underline">Responder</button>
                                @endcan
                            </li>
                        @endif
                    @endforeach
                </ol>

                {{-- Novo comentário --}}
                @can('comentar', $s)
                    <form wire:submit="comentar" class="mt-6 flex flex-col gap-3 border-t border-zinc-200 pt-4 dark:border-zinc-700" id="novo-comentario">
                        @if ($respondendoA)
                            @php $alvo = $s->comentarios()->with('autor:id,name')->find($respondendoA); @endphp
                            <div class="flex items-center gap-2 text-sm text-zinc-600 dark:text-zinc-300">
                                <flux:icon.arrow-uturn-right class="size-4" />
                                Respondendo a {{ $alvo?->autor?->name ?? 'comentário' }}
                                <flux:button size="xs" variant="ghost" icon="x-mark" wire:click="$set('respondendoA', null)" aria-label="Não responder" />
                            </div>
                        @endif
                        <flux:textarea wire:model="mensagem" label="Comentário" rows="3" placeholder="Escreva um comentário (aceita **negrito** e listas)" />
                        <div class="flex flex-wrap items-center gap-3">
                            <input type="file" multiple wire:model="arquivosComentario" aria-label="Anexar arquivos ao comentário"
                                   class="block min-w-0 flex-1 text-sm text-zinc-600 file:mr-3 file:rounded-md file:border-0 file:bg-zinc-200 file:px-3 file:py-1.5 file:text-sm dark:text-zinc-300 dark:file:bg-zinc-700" />
                            <flux:button type="submit" variant="primary" icon="paper-airplane" wire:loading.attr="disabled" wire:target="arquivosComentario,comentar">Comentar</flux:button>
                        </div>
                        <flux:error name="arquivosComentario.*" />
                    </form>
                @endcan
            </section>
        </div>

        {{-- Coluna lateral --}}
        <aside class="flex flex-col gap-6">
            <section class="cartao rounded-xl border border-zinc-200 p-5 dark:border-zinc-700">
                <dl class="grid gap-4 text-sm">
                    <div>
                        <dt class="text-zinc-500">Aberta por</dt>
                        <dd class="mt-0.5 flex items-center gap-2 font-medium"><x-avatar :user="$s->solicitante" size="xs" />{{ $s->solicitante->name }}</dd>
                        <dd class="text-xs text-zinc-500">{{ $s->created_at->format('d/m/Y \à\s H:i') }}</dd>
                    </div>
                    <div>
                        <dt class="text-zinc-500">Prazo</dt>
                        <dd @class(['font-medium', 'text-red-600 dark:text-red-400' => $s->prazo && $s->status->emAberto() && $s->prazo->isPast()])>
                            {{ $s->prazo?->format('d/m/Y') ?? 'Sem prazo' }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-zinc-500">{{ $s->tipo->significadoConclusao() }}</dt>
                        @if ($s->concluido_em)
                            <dd class="font-medium">{{ $s->concluidoPor?->name ?? 'Não registrado' }}</dd>
                            <dd class="text-xs text-zinc-500">{{ $s->concluido_em->format('d/m/Y \à\s H:i') }}</dd>
                        @else
                            <dd class="text-zinc-400">Ainda não</dd>
                        @endif
                    </div>
                </dl>
            </section>

            @foreach (['responsavel' => 'Responsáveis', 'atribuido' => 'Atribuídos'] as $papel => $rotulo)
                @php $pessoas = $s->participantes->where('papel', $papel); @endphp
                @if ($pessoas->isNotEmpty())
                    <section class="cartao rounded-xl border border-zinc-200 p-5 dark:border-zinc-700">
                        <flux:heading class="mb-3">{{ $rotulo }}</flux:heading>
                        <ul class="flex flex-col gap-2">
                            @foreach ($pessoas as $p)
                                <li class="flex items-center gap-2 text-sm">
                                    <x-avatar :user="$p->usuario" size="xs" />
                                    {{ $p->usuario->name }}
                                </li>
                            @endforeach
                        </ul>
                    </section>
                @endif
            @endforeach

            @if ($s->legado_task_id)
                <flux:text class="text-xs">Migrada do portal antigo (tarefa {{ $s->legado_task_id }}).</flux:text>
            @endif
        </aside>
    </div>

    {{-- Modais: sempre no DOM (a permissão muda depois de concluir ou reabrir; o servidor confere de novo na ação) --}}
    <flux:modal name="reabrir" class="w-full max-w-md">
            <form wire:submit="reabrir" class="flex flex-col gap-4">
                <flux:heading size="lg">Reabrir {{ $s->numero }}?</flux:heading>
                <flux:text>A solicitação volta para "Aberta" e quem está envolvido é avisado.</flux:text>
                <flux:textarea wire:model="motivo" label="Motivo (opcional)" rows="3" />
                <div class="flex justify-end gap-2">
                    <flux:modal.close><flux:button variant="ghost">Voltar</flux:button></flux:modal.close>
                    <flux:button type="submit" variant="primary">Reabrir</flux:button>
                </div>
            </form>
        </flux:modal>

    <flux:modal name="cancelar" class="w-full max-w-md">
            <form wire:submit="cancelar" class="flex flex-col gap-4">
                <flux:heading size="lg">Cancelar {{ $s->numero }}?</flux:heading>
                <flux:text>A solicitação fica guardada como "Cancelada". Dá para reabrir depois.</flux:text>
                <flux:textarea wire:model="motivo" label="Motivo" rows="3" required />
                <div class="flex justify-end gap-2">
                    <flux:modal.close><flux:button variant="ghost">Voltar</flux:button></flux:modal.close>
                    <flux:button type="submit" variant="danger">Cancelar solicitação</flux:button>
                </div>
            </form>
        </flux:modal>
</div>
