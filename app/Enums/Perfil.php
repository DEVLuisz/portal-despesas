<?php

namespace App\Enums;

enum Perfil: string
{
    case Solicitante = 'solicitante';
    case Matriz = 'matriz';
    case Financeiro = 'financeiro';
    case Admin = 'admin';

    public function label(): string
    {
        return match ($this) {
            self::Solicitante => 'Solicitante',
            self::Matriz => 'Matriz',
            self::Financeiro => 'Financeiro',
            self::Admin => 'Administrador',
        };
    }

    /** Matriz, Financeiro e Admin enxergam as solicitações de todas as unidades. */
    public function veTodasUnidades(): bool
    {
        return $this !== self::Solicitante;
    }
}
