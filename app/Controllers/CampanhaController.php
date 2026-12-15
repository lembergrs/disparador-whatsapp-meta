<?php

namespace Controllers;

use Core\Controller;
use Core\Auth;
use Core\Session;
use Models\Campanha;
use Models\TemplateMeta;
use Models\Contato;
use Models\FilaEnvio;
use Models\CampanhaVariavel;
use Services\MetaService;
use Models\ListaContato;
use Models\ListaContatoItem;
use Models\MetaConta;
use Models\Cliente;
use Models\ConsumoMensal;
use Services\AnalyticsService;
use Services\MetaHealthService;

use Services\MetaErrorMessageService;
class CampanhaController extends Controller
{
    private $campanhaModel;

    private $templateModel;

    public function __construct()
    {
        Auth::check();

        $this->campanhaModel =
            new Campanha();

        $this->templateModel =
            new TemplateMeta();
    }

    public function index()
    {
        $usuario =
            Auth::usuario();

        $clienteId = (int) $usuario['CLI_ID'];
        $gruposDisponiveis = $this->campanhaModel->gruposDisponiveis();
        $filtroGrupo = $_GET['grupo'] ?? '';
        $filtroGrupo = is_string($filtroGrupo) && $gruposDisponiveis ? $filtroGrupo : '';
        $grupo = str_starts_with($filtroGrupo, 'nome:') ? substr($filtroGrupo, 5) : null;
        $arquivamentoDisponivel = $this->campanhaModel->arquivamentoDisponivel();
        $mostrarArquivadas = $arquivamentoDisponivel && ($_GET['arquivadas'] ?? '') === '1';
        $campanhas = $this->campanhaModel->listarPorCliente($clienteId, $grupo, $filtroGrupo === 'sem', $mostrarArquivadas);
        $templates =
            $this->templateModel
            ->listarAprovadosParaEnvioPorCliente(
                $usuario['cliente_id']
            );

        $listaModel =
            new ListaContato();

        $listas =
            $listaModel->listarPorCliente(
                $usuario['CLI_ID']
            );

        $contatoModel = new Contato();

        $camposContato =
            $contatoModel->camposJsonPorCliente(
                $usuario['cliente_id']
            );

        $clientePlano = (new Cliente())->buscarComPlano($usuario['CLI_ID']);
        $consumoMes = (new ConsumoMensal())->buscarMesAtual($usuario['CLI_ID']);
        $contasMeta = (new MetaConta())->listarPorCliente($usuario['CLI_ID']);
        $metaContaLimite = $contasMeta[0] ?? null;

        $this->view(
            'campanhas/index',
            [
                'titulo' => 'Campanhas',
                'campanhas' => $campanhas,
                'gruposDisponiveis' => $gruposDisponiveis,
                'grupos' => $this->campanhaModel->listarGrupos($clienteId),
                'filtroGrupo' => $filtroGrupo,
                'arquivamentoDisponivel' => $arquivamentoDisponivel,
                'mostrarArquivadas' => $mostrarArquivadas,
                'falhasPorCampanha' => $this->campanhaModel->contarFalhasPorCampanha($campanhas, (int) $usuario['CLI_ID']),
                'templates' => $templates,
                'camposContato' => $camposContato,
                'listas' => $listas,
                'etiquetas' => (new \Models\Conversa())->listarEtiquetas($usuario['CLI_ID']),
                'clientePlano' => $clientePlano,
                'consumoMes' => $consumoMes,
                'contasMeta' => $contasMeta,
                'metaContaLimite' => $metaContaLimite
            ]
        );
    }

    public function definirArquivamento()
    {
        $this->validarCsrfPost();
        $clienteId = (int) Auth::usuario()['CLI_ID'];
        $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $acao = $_POST['acao'] ?? '';
        $grupo = $_POST['grupo'] ?? '';
        $filtros = [
            'grupo' => is_string($grupo) ? $grupo : '',
            'arquivadas' => ($_POST['arquivadas'] ?? '') === '1' ? '1' : null,
        ];

        if (!$id || !in_array($acao, ['arquivar', 'restaurar'], true)
            || !$this->campanhaModel->arquivamentoDisponivel()
            || !$this->campanhaModel->buscarPorCliente($id, $clienteId)) {
            Session::flash('error', 'Campanha indisponível para arquivamento ou restauração.');
        } else {
            $arquivar = $acao === 'arquivar';
            $this->campanhaModel->definirArquivamento($id, $clienteId, $arquivar);
            Session::flash('success', $arquivar ? 'Campanha arquivada.' : 'Campanha restaurada.');
        }

        $this->redirect('campanha&' . http_build_query($filtros));
    }

    private function lerGrupo($valor): ?string
    {
        if (!is_string($valor)) {
            throw new \InvalidArgumentException('Informe um nome válido para o grupo.');
        }
        $grupo = trim($valor);
        if (mb_strlen($grupo) > 80) {
            throw new \InvalidArgumentException('O nome do grupo deve ter até 80 caracteres.');
        }
        return $grupo === '' ? null : $grupo;
    }

