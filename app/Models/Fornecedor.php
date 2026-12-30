<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Fornecedor extends Model
{
    protected $table = 'fornecedores';

    protected $fillable = ['nome', 'cnpj', 'ativo'];

    protected function casts(): array
    {
        return ['ativo' => 'boolean'];
    }

    /** Mesmo formato usado na importação: maiúsculas, espaços simples, sem pontuação nas pontas. */
    public static function normalizarNome(?string $nome): string
    {
        $nome = mb_strtoupper(trim((string) $nome));
        $nome = preg_replace('/\s+/u', ' ', $nome);

        return trim($nome, " .,;:-_/");
    }

    /** Encontra o fornecedor pelo nome (sem diferenciar maiúsculas) ou cadastra um novo. */
    public static function porNome(?string $nome): ?self
    {
        $nome = self::normalizarNome($nome);
        if ($nome === '') {
            return null;
        }

        return self::whereRaw('upper(nome) = ?', [$nome])->first()
            ?? self::create(['nome' => mb_substr($nome, 0, 255)]);
    }

    public function itens(): HasMany
    {
        return $this->hasMany(SolicitacaoItem::class);
    }
}
