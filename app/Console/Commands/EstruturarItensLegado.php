<?php

namespace App\Console\Commands;

use App\Models\CentroCusto;
use App\Models\Fornecedor;
use App\Support\ExtratorItemLegado;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Preenche fornecedor, NF, centro de custo, valor, vencimento e forma de pagamento dos itens migrados do HumHub,
 * a partir do texto de cada item. O texto original fica sempre em "descricao".
 *
 * Só preenche campos vazios: o que foi corrigido à mão no portal novo não é sobrescrito, e rodar de novo não duplica nada.
 * Fornecedores só nas despesas e adiantamentos (nas compras o item costuma ser o produto).
 * Centro de custo só quando o mesmo nome aparece em vários itens (padrão de verdade, não texto solto).
 */
class EstruturarItensLegado extends Command
{
    protected $signature = 'legado:estruturar-itens
        {--simular : Mostra o que seria preenchido, sem gravar}
        {--min-centro=5 : Quantos itens um centro de custo precisa ter para ser cadastrado}';

    protected $description = 'Extrai fornecedor, NF, centro de custo, valor e vencimento do texto dos itens migrados';

    /** Textos que aparecem no lugar do centro de custo mas não são um. */
    private const NAO_E_CENTRO = '/PIX|BOLETO|^FORNECEDOR$|LAN[CÇ]AR|APROVAR|^SEM CUSTO$/u';

    /**
     * Agrupa nomes quase iguais (distância de edição pequena) no nome mais frequente do grupo.
     *
     * @param  array<string,int>  $contagem  nome → ocorrências
     * @return array<string,string>  nome → nome escolhido
     */
    private function agruparParecidos(array $contagem, int $tamanhoMinimo, int $distancia): array
    {
        arsort($contagem);
        $canonicos = [];
        $mapa = [];

        foreach (array_keys($contagem) as $nome) {
            $nome = (string) $nome;
            $chave = $this->chaveComparacao($nome);
            $escolhido = $nome;

            if (mb_strlen($chave) >= $tamanhoMinimo) {
                foreach ($canonicos as $canonico => $chaveCanonico) {
                    if (abs(strlen($chave) - strlen($chaveCanonico)) <= $distancia
                        && levenshtein($chave, $chaveCanonico) <= $distancia) {
                        $escolhido = $canonico;
                        break;
                    }
                }
            }

            if ($escolhido === $nome) {
                $canonicos[$nome] = $chave;
            }
            $mapa[$nome] = $escolhido;
        }

        return $mapa;
    }

    /** Sem acentos, parênteses e pontuação, para comparar. */
    private function chaveComparacao(string $nome): string
    {
        $s = \Illuminate\Support\Str::ascii($nome);

        return trim(preg_replace('/\s+/', ' ', preg_replace('/[^A-Z0-9 ]/', ' ', strtoupper($s))));
    }

