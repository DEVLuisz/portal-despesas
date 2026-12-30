<?php

namespace App\Support;

use App\Models\Fornecedor;
use Illuminate\Support\Carbon;

/**
 * Lê o texto livre dos itens do HumHub e separa fornecedor, NF, centro de custo, valor, vencimento e forma de pagamento.
 *
 * Padrões reconhecidos:
 *   - traços:     "ALFADIESEL - NF 4158 - REVENDA - R$ 3.460,00 - VENCIMENTO - 06-07-2026"
 *   - tabulação:  "781119⇥NOVA ESTAÇAO⇥MERCADORIA PARA REVENDA⇥ R$ 2.652,12 ⇥29/06/2026" (copiado de planilha)
 *   - livre:      "Pagamento Silva Norte - R$890,28 - Vencimento 25/09;" / "clube exemplo , fidelidade venc 16-06 r$1426,33"
 *
 * Na dúvida o campo fica vazio: com dois valores ou duas datas diferentes (parcelas), nada é preenchido.
 * Data sem ano ("25/09") usa o ano da solicitação (ou o seguinte, se ficaria muito antes dela).
 */
class ExtratorItemLegado
{
    private const DATA = '(\d{1,2})\s*[-\/.]\s*(\d{1,2})(?:\s*[-\/.]\s*(\d{4}|\d{2}))?';

    /**
     * @return array{fornecedor:?string, nf_numero:?string, centro_custo:?string, valor:?float, vencimento:?string, forma_pagamento:?string}
     */
    public static function extrair(string $texto, ?Carbon $referencia = null, bool $comFornecedor = true): array
    {
        $original = trim(preg_replace('/\.(pdf|jpe?g|png)$/i', '', trim($texto)));
        $referencia ??= now();

        $r = [
            'fornecedor' => null, 'nf_numero' => null, 'centro_custo' => null,
            'valor' => self::valor($original),
            'vencimento' => null,
            'forma_pagamento' => self::formaPagamento($original),
        ];

        if (str_contains($original, "\t")) {
            self::tabulado($original, $r, $referencia);
        } else {
            self::comTracos($original, $r, $referencia);
        }

        $r['nf_numero'] ??= self::nf($original);
        $r['vencimento'] ??= self::vencimento($original, $referencia);

        if (! $comFornecedor) {
            $r['fornecedor'] = null;
        }

        return $r;
    }

    /** "NF<tab>FORNECEDOR<tab>CENTRO DE CUSTO<tab>R$ valor<tab>data" */
    private static function tabulado(string $texto, array &$r, Carbon $ref): void
    {
        $partes = array_values(array_filter(array_map('trim', explode("\t", $texto)), fn ($p) => $p !== ''));
        if (count($partes) < 3) {
            return;
        }

        $i = 0;
        if (preg_match('/^\d[\d.\-\/]*$/', $partes[0])) {
            $r['nf_numero'] = self::limparNf($partes[0]);
            $i = 1;
        }
        $r['fornecedor'] = self::nomeFornecedor($partes[$i] ?? '');

        $cc = $partes[$i + 1] ?? '';
        if ($cc !== '' && ! preg_match('/R\$|\d{2}[\/\-]\d{2}|^(PIX|BOLETO|TED|TRANSFER\w*)$/iu', $cc)) {
            $r['centro_custo'] = self::nomeCentro($cc);
        }

        $ultima = end($partes);
        if (preg_match('/^'.self::DATA.'$/', $ultima, $m)) {
            $r['vencimento'] = self::data($m, $ref);
        }
    }

    /** "FORNECEDOR [- ]NF x - CENTRO - R$ y - VENCIMENTO data" e variações livres. */
    private static function comTracos(string $texto, array &$r, Carbon $ref): void
    {
        // Separa nos traços com espaço de pelo menos um lado (o traço das datas não tem espaço)
        $segmentos = array_values(array_filter(array_map('trim', preg_split('/\s+-+\s*|\s*-+\s+/u', $texto)), fn ($s) => $s !== ''));
        if (! $segmentos) {
            return;
        }

        $r['fornecedor'] = self::nomeFornecedor($segmentos[0]);

        // Centro de custo: no padrão com traços, o único segmento que não é NF, valor, data nem vencimento
        if (count($segmentos) >= 3) {
            $restantes = array_values(array_filter(array_slice($segmentos, 1), function ($s) {
                return ! preg_match('/\d|R\$|^NF\b|^VENC|^VALOR|^PIX$|^BOLETO$|^SEM CUSTO$/iu', $s);
            }));
            if (count($restantes) === 1 && mb_strlen($restantes[0]) >= 3 && mb_strlen($restantes[0]) <= 60) {
                $r['centro_custo'] = self::nomeCentro($restantes[0]);
            }
        }
    }

