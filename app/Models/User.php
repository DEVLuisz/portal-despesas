<?php

namespace App\Models;

use App\Enums\Perfil;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, Notifiable, SoftDeletes;

    protected $fillable = [
        'name',
        'username',
        'email',
        'password',
        'unidade_id',
        'perfil',
        'ativo',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'legado_senha_hash',
        'legado_senha_salt',
    ];

    protected $attributes = [
        'perfil' => 'solicitante',
        'ativo' => true,
        'menu' => 'horizontal',
    ];

    public const MENUS = ['horizontal' => 'Horizontal (no topo)', 'vertical' => 'Vertical (na lateral)'];

    /** Valor de "foto" de quem removeu a própria foto (a sincronização com o HumHub não a traz de volta). */
    public const FOTO_REMOVIDA = '-';

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'perfil' => Perfil::class,
            'ativo' => 'boolean',
        ];
    }

    public function unidade(): BelongsTo
    {
        return $this->belongsTo(Unidade::class);
    }

    public function participacoes(): HasMany
    {
        return $this->hasMany(Participante::class);
    }

    public function isAdmin(): bool
    {
        return $this->perfil === Perfil::Admin;
    }

    /** Matriz, Financeiro e Admin: veem todas as unidades e atendem qualquer solicitação. */
    public function eGestor(): bool
    {
        return $this->perfil->veTodasUnidades();
    }

    /** Recebe e-mails do portal: ativo, não excluído e com endereço real. */
    public function recebeEmail(): bool
    {
        return $this->ativo && ! $this->trashed() && $this->email && ! str_ends_with($this->email, '.invalid');
    }

    /** @var array<int>|null */
    private ?array $unidadesVisiveisCache = null;

    /**
     * Unidades cujas solicitações o usuário vê por ser da unidade: a dele e as do mesmo grupo
     * (ex.: quem é do TI Despesas também vê o TI Compras). Não vale para gestores, que veem todas.
     *
     * @return array<int>
     */
    public function unidadesVisiveis(): array
    {
        if (! $this->unidade_id) {
            return [];
        }

        return $this->unidadesVisiveisCache ??= (function () {
            $grupo = Unidade::whereKey($this->unidade_id)->value('grupo');

            return $grupo
                ? Unidade::where('grupo', $grupo)->pluck('id')->push($this->unidade_id)->unique()->values()->all()
                : [$this->unidade_id];
        })();
    }

    /** Menu na lateral (vertical) em vez do topo (horizontal, o padrão, como no Ravanet). */
    public function menuVertical(): bool
    {
        return $this->menu === 'vertical';
    }

    /** Endereço da foto (com versão, para o navegador não mostrar a antiga depois de trocar) ou null. */
    public function fotoUrl(): ?string
    {
        return $this->foto && $this->foto !== self::FOTO_REMOVIDA ? route('fotos.show', ['user' => $this->id, 'v' => substr(md5($this->foto), 0, 8)]) : null;
    }

    /** Iniciais para o avatar */
    public function initials(): string
    {
        return Str::of($this->name)
            ->explode(' ')
            ->filter()
            ->take(2)
            ->map(fn (string $name) => Str::of($name)->substr(0, 1)->upper())
            ->implode('');
    }
}
