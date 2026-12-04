<?php

namespace Services;

use Models\Cliente;
use Models\Plano;

final class EnvioCentralPrePagoService
{
    /**
     * Executa uma chamada já preparada e registra uma tentativa por envio da central.
     * O retorno do transporte contém o corpo bruto e o status HTTP.
     */
    public function executar(int $clienteId, callable $transporte): array
    {
        $cliente = (new Cliente())->buscar($clienteId);
        $plano = (new Plano())->buscar((int) ($cliente['CLI_Plano_DR'] ?? 0)) ?: [];
        if (!PlanoPrePagoConfigService::ehPrePago($plano)) {
            return $transporte();
        }

        $referencia = 'central:' . bin2hex(random_bytes(16));
        $envios = new EnvioPrePagoService();
        $inicio = $envios->iniciarEnvioUnitario($clienteId, $referencia);
        if (!$inicio['nova']) {
            throw new \LogicException('A tentativa da Central de Conversas já foi iniciada.');
        }

        try {
            $retorno = $transporte();
        } catch (\Throwable $e) {
            $envios->registrarResultado($clienteId, $referencia, 'incerta');
            throw $e;
        }

        $resposta = is_string($retorno['corpo']) ? json_decode($retorno['corpo'], true) : null;
        $messageId = $resposta['messages'][0]['id'] ?? null;
        if (is_string($messageId) && $messageId !== '') {
            $envios->registrarResultado($clienteId, $referencia, 'aceita', $messageId);
            $envios->encerrar($clienteId, $referencia);
        } elseif ($retorno['http_code'] >= 400 && $retorno['http_code'] < 500 && isset($resposta['error'])) {
            $envios->registrarResultado($clienteId, $referencia, 'recusada');
            $envios->encerrar($clienteId, $referencia);
        } else {
            $envios->registrarResultado($clienteId, $referencia, 'incerta');
        }

        return $retorno;
    }
}
