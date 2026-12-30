<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Responsável ou atribuído numa solicitação (task_user no HumHub). */
class Participante extends Model
{
    protected $table = 'solicitacao_participantes';

    protected $fillable = ['solicitacao_id', 'user_id', 'papel'];

    public function solicitacao(): BelongsTo
    {
        return $this->belongsTo(Solicitacao::class);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }
}
