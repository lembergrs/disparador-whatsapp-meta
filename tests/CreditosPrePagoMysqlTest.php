<?php
// Executar somente em banco descartavel, vazio, com prefixo test_pre_pago_.
require_once __DIR__ . '/../app/Services/CreditosPrePagoService.php';

use Services\CreditosPrePagoService;

$dsn = getenv('PRE_PAGO_TEST_DSN');
if (!$dsn) {
    fwrite(STDERR, "Informe PRE_PAGO_TEST_DSN para um banco descartavel.\n");
    exit(2);
}
$db = new PDO($dsn, getenv('PRE_PAGO_TEST_USER') ?: '', getenv('PRE_PAGO_TEST_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$nome = $db->query('SELECT DATABASE()')->fetchColumn();
if (!is_string($nome) || strpos($nome, 'test_pre_pago_') !== 0 || $db->query('SHOW TABLES')->fetchColumn() !== false) {
    throw new RuntimeException('Banco de teste deve estar vazio e ter prefixo test_pre_pago_.');
}
function conferir($esperado, $real): void {
    if ($esperado !== $real) {
        throw new RuntimeException('Esperado: ' . var_export($esperado, true) . '; obtido: ' . var_export($real, true));
    }
}
function rejeitar(callable $acao): void {
    try { $acao(); } catch (DomainException $e) { return; }
    throw new RuntimeException('Operacao invalida foi aceita.');
}
$db->exec('CREATE TABLE planos (PLA_ID INT PRIMARY KEY) ENGINE=InnoDB');
foreach (['20261204_create_pre_pago_foundation.sql', '20261204_create_pre_pago_reservas.sql'] as $arquivo) {
    $sql = file_get_contents(__DIR__ . '/../database/migrations/' . $arquivo);
    foreach (explode(';', $sql) as $instrucao) {
        if (trim($instrucao) !== '') { $db->exec($instrucao); }
    }
}
$s = new CreditosPrePagoService($db);
conferir(['disponivel'=>0,'reservado'=>0], $s->saldo(1));
conferir(true, $s->creditarPagamentoConfirmado(1, 101, 4000, '2026-12-01 10:00:00')['creditado']);
conferir(false, $s->creditarPagamentoConfirmado(1, 101, 4000, '2026-12-01 10:00:00')['creditado']);
rejeitar(function () use ($s) { $s->creditarPagamentoConfirmado(1, 101, 4001, '2026-12-01 10:00:00'); });
$s->creditarPagamentoConfirmado(1, 102, 6000, '2026-12-02 10:00:00');
$s->creditarPagamentoConfirmado(2, 103, 1000, '2026-12-02 10:00:00');
conferir(true, $s->reservar(1, 'campanha:1', 6000)['aplicado']);
conferir(false, $s->reservar(1, 'campanha:1', 6000)['aplicado']);
rejeitar(function () use ($s) { $s->reservar(1, 'campanha:1', 6001); });
rejeitar(function () use ($s) { $s->reservar(1, 'campanha:2', 4001); });
conferir(['disponivel'=>4000,'reservado'=>6000], $s->saldo(1));
conferir(true, $s->debitarReserva(1, 'campanha:1', 'tentativa:1', 4500)['aplicado']);
conferir(false, $s->debitarReserva(1, 'campanha:1', 'tentativa:1', 4500)['aplicado']);
rejeitar(function () use ($s) { $s->debitarReserva(1, 'campanha:1', 'tentativa:2', 1501); });
rejeitar(function () use ($s) { $s->debitarReserva(2, 'campanha:1', 'tentativa:3', 1); });
conferir(true, $s->liberarReserva(1, 'campanha:1', 'cancelamento:1', 1500)['aplicado']);
conferir(false, $s->liberarReserva(1, 'campanha:1', 'cancelamento:1', 1500)['aplicado']);
conferir(['disponivel'=>5500,'reservado'=>0], $s->saldo(1));
conferir(['disponivel'=>1000,'reservado'=>0], $s->saldo(2));
$lotes = $db->query('SELECT REC_DisponivelCentavos, REC_ReservadoCentavos FROM creditos_recargas WHERE CLI_ID=1 ORDER BY REC_ID')->fetchAll(PDO::FETCH_NUM);
conferir([[0,0],[5500,0]], array_map(function ($linha) { return array_map('intval', $linha); }, $lotes));
conferir(6, (int) $db->query('SELECT COUNT(*) FROM creditos_movimentacoes')->fetchColumn());
$db->beginTransaction();
conferir(true, $s->creditarPagamentoConfirmado(1, 104, 2500, '2026-12-02 10:00:00')['creditado']);
conferir(false, $s->creditarPagamentoConfirmado(1, 104, 2500, '2026-12-02 10:00:00')['creditado']);
conferir(true, $db->inTransaction());
conferir(['disponivel'=>8000,'reservado'=>0], $s->saldo(1));
$db->rollBack();
conferir(['disponivel'=>5500,'reservado'=>0], $s->saldo(1));
conferir(6, (int) $db->query('SELECT COUNT(*) FROM creditos_movimentacoes')->fetchColumn());
echo "OK: carteira, FIFO, isolamento e idempotencia.\n";

spl_autoload_register(static function (string $classe): void {
    $arquivo = __DIR__ . '/../app/' . str_replace('\\', '/', $classe) . '.php';
    if (is_file($arquivo)) {
        require_once $arquivo;
    }
});
$reservasIndicacao = new Models\IndicacaoCreditoReserva($db);
$chaveIndicacao = hash('sha256', 'indicacao_reserva:cobranca:98');
$consultarLockIndicacao = $db->prepare('SELECT IS_USED_LOCK(?)');
conferir(true, $reservasIndicacao->adquirirLockReferencia('cobranca', '98', 0));
$consultarLockIndicacao->execute([$chaveIndicacao]);
conferir((int) $db->query('SELECT CONNECTION_ID()')->fetchColumn(), (int) $consultarLockIndicacao->fetchColumn());
$reservasIndicacao->liberarLockReferencia('cobranca', '98');
$consultarLockIndicacao->execute([$chaveIndicacao]);
conferir(null, $consultarLockIndicacao->fetchColumn());
$instancia = new ReflectionProperty(Core\Database::class, 'instance');
$instancia->setValue(null, $db);
$db->exec("ALTER TABLE planos ADD PLA_Nome VARCHAR(60), ADD PLA_Ativo CHAR(1), ADD PLA_Publico CHAR(1), ADD PLA_LimiteNumeros INT, ADD PLA_LimiteUsuarios INT");
$db->exec("INSERT INTO planos VALUES (10, 'pre_pago', 5000, 3, 1000, 2500, 'Pré-pago', 'S', 'S', 1, 2)");
$db->exec("CREATE TABLE clientes (
    CLI_ID INT PRIMARY KEY, CLI_Plano_DR INT NULL, CLI_StatusPagamento VARCHAR(20),
    CLI_StatusCadastro VARCHAR(20), CLI_Ativo CHAR(1), CLI_DataLiberacao DATETIME,
    CLI_ProviderCustomerId VARCHAR(50), CLI_Nome VARCHAR(100), CLI_Email VARCHAR(100)
) ENGINE=InnoDB");
$db->exec("INSERT INTO clientes (CLI_ID, CLI_StatusPagamento, CLI_StatusCadastro, CLI_Ativo, CLI_ProviderCustomerId)
    VALUES (3, 'pendente', 'ativo', 'S', 'cus_teste')");
$db->exec("CREATE TABLE cobrancas (
    COB_ID INT AUTO_INCREMENT PRIMARY KEY, CLI_ID INT, PLA_ID INT, ASS_ID INT NULL, COB_Valor DECIMAL(12,2),
    COB_Status VARCHAR(20), COB_Tipo ENUM('mensalidade','excedente','ajuste') NOT NULL DEFAULT 'mensalidade',
    COB_Forma ENUM('bolepix','pix_automatico') NOT NULL DEFAULT 'bolepix', COB_DataVencimento DATE, COB_DataVencimentoEfetivo DATE,
    COB_DataPagamento DATETIME, COB_Origem VARCHAR(30), COB_Provider VARCHAR(15),
    COB_ProviderCustomerId VARCHAR(100), COB_ProviderPaymentId VARCHAR(100), COB_ProviderStatus VARCHAR(100),
    COB_ProviderPayload TEXT, COB_LinkPagamento VARCHAR(255), COB_PixCopiaCola TEXT, COB_QrCode TEXT
) ENGINE=InnoDB");
$sqlEnums = file_get_contents(__DIR__ . '/../database/migrations/20261204_add_pre_pago_cobranca_enums.sql');
for ($vez = 0; $vez < 2; $vez++) {
    foreach (explode(';', $sqlEnums) as $sql) {
        if (trim($sql) !== '') {
            $db->exec($sql);
        }
    }
}
$formaCobranca = $db->query("SHOW COLUMNS FROM cobrancas LIKE 'COB_Forma'")->fetch(PDO::FETCH_ASSOC);
$tipoCobranca = $db->query("SHOW COLUMNS FROM cobrancas LIKE 'COB_Tipo'")->fetch(PDO::FETCH_ASSOC);
conferir("enum('bolepix','pix_automatico','pix')", $formaCobranca['Type']);
conferir('bolepix', $formaCobranca['Default']);
conferir("enum('mensalidade','excedente','ajuste','pre_pago')", $tipoCobranca['Type']);
conferir('mensalidade', $tipoCobranca['Default']);
$db->exec("CREATE TABLE cobranca_eventos (
    CEV_ID BIGINT AUTO_INCREMENT PRIMARY KEY, COB_ID INT, CEV_Provider VARCHAR(15), CEV_ProviderEventId VARCHAR(100),
    CEV_Evento VARCHAR(100), CEV_Status VARCHAR(100), CEV_Payload TEXT,
    UNIQUE KEY evento_unico (CEV_Provider, CEV_ProviderEventId)
) ENGINE=InnoDB");
foreach (explode(';', file_get_contents(__DIR__ . '/../database/migrations/20261204_create_pre_pago_pagamentos.sql')) as $sql) {
    if (trim($sql) !== '') {
        $db->exec($sql);
    }
}
$db->exec(file_get_contents(__DIR__ . '/../database/migrations/20261204_add_pre_pago_devolucao_vagas.sql'));
$db->exec("INSERT INTO pre_pago_pagamentos
    (COB_ID, CLI_ID, PLA_ID, PPP_Chave, PPP_VagaCentavos, PPP_Discriminacao)
    VALUES (990, 99, 10, 'vaga-legado', 2500, 'Vaga legada')");
$db->exec("INSERT INTO pre_pago_vagas (COB_ID, CLI_ID, PPV_PagoEm) VALUES (990, 99, NOW())");
foreach (explode(';', file_get_contents(__DIR__ . '/../database/migrations/20261204_update_pre_pago_quantidade_vagas.sql')) as $sql) {
    if (trim($sql) !== '') {
        $db->exec($sql);
    }
}
conferir(1, (int) $db->query('SELECT PPP_QuantidadeVagas FROM pre_pago_pagamentos WHERE COB_ID=990')->fetchColumn());
conferir(1, (int) $db->query('SELECT PPV_Ordem FROM pre_pago_vagas WHERE COB_ID=990')->fetchColumn());
$gateway = new class extends Services\AsaasService {
    public array $pagamentos = [];
    public array $payloads = [];
    public bool $perderResposta = false;

    public function __construct() {}

    public function request($method, $endpoint, $payload = null)
    {
        $id = 'pay_' . (count($this->pagamentos) + 1);
        $this->payloads[$id] = $payload;
        $this->pagamentos[$id] = $payload + ['id' => $id, 'status' => 'PENDING'];
        if ($this->perderResposta) {
            $this->perderResposta = false;
            return ['sucesso' => false, 'http_code' => 0];
        }
        return ['sucesso' => true, 'response' => $this->pagamentos[$id]];
    }

    public function buscarCobrancaPorReferenciaExterna($externalReference)
    {
        return ['sucesso' => true, 'response' => ['data' => array_values(array_filter(
            $this->pagamentos,
            static fn (array $payment): bool => $payment['externalReference'] === $externalReference
        ))]];
    }

    public function consultarCobranca($providerPaymentId)
    {
        return ['sucesso' => true, 'response' => $this->pagamentos[$providerPaymentId]];
    }

    public function buscarPixQrCode($providerPaymentId)
    {
        return ['sucesso' => true, 'response' => ['payload' => 'pix-teste']];
    }
};
$assinaturas = new class {
    public function buscarAtualPorCliente($clienteId) { return null; }
};
$metas = new class {
    public function validarLimiteNumerosPlano($clienteId, $limite) { return ['permitido' => true]; }
};
$workflow = new Services\FinanceiroWorkflowService(
    assinaturas: $assinaturas,
    asaas: $gateway,
    metas: $metas
);
$plano = (new Models\Plano())->buscar(10);
conferir(false, (new Models\Plano())->buscarPublico(10));
conferir(5000, Services\ComposicaoPagamentoPrePago::ativacao($plano)['total_centavos']);
rejeitar(fn () => Services\ComposicaoPagamentoPrePago::ativacao($plano, 999));

$ativacao = $workflow->criarCobrancaPrePago(3, 10, 'ativacao', 'ativacao-3', 1251);
conferir(true, $ativacao['sucesso']);
conferir('PIX', $gateway->payloads['pay_1']['billingType']);
conferir('pre_pago', (new Models\Cobranca())->buscar($ativacao['cobranca_id'])['COB_Tipo']);
conferir(62.51, $gateway->payloads['pay_1']['value']);
conferir($ativacao['cobranca_id'], $workflow->criarCobrancaPrePago(3, 10, 'ativacao', 'ativacao-3', 1251)['cobranca_id']);
conferir(1, count($gateway->payloads));
rejeitar(fn () => $workflow->criarCobrancaPrePago(3, 10, 'ativacao', 'outra-chave', 1251));
rejeitar(fn () => $workflow->criarCobrancaPrePago(3, 10, 'ativacao', 'ativacao-3', 1500));

$confirmar = static function (string $id, string $evento, array $campos = []) use ($gateway, $workflow): array {
    return $workflow->processarPagamentoWebhook([
        'id' => $id . '_' . $evento,
        'event' => $evento,
        'payment' => $campos + $gateway->pagamentos[$id],
    ]);
};
rejeitar(fn () => $confirmar('pay_1', 'PAYMENT_RECEIVED', ['status' => 'RECEIVED', 'value' => 62.52]));
rejeitar(fn () => $confirmar('pay_1', 'PAYMENT_RECEIVED', ['status' => 'RECEIVED', 'customer' => 'outro']));
conferir(['disponivel'=>0, 'reservado'=>0], $s->saldo(3));
conferir('pago', $confirmar('pay_1', 'PAYMENT_RECEIVED', ['status' => 'RECEIVED'])['status']);
conferir(true, $confirmar('pay_1', 'PAYMENT_RECEIVED', ['status' => 'RECEIVED'])['ignorado']);
conferir(true, $confirmar('pay_1', 'PAYMENT_CONFIRMED', ['status' => 'CONFIRMED'])['ignorado']);
conferir(['disponivel'=>1251, 'reservado'=>0], $s->saldo(3));
conferir('pago', (new Models\Cliente())->buscar(3)['CLI_StatusPagamento']);

$recarga = $workflow->criarCobrancaPrePago(3, 10, 'recarga', 'recarga-3', 1100);
conferir(true, $recarga['sucesso']);
conferir(false, (new Models\Cobranca())->buscarPendentePorCliente(3));
conferir('vencido', $confirmar('pay_2', 'PAYMENT_OVERDUE', ['status' => 'OVERDUE'])['status']);
conferir('pago', (new Models\Cliente())->buscar(3)['CLI_StatusPagamento']);
conferir('pago', $confirmar('pay_2', 'PAYMENT_RECEIVED', ['status' => 'RECEIVED'])['status']);
conferir(['disponivel'=>2351, 'reservado'=>0], $s->saldo(3));

$vaga = $workflow->criarCobrancaPrePago(3, 10, 'vaga', 'vaga-3');
conferir(true, $vaga['sucesso']);
conferir('pago', $confirmar('pay_3', 'PAYMENT_RECEIVED', ['status' => 'RECEIVED'])['status']);
conferir(1, (int) $db->query('SELECT COUNT(*) FROM pre_pago_vagas WHERE CLI_ID = 3 AND PPV_PrimeiraOcupacaoEm IS NULL')->fetchColumn());
conferir(['disponivel'=>2351, 'reservado'=>0], $s->saldo(3));
echo "OK: Pix pré-pago, composição, titularidade, cobrança vencida, ativação, recarga e vaga.\n";

$db->exec("CREATE TABLE usuarios (
    USU_ID INT AUTO_INCREMENT PRIMARY KEY, CLI_ID INT, USU_Nome VARCHAR(80), USU_Email VARCHAR(80),
    USU_Senha VARCHAR(255), USU_Nivel VARCHAR(30), USU_Ativo CHAR(1)
) ENGINE=InnoDB");
$usuarios = new Models\Usuario();
$limites = new Services\LimiteUsuariosPlanoService();
conferir(3, $limites->limite(3));
$criarUsuario = fn (int $n) => $limites->ocupar(3, $usuarios,
    fn () => $usuarios->criarClienteUsuario(3, 'Teste ' . $n, "usuario{$n}@example.test", 'senha-de-teste'));
$criarUsuario(1);
$criarUsuario(2);
conferir(null, $db->query('SELECT PPV_PrimeiraOcupacaoEm FROM pre_pago_vagas WHERE CLI_ID = 3')->fetchColumn());
$criarUsuario(3);
$dataOcupacao = $db->query('SELECT PPV_PrimeiraOcupacaoEm FROM pre_pago_vagas WHERE CLI_ID = 3')->fetchColumn();
conferir(true, is_string($dataOcupacao) && $dataOcupacao !== '');
rejeitar(fn () => $criarUsuario(4));
$usuarios->atualizarStatus(3, 3, 'N');
$limites->reativar(3, 3, $usuarios);
$limites->reativar(3, 3, $usuarios);
conferir(3, $usuarios->contarAtivosPorCliente(3));
conferir($dataOcupacao, $db->query('SELECT PPV_PrimeiraOcupacaoEm FROM pre_pago_vagas WHERE CLI_ID = 3')->fetchColumn());

$workflow->criarCobrancaPrePago(3, 10, 'vaga', 'segunda-vaga-3');
$confirmar('pay_4', 'PAYMENT_RECEIVED', ['status' => 'RECEIVED']);
$usuarios->criarClienteUsuario(3, 'Reativação', 'reativacao@example.test', 'senha-de-teste');
$usuarios->atualizarStatus(4, 3, 'N');
$limites->reativar(3, 4, $usuarios);
conferir(4, $usuarios->contarAtivosPorCliente(3));
conferir(2, (int) $db->query('SELECT COUNT(*) FROM pre_pago_vagas WHERE CLI_ID = 3 AND PPV_PrimeiraOcupacaoEm IS NOT NULL')->fetchColumn());
echo "OK: limite de usuários, primeira ocupação e reativação em vaga adicional.\n";

foreach (explode(';', file_get_contents(__DIR__ . '/../database/migrations/20261204_create_pre_pago_tentativas.sql')) as $sql) {
    if (trim($sql) !== '') {
        $db->exec($sql);
    }
}
$envios = new Services\EnvioPrePagoService();
$envios->reservar(3, 'campanha:10', 100);
conferir(['disponivel'=>2051, 'reservado'=>300], $s->saldo(3));
$envios->reservar(3, 'campanha:10', 100);
rejeitar(fn () => $envios->reservar(3, 'campanha:10', 99));
rejeitar(fn () => $envios->reservar(3, 'campanha:11', 686));
$db->exec('UPDATE planos SET PLA_DisparoCentavos = 5 WHERE PLA_ID = 10');
conferir(true, $envios->iniciarTentativa(3, 'campanha:10', 'fila:177')['nova']);
conferir(false, $envios->iniciarTentativa(3, 'campanha:10', 'fila:177')['nova']);
conferir('em_transito', $envios->iniciarTentativa(3, 'campanha:10', 'fila:177')['status']);
conferir(['disponivel'=>2051, 'reservado'=>297], $s->saldo(3));
$envios->registrarResultado(3, 'fila:177', 'recusada');
conferir('recusada', $envios->iniciarTentativa(3, 'campanha:10', 'fila:177')['status']);

$envios->iniciarTentativa(3, 'campanha:10', 'fila:178');
$envios->registrarResultado(3, 'fila:178', 'incerta');
rejeitar(fn () => $envios->encerrar(3, 'campanha:10'));
$envios->registrarResultado(3, 'fila:178', 'aceita', 'wamid.teste');
conferir('wamid.teste', $envios->iniciarTentativa(3, 'campanha:10', 'fila:178')['message_id']);
$envios->encerrar(3, 'campanha:10');
$envios->encerrar(3, 'campanha:10');
rejeitar(fn () => $envios->iniciarTentativa(3, 'campanha:10', 'fila:179'));
conferir(['disponivel'=>2345, 'reservado'=>0], $s->saldo(3));
echo "OK: reserva integral, preço congelado, tentativa única, falha cobrada e liberação do saldo não utilizado.\n";

$gateway->perderResposta = true;
$pendente = $workflow->criarCobrancaPrePago(3, 10, 'recarga', 'pix-resposta-perdida', 1800);
conferir(false, $pendente['sucesso']);
conferir(5, count($gateway->payloads));
$recuperada = $workflow->criarCobrancaPrePago(3, 10, 'recarga', 'pix-resposta-perdida', 1800);
conferir(true, $recuperada['sucesso']);
conferir($pendente['cobranca_id'], $recuperada['cobranca_id']);
conferir(5, count($gateway->payloads));
conferir('pay_5', (new Models\Cobranca())->buscar($recuperada['cobranca_id'])['COB_ProviderPaymentId']);

rejeitar(fn () => $workflow->cancelarContrato(3));
rejeitar(fn () => $workflow->contratarPlano(3, 11, 'mensal'));
conferir('pago', (new Models\Cliente())->buscar(3)['CLI_StatusPagamento']);
for ($i = 0; $i < 26; $i++) {
    $s->creditarPagamentoConfirmado(3, 200 + $i, 100, '2026-12-04 11:00:00');
}
$primeiraPagina = $s->extrato(3);
conferir(25, count($primeiraPagina['movimentos']));
conferir((int) end($primeiraPagina['movimentos'])['CRM_ID'], $primeiraPagina['proximo']);
$segundaPagina = $s->extrato(3, $primeiraPagina['proximo']);
conferir(true, (int) $segundaPagina['movimentos'][0]['CRM_ID'] < $primeiraPagina['proximo']);
conferir(null, $s->extrato(2)['proximo']);
conferir(1, count($s->extrato(2)['movimentos']));
echo "OK: extrato paginado, isolamento por cliente e proteção contra migração legada.\n";

$central = new Services\EnvioCentralPrePagoService();
$saldoCentral = $s->saldo(3)['disponivel'];
$chamadasCentral = 0;
$responder = static function (int $status, $corpo) use (&$chamadasCentral): array {
    ++$chamadasCentral;
    return ['corpo' => $corpo, 'http_code' => $status];
};
$central->executar(3, fn () => $responder(200, '{"messages":[{"id":"wamid.central"}]}'));
$central->executar(3, fn () => $responder(400, '{"error":{"message":"Recusa de teste"}}'));
$central->executar(3, fn () => $responder(0, false));
conferir(3, $chamadasCentral);
conferir(['disponivel'=>$saldoCentral - 15, 'reservado'=>0], $s->saldo(3));
conferir(['aceita', 'recusada', 'incerta'], $db->query("SELECT PPT_Status FROM pre_pago_tentativas
    WHERE PPT_Referencia LIKE 'central:%' ORDER BY PPT_ID")->fetchAll(PDO::FETCH_COLUMN));
$central->executar(2, fn () => $responder(200, '{"messages":[{"id":"wamid.recorrente"}]}'));
conferir(['disponivel'=>1000, 'reservado'=>0], $s->saldo(2));
$db->exec("UPDATE planos SET PLA_DisparoCentavos = 1000000 WHERE PLA_ID = 10");
rejeitar(fn () => $central->executar(3, fn () => $responder(200, '{}')));
conferir(4, $chamadasCentral);
echo "OK: envio na Central de Conversas, recusa, resposta incerta e bloqueio por saldo.\n";

$db->exec("UPDATE planos SET PLA_DisparoCentavos = 5 WHERE PLA_ID = 10");
$saldoManual = $s->saldo(3)['disponivel'];
$aceite = $central->executar(3, fn () => $responder(200, '{"messages":[{"id":"wamid.manual"}]}'), 'disparo-manual:10');
$replay = $central->executar(3, fn () => throw new LogicException('O envio já foi aceito.'), 'disparo-manual:10');
conferir(true, $aceite['pre_pago']);
conferir('wamid.manual', json_decode($replay['corpo'], true)['messages'][0]['id']);
$central->executar(3, fn () => $responder(400, '{"error":{"message":"Recusa de teste"}}'), 'disparo-manual:11');
rejeitar(fn () => $central->executar(3, fn () => throw new LogicException('O envio já foi recusado.'), 'disparo-manual:11'));
$central->executar(3, fn () => $responder(0, false), 'disparo-manual:12');
rejeitar(fn () => $central->executar(3, fn () => throw new LogicException('O envio é incerto.'), 'disparo-manual:12'));
conferir(['disponivel'=>$saldoManual - 15, 'reservado'=>0], $s->saldo(3));
echo "OK: retomada de disparo manual sem reenviar ou duplicar o débito.\n";

$db->exec("CREATE TABLE campanhas (CAM_ID INT PRIMARY KEY, CLI_ID INT, CAM_Status VARCHAR(20),
    CAM_DataAgendamento DATETIME) ENGINE=InnoDB");
$db->exec("INSERT INTO campanhas VALUES (900, 3, 'processando', NOW())");
$saldoCampanha = $s->saldo(3)['disponivel'];
$db->beginTransaction();
$envios->reservar(3, 'campanha:900', 10);
$db->rollBack();
conferir(['disponivel'=>$saldoCampanha, 'reservado'=>0], $s->saldo(3));
$envios->reservar(3, 'campanha:900', 10);
conferir(['disponivel'=>$saldoCampanha - 50, 'reservado'=>50], $s->saldo(3));
$validarCampanha = static function () use ($db): void {
    if ($db->query('SELECT CAM_Status FROM campanhas WHERE CAM_ID=900 FOR UPDATE')->fetchColumn() !== 'processando') {
        throw new DomainException('Campanha fora de execução.');
    }
};
$central->executar(3, fn () => $responder(200, '{"messages":[{"id":"wamid.campanha"}]}'),
    'fila-campanha:901', 'campanha:900', $validarCampanha);
$central->executar(3, fn () => throw new LogicException('Item já aceito.'), 'fila-campanha:901', 'campanha:900', $validarCampanha);
$db->exec("UPDATE campanhas SET CAM_Status = 'cancelada' WHERE CAM_ID = 900");
rejeitar(fn () => $central->executar(3, fn () => throw new LogicException('Campanha cancelada.'),
    'fila-campanha:902', 'campanha:900', $validarCampanha));
$envios->encerrarCampanhasTerminadas();
$envios->encerrarCampanhasTerminadas();
conferir(['disponivel'=>$saldoCampanha - 5, 'reservado'=>0], $s->saldo(3));
echo "OK: reserva integral, débito por item, cancelamento e liberação idempotente de campanha.\n";

$db->exec(file_get_contents(__DIR__ . '/../database/migrations/20261204_create_pre_pago_cancelamentos.sql'));
$db->exec("INSERT INTO campanhas VALUES (910, 3, 'agendada', NOW())");
$envios->reservar(3, 'campanha:910', 10);
$cancelamentos = new Services\CancelamentoPrePagoService();
$cancelamentos->solicitar(3, 'Solicitação de teste');
conferir('Solicitação de teste', $cancelamentos->solicitar(3, 'Repetição')['PPC_Motivo']);
conferir('suspenso', (new Models\Cliente())->buscar(3)['CLI_StatusCadastro']);
conferir('cancelada', $db->query('SELECT CAM_Status FROM campanhas WHERE CAM_ID=910')->fetchColumn());
rejeitar(fn () => $envios->iniciarTentativa(3, 'campanha:910', 'fila-campanha:911'));
rejeitar(fn () => $cancelamentos->apurar(3));
$confirmar('pay_5', 'PAYMENT_RECEIVED', ['status' => 'RECEIVED']);
conferir('suspenso', (new Models\Cliente())->buscar(3)['CLI_StatusCadastro']);
rejeitar(fn () => $cancelamentos->apurar(3));
$envios->registrarResultado(3, (string) $db->query("SELECT PPT_Referencia FROM pre_pago_tentativas
    WHERE CLI_ID=3 AND PPT_Status='incerta' AND PPT_Referencia LIKE 'central:%'")->fetchColumn(), 'recusada');
$envios->registrarResultado(3, 'disparo-manual:12', 'recusada');
$apurado = $cancelamentos->apurar(3);
conferir($s->saldo(3)['disponivel'], (int) $apurado['PPC_SaldoApuradoCentavos']);
conferir(0, $s->saldo(3)['reservado']);
conferir($apurado, $cancelamentos->apurar(3));
echo "OK: suspensão, conciliação de Pix e tentativas, e apuração idempotente do saldo de cancelamento.\n";

$db->exec(file_get_contents(__DIR__ . '/../database/migrations/20261204_create_pre_pago_abatimentos.sql'));
$financeiro = new Models\FinanceiroTransacao();
$financeiro->executar(function () use ($s) {
    conferir(['credito_centavos'=>700,'a_pagar_centavos'=>0], $s->abaterMensalidade(2, 8001, 700));
    conferir(['credito_centavos'=>700,'a_pagar_centavos'=>0], $s->abaterMensalidade(2, 8001, 700));
});
$db->beginTransaction();
conferir(['credito_centavos'=>300,'a_pagar_centavos'=>200], $s->abaterMensalidade(2, 8002, 500));
$db->rollBack();
conferir(['disponivel'=>300,'reservado'=>0], $s->saldo(2));
$financeiro->executar(function () use ($s) {
    conferir(['credito_centavos'=>300,'a_pagar_centavos'=>200], $s->abaterMensalidade(2, 8002, 500));
    rejeitar(fn () => $s->abaterMensalidade(2, 8002, 501));
    conferir(['credito_centavos'=>0,'a_pagar_centavos'=>500], $s->abaterMensalidade(2, 8003, 500));
});
conferir(['disponivel'=>0,'reservado'=>0], $s->saldo(2));
conferir(2, (int) $db->query("SELECT COUNT(*) FROM creditos_movimentacoes WHERE CLI_ID=2 AND CRM_Tipo='mensalidade'")->fetchColumn());
echo "OK: abatimento pós-desconto, esgotamento, idempotência e rollback.\n";

rejeitar(fn () => $s->validarEstruturaMigracao());
foreach (explode(';', file_get_contents(__DIR__ . '/../database/migrations/20261204_add_pre_pago_migracao_cobranca.sql')) as $sql) {
    if (trim($sql) !== '') {
        $db->exec($sql);
    }
}
$s->validarEstruturaMigracao();
$db->exec('ALTER TABLE planos ADD PLA_Valor DECIMAL(10,2) NOT NULL DEFAULT 0');
$db->exec("INSERT INTO planos (PLA_ID, PLA_Nome, PLA_Ativo, PLA_Publico, PLA_LimiteNumeros, PLA_Valor)
    VALUES (11, 'Básico', 'S', 'S', 1, 30)");
$db->exec("INSERT INTO clientes (CLI_ID, CLI_Plano_DR, CLI_StatusPagamento, CLI_StatusCadastro, CLI_Ativo, CLI_ProviderCustomerId)
    VALUES (4, 10, 'pago', 'ativo', 'S', 'cus_migracao')");
$db->exec('ALTER TABLE cobrancas ADD COB_ValorBaseCentavos INT NULL,
    ADD COB_DescontoInicialCentavos INT NULL, ADD COB_DescontoIndicacaoCentavos INT NULL, ADD COB_AdicionaisCentavos INT NULL');
$db->exec('CREATE TABLE disparo_manual_itens (DMI_ID INT PRIMARY KEY, CLI_ID INT, DMI_Status VARCHAR(20)) ENGINE=InnoDB');
$s->creditarPagamentoConfirmado(4, 1001, 3800, '2026-12-04 11:00:00');
$assinaturaMigrada = new class {
    private array $assinatura = [];
    public function buscarAtualPorCliente($clienteId) { return $this->assinatura ?: null; }
    public function criarOuAtualizarPorCliente($clienteId, $plano, $status, $dados) {
        $this->assinatura = ['ASS_ID'=>6, 'CLI_ID'=>$clienteId, 'PLA_ID'=>$plano['PLA_ID'], 'ASS_Status'=>$status, 'ASS_Ciclo'=>$dados['ciclo'], 'ASS_Valor'=>$dados['valor'],
            'ASS_DataProximaCobranca'=>$dados['proxima_cobranca']];
    }
    public function buscarParaPagamento($clienteId, $planoId) { return $this->assinatura; }
    public function buscarPorId($id) { return $this->assinatura; }
    public function ativar($id) { $this->assinatura['ASS_Status'] = 'ativa'; return true; }
    public function buscarParaRegularizacaoFinanceira($clienteId) { return $this->assinatura; }
    public function listarParaRecorrencia($dias) { return [$this->assinatura]; }
    public function avancarProximaCobrancaSeCiclo($id, $atual, $proxima) { $this->assinatura['ASS_DataProximaCobranca'] = $proxima; }

};
$workflowMigracao = new Services\FinanceiroWorkflowService(
    assinaturas: $assinaturaMigrada,
    asaas: $gateway,
    metas: $metas,
    notificacoesFinanceiras: new class {
        public function situacaoAntesPagamento($clienteId) { return 'regular'; }
        public function agendarPagamentoConfirmado($cobrancaId, $situacaoAnterior) {}
    },
    descontoBoasVindas: new class {
        public function clienteElegivel($clienteId, $id) { return true; }
        public function calcular($plano, $ciclo, $valorBase) { return ['desconto_centavos'=>1000]; }
    },
);
$migracao = $workflowMigracao->migrarClientePrePago(4, 11);
conferir('pago', $migracao['status']);
conferir(5, count($gateway->payloads));
conferir(['disponivel'=>1800,'reservado'=>0], $s->saldo(4));
$cobrancaMigrada = (new Models\Cobranca())->buscar($migracao['cobranca_id']);
conferir('quitado_credito_pre_pago', $cobrancaMigrada['COB_ProviderStatus']);
conferir(2000, (int) $cobrancaMigrada['COB_CreditoPrePagoCentavos']);
conferir('0.00', $cobrancaMigrada['COB_Valor']);
conferir('ativa', $assinaturaMigrada->buscarPorId(6)['ASS_Status']);
echo "OK: migração para Básico com desconto, abatimento e quitação sem cobrança externa.\n";

$recorrenciaMigrada = $workflowMigracao->gerarCobrancasRecorrentes();
conferir(1, $recorrenciaMigrada['cobrancas_geradas']);
conferir(0, $recorrenciaMigrada['erros']);
conferir(2.0, $gateway->payloads['pay_6']['value']);
conferir(false, isset($gateway->payloads['pay_6']['discount']));
conferir(['disponivel'=>0,'reservado'=>0], $s->saldo(4));
echo "OK: mensalidade seguinte usa o saldo restante e cobra apenas a diferença.\n";
$mensalidadeExterna = (new Models\Cobranca())->buscarPorProviderPaymentId('asaas', 'pay_6');
$idMensalidade = (int) $mensalidadeExterna['COB_ID'];
conferir(false, $workflowMigracao->recuperarIntegracaoCobranca(4, $idMensalidade)['sucesso']);
$gateway->pagamentos['pay_6']['status'] = 'RECEIVED';
$gateway->pagamentos['pay_6']['value'] = 2.01;
rejeitar(fn () => $workflowMigracao->recuperarIntegracaoCobranca(4, $idMensalidade));
conferir('pendente', (new Models\Cobranca())->buscar($idMensalidade)['COB_Status']);
$gateway->pagamentos['pay_6']['value'] = 2.0;
conferir('pago', $workflowMigracao->recuperarIntegracaoCobranca(4, $idMensalidade)['status']);
conferir(6, count($gateway->payloads));
conferir(['disponivel'=>0,'reservado'=>0], $s->saldo(4));
echo "OK: verificação direta da mensalidade com abatimento valida valor e confirma a cobrança existente.\n";


conferir(false, Services\PlanoPrePagoConfigService::contratacaoHabilitada());
$db->exec("INSERT INTO clientes (CLI_ID, CLI_StatusPagamento, CLI_StatusCadastro, CLI_Ativo, CLI_ProviderCustomerId)
    VALUES (5, 'pendente', 'ativo', 'S', 'cus_ativacao')");
$semRecarga = $workflow->criarCobrancaPrePago(5, 10, 'ativacao', 'ativacao-sem-recarga');
conferir(true, $semRecarga['sucesso']);
$avulsa = (new Models\PagamentoPrePago())->buscarAtivacaoAberta(5);
conferir('50.00', $avulsa['COB_Valor']);
conferir((int) $semRecarga['cobranca_id'], (int) $avulsa['COB_ID']);
rejeitar(fn () => $workflow->recuperarIntegracaoCobranca(4, (int) $avulsa['COB_ID']));
$quantidadeAntesConsulta = count($gateway->payloads);
$gateway->pagamentos['pay_7']['status'] = 'RECEIVED';
$consulta = $workflow->recuperarIntegracaoCobranca(5, (int) $avulsa['COB_ID']);
conferir('pago', $consulta['status']);
conferir($quantidadeAntesConsulta, count($gateway->payloads));
conferir('pago', (new Models\Cliente())->buscar(5)['CLI_StatusPagamento']);
conferir(null, (new Models\PagamentoPrePago())->buscarAtivacaoAberta(5));
conferir(['disponivel'=>0, 'reservado'=>0], $s->saldo(5));
echo "OK: contratação desativada por padrão e Pix de ativação sem recarga inicial.\n";

$db->exec(file_get_contents(__DIR__ . '/../database/migrations/20261204_add_pre_pago_devolucao_cancelamento.sql'));
$valorDevolver = (int) $apurado['PPC_SaldoApuradoCentavos'];
rejeitar(fn () => $cancelamentos->registrarDevolucaoConfirmada(3, 1, 'ref-devolucao-3', $valorDevolver));
$aprovado = $cancelamentos->aprovarDevolucao(3, 1);
conferir(1, (int) $aprovado['PPC_AprovadoPor']);
conferir($aprovado, $cancelamentos->aprovarDevolucao(3, 2));
conferir(['disponivel'=>0, 'reservado'=>$valorDevolver], $s->saldo(3));
rejeitar(fn () => $cancelamentos->registrarDevolucaoConfirmada(3, 2, 'ref-devolucao-3', $valorDevolver + 1));
rejeitar(fn () => $cancelamentos->registrarDevolucaoConfirmada(3, 2, 'referência inválida', $valorDevolver));
conferir(['disponivel'=>0, 'reservado'=>$valorDevolver], $s->saldo(3));
$devolvido = $cancelamentos->registrarDevolucaoConfirmada(3, 2, 'ref-devolucao-3', $valorDevolver);
conferir(2, (int) $devolvido['PPC_DevolvidoPor']);
conferir($devolvido, $cancelamentos->registrarDevolucaoConfirmada(3, 2, 'ref-devolucao-3', $valorDevolver));
rejeitar(fn () => $cancelamentos->registrarDevolucaoConfirmada(3, 2, 'outra-ref', $valorDevolver));
conferir(['disponivel'=>0, 'reservado'=>0], $s->saldo(3));
conferir(1, (int) $db->query("SELECT COUNT(*) FROM creditos_movimentacoes WHERE CLI_ID=3 AND CRM_Tipo='reembolso'")->fetchColumn());
echo "OK: aprovação de devolução, reserva, confirmação e baixa única do saldo.\n";

$devolucoesVaga = new Services\DevolucaoVagaPrePagoService();
$vagaOcupada = $devolucoesVaga->listar(3)[0];
rejeitar(fn () => $devolucoesVaga->aprovar(3, (int) $vagaOcupada['PPV_ID'], 1));
$workflow->criarCobrancaPrePago(5, 10, 'vaga', 'vaga-reembolsavel');
$confirmar('pay_8', 'PAYMENT_RECEIVED', ['status' => 'RECEIVED']);
$vagaDevolucao = (int) $devolucoesVaga->listar(5)[0]['PPV_ID'];
conferir(1, (new Models\PagamentoPrePago())->contarVagas(5));
rejeitar(fn () => $devolucoesVaga->aprovar(4, $vagaDevolucao, 1));
rejeitar(fn () => $devolucoesVaga->confirmar(5, $vagaDevolucao, 1, 2500, 'devolucao-vaga-5'));
$devolucoesVaga->aprovar(5, $vagaDevolucao, 1);
conferir(0, (new Models\PagamentoPrePago())->contarVagas(5));
rejeitar(fn () => $devolucoesVaga->confirmar(5, $vagaDevolucao, 1, 2600, 'devolucao-vaga-5'));
$devolucoesVaga->confirmar(5, $vagaDevolucao, 1, 2500, 'devolucao-vaga-5');
$devolucoesVaga->confirmar(5, $vagaDevolucao, 2, 2500, 'devolucao-vaga-5');
conferir(1, (int) $devolucoesVaga->listar(5)[0]['PPV_DevolucaoConfirmadaPor']);
conferir(['disponivel'=>0, 'reservado'=>0], $s->saldo(5));
$workflow->criarCobrancaPrePago(5, 10, 'vaga', 'vaga-prazo-encerrado');
$confirmar('pay_9', 'PAYMENT_RECEIVED', ['status' => 'RECEIVED']);
$vagaVencida = (int) $devolucoesVaga->listar(5)[0]['PPV_ID'];
$db->prepare('UPDATE pre_pago_vagas SET PPV_PagoEm = DATE_SUB(NOW(), INTERVAL 8 DAY) WHERE PPV_ID = ?')->execute([$vagaVencida]);
rejeitar(fn () => $devolucoesVaga->aprovar(5, $vagaVencida, 1));
echo "OK: devolução manual de vaga, prazo, primeira ocupação e confirmação idempotente.\n";

$pagamentosCliente = new Models\PagamentoPrePago();
$abertasAntes = $pagamentosCliente->listarComprasAbertas(5);
rejeitar(fn () => $workflow->criarCobrancaPrePago(5, 10, 'recarga', 'recarga-abaixo-do-minimo', 999));
conferir($abertasAntes, $pagamentosCliente->listarComprasAbertas(5));

$recargaAvulsa = $workflow->criarCobrancaPrePago(5, 10, 'recarga', 'recarga-financeiro-repetida', 1000);
$reenvioFormulario = $workflow->criarCobrancaPrePago(5, 10, 'recarga', 'recarga-financeiro-repetida', 1000);
conferir($recargaAvulsa['cobranca_id'], $reenvioFormulario['cobranca_id']);
conferir(10, count($gateway->payloads));
$abertas = $pagamentosCliente->listarComprasAbertas(5);
conferir($recargaAvulsa['cobranca_id'], (int) $abertas[0]['COB_ID']);
conferir([], $pagamentosCliente->listarComprasAbertas(2));
$gateway->pagamentos['pay_10']['status'] = 'RECEIVED';
$workflow->recuperarIntegracaoCobranca(5, $recargaAvulsa['cobranca_id']);
conferir(['disponivel'=>1000, 'reservado'=>0], $s->saldo(5));
conferir($abertasAntes, $pagamentosCliente->listarComprasAbertas(5));

$limiteAnterior = $limites->limite(5);
$compraVaga = $workflow->criarCobrancaPrePago(5, 10, 'vaga', 'compra-vaga-financeiro');
conferir($limiteAnterior, $limites->limite(5));
$gateway->pagamentos['pay_11']['status'] = 'RECEIVED';
$workflow->recuperarIntegracaoCobranca(5, $compraVaga['cobranca_id']);
conferir($limiteAnterior + 1, $limites->limite(5));
conferir(['disponivel'=>1000, 'reservado'=>0], $s->saldo(5));
echo "OK: recarga avulsa e vaga via Pix, valor mínimo, reenvio de formulário e conciliação.\n";

$limiteAntesDasVagas = $limites->limite(5);
$variasVagas = $workflow->criarCobrancaPrePago(5, 10, 'vaga', 'lote-de-vagas', 0, 3);
conferir(75.0, $gateway->payloads['pay_12']['value']);
conferir($limiteAntesDasVagas, $limites->limite(5));
rejeitar(fn () => $workflow->criarCobrancaPrePago(5, 10, 'vaga', 'lote-de-vagas', 0, 2));
rejeitar(fn () => $workflow->criarCobrancaPrePago(5, 10, 'vaga', 'quantidade-zero', 0, 0));
$confirmar('pay_12', 'PAYMENT_RECEIVED', ['status' => 'RECEIVED']);
$confirmar('pay_12', 'PAYMENT_CONFIRMED', ['status' => 'CONFIRMED']);
conferir($limiteAntesDasVagas + 3, $limites->limite(5));
$consultaVagas = $db->prepare('SELECT PPV_ID, PPV_Ordem FROM pre_pago_vagas WHERE COB_ID = ? ORDER BY PPV_Ordem');
$consultaVagas->execute([$variasVagas['cobranca_id']]);
$vagasCompradas = $consultaVagas->fetchAll(PDO::FETCH_ASSOC);
conferir([1,2,3], array_map('intval', array_column($vagasCompradas, 'PPV_Ordem')));
$vagaParaDevolver = (int) $vagasCompradas[0]['PPV_ID'];
$devolucoesVaga->aprovar(5, $vagaParaDevolver, 1);
rejeitar(fn () => $devolucoesVaga->confirmar(5, $vagaParaDevolver, 1, 7500, 'devolucao-vaga-multipla'));
$devolucoesVaga->confirmar(5, $vagaParaDevolver, 1, 2500, 'devolucao-vaga-multipla');
conferir($limiteAntesDasVagas + 2, $limites->limite(5));
conferir(['disponivel'=>1000, 'reservado'=>0], $s->saldo(5));
echo "OK: várias vagas em um Pix, liberação única e devolução por valor unitário.\n";

$db->exec("UPDATE clientes SET CLI_Nome='Cliente <teste>', CLI_Email='cliente@example.test' WHERE CLI_ID=5");
$db->exec("INSERT INTO pre_pago_cancelamentos (CLI_ID, PPC_Motivo, PPC_SolicitadoEm)
    VALUES (5, 'Solicitação de teste', DATE_SUB(NOW(), INTERVAL 1 DAY))");
$listagem = $cancelamentos->listar(1);
conferir([5,3], array_map('intval', array_column($listagem['solicitacoes'], 'CLI_ID')));
conferir(1, $cancelamentos->listar(99)['pagina']);
if (!defined('BASE_URL')) {
    define('BASE_URL', 'http://localhost');
}
ob_start();
require __DIR__ . '/../app/Views/financeiro_admin/cancelamentos_pre_pago.php';
$telaCancelamentos = ob_get_clean();
conferir(true, strpos($telaCancelamentos, 'Cliente &lt;teste&gt;') !== false);
conferir(true, strpos($telaCancelamentos, 'Aguardando apuração') !== false);
conferir(true, strpos($telaCancelamentos, 'cliente_id=5') !== false);
echo "OK: lista de cancelamentos prioriza pendências e abre os detalhes pelo cliente.\n";
