<?php

if(!function_exists('formatarNumeroBR')){

    function formatarNumeroBR($numero)
    {
        $numero = preg_replace('/\D/', '', $numero);

        if(substr($numero, 0, 2) == '55'){
            $numero = substr($numero, 2);
        }

        if(strlen($numero) == 11){

            return '(' . substr($numero, 0, 2) . ') '
                . substr($numero, 2, 5)
                . '-'
                . substr($numero, 7);

        }

        if(strlen($numero) == 10){

            return '(' . substr($numero, 0, 2) . ') '
                . substr($numero, 2, 4)
                . '-'
                . substr($numero, 6);

        }

        return $numero;
    }
}

?>

<?php
$temMaisConversas = count($conversas) > 100;
$conversas = array_slice($conversas, 0, 100);
$ultimaConversa = end($conversas);
?>

<?php foreach($conversas as $conversa){ ?>

<?php

$nome =
    $conversa['CVS_Nome']
    ?: formatarNumeroBR($conversa['CVS_Numero']);

$numeroFormatado =
    formatarNumeroBR($conversa['CVS_Numero']);

$ultimaMensagem = (string) ($conversa['CVS_UltimaMensagem'] ?? '');
$ultimaMensagemExibicao = preg_match('/^\s*\[LOCATION\]\s*\{/i', $ultimaMensagem)
    ? '📍 Localização compartilhada'
    : $ultimaMensagem;

$conversaSelecionadaId =
    $conversaSelecionada['CVS_ID']
    ?? ($_GET['id'] ?? null);

$ativa =
    !empty($conversaSelecionadaId)
    && (int) $conversaSelecionadaId === (int) $conversa['CVS_ID'];

$itemClass =
    $ativa
    ? 'active'
    : '';

if(!$ativa && $conversa['CVS_NaoLida'] == 'S'){
    $itemClass .= ' font-weight-bold';
}

?>

<a
href="<?= BASE_URL; ?>/index.php?url=conversa&id=<?= (int) $conversa['CVS_ID']; ?>"
class="list-group-item list-group-item-action item-conversa <?= $itemClass; ?>"
data-id="<?= (int) $conversa['CVS_ID']; ?>"
title="<?= htmlspecialchars($ultimaMensagemExibicao, ENT_QUOTES, 'UTF-8'); ?>"
>

<div class="d-flex justify-content-between align-items-start conversa-lista-topo">

    <div class="conversa-lista-nome">

        <strong>
            <?= htmlspecialchars($nome, ENT_QUOTES, 'UTF-8'); ?>
        </strong>

    </div>

    <div class="text-right conversa-lista-acoes">

        <?php if($conversa['CVS_NaoLida'] == 'S'){ ?>

            <span class="badge badge-success badge-nao-lida conversa-badge-novas">
                <?= $conversa['CVS_QtdeNaoLidas'] > 0 ? $conversa['CVS_QtdeNaoLidas'] : 'Novo'; ?>
            </span>

        <?php } ?>

        <button
            type="button"
            class="btn btn-xs btn-outline-secondary btn-marcar-nao-lida"
            data-id="<?= (int) $conversa['CVS_ID']; ?>"
            title="Marcar como não lida"
        >
            <i class="far fa-envelope"></i>
        </button>

        <button
            type="button"
            class="btn btn-xs btn-outline-primary btn-etiquetas"
            data-id="<?= (int) $conversa['CVS_ID']; ?>"
            title="Etiquetas"
        >
            <i class="fas fa-tags"></i>
        </button>

        <?php if(!empty($podeAtribuirConversa)){ ?>

            <button
                type="button"
                class="btn btn-xs btn-outline-info btn-atribuir"
                data-id="<?= (int) $conversa['CVS_ID']; ?>"
                data-responsavel="<?= (int) ($conversa['ResponsavelId'] ?? 0); ?>"
                title="Atribuir"
            >
                <i class="fas fa-user-plus"></i>
            </button>

        <?php } ?>

    </div>

</div>

<div class="conversa-lista-meta <?= $ativa ? 'text-white' : 'text-muted'; ?>">

    <small>
        <?= htmlspecialchars($numeroFormatado, ENT_QUOTES, 'UTF-8'); ?>
    </small>

    <small class="conversa-lista-responsavel">
        <i class="fas fa-user-headset"></i>
        <?= !empty($conversa['ResponsavelNome'])
            ? htmlspecialchars($conversa['ResponsavelNome'], ENT_QUOTES, 'UTF-8')
            : 'Sem responsável'; ?>
    </small>

</div>

<small class="d-block <?= $ativa ? 'text-white' : 'text-muted'; ?>">
    WhatsApp da empresa:
    <?= htmlspecialchars(($conversa['ContaMetaNumero'] ?? '') ?: 'Número indisponível', ENT_QUOTES, 'UTF-8'); ?>
</small>

<div class="conversa-lista-etiquetas <?= empty($conversa['Etiquetas']) ? 'd-none' : 'mt-1'; ?>">
    <?php if(!empty($conversa['Etiquetas'])){ ?>
        <?php foreach(explode('|', $conversa['Etiquetas']) as $etiquetaTexto){ ?>

            <?php
            $partes = explode('#', $etiquetaTexto);
            $nomeEtiqueta = $partes[0] ?? '';
            $corEtiqueta = $partes[1] ?? 'secondary';
            ?>

            <?php if($nomeEtiqueta != ''){ ?>

                <span class="badge badge-<?= htmlspecialchars($corEtiqueta, ENT_QUOTES, 'UTF-8'); ?>">
                    <?= htmlspecialchars($nomeEtiqueta, ENT_QUOTES, 'UTF-8'); ?>
                </span>

            <?php } ?>

        <?php } ?>
    <?php } ?>
</div>

<small class="conversa-ultima-mensagem <?= $ativa ? 'text-white' : 'text-muted'; ?>">
    <?= htmlspecialchars($ultimaMensagemExibicao, ENT_QUOTES, 'UTF-8'); ?>
</small>

</a>

<?php } ?>

<?php if($temMaisConversas){ ?>
    <button type="button" class="btn btn-link btn-block py-2 carregar-mais-conversas"
            data-id="<?= (int) $ultimaConversa['CVS_ID']; ?>"
            data-data="<?= htmlspecialchars($ultimaConversa['CVS_DataUltimaMensagem'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
        Carregar mais
    </button>
<?php } ?>
