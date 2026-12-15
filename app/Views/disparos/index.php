<?php
$adminMode = !empty($adminMode);
$limitePlanoDisparador = isset($clientePlano['PLA_LimiteMensagens']) ? (int) $clientePlano['PLA_LimiteMensagens'] : null;
$mensagensUsadasDisparador = isset($consumoMes['CMS_Mensagens']) ? (int) $consumoMes['CMS_Mensagens'] : 0;
$mensagensDisponiveisDisparador = $limitePlanoDisparador !== null ? max(0, $limitePlanoDisparador - $mensagensUsadasDisparador) : null;
$limiteMetaLabel = \Services\MetaService::formatarLimiteConversasMeta($metaContaLimite['MTA_MessagingLimit'] ?? null);
$avisoLimiteMeta = \Services\MetaService::avisoDesatualizacaoMeta($metaContaLimite['MTA_UltimaVerificacao'] ?? null);
$diagnosticosMetaEnvio = [];
foreach(($contas ?? []) as $contaMetaDiagnostico){
    $diagnosticosMetaEnvio[(int) $contaMetaDiagnostico['MTA_ID']] = \Services\MetaHealthService::consultarConta($contaMetaDiagnostico);
}
$metaAlertaContainerId = 'metaSendHealthAlertDisparo';
?>
<div class="mb-3 d-flex flex-wrap align-items-center justify-content-between">
    <div class="btn-group mb-2 mb-md-0" role="group" aria-label="Navegação de disparos">
        <a href="<?= BASE_URL; ?>/index.php?url=disparo" class="btn btn-primary">
            <i class="fas fa-paper-plane"></i> Novo Disparo
        </a>
        <?php if(!$adminMode){ ?>
        <a href="<?= BASE_URL; ?>/index.php?url=disparo/historico" class="btn btn-outline-primary">
            <i class="fas fa-history"></i> Histórico de Disparos
        </a>
        <?php } ?>
    </div>
</div>

<div class="row mb-3">
    <div class="col-md-6">
        <div class="callout callout-info h-100 mb-0">
            <?php if($adminMode){ ?>
            <h5>Envio administrativo</h5>
            <p class="mb-1">Selecione uma conta Meta ativa e envie o template diretamente para os números informados.</p>
            <small class="text-muted">O envio será registrado no cliente proprietário da conta Meta selecionada.</small>
            <?php }else{ ?>
            <h5>Plano Disparador</h5>
            <?php if($mensagensDisponiveisDisparador !== null){ ?>
                <p class="mb-1">Você possui <?= number_format($mensagensDisponiveisDisparador, 0, ',', '.'); ?> mensagens disponíveis neste ciclo.</p>
            <?php }else{ ?>
                <p class="mb-1">Consulte seu plano no Disparador para acompanhar a franquia comercial de mensagens.</p>
            <?php } ?>
            <small class="text-muted">Este limite faz parte do plano contratado no Disparador e considera mensagens processadas pela plataforma.</small>
            <?php } ?>
        </div>
    </div>
    <div class="col-md-6">
        <div class="callout callout-warning h-100 mb-0">
            <h5>Limite de conversas da Meta</h5>
            <p class="mb-1">Limite atualmente informado pela Meta: <?= htmlspecialchars($limiteMetaLabel, ENT_QUOTES, 'UTF-8'); ?></p>
            <small>Este limite é controlado exclusivamente pela Meta e é diferente da quantidade de mensagens do seu plano.</small>
            <?php if(!empty($avisoLimiteMeta)){ ?><br><small class="text-muted"><?= htmlspecialchars($avisoLimiteMeta, ENT_QUOTES, 'UTF-8'); ?></small><?php } ?>
        </div>
    </div>
</div>

<?php require dirname(__DIR__) . '/components/meta_costs_notice.php'; ?>

<?php require dirname(__DIR__) . '/components/meta_send_block_alert.php'; ?>

