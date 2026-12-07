<?php
if(!function_exists('valorPlanoCicloFinanceiro')){
    function valorPlanoCicloFinanceiro($plano, $ciclo)
    {
        return \Models\Plano::valorPorCiclo($plano, $ciclo);
    }
}

if(!function_exists('statusFaturaFinanceiro')){
    function statusFaturaFinanceiro($status)
    {
        $status = (string) $status;
        $mapa = [
            'pendente' => 'Pendente',
            'pago' => 'Pago',
            'vencido' => 'Vencido',
            'cancelado' => 'Cancelado',
            'erro' => 'Erro'
        ];

        return $mapa[$status] ?? ucfirst($status ?: '-');
    }
}

if(!function_exists('badgeFaturaFinanceiro')){
    function badgeFaturaFinanceiro($status)
    {
        $classes = [
            'pendente' => 'warning',
            'pago' => 'success',
            'vencido' => 'danger',
            'cancelado' => 'secondary',
            'erro' => 'danger'
        ];

        return $classes[$status] ?? 'secondary';
    }
}

if(!function_exists('dataFinanceiro')){
    function dataFinanceiro($data)
    {
        return $data ? date('d/m/Y', strtotime($data)) : '-';
    }
}
if(!function_exists('linkPagamentoValidoFinanceiro')){
    function linkPagamentoValidoFinanceiro($link)
    {
        $partes = parse_url(trim((string) $link));
        return is_array($partes)
            && in_array(strtolower((string) ($partes['scheme'] ?? '')), ['http','https'], true)
            && !empty($partes['host'])
            && filter_var($link, FILTER_VALIDATE_URL);
    }
}
?>
<?php

$avaliacao = \Core\Auth::dadosAvaliacaoCliente();
$assinaturaAtiva = !empty($assinaturaAtual) && ($assinaturaAtual['ASS_Status'] ?? '') === 'ativa';
$vencimentoObrigacao = $cobranca['COB_DataVencimentoEfetivo'] ?? ($cobranca['COB_DataVencimento'] ?? null);
$linkObrigacao = trim((string) ($cobranca['COB_LinkPagamento'] ?? ''));
$linkObrigacaoValido = linkPagamentoValidoFinanceiro($linkObrigacao);
$situacaoObrigacao = (string) ($situacaoFinanceira['situacao'] ?? 'regular');

?>

<?php if (isset($saldoPrePago)) { ?>
    <div class="card">
        <div class="card-body d-flex justify-content-between align-items-center flex-wrap">
            <div>
                <strong>Saldo pré-pago disponível</strong>
                <div>R$ <?= \Services\ComposicaoPagamentoPrePago::valorDecimal($saldoPrePago['disponivel'], ','); ?></div>
            </div>
            <a class="btn btn-outline-primary" href="<?= BASE_URL; ?>/index.php?url=financeiro/extratoPrePago">Ver extrato</a>
        </div>
    </div>
<?php } ?>

