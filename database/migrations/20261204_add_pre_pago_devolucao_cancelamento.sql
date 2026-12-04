ALTER TABLE pre_pago_cancelamentos
    ADD COLUMN PPC_AprovadoEm DATETIME NULL,
    ADD COLUMN PPC_AprovadoPor INT NULL,
    ADD COLUMN PPC_DevolvidoEm DATETIME NULL,
    ADD COLUMN PPC_DevolvidoPor INT NULL,
    ADD COLUMN PPC_ReferenciaDevolucao VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NULL,
    ADD UNIQUE KEY uk_pre_pago_referencia_devolucao (PPC_ReferenciaDevolucao);
