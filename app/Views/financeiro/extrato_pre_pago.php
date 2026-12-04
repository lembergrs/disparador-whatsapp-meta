<?php
use Services\ComposicaoPagamentoPrePago;

$tipos = [
    'credito' => 'Recarga',
    'reserva' => 'Reserva de créditos',
    'debito' => 'Tentativa de envio',
    'liberacao' => 'Liberação de reserva',
    'reembolso' => 'Reembolso',
    'mensalidade' => 'Abatimento de mensalidade',
    'reversao' => 'Reversão',
];
?>
<div class="card">
    <div class="card-header">
        <a class="btn btn-link p-0" href="<?= BASE_URL; ?>/index.php?url=financeiro">Voltar ao Financeiro</a>
    </div>
    <div class="card-body">
        <dl class="row">
            <dt class="col-sm-3">Saldo disponível</dt>
            <dd class="col-sm-9">R$ <?= ComposicaoPagamentoPrePago::valorDecimal($saldo['disponivel'], ','); ?></dd>
            <dt class="col-sm-3">Saldo reservado</dt>
            <dd class="col-sm-9">R$ <?= ComposicaoPagamentoPrePago::valorDecimal($saldo['reservado'], ','); ?></dd>
        </dl>
        <div class="table-responsive">
            <table class="table table-striped">
                <thead>
                    <tr>
                        <th scope="col">Data</th>
                        <th scope="col">Movimento</th>
                        <th scope="col">Valor</th>
                        <th scope="col">Saldo disponível após o movimento</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($extrato['movimentos'] as $movimento) { ?>
                        <tr>
                            <td><?= date('d/m/Y H:i', strtotime($movimento['CRM_Data'])); ?></td>
                            <td><?= htmlspecialchars($tipos[$movimento['CRM_Tipo']] ?? $movimento['CRM_Tipo'], ENT_QUOTES, 'UTF-8'); ?></td>
                            <td>R$ <?= ComposicaoPagamentoPrePago::valorDecimal((int) $movimento['CRM_ValorCentavos'], ','); ?></td>
                            <td>R$ <?= ComposicaoPagamentoPrePago::valorDecimal((int) $movimento['CRM_DisponivelDepois'], ','); ?></td>
                        </tr>
                    <?php } ?>
                    <?php if (!$extrato['movimentos']) { ?>
                        <tr><td colspan="4">Nenhum movimento nesta página.</td></tr>
                    <?php } ?>
                </tbody>
            </table>
        </div>
        <?php if ($extrato['proximo'] !== null) { ?>
            <a class="btn btn-outline-primary" href="<?= BASE_URL; ?>/index.php?url=financeiro/extratoPrePago&amp;antes_de=<?= $extrato['proximo']; ?>">Movimentos anteriores</a>
        <?php } ?>
    </div>
</div>
