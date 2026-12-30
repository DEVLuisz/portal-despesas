<?php

namespace App\Enums;

enum StatusSolicitacao: string
{
    case Aberta = 'aberta';
    case EmAndamento = 'em_andamento';
    case EmRevisao = 'em_revisao';
    case Concluida = 'concluida';
    case Cancelada = 'cancelada';

    public function label(): string
    {
        return match ($this) {
            self::Aberta => 'Aberta',
            self::EmAndamento => 'Em andamento',
            self::EmRevisao => 'Em revisão',
            self::Concluida => 'Concluída',
            self::Cancelada => 'Cancelada',
        };
    }

    /** Cor do badge (Flux UI). */
    public function cor(): string
    {
        return match ($this) {
            self::Aberta => 'blue',
            self::EmAndamento => 'amber',
            self::EmRevisao => 'purple',
            self::Concluida => 'green',
            self::Cancelada => 'zinc',
        };
    }

    /** @return list<string> */
    public static function valoresEmAberto(): array
    {
        return [self::Aberta->value, self::EmAndamento->value, self::EmRevisao->value];
    }

    public function emAberto(): bool
    {
        return in_array($this, [self::Aberta, self::EmAndamento, self::EmRevisao], true);
    }
}
