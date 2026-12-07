<?php

namespace Services;

use Core\Database;
use DomainException;
use Models\Cliente;
use Models\FinanceiroTransacao;
use Models\Plano;
use PDO;
use PDOStatement;

final class EnvioPrePagoService
{
    private PDO $db;
    private CreditosPrePagoService $carteira;
    private Cliente $clientes;
    private Plano $planos;
    private FinanceiroTransacao $transacao;

    public function __construct()
    {
        $this->db = Database::getInstance();
        $this->carteira = new CreditosPrePagoService($this->db);
        $this->clientes = new Cliente($this->db);
        $this->planos = new Plano();
        $this->transacao = new FinanceiroTransacao();
    }

    public function iniciarEnvioUnitario(int $clienteId, string $referencia): array
    {
        return $this->transacao->executar(function () use ($clienteId, $referencia) {
            $this->validarReferencia($referencia);
            $this->bloquearClienteAtivo($clienteId);
            if (!$this->buscarOperacao($clienteId, $referencia)) {
                $this->reservar($clienteId, $referencia, 1);
            }
            return $this->iniciarTentativa($clienteId, $referencia, $referencia);
        });
    }

    private function executarNaTransacao(callable $operacao)
    {
        return $this->db->inTransaction() ? $operacao() : $this->transacao->executar($operacao);
    }

