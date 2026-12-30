<?php

use App\Enums\TipoSolicitacao;
use App\Models\CentroCusto;
use App\Models\Fornecedor;
use App\Models\Participante;
use App\Models\Solicitacao;
use App\Models\Unidade;
use App\Models\User;
use App\Services\FluxoSolicitacao;
use App\Support\Arquivos;
use App\Support\ExtratorItemLegado;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

new class extends Component {
    use WithFileUploads;

    public ?Solicitacao $solicitacao = null;

    // Geral (mesmos campos do "Nova tarefa" do Ravanet, mais tipo e unidade)
    public string $tipo = 'despesa';
    public string $unidade_id = '';
    public string $titulo = '';
    public string $descricao = '';
    public bool $agendamento = false;
    public string $prazo = '';

    // Tarefa
    public array $atribuidos = [];
    public array $responsaveis = [];
    public bool $requer_revisao = false;

    /** Pontos de verificação: uma linha de texto cada (vira um item da solicitação) */
    public array $pontos = [];
    public string $novoPonto = '';

    /** Anexos */
    public array $arquivos = [];

    /** Enquanto o usuário não mexe nos responsáveis, eles acompanham a unidade e o tipo escolhidos. */
    public bool $responsaveisSugeridos = true;

    public function mount(?Solicitacao $solicitacao = null): void
    {
        $user = auth()->user();

        if ($solicitacao?->exists) {
            $this->authorize('editar', $solicitacao);
            $this->solicitacao = $solicitacao;
            $this->tipo = $solicitacao->tipo->value;
            $this->unidade_id = (string) $solicitacao->unidade_id;
            $this->titulo = $solicitacao->titulo;
            $this->descricao = (string) $solicitacao->descricao;
            $this->prazo = $solicitacao->prazo?->format('Y-m-d') ?? '';
            $this->agendamento = $this->prazo !== '';
            $this->requer_revisao = (bool) $solicitacao->requer_revisao;
            $this->pontos = $solicitacao->itens()->get()->map(fn ($i) => [
                'chave' => (string) Str::uuid(),
                'id' => $i->id,
                'texto' => $i->descricao,
                'concluido' => $i->concluido,
            ])->all();
            $this->responsaveis = $solicitacao->participantes()->where('papel', 'responsavel')->pluck('user_id')->map(fn ($id) => (string) $id)->all();
            $this->atribuidos = $solicitacao->participantes()->where('papel', 'atribuido')->pluck('user_id')->map(fn ($id) => (string) $id)->all();
            $this->responsaveisSugeridos = false;

            return;
        }

        $this->authorize('create', Solicitacao::class);
        $this->unidade_id = (string) ($user->unidade_id ?? '');
        $this->sugerirResponsaveis();
    }

    public function rendering($view): void
    {
        $view->title($this->solicitacao ? 'Editar '.$this->solicitacao->numero : 'Nova solicitação');
    }

    #[Computed]
    public function unidades(): Collection
    {
        $user = auth()->user();

        return Unidade::where('ativo', true)
            ->when(! $user->eGestor() && $user->unidade_id, fn ($q) => $q->whereIn('id', $user->unidadesVisiveis()))
            ->orderBy('nome')->get(['id', 'nome']);
    }

    /**
     * Solicitante com unidade definida só abre para a própria unidade, ou para as do mesmo grupo
     * (quem é do TI escolhe entre TI Despesas e TI Compras).
     */
    #[Computed]
    public function escolheUnidade(): bool
    {
        $user = auth()->user();

        return $user->eGestor() || ! $user->unidade_id || count($user->unidadesVisiveis()) > 1;
    }

    #[Computed]
    public function pessoas(): Collection
    {
        return User::where('ativo', true)->with('unidade:id,nome')->orderBy('name')->get(['id', 'name', 'unidade_id', 'perfil']);
    }

    public function updatedTipo(): void
    {
        $this->sugerirResponsaveis();
    }

    public function updatedUnidadeId(): void
    {
        $this->sugerirResponsaveis();
    }

    public function updatedResponsaveis(): void
    {
        $this->responsaveisSugeridos = false;
    }

    /** "Atribuir a mim mesmo", como no Ravanet. */
    public function atribuirAMim(string $campo): void
    {
        if (! in_array($campo, ['atribuidos', 'responsaveis'], true)) {
            return;
        }
        $eu = (string) auth()->id();
        if (! in_array($eu, $this->{$campo}, true)) {
            $this->{$campo}[] = $eu;
        }
        if ($campo === 'responsaveis') {
            $this->responsaveisSugeridos = false;
        }
    }

    /** Sugestão: quem mais foi responsável nas últimas solicitações da mesma unidade e tipo. */
    private function sugerirResponsaveis(): void
    {
        if (! $this->responsaveisSugeridos || $this->solicitacao || ! ctype_digit($this->unidade_id)) {
            return;
        }

        $ultimas = Solicitacao::where('unidade_id', (int) $this->unidade_id)
            ->where('tipo', $this->tipo)
            ->latest('id')->limit(40)->pluck('id');

        $this->responsaveis = Participante::whereIn('solicitacao_id', $ultimas)
            ->where('papel', 'responsavel')
            ->whereHas('usuario', fn ($q) => $q->where('ativo', true))
            ->selectRaw('user_id, COUNT(*) AS n')
            ->groupBy('user_id')
            ->orderByDesc('n')
            ->limit(3)
            ->pluck('user_id')
            ->reject(fn ($id) => $id === auth()->id())
            ->map(fn ($id) => (string) $id)
            ->values()
            ->all();
    }

    public function adicionarPonto(): void
    {
        $texto = trim($this->novoPonto);
        if ($texto === '') {
            return;
        }
        $this->pontos[] = ['chave' => (string) Str::uuid(), 'id' => null, 'texto' => Str::limit($texto, 497, ''), 'concluido' => false];
        $this->novoPonto = '';
    }

    public function removerPonto(int $indice): void
    {
        unset($this->pontos[$indice]);
        $this->pontos = array_values($this->pontos);
    }

    public function removerArquivo(int $indice): void
    {
        unset($this->arquivos[$indice]);
        $this->arquivos = array_values($this->arquivos);
    }

    protected function rules(): array
    {
        return [
            'tipo' => ['required', Rule::enum(TipoSolicitacao::class)],
            'unidade_id' => ['required', Rule::exists('unidades', 'id')->where('ativo', true)],
            'titulo' => ['required', 'string', 'max:500'],
            'descricao' => ['nullable', 'string', 'max:20000'],
            'prazo' => [$this->agendamento ? 'required' : 'nullable', 'date_format:Y-m-d'],
            'pontos' => ['array', 'max:100'],
            'pontos.*.texto' => ['nullable', 'string', 'max:497'],
            'arquivos' => ['array', 'max:30'],
            'arquivos.*' => ['file', 'max:'.Arquivos::MAX_KB, 'mimes:'.Arquivos::EXTENSOES],
            'responsaveis' => ['array'],
            'responsaveis.*' => [Rule::exists('users', 'id')],
            'atribuidos' => ['array'],
            'atribuidos.*' => [Rule::exists('users', 'id')],
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'unidade_id' => 'unidade',
            'titulo' => 'título',
            'descricao' => 'descrição',
            'prazo' => 'data do agendamento',
            'pontos.*.texto' => 'ponto de verificação',
            'arquivos.*' => 'anexo',
        ];
    }

    /**
     * Cada ponto de verificação vira um item. Fornecedor, NF, centro de custo, valor, vencimento e forma de pagamento
     * são lidos do texto, como nos itens migrados do Ravanet (ExtratorItemLegado). Um ponto sem mudança no texto
     * mantém o que já foi registrado.
     */
    private function itensDosPontos(): array
    {
        $existentes = $this->solicitacao
            ? $this->solicitacao->itens()->with('fornecedor:id,nome')->get()->keyBy('id')
            : collect();
        $centros = CentroCusto::where('ativo', true)->pluck('id', 'nome')
            ->mapWithKeys(fn ($id, $nome) => [mb_strtoupper(trim($nome)) => $id]);
        $referencia = $this->solicitacao?->created_at ?? now();

        return collect($this->pontos)
            ->filter(fn ($p) => trim((string) $p['texto']) !== '')
            ->map(function ($p) use ($existentes, $centros, $referencia) {
                $texto = trim((string) $p['texto']);
                $atual = $p['id'] ? $existentes->get($p['id']) : null;

                if ($atual && $atual->descricao === $texto) {
                    return [
                        'id' => $atual->id,
                        'fornecedor' => $atual->fornecedor?->nome,
                        'descricao' => $texto,
                        'nf_numero' => $atual->nf_numero,
                        'centro_custo_id' => $atual->centro_custo_id,
                        'valor' => $atual->valor,
                        'vencimento' => $atual->vencimento?->format('Y-m-d'),
                        'forma_pagamento' => $atual->forma_pagamento?->value,
                        'chave_pix' => $atual->chave_pix,
                    ];
                }

                $x = ExtratorItemLegado::extrair($texto, $referencia, comFornecedor: $this->tipo !== 'compra');
                // Só liga a fornecedores já cadastrados: o texto livre não cria cadastro novo
                $fornecedor = $x['fornecedor']
                    ? Fornecedor::whereRaw('upper(nome) = ?', [Fornecedor::normalizarNome($x['fornecedor'])])->value('nome')
                    : null;

                return [
                    'id' => $atual?->id,
                    'fornecedor' => $fornecedor,
                    'descricao' => $texto,
                    'nf_numero' => $x['nf_numero'],
                    'centro_custo_id' => $x['centro_custo'] ? ($centros[mb_strtoupper(trim($x['centro_custo']))] ?? null) : null,
                    'valor' => $x['valor'],
                    'vencimento' => $x['vencimento'],
                    'forma_pagamento' => $x['forma_pagamento'],
                    'chave_pix' => null,
                ];
            })
            ->values()
            ->all();
    }

    public function salvar(FluxoSolicitacao $fluxo)
    {
        $user = auth()->user();
        $this->solicitacao
            ? $this->authorize('editar', $this->solicitacao)
            : $this->authorize('create', Solicitacao::class);

        if (! $this->escolheUnidade
            || (! $user->eGestor() && $user->unidade_id && ! in_array((int) $this->unidade_id, $user->unidadesVisiveis(), true))) {
            $this->unidade_id = (string) $user->unidade_id;
        }
        // Um ponto digitado e não incluído com "+" também vale
        $this->adicionarPonto();

        $this->validate();

        $itens = $this->itensDosPontos();

        $dados = [
            'tipo' => $this->tipo,
            'unidade_id' => (int) $this->unidade_id,
            'titulo' => $this->titulo,
            'descricao' => $this->descricao,
            // Sem agendamento, vale o primeiro vencimento lido dos pontos
            'prazo' => $this->agendamento ? $this->prazo : collect($itens)->pluck('vencimento')->filter()->sort()->first(),
            'requer_revisao' => $this->requer_revisao,
        ];

        $responsaveis = array_map('intval', $this->responsaveis);
        $atribuidos = array_map('intval', $this->atribuidos);

        if ($this->solicitacao) {
            $fluxo->atualizar($this->solicitacao, $user, $dados, $itens, array_values($this->arquivos), [], $responsaveis, $atribuidos);
            $s = $this->solicitacao;
            session()->flash('sucesso', 'Alterações salvas.');
        } else {
            $s = $fluxo->criar($user, $dados, $itens, array_values($this->arquivos), [], $responsaveis, $atribuidos);
            session()->flash('sucesso', "Solicitação {$s->numero} aberta.");
        }

        return $this->redirectRoute('solicitacoes.show', $s, navigate: true);
    }
}; ?>

