<?php
$limitePlanoDisparador = isset($clientePlano['PLA_LimiteMensagens']) ? (int) $clientePlano['PLA_LimiteMensagens'] : null;
$mensagensUsadasDisparador = isset($consumoMes['CMS_Mensagens']) ? (int) $consumoMes['CMS_Mensagens'] : 0;
$mensagensDisponiveisDisparador = $limitePlanoDisparador !== null ? max(0, $limitePlanoDisparador - $mensagensUsadasDisparador) : null;
$limiteMetaLabel = \Services\MetaService::formatarLimiteConversasMeta($metaContaLimite['MTA_MessagingLimit'] ?? null);
$avisoLimiteMeta = \Services\MetaService::avisoDesatualizacaoMeta($metaContaLimite['MTA_UltimaVerificacao'] ?? null);
$diagnosticosMetaEnvio = [];
foreach(($contasMeta ?? []) as $contaMetaDiagnostico){
    $diagnosticosMetaEnvio[(int) $contaMetaDiagnostico['MTA_ID']] = \Services\MetaHealthService::consultarConta($contaMetaDiagnostico);
}
$metaAlertaContainerId = 'metaSendHealthAlertCampanha';
?>
<div class="mb-3">

    <button
    type="button"
    class="btn btn-outline-info btn-sm"
    id="btnAjudaVariaveis"
    >
        <i class="fas fa-question-circle"></i>
        Como usar variáveis
    </button>

</div>

<div
class="alert alert-info"
id="cardAjudaVariaveis"
style="display:none;"
>

    <h5>
        <i class="fas fa-info-circle"></i>
        Como usar as variáveis
    </h5>

    <p>
        As variáveis do template são os campos que aparecem como
        <strong>{{1}}</strong>, <strong>{{2}}</strong>, <strong>{{3}}</strong>.
    </p>

    <p>
        Ao criar a campanha, escolha qual coluna da sua planilha será usada em cada variável.
    </p>

    <p>
        Exemplo:
    </p>

    <ul>
        <li><strong>{{1}}</strong> → Nome</li>
        <li><strong>{{2}}</strong> → Valor</li>
        <li><strong>{{3}}</strong> → Vencimento</li>
    </ul>

    <p class="mb-0">
        Se sua planilha tiver as colunas Nome, Telefone, Valor e Vencimento,
        o sistema usará esses dados automaticamente para cada contato.
    </p>

</div>

<div class="row mb-3">
    <div class="col-md-6">
        <div class="callout callout-info h-100 mb-0">
            <h5>Plano Disparador</h5>
            <?php if($mensagensDisponiveisDisparador !== null){ ?>
                <p class="mb-1">Você possui <?= number_format($mensagensDisponiveisDisparador, 0, ',', '.'); ?> mensagens disponíveis neste ciclo.</p>
            <?php }else{ ?>
                <p class="mb-1">Consulte seu plano no Disparador para acompanhar a franquia comercial de mensagens.</p>
            <?php } ?>
            <small class="text-muted">Este limite faz parte do plano contratado no Disparador e considera mensagens processadas pela plataforma.</small>
        </div>
    </div>
    <div class="col-md-6">
        <div class="callout callout-warning h-100 mb-0">
            <h5>Limite de conversas da Meta</h5>
            <p class="mb-1">Limite atualmente informado pela Meta: <?= htmlspecialchars($limiteMetaLabel, ENT_QUOTES, 'UTF-8'); ?></p>
            <small>Este limite é controlado exclusivamente pela Meta e é diferente da quantidade de mensagens do seu plano.</small><br><small>A aprovação e o processamento dos envios também dependem das regras e limites aplicados pela Meta.</small>
            <?php if(!empty($avisoLimiteMeta)){ ?><br><small class="text-muted"><?= htmlspecialchars($avisoLimiteMeta, ENT_QUOTES, 'UTF-8'); ?></small><?php } ?>
        </div>
    </div>
</div>

<?php require dirname(__DIR__) . '/components/meta_costs_notice.php'; ?>

<?php require dirname(__DIR__) . '/components/meta_send_block_alert.php'; ?>