<div class="card">
    <div class="card-header">
        <h3 class="card-title">Novo Disparo</h3>
    </div>

    <div class="card-body">
        <form
            method="POST"
            id="formDisparo"
            action="<?= BASE_URL; ?>/index.php?url=disparo/enviar"
        >
            <?= \Core\Csrf::input(); ?>

            <div class="row">
                <div class="col-md-6 <?= $adminMode ? 'col-xl-6' : 'col-xl-3'; ?>">
                    <div class="form-group">
                        <label>Conta Meta</label>

                        <select
                            name="meta"
                            id="meta"
                            class="form-control"
                            required
                        >
                            <?php $totalContas = count($contas); ?>

                            <?php if($totalContas > 1){ ?>
                                <option value="">Selecione</option>
                            <?php } ?>

                            <?php foreach($contas as $conta){ ?>
                                <option
                                    value="<?= $conta['MTA_ID']; ?>"
                                    <?= $totalContas == 1 ? 'selected' : ''; ?>
                                >
                                    <?= htmlspecialchars($conta['MTA_Nome'] . ($adminMode && !empty($conta['CLI_Nome']) ? ' — ' . $conta['CLI_Nome'] : ''), ENT_QUOTES, 'UTF-8'); ?>
                                </option>
                            <?php } ?>
                        </select>
                    </div>
                </div>

                <div class="col-md-6 <?= $adminMode ? 'col-xl-6' : 'col-xl-3'; ?>">
                    <div class="form-group">
                        <label>Template</label>

                        <select
                            name="template"
                            id="template"
                            class="form-control"
                            required
                            disabled
                        >
                            <option value="">Selecione primeiro a Conta Meta</option>
                        </select>
                    </div>
                </div>

                <?php if(!$adminMode){ ?>
                <div class="col-md-6 col-xl-3">
                    <div class="form-group">
                        <label>Lista de Contatos</label>

                        <select
                            name="lista_id"
                            id="listaContatosDisparo"
                            class="form-control"
                        >
                            <option value="" data-total="0">Nenhuma lista</option>

                            <?php foreach(($listasContatos ?? []) as $lista){ ?>
                                <option
                                    value="<?= (int) $lista['LST_ID']; ?>"
                                    data-total="<?= (int) ($lista['total_contatos'] ?? 0); ?>"
                                >
                                    <?= htmlspecialchars($lista['LST_Nome']); ?> (<?= (int) ($lista['total_contatos'] ?? 0); ?> contatos)
                                </option>
                            <?php } ?>
                        </select>
                    </div>
                </div>
                <div class="col-md-6 col-xl-3">
                    <div class="form-group">
                        <label>Etiquetas (opcional)</label>
                        <select id="etiquetasDisparo" class="form-control" multiple size="3">
                            <?php foreach (($etiquetasDisparo ?? []) as $etiqueta) { ?>
                                <option value="<?= (int) $etiqueta['ETQ_ID']; ?>"><?= htmlspecialchars($etiqueta['ETQ_Nome'], ENT_QUOTES, 'UTF-8'); ?></option>
                            <?php } ?>
                        </select>
                        <label class="mt-2" for="modoEtiquetasDisparo">Como usar as etiquetas</label>
                        <select id="modoEtiquetasDisparo" class="form-control form-control-sm" aria-describedby="ajudaSegmentacaoDisparo" disabled>
                            <option value="">Selecione</option>
                            <option value="incluir">Enviar apenas para contatos com as etiquetas selecionadas</option>
                            <option value="excluir">Excluir da lista os contatos com as etiquetas selecionadas</option>
                        </select>
                        <small id="ajudaSegmentacaoDisparo" class="text-muted">Selecione uma lista ou etiquetas.</small>
                        <div id="areaOperadorEtiquetasDisparo" style="display:none" class="mt-2">
                            <select id="operadorEtiquetasDisparo" class="form-control form-control-sm" aria-label="Correspondência das etiquetas">
                                <option value="OR">Qualquer etiqueta selecionada</option>
                                <option value="AND">Todas as etiquetas selecionadas</option>
                            </select>
                        </div>
                    </div>
                </div>
                <?php } ?>
            </div>


            <div
                id="areaProgressoDisparo"
                style="display:none;"
                class="mb-3"
            >
                <strong id="textoProgressoDisparo">Preparando envio...</strong>

                <div class="progress mt-2">
                    <div
                        id="barraProgressoDisparo"
                        class="progress-bar progress-bar-striped progress-bar-animated bg-success"
                        style="width:0%"
                    >
                        0%
                    </div>
                </div>
            </div>

            <div id="resumoFinalDisparo"></div>

            <div class="row mt-3 align-items-stretch">
                <div class="col-lg-6 col-md-6 col-12 mb-3">
                    <div id="previewTemplateDisparo" class="h-100">
                        <div class="card card-outline card-success h-100 mb-0">
                            <div class="card-header">
                                <h3 class="card-title">Prévia da mensagem</h3>
                            </div>

                            <div class="card-body d-flex">
                                <div
                                    id="conteudoPreviewTemplateDisparo"
                                    class="disparo-preview-box flex-fill"
                                >
                                    <div class="text-center text-muted py-5">
                                        <i class="fas fa-file-alt fa-3x mb-3"></i>
                                        <h5>Preview da mensagem</h5>
                                        <p>Selecione um template para exibir a prévia.</p>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="col-lg-6 col-md-6 col-12 mb-3">
                    <div id="painelEdicaoDisparo" class="h-100">
                        <div class="form-group h-100 d-flex flex-column">
                            <label>Número(s) Destino</label>

                            <textarea
                                name="numeros"
                                id="numerosDestino"
                                class="form-control disparo-numeros-box flex-fill"
                                rows="7"
                                placeholder="(41) 99999-9999&#10;(41) 98888-8888"
                            ></textarea>

                            <small
                                id="dicaFormatosNumerosDestino"
                                class="text-muted d-block mt-1"
                            >
                                Você pode selecionar uma lista, etiquetas ou informar números manualmente. Ex.: 41999990000, (41) 99999-0000 ou +55 41 99999-0000.
                            </small>

                            <small
                                id="contadorNumerosDestino"
                                class="text-muted d-block mt-1"
                            >
                                Números identificados: 0
                            </small>

                            <small
                                id="ajudaNumerosDestino"
                                class="text-muted d-block mt-2"
                            >
                                <strong>Formato esperado:</strong><br>
                                Número
                                <br><br>
                                <strong>Exemplo:</strong><br>
                                (41) 99999-9999<br>
                                (41) 98888-8888
                            </small>

                            <div class="mt-3">
                                <button
                                    type="submit"
                                    id="btnEnviarDisparo"
                                    class="btn btn-success"
                                >
                                    <i class="fas fa-paper-plane"></i>
                                    Enviar Template
                                </button>
                            </div>
                        </div>
                    </div>

                    <div
                        id="painelExecucaoDisparo"
                        style="display:none;"
                    >
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <h5 class="mb-0">Status dos Envios</h5>

                            <button
                                type="button"
                                id="btnPararDisparo"
                                class="btn btn-danger btn-sm"
                            >
                                <i class="fas fa-stop"></i>
                                Parar envio
                            </button>
                        </div>

                        <div
                            id="boxStatusNumeros"
                            class="status-envios-box"
                        >
                            <table class="table table-sm table-bordered mb-0 tabela-status-disparo">
                                <thead>
                                    <tr>
                                        <th class="col-numero-disparo">Número</th>
                                        <th class="col-status-disparo">Status</th>
                                        <th>Motivo</th>
                                        <th class="col-detalhes-disparo">Detalhes</th>
                                    </tr>
                                </thead>

                                <tbody id="listaStatusNumeros"></tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </form>
    </div>
