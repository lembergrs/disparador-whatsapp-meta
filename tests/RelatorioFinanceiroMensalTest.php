<?php

require_once __DIR__ . '/../app/Models/Cobranca.php';
require_once __DIR__ . '/../app/Services/NfseEmissionService.php';
require_once __DIR__ . '/../app/Services/RelatorioFinanceiroMensalService.php';

use Models\Cobranca;
use Services\RelatorioFinanceiroMensalService;

$cobrancas = new class extends Cobranca {
    public array $intervalo = [];
    public array $historicoConsultado = [];

    public function __construct()
    {
    }

    public function listarPagamentosDoPeriodo(string $inicio, string $fim): array
    {
        $this->intervalo = [$inicio, $fim];
        return [
            $this->pagamento(1, '2025-12-31 23:59:59'),
            $this->pagamento(2, '2025-12-21'),
            $this->pagamento(1, '2026-01-01 00:00:00', null, '100.00', '{"source":"manual","actual_paid_centavos":8500}'),
            $this->pagamento(1, '2026-01-04', null, '25.00'),
            $this->pagamento(2, '2026-01-05', null, '0.00'),
            $this->pagamento(3, '2026-01-05', '2026-01-02', '99.00', '{"event":"PAYMENT_RECEIVED","payment":{"value":79.90,"netValue":77.90}}'),
            $this->pagamento(3, '2026-01-06', '2026-01-02', '10.00'),
            $this->pagamento(4, '2026-01-06', '2025-10-01'),
            $this->pagamento(5, '2026-01-07', '2026-01-02'),
        ];
    }

    public function listarPagamentosAnterioresDosClientes(array $clientes, string $antesDe): array
    {
        $this->historicoConsultado = [$clientes, $antesDe];
        return [$this->pagamento(5, '2025-11-01')];
    }

    private function pagamento(int $cliente, string $data, ?string $cadastro = null, string $valor = '49.90', string $payload = ''): array
    {
        return [
            'CLI_ID' => $cliente,
            'CLI_DataCadastro' => $cadastro,
            'COB_DataPagamento' => $data,
            'COB_Valor' => $valor,
            'COB_ProviderPayload' => $payload,
        ];
    }
};

$relatorio = (new RelatorioFinanceiroMensalService($cobrancas))->gerar(new DateTimeImmutable('2026-01-01'));
$esperados = [
    'recorrentes' => [[1], 2, 11000],
    'sem_pagamento' => [[2], 1, 4990],
    'novos' => [[3], 2, 8990],
];
foreach ($esperados as $grupo => [$clientes, $quantidade, $valor]) {
    $bloco = $relatorio[$grupo];
    if (array_keys($bloco['clientes']) !== $clientes || $bloco['quantidade_clientes'] !== count($clientes)
        || $bloco['quantidade_pagamentos'] !== $quantidade || $bloco['valor_centavos'] !== $valor) {
        throw new RuntimeException('Subtotal ou clientes incorretos em ' . $grupo);
    }
}
if ($cobrancas->intervalo !== ['2025-12-01', '2026-02-01']
    || $cobrancas->historicoConsultado !== [[3, 5], '2025-12-01']) {
    throw new RuntimeException('Intervalo ou seleção do histórico incorretos.');
}

$composicao = RelatorioFinanceiroMensalService::composicao([
    ['COB_ValorBaseCentavos'=>9790, 'COB_AdicionaisCentavos'=>3450, 'COB_DescontoIndicacaoCentavos'=>900],
    ['COB_ValorBaseCentavos'=>9790, 'COB_CreditoPrePagoCentavos'=>4000],
]);
if ($composicao !== ['base'=>19580, 'extras'=>3450, 'abatimentos'=>4900]) {
    throw new RuntimeException('Composição de duas cobranças incorreta.');
}
if (RelatorioFinanceiroMensalService::composicao([['COB_Valor'=>10]])['base'] !== null) {
    throw new RuntimeException('Cobrança histórica sem composição não deve inferir a base.');
}

echo "RelatorioFinanceiroMensalTest OK\n";
