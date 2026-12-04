<?php use Services\ComposicaoPagamentoPrePago; ?>

<div class="card">
    <div class="card-body">
        <?php if (!$listagem['solicitacoes']) { ?>
            <p class="mb-0">Nenhum cancelamento pré-pago solicitado.</p>
        <?php } else { ?>
            <div class="table-responsive">
                <table class="table table-striped mb-0">
                    <thead>
                        <tr>
                            <th scope="col">Cliente</th>
                            <th scope="col">Solicitado em</th>
                            <th scope="col">Situação</th>
                            <th scope="col">Saldo apurado</th>
                            <th scope="col">Ações</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($listagem['solicitacoes'] as $solicitacao) {
                            $saldo = $solicitacao['PPC_SaldoApuradoCentavos'];
                            if ($solicitacao['PPC_DevolvidoEm'] !== null) {
                                $situacao = 'Devolvido';
                            } elseif ($saldo !== null && (int) $saldo === 0) {
                                $situacao = 'Sem saldo a devolver';
                            } elseif ($solicitacao['PPC_AprovadoEm'] !== null) {
                                $situacao = 'Aguardando devolução';
                            } elseif ($solicitacao['PPC_ApuradoEm'] !== null) {
                                $situacao = 'Aguardando aprovação';
                            } else {
                                $situacao = 'Aguardando apuração';
                            }
                        ?>
                            <tr>
                                <td>
                                    <strong><?= htmlspecialchars($solicitacao['CLI_Nome'], ENT_QUOTES, 'UTF-8'); ?></strong>
                                    <small class="d-block text-muted"><?= htmlspecialchars($solicitacao['CLI_Email'], ENT_QUOTES, 'UTF-8'); ?></small>
                                </td>
                                <td><?= date('d/m/Y H:i', strtotime($solicitacao['PPC_SolicitadoEm'])); ?></td>
                                <td><?= $situacao; ?></td>
                                <td><?= $saldo === null ? '—' : 'R$ ' . ComposicaoPagamentoPrePago::valorDecimal((int) $saldo, ','); ?></td>
                                <td>
                                    <a class="btn btn-outline-primary btn-sm"
                                        href="<?= BASE_URL; ?>/index.php?url=financeiroAdmin/cancelamentoPrePago&amp;cliente_id=<?= (int) $solicitacao['CLI_ID']; ?>&amp;pagina=<?= (int) $listagem['pagina']; ?>">
                                        Ver detalhes
                                    </a>
                                </td>
                            </tr>
                        <?php } ?>
                    </tbody>
                </table>
            </div>
            <?php if ($listagem['paginas'] > 1) { ?>
                <nav class="d-flex align-items-center mt-3" aria-label="Páginas de cancelamentos">
                    <?php if ($listagem['pagina'] > 1) { ?>
                        <a class="btn btn-outline-secondary btn-sm mr-2"
                            href="<?= BASE_URL; ?>/index.php?url=financeiroAdmin/cancelamentoPrePago&amp;pagina=<?= $listagem['pagina'] - 1; ?>">Anterior</a>
                    <?php } ?>
                    <span>Página <?= (int) $listagem['pagina']; ?> de <?= (int) $listagem['paginas']; ?></span>
                    <?php if ($listagem['pagina'] < $listagem['paginas']) { ?>
                        <a class="btn btn-outline-secondary btn-sm ml-2"
                            href="<?= BASE_URL; ?>/index.php?url=financeiroAdmin/cancelamentoPrePago&amp;pagina=<?= $listagem['pagina'] + 1; ?>">Próxima</a>
                    <?php } ?>
                </nav>
            <?php } ?>
        <?php } ?>
    </div>
</div>