<div class="card">

    <div class="card-header">

        <button
        class="btn btn-success"
        id="btnNovaCampanha"
        data-toggle="modal"
        data-target="#modalCampanha"
        >

            Nova Campanha

        </button>

        <?php if ($gruposDisponiveis || $arquivamentoDisponivel) { ?>
            <form class="form-inline mt-2" method="get" action="<?= BASE_URL; ?>/index.php">
                <input type="hidden" name="url" value="campanha">
                <?php if ($gruposDisponiveis) { ?>
                    <label for="filtroGrupoCampanha" class="mr-2">Grupo</label>
                    <select class="form-control mr-2" name="grupo" id="filtroGrupoCampanha">
                        <option value="">Todos os grupos</option>
                        <option value="sem" <?= $filtroGrupo === 'sem' ? 'selected' : ''; ?>>Sem grupo</option>
                        <?php foreach ($grupos as $grupo) {
                            $opcao = 'nome:' . $grupo;
                        ?>
                            <option value="<?= htmlspecialchars($opcao, ENT_QUOTES, 'UTF-8'); ?>" <?= $filtroGrupo === $opcao ? 'selected' : ''; ?>>
                                <?= htmlspecialchars($grupo, ENT_QUOTES, 'UTF-8'); ?>
                            </option>
                        <?php } ?>
                    </select>
                    <button type="submit" class="btn btn-outline-secondary">Filtrar</button>
                <?php } ?>
                <?php if ($arquivamentoDisponivel) { ?>
                    <div class="custom-control custom-checkbox ml-sm-3 mt-2 mt-sm-0">
                        <input type="checkbox" class="custom-control-input" id="mostrarCampanhasArquivadas"
                               name="arquivadas" value="1" <?= $mostrarArquivadas ? 'checked' : ''; ?>
                               onchange="this.form.submit()">
                        <label class="custom-control-label" for="mostrarCampanhasArquivadas">Mostrar campanhas arquivadas</label>
                    </div>
                <?php } ?>
            </form>
        <?php } ?>

    </div>

    <div class="card-body">

        <table
        class="table table-bordered table-striped table-hover datatable"
        id="tabelaCampanhas"
        >

            <thead>

                <tr>

                    <th>ID</th>
                    <th>Nome</th>
                    <?php if ($gruposDisponiveis) { ?><th>Grupo</th><?php } ?>
                    <th>Status</th>
                    <th>Contatos</th>
                    <th>Aceitas para processamento</th>
                    <th>Falhas</th>
                    <th>Enviado em</th>
                    <th>Ações</th>

                </tr>

            </thead>

            <tbody>

            <?php foreach($campanhas as $campanha){
                $arquivada = !empty($campanha['CAM_ArquivadaEm']);
                $ultimoEnvio = !empty($campanha['CAM_UltimoEnvio']) ? strtotime($campanha['CAM_UltimoEnvio']) : false;
            ?>

            <tr>

                <td>
                    <?= $campanha['CAM_ID']; ?>
                </td>

                <td>
                    <?= htmlspecialchars($campanha['CAM_Nome'], ENT_QUOTES, 'UTF-8'); ?>
                    <?php if ($arquivada) { ?><span class="badge badge-secondary">Arquivada</span><?php } ?>
                </td>

                <?php if ($gruposDisponiveis) { ?>
                    <td><?= htmlspecialchars($campanha['CAM_Grupo'] ?? 'Sem grupo', ENT_QUOTES, 'UTF-8'); ?></td>
                <?php } ?>

                <td>

                <?php
                $status = $campanha['CAM_Status'];

                $badges = [
                    'rascunho' => 'secondary',
                    'agendada' => 'warning',
                    'processando' => 'info',
                    'finalizada' => 'success',
                    'cancelada' => 'danger'
                ];

                $labels = [
                    'rascunho' => 'Rascunho',
                    'agendada' => 'Agendada',
                    'processando' => 'Processando',
                    'finalizada' => 'Finalizada',
                    'cancelada' => 'Cancelada'
                ];

                $classe = $badges[$status] ?? 'secondary';
                $label = $labels[$status] ?? ucfirst($status);

                ?>

                <span class="badge badge-<?= $classe; ?>">
                    <?= $label; ?>
                </span>

                </td>

                <td>
                    <?= $campanha['CAM_TotalContatos']; ?>
                </td>

                <td>
                    <?= $campanha['CAM_TotalEnviados']; ?>
                </td>

                <td>
                    <?= (int) ($falhasPorCampanha[$campanha['CAM_ID']] ?? 0); ?>
                </td>

                <td data-order="<?= $ultimoEnvio !== false ? $ultimoEnvio : 0; ?>">
                    <?= $ultimoEnvio !== false ? date('d/m/Y H:i', $ultimoEnvio) : '—'; ?>
                </td>

                <td>

                    <a
                    href="<?= BASE_URL; ?>/index.php?url=campanha/detalhes&id=<?= $campanha['CAM_ID']; ?>"
                    class="btn btn-info btn-sm"
                    >
                        Detalhes
                    </a>

                    <a
                    href="<?= BASE_URL; ?>/index.php?url=campanha/preview&id=<?= $campanha['CAM_ID']; ?>"
                    class="btn btn-warning btn-sm"
                    >

                    Preview

                    </a>
                    <?php if ($arquivamentoDisponivel) { ?>
                        <form method="post" action="<?= BASE_URL; ?>/index.php?url=campanha/definirArquivamento" class="d-inline">
                            <?= \Core\Csrf::input(); ?>
                            <input type="hidden" name="id" value="<?= (int) $campanha['CAM_ID']; ?>">
                            <input type="hidden" name="grupo" value="<?= htmlspecialchars($filtroGrupo, ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="arquivadas" value="<?= $mostrarArquivadas ? '1' : '0'; ?>">
                            <button type="submit" name="acao" value="<?= $arquivada ? 'restaurar' : 'arquivar'; ?>"
                                    class="btn btn-outline-secondary btn-sm"><?= $arquivada ? 'Restaurar' : 'Arquivar'; ?></button>
                        </form>
                    <?php } ?>
                    <?php if(in_array($status, ['rascunho','agendada','processando'], true)){ ?>
<form method="POST" action="<?= BASE_URL; ?>/index.php?url=campanha/cancelar" class="d-inline" onsubmit="return confirm('Cancelar os envios restantes? Mensagens já encaminhadas não podem ser canceladas.')">
    <?= \Core\Csrf::input(); ?>
    <input type="hidden" name="id" value="<?= (int) $campanha['CAM_ID']; ?>">
    <button type="submit" class="btn btn-danger btn-sm"><i class="fas fa-ban"></i> Cancelar Campanha</button>
</form>
                    <?php } ?>

                </td>

            </tr>

            <?php } ?>

            </tbody>

        </table>  

    </div>

