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

    public function extrato(int $clienteId, ?int $antesDe = null): array
    {
        if ($clienteId <= 0 || ($antesDe !== null && $antesDe <= 0)) {
            throw new DomainException('Parâmetros de extrato inválidos.');
        }

        $filtro = $antesDe !== null ? 'AND CRM_ID < ?' : '';
        $parametros = $antesDe !== null ? [$clienteId, $antesDe] : [$clienteId];
        $movimentos = $this->executar("SELECT CRM_ID, CRM_Tipo, CRM_ValorCentavos,
                CRM_DisponivelDepois, CRM_ReservadoDepois, CRM_Data
            FROM creditos_movimentacoes WHERE CLI_ID = ? {$filtro} ORDER BY CRM_ID DESC LIMIT 26", $parametros)
            ->fetchAll(PDO::FETCH_ASSOC);
        $temMais = count($movimentos) > 25;
        if ($temMais) {
            array_pop($movimentos);
        }

        return [
            'movimentos' => $movimentos,
            'proximo' => $temMais ? (int) end($movimentos)['CRM_ID'] : null,
        ];
    }

    /**
     * Primitiva interna. O chamador financeiro deve validar titularidade,
     * modalidade, finalidade, valor e confirmacao do pagamento antes de chamar.
     * Participa da transacao do chamador quando aberta na mesma conexao.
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
        $transacaoPropria = !$this->db->inTransaction();
        if ($transacaoPropria) {
            $this->db->beginTransaction();
        }
        try {
            $this->executar('INSERT INTO creditos_clientes (CLI_ID) VALUES (?) ON DUPLICATE KEY UPDATE CLI_ID = CLI_ID', [$clienteId]);
            $carteira = $this->executar('SELECT * FROM creditos_clientes WHERE CLI_ID = ? FOR UPDATE', [$clienteId])->fetch(PDO::FETCH_ASSOC);
            $existente = $this->executar('SELECT * FROM creditos_recargas WHERE COB_ID = ? FOR UPDATE', [$cobrancaId])->fetch(PDO::FETCH_ASSOC);
            if ($existente) {
                if ((int) $existente['CLI_ID'] !== $clienteId || (int) $existente['REC_ValorCentavos'] !== $centavos) {
                    throw new DomainException('Pagamento ja vinculado com dados divergentes.');
                }
                if ($transacaoPropria) {
                    $this->db->commit();
                }
                return ['creditado' => false, 'recarga_id' => (int) $existente['REC_ID']];
            }
            $antes = (int) $carteira['CRC_DisponivelCentavos'];
            $reservado = (int) $carteira['CRC_ReservadoCentavos'];
            if ($reservado > PHP_INT_MAX - $antes || $centavos > PHP_INT_MAX - $antes - $reservado) {
                throw new DomainException('Limite monetario excedido.');
            }
            $depois = $antes + $centavos;
            $this->executar('INSERT INTO creditos_recargas (CLI_ID, COB_ID, REC_ValorCentavos, REC_DisponivelCentavos, REC_DataPagamento) VALUES (?, ?, ?, ?, ?)', [$clienteId, $cobrancaId, $centavos, $centavos, $pagoEm]);
            $recargaId = (int) $this->db->lastInsertId();
            $this->executar('UPDATE creditos_clientes SET CRC_DisponivelCentavos = ? WHERE CLI_ID = ?', [$depois, $clienteId]);
            $this->executar("INSERT INTO creditos_movimentacoes (CLI_ID, CRM_ChaveIdempotencia, CRM_Tipo, CRM_ValorCentavos, CRM_DisponivelAntes, CRM_DisponivelDepois, CRM_ReservadoAntes, CRM_ReservadoDepois, CRM_Referencia) VALUES (?, ?, 'credito', ?, ?, ?, ?, ?, ?)", [$clienteId, 'recarga:' . $cobrancaId, $centavos, $antes, $depois, $reservado, $reservado, 'cobranca:' . $cobrancaId]);
            $movimentoId = (int) $this->db->lastInsertId();
            $this->executar('INSERT INTO creditos_movimentacoes_lotes (CRM_ID, REC_ID, CML_ValorCentavos) VALUES (?, ?, ?)', [$movimentoId, $recargaId, $centavos]);
            if ($transacaoPropria) {
                $this->db->commit();
            }
            return ['creditado' => true, 'recarga_id' => $recargaId];
        } catch (\Throwable $e) {
            if ($transacaoPropria && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }


    public function reservar(int $clienteId, string $referencia, int $centavos): array
    {
        return $this->movimentarReserva($clienteId, $referencia, 'reserva:' . $referencia, $centavos, 'reserva');
    }

    public function debitarReserva(int $clienteId, string $referencia, string $tentativa, int $centavos): array
    {
        return $this->movimentarReserva($clienteId, $referencia, 'debito:' . $tentativa, $centavos, 'debito');
    }

    public function liberarReserva(int $clienteId, string $referencia, string $operacao, int $centavos): array
    {
        return $this->movimentarReserva($clienteId, $referencia, 'liberacao:' . $operacao, $centavos, 'liberacao');
    }

    public function baixarDevolucao(int $clienteId, string $reserva, int $centavos): array
    {
        return $this->movimentarReserva($clienteId, $reserva, 'reembolso:' . $reserva, $centavos, 'reembolso');
    }

    public function validarEstruturaMigracao(): void
    {
        $colunas = $this->db->query("SELECT CONCAT(TABLE_NAME, '.', COLUMN_NAME)
            FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
            AND (TABLE_NAME, COLUMN_NAME) IN (
                ('clientes', 'CLI_AbaterSaldoPrePago'),
                ('cobrancas', 'COB_CreditoPrePagoCentavos'),
                ('pre_pago_abatimentos', 'PPA_CreditoCentavos')
            )")->fetchAll(PDO::FETCH_COLUMN);
        if (count($colunas) !== 3) {
            throw new DomainException('O banco ainda precisa das migrations de migração e abatimento do pré-pago.');
        }
    }

    /**
     * Primitiva interna de migração. O chamador deve suspender os envios, conciliar
     * as reservas e persistir a composição da cobrança nesta mesma transação.
     */
    public function abaterMensalidade(int $clienteId, int $cobrancaId, int $valorAposDescontos): array
    {
        if (!$this->db->inTransaction()) {
            throw new LogicException('O abatimento exige a transação da cobrança.');
        }
        if ($clienteId <= 0 || $cobrancaId <= 0 || $valorAposDescontos < 0) {
            throw new DomainException('Dados inválidos para o abatimento pré-pago.');
        }

        $carteira = $this->executar('SELECT * FROM creditos_clientes WHERE CLI_ID = ? FOR UPDATE',
            [$clienteId])->fetch(PDO::FETCH_ASSOC);
        $anterior = $this->executar('SELECT * FROM pre_pago_abatimentos WHERE COB_ID = ? FOR UPDATE',
            [$cobrancaId])->fetch(PDO::FETCH_ASSOC);
        if ($anterior) {
            if ((int) $anterior['CLI_ID'] !== $clienteId || (int) $anterior['PPA_ValorAntesCentavos'] !== $valorAposDescontos) {
                throw new DomainException('A cobrança já possui abatimento com composição divergente.');
            }
            $credito = (int) $anterior['PPA_CreditoCentavos'];
            return ['credito_centavos' => $credito, 'a_pagar_centavos' => $valorAposDescontos - $credito];
        }

        if ((int) ($carteira['CRC_ReservadoCentavos'] ?? 0) > 0) {
            throw new DomainException('Concilie as reservas antes de usar créditos na mensalidade.');
        }
        $credito = min($valorAposDescontos, (int) ($carteira['CRC_DisponivelCentavos'] ?? 0));
        if ($credito > 0) {
            $referencia = 'mensalidade:' . $cobrancaId;
            $this->reservar($clienteId, $referencia, $credito);
            $this->movimentarReserva($clienteId, $referencia, $referencia, $credito, 'mensalidade');
        }

        $this->executar('INSERT INTO pre_pago_abatimentos (COB_ID, CLI_ID, PPA_ValorAntesCentavos, PPA_CreditoCentavos)
            VALUES (?, ?, ?, ?)', [$cobrancaId, $clienteId, $valorAposDescontos, $credito]);

        return ['credito_centavos' => $credito, 'a_pagar_centavos' => $valorAposDescontos - $credito];
    }

    private function movimentarReserva(int $clienteId, string $referencia, string $chave, int $valor, string $tipo): array
    {
        if ($clienteId <= 0 || $valor <= 0 || !preg_match('/^[!-~]{1,191}$/D', $referencia)
            || !preg_match('/^[!-~]{1,191}$/D', $chave)) {
            throw new DomainException('Movimentacao invalida.');
        }
        $transacaoPropria = !$this->db->inTransaction();
        if ($transacaoPropria) {
            $this->db->beginTransaction();
        }
        try {
            $carteira = $this->executar('SELECT * FROM creditos_clientes WHERE CLI_ID = ? FOR UPDATE', [$clienteId])->fetch(PDO::FETCH_ASSOC);
            if (!$carteira) {
                throw new DomainException('Carteira inexistente ou sem saldo.');
            }
            $anterior = $this->executar('SELECT * FROM creditos_movimentacoes WHERE CLI_ID = ? AND CRM_ChaveIdempotencia = ?', [$clienteId, $chave])->fetch(PDO::FETCH_ASSOC);
            if ($anterior) {
                if ($anterior['CRM_Tipo'] !== $tipo || $anterior['CRM_Referencia'] !== $referencia || (int) $anterior['CRM_ValorCentavos'] !== $valor) {
                    throw new DomainException('Chave de idempotencia com dados divergentes.');
                }
                if ($transacaoPropria) {
                    $this->db->commit();
                }
                return ['aplicado' => false, 'movimento_id' => (int) $anterior['CRM_ID']];
            }
            $disponivel = (int) $carteira['CRC_DisponivelCentavos'];
            $reservado = (int) $carteira['CRC_ReservadoCentavos'];
            $reserva = $this->executar('SELECT * FROM creditos_reservas WHERE CLI_ID = ? AND CRV_Referencia = ? FOR UPDATE', [$clienteId, $referencia])->fetch(PDO::FETCH_ASSOC);
            if ($tipo === 'reserva') {
                if ($reserva || $disponivel < $valor || $reservado > PHP_INT_MAX - $valor) {
                    throw new DomainException('Reserva existente ou saldo insuficiente.');
                }
                $this->executar('INSERT INTO creditos_reservas (CLI_ID, CRV_Referencia, CRV_ValorCentavos, CRV_PendenteCentavos) VALUES (?, ?, ?, ?)', [$clienteId, $referencia, $valor, $valor]);
                $reservaId = (int) $this->db->lastInsertId();
                $lotes = $this->executar('SELECT REC_ID, REC_DisponivelCentavos AS saldo FROM creditos_recargas WHERE CLI_ID = ? AND REC_DisponivelCentavos > 0 ORDER BY REC_DataPagamento, REC_ID FOR UPDATE', [$clienteId])->fetchAll(PDO::FETCH_ASSOC);
                $novoDisponivel = $disponivel - $valor;
                $novoReservado = $reservado + $valor;
            } else {
                if (!$reserva || (int) $reserva['CRV_PendenteCentavos'] < $valor || $reservado < $valor) {
                    throw new DomainException('Saldo reservado insuficiente.');
                }
                $reservaId = (int) $reserva['CRV_ID'];
                $lotes = $this->executar('SELECT l.REC_ID, l.CRL_PendenteCentavos AS saldo FROM creditos_reservas_lotes l JOIN creditos_recargas r ON r.REC_ID = l.REC_ID WHERE l.CRV_ID = ? AND r.CLI_ID = ? AND l.CRL_PendenteCentavos > 0 ORDER BY r.REC_DataPagamento, r.REC_ID FOR UPDATE', [$reservaId, $clienteId])->fetchAll(PDO::FETCH_ASSOC);
                if ($tipo === 'liberacao' && $disponivel > PHP_INT_MAX - $valor) {
                    throw new DomainException('Limite monetario excedido.');
                }
                $novoDisponivel = $disponivel + ($tipo === 'liberacao' ? $valor : 0);
                $novoReservado = $reservado - $valor;
                $campo = $tipo === 'liberacao' ? 'CRV_LiberadoCentavos' : 'CRV_ConsumidoCentavos';
                $this->executar("UPDATE creditos_reservas SET CRV_PendenteCentavos = CRV_PendenteCentavos - ?, $campo = $campo + ? WHERE CRV_ID = ?", [$valor, $valor, $reservaId]);
            }
            $this->executar('INSERT INTO creditos_movimentacoes (CLI_ID, CRM_ChaveIdempotencia, CRM_Tipo, CRM_ValorCentavos, CRM_DisponivelAntes, CRM_DisponivelDepois, CRM_ReservadoAntes, CRM_ReservadoDepois, CRM_Referencia) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)', [$clienteId, $chave, $tipo, $valor, $disponivel, $novoDisponivel, $reservado, $novoReservado, $referencia]);
            $movimentoId = (int) $this->db->lastInsertId();
            $restante = $valor;
            foreach ($lotes as $lote) {
                if ($restante === 0) {
                    break;
                }
                $quantia = min($restante, (int) $lote['saldo']);
                $id = (int) $lote['REC_ID'];
                if ($tipo === 'reserva') {
                    $stmt = $this->executar('UPDATE creditos_recargas SET REC_DisponivelCentavos = REC_DisponivelCentavos - ?, REC_ReservadoCentavos = REC_ReservadoCentavos + ? WHERE REC_ID = ? AND REC_DisponivelCentavos >= ?', [$quantia, $quantia, $id, $quantia]);
                    $this->executar('INSERT INTO creditos_reservas_lotes (CRV_ID, REC_ID, CRL_ValorCentavos, CRL_PendenteCentavos) VALUES (?, ?, ?, ?)', [$reservaId, $id, $quantia, $quantia]);
                } else {
                    $retorno = $tipo === 'liberacao' ? $quantia : 0;
                    $stmt = $this->executar('UPDATE creditos_recargas SET REC_ReservadoCentavos = REC_ReservadoCentavos - ?, REC_DisponivelCentavos = REC_DisponivelCentavos + ? WHERE REC_ID = ? AND REC_ReservadoCentavos >= ?', [$quantia, $retorno, $id, $quantia]);
                    $campo = $tipo === 'liberacao' ? 'CRL_LiberadoCentavos' : 'CRL_ConsumidoCentavos';
                    $this->executar("UPDATE creditos_reservas_lotes SET CRL_PendenteCentavos = CRL_PendenteCentavos - ?, $campo = $campo + ? WHERE CRV_ID = ? AND REC_ID = ?", [$quantia, $quantia, $reservaId, $id]);
                }
                if ($stmt->rowCount() !== 1) {
                    throw new LogicException('Inconsistencia no saldo do lote.');
                }
                $this->executar('INSERT INTO creditos_movimentacoes_lotes (CRM_ID, REC_ID, CML_ValorCentavos) VALUES (?, ?, ?)', [$movimentoId, $id, $quantia]);
                $restante -= $quantia;
            }
            if ($restante !== 0) {
                throw new LogicException('Saldo da carteira divergente dos lotes.');
            }
            $this->executar('UPDATE creditos_clientes SET CRC_DisponivelCentavos = ?, CRC_ReservadoCentavos = ? WHERE CLI_ID = ?', [$novoDisponivel, $novoReservado, $clienteId]);
            if ($transacaoPropria) {
                $this->db->commit();
            }
            return ['aplicado' => true, 'movimento_id' => $movimentoId];
        } catch (\Throwable $e) {
            if ($transacaoPropria && $this->db->inTransaction()) {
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
