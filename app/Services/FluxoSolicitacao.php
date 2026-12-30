<?php

namespace App\Services;

use App\Enums\StatusSolicitacao;
use App\Models\Anexo;
use App\Models\Comentario;
use App\Models\Fornecedor;
use App\Models\Historico;
use App\Models\Solicitacao;
use App\Models\SolicitacaoItem;
use App\Models\User;
use App\Notifications\SolicitacaoAtualizada;
use App\Support\Arquivos;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Todas as mudanças numa solicitação passam por aqui: cada uma grava o histórico (auditoria)
 * e avisa por e-mail quem está envolvido. As permissões são conferidas antes, na tela (SolicitacaoPolicy).
 */
class FluxoSolicitacao
{
    /**
     * @param  array{tipo:string, unidade_id:int, titulo:string, descricao:?string, prazo:?string}  $dados
     * @param  list<array<string,mixed>>  $itens
     * @param  list<UploadedFile>  $arquivos  anexos gerais
     * @param  array<int,list<UploadedFile>>  $arquivosItens  anexos por item (índice do item em $itens)
     * @param  list<int>  $responsaveis
     * @param  list<int>  $atribuidos
     */
    public function criar(User $autor, array $dados, array $itens, array $arquivos = [], array $arquivosItens = [],
        array $responsaveis = [], array $atribuidos = []): Solicitacao
    {
        $solicitacao = DB::transaction(function () use ($autor, $dados, $itens, $arquivos, $arquivosItens, $responsaveis, $atribuidos) {
            $s = Solicitacao::create([
                'tipo' => $dados['tipo'],
                'unidade_id' => $dados['unidade_id'],
                'titulo' => trim($dados['titulo']),
                'descricao' => $this->textoOuNulo($dados['descricao'] ?? null),
                'prazo' => $dados['prazo'] ?: null,
                'requer_revisao' => (bool) ($dados['requer_revisao'] ?? false),
                'status' => StatusSolicitacao::Aberta,
                'solicitante_id' => $autor->id,
            ]);

            $this->registrar($s, $autor, 'criada', null, StatusSolicitacao::Aberta);
            $this->salvarItens($s, $itens, $arquivosItens, $autor);
            $this->salvarAnexos($s, $autor, $arquivos);
            $this->salvarParticipantes($s, $responsaveis, $atribuidos);

            return $s;
        });

        $this->notificar($solicitacao, 'criada', $autor);

        return $solicitacao;
    }

    /** Edição: dados, itens (inclui, altera e remove), anexos novos e participantes. */
    public function atualizar(Solicitacao $s, User $autor, array $dados, array $itens, array $arquivos = [],
        array $arquivosItens = [], array $responsaveis = [], array $atribuidos = []): void
    {
        DB::transaction(function () use ($s, $autor, $dados, $itens, $arquivos, $arquivosItens, $responsaveis, $atribuidos) {
            $s->fill([
                'tipo' => $dados['tipo'],
                'unidade_id' => $dados['unidade_id'],
                'titulo' => trim($dados['titulo']),
                'descricao' => $this->textoOuNulo($dados['descricao'] ?? null),
                'prazo' => $dados['prazo'] ?: null,
                'requer_revisao' => (bool) ($dados['requer_revisao'] ?? $s->requer_revisao),
            ]);
            $alterados = array_keys($s->getDirty());
            $s->save();

            $antes = $this->retratoItens($s);
            $this->salvarItens($s, $itens, $arquivosItens, $autor);
            if ($antes !== $this->retratoItens($s)) {
                $alterados[] = 'itens';
            }
            if ($arquivos) {
                $alterados[] = 'anexos';
            }
            $this->salvarAnexos($s, $autor, $arquivos);
            $this->salvarParticipantes($s, $responsaveis, $atribuidos);

            $this->registrar($s, $autor, 'editada', detalhe: ['campos' => array_values(array_unique($alterados))]);
        });
    }

    public function iniciar(Solicitacao $s, User $autor): void
    {
        $this->mudarStatus($s, $autor, StatusSolicitacao::EmAndamento, 'iniciada');
        $this->notificar($s, 'iniciada', $autor);
    }

