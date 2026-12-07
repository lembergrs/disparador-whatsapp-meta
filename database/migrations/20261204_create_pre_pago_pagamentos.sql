CREATE TABLE IF NOT EXISTS pre_pago_pagamentos (
    COB_ID INT NOT NULL,
    CLI_ID INT NOT NULL,
    PLA_ID INT NOT NULL,
    PPP_Chave VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PPP_AtivacaoCentavos BIGINT UNSIGNED NOT NULL DEFAULT 0,
    PPP_RecargaCentavos BIGINT UNSIGNED NOT NULL DEFAULT 0,
    PPP_VagaCentavos BIGINT UNSIGNED NOT NULL DEFAULT 0,
    PPP_Discriminacao VARCHAR(500) NOT NULL,
    PRIMARY KEY (COB_ID),
    UNIQUE KEY uk_pre_pago_pagamento_chave (CLI_ID, PPP_Chave),
    CONSTRAINT chk_pre_pago_pagamento_composicao CHECK (
        PPP_AtivacaoCentavos + PPP_RecargaCentavos + PPP_VagaCentavos > 0
        AND (PPP_VagaCentavos = 0 OR (PPP_AtivacaoCentavos = 0 AND PPP_RecargaCentavos = 0))
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS pre_pago_vagas (
    PPV_ID BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    CLI_ID INT NOT NULL,
    COB_ID INT NOT NULL,
    PPV_PagoEm DATETIME NOT NULL,
    PPV_PrimeiraOcupacaoEm DATETIME NULL,
    PPV_ReembolsadoEm DATETIME NULL,
    PRIMARY KEY (PPV_ID),
    UNIQUE KEY uk_pre_pago_vaga_cobranca (COB_ID),
    KEY idx_pre_pago_vaga_cliente (CLI_ID, PPV_ID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
