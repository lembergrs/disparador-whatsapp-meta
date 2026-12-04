<?php

namespace Services;

use DomainException;

final class ComposicaoPagamentoPrePago
{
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

    public static function vagaAdicional(array $plano): array
    {
        return self::compor(0, 0, PlanoPrePagoConfigService::parametros($plano)['usuario_adicional']);
    }

    public static function persistida(array $pagamento): array
    {
        $composicao = self::compor(
            (int) $pagamento['PPP_AtivacaoCentavos'],
            (int) $pagamento['PPP_RecargaCentavos'],
            (int) $pagamento['PPP_VagaCentavos']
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

    private static function compor(int $ativacao, int $recarga, int $vaga): array
    {
        if ($ativacao < 0 || $recarga < 0 || $vaga < 0
            || $recarga > PHP_INT_MAX - $ativacao || $vaga > PHP_INT_MAX - $ativacao - $recarga) {
            throw new DomainException('Valor total do pagamento excede o limite.');
        }

        $itens = array_filter([
            'Ativação do Plano Pré-Pago' => $ativacao,
            'Recarga de créditos' => $recarga,
            'Vaga adicional de usuário' => $vaga,
        ]);
        $descricao = [];
        foreach ($itens as $rotulo => $centavos) {
            $descricao[] = $rotulo . ' (R$ ' . self::valorDecimal($centavos, ',') . ')';
        }

        return [
            'ativacao_centavos' => $ativacao,
            'recarga_centavos' => $recarga,
            'vaga_centavos' => $vaga,
            'total_centavos' => $ativacao + $recarga + $vaga,
            'discriminacao' => implode(' + ', $descricao),
        ];
    }

    public static function valorDecimal(int $centavos, string $separador = '.'): string
    {
        return intdiv($centavos, 100) . $separador . str_pad((string) ($centavos % 100), 2, '0', STR_PAD_LEFT);
    }
}