<?php if (!empty($comprasPrePago) && !\Core\Auth::isImpersonating()) {
    $valorCompra = \Services\ComposicaoPagamentoPrePago::class;
?>
    <div class="card">
        <div class="card-body">
            <div class="row">
                <div class="col-md-6 d-flex mb-3 mb-md-0">
                    <form class="border rounded p-3 w-100 d-flex flex-column" method="post"
                        action="<?= BASE_URL; ?>/index.php?url=financeiro/comprarPrePago">
                        <?= \Core\Csrf::input(); ?>
                        <input type="hidden" name="tipo" value="recarga">
                        <input type="hidden" name="chave" value="<?= bin2hex(random_bytes(16)); ?>">
                        <h3 class="h5">Recarregar saldo</h3>
                        <p class="text-muted mb-3">Recarga mínima de R$ <?= $valorCompra::valorDecimal($comprasPrePago['recarga_minima'], ','); ?>.</p>
                        <div class="form-group">
                            <label for="valor-recarga-pre-pago">Valor da recarga (R$)</label>
                            <input class="form-control" id="valor-recarga-pre-pago" name="recarga" type="number"
                                min="<?= $valorCompra::valorDecimal($comprasPrePago['recarga_minima']); ?>"
                                max="99999999.99" step="0.01" required>
                        </div>
                        <button class="btn btn-primary align-self-start mt-auto" type="submit">Gerar Pix de recarga</button>
                    </form>
                </div>
                <div class="col-md-6 d-flex">
                    <form class="border rounded p-3 w-100 d-flex flex-column" id="comprar-vaga-pre-pago" method="post"
                        action="<?= BASE_URL; ?>/index.php?url=financeiro/comprarPrePago">
                        <?= \Core\Csrf::input(); ?>
                        <input type="hidden" name="tipo" value="vaga">
                        <input type="hidden" name="chave" value="<?= bin2hex(random_bytes(16)); ?>">
                        <h3 class="h5">Comprar vagas adicionais</h3>
                        <p class="text-muted mb-3">R$ <?= $valorCompra::valorDecimal($comprasPrePago['usuario_adicional'], ','); ?> por vaga, em pagamento único.</p>
                        <div class="form-row align-items-end mb-3">
                            <div class="col-6">
                                <label for="quantidade-vagas-pre-pago">Quantidade</label>
                                <input class="form-control" id="quantidade-vagas-pre-pago" name="quantidade_vagas" type="number"
                                    min="1" max="<?= $valorCompra::MAX_VAGAS_POR_COMPRA; ?>" step="1" value="1" required
                                    data-valor-unitario="<?= (int) $comprasPrePago['usuario_adicional']; ?>">
                            </div>
                            <div class="col-6">
                                <span class="d-block mb-1 text-muted">Total</span>
                                <output class="d-block mb-2 font-weight-bold" id="total-vagas-pre-pago"
                                    for="quantidade-vagas-pre-pago" aria-live="polite">R$ <?= $valorCompra::valorDecimal($comprasPrePago['usuario_adicional'], ','); ?></output>
                            </div>
                        </div>
                        <button class="btn btn-primary align-self-start mt-auto" type="submit">Gerar Pix das vagas</button>
                    </form>
                </div>
            </div>
        </div>
        <script>
            (() => {
                const quantidade = document.getElementById('quantidade-vagas-pre-pago');
                const total = document.getElementById('total-vagas-pre-pago');
                const moeda = new Intl.NumberFormat('pt-BR', {style: 'currency', currency: 'BRL'});
                quantidade.addEventListener('input', () => {
                    total.textContent = quantidade.validity.valid
                        ? moeda.format(quantidade.valueAsNumber * Number(quantidade.dataset.valorUnitario) / 100)
                        : '—';
                });
            })();
        </script>
        <?php if (!empty($pixPrePagoAbertos)) { ?>
            <div class="list-group list-group-flush">
                <?php foreach ($pixPrePagoAbertos as $pixAberto) {
                    $linkPix = linkPagamentoValidoFinanceiro($pixAberto['COB_LinkPagamento'] ?? '');
                ?>
                    <div class="list-group-item">
                        <p class="mb-2"><?= htmlspecialchars($pixAberto['PPP_Discriminacao'], ENT_QUOTES, 'UTF-8'); ?></p>
                        <?php if ($linkPix) { ?>
                            <a class="btn btn-primary btn-sm mr-2" target="_blank" rel="noopener noreferrer"
                                href="<?= htmlspecialchars($pixAberto['COB_LinkPagamento'], ENT_QUOTES, 'UTF-8'); ?>">Abrir Pix</a>
                        <?php } ?>
                        <form class="d-inline-block" method="post" action="<?= BASE_URL; ?>/index.php?url=financeiro/recuperarCobranca">
                            <?= \Core\Csrf::input(); ?>
                            <input type="hidden" name="cobranca_id" value="<?= (int) $pixAberto['COB_ID']; ?>">
                            <button class="btn btn-outline-primary btn-sm" type="submit">Verificar pagamento ou recuperar Pix</button>
                        </form>
                        <?php if (!empty($pixAberto['COB_PixCopiaCola']) && !$linkPix) { ?>
                            <label class="d-block mt-2 mb-0">Pix Copia e Cola
                                <input class="form-control" readonly value="<?= htmlspecialchars($pixAberto['COB_PixCopiaCola'], ENT_QUOTES, 'UTF-8'); ?>">
                            </label>
                        <?php } ?>
                    </div>
                <?php } ?>
            </div>
        <?php } ?>
    </div>
<?php } ?>

<?php if (!empty($planosMigracao)) { ?>
    <div class="card">
        <div class="card-header"><h3 class="card-title">Migrar para um plano mensal</h3></div>
        <div class="card-body">
            <p>Seu saldo disponível será descontado das mensalidades após os descontos do sistema, até zerar. O saldo não será devolvido em dinheiro na migração.</p>
            <form method="post" action="<?= BASE_URL; ?>/index.php?url=financeiro/migrarPrePago">
                <?= \Core\Csrf::input(); ?>
                <div class="form-group">
                    <label for="plano-migracao-pre-pago">Plano de destino</label>
                    <select class="form-control" id="plano-migracao-pre-pago" name="plano" required>
                        <option value="">Selecione</option>
                        <?php foreach ($planosMigracao as $destino) { ?>
                            <option value="<?= (int) $destino['PLA_ID']; ?>">
                                <?= htmlspecialchars($destino['PLA_Nome'], ENT_QUOTES, 'UTF-8'); ?>
                                · R$ <?= number_format(valorPlanoCicloFinanceiro($destino, 'mensal'), 2, ',', '.'); ?> por mês
                            </option>
                        <?php } ?>
                    </select>
                </div>
                <div class="form-check mb-3">
                    <input class="form-check-input" type="checkbox" id="confirmar-migracao-pre-pago"
                        name="confirmar_migracao" value="1" required>
                    <label class="form-check-label" for="confirmar-migracao-pre-pago">
                        Confirmo a mudança para o plano mensal e o uso do saldo nas próximas cobranças.
                    </label>
                </div>
                <button type="submit" class="btn btn-primary">Confirmar migração</button>
            </form>
        </div>
    </div>
<?php } ?>

<?php if (!empty($prePagoAtivo)) { ?>
    <div class="card">
        <div class="card-header"><h3 class="card-title">Cancelar plano pré-pago</h3></div>
        <div class="card-body">
            <p>O cancelamento bloqueia novos envios. O saldo disponível será apurado para devolução após a conciliação de envios e cobranças em aberto.</p>
            <form method="post" action="<?= BASE_URL; ?>/index.php?url=financeiro/solicitarCancelamentoPrePago">
                <?= \Core\Csrf::input(); ?>
                <div class="form-check mb-3">
                    <input class="form-check-input" type="checkbox" id="confirmar-cancelamento-pre-pago"
                        name="confirmar_cancelamento" value="1" required>
                    <label class="form-check-label" for="confirmar-cancelamento-pre-pago">Confirmo a solicitação de cancelamento.</label>
                </div>
                <button type="submit" class="btn btn-outline-danger">Solicitar cancelamento</button>
            </form>
        </div>
    </div>
<?php } ?>

