<?php

namespace App\Models;

use App\Enums\StatusSolicitacao;
use App\Enums\TipoSolicitacao;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Solicitacao extends Model
{
    protected $table = 'solicitacoes';

    protected $fillable = [
        'tipo', 'unidade_id', 'titulo', 'descricao', 'status', 'requer_revisao', 'prazo',
        'solicitante_id', 'concluido_em', 'concluido_por',
    ];

    protected function casts(): array
    {
        return [
            'tipo' => TipoSolicitacao::class,
            'status' => StatusSolicitacao::class,
            'requer_revisao' => 'boolean',
            'prazo' => 'datetime',
            'concluido_em' => 'datetime',
        ];
    }

    /** Número exibido para o usuário, ex.: #007828 */
    public function getNumeroAttribute(): string
    {
        return '#'.str_pad((string) $this->id, 6, '0', STR_PAD_LEFT);
    }

    /**
     * Solicitações que o usuário pode ver:
     * Matriz/Financeiro/Admin → todas; Solicitante → da sua unidade (e do mesmo grupo), as que abriu e as em que participa.
     */
    public function scopeVisivelPara(Builder $query, User $user): Builder
    {
        if ($user->perfil->veTodasUnidades()) {
            return $query;
        }

        return $query->where(function (Builder $q) use ($user) {
            $q->where('solicitante_id', $user->id)
                ->orWhereHas('participantes', fn (Builder $p) => $p->where('user_id', $user->id));

            if ($user->unidade_id) {
                $q->orWhereIn('unidade_id', $user->unidadesVisiveis());
            }
        });
    }

    /**
     * Pendências do usuário: solicitações em aberto que ele abriu ou em que é responsável ou atribuído.
     */
    public function scopePendentesDe(Builder $query, User $user): Builder
    {
        return $query->whereIn('status', StatusSolicitacao::valoresEmAberto())
            ->where(fn (Builder $q) => $q
                ->where('solicitante_id', $user->id)
                ->orWhereHas('participantes', fn (Builder $p) => $p->where('user_id', $user->id)));
    }

    /**
     * Ações do portal novo que não mudam status, itens nem dados da solicitação
     * ('criada' também é o evento que o importador cria quando o HumHub não registrou).
     */
    public const ACOES_SEM_ALTERACAO = ['criada', 'comentada'];

    /**
     * Solicitações vindas do HumHub que já foram alteradas no portal novo (iniciar, concluir, marcar item,
     * editar...). A sincronização com o portal antigo não as sobrescreve.
     */
    public function scopeAlteradasNoPortal(Builder $query): Builder
    {
        return $query->whereNotNull('legado_task_id')
            ->whereExists(fn ($h) => $h->selectRaw('1')->from('historico')
                ->whereColumn('historico.solicitacao_id', 'solicitacoes.id')
                ->whereNull('historico.legado_activity_id')
                ->whereNotIn('historico.acao', self::ACOES_SEM_ALTERACAO));
    }

    public function scopeEmAberto(Builder $query): Builder
    {
        return $query->whereIn('status', StatusSolicitacao::valoresEmAberto());
    }

    /** O usuário está na solicitação com este papel (responsavel | atribuido)? Sem papel: qualquer um. */
    public function temParticipante(User $user, ?string $papel = null): bool
    {
        $lista = $this->relationLoaded('participantes')
            ? $this->participantes
            : $this->participantes()->get(['user_id', 'papel']);

        return $lista->contains(fn ($p) => $p->user_id === $user->id && ($papel === null || $p->papel === $papel));
    }

    /** Mesma regra do scopeVisivelPara, para um registro já carregado. */
    public function podeSerVistaPor(User $user): bool
    {
        if ($user->perfil->veTodasUnidades()) {
            return true;
        }

        return $this->solicitante_id === $user->id
            || in_array($this->unidade_id, $user->unidadesVisiveis(), true)
            || $this->participantes()->where('user_id', $user->id)->exists();
    }

    public function unidade(): BelongsTo
    {
        return $this->belongsTo(Unidade::class);
    }

    public function solicitante(): BelongsTo
    {
        return $this->belongsTo(User::class, 'solicitante_id')->withTrashed();
    }

    public function concluidoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'concluido_por')->withTrashed();
    }

    public function itens(): HasMany
    {
        return $this->hasMany(SolicitacaoItem::class)->orderBy('ordem')->orderBy('id');
    }

    public function participantes(): HasMany
    {
        return $this->hasMany(Participante::class);
    }

    public function comentarios(): HasMany
    {
        return $this->hasMany(Comentario::class)->orderBy('created_at');
    }

    public function anexos(): HasMany
    {
        return $this->hasMany(Anexo::class);
    }

    public function historico(): HasMany
    {
        return $this->hasMany(Historico::class)->orderBy('created_at');
    }
}
