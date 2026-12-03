<?php

namespace Controllers;

use Core\Controller;
use Core\Auth;
use Core\Session;
use Models\TemplateMeta;
use Models\MetaConta;
use Services\MetaService;
use Services\TemplateMediaPreviewService;
use Exception;

class TemplateController extends Controller
{
    private $templateModel;

    private $metaModel;





    public function __construct()
    {
        Auth::clienteAdmin();

        $this->templateModel =
            new TemplateMeta();

        $this->metaModel =
            new MetaConta();
    }





    public function index()
    {
        $usuario = Auth::usuario();

        $contas =
            $this->metaModel
            ->listarPorUsuario($usuario);

        $metaSelecionada = (int) ($_GET['meta_id'] ?? 0);
        if(count($contas) === 1){
            $metaSelecionada = (int) $contas[0]['MTA_ID'];
        }
        if($metaSelecionada && !$this->metaModel->buscarPorUsuario($metaSelecionada, $usuario)){
            $metaSelecionada = 0;
        }

        // Uma única conta: sincroniza uma vez neste carregamento, sem redirect.
        // Não impede o acesso à lista local se a Meta estiver indisponível.
        if(count($contas) === 1 && !isset($_GET['meta_id'])){
            $metaId = (int) ($contas[0]['MTA_ID'] ?? 0);
            if($metaId > 0){
                try{
                    $this->sincronizarConta($metaId, $usuario);
                }catch(\Throwable $e){
                    error_log('Falha na sincronização automática de templates: ' . $e->getMessage());
                }
            }
        }

        $templates =
            $this->templateModel
            ->listarPorUsuario($usuario);
        if($metaSelecionada){
            $templates = array_values(array_filter($templates, function($t) use ($metaSelecionada){
                return (int) $t['MTA_ID'] === $metaSelecionada;
            }));
        }

        $this->view(
            'templates/index',
            [

                'titulo' => 'Templates',

                'templates' => $templates,

                'contas' => $contas,
                'metaSelecionada' => $metaSelecionada

            ]
        );
    }

