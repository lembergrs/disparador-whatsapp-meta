<?php use Services\ComposicaoPagamentoPrePago; ?>

<div class="card">
    <div class="card-body">
        <a class="btn btn-outline-secondary mb-3"
            href="<?= BASE_URL; ?>/index.php?url=financeiroAdmin/cancelamentoPrePago&amp;pagina=<?= (int) $pagina; ?>">
            Voltar à lista de cancelamentos
        </a>

        <?php if ($cliente && !$cancelamento) { ?>
            <p class="mb-0">Nenhum cancelamento pré-pago encontrado para este cliente.</p>
        <?php } elseif ($cancelamento) { ?>
            <h4><?= htmlspecialchars($cliente['CLI_Nome'], ENT_QUOTES, 'UTF-8'); ?></h4>
            <p><?= htmlspecialchars($cancelamento['PPC_Motivo'], ENT_QUOTES, 'UTF-8'); ?></p>
            <?php if ($cancelamento['PPC_ApuradoEm'] !== null) { ?>
                <p>Saldo apurado de R$ <?= ComposicaoPagamentoPrePago::valorDecimal((int) $cancelamento['PPC_SaldoApuradoCentavos'], ','); ?></p>
            <?php } ?>
            <?php if ($cancelamento['PPC_DevolvidoEm'] !== null) { ?>
                <p>Devolução confirmada com a referência
                    <?= htmlspecialchars($cancelamento['PPC_ReferenciaDevolucao'], ENT_QUOTES, 'UTF-8'); ?>.</p>
            <?php } elseif ($cancelamento['PPC_ApuradoEm'] === null || (int) $cancelamento['PPC_SaldoApuradoCentavos'] > 0) { ?>
                <form method="post" action="<?= BASE_URL; ?>/index.php?url=financeiroAdmin/atualizarCancelamentoPrePago">
                    <?= \Core\Csrf::input(); ?>
                    <input type="hidden" name="cliente_id" value="<?= (int) $cliente['CLI_ID']; ?>">
                    <input type="hidden" name="pagina" value="<?= (int) $pagina; ?>">
                    <?php if ($cancelamento['PPC_ApuradoEm'] === null) { ?>
                        <button class="btn btn-primary" name="acao" value="apurar">Apurar saldo</button>
                    <?php } elseif ($cancelamento['PPC_AprovadoEm'] === null) { ?>
                        <button class="btn btn-primary" name="acao" value="aprovar">Aprovar devolução</button>
                    <?php } else { ?>
                        <p>Registre os dados depois de confirmar o pagamento da devolução.</p>
                        <div class="form-group">
                            <label for="valor-devolvido">Valor devolvido (R$)</label>
                            <input class="form-control" id="valor-devolvido" name="valor_pago" type="number" min="0.01" step="0.01"
                                value="<?= ComposicaoPagamentoPrePago::valorDecimal((int) $cancelamento['PPC_SaldoApuradoCentavos']); ?>" required>
                        </div>
                        <div class="form-group">
                            <label for="referencia-devolucao">Referência do pagamento</label>
                            <input class="form-control" id="referencia-devolucao" name="referencia" maxlength="100"
                                pattern="[A-Za-z0-9_.:\-]{1,100}" aria-describedby="ajuda-referencia-devolucao" required>
                            <small id="ajuda-referencia-devolucao" class="form-text text-muted">
                                Use o identificador do pagamento, sem espaços ou acentos.
                            </small>
                        </div>
                        <button class="btn btn-primary" name="acao" value="confirmar">Registrar devolução confirmada</button>
                    <?php } ?>
                </form>
            <?php } ?>
        <?php } ?>
    </div>
</div>

<?php if (!empty($vagasPrePago)) { ?>
    <div class="card">
        <div class="card-header"><h3 class="card-title">Devoluções de vagas adicionais</h3></div>
        <div class="card-body">
            <?php foreach ($vagasPrePago as $vaga) {
                $vagaId = (int) $vaga['PPV_ID'];
                $valor = ComposicaoPagamentoPrePago::valorDecimal((int) $vaga['PPP_VagaCentavos'], ',');
            ?>
                <div class="border-bottom pb-3 mb-3">
                    <strong>Vaga #<?= $vagaId; ?> · R$ <?= $valor; ?></strong>
                    <?php if ($vaga['PPV_ReembolsadoEm'] !== null) { ?>
                        <p class="mb-0">Devolução registrada.</p>
                    <?php } elseif (!empty($vaga['elegivel']) || $vaga['PPV_DevolucaoAprovadaEm'] !== null) { ?>
                        <form method="post" action="<?= BASE_URL; ?>/index.php?url=financeiroAdmin/atualizarCancelamentoPrePago">
                            <?= \Core\Csrf::input(); ?>
                            <input type="hidden" name="cliente_id" value="<?= (int) $cliente['CLI_ID']; ?>">
                            <input type="hidden" name="pagina" value="<?= (int) $pagina; ?>">
                            <input type="hidden" name="vaga_id" value="<?= $vagaId; ?>">
                            <?php if ($vaga['PPV_DevolucaoAprovadaEm'] === null) { ?>
                                <button class="btn btn-outline-primary my-2" name="acao" value="aprovar_vaga">Aprovar devolução da vaga</button>
                            <?php } else { ?>
                                <p class="mb-2">Aprovada. Registre os dados após o pagamento externo.</p>
                                <label for="valor-vaga-<?= $vagaId; ?>">Valor devolvido (R$)</label>
                                <input id="valor-vaga-<?= $vagaId; ?>" class="form-control mb-2" type="number" min="0.01" step="0.01" name="valor_pago"
                                    value="<?= ComposicaoPagamentoPrePago::valorDecimal((int) $vaga['PPP_VagaCentavos']); ?>" required>
                                <label for="referencia-vaga-<?= $vagaId; ?>">Referência do pagamento</label>
                                <input id="referencia-vaga-<?= $vagaId; ?>" class="form-control" maxlength="100" name="referencia"
                                    pattern="[A-Za-z0-9_.:\-]{1,100}" aria-describedby="ajuda-referencia-vaga-<?= $vagaId; ?>" required>
                                <small id="ajuda-referencia-vaga-<?= $vagaId; ?>" class="form-text text-muted mb-2">
                                    Use o identificador do pagamento, sem espaços ou acentos.
                                </small>
                                <button class="btn btn-primary" name="acao" value="confirmar_vaga">Registrar devolução confirmada</button>
                            <?php } ?>
                        </form>
                    <?php } else { ?>
                        <p class="mb-0"><?= $vaga['PPV_PrimeiraOcupacaoEm'] !== null ? 'Vaga já ocupada.' : 'Prazo de devolução encerrado.'; ?></p>
                    <?php } ?>
                </div>
            <?php } ?>
        </div>
    </div>
<?php } ?>