<?php if (!empty($ativacaoPrePago)) { ?>
    <div class="card">
        <div class="card-header"><h3 class="card-title">Pix de ativação do pré-pago</h3></div>
        <div class="card-body">
            <p><?= htmlspecialchars($ativacaoPrePago['PPP_Discriminacao'], ENT_QUOTES, 'UTF-8'); ?></p>
            <?php $temLinkPix = linkPagamentoValidoFinanceiro($ativacaoPrePago['COB_LinkPagamento'] ?? ''); ?>
            <div class="d-flex flex-wrap align-items-center">
                <?php if ($temLinkPix) { ?>
                    <a class="btn btn-primary mr-2" target="_blank" rel="noopener noreferrer"
                        href="<?= htmlspecialchars($ativacaoPrePago['COB_LinkPagamento'], ENT_QUOTES, 'UTF-8'); ?>">Abrir Pix</a>
                <?php } ?>
                <form method="post" action="<?= BASE_URL; ?>/index.php?url=financeiro/recuperarCobranca">
                    <?= \Core\Csrf::input(); ?>
                    <input type="hidden" name="cobranca_id" value="<?= (int) $ativacaoPrePago['COB_ID']; ?>">
                    <button type="submit" class="btn btn-outline-primary">
                        <?= $temLinkPix ? 'Verificar pagamento' : 'Recuperar Pix'; ?>
                    </button>
                </form>
            </div>
        </div>
    </div>
<?php } ?>

<?php foreach (($ofertasPrePago ?? []) as $oferta) {
    $idPrePago = (int) $oferta['PLA_ID'];
    $parametros = $oferta['parametros'];
    $valorPrePago = \Services\ComposicaoPagamentoPrePago::class;
?>
    <div class="card">
        <div class="card-header"><h3 class="card-title"><?= htmlspecialchars($oferta['PLA_Nome'], ENT_QUOTES, 'UTF-8'); ?></h3></div>
        <div class="card-body">
            <p>Ativação por Pix de R$ <?= $valorPrePago::valorDecimal($parametros['ativacao'], ','); ?>.
                R$ <?= $valorPrePago::valorDecimal($parametros['disparo'], ','); ?> por tentativa de envio. Sem mensalidade.</p>
            <p><?= (int) $parametros['numeros']; ?> número(s) de WhatsApp · <?= (int) $parametros['usuarios']; ?> usuário(s) incluídos.
                Vaga adicional por R$ <?= $valorPrePago::valorDecimal($parametros['usuario_adicional'], ','); ?> em pagamento único.</p>
            <?php require __DIR__ . '/../partials/regras_pre_pago.php'; ?>
            <form method="post" action="<?= BASE_URL; ?>/index.php?url=financeiro/contratarPrePago">
                <?= \Core\Csrf::input(); ?>
                <input type="hidden" name="plano" value="<?= $idPrePago; ?>">
                <div class="form-group">
                    <label for="recarga-inicial-<?= $idPrePago; ?>">Recarga inicial opcional (R$)</label>
                    <input class="form-control" type="number" name="recarga" id="recarga-inicial-<?= $idPrePago; ?>"
                        min="0" max="99999999.99" step="0.01" aria-describedby="recarga-minima-<?= $idPrePago; ?>">
                    <small id="recarga-minima-<?= $idPrePago; ?>" class="form-text text-muted">
                        Se incluir créditos, a recarga mínima é R$ <?= $valorPrePago::valorDecimal($parametros['recarga_minima'], ','); ?>.
                    </small>
                </div>
                <button type="submit" class="btn btn-primary">Gerar Pix de ativação</button>
            </form>
        </div>
    </div>
<?php } ?>

<?php if($avaliacao['ativo']){ ?>

    <div class="alert alert-info">

        <h5>
            <i class="fas fa-clock"></i>
            Período de avaliação ativo
        </h5>

        <p class="mb-1">
            Você pode usar o sistema durante a avaliação enquanto estiver dentro de
            <strong><?= $avaliacao['limite_dias']; ?> dias</strong>
            e abaixo de
            <strong><?= number_format($avaliacao['limite_mensagens'], 0, ',', '.'); ?> mensagens</strong>.
        </p>

        <p class="mb-0">
            Restam
            <strong><?= $avaliacao['dias_restantes']; ?> dia(s)</strong>
            e
            <strong><?= number_format($avaliacao['mensagens_restantes'], 0, ',', '.'); ?> mensagem(ns)</strong>
            até o limite gratuito.
        </p>

    </div>

<?php } ?>