    public function definirGrupo()
    {
        $this->validarCsrfPost();
        $clienteId = (int) Auth::usuario()['CLI_ID'];
        $id = (int) ($_POST['id'] ?? 0);
        if (!$this->campanhaModel->gruposDisponiveis() || !$this->campanhaModel->buscarPorCliente($id, $clienteId)) {
            Session::flash('error', 'Campanha indisponível para edição do grupo.');
            $this->redirect('campanha');
        }
        try {
            $grupo = $this->lerGrupo($_POST['grupo'] ?? '');
            $this->campanhaModel->definirGrupo($id, $clienteId, $grupo);
            Session::flash('success', 'Grupo da campanha atualizado.');
        } catch (\InvalidArgumentException $e) {
            Session::flash('error', $e->getMessage());
        }
        $this->redirect('campanha/detalhes&id=' . $id);
    }

    private function resolverPublicoCampanha(array $usuario, array $template): array
    {
        $listaId = (int) ($_POST['lista'] ?? 0);
        $etiquetas = $_POST['etiquetas'] ?? [];
        $operador = $_POST['operador_etiquetas'] ?? 'OR';
        $modo = $_POST['modo_etiquetas'] ?? '';
        if (!is_string($modo) || !is_string($operador) || !is_array($etiquetas) || $listaId < 0) {
            throw new \InvalidArgumentException('Segmentação inválida.');
        }
        if ($etiquetas && $modo === '') {
            throw new \InvalidArgumentException('Selecione como usar as etiquetas.');
        }
        $modo = $etiquetas ? $modo : 'incluir';
        $publico = (new \Services\SegmentacaoDestinatariosService())->resolver(
            $usuario, (int) $template['MTA_ID'], $listaId ?: null, $etiquetas, $operador, $modo
        );
        return [$publico, $listaId ?: null, array_values(array_unique(array_map('intval', $etiquetas))), $operador, $modo];
    }

    public function contarDestinatariosAjax()
    {
        $this->validarCsrfPost();
        header('Content-Type: application/json; charset=utf-8');
        try {
            $usuario = Auth::usuario();
            $template = $this->templateModel->buscarAprovadoParaEnvioPorCliente((int) ($_POST['template'] ?? 0), $usuario['CLI_ID']);
            if (!$template) throw new \InvalidArgumentException('Template inválido.');
            [$publico] = $this->resolverPublicoCampanha($usuario, $template);
            echo json_encode(['sucesso'=>true, 'total'=>count($publico), 'assinatura'=>\Services\SegmentacaoDestinatariosService::assinatura(array_column($publico, 'numero'))]);
        } catch (\Throwable $e) {
            echo json_encode(['sucesso'=>false, 'erro'=>'Confira o template e os filtros selecionados.']);
        }
    }

