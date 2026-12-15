<?php

function statusBadge($status)
{
    $classes = [
        'rascunho' => 'secondary',
        'agendada' => 'warning',
        'processando' => 'info',
        'finalizada' => 'success',
        'cancelada' => 'danger',
        'pendente' => 'warning',
        'aguardando_confirmacao' => 'info',
        'enviado' => 'success',
        'enviada' => 'success',
        'entregue' => 'primary',
        'delivered' => 'primary',
        'lido' => 'success',
        'lida' => 'success',
        'read' => 'success',
        'failed' => 'danger',
        'falhou' => 'danger',
        'erro' => 'danger'
    ];

    $class = $classes[$status] ?? 'secondary';

    $labels = [
        'aguardando_confirmacao' => 'Aguardando confirmação',
        'sent' => 'Enviada pela Meta',
        'delivered' => 'Entregue',
        'read' => 'Lida',
    ];
    $label = $labels[$status] ?? str_replace('_', ' ', $status);

    return '<span class="badge badge-' . $class . '">' . ucfirst($label) . '</span>';
}

function dataBR($data)
{
    if(empty($data)){
        return '-';
    }

    return date('d/m/Y H:i', strtotime($data));
}

?>

<div class="card card-primary card-outline">

    <div class="card-header">

        <h3 class="card-title">
            <i class="fas fa-bullhorn"></i>
            <?= htmlspecialchars($campanha['CAM_Nome'], ENT_QUOTES, 'UTF-8'); ?>
            <button type="button" class="btn btn-link btn-sm py-0 ml-1 align-baseline"
                    data-toggle="modal" data-target="#modalRenomearCampanha"
                    aria-label="Editar nome da campanha" title="Editar nome da campanha">
                <i class="fas fa-pencil-alt" aria-hidden="true"></i>
            </button>
        </h3>

        <div class="card-tools">

            <?= statusBadge($campanha['CAM_Status']); ?>

        </div>

    </div>

    <div class="card-body">

        <div class="row">

            <div class="col-md-3">

                <strong>Template</strong>
                <p><?= $campanha['TMP_Nome']; ?></p>

            </div>

            <div class="col-md-3">
                <strong><?= $remetenteRegistrado ? 'Conta Meta registrada nos envios' : 'Conta Meta vinculada ao template'; ?></strong>
                <?php if (!$contasRemetentes) { ?>
                    <p class="text-muted">Conta indisponível</p>
                <?php } ?>
                <?php foreach ($contasRemetentes as $contaId) {
                    $conta = $dadosRemetentes[$contaId] ?? [];
                    $nome = trim((string) ($conta['MTA_Nome'] ?? '')) ?: 'Conta #' . $contaId;
                    $numero = trim((string) ($conta['MTA_NumeroTelefone'] ?? '')) ?: 'Número indisponível';
                    ?>
                    <p class="mb-1">
                        <?= htmlspecialchars($nome, ENT_QUOTES, 'UTF-8'); ?><br>
                        <span class="text-muted"><?= htmlspecialchars($numero, ENT_QUOTES, 'UTF-8'); ?></span>
                    </p>
                <?php } ?>
            </div>

            <div class="col-md-3">

                <strong>Agendamento</strong>
                <p><?= dataBR($campanha['CAM_DataAgendamento']); ?></p>

            </div>

            <div class="col-md-3">

                <strong>Data de cadastro</strong>
                <p><?= dataBR($campanha['CAM_DataCadastro']); ?></p>

            </div>

        </div>

        <hr>

        <div class="row">

            <div class="col-md-3">

                <div class="small-box bg-info">

                    <div class="inner">
                        <h3><?= $campanha['CAM_TotalContatos']; ?></h3>
                        <p>Total de Contatos</p>
                    </div>

                    <div class="icon">
                        <i class="fas fa-users"></i>
                    </div>

                </div>

            </div>

            <div class="col-md-3">

                <div class="small-box bg-secondary">

                    <div class="inner">
                        <h3><?= $campanha['CAM_TotalEnviados']; ?></h3>
                        <p>Aceitas para processamento</p>
                    </div>

                    <div class="icon">
                        <i class="fas fa-paper-plane"></i>
                    </div>

                </div>

            </div>

            <div class="col-md-3">
                <div class="small-box bg-success">
                    <div class="inner">
                        <h3><?= $totalEntregues; ?></h3>
                        <p>Entregas confirmadas</p>
                    </div>
                    <div class="icon"><i class="fas fa-check-double"></i></div>
                </div>
            </div>

            <div class="col-md-3">

                <div class="small-box bg-danger">

                    <div class="inner">
                        <h3><?= $totalFalhasFila; ?></h3>
                        <p>Falhas</p>
                    </div>

                    <div class="icon">
                        <i class="fas fa-exclamation-triangle"></i>
                    </div>

                </div>

            </div>

        </div>

        <?php if ($gruposDisponiveis) { ?>
            <form class="form-inline align-items-end mb-3" method="post" action="<?= BASE_URL; ?>/index.php?url=campanha/definirGrupo">
                <?= \Core\Csrf::input(); ?>
                <input type="hidden" name="id" value="<?= (int) $campanha['CAM_ID']; ?>">
                <div class="form-group mr-sm-2">
                    <label class="mr-2" for="grupoCampanha">Grupo</label>
                    <input type="text" class="form-control" name="grupo" id="grupoCampanha" list="gruposDaCampanha"
                           maxlength="80" placeholder="Sem grupo" value="<?= htmlspecialchars($campanha['CAM_Grupo'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                    <datalist id="gruposDaCampanha">
                        <?php foreach ($grupos as $grupo) { ?><option value="<?= htmlspecialchars($grupo, ENT_QUOTES, 'UTF-8'); ?>"><?php } ?>
                    </datalist>
                </div>
                <button type="submit" class="btn btn-outline-primary">Salvar grupo</button>
            </form>
        <?php } ?>

        <p class="text-muted">Uma mensagem aceita para processamento pode falhar depois. O aceite não confirma a entrega.</p>

        <?php if ($falhasFaturamentoMeta > 0) { ?>
            <div class="alert alert-warning">
                <strong>Problema de faturamento na Meta (131042) em <?= $falhasFaturamentoMeta; ?> mensagens.</strong>
                <?= htmlspecialchars(\Services\MetaErrorMessageService::amigavel('131042'), ENT_QUOTES, 'UTF-8'); ?>
            </div>
        <?php } ?>

        <?php $segmentacao = json_decode($campanha['CAM_SegmentacaoJson'] ?? '{}', true); ?>
        <?php if (!empty($segmentacao)) { ?>
            <div class="alert alert-light border">
                <strong>Público selecionado:</strong>
                <?php if (!empty($segmentacao['campanha_origem_id'])) { ?>
                    Falhas confirmadas da <a href="<?= BASE_URL; ?>/index.php?url=campanha/detalhes&amp;id=<?= (int) $segmentacao['campanha_origem_id']; ?>">
                        campanha #<?= (int) $segmentacao['campanha_origem_id']; ?>
                    </a>
                <?php } ?>
                <?php if (!empty($segmentacao['lista_nome'])) { ?>
                    <span>Lista: <?= htmlspecialchars($segmentacao['lista_nome'], ENT_QUOTES, 'UTF-8'); ?></span>
                <?php } ?>
                <?php if (!empty($segmentacao['etiquetas_nomes'])) { ?>
                    <span><?= ($segmentacao['modo_etiquetas'] ?? 'incluir') === 'excluir' ? 'Etiquetas excluídas:' : 'Etiquetas incluídas:'; ?> <?= htmlspecialchars(implode(', ', $segmentacao['etiquetas_nomes']), ENT_QUOTES, 'UTF-8'); ?></span>
                    <?php if (count($segmentacao['etiquetas_nomes']) > 1) { ?>
                        <small>(<?= $segmentacao['operador'] === 'AND' ? 'Todas' : 'Qualquer uma'; ?>)</small>
                    <?php } ?>
                <?php } ?>
            </div>
        <?php } ?>

        <?php if(!empty($campanha['CAM_Descricao'])){ ?>

            <div class="alert alert-light border">

                <strong>Descrição:</strong><br>
                <?= nl2br($campanha['CAM_Descricao']); ?>

            </div>

        <?php } ?>

    </div>

