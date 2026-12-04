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
echo "OK: carteira, FIFO, isolamento e idempotencia.\n";
