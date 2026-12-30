<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Trilha de auditoria: quem fez o quê e quando em cada solicitação. Somente inclusão. */
class Historico extends Model
{
    protected $table = 'historico';

    public const UPDATED_AT = null;

    protected $fillable = ['solicitacao_id', 'user_id', 'acao', 'status_de', 'status_para', 'detalhe', 'created_at'];

    protected function casts(): array
    {
        return ['detalhe' => 'array'];
    }

    public const ACOES = [
        'criada' => 'abriu a solicitação',
        'iniciada' => 'iniciou o atendimento',
        'concluida' => 'concluiu',
        'reaberta' => 'reabriu',
        'enviada_revisao' => 'concluiu e enviou para revisão',
        'revisada' => 'revisou e aprovou',
        'comentada' => 'comentou',
        'item_concluido' => 'concluiu um item',
        'item_reaberto' => 'desmarcou um item',
        'cancelada' => 'cancelou',
        'anexo_incluido' => 'anexou arquivo',
        'editada' => 'editou',
    ];

    public function solicitacao(): BelongsTo
    {
        return $this->belongsTo(Solicitacao::class);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }

    public function descricaoAcao(): string
    {
        return self::ACOES[$this->acao] ?? $this->acao;
    }
}