    private static function nomeFornecedor(string $s): ?string
    {
        $s = preg_replace('/^(pagamento|pagar boleto|pagar|boleto)\s+(de\s+|da\s+|do\s+)?/iu', '', trim($s));
        // Corta no primeiro marcador: NF, R$, VALOR, VENC, vírgula, ponto e vírgula, data
        $s = preg_split('/\s*\bNF\s*[:º°.\-]?\s*\d|\bNF\d|\s*R\$|\s+VALOR\b|\s+VENC|\s*[,;]|\s+\d{1,2}[\/\-.]\d{1,2}\b|\s+\d{5,}|\s+\d+\s+BOLETOS?\b/iu', $s)[0];
        $s = Fornecedor::normalizarNome($s);

        if (mb_strlen($s) < 2 || preg_match('/^[\d\W]+$/u', $s) || mb_strlen($s) > 120) {
            return null;
        }

        return $s;
    }

    private static function nomeCentro(string $s): ?string
    {
        $s = preg_replace('/^(centro de custo|cc)\s*[:\-]?\s*/iu', '', trim($s));
        $s = Fornecedor::normalizarNome($s);

        return mb_strlen($s) >= 3 ? $s : null;
    }

    private static function nf(string $texto): ?string
    {
        preg_match_all('/\bNF\s*[:º°.\-]?\s*(\d[\d.\-\/]*\d|\d)/iu', $texto, $m);
        $nfs = array_values(array_unique(array_map([self::class, 'limparNf'], $m[1])));

        return count($nfs) === 1 ? $nfs[0] : null;
    }

    private static function limparNf(string $nf): string
    {
        return mb_substr(preg_replace('/[^\d]/', '', $nf), 0, 30);
    }

    private static function valor(string $texto): ?float
    {
        preg_match_all('/R\$\s*(\d{1,3}(?:\.\d{3})+(?:,\d{1,2})?|\d+(?:,\d{1,2})?|\d+\.\d{2}(?!\d))/iu', $texto, $m);
        if (count($m[1]) !== 1) {
            return null; // nenhum ou vários valores (parcelas, total + parcial)
        }
        $valores = array_values(array_unique(array_map(function ($v) {
            if (str_contains($v, ',')) {
                return round((float) str_replace(['.', ','], ['', '.'], $v), 2);
            }

            return preg_match('/\.\d{3}$/', $v) ? (float) str_replace('.', '', $v) : round((float) $v, 2);
        }, $m[1])));

        return count($valores) === 1 && $valores[0] > 0 && $valores[0] < 10_000_000 ? $valores[0] : null;
    }

    /**
     * Vencimento: a única data do texto, com ou sem ano ("VENCIMENTO 06-07-2026", "venc. 08/10", "SILVA NORTE 19/08").
     * No portal antigo a data escrita no item era o vencimento. Com duas ou mais datas (parcelas), fica vazio.
     */
    private static function vencimento(string $texto, Carbon $ref): ?string
    {
        preg_match_all(
            '/(?<![\d\/\-.])(\d{1,2})\s*([\/\-])\s*(\d{1,2})(?:\s*\2\s*(\d{4}|\d{2}))?(?![\d\/\-])'
            .'|(?<![\d.])(\d{1,2})\.(\d{1,2})\.(\d{4})(?!\d)/',
            $texto, $m, PREG_SET_ORDER
        );

        $datas = [];
        foreach ($m as $x) {
            $partes = ($x[5] ?? '') !== '' ? [$x[0], $x[5], $x[6], $x[7]] : [$x[0], $x[1], $x[3], $x[4] ?? ''];
            $datas[] = self::data($partes, $ref);
        }
        $validas = array_values(array_unique(array_filter($datas)));

        return count($datas) === 1 && count($validas) === 1 ? $validas[0] : null;
    }

    /** @param  array<int,string>  $m  [texto, dia, mês, ano?] */
    private static function data(array $m, Carbon $ref): ?string
    {
        [$dia, $mes] = [(int) $m[1], (int) $m[2]];
        $ano = isset($m[3]) && $m[3] !== '' ? (int) $m[3] : null;

        if ($ano !== null && $ano < 100) {
            $ano += 2000;
        }

        if ($ano === null) {
            $ano = $ref->year;
            if (checkdate($mes, $dia, $ano) && Carbon::create($ano, $mes, $dia)->lt($ref->copy()->subMonths(2))) {
                $ano++;
            }
        }

        if (! checkdate($mes, $dia, $ano) || $ano < 2020 || $ano > 2035) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $ano, $mes, $dia);
    }

    private static function formaPagamento(string $texto): ?string
    {
        $pix = (bool) preg_match('/\bPIX\b/iu', $texto);
        $boleto = (bool) preg_match('/\bBOLETO/iu', $texto);

        return match (true) {
            $pix && ! $boleto => 'pix',
            $boleto && ! $pix => 'boleto',
            default => null,
        };
    }
}
