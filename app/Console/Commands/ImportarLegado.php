<?php

namespace App\Console\Commands;

use App\Models\Solicitacao;
use App\Support\Arquivos;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Importa o portal antigo (HumHub "ravanet", módulo Tarefas) para o banco novo.
 *
 * Pode ser executado várias vezes: cada registro é identificado pelo seu legado_*_id
 * e atualizado em vez de duplicado. Usuários existentes não têm senha, perfil ou
 * unidade sobrescritos (podem ter sido ajustados no sistema novo).
 *
 * Enquanto os dois portais convivem (sincronização periódica), as tarefas já alteradas no
 * portal novo (iniciadas, concluídas, editadas, com item marcado...) não têm status, dados,
 * itens nem participantes sobrescritos, e as excluídas no portal novo não voltam.
 * Comentários, histórico e anexos novos do HumHub continuam sendo trazidos para elas.
 */
class ImportarLegado extends Command
{
    protected $signature = 'legado:importar
        {--sem-arquivos : Registra os anexos no banco mas não copia os arquivos}';

    protected $description = 'Importa usuários, solicitações, itens, comentários, histórico e anexos do HumHub';

    private const TASK = 'humhub\\modules\\tasks\\models\\Task';
    private const COMMENT = 'humhub\\modules\\comment\\models\\Comment';
    private const ACTIVITY = 'humhub\\modules\\activity\\models\\Activity';

    private const ACOES = [
        'humhub\\modules\\tasks\\activities\\TaskStartActivity' => 'iniciada',
        'humhub\\modules\\tasks\\activities\\TaskCompletedActivity' => 'concluida',
        'humhub\\modules\\tasks\\activities\\TaskResetActivity' => 'reaberta',
        'humhub\\modules\\tasks\\activities\\TaskReviewedActivity' => 'revisada',
        'humhub\\modules\\content\\activities\\ContentCreated' => 'criada',
        'humhub\\modules\\comment\\activities\\NewComment' => 'comentada',
    ];

    private Connection $legado;

    /** @var array<int,int> legado user id → id novo */
    private array $usuarios = [];

    /** @var array<int,int> legado task id → id novo */
    private array $solicitacoes = [];

    /** @var array<int,int> legado comment id → id novo */
    private array $comentarios = [];

    /** @var array<int,int> legado comment id → legado task id (inclui respostas) */
    private array $comentarioTarefa = [];

    private int $usuarioPadrao;

    /** @var array<int,true> legado task id das tarefas que a sincronização não deve sobrescrever */
    private array $protegidas = [];

    /** @var array<int,true> legado task id das tarefas excluídas no portal novo */
    private array $excluidas = [];

    private array $avisos = [];

    public function handle(): int
    {
        $this->legado = DB::connection('legado');
        $inicio = microtime(true);

        $this->excluidas = array_fill_keys(DB::table('legado_excluidas')->pluck('legado_task_id')->all(), true);
        $this->protegidas = array_fill_keys(Solicitacao::alteradasNoPortal()->pluck('legado_task_id')->all(), true)
            + $this->excluidas;
        if ($this->protegidas) {
            $this->line(sprintf('Alteradas ou excluídas no portal novo (não sobrescritas): %d', count($this->protegidas)));
        }

        $this->importarUnidades();
        $this->importarUsuarios();
        $this->importarFotos();
        $this->importarSolicitacoes();
        $this->importarItens();
        $this->importarParticipantes();
        $this->importarComentarios();
        $this->importarHistorico();
        $this->atualizarConclusao();
        $this->importarAnexos();

        // Valor, NF, centro de custo e vencimento a partir do texto dos itens (só preenche campos vazios)
        $this->call('legado:estruturar-itens');

        $this->newLine();
        $this->table(['Tabela', 'Registros'], collect([
            'unidades', 'users', 'solicitacoes', 'solicitacao_itens', 'solicitacao_participantes',
            'comentarios', 'historico', 'anexos',
        ])->map(fn ($t) => [$t, number_format(DB::table($t)->count(), 0, ',', '.')])->all());

        foreach ($this->avisos as $aviso) {
            $this->warn($aviso);
        }

        $this->info(sprintf('Importação concluída em %.0f s.', microtime(true) - $inicio));

        return self::SUCCESS;
    }