<?php if(!empty($cobranca)){ ?>
<div class="card card-outline <?= $situacaoObrigacao === 'suspenso' ? 'card-danger' : 'card-warning'; ?> mb-3" id="obrigacaoFinanceiraAtual">
    <div class="card-header"><h3 class="card-title">Pagamento em aberto</h3></div>
    <div class="card-body">
        <div class="row align-items-center">
            <div class="col-md-3 mb-2"><small class="text-muted d-block">Valor</small><strong>R$ <?= number_format((float) $cobranca['COB_Valor'], 2, ',', '.'); ?></strong></div>
            <div class="col-md-3 mb-2"><small class="text-muted d-block">Vencimento para pagamento</small><strong><?= dataFinanceiro($vencimentoObrigacao); ?></strong></div>
            <div class="col-md-3 mb-2"><small class="text-muted d-block">Situação</small><strong><?php
                if($situacaoObrigacao === 'suspenso'){ echo 'Suspensa por inadimplência'; }
                elseif($situacaoObrigacao === 'tolerancia'){ echo 'Vencida / em tolerância'; }
                else{ echo ($cobranca['COB_Status'] ?? '') === 'vencido' ? 'Vencida' : 'Pendente'; }
            ?></strong></div>
            <div class="col-md-3 mb-2">
                <?php if($linkObrigacaoValido){ ?>
                    <button type="button" class="btn btn-success btn-block btn-pagar-agora" data-link-pagamento="<?= htmlspecialchars($linkObrigacao, ENT_QUOTES, 'UTF-8'); ?>">Pagar agora</button>
                    <?php if ((int) ($cobranca['COB_CreditoPrePagoCentavos'] ?? 0) > 0) { ?>
                        <form class="mt-2" method="post" action="<?= BASE_URL; ?>/index.php?url=financeiro/recuperarCobranca">
                            <?= \Core\Csrf::input(); ?>
                            <input type="hidden" name="cobranca_id" value="<?= (int) $cobranca['COB_ID']; ?>">
                            <button type="submit" class="btn btn-outline-primary btn-block">Verificar pagamento</button>
                        </form>
                    <?php } ?>
                <?php }else{ ?>
                    <form method="post" action="<?= BASE_URL; ?>/index.php?url=financeiro/recuperarCobranca">
                        <?= \Core\Csrf::input(); ?>
                        <input type="hidden" name="cobranca_id" value="<?= (int) $cobranca['COB_ID']; ?>">
                        <button type="submit" class="btn btn-outline-primary btn-block">Gerar link de pagamento</button>
                    </form>
                <?php } ?>
            </div>
        </div>
        <?php if(!$linkObrigacaoValido){ ?><p class="text-muted mb-0 mt-2">Não foi possível gerar o link de pagamento. Você pode tentar novamente. Se o problema continuar, entre em contato com o suporte.</p><?php } ?>
    </div>
</div>
<?php } ?>



<div class="card mb-3">
    <div class="card-header">
        <h3 class="card-title"><?= !empty($emPrePago) ? 'Meu Plano Pré-Pago' : 'Minha Assinatura'; ?></h3>
    </div>
    <div class="card-body">
        <?php if (!empty($emPrePago)) { ?>
            <div class="row">
                <div class="col-md-4">
                    <small class="text-muted d-block">Plano contratado</small>
                    <strong><?= htmlspecialchars($nomePlanoAtual ?? '', ENT_QUOTES, 'UTF-8'); ?></strong>
                </div>
                <div class="col-md-4">
                    <small class="text-muted d-block">Status</small>
                    <strong><?= !empty($prePagoAtivo) ? 'Ativo' : 'Sem acesso para envio'; ?></strong>
                </div>
                <div class="col-md-4">
                    <small class="text-muted d-block">Cobrança</small>
                    <strong>Sem mensalidade</strong>
                </div>
            </div>
        <?php } elseif(!empty($assinaturaAtual)){ ?>
            <div class="row">
                <div class="col-md-2"><small class="text-muted d-block">Plano contratado</small><strong><?= htmlspecialchars($assinaturaAtual['PLA_Nome']); ?></strong></div>
                <div class="col-md-2"><small class="text-muted d-block">Ciclo</small><strong><?= htmlspecialchars($assinaturaAtual['ASS_Ciclo']); ?></strong></div>
                <div class="col-md-2"><small class="text-muted d-block">Valor</small><strong>R$ <?= number_format($assinaturaAtual['ASS_Valor'], 2, ',', '.'); ?></strong></div>
                <div class="col-md-2"><small class="text-muted d-block">Status</small><strong><?= ucfirst($assinaturaAtual['ASS_Status']); ?></strong></div>
                <div class="col-md-2"><small class="text-muted d-block">Próxima cobrança</small><strong><?= $assinaturaAtual['ASS_DataProximaCobranca'] ? date('d/m/Y', strtotime($assinaturaAtual['ASS_DataProximaCobranca'])) : '-'; ?></strong></div>
                <div class="col-md-2"><small class="text-muted d-block">Data de início</small><strong><?= $assinaturaAtual['ASS_DataInicio'] ? date('d/m/Y', strtotime($assinaturaAtual['ASS_DataInicio'])) : '-'; ?></strong></div>
            </div>
        <?php }else{ ?>
            <div class="alert alert-info mb-0">Você ainda não possui uma assinatura ativa.</div>
        <?php } ?>
    </div>
</div>

<?php if (!empty($previsaoExcedente)) { ?>
    <div class="card mb-3">
        <div class="card-header"><h3 class="card-title">Previsão da próxima cobrança</h3></div>
        <div class="card-body">
            <p class="mb-3">Vencimento previsto em <strong><?= date('d/m/Y', strtotime($previsaoExcedente['vencimento'])); ?></strong>.</p>
            <dl class="row mb-2">
                <dt class="col-sm-8">Valor do plano</dt>
                <dd class="col-sm-4">R$ <?= number_format($previsaoExcedente['base'] / 100, 2, ',', '.'); ?></dd>
                <dt class="col-sm-8">
                    Excedente de <?= htmlspecialchars($previsaoExcedente['competencia'], ENT_QUOTES, 'UTF-8'); ?>
                    (<?= number_format($previsaoExcedente['mensagens'], 0, ',', '.'); ?> mensagens)
                </dt>
                <dd class="col-sm-4">R$ <?= number_format($previsaoExcedente['centavos'] / 100, 2, ',', '.'); ?></dd>
                <dt class="col-sm-8">Total previsto antes de abatimentos</dt>
                <dd class="col-sm-4 font-weight-bold">R$ <?= number_format(($previsaoExcedente['base'] + $previsaoExcedente['centavos']) / 100, 2, ',', '.'); ?></dd>
            </dl>
            <p class="text-muted mb-0">O valor para pagamento aparecerá em Minhas Faturas após a emissão.</p>
        </div>
    </div>
<?php } ?>

