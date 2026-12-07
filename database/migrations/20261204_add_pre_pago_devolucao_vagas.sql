ALTER TABLE pre_pago_vagas
    ADD COLUMN PPV_DevolucaoAprovadaEm DATETIME NULL,
    ADD COLUMN PPV_DevolucaoAprovadaPor INT NULL,
    ADD COLUMN PPV_DevolucaoConfirmadaPor INT NULL,
    ADD COLUMN PPV_ReferenciaDevolucao VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NULL,
    ADD UNIQUE KEY uk_pre_pago_vaga_referencia_devolucao (PPV_ReferenciaDevolucao);