    /**
     * Conclui a solicitação inteira: os itens ainda pendentes são marcados como concluídos.
     * Com "É necessário revisar", a primeira conclusão manda para revisão; a aprovação (de outra pessoa) conclui.
     * Quem atendeu continua como concluido_por, para o painel.
     */
    public function concluir(Solicitacao $s, User $autor): void
    {
        $paraRevisao = $s->requer_revisao && $s->status !== StatusSolicitacao::EmRevisao;

        DB::transaction(function () use ($s, $autor, $paraRevisao) {
            $s->itens()->where('concluido', false)->update([
                'concluido' => true,
                'concluido_em' => now(),
                'concluido_por' => $autor->id,
            ]);

            if ($paraRevisao) {
                $s->concluido_por = $autor->id;
                $this->mudarStatus($s, $autor, StatusSolicitacao::EmRevisao, 'enviada_revisao');

                return;
            }

            $aprovacao = $s->status === StatusSolicitacao::EmRevisao;
            $s->concluido_em = now();
            $s->concluido_por = $aprovacao && $s->concluido_por ? $s->concluido_por : $autor->id;
            $this->mudarStatus($s, $autor, StatusSolicitacao::Concluida, $aprovacao ? 'revisada' : 'concluida');
        });

        $this->notificar($s, $paraRevisao ? 'enviada_revisao' : 'concluida', $autor);
    }

    /** Marca ou desmarca um item. Marcar um item de uma solicitação "aberta" também a inicia. */
    public function alternarItem(SolicitacaoItem $item, User $autor): void
    {
        DB::transaction(function () use ($item, $autor) {
            $s = $item->solicitacao;
            $concluir = ! $item->concluido;

            $item->forceFill([
                'concluido' => $concluir,
                'concluido_em' => $concluir ? now() : null,
                'concluido_por' => $concluir ? $autor->id : null,
            ])->save();

            $this->registrar($s, $autor, $concluir ? 'item_concluido' : 'item_reaberto', detalhe: [
                'item_id' => $item->id,
                'item' => Str::limit($item->nomeFornecedor(), 120),
            ]);

            if ($concluir && $s->status === StatusSolicitacao::Aberta) {
                $this->mudarStatus($s, $autor, StatusSolicitacao::EmAndamento, 'iniciada');
            }
        });
    }

    public function reabrir(Solicitacao $s, User $autor, ?string $motivo = null): void
    {
        $s->concluido_em = null;
        $s->concluido_por = null;
        $this->mudarStatus($s, $autor, StatusSolicitacao::Aberta, 'reaberta', $this->motivo($motivo));
        $this->notificar($s, 'reaberta', $autor, $motivo);
    }

    public function cancelar(Solicitacao $s, User $autor, ?string $motivo = null): void
    {
        $this->mudarStatus($s, $autor, StatusSolicitacao::Cancelada, 'cancelada', $this->motivo($motivo));
        $this->notificar($s, 'cancelada', $autor, $motivo);
    }

    /** @param  list<UploadedFile>  $arquivos */
    public function comentar(Solicitacao $s, User $autor, string $mensagem, array $arquivos = [], ?int $parentId = null): Comentario
    {
        $comentario = DB::transaction(function () use ($s, $autor, $mensagem, $arquivos, $parentId) {
            $c = $s->comentarios()->create([
                'user_id' => $autor->id,
                'parent_id' => $parentId && $s->comentarios()->whereKey($parentId)->exists() ? $parentId : null,
                'mensagem' => trim($mensagem),
            ]);

            $this->salvarAnexos($s, $autor, $arquivos, comentario: $c);
            $this->registrar($s, $autor, 'comentada', detalhe: ['comentario_id' => $c->id]);
            $s->touch();

            return $c;
        });

        $this->notificar($s, 'comentada', $autor, $mensagem);

        return $comentario;
    }

    /** @param  list<UploadedFile>  $arquivos  anexos avulsos, incluídos depois da abertura */
    public function anexar(Solicitacao $s, User $autor, array $arquivos): void
    {
        DB::transaction(function () use ($s, $autor, $arquivos) {
            $this->salvarAnexos($s, $autor, $arquivos);
            $s->touch();
        });
    }