    private function importarUnidades(): void
    {
        $agora = now();
        $nomes = collect(config('legado.spaces'))->pluck('unidade')->unique()->values();

        DB::table('unidades')->upsert(
            $nomes->map(fn ($n) => [
                'nome' => $n, 'grupo' => config("legado.grupos.{$n}"), 'ativo' => true, 'created_at' => $agora, 'updated_at' => $agora,
            ])->all(),
            ['nome'],
            ['updated_at']
        );

        $this->line("Unidades: {$nomes->count()}");
    }

    private function importarUsuarios(): void
    {
        $unidades = DB::table('unidades')->pluck('id', 'nome');
        $spaces = config('legado.spaces');
        $perfis = config('legado.perfis');

        // Unidade de cada usuário = Space onde ele mais abriu tarefas
        $unidadePorUsuario = [];
        $abertas = $this->legado->table('task as t')
            ->join('content as c', fn ($j) => $j->on('c.object_id', '=', 't.id')->where('c.object_model', self::TASK))
            ->join('space as s', 's.contentcontainer_id', '=', 'c.contentcontainer_id')
            ->selectRaw('t.created_by as user_id, s.id as space_id, COUNT(*) as n')
            ->groupBy('t.created_by', 's.id')
            ->orderByDesc('n')
            ->get();
        foreach ($abertas as $r) {
            if (! isset($unidadePorUsuario[$r->user_id]) && isset($spaces[$r->space_id])) {
                $unidadePorUsuario[$r->user_id] = $unidades[$spaces[$r->space_id]['unidade']];
            }
        }

        // Senha atual de cada usuário (última linha de user_password)
        $senhas = $this->legado->table('user_password as p')
            ->whereRaw('p.id = (SELECT MAX(p2.id) FROM user_password p2 WHERE p2.user_id = p.user_id)')
            ->get()->keyBy('user_id');

        $existentes = DB::table('users')->whereNotNull('legado_user_id')->pluck('id', 'legado_user_id');
        $emailsUsados = DB::table('users')->get(['email', 'legado_user_id'])
            ->mapWithKeys(fn ($r) => [mb_strtolower($r->email) => $r->legado_user_id])->all();

        $legados = $this->legado->table('user as u')
            ->join('profile as p', 'p.user_id', '=', 'u.id')
            ->select('u.id', 'u.username', 'u.email', 'u.status', 'u.created_at', 'u.updated_at', 'p.firstname', 'p.lastname')
            ->orderBy('u.id')->get();

        foreach ($legados as $u) {
            $nome = trim("{$u->firstname} {$u->lastname}") ?: $u->username;
            $email = mb_strtolower(trim((string) $u->email));
            if ($email === '' || (isset($emailsUsados[$email]) && $emailsUsados[$email] != $u->id)) {
                $email = "legado{$u->id}@sem-email.invalid";
            }
            $emailsUsados[$email] = $u->id;

            $basico = [
                'name' => $nome,
                'username' => $u->username ?: null,
                'email' => $email,
                'ativo' => (int) $u->status === 1,
                'updated_at' => $u->updated_at ?? now(),
            ];

            if (isset($existentes[$u->id])) {
                DB::table('users')->where('id', $existentes[$u->id])->update($basico);
                $this->usuarios[$u->id] = $existentes[$u->id];
                continue;
            }

            $senha = $senhas[$u->id] ?? null;
            $this->usuarios[$u->id] = DB::table('users')->insertGetId($basico + [
                'legado_user_id' => $u->id,
                'perfil' => $perfis[$u->id] ?? 'solicitante',
                'unidade_id' => $unidadePorUsuario[$u->id] ?? null,
                'password' => null,
                'legado_senha_algoritmo' => $senha?->algorithm,
                'legado_senha_hash' => $senha?->password,
                'legado_senha_salt' => $senha?->salt,
                'email_verified_at' => $u->created_at,
                'created_at' => $u->created_at ?? now(),
            ]);
        }

        // Autor "padrão" para registros cujo usuário não existe mais (usuário administrador)
        $this->usuarioPadrao = $this->usuarios[1] ?? reset($this->usuarios);

        $this->line('Usuários: '.count($this->usuarios));
    }

