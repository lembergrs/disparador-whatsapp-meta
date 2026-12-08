ALTER TABLE campanhas
    ADD COLUMN CAM_Grupo VARCHAR(80) NULL,
    ADD INDEX idx_campanhas_cliente_grupo (CLI_ID, CAM_Grupo);