</div>

<div
    class="modal fade"
    id="modalDetalhesDisparo"
    tabindex="-1"
    role="dialog"
    aria-hidden="true"
>
    <div
        class="modal-dialog modal-lg"
        role="document"
    >
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Detalhes técnicos do envio</h5>

                <button
                    type="button"
                    class="close"
                    data-dismiss="modal"
                    aria-label="Fechar"
                >
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>

            <div class="modal-body">
                <div class="row mb-3">
                    <div class="col-md-4">
                        <small class="text-muted d-block">Número</small>
                        <strong id="detalheDisparoNumero">-</strong>
                    </div>

                    <div class="col-md-4">
                        <small class="text-muted d-block">Status</small>
                        <strong id="detalheDisparoStatus">-</strong>
                    </div>

                    <div class="col-md-4">
                        <small class="text-muted d-block">Mensagem</small>
                        <strong id="detalheDisparoMensagem" class="d-block text-break">-</strong>
                    </div>
                </div>

                <div class="form-group mb-0">
                    <label for="detalheDisparoJson">JSON técnico completo</label>

                    <textarea
                        id="detalheDisparoJson"
                        class="form-control"
                        rows="16"
                        readonly
                    ></textarea>

                    <small class="form-text text-muted">
                        Use este conteúdo para analisar payload, retorno da Meta/API e erros técnicos.
                    </small>
                </div>
            </div>

            <div class="modal-footer">
                <button
                    type="button"
                    id="btnCopiarDetalhesDisparo"
                    class="btn btn-outline-primary"
                >
                    <i class="fas fa-copy"></i>
                    Copiar detalhes
                </button>

                <button
                    type="button"
                    class="btn btn-secondary"
                    data-dismiss="modal"
                >
                    Fechar
                </button>
            </div>
        </div>
    </div>