<div class="flex flex-col gap-6 p-6 lg:p-8">
    <div class="flex flex-col gap-3">
        <flux:breadcrumbs>
            <flux:breadcrumbs.item :href="route('solicitacoes.index')" wire:navigate>Solicitações</flux:breadcrumbs.item>
            @if ($solicitacao)
                <flux:breadcrumbs.item :href="route('solicitacoes.show', $solicitacao)" wire:navigate>{{ $solicitacao->numero }}</flux:breadcrumbs.item>
                <flux:breadcrumbs.item>Editar</flux:breadcrumbs.item>
            @else
                <flux:breadcrumbs.item>Nova</flux:breadcrumbs.item>
            @endif
        </flux:breadcrumbs>
        <flux:heading size="xl" level="1">{{ $solicitacao ? 'Editar solicitação '.$solicitacao->numero : 'Nova solicitação' }}</flux:heading>
    </div>

    <form wire:submit="salvar" class="flex max-w-3xl flex-col gap-6">
        {{-- Geral --}}
        <section class="cartao flex flex-col gap-4 rounded-xl border border-zinc-200 p-5 dark:border-zinc-700">
            <flux:heading size="lg">Geral</flux:heading>

            <div class="grid gap-4 sm:grid-cols-2">
                <flux:select wire:model.live="tipo" label="Tipo">
                    @foreach (TipoSolicitacao::cases() as $t)
                        <flux:select.option value="{{ $t->value }}">{{ $t->label() }}</flux:select.option>
                    @endforeach
                </flux:select>

                @if ($this->escolheUnidade)
                    <flux:select wire:model.live="unidade_id" label="Unidade" placeholder="Escolha a unidade">
                        @foreach ($this->unidades as $u)
                            <flux:select.option value="{{ $u->id }}">{{ $u->nome }}</flux:select.option>
                        @endforeach
                    </flux:select>
                @else
                    <flux:input label="Unidade" :value="auth()->user()->unidade?->nome" readonly />
                @endif
            </div>

            <flux:input wire:model="titulo" label="Título *" placeholder="Ex.: Boleto e nota - Posto Carretão" required maxlength="500" />

            <flux:textarea wire:model="descricao" label="Descrição" rows="6" />

            <flux:fieldset>
                <flux:legend>Opções adicionais</flux:legend>
                <flux:checkbox wire:model.live="agendamento" label="Agendamento" />
                @if ($agendamento)
                    <div class="mt-3 max-w-56">
                        <flux:input type="date" wire:model="prazo" label="Data" />
                    </div>
                @endif
            </flux:fieldset>
        </section>

        {{-- Tarefa --}}
        <section class="cartao flex flex-col gap-5 rounded-xl border border-zinc-200 p-5 dark:border-zinc-700">
            <flux:heading size="lg">Tarefa</flux:heading>

            @foreach ([
                'atribuidos' => ['Usuários atribuídos', 'Atribuir usuários', 'Acompanham a solicitação e recebem os avisos.'],
                'responsaveis' => ['Usuários responsáveis', 'Adicione usuários responsáveis', 'Atendem a solicitação (iniciam, marcam os pontos e concluem).'],
            ] as $campo => [$rotulo, $placeholder, $ajuda])
                <div wire:key="pessoas-{{ $campo }}"
                     x-data="{
                        sel: $wire.entangle('{{ $campo }}').live,
                        busca: '',
                        aberto: false,
                        pessoas: {{ Js::from($this->pessoas->map(fn ($p) => ['id' => (string) $p->id, 'nome' => $p->name, 'extra' => $p->unidade?->nome ?? $p->perfil->label()])) }},
                        get filtradas() {
                            const b = this.busca.toLowerCase();
                            return this.pessoas.filter(p => !this.sel.includes(p.id) && (b === '' || (p.nome + ' ' + p.extra).toLowerCase().includes(b))).slice(0, 8);
                        },
                        nome(id) { return (this.pessoas.find(p => p.id === id) || {}).nome || id },
                        incluir(id) { this.sel = [...this.sel, id]; this.busca = ''; this.$refs.entrada.focus() },
                        tirar(id) { this.sel = this.sel.filter(x => x !== id) },
                     }"
                     @click.outside="aberto = false">
                    <flux:label>{{ $rotulo }}</flux:label>
                    <div class="relative mt-2">
                        <div class="flex min-h-10 flex-wrap items-center gap-1.5 rounded-lg border border-zinc-200 bg-white px-2 py-1.5 shadow-xs focus-within:border-zinc-400 dark:border-zinc-600 dark:bg-zinc-800"
                             @click="$refs.entrada.focus()">
                            <template x-for="id in sel" :key="id">
                                <span class="inline-flex items-center gap-1 rounded-md bg-zinc-100 py-0.5 pl-2 pr-1 text-sm dark:bg-zinc-700">
                                    <span x-text="nome(id)"></span>
                                    <button type="button" class="rounded p-0.5 text-zinc-500 hover:bg-zinc-200 hover:text-zinc-800 dark:hover:bg-zinc-600 dark:hover:text-white"
                                            @click.stop="tirar(id)" :aria-label="'Remover ' + nome(id)">
                                        <flux:icon.x-mark variant="micro" />
                                    </button>
                                </span>
                            </template>
                            <input x-ref="entrada" type="text" x-model="busca" @focus="aberto = true" @input="aberto = true"
                                   @keydown.enter.prevent="filtradas.length && incluir(filtradas[0].id)"
                                   @keydown.backspace="busca === '' && sel.length && tirar(sel[sel.length - 1])"
                                   @keydown.escape="aberto = false"
                                   :placeholder="sel.length ? '' : '{{ $placeholder }}'" aria-label="{{ $rotulo }}"
                                   class="min-w-40 flex-1 border-0 bg-transparent p-1 text-sm outline-none focus:ring-0" />
                        </div>
                        <ul x-show="aberto && filtradas.length" x-cloak
                            class="absolute z-20 mt-1 max-h-64 w-full overflow-y-auto rounded-lg border border-zinc-200 bg-white py-1 shadow-lg dark:border-zinc-600 dark:bg-zinc-800">
                            <template x-for="p in filtradas" :key="p.id">
                                <li>
                                    <button type="button" @click="incluir(p.id)"
                                            class="flex w-full items-center justify-between gap-3 px-3 py-1.5 text-left text-sm hover:bg-zinc-100 dark:hover:bg-zinc-700">
                                        <span x-text="p.nome"></span>
                                        <span class="text-xs text-zinc-500" x-text="p.extra"></span>
                                    </button>
                                </li>
                            </template>
                        </ul>
                    </div>
                    <div class="mt-1 flex flex-wrap items-start justify-between gap-2">
                        <flux:text class="text-xs">
                            {{ $ajuda }}
                            @if ($campo === 'responsaveis' && $responsaveisSugeridos && $responsaveis)
                                Sugestão pelas últimas solicitações desta unidade.
                            @endif
                        </flux:text>
                        <button type="button" wire:click="atribuirAMim('{{ $campo }}')"
                                class="inline-flex items-center gap-1 text-xs text-accent-content hover:underline">
                            <flux:icon.check-circle variant="micro" /> Atribuir a mim mesmo
                        </button>
                    </div>
                </div>
            @endforeach

            <flux:checkbox wire:model="requer_revisao" label="É necessário revisar pelo usuário responsável"
                           description="Ao concluir, a solicitação fica em revisão até outro responsável, um gestor ou quem abriu aprovar." />
        </section>

        {{-- Pontos de verificação --}}
        <section class="cartao flex flex-col gap-3 rounded-xl border border-zinc-200 p-5 dark:border-zinc-700">
            <flux:heading size="lg">Pontos de verificação</flux:heading>

            @if ($pontos)
                <ul class="flex flex-col gap-2">
                    @foreach ($pontos as $i => $ponto)
                        <li class="flex items-center gap-2" wire:key="ponto-{{ $ponto['chave'] }}">
                            @if ($ponto['concluido'] ?? false)
                                <flux:icon.check-circle class="size-5 shrink-0 text-green-600" aria-label="Concluído" />
                            @else
                                <flux:icon.stop class="size-5 shrink-0 text-zinc-300 dark:text-zinc-600" aria-hidden="true" />
                            @endif
                            <div class="flex-1">
                                <flux:input wire:model="pontos.{{ $i }}.texto" maxlength="497" aria-label="Ponto de verificação {{ $i + 1 }}" />
                            </div>
                            <flux:button size="sm" variant="ghost" icon="trash" wire:click="removerPonto({{ $i }})" aria-label="Remover ponto" />
                        </li>
                    @endforeach
                </ul>
            @endif

            <div class="flex items-center gap-2">
                <div class="flex-1">
                    <flux:input wire:model="novoPonto" wire:keydown.enter.prevent="adicionarPonto" placeholder="Adicionar ponto de verificação ..."
                                maxlength="497" aria-label="Novo ponto de verificação" />
                </div>
                <flux:button icon="plus" wire:click="adicionarPonto" aria-label="Adicionar ponto de verificação" />
            </div>
            <flux:text class="text-xs">
                Adicione pontos de verificação para destacar as etapas necessárias para concluir, um por nota, boleto ou produto.
                Escreva como já era feito (ex.: <span class="font-mono">AUTO POSTO IPIRANGA - NF 535 - R$ 1.234,56 - venc. 20/12/2026 - BOLETO</span>):
                fornecedor, NF, valor e vencimento são lidos do texto para o painel.
            </flux:text>
            <flux:error name="pontos.*.texto" />
        </section>

        {{-- Anexos --}}
        <section class="cartao flex flex-col gap-3 rounded-xl border border-zinc-200 p-5 dark:border-zinc-700">
            <flux:heading size="lg">Anexos</flux:heading>
            <div>
                <label class="inline-flex cursor-pointer items-center gap-2 rounded-lg border border-zinc-200 bg-zinc-50 px-3 py-1.5 text-sm text-zinc-700 hover:bg-zinc-100 dark:border-zinc-600 dark:bg-zinc-800 dark:text-zinc-200 dark:hover:bg-zinc-700">
                    <flux:icon.cloud-arrow-up variant="mini" /> Enviar
                    <input type="file" multiple wire:model="arquivos" class="sr-only" />
                </label>
                <span wire:loading wire:target="arquivos" class="ml-2 text-sm text-zinc-500">Enviando arquivos…</span>
            </div>
            <flux:text class="text-xs">PDF, imagens, XML, planilhas, até {{ Arquivos::MAX_KB / 1024 }} MB cada.</flux:text>
            <flux:error name="arquivos.*" />
            @if ($arquivos)
                <ul class="flex flex-col gap-1 text-sm">
                    @foreach ($arquivos as $k => $arq)
                        <li class="flex items-center gap-2" wire:key="arq-{{ $k }}">
                            <flux:icon.paper-clip class="size-4 text-zinc-400" />
                            <span class="truncate">{{ $arq->getClientOriginalName() }}</span>
                            <flux:button size="xs" variant="ghost" icon="x-mark" wire:click="removerArquivo({{ $k }})" aria-label="Remover" />
                        </li>
                    @endforeach
                </ul>
            @endif
            @if ($solicitacao)
                <flux:text class="text-xs">Os anexos já enviados continuam na solicitação.</flux:text>
            @endif
        </section>

        @if ($errors->any())
            <flux:callout variant="danger" icon="exclamation-triangle" heading="Confira os campos destacados." />
        @endif

        <div class="flex items-center justify-center gap-3">
            <flux:button :href="$solicitacao ? route('solicitacoes.show', $solicitacao) : route('home')" wire:navigate>Cancelar</flux:button>
            <flux:button variant="primary" type="submit">Salvar</flux:button>
        </div>
    </form>
</div>