    /**
     * Foto de perfil do HumHub. Não mexe em quem enviou ou removeu a foto no portal novo.
     * O nome leva um pedaço do hash, para o navegador buscar de novo quando a foto mudar.
     */
    private function importarFotos(): void
    {
        $origem = rtrim(str_replace('\\', '/', config('legado.fotos_path')), '/');
        if (! is_dir($origem)) {
            $this->avisos[] = "Pasta de fotos não encontrada: {$origem}";

            return;
        }

        $disco = Storage::disk('fotos');
        $atuais = DB::table('users')->whereNotNull('legado_user_id')->pluck('foto', 'legado_user_id');
        $com = 0;

        foreach ($this->legado->table('user')->pluck('guid', 'id') as $legadoId => $guid) {
            if (! isset($this->usuarios[$legadoId]) || ! $guid) {
                continue;
            }
            $atual = $atuais[$legadoId] ?? null;
            if ($atual !== null && ! str_starts_with($atual, 'legado/')) {
                continue; // enviada ou removida no portal novo
            }

            $src = "{$origem}/{$guid}.jpg";
            $nova = is_file($src) ? "legado/{$guid}-".substr(md5_file($src), 0, 8).'.jpg' : null;

            if ($nova && ! $disco->exists($nova)) {
                $disco->put($nova, file_get_contents($src));
            }
            if ($nova !== $atual) {
                DB::table('users')->where('id', $this->usuarios[$legadoId])->update(['foto' => $nova]);
                if ($atual && $disco->exists($atual)) {
                    $disco->delete($atual);
                }
            }
            $com += $nova ? 1 : 0;
        }

        $this->line("Fotos: {$com}");
    }

    private function usuario(?int $legadoId): int
    {
        if ($legadoId && isset($this->usuarios[$legadoId])) {
            return $this->usuarios[$legadoId];
        }

        $this->avisos['usuario'] = 'Alguns registros apontavam para usuários inexistentes e foram atribuídos a usuário administrador.';

        return $this->usuarioPadrao;
    }

    private function importarSolicitacoes(): void
    {
        $unidades = DB::table('unidades')->pluck('id', 'nome');
        $spaces = config('legado.spaces');
        $status = config('legado.status');
        $total = 0;

        $this->legado->table('task as t')
            ->join('content as c', fn ($j) => $j->on('c.object_id', '=', 't.id')->where('c.object_model', self::TASK))
            ->join('space as s', 's.contentcontainer_id', '=', 'c.contentcontainer_id')
            ->whereIn('s.id', array_keys($spaces))
            ->select('t.*', 's.id as space_id', 'c.created_by as content_created_by')
            ->orderBy('t.id')
            ->chunk(1000, function ($tarefas) use ($unidades, $spaces, $status, &$total) {
                $linhas = [];
                foreach ($tarefas as $t) {
                    if (isset($this->protegidas[$t->id])) {
                        continue;
                    }
                    $space = $spaces[$t->space_id];
                    $linhas[] = [
                        'legado_task_id' => $t->id,
                        'tipo' => $space['tipo'],
                        'unidade_id' => $unidades[$space['unidade']],
                        'titulo' => Str::limit(trim((string) $t->title), 497) ?: '(sem título)',
                        'descricao' => $t->description,
                        'status' => $status[(int) $t->status] ?? 'aberta',
                        'requer_revisao' => (bool) $t->review,
                        'prazo' => $t->end_datetime,
                        'solicitante_id' => $this->usuario($t->created_by ?: $t->content_created_by),
                        'created_at' => $t->created_at,
                        'updated_at' => $t->updated_at ?? $t->created_at,
                    ];
                }
                if (! $linhas) {
                    return;
                }
                DB::table('solicitacoes')->upsert($linhas, ['legado_task_id'], [
                    'tipo', 'unidade_id', 'titulo', 'descricao', 'status', 'requer_revisao', 'prazo',
                    'solicitante_id', 'created_at', 'updated_at',
                ]);
                $total += count($linhas);
            });

        $this->solicitacoes = DB::table('solicitacoes')->whereNotNull('legado_task_id')->pluck('id', 'legado_task_id')->all();
        $this->line("Solicitações: {$total}");
    }

