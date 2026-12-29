<?php

use PHPUnit\Framework\TestCase;
use R2Soft\VMovimentacao\r2data;
use R2Soft\VMovimentacao\price;

/**
 * Quantidade de meses completos entre hoje e o vencimento (base do valor presente
 * e do saldo devedor). Erro corrigido: com hoje no dia 28 ou depois, a parcela de
 * fevereiro era descontada com um mes a mais.
 */
class R2DataPeriodoTest extends TestCase
{
    private function periodo(string $vencimento, string $hoje): int
    {
        return (new r2data())->getPeriodoApartirDeHoje($vencimento, $hoje);
    }

    public static function casosFevereiro(): array
    {
        return [
            'hoje 29/12, fev seguinte'          => ['2027-02-10', '2026-12-29', 1],
            'hoje 29/12, marco seguinte'        => ['2027-03-10', '2026-12-29', 2],
            'hoje 29/12, janeiro seguinte'      => ['2027-01-10', '2026-12-29', 0],
            'hoje 29/12, fev do ano seguinte'   => ['2028-02-10', '2026-12-29', 13],
            'hoje 28/12'                        => ['2027-02-10', '2026-12-28', 1],
            'hoje 31/12'                        => ['2027-02-10', '2026-12-31', 1],
            'hoje 15/12 (ja estava certo)'      => ['2027-02-10', '2026-12-15', 1],
            'fim de mes a fim de mes'           => ['2027-02-28', '2027-01-31', 1],
            'fev antes do dia de hoje'          => ['2027-02-27', '2027-01-31', 0],
            'bissexto: 29/02 conta o mes'       => ['2028-02-29', '2027-12-30', 2],
            'bissexto: 28/02 nao completa'      => ['2028-02-28', '2027-12-30', 1],
            'formato d/m/Y'                     => ['10/02/2027', '2026-12-29', 1],
            'vencida em fevereiro'              => ['2026-02-10', '2026-12-29', -11],
            'vencida em marco (sem mudanca)'    => ['2026-03-10', '2026-12-29', -10],
            'hoje 28/02, venc 10/03'            => ['2027-03-10', '2027-02-28', 0],
            'hoje 28/02, venc 30/03'            => ['2027-03-30', '2027-02-28', 1],
        ];
    }

    /** @dataProvider casosFevereiro */
    public function testContaMesesCompletos(string $vencimento, string $hoje, int $esperado): void
    {
        $this->assertSame($esperado, $this->periodo($vencimento, $hoje));
    }

    /**
     * O resultado so muda quando fevereiro entra na conta (vencimento ou hoje) e hoje e dia 28
     * ou depois (29 ou depois se o ano corrente e bissexto). Em todo o resto, igual a regra antiga.
     */
    public function testSemMudancaForaDoCasoDeFevereiro(): void
    {
        $hoje = new DateTime('2026-01-01');
        $fim = new DateTime('2028-12-31');
        $comparados = 0;
        for (; $hoje <= $fim; $hoje->modify('+1 day')) {
            $limite = $hoje->format('L') ? 29 : 28;
            $diaAfetado = (int)$hoje->format('d') >= $limite;
            if ($diaAfetado && $hoje->format('m') === '02') {
                continue;
            }
            foreach ([-14, -3, -1, 0, 1, 2, 5, 13, 26] as $deslocamento) {
                $mes = (clone $hoje)->modify('first day of this month')->modify("{$deslocamento} month");
                if ($diaAfetado && $mes->format('m') === '02') {
                    continue;
                }
                foreach ([1, 5, 10, 15, 20, 27, 28, 29, 30, 31] as $dia) {
                    if ($dia > (int)$mes->format('t')) {
                        continue;
                    }
                    $venc = $mes->format('Y-m-') . str_pad($dia, 2, '0', STR_PAD_LEFT);
                    $this->assertSame(
                        self::regraAntiga($venc, $hoje->format('Y-m-d')),
                        $this->periodo($venc, $hoje->format('Y-m-d')),
                        "venc {$venc}, hoje {$hoje->format('Y-m-d')}"
                    );
                    $comparados++;
                }
            }
        }
        $this->assertGreaterThan(10000, $comparados);
    }

    public static function datasInvalidas(): array
    {
        return [[''], [null], ['2027-02'], ['31/02/2027']];
    }

    /** @dataProvider datasInvalidas */
    public function testRecusaDataInvalida($vencimento): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new r2data())->getPeriodoApartirDeHoje($vencimento, '2026-12-29');
    }

    public function testAceitaDataComHora(): void
    {
        $this->assertSame(1, $this->periodo('2027-02-10 00:00:00', '2026-12-29'));
    }

    /** Contrato 000013 da Maestria (venda 14) em 29/12/2026: 67 parcelas de 3.533,90 a 0,66% a.m. */
    public function testSaldoDevedorContratoMaestria(): void
    {
        $price = new price();
        $saldo = 0;
        for ($n = 0; $n < 67; $n++) {
            $venc = (new DateTime('2027-01-10'))->modify("+{$n} month")->format('Y-m-d');
            $saldo += $price->getValorPresenteDaParcela(3533.90, 0.0066, $this->periodo($venc, '2026-12-29'));
        }
        $this->assertEqualsWithDelta(192114.09, $saldo, 0.001);
    }

    /** Copia da regra anterior (calculaAno + calculaMes + calculaDias), com "hoje" informado. */
    private static function regraAntiga(string $venc, string $hoje): int
    {
        [$Y, $m, $d] = array_map('intval', explode('-', $hoje));
        [$ano, $mes, $dia] = array_map('intval', explode('-', $venc));
        $periodos = ($ano - $Y) * 12 + ($mes - $m + 1);
        $dia = $dia == 31 ? 30 : $dia;
        $base = $d == 31 ? 30 : $d;
        $dias = $dia - $base;
        return $dias >= 0 ? $periodos - 1 : $periodos - 2;
    }
}
