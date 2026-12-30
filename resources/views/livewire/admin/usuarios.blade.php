<?php

use App\Enums\Perfil;
use App\Models\Unidade;
use App\Models\User;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

new #[Title('Usuários')] class extends Component {
    use WithPagination;

    #[Url(as: 'q', except: '')]
    public string $busca = '';

    #[Url(except: '')]
    public string $perfil = '';

    #[Url(except: '')]
    public string $unidade = '';

    /** ativos | inativos | excluidos | todos */
    #[Url(except: 'ativos')]
    public string $situacao = 'ativos';

    // Formulário (criar / editar)
    public ?int $editandoId = null;
    public string $name = '';
    public string $username = '';
    public string $email = '';
    public string $perfilForm = 'solicitante';
    public string $unidadeForm = '';
    public bool $ativo = true;
    public string $senha = '';

    public function updated(string $prop): void
    {
        if (in_array($prop, ['busca', 'perfil', 'unidade', 'situacao'], true)) {
            $this->resetPage();
        }
    }

    #[Computed]
    public function unidades(): Collection
    {
        return Unidade::orderBy('nome')->get(['id', 'nome']);
    }

    #[Computed]
    public function usuarios()
    {
        return User::query()
            ->with('unidade:id,nome')
            ->withCount('participacoes')
            ->when($this->situacao === 'excluidos', fn (Builder $q) => $q->onlyTrashed())
            ->when($this->situacao === 'todos', fn (Builder $q) => $q->withTrashed())
            ->when($this->situacao === 'ativos', fn (Builder $q) => $q->where('ativo', true))
            ->when($this->situacao === 'inativos', fn (Builder $q) => $q->where('ativo', false))
            ->when(trim($this->busca) !== '', function (Builder $q) {
                $like = '%'.mb_strtolower(trim($this->busca)).'%';
                $q->where(fn (Builder $w) => $w->whereRaw('lower(name) like ?', [$like])
                    ->orWhereRaw('lower(email) like ?', [$like])
                    ->orWhereRaw('lower(username) like ?', [$like]));
            })
            ->when(Perfil::tryFrom($this->perfil), fn (Builder $q, $p) => $q->where('perfil', $p))
            ->when($this->unidade === 'sem', fn (Builder $q) => $q->whereNull('unidade_id'))
            ->when(ctype_digit($this->unidade), fn (Builder $q) => $q->where('unidade_id', (int) $this->unidade))
            ->orderBy('name')
            ->paginate(30);
    }

    public function novo(): void
    {
        $this->resetErrorBag();
        $this->reset('editandoId', 'name', 'username', 'email', 'unidadeForm', 'senha');
        $this->perfilForm = 'solicitante';
        $this->ativo = true;
        Flux::modal('usuario')->show();
    }

    public function editar(int $id): void
    {
        $u = User::withTrashed()->findOrFail($id);
        $this->resetErrorBag();
        $this->editandoId = $u->id;
        $this->name = $u->name;
        $this->username = (string) $u->username;
        $this->email = $u->email;
        $this->perfilForm = $u->perfil->value;
        $this->unidadeForm = (string) ($u->unidade_id ?? '');
        $this->ativo = $u->ativo;
        $this->senha = '';
        Flux::modal('usuario')->show();
    }

    public function salvar(): void
    {
        $this->authorize('admin');

        $dados = $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'username' => ['nullable', 'string', 'max:100', 'regex:/^[\pL\pN._@-]+$/u', Rule::unique('users', 'username')->ignore($this->editandoId)],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($this->editandoId)],
            'perfilForm' => ['required', Rule::enum(Perfil::class)],
            'unidadeForm' => ['nullable', Rule::exists('unidades', 'id')],
            'ativo' => ['boolean'],
            'senha' => [$this->editandoId ? 'nullable' : 'required', 'string', Password::min(8)],
        ], [], [
            'name' => 'nome', 'username' => 'usuário', 'perfilForm' => 'perfil', 'unidadeForm' => 'unidade', 'senha' => 'senha',
        ]);

        $user = $this->editandoId ? User::withTrashed()->findOrFail($this->editandoId) : new User;

        // Não deixa o administrador tirar o próprio acesso
        if ($user->id === auth()->id() && ($dados['perfilForm'] !== 'admin' || ! $dados['ativo'])) {
            $this->addError('perfilForm', 'Você não pode tirar o seu próprio acesso de administrador.');

            return;
        }

        $user->fill([
            'name' => trim($dados['name']),
            'username' => trim((string) $dados['username']) ?: null,
            'email' => mb_strtolower(trim($dados['email'])),
            'perfil' => $dados['perfilForm'],
            'unidade_id' => $dados['unidadeForm'] ?: null,
            'ativo' => $dados['ativo'],
        ]);

        if ($dados['senha']) {
            // Senha definida pelo admin substitui também a senha herdada do HumHub
            $user->forceFill([
                'password' => Hash::make($dados['senha']),
                'legado_senha_algoritmo' => null,
                'legado_senha_hash' => null,
                'legado_senha_salt' => null,
            ]);
        }

        if (! $user->exists) {
            $user->email_verified_at = now();
        }

        $user->save();

        Flux::modal('usuario')->close();
        unset($this->usuarios);
    }

    /** Exclusão: o usuário some das listas e não entra mais, mas o histórico continua mostrando o nome. */
    public function excluir(int $id): void
    {
        $this->authorize('admin');
        abort_if($id === auth()->id(), 422, 'Você não pode excluir o próprio usuário.');

        $u = User::findOrFail($id);
        $u->forceFill(['ativo' => false])->save();
        $u->delete();
        unset($this->usuarios);
    }

    public function restaurar(int $id): void
    {
        $this->authorize('admin');
        $u = User::onlyTrashed()->findOrFail($id);
        $u->restore();
        $u->forceFill(['ativo' => true])->save();
        unset($this->usuarios);
    }
}; ?>

