<?php

namespace Services;

use DomainException;

final class PlanoPrePagoConfigService
{
    public static function contratacaoHabilitada(): bool
    {
        return defined('PRE_PAGO_CONTRATACAO_HABILITADA') && PRE_PAGO_CONTRATACAO_HABILITADA === true;
    }

    public static function ofertasPublicas(\Models\Plano $planos): array
    {
        if (!self::contratacaoHabilitada()) {
            return [];
        }

        $ofertas = [];
        foreach ($planos->listarAtivos() as $plano) {
            if (($plano['PLA_Publico'] ?? '') !== 'S' || !self::ehPrePago($plano)) {
                continue;
            }

            try {
                $plano['parametros'] = self::parametros($plano);
                $ofertas[] = $plano;
            } catch (DomainException $e) {
                error_log('[pre_pago] Oferta com configuração inválida. Plano ' . (int) $plano['PLA_ID']);
            }
        }

        return $ofertas;
    }

    public static function ehPrePago(array $plano): bool
    {
        return ($plano['PLA_Modalidade'] ?? 'recorrente') === 'pre_pago';
    }

    public static function parametros(array $plano): array
    {
        if (!self::ehPrePago($plano)) {
            throw new DomainException('Plano nao pertence a modalidade pre-paga.');
        }
        $campos = [
            'ativacao' => 'PLA_AtivacaoCentavos',
            'disparo' => 'PLA_DisparoCentavos',
            'recarga_minima' => 'PLA_RecargaMinimaCentavos',
            'usuario_adicional' => 'PLA_UsuarioAdicionalCentavos'
        ];
        $resultado = [];
        foreach ($campos as $nome => $campo) {
            $resultado[$nome] = self::inteiroPositivo($plano[$campo] ?? null, $campo);
        }
        $resultado['numeros'] = self::inteiroPositivo($plano['PLA_LimiteNumeros'] ?? null, 'PLA_LimiteNumeros');
        $resultado['usuarios'] = self::inteiroPositivo($plano['PLA_LimiteUsuarios'] ?? null, 'PLA_LimiteUsuarios');
        return $resultado;
    }

    public static function custoDisparos(array $plano, int $quantidade): int
    {
        $preco = self::parametros($plano)['disparo'];
        if ($quantidade <= 0 || $quantidade > intdiv(PHP_INT_MAX, $preco)) {
            throw new DomainException('Quantidade de disparos invalida.');
        }
        return $quantidade * $preco;
    }

    public static function validarRecarga(array $plano, int $centavos): void
    {
        if ($centavos < self::parametros($plano)['recarga_minima']) {
            throw new DomainException('Valor inferior a recarga minima.');
        }
    }

    private static function inteiroPositivo($valor, string $campo): int
    {
        if ((!is_int($valor) && !is_string($valor)) ||
            !preg_match('/^[1-9][0-9]*$/D', (string) $valor) ||
            filter_var($valor, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            throw new DomainException('Parametro pre-pago invalido: ' . $campo);
        }
        return (int) $valor;
    }
}
