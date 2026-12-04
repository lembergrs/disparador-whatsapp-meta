CREATE TABLE IF NOT EXISTS pre_pago_abatimentos (
    COB_ID INT NOT NULL,
    CLI_ID INT NOT NULL,
    PPA_ValorAntesCentavos BIGINT UNSIGNED NOT NULL,
    PPA_CreditoCentavos BIGINT UNSIGNED NOT NULL,
    PPA_Data DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (COB_ID),
    KEY idx_pre_pago_abatimento_cliente (CLI_ID, COB_ID),
    CONSTRAINT chk_pre_pago_abatimento_valor CHECK (PPA_CreditoCentavos <= PPA_ValorAntesCentavos)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