    /** Exclusão definitiva (só Admin): apaga também os arquivos novos. Os arquivos migrados ficam no disco. */
    public function excluir(Solicitacao $s): void
    {
        $caminhos = $s->anexos()->whereNull('legado_file_guid')->pluck('caminho');

        DB::transaction(function () use ($s) {
            // Vinda do HumHub: a sincronização com o portal antigo não deve trazê-la de volta
            if ($s->legado_task_id) {
                DB::table('legado_excluidas')->insertOrIgnore([
                    'legado_task_id' => $s->legado_task_id,
                    'excluida_em' => now(),
                ]);
            }
            $s->delete();
        });

        $disco = Storage::disk('anexos');
        foreach ($caminhos as $caminho) {
            $disco->delete($caminho);
        }
    }

    // ------------------------------------------------------------------

    private function mudarStatus(Solicitacao $s, User $autor, StatusSolicitacao $para, string $acao, ?array $detalhe = null): void
    {
        $de = $s->status;
        $s->status = $para;
        $s->save();

        $this->registrar($s, $autor, $acao, $de, $para, $detalhe);
    }

    private function registrar(Solicitacao $s, User $autor, string $acao, ?StatusSolicitacao $de = null,
        ?StatusSolicitacao $para = null, ?array $detalhe = null): void
    {
        Historico::create([
            'solicitacao_id' => $s->id,
            'user_id' => $autor->id,
            'acao' => $acao,
            'status_de' => $de?->value,
            'status_para' => $para?->value,
            'detalhe' => $detalhe,
            'created_at' => now(),
        ]);
    }

    /**
     * Grava os itens: com "id" altera, sem "id" inclui, e os que sumiram da lista são removidos.
     *
     * @param  list<array<string,mixed>>  $itens
     * @param  array<int,list<UploadedFile>>  $arquivosItens
     */
    private function salvarItens(Solicitacao $s, array $itens, array $arquivosItens, User $autor): void
    {
        $mantidos = [];

        foreach (array_values($itens) as $ordem => $dados) {
            $fornecedor = Fornecedor::porNome($dados['fornecedor'] ?? null);
            $descricao = trim((string) ($dados['descricao'] ?? '')) ?: ($fornecedor?->nome ?? '(sem descrição)');

            $valores = [
                'fornecedor_id' => $fornecedor?->id,
                'descricao' => Str::limit($descricao, 497),
                'nf_numero' => $this->textoOuNulo($dados['nf_numero'] ?? null, 30),
                'centro_custo_id' => ($dados['centro_custo_id'] ?? null) ?: null,
                'valor' => $dados['valor'] ?? null,
                'vencimento' => ($dados['vencimento'] ?? null) ?: null,
                'forma_pagamento' => ($dados['forma_pagamento'] ?? null) ?: null,
                'chave_pix' => ($dados['forma_pagamento'] ?? null) === 'pix' ? $this->textoOuNulo($dados['chave_pix'] ?? null, 255) : null,
                'ordem' => $ordem,
            ];

            $item = ! empty($dados['id']) ? $s->itens()->whereKey($dados['id'])->first() : null;
            $item ? $item->update($valores) : $item = $s->itens()->create($valores);
            $mantidos[] = $item->id;

            $this->salvarAnexos($s, $autor, $arquivosItens[$ordem] ?? [], item: $item);
        }

        $s->itens()->whereNotIn('id', $mantidos)->get()->each->delete();
    }

    /** @param  list<int>  $responsaveis  @param  list<int>  $atribuidos */
    private function salvarParticipantes(Solicitacao $s, array $responsaveis, array $atribuidos): void
    {
        $desejados = collect($responsaveis)->map(fn ($id) => [(int) $id, 'responsavel'])
            ->concat(collect($atribuidos)->map(fn ($id) => [(int) $id, 'atribuido']))
            ->unique(fn ($p) => $p[0].'-'.$p[1]);

        $s->participantes()->get()
            ->reject(fn ($p) => $desejados->contains(fn ($d) => $d[0] === $p->user_id && $d[1] === $p->papel))
            ->each->delete();

        $validos = User::whereIn('id', $desejados->pluck(0))->pluck('id')->all();
        foreach ($desejados as [$userId, $papel]) {
            if (in_array($userId, $validos, true)) {
                $s->participantes()->firstOrCreate(['user_id' => $userId, 'papel' => $papel]);
            }
        }
    }

