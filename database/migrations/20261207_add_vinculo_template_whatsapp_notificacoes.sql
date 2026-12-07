-- NULL mantém o vínculo legado. String vazia representa desvinculação explícita.
ALTER TABLE notificacoes_configuracoes
    ADD COLUMN NOC_TemplateWhatsApp VARCHAR(512) NULL;