    public function handle(): int
    {
        $simular = (bool) $this->option('simular');
        $minCentro = max(1, (int) $this->option('min-centro'));

        $itens = DB::table('solicitacao_itens as i')
            ->join('solicitacoes as s', 's.id', '=', 'i.solicitacao_id')
            ->whereNotNull('i.legado_task_item_id')
            ->select('i.id', 'i.descricao', 'i.fornecedor_id', 'i.nf_numero', 'i.centro_custo_id', 'i.valor',
                'i.vencimento', 'i.forma_pagamento', 's.tipo', 's.created_at')
            ->orderBy('i.id')
            ->get();

        $this->info("Itens migrados: {$itens->count()}");

        $extraidos = [];
        $contagemCentros = [];
        foreach ($itens as $i) {
            $x = ExtratorItemLegado::extrair((string) $i->descricao, Carbon::parse($i->created_at), $i->tipo !== 'compra');
            $extraidos[$i->id] = $x;
            if ($x['centro_custo']) {
                $contagemCentros[$x['centro_custo']] = ($contagemCentros[$x['centro_custo']] ?? 0) + 1;
            }
        }

        // Junta as variações com erro de digitação na forma mais usada ("MERCADORA PARA REVENDA" → "MERCADORIA PARA REVENDA")
        $contagemFornecedores = collect($extraidos)->pluck('fornecedor')->filter()->countBy()->all();
        $mapaFornecedor = $this->agruparParecidos($contagemFornecedores, 10, 1);
        $mapaCentro = $this->agruparParecidos($contagemCentros, 6, 2);

        $totais = [];
        foreach ($contagemCentros as $nome => $n) {
            $totais[$mapaCentro[$nome]] = ($totais[$mapaCentro[$nome]] ?? 0) + $n;
        }
        $centrosValidos = array_filter($totais, fn ($n, $nome) => $n >= $minCentro && ! preg_match(self::NAO_E_CENTRO, $nome), ARRAY_FILTER_USE_BOTH);
        arsort($centrosValidos);

        foreach ($extraidos as &$x) {
            if ($x['fornecedor']) {
                $x['fornecedor'] = $mapaFornecedor[$x['fornecedor']];
            }
            if ($x['centro_custo']) {
                $x['centro_custo'] = $mapaCentro[$x['centro_custo']];
            }
        }
        unset($x);

        $fornecedores = Fornecedor::pluck('id', 'nome')->mapWithKeys(fn ($id, $nome) => [mb_strtoupper($nome) => $id])->all();
        $centros = CentroCusto::pluck('id', 'nome')->mapWithKeys(fn ($id, $nome) => [mb_strtoupper($nome) => $id])->all();

        $stats = ['fornecedor' => 0, 'nf_numero' => 0, 'centro_custo' => 0, 'valor' => 0, 'vencimento' => 0, 'forma_pagamento' => 0, 'itens' => 0];
        $novosFornecedores = 0;
        $novosCentros = 0;

        $gravar = function () use ($itens, $extraidos, $centrosValidos, $simular, &$fornecedores, &$centros, &$stats, &$novosFornecedores, &$novosCentros) {
            $agora = now();
            foreach ($itens as $i) {
                $x = $extraidos[$i->id];
                $upd = [];

                if (! $i->fornecedor_id && $x['fornecedor']) {
                    $chave = mb_strtoupper($x['fornecedor']);
                    if (! isset($fornecedores[$chave])) {
                        $novosFornecedores++;
                        $fornecedores[$chave] = $simular ? -1 : DB::table('fornecedores')->insertGetId([
                            'nome' => $x['fornecedor'], 'ativo' => true, 'created_at' => $agora, 'updated_at' => $agora,
                        ]);
                    }
                    $upd['fornecedor_id'] = $fornecedores[$chave];
                }
                if (! $i->centro_custo_id && $x['centro_custo'] && isset($centrosValidos[$x['centro_custo']])) {
                    $chave = mb_strtoupper($x['centro_custo']);
                    if (! isset($centros[$chave])) {
                        $novosCentros++;
                        $centros[$chave] = $simular ? -1 : DB::table('centros_custo')->insertGetId([
                            'nome' => $x['centro_custo'], 'ativo' => true, 'created_at' => $agora, 'updated_at' => $agora,
                        ]);
                    }
                    $upd['centro_custo_id'] = $centros[$chave];
                }
                foreach (['nf_numero', 'valor', 'vencimento', 'forma_pagamento'] as $campo) {
                    if ($i->{$campo} === null && $x[$campo] !== null) {
                        $upd[$campo] = $x[$campo];
                    }
                }

                if ($upd) {
                    $stats['itens']++;
                    foreach (array_keys($upd) as $campo) {
                        $stats[str_replace('_id', '', $campo)]++;
                    }
                    if (! $simular) {
                        DB::table('solicitacao_itens')->where('id', $i->id)->update($upd + ['updated_at' => $agora]);
                    }
                }
            }
        };

        $simular ? $gravar() : DB::transaction($gravar);

        $this->table(['Campo', 'Itens preenchidos agora'], collect($stats)->except('itens')
            ->map(fn ($n, $campo) => [$campo, number_format($n, 0, ',', '.')])->values()->all());
        $this->line("Itens alterados: {$stats['itens']} · fornecedores novos: {$novosFornecedores} · centros de custo novos: {$novosCentros}");

        if ($this->output->isVerbose()) {
            $this->table(['Centro de custo', 'Itens'], collect($centrosValidos)->map(fn ($n, $c) => [$c, $n])->values()->all());
        }

        if ($simular) {
            $this->warn('Simulação: nada foi gravado.');
        }

        return self::SUCCESS;
    }
}