</div>

<div class="card">

    <div class="card-header">

        <h3 class="card-title">
            <i class="fas fa-list"></i>
            Fila de envio
        </h3>

    </div>

    <div class="card-body">

        <?php if ($falhasPorCodigo) { ?>
            <div class="form-group">
                <label for="filtroCodigoFalha">Falhas por motivo</label>
                <select id="filtroCodigoFalha" class="form-control w-auto">
                    <option value="">Toda a fila</option>
                    <?php foreach ($falhasPorCodigo as $codigo => $falha) { ?>
                        <option value="<?= htmlspecialchars((string) $codigo, ENT_QUOTES, 'UTF-8'); ?>">
                            <?= htmlspecialchars($falha['rotulo'], ENT_QUOTES, 'UTF-8'); ?> (<?= $falha['total']; ?>)
                        </option>
                    <?php } ?>
                </select>
            </div>
        <?php } ?>

        <table
        class="table table-bordered table-striped table-hover datatable"
        id="tabelaFila"
        >

            <thead>

                <tr>
                    <th>ID</th>
                    <th>Contato</th>
                    <th>Telefone</th>
                    <th>Status</th>
                    <th>Tentativas</th>
                    <th>Envio</th>
                    <th>Erro</th>
                    <th>Message ID</th>
                    <th>Retorno</th>
                </tr>

            </thead>

            <tbody>

                <?php foreach($fila as $item){ ?>

                <tr data-codigo-falha="<?= htmlspecialchars($item['codigo_falha'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">

                    <td><?= $item['FIL_ID']; ?></td>
                    <td><?= $item['CON_Nome']; ?></td>
                    <td><?= $item['CON_Telefone']; ?></td>
                    <td><?= statusBadge($item['status_relatorio']); ?></td>
                    <td><?= $item['FIL_Tentativas']; ?></td>
                    <td><?= dataBR($item['FIL_DataEnvio']); ?></td>
                    <td>
                        <?php if(!empty($item['erro_detalhes'])){ ?>
                            <?= htmlspecialchars($item['erro_detalhes']['resumo'], ENT_QUOTES, 'UTF-8'); ?>
                            <button type="button" class="btn btn-link btn-sm p-0"
                                    data-toggle="modal" data-target="#modalFalhaCampanha"
                                    data-resumo="<?= htmlspecialchars($item['erro_detalhes']['resumo'], ENT_QUOTES, 'UTF-8'); ?>"
                                    data-orientacao="<?= htmlspecialchars($item['erro_detalhes']['explicacao'], ENT_QUOTES, 'UTF-8'); ?>"
                                    data-retorno-tecnico="<?= htmlspecialchars($item['erro_detalhes']['original'], ENT_QUOTES, 'UTF-8'); ?>">
                                Ver orientação
                            </button>
                        <?php }else{ ?>
                            <?= htmlspecialchars($item['FIL_Erro'] ?: '-', ENT_QUOTES, 'UTF-8'); ?>
                        <?php } ?>
                    </td>
                    <td>
                        <?= $item['FIL_MessageId'] ?: '-'; ?>
                    </td>

                    <td>
                        <?php if(!empty($item['FIL_Retorno'])){ ?>

                            <button
                            type="button"
                            class="btn btn-secondary btn-sm"
                            data-toggle="modal"
                            data-target="#retorno<?= $item['FIL_ID']; ?>"
                            >
                                Ver
                            </button>

                            <div
                            class="modal fade"
                            id="retorno<?= $item['FIL_ID']; ?>"
                            >

                                <div class="modal-dialog modal-lg">

                                    <div class="modal-content">

                                        <div class="modal-header">

                                            <h4 class="modal-title">
                                                Resposta inicial da API
                                            </h4>

                                            <button
                                            type="button"
                                            class="close"
                                            data-dismiss="modal"
                                            aria-label="Close"
                                            >
                                                <span aria-hidden="true">&times;</span>
                                            </button>

                                        </div>

                                        <div class="modal-body">

                                            <pre><?= htmlspecialchars($item['FIL_Retorno']); ?></pre>

                                        </div>

                                    </div>

                                </div>

                            </div>

                        <?php }else{ ?>

                            -

                        <?php } ?>
                    </td>
                </tr>

                <?php } ?>

            </tbody>

        </table>

    </div>