<div class="flex flex-col gap-6 p-6 lg:p-8">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">Usuários</flux:heading>
            <flux:subheading>Quem entra no portal, com que perfil e de qual unidade</flux:subheading>
        </div>
        <flux:button variant="primary" icon="user-plus" wire:click="novo">Novo usuário</flux:button>
    </div>

    <div class="grid gap-3 cartao rounded-xl border border-zinc-200 p-4 sm:grid-cols-2 lg:grid-cols-4 dark:border-zinc-700">
        <flux:input wire:model.live.debounce.300ms="busca" icon="magnifying-glass" label="Buscar" placeholder="Nome, e-mail ou usuário" clearable />
        <flux:select wire:model.live="perfil" label="Perfil">
            <flux:select.option value="">Todos</flux:select.option>
            @foreach (Perfil::cases() as $p)
                <flux:select.option value="{{ $p->value }}">{{ $p->label() }}</flux:select.option>
            @endforeach
        </flux:select>
        <flux:select wire:model.live="unidade" label="Unidade">
            <flux:select.option value="">Todas</flux:select.option>
            <flux:select.option value="sem">Sem unidade</flux:select.option>
            @foreach ($this->unidades as $u)
                <flux:select.option value="{{ $u->id }}">{{ $u->nome }}</flux:select.option>
            @endforeach
        </flux:select>
        <flux:select wire:model.live="situacao" label="Situação">
            <flux:select.option value="ativos">Ativos</flux:select.option>
            <flux:select.option value="inativos">Inativos</flux:select.option>
            <flux:select.option value="excluidos">Excluídos</flux:select.option>
            <flux:select.option value="todos">Todos</flux:select.option>
        </flux:select>
    </div>

    <div class="cartao rounded-xl border border-zinc-200 px-4 pb-2 dark:border-zinc-700">
        <flux:table :paginate="$this->usuarios">
            <flux:table.columns>
                <flux:table.column>Nome</flux:table.column>
                <flux:table.column>Usuário / e-mail</flux:table.column>
                <flux:table.column>Perfil</flux:table.column>
                <flux:table.column>Unidade</flux:table.column>
                <flux:table.column>Situação</flux:table.column>
                <flux:table.column align="end"><span class="sr-only">Ações</span></flux:table.column>
            </flux:table.columns>
            <flux:table.rows>
                @forelse ($this->usuarios as $u)
                    <flux:table.row :key="$u->id">
                        <flux:table.cell class="font-medium">{{ $u->name }}</flux:table.cell>
                        <flux:table.cell>
                            <div>{{ $u->username ?? '-' }}</div>
                            <div class="text-xs text-zinc-500">{{ $u->email }}</div>
                        </flux:table.cell>
                        <flux:table.cell>
                            <flux:badge size="sm" :color="$u->perfil->value === 'admin' ? 'purple' : ($u->eGestor() ? 'sky' : 'zinc')">{{ $u->perfil->label() }}</flux:badge>
                        </flux:table.cell>
                        <flux:table.cell>{{ $u->unidade?->nome ?? '-' }}</flux:table.cell>
                        <flux:table.cell>
                            @if ($u->trashed())
                                <flux:badge size="sm" color="red" icon="trash">Excluído</flux:badge>
                            @elseif ($u->ativo)
                                <flux:badge size="sm" color="green" icon="check">Ativo</flux:badge>
                            @else
                                <flux:badge size="sm" color="zinc" icon="pause">Inativo</flux:badge>
                            @endif
                            @if ($u->legado_senha_hash)
                                <div class="mt-0.5 text-xs text-zinc-500">Ainda com a senha do portal antigo</div>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell align="end">
                            <div class="flex justify-end gap-1">
                                <flux:button size="sm" variant="ghost" icon="pencil-square" wire:click="editar({{ $u->id }})" aria-label="Editar {{ $u->name }}" />
                                @if ($u->trashed())
                                    <flux:button size="sm" variant="ghost" icon="arrow-uturn-left" wire:click="restaurar({{ $u->id }})">Restaurar</flux:button>
                                @elseif ($u->id !== auth()->id())
                                    <flux:button size="sm" variant="ghost" icon="trash" wire:click="excluir({{ $u->id }})" aria-label="Excluir {{ $u->name }}"
                                                 wire:confirm="Excluir {{ $u->name }}? A pessoa não entra mais no portal, mas o nome continua no histórico das solicitações. Dá para restaurar depois." />
                                @endif
                            </div>
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="6" class="py-8 text-center text-zinc-500">Nenhum usuário encontrado.</flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </div>

    <flux:modal name="usuario" class="w-full max-w-lg">
        <form wire:submit="salvar" class="flex flex-col gap-4">
            <flux:heading size="lg">{{ $editandoId ? 'Editar usuário' : 'Novo usuário' }}</flux:heading>
            <flux:input wire:model="name" label="Nome" required />
            <div class="grid gap-4 sm:grid-cols-2">
                <flux:input wire:model="username" label="Usuário (login)" autocomplete="off" />
                <flux:input wire:model="email" type="email" label="E-mail" required autocomplete="off" />
            </div>
            <div class="grid gap-4 sm:grid-cols-2">
                <flux:select wire:model="perfilForm" label="Perfil">
                    @foreach (Perfil::cases() as $p)
                        <flux:select.option value="{{ $p->value }}">{{ $p->label() }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:select wire:model="unidadeForm" label="Unidade">
                    <flux:select.option value="">Sem unidade</flux:select.option>
                    @foreach ($this->unidades as $u)
                        <flux:select.option value="{{ $u->id }}">{{ $u->nome }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>
            <flux:text class="text-xs">Solicitante vê a própria unidade e as solicitações em que está. Matriz, Financeiro e Administrador veem todas; Administrador também mantém os cadastros.</flux:text>
            <flux:input wire:model="senha" type="password" viewable autocomplete="new-password"
                        :label="$editandoId ? 'Nova senha (deixe em branco para manter)' : 'Senha'" />
            <flux:switch wire:model="ativo" label="Ativo (pode entrar no portal)" align="left" />
            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">Cancelar</flux:button></flux:modal.close>
                <flux:button type="submit" variant="primary">Salvar</flux:button>
            </div>
        </form>
    </flux:modal>
</div>
