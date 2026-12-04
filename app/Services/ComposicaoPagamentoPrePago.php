<?php

namespace Services;

use DomainException;

final class ComposicaoPagamentoPrePago
{
    public const MAX_VAGAS_POR_COMPRA = 1000;

    public static function ativacao(array $plano, int $recargaCentavos = 0): array
    {
        if ($recargaCentavos !== 0) {
            PlanoPrePagoConfigService::validarRecarga($plano, $recargaCentavos);
        }

        return self::compor(PlanoPrePagoConfigService::parametros($plano)['ativacao'], $recargaCentavos, 0);
    }

    public static function recarga(array $plano, int $centavos): array
    {
        PlanoPrePagoConfigService::validarRecarga($plano, $centavos);

        return self::compor(0, $centavos, 0);
    }

    public static function vagaAdicional(array $plano, int $quantidade = 1): array
    {
        return self::compor(0, 0, PlanoPrePagoConfigService::parametros($plano)['usuario_adicional'], $quantidade);
    }

    public static function persistida(array $pagamento): array
    {
        $composicao = self::compor(
            (int) $pagamento['PPP_AtivacaoCentavos'],
            (int) $pagamento['PPP_RecargaCentavos'],
            (int) $pagamento['PPP_VagaCentavos'],
            (int) ($pagamento['PPP_QuantidadeVagas'] ?? 1)
        );
        $composicao['discriminacao'] = $pagamento['PPP_Discriminacao'];

        return $composicao;
    }

    public static function conferirPix(array $payment, string $customerId, string $referencia, int $centavos): void
    {
        $valor = $payment['value'] ?? null;
        if (is_float($valor)) {
            $valor = json_encode($valor);
        }
        $partes = [];
        $valorValido = (is_int($valor) || is_string($valor))
            && preg_match('/^(0|[1-9][0-9]*)(?:\.([0-9]{1,2}))?$/D', (string) $valor, $partes)
            && $partes[1] . '.' . str_pad($partes[2] ?? '', 2, '0') === self::valorDecimal($centavos);

        if (!$valorValido || $customerId === '' || ($payment['customer'] ?? '') !== $customerId
            || ($payment['externalReference'] ?? '') !== $referencia || ($payment['billingType'] ?? '') !== 'PIX') {
            throw new DomainException('Identidade, forma ou valor do Pix pré-pago divergente.');
        }
    }

    private static function compor(int $ativacao, int $recarga, int $vaga, int $quantidade = 1): array
    {
        if ($quantidade < 1 || $quantidade > self::MAX_VAGAS_POR_COMPRA) {
            throw new DomainException('Informe de 1 a ' . self::MAX_VAGAS_POR_COMPRA . ' vagas por compra.');
        }
        if ($ativacao < 0 || $recarga < 0 || $vaga < 0 || $recarga > PHP_INT_MAX - $ativacao
            || $vaga > intdiv(PHP_INT_MAX - $ativacao - $recarga, $quantidade)) {
            throw new DomainException('Valor total do pagamento excede o limite.');
        }

        $totalVagas = $vaga * $quantidade;
        $rotuloVagas = $quantidade === 1 ? 'Vaga adicional de usuário'
            : $quantidade . ' vagas adicionais de usuário';
        $itens = array_filter([
            'Ativação do Plano Pré-Pago' => $ativacao,
            'Recarga de créditos' => $recarga,
            $rotuloVagas => $totalVagas,
        ]);
        $descricao = [];
        foreach ($itens as $rotulo => $centavos) {
            $descricao[] = $rotulo . ' (R$ ' . self::valorDecimal($centavos, ',') . ')';
        }

        return [
            'ativacao_centavos' => $ativacao,
            'recarga_centavos' => $recarga,
            'vaga_centavos' => $vaga,
            'quantidade_vagas' => $quantidade,
            'total_centavos' => $ativacao + $recarga + $totalVagas,
            'discriminacao' => implode(' + ', $descricao),
        ];
    }

    public static function valorDecimal(int $centavos, string $separador = '.'): string
    {
        return intdiv($centavos, 100) . $separador . str_pad((string) ($centavos % 100), 2, '0', STR_PAD_LEFT);
    }
}