</div>

<a
href="<?= BASE_URL; ?>/index.php?url=campanha"
class="btn btn-secondary"
>
    <i class="fas fa-arrow-left"></i>
    Voltar
</a>

<?php if(in_array($campanha['CAM_Status'], ['rascunho','agendada','processando'])){ ?>

<form method="POST" action="<?= BASE_URL; ?>/index.php?url=campanha/cancelar" class="d-inline" onsubmit="return confirm('Cancelar os envios restantes? Mensagens já encaminhadas não podem ser canceladas.')">
    <?= \Core\Csrf::input(); ?>
    <input type="hidden" name="id" value="<?= (int) $campanha['CAM_ID']; ?>">
    <button type="submit" class="btn btn-danger btn-sm"><i class="fas fa-ban"></i> Cancelar Campanha</button>
</form>

<?php } ?>

<?php if(in_array($campanha['CAM_Status'], ['finalizada','cancelada','agendada'])){ ?>

<button
type="button"
class="btn btn-warning"
data-toggle="modal"
data-target="#modalReagendar"
>

    <i class="fas fa-redo"></i>
    Reagendar / Reenviar

</button>

<?php } ?>

<div class="modal fade" id="modalRenomearCampanha" tabindex="-1" aria-labelledby="tituloRenomearCampanha" aria-hidden="true">
    <div class="modal-dialog">
        <form class="modal-content" method="post" action="<?= BASE_URL; ?>/index.php?url=campanha/renomear">
            <?= \Core\Csrf::input(); ?>
            <input type="hidden" name="id" value="<?= (int) $campanha['CAM_ID']; ?>">
            <div class="modal-header">
                <h4 class="modal-title" id="tituloRenomearCampanha">Editar nome da campanha</h4>
                <button type="button" class="close" data-dismiss="modal" aria-label="Fechar"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body">
                <label for="nomeEditadoCampanha">Nome</label>
                <input id="nomeEditadoCampanha" name="nome" class="form-control" maxlength="100" required
                       value="<?= htmlspecialchars($campanha['CAM_Nome'], ENT_QUOTES, 'UTF-8'); ?>">
            </div>
            <div class="modal-footer">
                <button type="submit" class="btn btn-primary">Salvar nome</button>
            </div>
        </form>
    </div>
