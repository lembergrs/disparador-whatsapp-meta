-- Aplicar depois de 20261204_create_pre_pago_foundation.sql.
CREATE TABLE IF NOT EXISTS creditos_reservas (
    CRV_ID BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    CLI_ID INT NOT NULL,
    CRV_Referencia VARCHAR(191) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    CRV_ValorCentavos BIGINT UNSIGNED NOT NULL,
    CRV_PendenteCentavos BIGINT UNSIGNED NOT NULL,
    CRV_ConsumidoCentavos BIGINT UNSIGNED NOT NULL DEFAULT 0,
    CRV_LiberadoCentavos BIGINT UNSIGNED NOT NULL DEFAULT 0,
    CRV_Data DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (CRV_ID),
    UNIQUE KEY uk_pre_pago_reserva_operacao (CLI_ID, CRV_Referencia),
    CONSTRAINT fk_pre_pago_reserva_carteira FOREIGN KEY (CLI_ID) REFERENCES creditos_clientes (CLI_ID),
    CONSTRAINT chk_pre_pago_reserva_integridade CHECK (CRV_ValorCentavos > 0 AND CRV_ValorCentavos = CRV_PendenteCentavos + CRV_ConsumidoCentavos + CRV_LiberadoCentavos)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS creditos_reservas_lotes (
    CRV_ID BIGINT UNSIGNED NOT NULL,
    REC_ID BIGINT UNSIGNED NOT NULL,
    CRL_ValorCentavos BIGINT UNSIGNED NOT NULL,
    CRL_PendenteCentavos BIGINT UNSIGNED NOT NULL,
    CRL_ConsumidoCentavos BIGINT UNSIGNED NOT NULL DEFAULT 0,
    CRL_LiberadoCentavos BIGINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (CRV_ID, REC_ID),
    CONSTRAINT fk_pre_pago_reserva_lote_reserva FOREIGN KEY (CRV_ID) REFERENCES creditos_reservas (CRV_ID),
    CONSTRAINT fk_pre_pago_reserva_lote_recarga FOREIGN KEY (REC_ID) REFERENCES creditos_recargas (REC_ID),
    CONSTRAINT chk_pre_pago_reserva_lote_integridade CHECK (CRL_ValorCentavos > 0 AND CRL_ValorCentavos = CRL_PendenteCentavos + CRL_ConsumidoCentavos + CRL_LiberadoCentavos)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
