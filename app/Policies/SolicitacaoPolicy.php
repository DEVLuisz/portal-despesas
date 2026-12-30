<?php

namespace App\Policies;

use App\Enums\StatusSolicitacao;
use App\Models\Solicitacao;
use App\Models\User;

/**
 * Quem pode fazer o quê numa solicitação.
 *
 * - Ver e comentar: quem vê a solicitação (regra de visibilidade do model).
 * - Atender (iniciar, marcar itens, concluir): Matriz, Financeiro e Admin, ou quem é responsável por ela.
 * - Reabrir: quem atende e também quem abriu.
 * - Editar e cancelar: quem abriu, enquanto ninguém começou a atender; Matriz, Financeiro e Admin enquanto estiver em aberto.
 * - Excluir: só Admin.
 */
class SolicitacaoPolicy
{
    public function create(User $user): bool
    {
        return $user->ativo;
    }

    public function view(User $user, Solicitacao $solicitacao): bool
    {
        return $user->ativo && $solicitacao->podeSerVistaPor($user);
    }

    public function comentar(User $user, Solicitacao $solicitacao): bool
    {
        return $this->view($user, $solicitacao) && $solicitacao->status !== StatusSolicitacao::Cancelada;
    }

    public function atender(User $user, Solicitacao $solicitacao): bool
    {
        return $user->ativo
            && $solicitacao->status->emAberto()
            && $solicitacao->status !== StatusSolicitacao::EmRevisao // em revisão, quem age é o revisor
            && ($user->eGestor() || $solicitacao->temParticipante($user, 'responsavel'));
    }

    public function iniciar(User $user, Solicitacao $solicitacao): bool
    {
        return $solicitacao->status === StatusSolicitacao::Aberta && $this->atender($user, $solicitacao);
    }

    public function concluir(User $user, Solicitacao $solicitacao): bool
    {
        if ($solicitacao->status === StatusSolicitacao::EmRevisao) {
            return $this->revisar($user, $solicitacao);
        }

        return $this->atender($user, $solicitacao);
    }

    /**
     * Em revisão: aprovar (concluir) ou devolver (reabrir). Pode um responsável, um gestor ou quem abriu,
     * desde que não seja quem atendeu e mandou para revisão (o Admin sempre pode).
     */
    public function revisar(User $user, Solicitacao $solicitacao): bool
    {
        if (! $user->ativo || $solicitacao->status !== StatusSolicitacao::EmRevisao) {
            return false;
        }
        if ($user->isAdmin()) {
            return true;
        }

        return $solicitacao->concluido_por !== $user->id
            && ($user->eGestor()
                || $solicitacao->solicitante_id === $user->id
                || $solicitacao->temParticipante($user, 'responsavel'));
    }

    public function reabrir(User $user, Solicitacao $solicitacao): bool
    {
        if ($solicitacao->status === StatusSolicitacao::EmRevisao) {
            return $this->revisar($user, $solicitacao);
        }
        if (! $user->ativo || $solicitacao->status->emAberto()) {
            return false;
        }

        return $user->eGestor()
            || $solicitacao->solicitante_id === $user->id
            || $solicitacao->temParticipante($user, 'responsavel');
    }

    public function editar(User $user, Solicitacao $solicitacao): bool
    {
        if (! $user->ativo || ! $solicitacao->status->emAberto()) {
            return false;
        }

        return $user->eGestor()
            || ($solicitacao->solicitante_id === $user->id && $solicitacao->status === StatusSolicitacao::Aberta);
    }

    public function cancelar(User $user, Solicitacao $solicitacao): bool
    {
        return $this->editar($user, $solicitacao);
    }

    public function excluir(User $user, Solicitacao $solicitacao): bool
    {
        return $user->ativo && $user->isAdmin();
    }
}