<div class="card mb-3" id="cardMinhasFaturas">
    <div class="card-header d-flex align-items-center justify-content-between">
        <h3 class="card-title mb-0">Minhas Faturas</h3>

        <div class="d-flex align-items-center">
            <label for="faturasPerPage" class="mb-0 mr-2 text-muted small">Exibir:</label>
            <select id="faturasPerPage" class="form-control form-control-sm" style="width:auto;">
                <?php foreach([5, 10, 20, 50] as $opcaoPerPage){ ?>
                    <option value="<?= $opcaoPerPage; ?>" <?= ((int) ($faturasPerPageDefault ?? 5)) === $opcaoPerPage ? 'selected' : ''; ?>>
                        <?= $opcaoPerPage; ?>
                    </option>
                <?php } ?>
            </select>
        </div>
    </div>

    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-striped table-hover mb-0">
                <thead>
                    <tr>
                        <th>Vencimento</th>
                        <th>Valor</th>
                        <th>Status</th>
                        <th>Forma</th>
                        <th>Data pagamento</th>
                        <th>NFS-e</th>
                        <th>Documentos</th>
                        <th>Ações</th>
                    </tr>
                </thead>
                <tbody id="faturasTabelaCorpo">
                    <tr>
                        <td colspan="8" class="text-center text-muted py-4">Carregando faturas...</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

    <div class="card-footer d-flex flex-column flex-md-row align-items-md-center justify-content-between">
        <span id="faturasContador" class="text-muted small mb-2 mb-md-0">Carregando faturas...</span>

        <nav aria-label="Paginação de faturas">
            <ul class="pagination pagination-sm mb-0" id="faturasPaginacao"></ul>
        </nav>
    </div>
</div>

<?php if(
    !empty($excedente)
    &&
    $excedente['EXC_Mensagens'] > 0
){ ?>

    <div class="alert alert-info">

        <h5>

            Consumo Excedente

        </h5>

        <p class="mb-1">

            Mensagens excedentes:

            <strong>

                <?= number_format(
                    $excedente['EXC_Mensagens'],
                    0,
                    ',',
                    '.'
                ); ?>

            </strong>

        </p>

        <p class="mb-0">

            Valor acumulado:

            <strong>

                R$
                <?= number_format(
                    $excedente['EXC_ValorTotal'],
                    2,
                    ',',
                    '.'
                ); ?>

            </strong>

        </p>

    </div>

<?php } ?>



<div class="modal fade" id="modalConfirmacaoPagamentoAsaas" tabindex="-1" role="dialog" aria-labelledby="modalConfirmacaoPagamentoAsaasTitulo" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="modalConfirmacaoPagamentoAsaasTitulo">Pagamento seguro pelo Asaas</h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Fechar">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <div class="modal-body">
                <p>Você será direcionado para o ambiente seguro do Asaas para concluir o pagamento.</p>
                <p class="mb-0">Após o pagamento, esta tela será atualizada automaticamente assim que recebermos a confirmação.</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancelar</button>
                <button type="button" class="btn btn-success" id="btnConfirmarPagamentoAsaas">Ir para o pagamento</button>
            </div>
        </div>
    </div>
</div>

<?php if($assinaturaAtiva){ ?>
    <div class="mb-3">
        <button type="button" class="btn btn-outline-secondary btn-sm" id="btnMostrarPlanosFinanceiro">
            Ver planos / Alterar plano
        </button>
    </div>
<?php } ?>

<style>
.planos-carousel-wrapper {
    position: relative;
}

.planos-header-acoes {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: 0.25rem;
    margin-left: auto;
}

.planos-carousel {
    display: flex;
    flex-wrap: nowrap;
    gap: 1rem;
    overflow-x: auto;
    scroll-behavior: smooth;
    scroll-snap-type: x mandatory;
    padding-bottom: 0.5rem;
    scrollbar-width: thin;
}

.planos-carousel-item {
    flex: 0 0 calc((100% - 2rem) / 3);
    min-width: 280px;
    scroll-snap-align: start;
}

.planos-carousel-controle {
    width: 32px;
    height: 32px;
    border-radius: 50%;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    opacity: 0.92;
}

.planos-carousel-controle:disabled {
    opacity: 0.35;
    cursor: not-allowed;
}

@media (max-width: 991.98px) {
    .planos-carousel-item {
        flex-basis: calc((100% - 1rem) / 2);
    }
}

@media (max-width: 575.98px) {
    .planos-carousel-item {
        flex-basis: 100%;
        min-width: 100%;
    }

    .planos-header-acoes {
        gap: 0.1rem;
    }
}
</style>

