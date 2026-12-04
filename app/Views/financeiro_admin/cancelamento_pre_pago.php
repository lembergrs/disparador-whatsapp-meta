<?php use Services\ComposicaoPagamentoPrePago; ?>

<div class="card">
    <div class="card-body">
        <form method="get" action="<?= BASE_URL; ?>/index.php" class="form-inline mb-3">
            <input type="hidden" name="url" value="financeiroAdmin/cancelamentoPrePago">
            <label class="mr-2" for="cliente-cancelamento">ID do cliente</label>
            <input type="number" id="cliente-cancelamento" name="cliente_id" class="form-control mr-2"
                min="1" required value="<?= !empty($cliente) ? (int) $cliente['CLI_ID'] : ''; ?>">
            <button class="btn btn-primary" type="submit">Consultar</button>
        </form>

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
                    <?php if ($cancelamento['PPC_ApuradoEm'] === null) { ?>
                        <button class="btn btn-primary" name="acao" value="apurar">Apurar saldo</button>
                    <?php } elseif ($cancelamento['PPC_AprovadoEm'] === null) { ?>
                        <button class="btn btn-primary" name="acao" value="aprovar">Aprovar devolução</button>
                    <?php } else { ?>
                        <p>Registre os dados depois de confirmar o pagamento da devolução.</p>
                        <div class="form-group">
                            <label for="valor-devolvido">Valor devolvido (R$)</label>
                            <input class="form-control" id="valor-devolvido" name="valor_pago" type="number" min="0.01" step="0.01" required>
                        </div>
                        <div class="form-group">
                            <label for="referencia-devolucao">Referência do pagamento</label>
                            <input class="form-control" id="referencia-devolucao" name="referencia" maxlength="100" required>
                        </div>
                        <button class="btn btn-primary" name="acao" value="confirmar">Registrar devolução confirmada</button>
                    <?php } ?>
                </form>
            <?php } ?>
        <?php } ?>
    </div>
</div>
