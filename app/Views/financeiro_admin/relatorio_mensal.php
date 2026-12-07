<?php
$esc = static fn ($valor): string => htmlspecialchars((string) $valor, ENT_QUOTES, 'UTF-8');
$moeda = static fn (int $centavos): string => 'R$ ' . number_format($centavos / 100, 2, ',', '.');
$data = static fn (string $valor): string => date('d/m/Y', strtotime($valor));
$rota = BASE_URL . '/index.php?url=financeiroAdmin/relatorioMensal';
$mesAnterior = $mes->modify('-1 month');
$mesSeguinte = $mes->modify('+1 month');
$competencia = $mes->format('m/Y');
$comparacao = $mesAnterior->format('m/Y');
$blocos = [
    'recorrentes' => [
        'titulo' => 'Pagaram nos dois meses',
        'periodo' => $competencia,
        'vazio' => 'Nenhum cliente pagou nos dois meses.',
    ],
    'sem_pagamento' => [
        'titulo' => 'Pagaram no mês anterior e ainda não pagaram no mês selecionado',
        'periodo' => $comparacao,
        'vazio' => 'Nenhum cliente do mês anterior está sem pagamento no mês selecionado.',
    ],
    'novos' => [
        'titulo' => 'Novos clientes com primeiro pagamento no mês',
        'periodo' => $competencia,
        'vazio' => 'Nenhum cliente se cadastrou e fez o primeiro pagamento no mês selecionado.',
    ],
];
?>

<div class="card">
    <div class="card-body">
        <div class="d-flex flex-wrap align-items-center justify-content-between">
            <p class="mb-2"><strong><?= $esc($competencia); ?></strong> em comparação com <?= $esc($comparacao); ?></p>
            <a class="btn btn-outline-secondary mb-2" href="<?= BASE_URL; ?>/index.php?url=financeiroAdmin">Voltar ao Financeiro</a>
        </div>
        <form class="form-inline flex-wrap" method="get" action="<?= BASE_URL; ?>/index.php">
            <input type="hidden" name="url" value="financeiroAdmin/relatorioMensal">
            <a class="btn btn-outline-secondary mr-2 mb-2" href="<?= $esc($rota . '&mes=' . $mesAnterior->format('Y-m')); ?>">Mês anterior</a>
            <label for="mes-relatorio-financeiro" class="sr-only">Mês do relatório</label>
            <input id="mes-relatorio-financeiro" type="month" class="form-control mr-2 mb-2" name="mes"
                   value="<?= $esc($mes->format('Y-m')); ?>" max="<?= $esc($mesAtual->format('Y-m')); ?>" required>
            <button type="submit" class="btn btn-primary mr-2 mb-2">Consultar</button>
            <?php if ($mes < $mesAtual) { ?>
                <a class="btn btn-outline-secondary mb-2" href="<?= $esc($rota . '&mes=' . $mesSeguinte->format('Y-m')); ?>">Mês seguinte</a>
            <?php } ?>
        </form>
        <p class="small text-muted mb-0">Os totais usam a data de pagamento registrada no sistema e incluem somente recebimentos com valor positivo. Base, adicionais e abatimentos refletem a composição registrada na cobrança.</p>
    </div>
</div>

<?php foreach ($blocos as $chave => $bloco) {
    $grupo = $relatorio[$chave];
    $recorrentes = $chave === 'recorrentes';
    $novos = $chave === 'novos';
?>
    <section class="card">
        <div class="card-header">
            <h2 class="card-title font-weight-bold"><?= $esc($bloco['titulo']); ?></h2>
        </div>
        <div class="card-body">
            <p class="mb-3">
                <strong>Subtotal de <?= $esc($bloco['periodo']); ?></strong>
                · <?= (int) $grupo['quantidade_clientes']; ?> cliente(s)
                · <?= (int) $grupo['quantidade_pagamentos']; ?> pagamento(s)
                · <?= $moeda($grupo['valor_centavos']); ?> recebidos
                · <?= $moeda($grupo['extras_centavos']); ?> em adicionais nas cobranças
            </p>
            <?php if (!$grupo['clientes']) { ?>
                <p class="text-muted mb-0"><?= $esc($bloco['vazio']); ?></p>
            <?php } else { ?>
                <div class="table-responsive">
                    <table class="table table-sm table-striped mb-0">
                        <thead>
                            <tr>
                                <th scope="col">Cliente</th>
                                <?php if ($novos) { ?><th scope="col">Cadastro</th><?php } ?>
                                <th scope="col"><?= $novos ? 'Primeiro pagamento' : ($recorrentes ? 'Pagamento' : 'Último pagamento no mês anterior'); ?></th>
                                <th scope="col"><?= $recorrentes ? 'Plano pago' : 'Planos pagos'; ?></th>
                                <?php if (!$recorrentes) { ?><th scope="col" class="text-right">Pagamentos</th><?php } ?>
                                <th scope="col" class="text-right">Base do plano</th>
                                <th scope="col" class="text-right">Adicionais cobrados</th>
                                <th scope="col" class="text-right">Abatimentos</th>
                                <th scope="col" class="text-right"><?= $recorrentes ? 'Valor recebido' : 'Total recebido'; ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($grupo['clientes'] as $clienteId => $pagamentos) {
                                $linhas = $recorrentes ? $pagamentos : [$novos ? $pagamentos[0] : $pagamentos[count($pagamentos) - 1]];
                                foreach ($linhas as $pagamento) {
                                    $planos = $recorrentes ? [$pagamento] : $pagamentos;
                                    $composicao = \Services\RelatorioFinanceiroMensalService::composicao($planos);
                                    $nomesPlanos = array_unique(array_map(static function (array $item): string {
                                        return $item['PLA_Nome'] ?? (!empty($item['PLA_ID']) ? 'Plano #' . $item['PLA_ID'] : 'Sem plano vinculado');
                                    }, $planos));
                            ?>
                                    <tr>
                                        <td><?= $esc($pagamento['CLI_Nome'] ?: 'Cliente #' . $clienteId); ?></td>
                                        <?php if ($novos) { ?><td><?= $esc($data($pagamento['CLI_DataCadastro'])); ?></td><?php } ?>
                                        <td><?= $esc($data($pagamento['COB_DataPagamento'])); ?></td>
                                        <td><?= $esc(implode(', ', $nomesPlanos)); ?></td>
                                        <?php if (!$recorrentes) { ?><td class="text-right"><?= count($pagamentos); ?></td><?php } ?>
                                        <td class="text-right"><?= $composicao['base'] === null ? '—' : $moeda($composicao['base']); ?></td>
                                        <td class="text-right"><?= $moeda($composicao['extras']); ?></td>
                                        <td class="text-right"><?= $moeda($composicao['abatimentos']); ?></td>
                                        <td class="text-right"><?= $moeda($recorrentes ? $pagamento['valor_centavos'] : array_sum(array_column($pagamentos, 'valor_centavos'))); ?></td>
                                    </tr>
                            <?php
                                }
                            } ?>
                        </tbody>
                    </table>
                </div>
            <?php } ?>
        </div>
    </section>
<?php } ?>
