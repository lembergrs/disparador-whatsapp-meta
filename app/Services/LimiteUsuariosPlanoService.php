<?php

namespace Services;

use DomainException;
use Models\Cliente;
use Models\FinanceiroTransacao;
use Models\PagamentoPrePago;
use Models\Plano;
use Models\Usuario;

final class LimiteUsuariosPlanoService
{
    private Cliente $clientes;
    private Plano $planos;

    public function __construct()
    {
        $this->clientes = new Cliente();
        $this->planos = new Plano();
    }

    public function limite(int $clienteId): int
    {
        $cliente = $this->clientes->buscar($clienteId);

        return $this->limiteDoPlano($clienteId, $this->planoDoCliente($cliente));
    }

    public function reativar(int $clienteId, int $usuarioId, Usuario $usuarios): void
    {
        $this->ocupar($clienteId, $usuarios, function () use ($clienteId, $usuarioId, $usuarios) {
            return $usuarios->atualizarStatus($usuarioId, $clienteId, 'S');
        }, $usuarioId);
    }

    public function ocupar(int $clienteId, Usuario $usuarios, callable $operacao, ?int $reativacaoId = null): void
    {
        (new FinanceiroTransacao())->executar(function () use ($clienteId, $usuarios, $operacao, $reativacaoId) {
            $cliente = $this->clientes->buscarParaAtualizacao($clienteId);
            if (!$cliente) {
                throw new DomainException('Cliente não encontrado.');
            }
            if ($reativacaoId !== null) {
                $usuario = $usuarios->buscarPorCliente($reativacaoId, $clienteId);
                if (!$usuario) {
                    throw new DomainException('Usuário não encontrado.');
                }
                if ($usuario['USU_Ativo'] === 'S') {
                    return;
                }
            }
            $plano = $this->planoDoCliente($cliente);
            $limite = $this->limiteDoPlano($clienteId, $plano);
            $ativos = $usuarios->contarAtivosPorCliente($clienteId);
            $prePago = PlanoPrePagoConfigService::ehPrePago($plano);
            if ($limite > 0 && $ativos >= $limite) {
                throw new DomainException($prePago
                    ? 'Você atingiu o limite de usuários do pré-pago.'
                    : 'Você atingiu o limite de usuários do seu plano. Faça upgrade para adicionar mais usuários.');
            }
            if (!$operacao()) {
                throw new \RuntimeException('Não foi possível salvar o usuário.');
            }
            if ($prePago && $ativos >= (int) $plano['PLA_LimiteUsuarios']) {
                (new PagamentoPrePago())->registrarOcupacao($clienteId, $ativos - (int) $plano['PLA_LimiteUsuarios']);
            }
        });
    }

    private function planoDoCliente($cliente): array
    {
        return $this->planos->buscar((int) ($cliente['CLI_Plano_DR'] ?? 0)) ?: [];
    }

    private function limiteDoPlano(int $clienteId, array $plano): int
    {
        $limite = (int) ($plano['PLA_LimiteUsuarios'] ?? 0);
        if (PlanoPrePagoConfigService::ehPrePago($plano)) {
            $limite = PlanoPrePagoConfigService::parametros($plano)['usuarios']
                + (new PagamentoPrePago())->contarVagas($clienteId);
        }

        return $limite;
    }
}