<?php if (empty($emPrePago) && empty($ativacaoPrePago)) { ?>
<div class="card" id="cardPlanosFinanceiro" <?= $assinaturaAtiva ? 'style="display:none;"' : ''; ?>>

    <div class="card-header d-flex align-items-center justify-content-between">

        <h3 class="card-title mb-0">
            Planos disponíveis
        </h3>

        <div class="planos-header-acoes">
            <button type="button" class="btn btn-light btn-sm shadow-sm planos-carousel-controle" id="btnPlanosAnterior" aria-label="Plano anterior">
                <i class="fas fa-chevron-left"></i>
            </button>

            <button type="button" class="btn btn-light btn-sm shadow-sm planos-carousel-controle" id="btnPlanosProximo" aria-label="Próximo plano">
                <i class="fas fa-chevron-right"></i>
            </button>

            <?php if($assinaturaAtiva){ ?>
                <button type="button" class="btn btn-tool text-muted ml-2" id="btnFecharPlanosFinanceiro" aria-label="Fechar planos">
                    <i class="fas fa-times"></i>
                    <span class="d-none d-sm-inline ml-1">Fechar</span>
                </button>
            <?php } ?>
        </div>

    </div>

    <div class="card-body">

        <div class="planos-carousel-wrapper">
            <div class="planos-carousel" id="planosCarouselFinanceiro">

            <?php foreach($planos as $plano){ ?>

                <?php
                $numerosAtivosPlano =
                    (int) ($numerosAtivos ?? 0);

                $limiteNumerosPlano =
                    (int) $plano['PLA_LimiteNumeros'];

                $planoIncompativelNumeros =
                    $numerosAtivosPlano
                    >
                    $limiteNumerosPlano;

                $valorMensalPlano = valorPlanoCicloFinanceiro($plano, 'mensal');
                $valorTrimestralPlano = valorPlanoCicloFinanceiro($plano, 'trimestral');
                $valorSemestralPlano = valorPlanoCicloFinanceiro($plano, 'semestral');
                $valorAnualPlano = valorPlanoCicloFinanceiro($plano, 'anual');
                $ofertasCiclosPlano = $ofertasPlanos[(int) $plano['PLA_ID']] ?? [];
                $ofertaMensalPlano = $ofertasCiclosPlano['mensal'] ?? [
                    'elegivel' => false,
                    'valor_normal_centavos' => (int) round($valorMensalPlano * 100),
                    'desconto_inicial_centavos' => 0,
                    'primeiro_pagamento_centavos' => (int) round($valorMensalPlano * 100)
                ];
                ?>

                <div class="planos-carousel-item mb-3">

                    <div class="card h-100">

                        <div class="card-body text-center">

                            <h4>
                                <?= htmlspecialchars($plano['PLA_Nome']); ?>
                            </h4>

                            <div class="preco-promocional-plano" <?= empty($ofertaMensalPlano['elegivel']) ? 'style="display:none;"' : ''; ?>>
                                <h2 class="text-success mb-0">
                                    R$ <span class="valor-primeiro-pagamento"><?= number_format($ofertaMensalPlano['primeiro_pagamento_centavos'] / 100, 2, ',', '.'); ?></span>
                                </h2>
                                <p class="font-weight-bold mb-1">na primeira cobrança</p>
                                <p class="text-muted small mb-1">Inclui R$ <span class="valor-desconto-boas-vindas"><?= number_format($ofertaMensalPlano['desconto_inicial_centavos'] / 100, 2, ',', '.'); ?></span> de desconto: 50% da primeira mensalidade.</p>
                                <p class="mb-3">Renovação: <strong>R$ <span class="valor-plano-ciclo"><?= number_format($ofertaMensalPlano['valor_normal_centavos'] / 100, 2, ',', '.'); ?></span><span class="periodicidade-plano">/mês</span></strong></p>
                            </div>

                            <div class="preco-normal-plano" <?= !empty($ofertaMensalPlano['elegivel']) ? 'style="display:none;"' : ''; ?>>
                                <h2 class="text-success">
                                    R$ <span class="valor-plano-ciclo"><?= number_format($ofertaMensalPlano['valor_normal_centavos'] / 100, 2, ',', '.'); ?></span><small class="periodicidade-plano">/mês</small>
                                </h2>
                            </div>

                            <p>
                                <i class="fab fa-whatsapp text-success"></i>
                                <?= $plano['PLA_LimiteNumeros']; ?>
                                número(s) WhatsApp
                            </p>

                            <p>
                                <i class="fas fa-user text-info"></i>
                                <?= $plano['PLA_LimiteUsuarios']; ?>
                                usuário(s)
                            </p>

                            <p>
                                <i class="fas fa-paper-plane text-primary"></i>
                                <?= number_format(
                                    $plano['PLA_LimiteMensagens'],
                                    0,
                                    ',',
                                    '.'
                                ); ?>
                                mensagens/mês
                            </p>

                            <p class="text-muted small">
                                Excedente:
                                R$ <?= number_format(
                                    $plano['PLA_ValorMensagemExcedente'],
                                    4,
                                    ',',
                                    '.'
                                ); ?>
                                por mensagem adicional
                            </p>

                            <?php if($planoIncompativelNumeros){ ?>

                                <div class="alert alert-warning small">
                                    Plano incompatível com sua utilização atual.
                                    Reduza para no máximo
                                    <?= $limiteNumerosPlano; ?>
                                    número(s) conectado(s).
                                    Atualmente sua conta possui
                                    <?= $numerosAtivosPlano; ?>
                                    número(s) conectado(s).
                                </div>

                            <?php } ?>

                            <form
                            method="post"
                            action="<?= BASE_URL; ?>/index.php?url=financeiro/escolherPlano"
                            class="form-escolher-plano"
                            >

                                <input
                                type="hidden"
                                name="plano"
                                value="<?= $plano['PLA_ID']; ?>"
                                >

                                <div class="form-group text-left">
                                    <label>Ciclo de cobrança</label>
                                    <select
                                    name="ciclo"
                                    class="form-control select-ciclo-plano"
                                    data-mensal="<?= $valorMensalPlano; ?>"
                                    data-trimestral="<?= $valorTrimestralPlano; ?>"
                                    data-semestral="<?= $valorSemestralPlano; ?>"
                                    data-anual="<?= $valorAnualPlano; ?>"
                                    <?php foreach($ofertasCiclosPlano as $cicloOferta => $ofertaCiclo){ ?>
                                        data-<?= htmlspecialchars($cicloOferta, ENT_QUOTES, 'UTF-8'); ?>-primeiro="<?= number_format($ofertaCiclo['primeiro_pagamento_centavos'] / 100, 2, '.', ''); ?>"
                                        data-<?= htmlspecialchars($cicloOferta, ENT_QUOTES, 'UTF-8'); ?>-desconto="<?= number_format($ofertaCiclo['desconto_inicial_centavos'] / 100, 2, '.', ''); ?>"
                                        data-<?= htmlspecialchars($cicloOferta, ENT_QUOTES, 'UTF-8'); ?>-elegivel="<?= !empty($ofertaCiclo['elegivel']) ? '1' : '0'; ?>"
                                    <?php } ?>
                                    >
                                        <option value="mensal">Mensal</option>
                                        <option value="trimestral">Trimestral</option>
                                        <option value="semestral">Semestral</option>
                                        <option value="anual">Anual</option>
                                    </select>
                                </div>

                                <button
                                type="submit"
                                class="btn btn-success btn-block"
                                <?= $planoIncompativelNumeros ? 'disabled' : ''; ?>
                                >
                                    Escolher plano
                                </button>

                            </form>

                        </div>

                    </div>

                </div>

            <?php } ?>

            </div>
        </div>

    </div>

</div>

<?php } ?>

