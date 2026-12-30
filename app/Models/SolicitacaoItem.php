<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SolicitacaoItem extends Model
{
    protected $table = 'solicitacao_itens';

    protected $fillable = [
        'solicitacao_id', 'fornecedor_id', 'descricao', 'nf_numero', 'centro_custo_id', 'valor', 'vencimento',
        'forma_pagamento', 'chave_pix', 'concluido', 'concluido_em', 'concluido_por', 'ordem',
    ];

    protected function casts(): array
    {
        return [
            'valor' => 'decimal:2',
            'vencimento' => 'date',
            'concluido' => 'boolean',
            'concluido_em' => 'datetime',
            'forma_pagamento' => \App\Enums\FormaPagamento::class,
        ];
    }

    public function solicitacao(): BelongsTo
    {
        return $this->belongsTo(Solicitacao::class);
    }

    public function fornecedor(): BelongsTo
    {
        return $this->belongsTo(Fornecedor::class);
    }

    public function centroCusto(): BelongsTo
    {
        return $this->belongsTo(CentroCusto::class);
    }

    public function anexos(): HasMany
    {
        return $this->hasMany(Anexo::class, 'item_id');
    }

    /** Nome do fornecedor cadastrado ou, nos itens antigos sem fornecedor, o texto do item. */
    public function nomeFornecedor(): string
    {
        return $this->fornecedor?->nome ?? $this->descricao;
    }

    public function concluidoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'concluido_por')->withTrashed();
    }
}
