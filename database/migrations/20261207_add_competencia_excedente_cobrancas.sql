ALTER TABLE cobrancas
    ADD COLUMN COB_CompetenciaExcedente CHAR(6) NULL,
    ADD UNIQUE KEY uk_cobranca_excedente_cliente_competencia (CLI_ID, COB_CompetenciaExcedente);