</div>

<script>
window.TEMPLATES_DISPARO = <?= json_encode($templates, JSON_UNESCAPED_UNICODE); ?>;
window.TOTAL_CONTAS_META = <?= count($contas); ?>;

document.addEventListener('DOMContentLoaded', function(){
    var seletorConta = document.getElementById('meta');
    if(!seletorConta || !window.DisparadorMetaHealth){ return; }

    function atualizarAlertaMetaDisparo(){
        window.DisparadorMetaHealth.exibirParaConta('metaSendHealthAlertDisparo', seletorConta.value);
    }

    seletorConta.addEventListener('change', atualizarAlertaMetaDisparo);
    atualizarAlertaMetaDisparo();
});
</script>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const lista = document.getElementById('listaContatosDisparo');
    const etiquetas = document.getElementById('etiquetasDisparo');
    const ajuda = document.getElementById('ajudaSegmentacaoDisparo');
    const modo = document.getElementById('modoEtiquetasDisparo');
    if (!lista || !etiquetas || !ajuda || !modo) return;
    function atualizarAjuda() {
        const temLista = !!lista.value;
        const temEtiquetas = etiquetas.selectedOptions.length > 0;
        modo.disabled = !temEtiquetas;
        modo.required = temEtiquetas;
        if (!temEtiquetas) modo.value = '';
        if (modo.value === 'excluir') {
            ajuda.textContent = 'A exclusão vale para os contatos da lista. Os números digitados manualmente são incluídos separadamente.';
            return;
        }
        if (temEtiquetas && !modo.value) {
            ajuda.textContent = 'Selecione como usar as etiquetas.';
            return;
        }
        ajuda.textContent = temLista ? (temEtiquetas ? 'Apenas contatos da lista com as etiquetas selecionadas.' : 'Todos os contatos ativos da lista.') : (temEtiquetas ? 'Contatos com as etiquetas selecionadas.' : 'Selecione uma lista ou etiquetas.');
    }
    $(lista).add(etiquetas).add(modo).on('change', atualizarAjuda);
    atualizarAjuda();
});
</script>
