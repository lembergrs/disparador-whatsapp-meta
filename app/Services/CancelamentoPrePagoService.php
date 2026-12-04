<?php

namespace Services;

use Core\Database;
use DomainException;
use Models\Cliente;
use Models\FinanceiroTransacao;
use Models\Plano;
use PDO;

final class CancelamentoPrePagoService
{
    private PDO $db;
    private Cliente $clientes;
    private FinanceiroTransacao $transacao;

    public function __construct()
    {
        $this->db = Database::getInstance();
        $this->clientes = new Cliente($this->db);
        $this->transacao = new FinanceiroTransacao();
    }

    public function solicitar(int $clienteId, string $motivo): array
    {
        $motivo = trim($motivo);
        if (mb_strlen($motivo, 'UTF-8') > 500) {
            throw new DomainException('O motivo deve ter até 500 caracteres.');
        }

        return $this->transacao->executar(function () use ($clienteId, $motivo) {
            $cliente = $this->clientes->buscarParaAtualizacao($clienteId);
            $plano = (new Plano())->buscar((int) ($cliente['CLI_Plano_DR'] ?? 0)) ?: [];
            if (!$cliente || !PlanoPrePagoConfigService::ehPrePago($plano)) {
                throw new DomainException('Cliente sem contrato pré-pago.');
            }

            $stmt = $this->db->prepare('INSERT INTO pre_pago_cancelamentos (CLI_ID, PPC_Motivo) VALUES (?, ?)
                ON DUPLICATE KEY UPDATE CLI_ID = CLI_ID');
            $stmt->execute([$clienteId, $motivo]);
            $this->clientes->atualizarEstadoFinanceiro($clienteId, ['status_cadastro' => 'suspenso']);
            $stmt = $this->db->prepare("UPDATE campanhas SET CAM_Status = 'cancelada'
                WHERE CLI_ID = ? AND CAM_Status IN ('rascunho','agendada','processando')");
            $stmt->execute([$clienteId]);

            return $this->buscar($clienteId);
        });
    }

    public function buscar(int $clienteId): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM pre_pago_cancelamentos WHERE CLI_ID = ?');
        $stmt->execute([$clienteId]);

        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function apurar(int $clienteId): array
    {
        return $this->transacao->executar(function () use ($clienteId) {
            $this->clientes->buscarParaAtualizacao($clienteId);
            $cancelamento = $this->buscar($clienteId);
            if (!$cancelamento) {
                throw new DomainException('Cancelamento pré-pago não solicitado.');
            }
            if ($cancelamento['PPC_ApuradoEm'] !== null) {
                return $cancelamento;
            }

            $stmt = $this->db->prepare("SELECT 1 FROM cobrancas
                WHERE CLI_ID = ? AND COB_Origem = 'pre_pago' AND COB_Status IN ('pendente', 'vencido') LIMIT 1");
            $stmt->execute([$clienteId]);
            if ($stmt->fetchColumn()) {
                throw new DomainException('Ainda existem cobranças Pix pré-pagas a conciliar.');
            }

            (new EnvioPrePagoService())->encerrarOperacoesDoCliente($clienteId);
            $saldo = (new CreditosPrePagoService($this->db))->saldo($clienteId);
            if ($saldo['reservado'] !== 0) {
                throw new DomainException('Ainda existem créditos reservados a conciliar.');
            }

            $stmt = $this->db->prepare('UPDATE pre_pago_cancelamentos SET PPC_SaldoApuradoCentavos = ?, PPC_ApuradoEm = NOW()
                WHERE CLI_ID = ?');
            $stmt->execute([$saldo['disponivel'], $clienteId]);

            return $this->buscar($clienteId);
        });
    }
}
