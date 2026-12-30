<?php

namespace App\Enums;

enum FormaPagamento: string
{
    case Boleto = 'boleto';
    case Pix = 'pix';
    case Transferencia = 'transferencia';
    case Outro = 'outro';

    public function label(): string
    {
        return match ($this) {
            self::Boleto => 'Boleto',
            self::Pix => 'PIX',
            self::Transferencia => 'Transferência',
            self::Outro => 'Outro',
        };
    }
}
