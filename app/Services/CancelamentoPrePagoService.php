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

            $existente = $this->buscar($clienteId);
            if ($existente) {
                return $existente;
            }
            if (($cliente['CLI_StatusPagamento'] ?? '') !== 'pago' || ($cliente['CLI_StatusCadastro'] ?? '') !== 'ativo') {
                throw new DomainException('O cancelamento exige um contrato pré-pago ativo.');
            }

            $stmt = $this->db->prepare('INSERT INTO pre_pago_cancelamentos (CLI_ID, PPC_Motivo) VALUES (?, ?)');
            $stmt->execute([$clienteId, $motivo]);
            $this->clientes->atualizarEstadoFinanceiro($clienteId, ['status_cadastro' => 'suspenso']);
            (new \Models\Campanha())->cancelarAbertasPorCliente($clienteId);

            return $this->buscar($clienteId);
        });
    }

    public function buscar(int $clienteId): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM pre_pago_cancelamentos WHERE CLI_ID = ?');
        $stmt->execute([$clienteId]);

        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function listar(int $pagina): array
    {
        $porPagina = 25;
        $total = (int) $this->db->query('SELECT COUNT(*) FROM pre_pago_cancelamentos')->fetchColumn();
        $paginas = max(1, (int) ceil($total / $porPagina));
        $pagina = min($paginas, max(1, $pagina));
        $stmt = $this->db->prepare("SELECT ppc.*, c.CLI_Nome, c.CLI_Email
            FROM pre_pago_cancelamentos ppc JOIN clientes c ON c.CLI_ID = ppc.CLI_ID
            ORDER BY CASE
                WHEN ppc.PPC_DevolvidoEm IS NOT NULL OR ppc.PPC_SaldoApuradoCentavos = 0 THEN 1
                ELSE 0
            END, ppc.PPC_SolicitadoEm DESC, ppc.CLI_ID DESC
            LIMIT ? OFFSET ?");
        $stmt->bindValue(1, $porPagina, PDO::PARAM_INT);
        $stmt->bindValue(2, ($pagina - 1) * $porPagina, PDO::PARAM_INT);
        $stmt->execute();

        return [
            'solicitacoes' => $stmt->fetchAll(PDO::FETCH_ASSOC),
            'pagina' => $pagina,
            'paginas' => $paginas,
        ];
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

            if ((new \Models\Cobranca())->possuiPixPrePagoAberto($clienteId)) {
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

    public function aprovarDevolucao(int $clienteId, int $administradorId): array
    {
        if ($administradorId <= 0) {
            throw new DomainException('Identifique o administrador responsável pela aprovação.');
        }

        return $this->transacao->executar(function () use ($clienteId, $administradorId) {
            $cliente = $this->clientes->buscarParaAtualizacao($clienteId);
            $cancelamento = $this->buscar($clienteId);
            if (!$cancelamento || $cancelamento['PPC_ApuradoEm'] === null
                || ($cliente['CLI_StatusCadastro'] ?? '') !== 'suspenso') {
                throw new DomainException('Finalize a apuração do cancelamento antes de aprovar a devolução.');
            }
            if ($cancelamento['PPC_AprovadoEm'] !== null) {
                return $cancelamento;
            }
            $centavos = (int) $cancelamento['PPC_SaldoApuradoCentavos'];
            if ($centavos <= 0) {
                throw new DomainException('O cancelamento não tem saldo a devolver.');
            }

            $carteira = new CreditosPrePagoService($this->db);
            if ($carteira->saldo($clienteId) !== ['disponivel' => $centavos, 'reservado' => 0]) {
                throw new DomainException('O saldo atual diverge do valor apurado para devolução.');
            }
            $carteira->reservar($clienteId, 'cancelamento:' . $clienteId, $centavos);
            $stmt = $this->db->prepare('UPDATE pre_pago_cancelamentos SET PPC_AprovadoEm = NOW(), PPC_AprovadoPor = ?
                WHERE CLI_ID = ?');
            $stmt->execute([$administradorId, $clienteId]);

            return $this->buscar($clienteId);
        });
    }

    public function registrarDevolucaoConfirmada(int $clienteId, int $administradorId, string $referencia, int $centavos): array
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

        return $this->transacao->executar(function () use ($clienteId, $administradorId, $referencia, $centavos) {
            $this->clientes->buscarParaAtualizacao($clienteId);
            $cancelamento = $this->buscar($clienteId);
            if (!$cancelamento || $cancelamento['PPC_AprovadoEm'] === null
                || (int) $cancelamento['PPC_SaldoApuradoCentavos'] !== $centavos) {
                throw new DomainException('A devolução precisa ser aprovada e corresponder ao saldo apurado.');
            }
            if ($cancelamento['PPC_DevolvidoEm'] !== null) {
                if ($cancelamento['PPC_ReferenciaDevolucao'] !== $referencia) {
                    throw new DomainException('A devolução já foi registrada com outra referência.');
                }
                return $cancelamento;
            }

            $stmt = $this->db->prepare('UPDATE pre_pago_cancelamentos SET PPC_DevolvidoEm = NOW(),
                PPC_DevolvidoPor = ?, PPC_ReferenciaDevolucao = ? WHERE CLI_ID = ?');
            try {
                $stmt->execute([$administradorId, $referencia, $clienteId]);
            } catch (\PDOException $e) {
                if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                    throw new DomainException('Esta referência já identifica outra devolução.', 0, $e);
                }
                throw $e;
            }
            (new CreditosPrePagoService($this->db))->baixarDevolucao($clienteId, 'cancelamento:' . $clienteId, $centavos);

            return $this->buscar($clienteId);
        });
    }
}
