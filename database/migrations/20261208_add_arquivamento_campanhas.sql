ALTER TABLE campanhas
    ADD COLUMN CAM_ArquivadaEm DATETIME NULL,
    ADD INDEX idx_campanhas_cliente_arquivo (CLI_ID, CAM_ArquivadaEm);
