<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Anexo extends Model
{
    protected $table = 'anexos';

    protected $fillable = [
        'solicitacao_id', 'item_id', 'comentario_id', 'nome_original', 'caminho', 'mime', 'tamanho', 'sha1', 'enviado_por',
    ];

    public function solicitacao(): BelongsTo
    {
        return $this->belongsTo(Solicitacao::class);
    }

    public function comentario(): BelongsTo
    {
        return $this->belongsTo(Comentario::class);
    }

    public function enviadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'enviado_por')->withTrashed();
    }

    public function tamanhoLegivel(): string
    {
        $b = (int) $this->tamanho;

        return match (true) {
            $b >= 1048576 => number_format($b / 1048576, 1, ',', '.').' MB',
            $b >= 1024 => number_format($b / 1024, 0, ',', '.').' KB',
            default => $b.' B',
        };
    }
}
