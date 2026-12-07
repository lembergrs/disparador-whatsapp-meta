CREATE TABLE IF NOT EXISTS pre_pago_operacoes (
    PPO_ID BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    CLI_ID INT NOT NULL,
    PPO_Referencia VARCHAR(191) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PPO_CustoUnitarioCentavos BIGINT UNSIGNED NOT NULL,
    PPO_Quantidade INT UNSIGNED NOT NULL,
    PPO_Tentativas INT UNSIGNED NOT NULL DEFAULT 0,
    PPO_Status ENUM('aberta', 'encerrada') NOT NULL DEFAULT 'aberta',
    PRIMARY KEY (PPO_ID),
    UNIQUE KEY uk_pre_pago_operacao (CLI_ID, PPO_Referencia),
    CONSTRAINT chk_pre_pago_operacao CHECK (PPO_CustoUnitarioCentavos > 0 AND PPO_Tentativas <= PPO_Quantidade)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS pre_pago_tentativas (
    PPT_ID BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    CLI_ID INT NOT NULL,
    PPO_ID BIGINT UNSIGNED NOT NULL,
    PPT_Referencia VARCHAR(191) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PPT_Status ENUM('em_transito', 'aceita', 'recusada', 'incerta') NOT NULL DEFAULT 'em_transito',
    PPT_MessageId VARCHAR(255) NULL,
    PPT_DataInicio DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PPT_DataResultado DATETIME NULL,
    PRIMARY KEY (PPT_ID),
    UNIQUE KEY uk_pre_pago_tentativa (CLI_ID, PPT_Referencia),
    KEY idx_pre_pago_tentativa_operacao (PPO_ID, PPT_Status),
    CONSTRAINT fk_pre_pago_tentativa_operacao FOREIGN KEY (PPO_ID) REFERENCES pre_pago_operacoes (PPO_ID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
