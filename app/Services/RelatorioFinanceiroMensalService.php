<?php

namespace Services;

use DateTimeImmutable;
use Models\Cobranca;

final class RelatorioFinanceiroMensalService
{
    public function __construct(private Cobranca $cobrancas)
    {
    }

    public function gerar(DateTimeImmutable $mes): array
    {
        $inicio = $mes->format('Y-m-01');
        $anterior = $mes->modify('-1 month')->format('Y-m-01');
        $fim = $mes->modify('+1 month')->format('Y-m-01');
        $periodos = ['anterior' => [], 'atual' => []];

        foreach ($this->cobrancas->listarPagamentosDoPeriodo($anterior, $fim) as $pagamento) {
            $valor = self::valorEmCentavos($pagamento);
            if ($valor <= 0) {
                continue;
            }
            $pagamento['valor_centavos'] = $valor;
            unset($pagamento['COB_ProviderPayload']);
            $periodo = $pagamento['COB_DataPagamento'] < $inicio ? 'anterior' : 'atual';
            $periodos[$periodo][(int) $pagamento['CLI_ID']][] = $pagamento;
        }

        $pagaramAnterior = $periodos['anterior'];
        $pagaramAtual = $periodos['atual'];
        $recorrentes = array_intersect_key($pagaramAtual, $pagaramAnterior);
        $semPagamento = array_diff_key($pagaramAnterior, $pagaramAtual);
        $cadastrosDoMes = array_filter(array_diff_key($pagaramAtual, $pagaramAnterior), static function (array $pagamentos) use ($inicio, $fim): bool {
            $cadastro = $pagamentos[0]['CLI_DataCadastro'] ?? '';
            return $cadastro >= $inicio && $cadastro < $fim;
        });

        $historico = [];
        foreach (array_chunk(array_keys($cadastrosDoMes), 200) as $lote) {
            foreach ($this->cobrancas->listarPagamentosAnterioresDosClientes($lote, $anterior) as $pagamento) {
                if (self::valorEmCentavos($pagamento) > 0) {
                    $historico[(int) $pagamento['CLI_ID']] = true;
                }
            }
        }

        return [
            'recorrentes' => self::subtotal($recorrentes),
            'sem_pagamento' => self::subtotal($semPagamento),
            'novos' => self::subtotal(array_diff_key($cadastrosDoMes, $historico)),
        ];
    }

    private static function valorEmCentavos(array $pagamento): int
    {
        return (int) round((float) NfseEmissionService::valorPago($pagamento) * 100);
    }

    private static function subtotal(array $clientes): array
    {
        $quantidade = 0;
        $total = 0;
        $extras = 0;
        foreach ($clientes as $pagamentos) {
            $quantidade += count($pagamentos);
            $total += array_sum(array_column($pagamentos, 'valor_centavos'));
            $extras += self::composicao($pagamentos)['extras'];
        }
        return [
            'clientes' => $clientes,
            'quantidade_clientes' => count($clientes),
            'quantidade_pagamentos' => $quantidade,
            'valor_centavos' => $total,
            'extras_centavos' => $extras,
        ];
    }

    public static function composicao(array $pagamentos): array
    {
        $base = 0;
        $baseCompleta = true;
        $extras = 0;
        $abatimentos = 0;
        foreach ($pagamentos as $pagamento) {
            $valorBase = $pagamento['COB_ValorBaseCentavos'] ?? null;
            $baseCompleta = $baseCompleta && $valorBase !== null;
            $base += (int) $valorBase;
            $extras += (int) ($pagamento['COB_AdicionaisCentavos'] ?? 0);
            $abatimentos += (int) ($pagamento['COB_DescontoInicialCentavos'] ?? 0)
                + (int) ($pagamento['COB_DescontoIndicacaoCentavos'] ?? 0)
                + (int) ($pagamento['COB_CreditoPrePagoCentavos'] ?? 0);
        }
        return [
            'base' => $baseCompleta ? $base : null,
            'extras' => $extras,
            'abatimentos' => $abatimentos,
        ];
    }
}