    public function criar()
    {
        $this->validarCsrfPost();
        $usuario = Auth::usuario();
        $template = $this->templateModel->buscarAprovadoParaEnvioPorCliente((int) ($_POST['template'] ?? 0), $usuario['CLI_ID']);
        if (!$template) {
            Session::flash('error', 'Template inválido.');
            $this->redirect('campanha');
            return;
        }
        $this->validarContaMetaParaEnvio((int) $template['MTA_ID'], (int) $usuario['CLI_ID']);
        $db = \Core\Database::getInstance();
        try {
            $db->beginTransaction();
            [$publico, $listaId, $etiquetas, $operador, $modo] = $this->resolverPublicoCampanha($usuario, $template);
            if (!$publico) throw new \InvalidArgumentException('Nenhum destinatário encontrado.');
            if (!isset($_POST['total_confirmado'], $_POST['assinatura_publico']) || (int) $_POST['total_confirmado'] !== count($publico) || !is_string($_POST['assinatura_publico']) || !hash_equals(\Services\SegmentacaoDestinatariosService::assinatura(array_column($publico, 'numero')), $_POST['assinatura_publico'])) {
                throw new \InvalidArgumentException('O público mudou. Confira a quantidade e tente novamente.');
            }

            $mapeamento = $_POST['variaveis'] ?? [];
            $componentes = json_decode($template['TMP_Componentes'], true);
            if (!is_array($componentes) || !is_array($mapeamento)) throw new \InvalidArgumentException('Variáveis inválidas.');
            $necessarias = [];
            foreach ($componentes as $comp) {
                $textos = [$comp['text'] ?? ''];
                foreach ($comp['buttons'] ?? [] as $btn) $textos[] = $btn['url'] ?? '';
                foreach ($textos as $texto) {
                    preg_match_all('/{{\s*([^{}]+?)\s*}}/', $texto, $matches);
                    foreach ($matches[1] as $v) $necessarias[trim($v)] = true;
                }
            }
            if (array_diff_key($necessarias, $mapeamento) || array_diff_key($mapeamento, $necessarias)) {
                throw new \InvalidArgumentException('Mapeie todas as variáveis do template.');
            }
            foreach ($publico as $item) {
                $dados = json_decode($item['dados_json'] ?? '{}', true);
                foreach ($mapeamento as $campo) {
                    if (!is_string($campo) || $campo === '' || !isset($dados[$campo]) || !is_scalar($dados[$campo]) || trim((string) $dados[$campo]) === '') {
                        throw new \InvalidArgumentException('Existem destinatários sem os dados necessários para as variáveis. Revise o público ou escolha outro template.');
                    }
                }
            }

            $contatoModel = new Contato();
            $ids = [];
            foreach ($publico as $item) {
                $id = $item['contato_id'] ?? $contatoModel->salvar([
                    'cliente_id'=>$usuario['CLI_ID'], 'nome'=>mb_substr($item['nome'] ?? '', 0, 150),
                    'telefone'=>$item['numero'], 'dados_json'=>'{}'
                ]);
                if (!$contatoModel->buscarPorClienteId($usuario['CLI_ID'], $id)) {
                    throw new \InvalidArgumentException('Existe um contato indisponível no público.');
                }
                $ids[(int) $id] = (int) $id;
            }
            if (count($ids) !== count($publico)) throw new \InvalidArgumentException('O público mudou. Confira os contatos.');
            $lista = $listaId ? (new ListaContato())->buscar($listaId, $usuario['CLI_ID']) : null;
            $nomes = [];
            foreach ((new \Models\Conversa())->listarEtiquetas($usuario['CLI_ID']) as $tag) {
                if (in_array((int) $tag['ETQ_ID'], $etiquetas, true)) $nomes[] = $tag['ETQ_Nome'];
            }
            $grupo = $this->lerGrupo($_POST['grupo'] ?? '');
            if ($grupo !== null && !$this->campanhaModel->gruposDisponiveis()) {
                throw new \InvalidArgumentException('A organização por grupos está indisponível.');
            }
            $campanhaId = $this->campanhaModel->salvar([
                'cliente_id'=>$usuario['CLI_ID'], 'template_id'=>$template['TMP_ID'], 'lista_id'=>$listaId,
                'segmentacao_json'=>json_encode(['lista_id'=>$listaId, 'lista_nome'=>$lista['LST_Nome'] ?? null, 'etiquetas_ids'=>$etiquetas, 'etiquetas_nomes'=>$nomes, 'operador'=>$operador, 'modo_etiquetas'=>$modo], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'nome'=>trim($_POST['nome'] ?? ''), 'descricao'=>trim($_POST['descricao'] ?? ''),
                'data_agendamento'=>!empty($_POST['data_agendamento']) ? $_POST['data_agendamento'] : date('Y-m-d H:i:s')
            ]);
            if ($grupo !== null) {
                $this->campanhaModel->definirGrupo((int) $campanhaId, (int) $usuario['CLI_ID'], $grupo);
            }
            $variavelModel = new CampanhaVariavel();
            foreach ($mapeamento as $variavel => $campo) $variavelModel->salvar($campanhaId, $variavel, $campo);
            $fila = new FilaEnvio();
            foreach ($ids as $id) $fila->adicionar($campanhaId, $id);
            $this->campanhaModel->atualizarTotalContatos($campanhaId, count($ids));
            if (\Services\EnvioCentralPrePagoService::usaPrePago((int) $usuario['CLI_ID'])) {
                (new \Services\EnvioPrePagoService())->reservar((int) $usuario['CLI_ID'], 'campanha:' . $campanhaId, count($ids));
            }
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            error_log('Campanha criação: ' . get_class($e));
            Session::flash('error', ($e instanceof \InvalidArgumentException || $e instanceof \DomainException) ? $e->getMessage() : 'Não foi possível criar a campanha.');
            $this->redirect('campanha');
            return;
        }
        if ($this->campanhaModel->contarPorCliente($usuario['CLI_ID']) === 1) {
            AnalyticsService::registrar('first_campaign_created', ['campaign_type'=>'scheduled', 'first_campaign'=>true]);
        }
        Session::flash('success', 'Campanha criada com ' . count($ids) . ' contatos.');
        $this->redirect('campanha');
    }

    public function renomear()
    {
        $this->validarCsrfPost();
        $clienteId = (int) Auth::usuario()['CLI_ID'];
        $id = (int) ($_POST['id'] ?? 0);
        $nome = is_string($_POST['nome'] ?? null) ? trim($_POST['nome']) : '';
        $db = \Core\Database::getInstance();

        try {
            if ($nome === '' || mb_strlen($nome) > 100) {
                throw new \DomainException('Informe um nome de campanha com até 100 caracteres.');
            }
            $db->beginTransaction();
            if (!(new Cliente())->buscarParaAtualizacao($clienteId)
                || !$this->campanhaModel->buscarPorCliente($id, $clienteId)) {
                throw new \DomainException('Campanha não encontrada.');
            }
            $this->campanhaModel->renomear($id, $clienteId, $nome);
            $db->commit();
            Session::flash('success', 'Nome da campanha atualizado.');
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            Session::flash('error', $e instanceof \DomainException ? $e->getMessage() : 'Não foi possível renomear a campanha.');
        }
        $this->redirect('campanha/detalhes&id=' . $id);
    }

    public function salvarFalhasEmLista()
    {
        $this->validarCsrfPost();
        $usuario = Auth::usuario();
        $clienteId = (int) $usuario['CLI_ID'];
        $id = (int) ($_POST['id'] ?? 0);
        $listaId = filter_var($_POST['lista'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $nome = is_string($_POST['nome_lista'] ?? null) ? trim($_POST['nome_lista']) : '';
        $db = \Core\Database::getInstance();

        try {
            $campanha = $this->campanhaModel->buscarPorCliente($id, $clienteId);
            if (!$campanha || !$this->podeSalvarFalhasEmLista($campanha, $usuario)) {
                throw new \DomainException('Campanha indisponível para esta operação.');
            }

            $fila = $this->campanhaModel->listarFilaPorCliente($id, $clienteId);
            $retornos = $this->campanhaModel->consultarRetornosMetaDaFila($fila, $clienteId);
            $destinatarios = $this->contatosFalhosParaLista($fila, $retornos);
            $assinatura = $_POST['assinatura'] ?? null;
            if (!$destinatarios || !is_string($assinatura) || !hash_equals($this->assinaturaFalhasParaLista($destinatarios), $assinatura)) {
                throw new \DomainException('Os contatos com falha mudaram. Confira o total e tente novamente.');
            }

            $listas = new ListaContato();
            $itens = new ListaContatoItem();
            $db->beginTransaction();
            if ($listaId === false) {
                throw new \DomainException('Selecione uma lista de destino.');
            }
            if ($listaId === 0) {
                if ($nome === '' || mb_strlen($nome) > 100) {
                    throw new \DomainException('Informe um nome de lista com até 100 caracteres.');
                }
                $listaId = (int) $listas->criar($clienteId, $nome);
            } else {
                $lista = $listas->buscar($listaId, $clienteId, true);
                if (!$lista || $lista['LST_Ativo'] !== 'S') {
                    throw new \DomainException('Lista de destino indisponível.');
                }
                foreach ($itens->listarContatos($listaId) as $contato) {
                    unset($destinatarios[\Services\TelefoneService::normalizar($contato['CON_Telefone'])]);
                }
            }
            $adicionados = $itens->adicionarContatosAtivos($listaId, $clienteId, array_values($destinatarios));
            if ($adicionados !== count($destinatarios)) {
                throw new \DomainException('A lista ou os contatos mudaram. Confira o total e tente novamente.');
            }
            $db->commit();
            Session::flash('success', $adicionados > 0
                ? sprintf('%d contato(s) adicionado(s) à lista.', $adicionados)
                : 'Os contatos já estão vinculados à lista de destino.');
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            Session::flash('error', $e instanceof \DomainException ? $e->getMessage() : 'Não foi possível salvar os contatos na lista.');
            $this->redirect('campanha/detalhes&id=' . $id);
            return;
        }

        $this->redirect('listaContato/visualizar&id=' . $listaId);
    }

    private function podeSalvarFalhasEmLista(array $campanha, array $usuario): bool
    {
        return in_array($campanha['CAM_Status'], ['finalizada', 'cancelada'], true)
            && in_array((int) $campanha['MTA_ID'], Auth::idsContasMetaPermitidas($usuario), true);
    }

    private function contatosFalhosParaLista(array $fila, array $retornos): array
    {
        $ativos = array_column($fila, 'CON_Ativo', 'CON_ID');
        $contatos = [];
        foreach ($this->destinatariosFalhos($fila, $retornos, true) as $numero => $id) {
            if (($ativos[$id] ?? null) === 'S') {
                $contatos[$numero] = $id;
            }
        }
        return $contatos;
    }

    private function assinaturaFalhasParaLista(array $contatos): string
    {
        return \Services\SegmentacaoDestinatariosService::assinatura(array_map(static fn ($numero, $id) => $numero . ':' . $id, array_keys($contatos), $contatos));
    }

    public function detalhes()
    {
        $id = $_GET['id'] ?? null;

        if(!$id){
            \Core\Session::flash(
                'error',
                'Campanha não informada.'
            );

            $this->redirect('campanha');
        }

        $usuario = Auth::usuario();

        $campanha =
            $this->campanhaModel->buscarPorCliente($id, $usuario['CLI_ID']);

        if(!$campanha){
            \Core\Session::flash('error', 'Campanha não encontrada.');
            $this->redirect('campanha');
        }

        $fila =
            $this->campanhaModel->listarFilaPorCliente($id, $usuario['CLI_ID']);

        $retornosMeta = $this->campanhaModel->consultarRetornosMetaDaFila($fila, (int) $usuario['CLI_ID']);
        $contasRegistradas = array_values(array_unique(array_map('intval', array_column($retornosMeta, 'MTA_ID'))));
        $contasRemetentes = $contasRegistradas;
        if (!$contasRemetentes && !empty($campanha['MTA_ID'])) {
            $contasRemetentes = [(int) $campanha['MTA_ID']];
        }
        $dadosRemetentes = (new MetaConta())->identificarContasPorCliente((int) $usuario['CLI_ID'], $contasRemetentes);
        $totalEntregues = 0;
        $totalFalhasFila = 0;
        $falhasFaturamentoMeta = 0;
        $falhasPorCodigo = [];
        foreach ($fila as &$itemFila) {
            $retornoMeta = $retornosMeta[$itemFila['FIL_MessageId'] ?? ''] ?? [];
            $status = Campanha::statusRelatorio($itemFila['FIL_Status'], $retornoMeta);
            $itemFila['status_relatorio'] = $status;

            if (in_array($status, ['delivered', 'read'], true)) {
                $totalEntregues++;
            } elseif ($status === 'erro') {
                $totalFalhasFila++;
                $codigo = ($retornoMeta['MSG_CodigoErro'] ?? '') ?: ($retornoMeta['codigo_falha_registrada'] ?? null);
                $itemFila['erro_detalhes'] = MetaErrorMessageService::detalhes(
                    $itemFila['FIL_Retorno'] ?? null,
                    ($retornoMeta['MSG_MensagemErro'] ?? '') ?: ($itemFila['FIL_Erro'] ?? null),
                    $codigo
                );
                $codigo = (string) ($codigo ?: MetaErrorMessageService::codigoDoRetorno($itemFila['FIL_Retorno'] ?? null) ?: 'sem_codigo');
                $itemFila['codigo_falha'] = $codigo;
                $falhasPorCodigo[$codigo] ??= ['total' => 0, 'rotulo' => $codigo === 'sem_codigo'
                    ? 'Sem código informado' : $itemFila['erro_detalhes']['resumo']];
                $falhasPorCodigo[$codigo]['total']++;
                if ($codigo === '131042') {
                    $falhasFaturamentoMeta++;
                }
            }
        }
        unset($itemFila);

        $reenvio = null;
        if ($campanha['CAM_Status'] === 'finalizada'
            && in_array((int) $campanha['MTA_ID'], Auth::idsContasMetaPermitidas($usuario), true)) {
            $destinatarios = $this->destinatariosFalhos($fila, $retornosMeta, false, $codigosReenvio);
            if ($destinatarios) {
                $clienteId = (int) $usuario['CLI_ID'];
                $metaId = (int) $campanha['MTA_ID'];
                $conversas = new \Models\Conversa();
                $etiquetas = $conversas->listarEtiquetas($clienteId);
                $mapaEtiquetas = $etiquetas ? $conversas->etiquetasAtivasPorTelefone($clienteId, $metaId, array_keys($destinatarios)) : [];
                $token = bin2hex(random_bytes(32));
                $reenvio = [
                    'token' => $token,
                    'destinatarios' => $destinatarios,
                    'codigos' => $codigosReenvio,
                    'nomes' => array_column($fila, 'CON_Nome', 'CON_ID'),
                    'etiquetas' => $etiquetas,
                    'mapa_etiquetas' => $mapaEtiquetas,
                ];
                Session::set('campanha_reenvio', [
                    'token' => $token,
                    'campanha' => (int) $id,
                    'cliente' => $clienteId,
                    'meta_id' => $metaId,
                    'destinatarios' => $destinatarios,
                    'codigos' => $codigosReenvio,
                    'mapa_etiquetas' => $mapaEtiquetas,
                ]);
            }
        }

        $falhasParaLista = $this->podeSalvarFalhasEmLista($campanha, $usuario)
            ? $this->contatosFalhosParaLista($fila, $retornosMeta)
            : [];

        $this->view(
            'campanhas/detalhes',
            [
                'titulo' => 'Detalhes da Campanha',
                'campanha' => $campanha,
                'gruposDisponiveis' => $this->campanhaModel->gruposDisponiveis(),
                'grupos' => $this->campanhaModel->listarGrupos((int) $usuario['CLI_ID']),
                'remetenteRegistrado' => (bool) $contasRegistradas,
                'contasRemetentes' => $contasRemetentes,
                'dadosRemetentes' => $dadosRemetentes,
                'fila' => $fila,
                'totalFalhasFila' => $totalFalhasFila,
                'totalEntregues' => $totalEntregues,
                'falhasFaturamentoMeta' => $falhasFaturamentoMeta,
                'reenvio' => $reenvio,
                'falhasPorCodigo' => $falhasPorCodigo,
                'totalFalhasParaLista' => count($falhasParaLista),
                'assinaturaFalhasParaLista' => $this->assinaturaFalhasParaLista($falhasParaLista),
                'listasDestinoFalhas' => $falhasParaLista ? (new ListaContato())->listarPorCliente($usuario['CLI_ID']) : []
            ]
        );
    }

    public function cancelar()
    {
        $this->validarCsrfPost();

        $usuario = Auth::usuario();

        $id = $_POST['id'] ?? null;

        if(!$id){

            \Core\Session::flash(
                'error',
                'Campanha não informada.'
            );

            $this->redirect('campanha');
        }

        if(!$this->campanhaModel->cancelar($id, $usuario['CLI_ID'])){
            \Core\Session::flash('error', 'Campanha não encontrada ou não pode mais ser cancelada.');
            $this->redirect('campanha');
            return;
        }

        \Core\Session::flash(
            'success',
            'Campanha cancelada com sucesso.'
        );

        $this->redirect('campanha/detalhes&id=' . $id);
    }

    public function preview()
    {
        $usuario = Auth::usuario();

        $id = $_GET['id'];

        $campanha =
            $this->campanhaModel
            ->buscarPorCliente($id, $usuario['CLI_ID']);

        if(!$campanha){
            \Core\Session::flash('error', 'Campanha não encontrada.');
            $this->redirect('campanha');
        }





        $contato =
            $this->campanhaModel
            ->buscarContatoExemploPorCliente($id, $usuario['CLI_ID']);





        $variavelModel =
            new CampanhaVariavel();





        $variaveis =
            $variavelModel
            ->listarPorCampanha($id);





        $dadosContato =
            json_decode(
                $contato['CON_DadosJson'],
                true
            );





        $componentes =
            json_decode(
                $campanha['TMP_Componentes'],
                true
            );





        $body = '';

        foreach($componentes as $comp){

            if(
                strtoupper($comp['type'])
                == 'BODY'
            ){

                $body =
                    $comp['text'];

            }

        }






        foreach($variaveis as $var){

            $valor =
                $dadosContato[
                    $var['CPV_Campo']
                ] ?? '';

            $body =
                str_replace(

                    '{{'
                    . $var['CPV_Variavel']
                    . '}}',

                    $valor,

                    $body

                );

        }






        $this->view(

            'campanhas/preview',

            [

                'titulo' =>
                    'Pré-visualização',

                'campanha' =>
                    $campanha,

                'contato' =>
                    $contato,

                'variaveis' =>
                    $variaveis,

                'mensagem' =>
                    $body

            ]

        );
    }

    private function destinatariosFalhos(array $fila, array $retornos, bool $normalizarNumero = false, ?array &$codigos = null): array
    {
        $falhos = [];
        $codigos = [];
        $excluidos = [];
        foreach ($fila as $item) {
            $numero = preg_replace('/\D+/', '', (string) $item['CON_Telefone']);
            if ($normalizarNumero) {
                $numero = \Services\TelefoneService::normalizar($numero);
            }
            if ($numero === '') {
                continue;
            }

            $messageId = $item['FIL_MessageId'] ?? '';
            $retorno = $retornos[$messageId] ?? [];
            $status = Campanha::statusRelatorio($item['FIL_Status'], $retorno);
            $statusMeta = \Services\MensagemStatusService::normalizar($retorno['MSG_Status'] ?? null);
            $falhaRegistrada = $retorno['codigo_falha_registrada'] ?? null;
            $codigo = ($retorno['MSG_CodigoErro'] ?? '') ?: ($falhaRegistrada ?: MetaErrorMessageService::codigoDoRetorno($item['FIL_Retorno'] ?? null));
            $falhaConfirmada = $status === 'erro'
                && (($messageId === '' && empty($item['FIL_DataEnvio']))
                    || $statusMeta === 'failed' || $falhaRegistrada !== null);

            if (!$falhaConfirmada || $codigo === '131050') {
                $excluidos[$numero] = true;
                continue;
            }

            $falhos[$numero] ??= (int) $item['CON_ID'];
            $codigos[$numero] ??= (string) ($codigo ?: 'sem_codigo');
        }

        $destinatarios = array_diff_key($falhos, $excluidos);
        $codigos = array_intersect_key($codigos, $destinatarios);
        ksort($destinatarios);
        return $destinatarios;
    }

    private function filtrarPublicoReenvio(
        array $destinatarios, array $mapa, array $etiquetas, string $modo, array $removidos
    ): array {
        return array_filter($destinatarios, static function ($telefone) use ($mapa, $etiquetas, $modo, $removidos): bool {
            if (isset($removidos[$telefone])) {
                return false;
            }
            $marcado = (bool) array_intersect($mapa[$telefone] ?? [], $etiquetas);
            return $modo === 'incluir' ? $marcado : !$marcado;
        }, ARRAY_FILTER_USE_KEY);
    }

    public function reenviarFalhas()
    {
        $this->validarCsrfPost();
        $usuario = Auth::usuario();
        $clienteId = (int) $usuario['CLI_ID'];
        $id = (int) ($_POST['id'] ?? 0);
        $origem = 'campanha/detalhes&id=' . $id;
        $reenvio = Session::get('campanha_reenvio');
        $token = $_POST['token'] ?? null;
        if (!$reenvio || $reenvio['cliente'] !== $clienteId || $reenvio['campanha'] !== $id
            || !is_string($token) || !hash_equals($reenvio['token'], $token)) {
            Session::flash('error', 'Abra novamente a campanha e confira os destinatários do reenvio.');
            $this->redirect($origem);
            return;
        }

        $campanha = $this->campanhaModel->buscarPorCliente($id, $clienteId);
        if (!$campanha || $campanha['CAM_Status'] !== 'finalizada') {
            Session::flash('error', 'Somente campanhas finalizadas podem ser reenviadas.');
            $this->redirect('campanha');
            return;
        }

        $template = $this->templateModel->buscarAprovadoParaEnvioPorCliente((int) $campanha['TMP_ID'], $clienteId);
        if (!$template) {
            Session::flash('error', 'O template da campanha original não está disponível para envio.');
            $this->redirect($origem);
            return;
        }
        if (!in_array((int) $template['MTA_ID'], Auth::idsContasMetaPermitidas($usuario), true)) {
            Session::flash('error', 'Você não tem permissão para enviar por este número.');
            $this->redirect($origem);
            return;
        }
        $metaId = (int) $template['MTA_ID'];
        if ($metaId !== ($reenvio['meta_id'] ?? null)) {
            Session::flash('error', 'O número da campanha mudou. Confira novamente o público do reenvio.');
            $this->redirect($origem);
            return;
        }
        $this->validarContaMetaParaEnvio((int) $template['MTA_ID'], $clienteId);

        $db = \Core\Database::getInstance();
        try {
            $data = trim((string) ($_POST['data_agendamento'] ?? ''));
            $agendamento = $data === '' ? new \DateTimeImmutable() : \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $data);
            if (!$agendamento || ($data !== '' && ($agendamento->format('Y-m-d\TH:i') !== $data || $agendamento <= new \DateTimeImmutable()))) {
                throw new \DomainException('Escolha uma data e horário futuros ou deixe o campo em branco para enviar assim que possível.');
            }

            $db->beginTransaction();
            $fila = $this->campanhaModel->listarFilaPorCliente($id, $clienteId);
            $destinatarios = $this->destinatariosFalhos($fila, $this->campanhaModel->consultarRetornosMetaDaFila($fila, $clienteId), false, $codigosAtuais);
            $codigosSelecionados = $_POST['codigos_reenvio'] ?? [];
            $codigosPrevistos = $reenvio['codigos'] ?? [];
            if (!is_array($codigosSelecionados) || !$codigosSelecionados) {
                throw new \DomainException('Selecione os códigos de falha para o reenvio.');
            }
            foreach ($codigosSelecionados as $codigo) {
                if (!is_string($codigo) || !in_array($codigo, $codigosPrevistos, true)) {
                    throw new \DomainException('Confira os códigos de falha selecionados.');
                }
            }
            $destinatarios = array_intersect_key($destinatarios, array_intersect($codigosAtuais, $codigosSelecionados));
            $previstosPorCodigo = array_intersect_key(
                $reenvio['destinatarios'],
                array_intersect($codigosPrevistos, $codigosSelecionados)
            );
            $modo = $_POST['modo_etiquetas'] ?? 'excluir';
            $etiquetasSelecionadas = $_POST['etiquetas_reenvio'] ?? [];
            if (!in_array($modo, ['incluir', 'excluir'], true) || !is_array($etiquetasSelecionadas)
                || ($modo === 'incluir' && !$etiquetasSelecionadas)) {
                throw new \DomainException('Selecione as etiquetas para definir o público do reenvio.');
            }

            $removidos = [];
            $exclusaoManual = $_POST['telefones_removidos'] ?? '';
            if (!is_string($exclusaoManual)) {
                throw new \DomainException('Seleção de contatos inválida.');
            }
            foreach ($exclusaoManual === '' ? [] : explode(',', $exclusaoManual) as $telefone) {
                if (!isset($reenvio['destinatarios'][$telefone])) {
                    throw new \DomainException('Seleção de contatos inválida.');
                }
                $removidos[$telefone] = true;
            }

            $mapaAtual = [];
            if ($etiquetasSelecionadas) {
                $conversas = new \Models\Conversa();
                $etiquetasPermitidas = array_map('strval', array_column($conversas->listarEtiquetas($clienteId), 'ETQ_ID'));
                foreach ($etiquetasSelecionadas as $etiqueta) {
                    if (!is_string($etiqueta) || !in_array($etiqueta, $etiquetasPermitidas, true)) {
                        throw new \DomainException('As etiquetas selecionadas mudaram. Confira o público do reenvio.');
                    }
                }
                $mapaAtual = $conversas->etiquetasAtivasPorTelefone($clienteId, $metaId, array_keys($destinatarios));
            }

            $previstos = $this->filtrarPublicoReenvio(
                $previstosPorCodigo, $reenvio['mapa_etiquetas'], $etiquetasSelecionadas, $modo, $removidos
            );
            $destinatarios = $this->filtrarPublicoReenvio($destinatarios, $mapaAtual, $etiquetasSelecionadas, $modo, $removidos);
            if (!$destinatarios || $destinatarios !== $previstos) {
                throw new \DomainException('O público de reenvio mudou ou ficou vazio. Confira os destinatários e tente novamente.');
            }

            $sufixo = ' — Reenvio #' . $id;
            $novoId = $this->campanhaModel->salvar([
                'cliente_id' => $clienteId,
                'template_id' => (int) $template['TMP_ID'],
                'segmentacao_json' => json_encode(['campanha_origem_id' => $id], JSON_THROW_ON_ERROR),
                'nome' => mb_substr($campanha['CAM_Nome'], 0, 100 - mb_strlen($sufixo)) . $sufixo,
                'descricao' => $campanha['CAM_Descricao'],
                'data_agendamento' => $agendamento->format('Y-m-d H:i:s'),
                'midia_header' => [
                    'tipo' => $campanha['CAM_HeaderMidiaTipo'],
                    'media_id' => $campanha['CAM_HeaderMidiaId'],
                    'nome_original' => $campanha['CAM_HeaderMidiaNome'],
                    'mime' => $campanha['CAM_HeaderMidiaMime'],
                    'tamanho' => $campanha['CAM_HeaderMidiaTamanho'],
                ],
            ]);

            if (($campanha['CAM_Grupo'] ?? null) !== null) {
                $this->campanhaModel->definirGrupo((int) $novoId, $clienteId, $campanha['CAM_Grupo']);
            }

            $variaveis = new CampanhaVariavel();
            foreach ($variaveis->listarPorCampanha($id) as $variavel) {
                $variaveis->salvar($novoId, $variavel['CPV_Variavel'], $variavel['CPV_Campo']);
            }
            $filaModel = new FilaEnvio();
            foreach ($destinatarios as $contatoId) {
                $filaModel->adicionar($novoId, $contatoId);
            }
            $total = count($destinatarios);
            $this->campanhaModel->atualizarTotalContatos($novoId, $total);
            if (\Services\EnvioCentralPrePagoService::usaPrePago($clienteId)) {
                (new \Services\EnvioPrePagoService())->reservar($clienteId, 'campanha:' . $novoId, $total);
            }

            $db->commit();
            Session::remove('campanha_reenvio');
            Session::flash('success', 'Campanha de reenvio agendada para ' . $total . ' destinatários.');
            $this->redirect('campanha/detalhes&id=' . $novoId);
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            error_log('Campanha reenvio: ' . get_class($e));
            Session::flash('error', $e instanceof \DomainException ? $e->getMessage() : 'Não foi possível criar a campanha de reenvio.');
            $this->redirect($origem);
        }
    }

    public function reagendar()
    {
        $this->validarCsrfPost();

        $usuario = Auth::usuario();

        $id =
            $_POST['id'] ?? null;

        $dataAgendamento =
            $_POST['data_agendamento'] ?? null;

        if(!$id || !$dataAgendamento){

            \Core\Session::flash(
                'error',
                'Informe a campanha e a nova data de envio.'
            );

            $this->redirect('campanha');

            return;
        }

        $campanha = $this->campanhaModel->buscarPorCliente($id, $usuario['CLI_ID']);
        if(!$campanha){
            Session::flash('error', 'Campanha não encontrada.');
            $this->redirect('campanha');
        }

        $this->validarContaMetaParaEnvio((int) $campanha['MTA_ID'], (int) $usuario['CLI_ID']);

        if (\Services\EnvioCentralPrePagoService::usaPrePago((int) $usuario['CLI_ID'])) {
            $reagendada = $this->campanhaModel->reagendarPrePago((int) $id, (int) $usuario['CLI_ID'], $dataAgendamento);
            Session::flash($reagendada ? 'success' : 'error', $reagendada
                ? 'Campanha reagendada com sucesso.'
                : 'Escolha uma nova data para uma campanha que ainda esteja agendada.');
            $this->redirect('campanha/detalhes&id=' . $id);
            return;
        }

        $this->campanhaModel->reagendar(
            $id,
            $usuario['CLI_ID'],
            $dataAgendamento
        );

        $this->campanhaModel->resetarFilaPorCliente(
            $id,
            $usuario['CLI_ID']
        );

        \Core\Session::flash(
            'success',
            'Campanha reagendada com sucesso.'
        );

        $this->redirect(
            'campanha/detalhes&id=' . $id
        );
    }

    public function enviarTeste()
    {
        $this->validarCsrfPost();

        $usuario = Auth::usuario();

        $campanhaId =
            $_POST['campanha_id'];

        $telefone =
            $_POST['telefone'];

        $campanha =
            $this->campanhaModel->buscarPorCliente($campanhaId, $usuario['CLI_ID']);

        if(!$campanha){
            \Core\Session::flash('error', 'Campanha não encontrada.');
            $this->redirect('campanha');
        }


        $this->validarContaMetaParaEnvio((int) $campanha['MTA_ID'], (int) $usuario['CLI_ID']);

        $contato =
            $this->campanhaModel->buscarContatoExemploPorCliente($campanhaId, $usuario['CLI_ID']);

        $variavelModel =
            new \Models\CampanhaVariavel();

        $variaveis =
            $variavelModel->listarPorCampanha($campanhaId);

        $dadosContato =
            json_decode(
                $contato['CON_DadosJson'],
                true
            );

        if(!is_array($dadosContato)){
            $dadosContato = [];
        }

        $parametros = [];

        foreach($variaveis as $var){

            $campo =
                $var['CPV_Campo'];

            $parametros[$var['CPV_Variavel']] =
                $dadosContato[$campo] ?? '';

        }

        try{
            $telefone =
                preg_replace(
                    '/\D/',
                    '',
                    $_POST['telefone']
                );
                
            $telefone = '55' . $telefone;

            $meta =
                new MetaService(
                    $campanha['MTA_ID'],
                    $usuario['CLI_ID']
                );

            $retorno =
                $meta->peloEnvioDireto('teste-campanha')->enviarTemplate(
                    $telefone,
                    $campanha,
                    $parametros
                );

            if(isset($retorno['messages'][0]['id'])){

                \Core\Session::flash(
                    'success',
                    'Mensagem de teste enviada com sucesso.'
                );

            }else{

                \Core\Session::flash(
                    'error',
                    $retorno['error']['message']
                    ?? 'Erro ao enviar teste.'
                );

            }

        }catch(\Exception $e){

            \Core\Session::flash(
                'error',
                $e->getMessage()
            );

        }

        $this->redirect(
            'campanha/preview&id=' . $campanhaId
        );
    }

    private function validarContaMetaParaEnvio(int $metaId, int $clienteId): void
    {
        $conta = (new MetaConta())->buscarPorCliente($metaId, $clienteId);
        if(!$conta){
            Session::flash('error', 'Conta Meta não encontrada para este cliente.');
            $this->redirect('campanha');
        }

        $aptidao = MetaHealthService::avaliarAptidaoEnvio($conta);
        if(!$aptidao['permitido']){
            Session::flash('error', $aptidao['mensagem']);
            $this->redirect('campanha');
        }
    }

}