</div>

<?php if ($totalFalhasParaLista > 0) { ?>
    <button type="button" class="btn btn-outline-primary" data-toggle="modal" data-target="#modalSalvarFalhasLista">
        Salvar contatos com falha em lista
    </button>
    <div class="modal fade" id="modalSalvarFalhasLista" tabindex="-1" aria-labelledby="tituloSalvarFalhasLista" aria-hidden="true">
        <div class="modal-dialog">
            <form class="modal-content" method="post" action="<?= BASE_URL; ?>/index.php?url=campanha/salvarFalhasEmLista">
                <?= \Core\Csrf::input(); ?>
                <input type="hidden" name="id" value="<?= (int) $campanha['CAM_ID']; ?>">
                <input type="hidden" name="assinatura" value="<?= htmlspecialchars($assinaturaFalhasParaLista, ENT_QUOTES, 'UTF-8'); ?>">
                <div class="modal-header">
                    <h4 class="modal-title" id="tituloSalvarFalhasLista">Salvar contatos com falha em lista</h4>
                    <button type="button" class="close" data-dismiss="modal" aria-label="Fechar"><span aria-hidden="true">&times;</span></button>
                </div>
                <div class="modal-body">
                    <p><strong><?= (int) $totalFalhasParaLista; ?></strong> contato(s) elegível(is), considerando todas as páginas do relatório.</p>
                    <div class="form-group">
                        <label for="listaDestinoFalhas">Destino</label>
                        <select id="listaDestinoFalhas" name="lista" class="form-control">
                            <option value="0">Criar nova lista</option>
                            <?php foreach ($listasDestinoFalhas as $lista) { ?>
                                <option value="<?= (int) $lista['LST_ID']; ?>"><?= htmlspecialchars($lista['LST_Nome'], ENT_QUOTES, 'UTF-8'); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="form-group" id="areaNomeListaFalhas">
                        <label for="nomeListaFalhas">Nome da nova lista</label>
                        <input id="nomeListaFalhas" name="nome_lista" class="form-control" maxlength="100" required>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="submit" class="btn btn-primary">Salvar contatos</button>
                </div>
            </form>
        </div>
    </div>
    <script>
        document.getElementById('listaDestinoFalhas').addEventListener('change', function () {
            const novaLista = this.value === '0';
            const nome = document.getElementById('nomeListaFalhas');
            nome.required = novaLista;
            nome.disabled = !novaLista;
            document.getElementById('areaNomeListaFalhas').hidden = !novaLista;
        });
    </script>
<?php } ?>

<?php if ($reenvio !== null) { ?>
    <button type="button" class="btn btn-primary" data-toggle="modal" data-target="#modalReenviarFalhas">
        Reenviar somente falhas
    </button>
    <div class="modal fade" id="modalReenviarFalhas" tabindex="-1" aria-labelledby="tituloReenviarFalhas" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <form class="modal-content" id="formReenviarFalhas" method="post" action="<?= BASE_URL; ?>/index.php?url=campanha/reenviarFalhas">
                <?= \Core\Csrf::input(); ?>
                <input type="hidden" name="id" value="<?= (int) $campanha['CAM_ID']; ?>">
                <input type="hidden" name="token" value="<?= htmlspecialchars($reenvio['token'], ENT_QUOTES, 'UTF-8'); ?>">
                <div class="modal-header">
                    <h4 class="modal-title" id="tituloReenviarFalhas">Reenviar somente falhas</h4>
                    <button type="button" class="close" data-dismiss="modal" aria-label="Fechar"><span aria-hidden="true">&times;</span></button>
                </div>
                <div class="modal-body">
                    <p>Uma nova campanha será criada com o mesmo template e número de envio.</p>
                    <input type="hidden" name="telefones_removidos" value="">
                    <fieldset class="mb-3">
                        <legend class="h6">Códigos de falha para reenviar</legend>
                        <?php foreach (array_count_values($reenvio['codigos']) as $codigo => $total) { ?>
                            <label class="d-block font-weight-normal">
                                <input type="checkbox" name="codigos_reenvio[]" value="<?= htmlspecialchars((string) $codigo, ENT_QUOTES, 'UTF-8'); ?>"
                                    <?= in_array((string) $codigo, ['130472', '131026', '131049', 'sem_codigo'], true) ? '' : 'checked'; ?>>
                                <?= htmlspecialchars($falhasPorCodigo[$codigo]['rotulo'], ENT_QUOTES, 'UTF-8'); ?> (<?= $total; ?>)
                            </label>
                        <?php } ?>
                        <small class="form-text text-muted">Revise o motivo antes de incluir falhas de entrega, limites de marketing ou contatos em experimento da Meta.</small>
                    </fieldset>

                    <?php if ($reenvio['etiquetas']) { ?>
                        <fieldset class="mb-3">
                            <legend class="h6">Filtrar por etiquetas</legend>
                            <label for="modoEtiquetasReenvio">Como usar as etiquetas</label>
                            <select id="modoEtiquetasReenvio" name="modo_etiquetas" class="form-control mb-2">
                                <option value="excluir">Excluir contatos com as etiquetas selecionadas</option>
                                <option value="incluir">Reenviar apenas para contatos com as etiquetas selecionadas</option>
                            </select>
                            <div class="border rounded p-2 overflow-auto" style="max-height: 9rem">
                                <?php foreach ($reenvio['etiquetas'] as $etiqueta) { ?>
                                    <label class="mr-3 mb-1">
                                        <input type="checkbox" name="etiquetas_reenvio[]" value="<?= (int) $etiqueta['ETQ_ID']; ?>">
                                        <?= htmlspecialchars($etiqueta['ETQ_Nome'], ENT_QUOTES, 'UTF-8'); ?>
                                    </label>
                                <?php } ?>
                            </div>
                            <small class="form-text text-muted">Considera contatos com qualquer uma das etiquetas selecionadas nas conversas do número de envio.</small>
                        </fieldset>
                    <?php } else { ?>
                        <p class="text-muted">Nenhuma etiqueta ativa. Você pode criar etiquetas na Central de Conversas.</p>
                    <?php } ?>
                    <h5 class="h6">Destinatários do reenvio <span aria-live="polite">(<span id="totalReenvioFalhas"><?= count($reenvio['destinatarios']); ?></span>)</span></h5>
                    <p class="small text-muted mb-2">Desmarque quem deve ficar fora do reenvio.</p>
                    <p id="reenvioFalhasVazio" class="text-muted" hidden>Nenhum destinatário com os filtros selecionados.</p>
                    <div class="border rounded overflow-auto mb-3" style="max-height: 13rem" id="listaReenvioFalhas">
                        <ul class="list-group list-group-flush">
                            <?php foreach ($reenvio['destinatarios'] as $telefone => $contatoId) { ?>
                                <li class="list-group-item py-1" data-codigo="<?= htmlspecialchars($reenvio['codigos'][$telefone], ENT_QUOTES, 'UTF-8'); ?>" data-etiquetas="<?= htmlspecialchars(implode(',', $reenvio['mapa_etiquetas'][$telefone] ?? []), ENT_QUOTES, 'UTF-8'); ?>">
                                    <label class="mb-0">
                                        <input type="checkbox" class="mr-2 js-contato-reenvio" checked value="<?= htmlspecialchars((string) $telefone, ENT_QUOTES, 'UTF-8'); ?>">
                                        <?= htmlspecialchars(($reenvio['nomes'][$contatoId] ?? '') ?: 'Contato sem nome', ENT_QUOTES, 'UTF-8'); ?>
                                        <span class="text-muted ml-2"><?= htmlspecialchars((string) $telefone, ENT_QUOTES, 'UTF-8'); ?></span>
                                    </label>
                                </li>
                            <?php } ?>
                        </ul>
                    </div>
                    <?php if ($falhasFaturamentoMeta > 0) { ?>
                        <p class="alert alert-warning">Regularize o faturamento na Meta e confirme a entrega de um envio de teste antes de agendar o reenvio.</p>
                    <?php } ?>
                    <label for="dataReenviarFalhas">Data e horário de envio</label>
                    <input type="datetime-local" id="dataReenviarFalhas" name="data_agendamento" class="form-control">
                    <small class="form-text text-muted">Deixe em branco para enviar assim que possível.</small>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-dismiss="modal">Voltar</button>
                    <button type="submit" id="confirmarReenvioFalhas" class="btn btn-primary">Criar campanha de reenvio</button>
                </div>
            </form>
        </div>
    </div>
<?php } ?>

<div
class="modal fade"
id="modalReagendar"
>

<div class="modal-dialog">

<div class="modal-content">

<form
method="POST"
action="<?= BASE_URL; ?>/index.php?url=campanha/reagendar"
>

<input
type="hidden"
name="id"
value="<?= $campanha['CAM_ID']; ?>"
>

<div class="modal-header">

<h4 class="modal-title">
Reagendar Campanha
</h4>

<button
type="button"
class="close"
data-dismiss="modal"
aria-label="Close"
>
    <span aria-hidden="true">&times;</span>
</button>

</div>

<div class="modal-body">

<div class="alert alert-warning">

Ao confirmar, a fila de envio será reiniciada e a campanha será enviada novamente para todos os contatos.

</div>

<div class="form-group">

<label>Nova data/hora de envio</label>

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
class="btn btn-warning"
>

Confirmar Reagendamento

</button>

</div>

</form>

</div>

</div>

</div>

<div class="modal fade" id="modalFalhaCampanha" tabindex="-1"
     aria-labelledby="tituloFalhaCampanha" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h4 class="modal-title" id="tituloFalhaCampanha">Detalhes da falha</h4>
                <button type="button" class="close" data-dismiss="modal" aria-label="Fechar">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <div class="modal-body">
                <h5 id="resumoFalhaCampanha"></h5>
                <p class="mb-1"><strong>O que fazer</strong></p>
                <p id="orientacaoFalhaCampanha"></p>
                <details id="detalhesTecnicosFalhaCampanha" hidden>
                    <summary>Mensagem técnica</summary>
                    <p class="text-break text-muted mt-2 mb-0" id="retornoTecnicoFalhaCampanha"></p>
                </details>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-dismiss="modal">Fechar</button>
            </div>
        </div>
    </div>
</div>

<script>

$(document).ready(function(){

    $('#formReenviarFalhas').on('change', 'input[type="checkbox"], select', function(){
        const formulario = this.form;
        const modo = formulario.elements.modo_etiquetas?.value || 'excluir';
        const selecionadas = new Set(Array.from(formulario.querySelectorAll('input[name="etiquetas_reenvio[]"]:checked'), campo => campo.value));
        const codigos = new Set(Array.from(formulario.querySelectorAll('input[name="codigos_reenvio[]"]:checked'), campo => campo.value));
        const removidos = [];
        let total = 0;
        let visiveis = 0;
        formulario.querySelectorAll('[data-etiquetas]').forEach(function(linha){
            const contato = linha.querySelector('.js-contato-reenvio');
            const marcada = linha.dataset.etiquetas.split(',').some(etiqueta => selecionadas.has(etiqueta));
            linha.hidden = !codigos.has(linha.dataset.codigo) || (modo === 'incluir' ? !marcada : marcada);
            if (!contato.checked) removidos.push(contato.value);
            if (!linha.hidden) {
                visiveis++;
                if (contato.checked) total++;
            }
        });
        formulario.elements.telefones_removidos.value = removidos.join(',');
        document.getElementById('totalReenvioFalhas').textContent = total;
        document.getElementById('listaReenvioFalhas').hidden = visiveis === 0;
        const aviso = document.getElementById('reenvioFalhasVazio');
        aviso.hidden = total > 0;
        aviso.textContent = modo === 'incluir' && selecionadas.size === 0
            ? 'Selecione pelo menos uma etiqueta para incluir os contatos.'
            : 'Nenhum destinatário selecionado para o reenvio.';
        document.getElementById('confirmarReenvioFalhas').disabled = total === 0;
    });

    $('#modalReenviarFalhas').on('show.bs.modal', function(){
        $(this).find('.js-contato-reenvio').first().trigger('change');
    });

    $('#modalFalhaCampanha').on('show.bs.modal', function(event){
        const botao = event.relatedTarget;
        if (!botao) {
            return;
        }

        document.getElementById('resumoFalhaCampanha').textContent = botao.dataset.resumo;
        document.getElementById('orientacaoFalhaCampanha').textContent = botao.dataset.orientacao;
        document.getElementById('retornoTecnicoFalhaCampanha').textContent = botao.dataset.retornoTecnico;

        const detalhes = document.getElementById('detalhesTecnicosFalhaCampanha');
        detalhes.hidden = !botao.dataset.retornoTecnico.trim();
        detalhes.open = false;
    });


    const filtroFalhas = document.getElementById('filtroCodigoFalha');
    if (filtroFalhas) {
        $.fn.dataTable.ext.search.push(function(settings, dados, indice){
            return settings.nTable.id !== 'tabelaFila' || !filtroFalhas.value
                || settings.aoData[indice].nTr?.dataset.codigoFalha === filtroFalhas.value;
        });
    }

    const tabelaFila = $('#tabelaFila').DataTable({

        language: {

            url:
            '//cdn.datatables.net/plug-ins/1.13.4/i18n/pt-BR.json'

        },

        order: [[0, 'asc']]

    });

    $('#filtroCodigoFalha').on('change', function(){ tabelaFila.draw(); });

});

</script>