    public function criar()
    {
        $this->validarCsrfPost();

        $usuario = Auth::usuario();

        $metaId =
            (int) ($_POST['meta'] ?? 0);

        if(!$this->metaModel->buscarPorUsuario($metaId, $usuario)){
            Session::flash('error', 'Conta Meta inválida.');
            $this->redirect('template&meta_id=' . $metaId);
        }





        $meta =
            new MetaService($metaId, $usuario['CLI_ID']);





        $previewLocal = null;
        $headerTipo = strtoupper((string) ($_POST['header_tipo'] ?? ''));

        try{
            if(in_array($headerTipo, ['IMAGE', 'VIDEO', 'DOCUMENT'], true)){
                if(empty($_FILES['header_media']) || ($_FILES['header_media']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK){
                    throw new Exception('Selecione uma mídia válida para o cabeçalho do template.');
                }
                $previewService = new TemplateMediaPreviewService();
                $previewLocal = $previewService->salvarCopiaPreview(
                    $_FILES['header_media'],
                    $headerTipo
                );
            }

            $response =
                $meta->criarTemplate($_POST);
        }catch(Exception $e){
            if($previewLocal){
                (new TemplateMediaPreviewService())->removerCopia($previewLocal);
            }
            Session::flash('error', $e->getMessage());
            $this->redirect('template&meta_id=' . $metaId);
        }





        if(!empty($response['id']) && empty($response['error']) && (int)($response['http_code'] ?? 0) >= 200 && (int)($response['http_code'] ?? 0) < 300){
            if(in_array($headerTipo, ['IMAGE', 'VIDEO', 'DOCUMENT'], true) && !$previewLocal){
                error_log('Template de mídia criado sem cópia local: ' . ($response['id'] ?? ''));
            }

            if(!empty($response['template_local'])){
                $templateLocal = $response['template_local'];
                $templateLocal['id'] = $response['id'];
                $templateLocal['status'] = $response['status'] ?? ($templateLocal['status'] ?? 'PENDING');

                if($previewLocal){
                    $templateLocal['header_media_url_exemplo'] = $previewLocal['url'];
                    $templateLocal['header_media_nome'] = $previewLocal['nome_original'];
                    $templateLocal['header_media_tipo'] = $previewLocal['tipo'];
                }

                $salvo = $this->templateModel->salvarOuAtualizar(
                    $metaId,
                    $templateLocal
                );
                if(!$salvo){
                    error_log('Falha ao persistir template Meta: ' . $response['id']);
                    Session::flash('error', 'Template criado na Meta, mas não foi salvo localmente. Contate o suporte antes de enviar mensagens.');
                    $this->redirect('template&meta_id=' . $metaId);
                }
            }

            Session::flash(
                'success',
                'Template enviado para aprovação.'
            );

        }else{

            if($previewLocal){
                (new TemplateMediaPreviewService())->removerCopia($previewLocal);
            }

            Session::set(
                'template_meta_error_modal',
                $this->extrairErroTemplateMeta($response)
            );
        }






        $this->redirect(
            'template&meta_id=' . $metaId
        );
    }



    public function editar()
    {
        $this->validarCsrfPost();

        $usuario = Auth::usuario();
        $id = (int) ($_POST['id'] ?? 0);

        $template = $this->templateModel->buscarPorUsuario($id, $usuario);

        if(!$template){
            Session::flash('error', 'Template inválido.');
            $this->redirect('template');
        }

        Session::flash(
            'error',
            'Templates aprovados pela Meta podem exigir criação de um novo template para alteração.'
        );

        $this->redirect('template');
    }



    public function sincronizar()
    {
        $this->validarCsrfPost();

        $usuario = Auth::usuario();

        $metaId = (int) ($_POST['meta'] ?? 0);

        if(!$this->metaModel->buscarPorUsuario($metaId, $usuario)){
            Session::flash('error', 'Conta Meta inválida.');
            $this->redirect('template');
        }





        try{
            $sincronizado = $this->sincronizarConta($metaId, $usuario);
        }catch(\Throwable $e){
            error_log('Falha na sincronização manual de templates: ' . $e->getMessage());
            $sincronizado = false;
        }

        Session::flash(
            $sincronizado !== false ? 'success' : 'error',
            $sincronizado === false ? 'Erro ao buscar templates.' : ($sincronizado === 0 ? 'Não existem templates a sincronizar nesta conta Meta.' : $sincronizado . ' template(s) sincronizado(s).')
        );

        $this->redirect(
            'template&meta_id=' . $metaId
        );
    }

    private function sincronizarConta($metaId, $usuario)
    {
        $meta = new MetaService($metaId, $usuario['CLI_ID']);
        $retorno = $meta->buscarTemplates();

        if(!isset($retorno['data']) || !is_array($retorno['data'])){
            return false;
        }

        $idsMeta = [];
        foreach($retorno['data'] as $template){
            $idsMeta[] = $template['id'];
            if(!$this->templateModel->salvarOuAtualizar($metaId, $template)) return false;
        }

        $this->templateModel->inativarAusentes($metaId, $idsMeta);
        return count($idsMeta);
    }

    public function inativar()
    {
        $this->validarCsrfPost();

        $usuario = Auth::usuario();

        $id = (int) ($_POST['id'] ?? 0);

        if($id <= 0){

            Session::flash(
                'error',
                'Template não informado.'
            );

            $this->redirect('template');
        }

        $this->templateModel->inativarPorUsuario(
            $id,
            $usuario
        );

        Session::flash(
            'success',
            'Template removido da listagem.'
        );

        $this->redirect('template');
    }




    private function extrairErroTemplateMeta($response)
    {
        $modal = [
            'titulo' => 'Não foi possível criar o template',
            'destaque' => '',
            'mensagem' => 'Não foi possível criar o template na Meta. Verifique os dados informados e tente novamente.'
        ];

        if(!is_array($response)){
            return $modal;
        }

        $erro = $response['error'] ?? [];

        if(!is_array($erro)){
            return $modal;
        }

        $tituloUsuario = trim((string) ($erro['error_user_title'] ?? ''));
        $mensagemUsuario = trim((string) ($erro['error_user_msg'] ?? ''));

        if($mensagemUsuario !== ''){
            $modal['destaque'] = $tituloUsuario;
            $modal['mensagem'] = $this->erroCategoriaTemplateEmProcessamento($tituloUsuario, $mensagemUsuario)
                ? 'Já existe um template com este nome e idioma em processamento/exclusão na Meta. Aguarde o prazo informado pela Meta ou utilize outro nome para o template.'
                : $mensagemUsuario;

            return $modal;
        }

        if(!empty($erro['message'])){
            $modal['destaque'] = $tituloUsuario;
            $modal['mensagem'] = (string) $erro['message'];

            return $modal;
        }

        return $modal;
    }

    private function erroCategoriaTemplateEmProcessamento($titulo, $mensagem)
    {
        $texto = mb_strtolower((string) $titulo . ' ' . (string) $mensagem, 'UTF-8');

        return strpos($texto, 'categoria') !== false
            && (
                strpos($texto, 'exclu') !== false
                || strpos($texto, 'process') !== false
                || strpos($texto, 'alterar a categoria') !== false
            );
    }


}
