<?php

namespace Tests\Unit;

use App\Support\ExtratorItemLegado;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ExtratorItemLegadoTest extends TestCase
{
    public static function casos(): array
    {
        return [
            'padrão com traços' => [
                'ALFADIESEL - NF 4158 - REVENDA - R$ 3.460,00 - VENCIMENTO - 06-07-2026',
                ['fornecedor' => 'ALFADIESEL', 'nf_numero' => '4158', 'centro_custo' => 'REVENDA', 'valor' => 3460.0, 'vencimento' => '2026-07-06'],
            ],
            'NF colada no nome' => [
                'BETA BRASIL NF3788655 - R$412,77 - INSUMO - VENCIMENTO 13-02-2024',
                ['fornecedor' => 'BETA BRASIL', 'nf_numero' => '3788655', 'centro_custo' => 'INSUMO', 'valor' => 412.77, 'vencimento' => '2024-02-13'],
            ],
            'copiado da planilha (tabulação)' => [
                "781119\tNOVA ESTAÇAO\tMERCADORIA PARA REVENDA\t R$ 2.652,12 \t29/06/2026",
                ['fornecedor' => 'NOVA ESTAÇAO', 'nf_numero' => '781119', 'centro_custo' => 'MERCADORIA PARA REVENDA', 'valor' => 2652.12, 'vencimento' => '2026-06-29'],
            ],
            'texto livre com data sem ano' => [
                'Pagamento Silva Norte - R$890,28 - Vencimento 25/09;',
                ['fornecedor' => 'SILVA NORTE', 'nf_numero' => null, 'valor' => 890.28, 'vencimento' => '2025-09-25'],
            ],
            'só o fornecedor e a data' => [
                'SILVA NORTE 19/08',
                ['fornecedor' => 'SILVA NORTE', 'valor' => null, 'vencimento' => '2025-08-19'],
            ],
            'nome do arquivo' => [
                'XYZ DISTRIB. - R$ 239,52 - VENCIMENTO 14-09-2026.pdf',
                ['fornecedor' => 'XYZ DISTRIB', 'valor' => 239.52, 'vencimento' => '2026-09-14', 'centro_custo' => null],
            ],
            'parcelas: não chuta valor nem data' => [
                'abpneus, pneus venc 29-05 r$1725, 29-06 r$1725,29-07 r$1725',
                ['fornecedor' => 'ABPNEUS', 'valor' => null, 'vencimento' => null],
            ],
            'várias datas' => [
                'GAMAPIPAS - NF 4893 - 11/01  -- 11/02  --11/03',
                ['fornecedor' => 'GAMAPIPAS', 'nf_numero' => '4893', 'vencimento' => null],
            ],
            'PIX' => [
                'FULANO EXEMPLO NF40 - R$2.050,00 - MANUTENÇÃO DE EQUIPAMENTOS - PAGMTO VIA PIX - VENCIMENTO 03-05-2024',
                ['fornecedor' => 'FULANO EXEMPLO', 'nf_numero' => '40', 'valor' => 2050.0, 'forma_pagamento' => 'pix', 'vencimento' => '2024-05-03'],
            ],
            'só o nome' => [
                'CONGELADOS MODELO SUL',
                ['fornecedor' => 'CONGELADOS MODELO SUL', 'nf_numero' => null, 'valor' => null, 'vencimento' => null, 'centro_custo' => null],
            ],
        ];
    }

    #[DataProvider('casos')]
    public function test_extrai_os_campos(string $texto, array $esperado): void
    {
        $r = ExtratorItemLegado::extrair($texto, Carbon::parse('2025-05-10'));

        foreach ($esperado as $campo => $valor) {
            $this->assertSame($valor, $r[$campo], "Campo {$campo} de: {$texto}");
        }
    }

    public function test_data_sem_ano_muito_antes_da_solicitacao_vai_para_o_ano_seguinte(): void
    {
        $r = ExtratorItemLegado::extrair('DELTA - NF 531776 - 05/01', Carbon::parse('2025-12-20'));

        $this->assertSame('2026-01-05', $r['vencimento']);
    }

    public function test_compras_nao_criam_fornecedor(): void
    {
        $r = ExtratorItemLegado::extrair('Cadeira giratória', Carbon::parse('2025-01-01'), comFornecedor: false);

        $this->assertNull($r['fornecedor']);
    }
}