    /** @param  list<UploadedFile>  $arquivos */
    private function salvarAnexos(Solicitacao $s, User $autor, array $arquivos, ?SolicitacaoItem $item = null, ?Comentario $comentario = null): void
    {
        $disco = Storage::disk('anexos');
        $novos = 0;

        foreach (array_filter($arquivos) as $arquivo) {
            $nome = Arquivos::nomeSeguro($arquivo->getClientOriginalName());
            $pasta = 'portal/'.now()->format('Y/m').'/'.Str::uuid();
            $caminho = $disco->putFileAs($pasta, $arquivo, $nome);

            Anexo::create([
                'solicitacao_id' => $s->id,
                'item_id' => $item?->id,
                'comentario_id' => $comentario?->id,
                'nome_original' => Str::limit($arquivo->getClientOriginalName(), 250, '') ?: $nome,
                'caminho' => $caminho,
                'mime' => $arquivo->getMimeType(),
                'tamanho' => $arquivo->getSize(),
                'sha1' => sha1_file($arquivo->getRealPath()) ?: null,
                'enviado_por' => $autor->id,
            ]);
            $novos++;
        }

        if ($novos && ! $comentario) {
            $this->registrar($s, $autor, 'anexo_incluido', detalhe: array_filter([
                'quantidade' => $novos,
                'item' => $item ? Str::limit($item->nomeFornecedor(), 120) : null,
            ]));
        }
    }

    /**
     * Quem recebe o e-mail de cada evento (nunca quem fez a ação):
     *  - nova solicitação: responsáveis e atribuídos;
     *  - mudança de status e comentário: quem abriu, responsáveis, atribuídos e quem já comentou.
     */
    public function destinatarios(Solicitacao $s, string $evento, User $autor): Collection
    {
        $ids = $s->participantes()->pluck('user_id');

        if ($evento !== 'criada') {
            $ids->push($s->solicitante_id);
            // Sem a relação comentarios(): o orderBy dela com DISTINCT quebra no PostgreSQL
            $ids = $ids->concat(Comentario::where('solicitacao_id', $s->id)->distinct()->pluck('user_id'));
        }

        return User::whereIn('id', $ids->unique()->reject(fn ($id) => $id === $autor->id))
            ->where('ativo', true)
            ->get();
    }

    private function notificar(Solicitacao $s, string $evento, User $autor, ?string $texto = null): void
    {
        $destinatarios = $this->destinatarios($s, $evento, $autor);
        if ($destinatarios->isEmpty()) {
            return;
        }

        $notificacao = new SolicitacaoAtualizada($s, $evento, $autor->name, $texto, $autor->id);

        // Sino: gravado na hora (não depende da fila). E-mail: pela fila, só para quem tem endereço real.
        Notification::sendNow($destinatarios, $notificacao, ['database']);

        $comEmail = $destinatarios->filter->recebeEmail();
        if ($comEmail->isNotEmpty()) {
            Notification::send($comEmail, $notificacao);
        }
    }

    private function retratoItens(Solicitacao $s): array
    {
        return $s->itens()->get(['id', 'fornecedor_id', 'descricao', 'nf_numero', 'centro_custo_id', 'valor',
            'vencimento', 'forma_pagamento', 'chave_pix', 'ordem'])->toArray();
    }

    private function motivo(?string $motivo): ?array
    {
        $motivo = $this->textoOuNulo($motivo, 1000);

        return $motivo ? ['motivo' => $motivo] : null;
    }

    private function textoOuNulo(?string $texto, ?int $limite = null): ?string
    {
        $texto = trim((string) $texto);

        return $texto === '' ? null : ($limite ? Str::limit($texto, $limite - 3) : $texto);
    }
}
