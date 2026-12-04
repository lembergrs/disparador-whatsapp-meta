ALTER TABLE pre_pago_pagamentos
    ADD COLUMN PPP_QuantidadeVagas SMALLINT UNSIGNED NOT NULL DEFAULT 1 AFTER PPP_VagaCentavos;

ALTER TABLE pre_pago_vagas
    ADD COLUMN PPV_Ordem SMALLINT UNSIGNED NOT NULL DEFAULT 1 AFTER COB_ID,
    DROP INDEX uk_pre_pago_vaga_cobranca,
    ADD UNIQUE KEY uk_pre_pago_vaga_cobranca_ordem (COB_ID, PPV_Ordem);