</div>

<div
class="modal fade"
id="modalCampanha"
>

<div class="modal-dialog modal-lg">

<div class="modal-content">

<form
method="POST"
id="formCampanhaSegmentada"
action="<?= BASE_URL; ?>/index.php?url=campanha/criar"
>
<?= \Core\Csrf::input(); ?>


<div class="modal-header">

<h4>Nova Campanha</h4>

</div>

<div class="modal-body">

<div class="form-group">

<label>Nome</label>

<input
type="text"
name="nome"
class="form-control"
required
>

</div>

<?php if ($gruposDisponiveis) { ?>
    <div class="form-group">
        <label for="grupoNovaCampanha">Grupo <small class="text-muted">(opcional)</small></label>
        <input type="text" name="grupo" id="grupoNovaCampanha" list="gruposNovaCampanha" class="form-control" maxlength="80">
        <datalist id="gruposNovaCampanha">
            <?php foreach ($grupos as $grupo) { ?><option value="<?= htmlspecialchars($grupo, ENT_QUOTES, 'UTF-8'); ?>"><?php } ?>
        </datalist>
        <small class="form-text text-muted">Escolha um grupo existente ou digite um nome para criar outro.</small>
    </div>
<?php } ?>

<div class="form-group">

<label>Descrição</label>

<textarea
name="descricao"
class="form-control"
rows="3"
></textarea>

</div>

<div class="form-group">

<label>Template</label>

<select
name="template"
id="templateCampanha"
class="form-control"
required
>

<option value="">
<?= empty($templates) ? 'Nenhum template aprovado disponível para envio nesta conta.' : 'Selecione'; ?>
</option>

