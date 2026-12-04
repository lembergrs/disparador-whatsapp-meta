-- Fundação aditiva. Não cria nem ativa plano comercial.
ALTER TABLE planos
    ADD COLUMN PLA_Modalidade ENUM('recorrente','pre_pago') NOT NULL DEFAULT 'recorrente',
    ADD COLUMN PLA_AtivacaoCentavos BIGINT UNSIGNED NULL,
    ADD COLUMN PLA_DisparoCentavos BIGINT UNSIGNED NULL,
    ADD COLUMN PLA_RecargaMinimaCentavos BIGINT UNSIGNED NULL,
    ADD COLUMN PLA_UsuarioAdicionalCentavos BIGINT UNSIGNED NULL;

CREATE TABLE IF NOT EXISTS creditos_clientes (
    CLI_ID INT NOT NULL,
    CRC_DisponivelCentavos BIGINT UNSIGNED NOT NULL DEFAULT 0,
    CRC_ReservadoCentavos BIGINT UNSIGNED NOT NULL DEFAULT 0,
    CRC_DataAtualizacao DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (CLI_ID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS creditos_recargas (
    REC_ID BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    CLI_ID INT NOT NULL,
    COB_ID INT NOT NULL,
    REC_ValorCentavos BIGINT UNSIGNED NOT NULL,
    REC_DisponivelCentavos BIGINT UNSIGNED NOT NULL,
    REC_ReservadoCentavos BIGINT UNSIGNED NOT NULL DEFAULT 0,
    REC_DataPagamento DATETIME NOT NULL,
    PRIMARY KEY (REC_ID),
    UNIQUE KEY uk_pre_pago_recarga_cobranca (COB_ID),
    KEY idx_pre_pago_recarga_fifo (CLI_ID, REC_DataPagamento, REC_ID),
    CONSTRAINT fk_pre_pago_recarga_carteira FOREIGN KEY (CLI_ID) REFERENCES creditos_clientes (CLI_ID),
    CONSTRAINT chk_pre_pago_recarga_saldo CHECK (REC_ValorCentavos > 0 AND REC_DisponivelCentavos + REC_ReservadoCentavos <= REC_ValorCentavos)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS creditos_movimentacoes (
    CRM_ID BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    CLI_ID INT NOT NULL,
    CRM_ChaveIdempotencia VARCHAR(191) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    CRM_Tipo ENUM('credito','reserva','debito','liberacao','reembolso','mensalidade','reversao') NOT NULL,
    CRM_ValorCentavos BIGINT UNSIGNED NOT NULL,
    CRM_DisponivelAntes BIGINT UNSIGNED NOT NULL,
    CRM_DisponivelDepois BIGINT UNSIGNED NOT NULL,
    CRM_ReservadoAntes BIGINT UNSIGNED NOT NULL,
    CRM_ReservadoDepois BIGINT UNSIGNED NOT NULL,
    CRM_Referencia VARCHAR(191) NOT NULL,
    CRM_Data DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (CRM_ID),
    UNIQUE KEY uk_pre_pago_movimento_idempotencia (CLI_ID, CRM_ChaveIdempotencia),
    KEY idx_pre_pago_movimento_extrato (CLI_ID, CRM_ID),
    CONSTRAINT fk_pre_pago_movimento_carteira FOREIGN KEY (CLI_ID) REFERENCES creditos_clientes (CLI_ID),
    CONSTRAINT chk_pre_pago_movimento_valor CHECK (CRM_ValorCentavos > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS creditos_movimentacoes_lotes (
    CRM_ID BIGINT UNSIGNED NOT NULL,
    REC_ID BIGINT UNSIGNED NOT NULL,
    CML_ValorCentavos BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (CRM_ID, REC_ID),
    CONSTRAINT fk_pre_pago_alocacao_movimento FOREIGN KEY (CRM_ID) REFERENCES creditos_movimentacoes (CRM_ID),
    CONSTRAINT fk_pre_pago_alocacao_recarga FOREIGN KEY (REC_ID) REFERENCES creditos_recargas (REC_ID),
    CONSTRAINT chk_pre_pago_alocacao_valor CHECK (CML_ValorCentavos > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
