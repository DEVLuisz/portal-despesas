<?php

namespace App\Enums;

enum TipoSolicitacao: string
{
    case Despesa = 'despesa';
    case Adiantamento = 'adiantamento';
    case Compra = 'compra';

    public function label(): string
    {
        return match ($this) {
            self::Despesa => 'Despesa / Boleto',
            self::Adiantamento => 'Adiantamento a fornecedor',
            self::Compra => 'Compra',
        };
    }

    /** O que "concluída" significa para cada tipo. */
    public function significadoConclusao(): string
    {
        return match ($this) {
            self::Despesa => 'Enviada para pagamento',
            self::Adiantamento => 'Adiantamento pago',
            self::Compra => 'Compra concluída',
        };
    }

    public function icone(): string
    {
        return match ($this) {
            self::Despesa => 'banknotes',
            self::Adiantamento => 'arrow-trending-up',
            self::Compra => 'shopping-cart',
        };
    }
}