<?php foreach($templates as $template){ ?>

<option
value="<?= $template['TMP_ID']; ?>"
data-meta-id="<?= (int) ($template['MTA_ID'] ?? 0); ?>"
data-componentes="<?= htmlspecialchars(base64_encode($template['TMP_Componentes']), ENT_QUOTES); ?>"
data-header-tipo="<?= htmlspecialchars($template['TMP_HeaderTipo'] ?? '', ENT_QUOTES); ?>"
data-header-midia-url-exemplo="<?= htmlspecialchars($template['TMP_HeaderMidiaUrlExemplo'] ?? '', ENT_QUOTES); ?>"
data-header-documento-nome="<?= htmlspecialchars($template['TMP_HeaderDocumentoNome'] ?? '', ENT_QUOTES); ?>"
>
    <?= $template['TMP_Nome']; ?>
</option>

<?php } ?>

</select>
</div>

<div class="row">
<div class="form-group col-md-6">

<label>Lista de Contatos</label>

<select
name="lista"
id="listaCampanhaSegmentada"
class="form-control"
>

<option value="">
Nenhuma lista
</option>

<?php foreach($listas as $lista){ ?>

<option value="<?= $lista['LST_ID']; ?>">

<?= htmlspecialchars($lista['LST_Nome'], ENT_QUOTES, 'UTF-8'); ?>

(<?= $lista['total_contatos']; ?> contatos)

</option>

<?php } ?>

</select>

</div>

<div class="form-group col-md-6">
<label for="etiquetasCampanha">Etiquetas (opcional)</label>
<select name="etiquetas[]" id="etiquetasCampanha" class="form-control" multiple size="3">
<?php foreach (($etiquetas ?? []) as $tag) { ?>
<option value="<?= (int) $tag['ETQ_ID']; ?>"><?= htmlspecialchars($tag['ETQ_Nome'], ENT_QUOTES, 'UTF-8'); ?></option>
<?php } ?>
</select>
<div class="mt-2">
    <label for="modoEtiquetasCampanha">Como usar as etiquetas</label>
    <select name="modo_etiquetas" id="modoEtiquetasCampanha" class="form-control form-control-sm" aria-describedby="ajudaModoEtiquetasCampanha">
        <option value="">Selecione</option>
        <option value="incluir">Enviar apenas para contatos com as etiquetas selecionadas</option>
        <option value="excluir">Excluir da lista os contatos com as etiquetas selecionadas</option>
    </select>
    <small class="form-text text-muted" id="ajudaModoEtiquetasCampanha">Para enviar apenas às etiquetas, a lista é opcional. Se escolher uma lista, o filtro será aplicado dentro dela.</small>
</div>
<div id="operadorCampanhaArea" style="display:none" class="mt-2">
<select name="operador_etiquetas" class="form-control form-control-sm" aria-label="Correspondência das etiquetas">
<option value="OR">Qualquer etiqueta selecionada</option>
<option value="AND">Todas as etiquetas selecionadas</option>
</select>
</div>
</div>
</div>
<div class="form-group">
<small id="contagemCampanha" class="text-muted">Selecione uma lista ou etiqueta.</small>
<input type="hidden" name="total_confirmado" value="">
<input type="hidden" name="assinatura_publico" value="">
</div>

<div
id="areaMapeamentoVariaveis"
class="mt-3"
style="display:none;"
>

    <div class="alert alert-warning">
        <strong>Mapeamento das variáveis</strong><br>
        Escolha qual campo da planilha será usado em cada variável do template.
    </div>

    <div id="camposVariaveis"></div>

</div>

<div
id="previewTemplateCampanha"
class="mt-3"
style="display:none;"
>

    <div class="card card-outline card-success">

        <div class="card-header">

            <h3 class="card-title">
                Prévia da mensagem
            </h3>

        </div>

        <div class="card-body">

            <div
            id="conteudoPreviewTemplate"
            style="white-space: pre-line;"
            ></div>

        </div>

    </div>

</div>

<div class="form-group">

    <label>Data/Hora do envio</label>

    <input
        type="datetime-local"
        name="data_agendamento"
        class="form-control"
        required
    >

</div>

</div>

<div class="modal-footer">

<button
type="submit"
class="btn btn-success"
>

