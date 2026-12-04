-- Bancos existentes podem usar ENUM ou VARCHAR. Acrescenta somente valores ausentes.
SET @pre_pago_cobranca_colunas := (
    SELECT GROUP_CONCAT(
        CONCAT(
            'MODIFY COLUMN `', c.COLUMN_NAME, '` ',
            LEFT(c.COLUMN_TYPE, CHAR_LENGTH(c.COLUMN_TYPE) - 1),
            ',', QUOTE(opcao.valor), ')',
            ' CHARACTER SET ', c.CHARACTER_SET_NAME,
            ' COLLATE ', c.COLLATION_NAME,
            IF(c.IS_NULLABLE = 'YES', ' NULL', ' NOT NULL'),
            CASE
                WHEN c.COLUMN_DEFAULT IS NULL OR c.COLUMN_DEFAULT = 'NULL' THEN ''
                WHEN LEFT(c.COLUMN_DEFAULT, 1) = CHAR(39) THEN CONCAT(' DEFAULT ', c.COLUMN_DEFAULT)
                ELSE CONCAT(' DEFAULT ', QUOTE(c.COLUMN_DEFAULT))
            END,
            IF(c.COLUMN_COMMENT = '', '', CONCAT(' COMMENT ', QUOTE(c.COLUMN_COMMENT)))
        ) ORDER BY c.ORDINAL_POSITION SEPARATOR ', '
    )
    FROM information_schema.COLUMNS c
    JOIN (
        SELECT 'COB_Forma' AS campo, 'pix' AS valor
        UNION ALL SELECT 'COB_Tipo', 'pre_pago'
    ) opcao ON opcao.campo = c.COLUMN_NAME
    WHERE c.TABLE_SCHEMA = DATABASE()
      AND c.TABLE_NAME = 'cobrancas'
      AND c.DATA_TYPE = 'enum'
      AND LOCATE(QUOTE(opcao.valor), c.COLUMN_TYPE) = 0
);

SET @pre_pago_cobranca_sql := IF(
    @pre_pago_cobranca_colunas IS NULL,
    'DO 0',
    CONCAT('ALTER TABLE `cobrancas` ', @pre_pago_cobranca_colunas)
);
PREPARE pre_pago_cobranca_stmt FROM @pre_pago_cobranca_sql;
EXECUTE pre_pago_cobranca_stmt;
DEALLOCATE PREPARE pre_pago_cobranca_stmt;
