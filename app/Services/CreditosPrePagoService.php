<?php

namespace Services;

use Core\Database;
use PDO;
use DomainException;
use LogicException;

class CreditosPrePagoService
{
    private $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::getInstance();
    }

    public function saldo(int $clienteId): array
    {
        if ($clienteId <= 0) {
            throw new DomainException('Cliente invalido.');
        }
        $stmt = $this->db->prepare('SELECT CRC_DisponivelCentavos, CRC_ReservadoCentavos FROM creditos_clientes WHERE CLI_ID = ?');
        $stmt->execute([$clienteId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return [
            'disponivel' => (int) ($row['CRC_DisponivelCentavos'] ?? 0),
            'reservado' => (int) ($row['CRC_ReservadoCentavos'] ?? 0)
        ];
    }

    /**
     * Primitiva interna. O chamador financeiro deve validar titularidade,
     * modalidade, finalidade, valor e confirmacao do pagamento antes de chamar.
     * A transacao e exclusiva deste metodo; nao chamar dentro de outra transacao.
     */
    public function creditarPagamentoConfirmado(int $clienteId, int $cobrancaId, int $centavos, string $pagoEm): array
    {
        if ($clienteId <= 0 || $cobrancaId <= 0 || $centavos <= 0) {
            throw new DomainException('Dados de credito invalidos.');
        }
        $data = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $pagoEm);
        if (!$data || $data->format('Y-m-d H:i:s') !== $pagoEm) {
            throw new DomainException('Data de pagamento invalida.');
        }
        if ($this->db->inTransaction()) {
            throw new LogicException('Transacao externa nao suportada nesta primitiva.');
        }

        $this->db->beginTransaction();
        try {
            $this->executar('INSERT INTO creditos_clientes (CLI_ID) VALUES (?) ON DUPLICATE KEY UPDATE CLI_ID = CLI_ID', [$clienteId]);
            $carteira = $this->executar('SELECT * FROM creditos_clientes WHERE CLI_ID = ? FOR UPDATE', [$clienteId])->fetch(PDO::FETCH_ASSOC);
            $existente = $this->executar('SELECT * FROM creditos_recargas WHERE COB_ID = ? FOR UPDATE', [$cobrancaId])->fetch(PDO::FETCH_ASSOC);
            if ($existente) {
                if ((int) $existente['CLI_ID'] !== $clienteId || (int) $existente['REC_ValorCentavos'] !== $centavos) {
                    throw new DomainException('Pagamento ja vinculado com dados divergentes.');
                }
                $this->db->commit();
                return ['creditado' => false, 'recarga_id' => (int) $existente['REC_ID']];
            }
            $antes = (int) $carteira['CRC_DisponivelCentavos'];
            $reservado = (int) $carteira['CRC_ReservadoCentavos'];
            if ($antes > PHP_INT_MAX - $centavos) {
                throw new DomainException('Limite monetario excedido.');
            }
            $depois = $antes + $centavos;
            $this->executar('INSERT INTO creditos_recargas (CLI_ID, COB_ID, REC_ValorCentavos, REC_DisponivelCentavos, REC_DataPagamento) VALUES (?, ?, ?, ?, ?)', [$clienteId, $cobrancaId, $centavos, $centavos, $pagoEm]);
            $recargaId = (int) $this->db->lastInsertId();
            $this->executar('UPDATE creditos_clientes SET CRC_DisponivelCentavos = ? WHERE CLI_ID = ?', [$depois, $clienteId]);
            $this->executar("INSERT INTO creditos_movimentacoes (CLI_ID, CRM_ChaveIdempotencia, CRM_Tipo, CRM_ValorCentavos, CRM_DisponivelAntes, CRM_DisponivelDepois, CRM_ReservadoAntes, CRM_ReservadoDepois, CRM_Referencia) VALUES (?, ?, 'credito', ?, ?, ?, ?, ?, ?)", [$clienteId, 'recarga:' . $cobrancaId, $centavos, $antes, $depois, $reservado, $reservado, 'cobranca:' . $cobrancaId]);
            $movimentoId = (int) $this->db->lastInsertId();
            $this->executar('INSERT INTO creditos_movimentacoes_lotes (CRM_ID, REC_ID, CML_ValorCentavos) VALUES (?, ?, ?)', [$movimentoId, $recargaId, $centavos]);
            $this->db->commit();
            return ['creditado' => true, 'recarga_id' => $recargaId];
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    private function executar(string $sql, array $parametros): \PDOStatement
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($parametros);
        return $stmt;
    }
}