    private function importarItens(): void
    {
        $total = 0;
        $this->legado->table('task_item')->orderBy('id')->chunk(2000, function ($itens) use (&$total) {
            $linhas = [];
            foreach ($itens as $i) {
                if (! isset($this->solicitacoes[$i->task_id]) || isset($this->protegidas[$i->task_id])) {
                    continue;
                }
                $texto = trim((string) $i->title);
                if (trim((string) $i->description) !== '') {
                    $texto .= ' - '.trim($i->description);
                }
                $linhas[] = [
                    'legado_task_item_id' => $i->id,
                    'solicitacao_id' => $this->solicitacoes[$i->task_id],
                    'descricao' => Str::limit($texto, 497) ?: '(sem descrição)',
                    'concluido' => (bool) $i->completed,
                    'ordem' => (int) $i->sort_order,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }
            if (! $linhas) {
                return;
            }
            DB::table('solicitacao_itens')->upsert($linhas, ['legado_task_item_id'], ['solicitacao_id', 'descricao', 'concluido', 'ordem', 'updated_at']);
            $total += count($linhas);
        });

        $this->line("Itens (fornecedores): {$total}");
    }

    private function importarParticipantes(): void
    {
        $papeis = config('legado.papeis');
        $total = 0;
        $this->legado->table('task_user')->orderBy('id')->chunk(2000, function ($rows) use ($papeis, &$total) {
            $linhas = [];
            foreach ($rows as $r) {
                if (! isset($this->solicitacoes[$r->task_id]) || ! isset($this->usuarios[$r->user_id])
                    || isset($this->protegidas[$r->task_id])) {
                    continue;
                }
                $papel = $papeis[(int) $r->user_type] ?? 'atribuido';
                $chave = "{$r->task_id}-{$r->user_id}-{$papel}";
                $linhas[$chave] = [
                    'solicitacao_id' => $this->solicitacoes[$r->task_id],
                    'user_id' => $this->usuarios[$r->user_id],
                    'papel' => $papel,
                    'created_at' => $r->created_at ?? now(),
                    'updated_at' => $r->updated_at ?? now(),
                ];
            }
            if ($linhas) {
                DB::table('solicitacao_participantes')->upsert(array_values($linhas), ['solicitacao_id', 'user_id', 'papel'], ['updated_at']);
            }
            $total += count($linhas);
        });

        $this->line("Participantes: {$total}");
    }

    private function importarComentarios(): void
    {
        $todos = $this->legado->table('comment')
            ->whereIn('object_model', [self::TASK, self::COMMENT])
            ->orderBy('id')->get();

        // Descobre a tarefa de cada comentário (respostas apontam para outro comentário)
        $porId = $todos->keyBy('id');
        foreach ($todos as $c) {
            $atual = $c;
            for ($n = 0; $n < 10 && $atual && $atual->object_model === self::COMMENT; $n++) {
                $atual = $porId[$atual->object_id] ?? null;
            }
            if ($atual && $atual->object_model === self::TASK && isset($this->solicitacoes[$atual->object_id])) {
                $this->comentarioTarefa[$c->id] = (int) $atual->object_id;
            }
        }

        // Primeiro os comentários diretos, depois as respostas (precisam do parent_id novo)
        foreach ([self::TASK, self::COMMENT] as $nivel) {
            $linhas = [];
            foreach ($todos->where('object_model', $nivel) as $c) {
                if (! isset($this->comentarioTarefa[$c->id])) {
                    continue;
                }
                $linhas[] = [
                    'legado_comment_id' => $c->id,
                    'solicitacao_id' => $this->solicitacoes[$this->comentarioTarefa[$c->id]],
                    'user_id' => $this->usuario($c->created_by),
                    'parent_id' => $nivel === self::COMMENT ? ($this->comentarios[$c->object_id] ?? null) : null,
                    'mensagem' => (string) $c->message,
                    'created_at' => $c->created_at,
                    'updated_at' => $c->updated_at ?? $c->created_at,
                ];
            }
            foreach (array_chunk($linhas, 1000) as $lote) {
                DB::table('comentarios')->upsert($lote, ['legado_comment_id'], ['solicitacao_id', 'user_id', 'parent_id', 'mensagem', 'updated_at']);
            }
            $this->comentarios = DB::table('comentarios')->whereNotNull('legado_comment_id')->pluck('id', 'legado_comment_id')->all();
        }

        $this->line('Comentários: '.count($this->comentarios));
    }

    private function importarHistorico(): void
    {
        $total = 0;
        $this->legado->table('activity as a')
            ->join('content as c', fn ($j) => $j->on('c.object_id', '=', 'a.id')->where('c.object_model', self::ACTIVITY))
            ->whereIn('a.class', array_keys(self::ACOES))
            ->whereIn('a.object_model', [self::TASK, self::COMMENT])
            ->select('a.id', 'a.class', 'a.object_model', 'a.object_id', 'c.created_by', 'c.created_at')
            ->orderBy('a.id')
            ->chunk(2000, function ($atividades) use (&$total) {
                $linhas = [];
                foreach ($atividades as $a) {
                    $acao = self::ACOES[$a->class];
                    $detalhe = null;
                    if ($a->object_model === self::COMMENT) {
                        $taskId = $this->comentarioTarefa[$a->object_id] ?? null;
                        $detalhe = isset($this->comentarios[$a->object_id]) ? json_encode(['comentario_id' => $this->comentarios[$a->object_id]]) : null;
                    } else {
                        $taskId = (int) $a->object_id;
                    }
                    if (! $taskId || ! isset($this->solicitacoes[$taskId])) {
                        continue;
                    }
                    $linhas[] = [
                        'legado_activity_id' => $a->id,
                        'solicitacao_id' => $this->solicitacoes[$taskId],
                        'user_id' => $this->usuario($a->created_by),
                        'acao' => $acao,
                        'status_para' => match ($acao) {
                            'criada' => 'aberta', 'iniciada' => 'em_andamento', 'concluida' => 'concluida',
                            'reaberta' => 'aberta', default => null,
                        },
                        'detalhe' => $detalhe,
                        'created_at' => $a->created_at,
                    ];
                }
                if ($linhas) {
                    DB::table('historico')->upsert($linhas, ['legado_activity_id'], ['solicitacao_id', 'user_id', 'acao', 'status_para', 'detalhe', 'created_at']);
                }
                $total += count($linhas);
            });

        $this->line("Histórico (eventos): {$total}");
    }

    /** concluido_em / concluido_por = último evento "concluida" das solicitações concluídas. */
    private function atualizarConclusao(): void
    {
        DB::statement(<<<'SQL'
            UPDATE solicitacoes s
               SET concluido_em = h.created_at, concluido_por = h.user_id
              FROM (SELECT DISTINCT ON (solicitacao_id) solicitacao_id, created_at, user_id
                      FROM historico WHERE acao = 'concluida'
                     ORDER BY solicitacao_id, created_at DESC) h
             WHERE h.solicitacao_id = s.id AND s.status = 'concluida' AND s.legado_task_id IS NOT NULL
               -- alteradas no portal novo (Solicitacao::scopeAlteradasNoPortal): quem concluiu é gravado lá
               AND NOT EXISTS (SELECT 1 FROM historico p
                                WHERE p.solicitacao_id = s.id AND p.legado_activity_id IS NULL
                                  AND p.acao NOT IN ('criada', 'comentada'))
        SQL);

        // Concluídas sem evento de conclusão no HumHub: usa a última atualização (autor desconhecido)
        DB::statement(<<<'SQL'
            UPDATE solicitacoes SET concluido_em = updated_at
             WHERE status = 'concluida' AND concluido_em IS NULL AND legado_task_id IS NOT NULL
        SQL);

        // Garante o evento "criada" mesmo quando o HumHub não registrou a atividade
        DB::statement(<<<'SQL'
            INSERT INTO historico (solicitacao_id, user_id, acao, status_para, created_at)
            SELECT s.id, s.solicitante_id, 'criada', 'aberta', s.created_at
              FROM solicitacoes s
             WHERE s.legado_task_id IS NOT NULL
               AND NOT EXISTS (SELECT 1 FROM historico h WHERE h.solicitacao_id = s.id AND h.acao = 'criada')
        SQL);
    }

    private function importarAnexos(): void
    {
        $copiar = ! $this->option('sem-arquivos');
        $origem = rtrim(str_replace('\\', '/', config('legado.uploads_path')), '/');
        $disco = Storage::disk('anexos');
        $faltando = 0;
        $copiados = 0;
        $total = 0;

        $query = $this->legado->table('file')->whereIn('object_model', [self::TASK, self::COMMENT])->orderBy('id');
        $barra = $this->output->createProgressBar((clone $query)->count());
        $barra->setFormat(' Anexos: %current%/%max% [%bar%] %percent:3s%% %elapsed:6s%');

        $query->chunk(500, function ($arquivos) use ($copiar, $origem, $disco, &$faltando, &$copiados, &$total, $barra) {
            $linhas = [];
            foreach ($arquivos as $f) {
                $barra->advance();
                if ($f->object_model === self::TASK) {
                    $taskId = (int) $f->object_id;
                    $comentarioId = null;
                } else {
                    $taskId = $this->comentarioTarefa[(int) $f->object_id] ?? null;
                    $comentarioId = $this->comentarios[(int) $f->object_id] ?? null;
                }
                if (! $taskId || ! isset($this->solicitacoes[$taskId])) {
                    continue;
                }

                $guid = $f->guid;
                $nome = $this->nomeSeguro($f->file_name ?: 'arquivo');
                $caminho = "legado/{$guid[0]}/{$guid[1]}/{$guid}/{$nome}";

                if ($copiar) {
                    $src = "{$origem}/{$guid[0]}/{$guid[1]}/{$guid}/file";
                    if (! is_file($src)) {
                        $faltando++;
                    } elseif (! $disco->exists($caminho) || $disco->size($caminho) !== filesize($src)) {
                        $disco->makeDirectory(dirname($caminho));
                        copy($src, $disco->path($caminho));
                        $copiados++;
                    }
                }

                $linhas[] = [
                    'legado_file_guid' => $guid,
                    'solicitacao_id' => $this->solicitacoes[$taskId],
                    'comentario_id' => $comentarioId,
                    'nome_original' => Str::limit((string) $f->file_name, 250, '') ?: 'arquivo',
                    'caminho' => $caminho,
                    'mime' => $f->mime_type,
                    'tamanho' => (int) $f->size,
                    'sha1' => $f->hash_sha1,
                    'enviado_por' => $this->usuario($f->created_by),
                    'created_at' => $f->created_at,
                    'updated_at' => $f->updated_at ?? $f->created_at,
                ];
            }
            if ($linhas) {
                DB::table('anexos')->upsert($linhas, ['legado_file_guid'], [
                    'solicitacao_id', 'comentario_id', 'nome_original', 'caminho', 'mime', 'tamanho', 'sha1', 'enviado_por', 'updated_at',
                ]);
            }
            $total += count($linhas);
        });

        $barra->finish();
        $this->newLine();
        $this->line("Anexos: {$total} registrados, {$copiados} arquivos copiados agora.");
        if ($faltando) {
            $this->avisos[] = "{$faltando} anexo(s) registrados no banco antigo não existem na pasta de uploads.";
        }
    }

    private function nomeSeguro(string $nome): string
    {
        return Arquivos::nomeSeguro($nome);
    }
}
