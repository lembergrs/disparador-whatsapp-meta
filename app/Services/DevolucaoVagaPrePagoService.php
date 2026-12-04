<?php

namespace Services;

use Core\Database;
use DomainException;
use Models\Cliente;
use Models\FinanceiroTransacao;
use PDO;

final class DevolucaoVagaPrePagoService
{
    private PDO $db;
    private FinanceiroTransacao $transacao;
    private Cliente $clientes;

    public function __construct()
    {
        $this->db = Database::getInstance();
        $this->transacao = new FinanceiroTransacao();
        $this->clientes = new Cliente($this->db);
    }

    public function listar(int $clienteId): array
    {
        $stmt = $this->db->prepare("SELECT v.*, p.PPP_VagaCentavos,
            (v.PPV_PrimeiraOcupacaoEm IS NULL AND v.PPV_DevolucaoAprovadaEm IS NULL
                AND v.PPV_ReembolsadoEm IS NULL AND NOW() <= DATE_ADD(v.PPV_PagoEm, INTERVAL 7 DAY)) AS elegivel
            FROM pre_pago_vagas v JOIN pre_pago_pagamentos p ON p.COB_ID = v.COB_ID AND p.CLI_ID = v.CLI_ID
            WHERE v.CLI_ID = ? ORDER BY v.PPV_ID DESC");
        $stmt->execute([$clienteId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function aprovar(int $clienteId, int $vagaId, int $administradorId): void
    {
        if ($administradorId <= 0) {
            throw new DomainException('Identifique o administrador responsável pela aprovação.');
        }

        $this->transacao->executar(function () use ($clienteId, $vagaId, $administradorId) {
            $this->clientes->buscarParaAtualizacao($clienteId);
            $vaga = $this->buscar($clienteId, $vagaId);
            if ($vaga['PPV_DevolucaoAprovadaEm'] !== null) {
                return;
            }

            $stmt = $this->db->prepare('UPDATE pre_pago_vagas
                SET PPV_DevolucaoAprovadaEm = NOW(), PPV_DevolucaoAprovadaPor = ?
                WHERE PPV_ID = ? AND CLI_ID = ? AND PPV_PrimeiraOcupacaoEm IS NULL
                    AND PPV_ReembolsadoEm IS NULL AND PPV_DevolucaoAprovadaEm IS NULL
                    AND NOW() <= DATE_ADD(PPV_PagoEm, INTERVAL 7 DAY)');
            $stmt->execute([$administradorId, $vagaId, $clienteId]);
            if ($stmt->rowCount() !== 1) {
                throw new DomainException('A devolução exige uma vaga nunca ocupada e comprada há até sete dias.');
            }
        });
    }

    public function confirmar(int $clienteId, int $vagaId, int $administradorId, int $centavos, string $referencia): void
    {
        $referencia = trim($referencia);
        if ($administradorId <= 0) {
            throw new DomainException('Entre com uma conta de administrador para confirmar a devolução.');
        }
        if ($centavos <= 0) {
            throw new DomainException('Informe o valor efetivamente devolvido.');
        }
        if (!preg_match('/^[A-Za-z0-9_.:-]{1,100}$/D', $referencia)) {
            throw new DomainException('Informe a referência do pagamento usando letras sem acento, números, hífen, ponto, dois-pontos ou sublinhado, sem espaços.');
        }

        $this->transacao->executar(function () use ($clienteId, $vagaId, $administradorId, $centavos, $referencia) {
            $this->clientes->buscarParaAtualizacao($clienteId);
            $vaga = $this->buscar($clienteId, $vagaId);
            if ($vaga['PPV_DevolucaoAprovadaEm'] === null || (int) $vaga['PPP_VagaCentavos'] !== $centavos) {
                throw new DomainException('A vaga precisa de aprovação e o valor deve corresponder ao preço pago.');
            }
            if ($vaga['PPV_ReembolsadoEm'] !== null) {
                if ($vaga['PPV_ReferenciaDevolucao'] !== $referencia) {
                    throw new DomainException('A devolução da vaga já foi registrada com outra referência.');
                }
                return;
            }

            $stmt = $this->db->prepare('UPDATE pre_pago_vagas
                SET PPV_ReembolsadoEm = NOW(), PPV_DevolucaoConfirmadaPor = ?, PPV_ReferenciaDevolucao = ?
                WHERE PPV_ID = ? AND CLI_ID = ?');
            try {
                $stmt->execute([$administradorId, $referencia, $vagaId, $clienteId]);
            } catch (\PDOException $e) {
                if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                    throw new DomainException('A referência já identifica outra devolução de vaga.', 0, $e);
                }
                throw $e;
            }
        });
    }

    private function buscar(int $clienteId, int $vagaId): array
    {
        $stmt = $this->db->prepare('SELECT v.*, p.PPP_VagaCentavos FROM pre_pago_vagas v
            JOIN pre_pago_pagamentos p ON p.COB_ID = v.COB_ID AND p.CLI_ID = v.CLI_ID
            WHERE v.PPV_ID = ? AND v.CLI_ID = ? FOR UPDATE');
        $stmt->execute([$vagaId, $clienteId]);
        $vaga = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$vaga) {
            throw new DomainException('Vaga adicional não encontrada para este cliente.');
        }

        return $vaga;
    }
}