Criar Campanha

</button>

</div>

</form>

</div>

</div>

</div>

<script>

document.addEventListener('DOMContentLoaded', function(){
    const form = document.getElementById('formCampanhaSegmentada');
    if (!form) return;
    const tags = form.querySelector('#etiquetasCampanha');
    const total = form.querySelector('[name="total_confirmado"]');
    const status = form.querySelector('#contagemCampanha');
    const botao = form.querySelector('[type="submit"]');
    let versao = 0;
    async function contar(){
        const atual = ++versao;
        total.value = '';
        form.elements.assinatura_publico.value = '';
        botao.disabled = true;
        form.querySelector('#operadorCampanhaArea').style.display = tags.selectedOptions.length > 1 ? '' : 'none';
        const modo = form.elements.modo_etiquetas;
        const temEtiquetas = tags.selectedOptions.length > 0;
        modo.required = temEtiquetas;
        modo.disabled = !temEtiquetas;
        if (!temEtiquetas) modo.value = '';
        const excluir = modo.value === 'excluir';
        if (temEtiquetas && !modo.value) {
            status.textContent = 'Selecione como usar as etiquetas.';
            return;
        }
        form.querySelector('#ajudaModoEtiquetasCampanha').textContent = excluir
            ? 'Escolha uma lista e as etiquetas a excluir. Os demais contatos da lista formam o público.'
            : 'Para enviar apenas às etiquetas, a lista é opcional. Se escolher uma lista, o filtro será aplicado dentro dela.';
        if (excluir && (!form.lista.value || !tags.selectedOptions.length)) {
            status.textContent = 'Selecione uma lista e as etiquetas a excluir.';
            return;
        }
        if (!form.template.value || (!form.lista.value && !tags.selectedOptions.length)) {
            status.textContent = 'Selecione o template e uma lista ou etiqueta.';
            return;
        }
        status.textContent = 'Calculando destinatários...';
        try {
            const dados = new FormData(form);
            const resposta = await fetch(<?= json_encode(BASE_URL . '/index.php?url=campanha/contarDestinatariosAjax'); ?>, {method:'POST', body:dados});
            const r = await resposta.json();
            if (atual !== versao) return;
            if (!r.sucesso) throw new Error(r.erro);
            total.value = r.total;
            form.elements.assinatura_publico.value = r.assinatura;
            status.textContent = 'Destinatários únicos: ' + r.total;
            botao.disabled = r.total <= 0;
        } catch(e) {
            if (atual === versao) status.textContent = 'Não foi possível calcular o público. Confira a seleção.';
        }
    }
    form.addEventListener('change', function(e){
        if (['template','lista','etiquetas[]','operador_etiquetas','modo_etiquetas'].includes(e.target.name)) contar();
    });
    form.addEventListener('submit', function(e){
        if (!total.value || Number(total.value) <= 0 || !confirm('Agendar campanha para ' + total.value + ' destinatário(s)?')) e.preventDefault();
    });
    contar();
});

window.CAMPOS_CONTATO =
<?= json_encode($camposContato, JSON_UNESCAPED_UNICODE); ?>;

document.addEventListener('click', function(e){

    var botao =
        e.target.closest('#btnAjudaVariaveis');

    if(!botao){
        return;
    }

    e.preventDefault();

    var card =
        document.getElementById('cardAjudaVariaveis');

    if(!card){
        return;
    }

    if(card.style.display === 'none' || card.style.display === ''){
        card.style.display = 'block';
    }else{
        card.style.display = 'none';
    }

});

document.addEventListener('DOMContentLoaded', function(){
    var seletorTemplate = document.getElementById('templateCampanha');
    if(!seletorTemplate || !window.DisparadorMetaHealth){ return; }

    function atualizarAlertaMetaCampanha(){
        var opcao = seletorTemplate.options[seletorTemplate.selectedIndex];
        var metaId = opcao ? opcao.getAttribute('data-meta-id') : '';
        window.DisparadorMetaHealth.exibirParaConta('metaSendHealthAlertCampanha', metaId);
    }

    seletorTemplate.addEventListener('change', atualizarAlertaMetaCampanha);
    atualizarAlertaMetaCampanha();
});

</script>