<script>
document.addEventListener('DOMContentLoaded', function(){
    const btnMostrarPlanos = document.getElementById('btnMostrarPlanosFinanceiro');
    const btnFecharPlanos = document.getElementById('btnFecharPlanosFinanceiro');
    const cardPlanos = document.getElementById('cardPlanosFinanceiro');
    const planosCarousel = document.getElementById('planosCarouselFinanceiro');
    const btnPlanosAnterior = document.getElementById('btnPlanosAnterior');
    const btnPlanosProximo = document.getElementById('btnPlanosProximo');
    const faturasTabelaCorpo = document.getElementById('faturasTabelaCorpo');
    const faturasPaginacao = document.getElementById('faturasPaginacao');
    const faturasContador = document.getElementById('faturasContador');
    const faturasPerPage = document.getElementById('faturasPerPage');
    const modalConfirmacaoPagamento = document.getElementById('modalConfirmacaoPagamentoAsaas');
    const btnConfirmarPagamento = document.getElementById('btnConfirmarPagamentoAsaas');
    let faturasRequest = null;
    let linkPagamentoSelecionado = '';
    let pagamentoEmAbertura = false;

    function carregarFaturas(pagina){
        if(!faturasTabelaCorpo || !faturasPaginacao || !faturasContador || !faturasPerPage || !window.jQuery){
            return;
        }

        const perPage = parseInt(faturasPerPage.value, 10) || 5;

        if(faturasRequest){
            faturasRequest.abort();
        }

        faturasTabelaCorpo.innerHTML = '<tr><td colspan="8" class="text-center text-muted py-4">Carregando faturas...</td></tr>';
        faturasContador.textContent = 'Carregando faturas...';

        faturasRequest = window.jQuery.ajax({
            url: '<?= BASE_URL; ?>/index.php?url=financeiro/faturasAjax',
            method: 'GET',
            dataType: 'json',
            data: {
                page: pagina || 1,
                per_page: perPage
            }
        })
        .done(function(resposta){
            if(!resposta || !resposta.sucesso){
                faturasTabelaCorpo.innerHTML = '<tr><td colspan="8" class="text-center text-danger py-4">Não foi possível carregar as faturas.</td></tr>';
                faturasPaginacao.innerHTML = '';
                faturasContador.textContent = 'Erro ao carregar faturas';
                return;
            }

            faturasTabelaCorpo.innerHTML = resposta.html || '';
            faturasPaginacao.innerHTML = resposta.paginacao_html || '';
            faturasContador.textContent = resposta.contador_html || '';
        })
        .fail(function(xhr, status){
            if(status === 'abort'){
                return;
            }

            faturasTabelaCorpo.innerHTML = '<tr><td colspan="8" class="text-center text-danger py-4">Não foi possível carregar as faturas.</td></tr>';
            faturasPaginacao.innerHTML = '';
            faturasContador.textContent = 'Erro ao carregar faturas';
        })
        .always(function(){
            faturasRequest = null;
        });
    }

    if(faturasPerPage){
        faturasPerPage.addEventListener('change', function(){
            carregarFaturas(1);
        });
    }

    if(faturasPaginacao){
        faturasPaginacao.addEventListener('click', function(event){
            const link = event.target.closest('.pagina-faturas');

            if(!link){
                return;
            }

            event.preventDefault();
            carregarFaturas(parseInt(link.dataset.page, 10) || 1);
        });
    }

    if(faturasTabelaCorpo){
        faturasTabelaCorpo.addEventListener('click', function(event){
            const botaoPagamento = event.target.closest('.btn-pagar-agora');

            if(!botaoPagamento || pagamentoEmAbertura){
                return;
            }

            event.preventDefault();
            linkPagamentoSelecionado = botaoPagamento.dataset.linkPagamento || '';

            if(!linkPagamentoSelecionado || !modalConfirmacaoPagamento || !window.jQuery){
                return;
            }

            if(btnConfirmarPagamento){
                btnConfirmarPagamento.disabled = false;
            }

            window.jQuery(modalConfirmacaoPagamento).modal('show');
        });
    }

    document.addEventListener('click', function(event){
        const botaoPagamento = event.target.closest('.btn-pagar-agora');
        if(!botaoPagamento || (faturasTabelaCorpo && faturasTabelaCorpo.contains(botaoPagamento)) || pagamentoEmAbertura){ return; }
        event.preventDefault();
        linkPagamentoSelecionado = botaoPagamento.dataset.linkPagamento || '';
        if(linkPagamentoSelecionado && modalConfirmacaoPagamento && window.jQuery){ window.jQuery(modalConfirmacaoPagamento).modal('show'); }
    });

    if(btnConfirmarPagamento){
        btnConfirmarPagamento.addEventListener('click', function(){
            if(!linkPagamentoSelecionado || pagamentoEmAbertura){
                return;
            }

            pagamentoEmAbertura = true;
            btnConfirmarPagamento.disabled = true;

            window.open(linkPagamentoSelecionado, '_blank', 'noopener,noreferrer');

            if(modalConfirmacaoPagamento && window.jQuery){
                window.jQuery(modalConfirmacaoPagamento).modal('hide');
            }

            setTimeout(function(){
                pagamentoEmAbertura = false;
                btnConfirmarPagamento.disabled = false;
            }, 1000);
        });
    }

    if(modalConfirmacaoPagamento && window.jQuery){
        window.jQuery(modalConfirmacaoPagamento).on('hidden.bs.modal', function(){
            linkPagamentoSelecionado = '';
        });
    }

    carregarFaturas(1);

    function atualizarControlesPlanos(){
        if(!planosCarousel || !btnPlanosAnterior || !btnPlanosProximo){
            return;
        }

        const maxScroll = planosCarousel.scrollWidth - planosCarousel.clientWidth;
        const deveExibirControles = maxScroll > 2;

        btnPlanosAnterior.style.display = deveExibirControles ? 'flex' : 'none';
        btnPlanosProximo.style.display = deveExibirControles ? 'flex' : 'none';
        btnPlanosAnterior.disabled = planosCarousel.scrollLeft <= 2;
        btnPlanosProximo.disabled = planosCarousel.scrollLeft >= (maxScroll - 2);
    }

    function rolarPlanos(direcao){
        if(!planosCarousel){
            return;
        }

        const item = planosCarousel.querySelector('.planos-carousel-item');
        const deslocamento = item ? item.getBoundingClientRect().width + 16 : planosCarousel.clientWidth;

        planosCarousel.scrollBy({
            left: direcao * deslocamento,
            behavior: 'smooth'
        });
    }

    if(btnMostrarPlanos && cardPlanos){
        btnMostrarPlanos.addEventListener('click', function(){
            btnMostrarPlanos.style.display = 'none';

            if(window.jQuery){
                window.jQuery(cardPlanos)
                    .stop(true, true)
                    .slideDown(250, atualizarControlesPlanos);
            }else{
                cardPlanos.style.display = '';
                atualizarControlesPlanos();
            }
        });
    }

    if(btnFecharPlanos && cardPlanos){
        btnFecharPlanos.addEventListener('click', function(){
            if(window.jQuery){
                window.jQuery(cardPlanos)
                    .stop(true, true)
                    .slideUp(250, function(){
                        if(btnMostrarPlanos){
                            btnMostrarPlanos.style.display = '';
                        }
                    });
            }else{
                cardPlanos.style.display = 'none';

                if(btnMostrarPlanos){
                    btnMostrarPlanos.style.display = '';
                }
            }
        });
    }

    if(btnPlanosAnterior){
        btnPlanosAnterior.addEventListener('click', function(){
            rolarPlanos(-1);
        });
    }

    if(btnPlanosProximo){
        btnPlanosProximo.addEventListener('click', function(){
            rolarPlanos(1);
        });
    }

    if(planosCarousel){
        planosCarousel.addEventListener('scroll', function(){
            window.requestAnimationFrame(atualizarControlesPlanos);
        });
    }

    window.addEventListener('resize', atualizarControlesPlanos);
    atualizarControlesPlanos();

    document.querySelectorAll('.form-escolher-plano').forEach(function(form){
        form.addEventListener('submit', function(event){
            if(form.dataset.enviando === 'S'){
                event.preventDefault();
                return false;
            }

            form.dataset.enviando = 'S';

            const botao = form.querySelector('button[type="submit"]');

            if(botao){
                botao.disabled = true;
                botao.dataset.textoOriginal = botao.textContent;
                botao.textContent = 'Processando...';
            }
        });
    });

    document.querySelectorAll('.select-ciclo-plano').forEach(function(select){
        select.addEventListener('change', function(){
            const card = select.closest('.card-body');
            const valor = parseFloat(select.dataset[select.value] || '0');
            const primeiro = parseFloat(select.dataset[select.value + 'Primeiro'] || String(valor));
            const desconto = parseFloat(select.dataset[select.value + 'Desconto'] || '0');
            const elegivel = select.dataset[select.value + 'Elegivel'] === '1';
            const periodicidades = {mensal: '/mês', trimestral: '/trimestre', semestral: '/semestre', anual: '/ano'};

            if(card){
                card.querySelectorAll('.valor-plano-ciclo').forEach(function(alvo){
                    alvo.textContent = valor.toLocaleString('pt-BR', {
                        minimumFractionDigits: 2,
                        maximumFractionDigits: 2
                    });
                });
                card.querySelectorAll('.periodicidade-plano').forEach(function(alvo){
                    alvo.textContent = periodicidades[select.value] || '';
                });
                const alvoPrimeiro = card.querySelector('.valor-primeiro-pagamento');
                if(alvoPrimeiro){
                    alvoPrimeiro.textContent = primeiro.toLocaleString('pt-BR', {
                        minimumFractionDigits: 2,
                        maximumFractionDigits: 2
                    });
                }
                const alvoDesconto = card.querySelector('.valor-desconto-boas-vindas');
                if(alvoDesconto){
                    alvoDesconto.textContent = desconto.toLocaleString('pt-BR', {
                        minimumFractionDigits: 2,
                        maximumFractionDigits: 2
                    });
                }
                const promocional = card.querySelector('.preco-promocional-plano');
                const normal = card.querySelector('.preco-normal-plano');
                if(promocional){ promocional.style.display = elegivel ? '' : 'none'; }
                if(normal){ normal.style.display = elegivel ? 'none' : ''; }
            }
        });
    });
});
</script>