    public function reservar(int $clienteId, string $referencia, int $quantidade): void
    {
        $this->validarReferencia($referencia);
        if ($quantidade < 1 || $quantidade > 4294967295) {
            throw new DomainException('Quantidade de mensagens inválida.');
        }

        $this->executarNaTransacao(function () use ($clienteId, $referencia, $quantidade) {
            $plano = $this->bloquearClienteAtivo($clienteId);
            $operacao = $this->buscarOperacao($clienteId, $referencia);
            if ($operacao) {
                if ((int) $operacao['PPO_Quantidade'] !== $quantidade || $operacao['PPO_Status'] !== 'aberta') {
                    throw new DomainException('A referência identifica outra reserva pré-paga ou uma reserva encerrada.');
                }
                return;
            }

            $custo = PlanoPrePagoConfigService::custoDisparos($plano, $quantidade);
            $this->carteira->reservar($clienteId, $referencia, $custo);
            $this->executar('INSERT INTO pre_pago_operacoes (CLI_ID, PPO_Referencia, PPO_CustoUnitarioCentavos, PPO_Quantidade)
                VALUES (?, ?, ?, ?)', [$clienteId, $referencia, intdiv($custo, $quantidade), $quantidade]);
        });
    }

    /**
     * Chamar após validações locais, imediatamente antes da requisição à Meta.
     * Somente o processo que recebe nova=true pode iniciar a chamada externa.
     */
    public function iniciarTentativa(int $clienteId, string $referencia, string $tentativa, ?callable $validarOrigem = null): array
    {
        $this->validarReferencia($referencia);
        $this->validarReferencia($tentativa);

        return $this->executarNaTransacao(function () use ($clienteId, $referencia, $tentativa, $validarOrigem) {
            $this->bloquearClienteAtivo($clienteId);
            if ($validarOrigem !== null) { $validarOrigem(); }
            $operacao = $this->buscarOperacao($clienteId, $referencia);
            if (!$operacao) {
                throw new DomainException('Reserva de envio pré-paga inexistente.');
            }
            $operacaoId = (int) $operacao['PPO_ID'];
            $anterior = $this->buscarTentativa($clienteId, $tentativa);
            if ($anterior) {
                if ((int) $anterior['PPO_ID'] !== $operacaoId) {
                    throw new DomainException('A referência da tentativa pertence a outra operação.');
                }
                return [
                    'nova' => false, 'status' => $anterior['PPT_Status'],
                    'message_id' => $anterior['PPT_MessageId'],
                ];
            }

            if ($operacao['PPO_Status'] !== 'aberta' || (int) $operacao['PPO_Tentativas'] >= (int) $operacao['PPO_Quantidade']) {
                throw new DomainException('Reserva sem tentativas disponíveis.');
            }
            $this->carteira->debitarReserva($clienteId, $referencia, $tentativa, (int) $operacao['PPO_CustoUnitarioCentavos']);
            $this->executar('INSERT INTO pre_pago_tentativas (CLI_ID, PPO_ID, PPT_Referencia) VALUES (?, ?, ?)',
                [$clienteId, $operacaoId, $tentativa]);
            $this->executar('UPDATE pre_pago_operacoes SET PPO_Tentativas = PPO_Tentativas + 1 WHERE PPO_ID = ?', [$operacaoId]);

            return ['nova' => true, 'status' => 'em_transito', 'message_id' => null];
        });
    }

    public function registrarResultado(int $clienteId, string $tentativa, string $status, ?string $messageId = null): void
    {
        $this->validarReferencia($tentativa);
        if (!in_array($status, ['aceita', 'recusada', 'incerta'], true)
            || ($status === 'aceita' && ($messageId === null || $messageId === '' || strlen($messageId) > 255))
            || ($status !== 'aceita' && $messageId !== null)) {
            throw new DomainException('Resultado de tentativa inválido.');
        }

        $this->transacao->executar(function () use ($clienteId, $tentativa, $status, $messageId) {
            $this->clientes->buscarParaAtualizacao($clienteId);
            $anterior = $this->buscarTentativa($clienteId, $tentativa);
            if (!$anterior) {
                throw new DomainException('Tentativa pré-paga não encontrada.');
            }
            if ($anterior['PPT_Status'] === $status && $anterior['PPT_MessageId'] === $messageId) {
                return;
            }
            if (!in_array($anterior['PPT_Status'], ['em_transito', 'incerta'], true)) {
                throw new DomainException('Resultado da tentativa já registrado.');
            }

            $this->executar('UPDATE pre_pago_tentativas SET PPT_Status = ?, PPT_MessageId = ?, PPT_DataResultado = NOW() WHERE PPT_ID = ?',
                [$status, $messageId, $anterior['PPT_ID']]);
        });
    }

    public function encerrar(int $clienteId, string $referencia): void
    {
        $this->validarReferencia($referencia);
        $this->executarNaTransacao(function () use ($clienteId, $referencia) {
            $this->clientes->buscarParaAtualizacao($clienteId);
            $operacao = $this->buscarOperacao($clienteId, $referencia);
            if (!$operacao || $operacao['PPO_Status'] === 'encerrada') {
                return;
            }

            $pendente = $this->executar("SELECT 1 FROM pre_pago_tentativas WHERE PPO_ID = ?
                AND PPT_Status IN ('em_transito', 'incerta') LIMIT 1", [$operacao['PPO_ID']])->fetchColumn();
            if ($pendente) {
                throw new DomainException('A operação ainda tem tentativas aguardando conciliação.');
            }

            $naoConsumido = ((int) $operacao['PPO_Quantidade'] - (int) $operacao['PPO_Tentativas'])
                * (int) $operacao['PPO_CustoUnitarioCentavos'];
            if ($naoConsumido > 0) {
                $this->carteira->liberarReserva($clienteId, $referencia, 'encerrar:' . $operacao['PPO_ID'], $naoConsumido);
            }
            $this->executar("UPDATE pre_pago_operacoes SET PPO_Status = 'encerrada' WHERE PPO_ID = ?", [$operacao['PPO_ID']]);
        });
    }

    public function encerrarOperacoesDoCliente(int $clienteId): void
    {
        $this->executarNaTransacao(function () use ($clienteId) {
            $cliente = $this->clientes->buscarParaAtualizacao($clienteId);
            if (($cliente['CLI_StatusCadastro'] ?? '') !== 'suspenso') {
                throw new DomainException('A carteira deve estar suspensa para o encerramento das operações.');
            }
            $referencias = $this->executar("SELECT PPO_Referencia FROM pre_pago_operacoes
                WHERE CLI_ID = ? AND PPO_Status = 'aberta' ORDER BY PPO_ID", [$clienteId])->fetchAll(PDO::FETCH_COLUMN);
            foreach ($referencias as $referencia) {
                $this->encerrar($clienteId, $referencia);
            }
        });
    }

    public function encerrarCampanhasTerminadas(): void
    {
        if (!$this->db->query("SHOW TABLES LIKE 'pre_pago_operacoes'")->fetchColumn()) {
            return;
        }
        $operacoes = $this->db->query("SELECT p.CLI_ID, p.PPO_Referencia FROM pre_pago_operacoes p
            JOIN campanhas c ON p.PPO_Referencia = CONCAT('campanha:', c.CAM_ID) AND p.CLI_ID = c.CLI_ID
            WHERE p.PPO_Status = 'aberta' AND c.CAM_Status IN ('finalizada', 'cancelada')
            AND NOT EXISTS (SELECT 1 FROM pre_pago_tentativas t WHERE t.PPO_ID = p.PPO_ID
                AND t.PPT_Status IN ('em_transito','incerta'))
            ORDER BY p.PPO_ID LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($operacoes as $operacao) {
            $this->encerrar((int) $operacao['CLI_ID'], $operacao['PPO_Referencia']);
        }
    }

    private function bloquearClienteAtivo(int $clienteId): array
    {
        $cliente = $this->clientes->buscarParaAtualizacao($clienteId);
        $plano = $this->planos->buscar((int) ($cliente['CLI_Plano_DR'] ?? 0));
        if (!$cliente || !$plano || !PlanoPrePagoConfigService::ehPrePago($plano)
            || $cliente['CLI_Ativo'] !== 'S' || $cliente['CLI_StatusCadastro'] !== 'ativo'
            || $cliente['CLI_StatusPagamento'] !== 'pago') {
            throw new DomainException('O cliente precisa ter pré-pago ativo para enviar.');
        }

        return $plano;
    }

    private function buscarOperacao(int $clienteId, string $referencia): ?array
    {
        return $this->executar('SELECT * FROM pre_pago_operacoes WHERE CLI_ID = ? AND PPO_Referencia = ?',
            [$clienteId, $referencia])->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function buscarTentativa(int $clienteId, string $tentativa): ?array
    {
        return $this->executar('SELECT * FROM pre_pago_tentativas WHERE CLI_ID = ? AND PPT_Referencia = ?',
            [$clienteId, $tentativa])->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function validarReferencia(string $referencia): void
    {
        if (!preg_match('/^[!-~]{1,175}$/D', $referencia)) {
            throw new DomainException('Referência de envio pré-pago inválida.');
        }
    }

    private function executar(string $sql, array $params): PDOStatement
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt;
    }
}
