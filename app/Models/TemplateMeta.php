<?php

namespace Models;

use Core\Database;
use PDO;

class TemplateMeta
{
    private $db;

    private $colunasHeaderExistem;





    public function __construct()
    {
        $this->db =
            Database::getInstance();
    }






    private function escopoUsuario($usuario)
    {
        $clienteId = (int) ($usuario['CLI_ID'] ?? ($usuario['cliente_id'] ?? 0));
        $metaIds = \Core\Auth::idsContasMetaPermitidas($usuario);

        return [$clienteId, $metaIds];
    }

    private function whereEscopoUsuario($usuario, $alias = 't')
    {
        list($clienteId, $metaIds) = $this->escopoUsuario($usuario);

        if($clienteId <= 0 || empty($metaIds)){
            return ['1 = 0', []];
        }

        $placeholders = implode(', ', array_fill(0, count($metaIds), '?'));

        return [
            "m.CLI_ID = ? AND {$alias}.MTA_ID IN ($placeholders)",
            array_merge([$clienteId], array_map('intval', $metaIds))
        ];
    }

    public function listarPorUsuario($usuario)
    {
        list($where, $params) = $this->whereEscopoUsuario($usuario, 't');
        $sql = $this->db->prepare("\n            SELECT t.*, m.MTA_Nome\n            FROM templates_meta t\n            INNER JOIN meta_contas m ON m.MTA_ID = t.MTA_ID\n            WHERE $where\n            AND t.TMP_Ativo = 'S'\n            AND m.MTA_Ativo = 'S'\n            ORDER BY t.TMP_ID DESC\n        ");
        $sql->execute($params);
        return $sql->fetchAll(PDO::FETCH_ASSOC);
    }

    public function listarAprovadosParaEnvioPorUsuarioConta($usuario, $metaId)
    {
        list($where, $params) = $this->whereEscopoUsuario($usuario, 't');
        $params[] = (int) $metaId;
        $sql = $this->db->prepare("\n            SELECT t.*, m.MTA_Nome\n            FROM templates_meta t\n            INNER JOIN meta_contas m ON m.MTA_ID = t.MTA_ID\n            WHERE $where\n            AND t.MTA_ID = ?\n            AND t.TMP_Ativo = 'S'\n            AND t.TMP_Status = 'APPROVED'\n            AND m.MTA_Ativo = 'S'\n            ORDER BY t.TMP_Nome ASC, t.TMP_Idioma ASC\n        ");
        $sql->execute($params);
        return $sql->fetchAll(PDO::FETCH_ASSOC);
    }

    public function buscarPorUsuario($id, $usuario)
    {
        list($where, $params) = $this->whereEscopoUsuario($usuario, 't');
        array_unshift($params, (int) $id);
        $sql = $this->db->prepare("\n            SELECT t.*\n            FROM templates_meta t\n            INNER JOIN meta_contas m ON m.MTA_ID = t.MTA_ID\n            WHERE t.TMP_ID = ?\n            AND $where\n            AND t.TMP_Ativo = 'S'\n            AND m.MTA_Ativo = 'S'\n            LIMIT 1\n        ");
        $sql->execute($params);
        return $sql->fetch(PDO::FETCH_ASSOC);
    }

    public function buscarAprovadoParaEnvioPorUsuario($id, $usuario, $metaId)
    {
        $template = $this->buscarPorUsuario($id, $usuario);
        if(!$template || (int) $template['MTA_ID'] !== (int) $metaId || ($template['TMP_Status'] ?? '') !== 'APPROVED'){
            return false;
        }
        return $template;
    }

    public function inativarPorUsuario($id, $usuario)
    {
        list($where, $params) = $this->whereEscopoUsuario($usuario, 't');
        array_unshift($params, (int) $id);
        $sql = $this->db->prepare("\n            UPDATE templates_meta t\n            INNER JOIN meta_contas m ON m.MTA_ID = t.MTA_ID\n            SET t.TMP_Ativo = 'N'\n            WHERE t.TMP_ID = ?\n            AND $where\n        ");
        return $sql->execute($params);
    }


    private function extrairHeaderMetadados(array $componentes, array $template = [])
    {
        $dados = [
            'tipo' => null,
            'modo' => 'nenhuma',
            'url_exemplo' => $template['header_media_url_exemplo'] ?? null,
            'handle' => $template['header_media_handle'] ?? null,
            'documento_nome' => $template['header_media_nome'] ?? null
        ];

        foreach($componentes as $componente){
            if(($componente['type'] ?? '') != 'HEADER'){
                continue;
            }

            if(empty($dados['url_exemplo']) && !empty($componente['media_url'])){
                $dados['url_exemplo'] = $componente['media_url'];
            }

            $tipo = strtoupper((string) ($componente['format'] ?? ''));
            $dados['tipo'] = $template['header_media_tipo'] ?? ($tipo ?: null);

            if(in_array($tipo, ['IMAGE', 'VIDEO', 'DOCUMENT'], true)){
                $dados['modo'] = 'estatica';
                $handles = $componente['example']['header_handle'] ?? [];
                if(is_array($handles) && !empty($handles[0])){
                    $dados['handle'] = $template['header_media_handle'] ?? $handles[0];
                }
                $dados['documento_nome'] = $template['header_media_nome'] ?? ($componente['media_name'] ?? null);
            }

            break;
        }

        return $dados;
    }



    private function colunasHeaderExistem()
    {
        if($this->colunasHeaderExistem !== null){
            return $this->colunasHeaderExistem;
        }

        $sql = $this->db->prepare(""
            . "SELECT COUNT(*) "
            . "FROM INFORMATION_SCHEMA.COLUMNS "
            . "WHERE TABLE_SCHEMA = DATABASE() "
            . "AND TABLE_NAME = 'templates_meta' "
            . "AND COLUMN_NAME IN ("
            . "'TMP_HeaderTipo',"
            . "'TMP_HeaderMidiaModo',"
            . "'TMP_HeaderMidiaUrlExemplo',"
            . "'TMP_HeaderMidiaHandle',"
            . "'TMP_HeaderDocumentoNome'"
            . ")"
        );

        $sql->execute();

        $this->colunasHeaderExistem = ((int) $sql->fetchColumn()) === 5;

        return $this->colunasHeaderExistem;
    }


    private function preservarHeaderMetadadosLocais(array $novos, $existente)
    {
        if(!$existente || !$this->colunasHeaderExistem()){
            return $novos;
        }

        $sql = $this->db->prepare("
            SELECT
                TMP_HeaderTipo,
                TMP_HeaderMidiaModo,
                TMP_HeaderMidiaUrlExemplo,
                TMP_HeaderMidiaHandle,
                TMP_HeaderDocumentoNome
            FROM templates_meta
            WHERE TMP_ID = ?
            LIMIT 1
        ");

        $sql->execute([
            $existente['TMP_ID']
        ]);

        $atuais = $sql->fetch(PDO::FETCH_ASSOC);

        if(!$atuais){
            return $novos;
        }

        if(!empty($atuais['TMP_HeaderMidiaUrlExemplo']) &&
            (empty($novos['url_exemplo']) ||
             (new \Services\TemplateMediaPreviewService())->copiaLocalValida($atuais['TMP_HeaderMidiaUrlExemplo'], $atuais['TMP_HeaderTipo']))){
            $novos['url_exemplo'] = $atuais['TMP_HeaderMidiaUrlExemplo'];
        }

        if(empty($novos['handle']) && !empty($atuais['TMP_HeaderMidiaHandle'])){
            $novos['handle'] = $atuais['TMP_HeaderMidiaHandle'];
        }

        if(empty($novos['documento_nome']) && !empty($atuais['TMP_HeaderDocumentoNome'])){
            $novos['documento_nome'] = $atuais['TMP_HeaderDocumentoNome'];
        }

        if(empty($novos['tipo']) && !empty($atuais['TMP_HeaderTipo'])){
            $novos['tipo'] = $atuais['TMP_HeaderTipo'];
        }

        if(($novos['modo'] ?? 'nenhuma') == 'nenhuma' && !empty($atuais['TMP_HeaderMidiaModo'])){
            $novos['modo'] = $atuais['TMP_HeaderMidiaModo'];
        }

        return $novos;
    }



    private function aplicarHeaderMetadadosComponentes(array $componentes, array $metadados)
    {
        foreach($componentes as &$componente){
            if(($componente['type'] ?? '') != 'HEADER'){
                continue;
            }

            $tipo = strtoupper((string) ($componente['format'] ?? ''));

            if(!in_array($tipo, ['IMAGE', 'VIDEO', 'DOCUMENT'], true)){
                break;
            }

            if(!empty($metadados['url_exemplo'])){
                $componente['media_url'] = $metadados['url_exemplo'];
            }

            if(!empty($metadados['documento_nome'])){
                $componente['media_name'] = $metadados['documento_nome'];
            }

            break;
        }

        unset($componente);

        return $componentes;
    }



    public function salvarOuAtualizar(
        $metaId,
        $template
    )
    {
        $sql = $this->db->prepare("

            SELECT TMP_ID
            FROM templates_meta
            WHERE TMP_MetaId = ?
            AND MTA_ID = ?

        ");

        $sql->execute([

            $template['id'],
            $metaId

        ]);


        $existe =
            $sql->fetch();

        $componentes =
            $this->preservarMapeamentoVariaveis(
                $metaId,
                $template['id'],
                $template['components'] ?? []
            );

        $headerMetadados = $this->extrairHeaderMetadados($componentes, $template);

        $headerMetadados = $this->preservarHeaderMetadadosLocais(
            $headerMetadados,
            $existe
        );

        if($this->colunasHeaderExistem() &&
            in_array($headerMetadados['tipo'], ['IMAGE', 'VIDEO', 'DOCUMENT'], true) &&
            $headerMetadados['modo'] === 'estatica'){
            $previewService = new \Services\TemplateMediaPreviewService();
            if(!$previewService->copiaLocalValida($headerMetadados['url_exemplo'], $headerMetadados['tipo'])){
                $origem = $headerMetadados['handle'] ?? '';
                if(is_string($origem) && strpos($origem, 'https://') === 0){
                    try{
                        $preview = $previewService->recuperarCopiaRemota($origem, $headerMetadados['tipo']);
                        $headerMetadados['url_exemplo'] = $preview['url'];
                        if($headerMetadados['tipo'] === 'DOCUMENT' && empty($headerMetadados['documento_nome'])){
                            $headerMetadados['documento_nome'] = $preview['nome_original'];
                        }
                    }catch(\Throwable $e){
                        error_log('Falha na recuperação de mídia de template: conta=' . (int) $metaId .
                            ' template=' . preg_replace('/[^0-9]/', '', (string) $template['id']) .
                            ' erro=' . get_class($e));
                    }
                }
            }
        }

        $componentes = $this->aplicarHeaderMetadadosComponentes(
            $componentes,
            $headerMetadados
        );



        $jsonComponentes = json_encode(
            $componentes
        );

        $usarColunasHeader = $this->colunasHeaderExistem();

        if($existe){

            if($usarColunasHeader){

                $update = $this->db->prepare("

                    UPDATE templates_meta SET

                        TMP_Nome = ?,
                        TMP_Categoria = ?,
                        TMP_Idioma = ?,
                        TMP_Status = ?,
                        TMP_HeaderTipo = ?,
                        TMP_HeaderMidiaModo = ?,
                        TMP_HeaderMidiaUrlExemplo = ?,
                        TMP_HeaderMidiaHandle = ?,
                        TMP_HeaderDocumentoNome = ?,
                        TMP_Componentes = ?,
                        TMP_DataSync = NOW()

                    WHERE TMP_ID = ?

                ");

                return $update->execute([

                    $template['name'],
                    $template['category'],
                    $template['language'],
                    $template['status'],
                    $headerMetadados['tipo'],
                    $headerMetadados['modo'],
                    $headerMetadados['url_exemplo'],
                    $headerMetadados['handle'],
                    $headerMetadados['documento_nome'],
                    $jsonComponentes,
                    $existe['TMP_ID']

                ]);
            }

            $update = $this->db->prepare("

                UPDATE templates_meta SET

                    TMP_Nome = ?,
                    TMP_Categoria = ?,
                    TMP_Idioma = ?,
                    TMP_Status = ?,
                    TMP_Componentes = ?,
                    TMP_DataSync = NOW()

                WHERE TMP_ID = ?

            ");

            return $update->execute([

                $template['name'],
                $template['category'],
                $template['language'],
                $template['status'],
                $jsonComponentes,
                $existe['TMP_ID']

            ]);

        }





        if($usarColunasHeader){

            $insert = $this->db->prepare("

                INSERT INTO templates_meta
                (

                    MTA_ID,
                    TMP_MetaId,
                    TMP_Nome,
                    TMP_Categoria,
                    TMP_Idioma,
                    TMP_Status,
                    TMP_HeaderTipo,
                    TMP_HeaderMidiaModo,
                    TMP_HeaderMidiaUrlExemplo,
                    TMP_HeaderMidiaHandle,
                    TMP_HeaderDocumentoNome,
                    TMP_Componentes,
                    TMP_DataSync

                )

                VALUES
                (

                    ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW()

                )

            ");

            return $insert->execute([

                $metaId,
                $template['id'],
                $template['name'],
                $template['category'],
                $template['language'],
                $template['status'],
                $headerMetadados['tipo'],
                $headerMetadados['modo'],
                $headerMetadados['url_exemplo'],
                $headerMetadados['handle'],
                $headerMetadados['documento_nome'],
                $jsonComponentes

            ]);
        }

        $insert = $this->db->prepare("

            INSERT INTO templates_meta
            (

                MTA_ID,
                TMP_MetaId,
                TMP_Nome,
                TMP_Categoria,
                TMP_Idioma,
                TMP_Status,
                TMP_Componentes,
                TMP_DataSync

            )

            VALUES
            (

                ?, ?, ?, ?, ?, ?, ?, NOW()

            )

        ");

        return $insert->execute([

            $metaId,
            $template['id'],
            $template['name'],
            $template['category'],
            $template['language'],
            $template['status'],
            $jsonComponentes

        ]);
    }





    private function preservarMapeamentoVariaveis($metaId, $metaTemplateId, $componentesNovos)
    {
        if(!is_array($componentesNovos)){
            $componentesNovos = [];
        }

        $sql = $this->db->prepare("
            SELECT TMP_Componentes
            FROM templates_meta
            WHERE TMP_MetaId = ?
            AND MTA_ID = ?
            LIMIT 1
        ");

        $sql->execute([
            $metaTemplateId,
            $metaId
        ]);

        $atual = $sql->fetch(PDO::FETCH_ASSOC);

        if(!$atual){
            return $componentesNovos;
        }

        $componentesAtuais = json_decode(
            $atual['TMP_Componentes'] ?? '[]',
            true
        );

        if(!is_array($componentesAtuais)){
            return $componentesNovos;
        }

        foreach($componentesAtuais as $componente){
            if(($componente['type'] ?? '') == 'VARIABLE_MAPPING'){
                return $componentesAtuais;
            }
        }

        return $componentesNovos;
    }





    public function listarPorCliente($clienteId)
    {
        $sql = $this->db->prepare("

            SELECT

                t.*,
                m.MTA_Nome

            FROM templates_meta t

            INNER JOIN meta_contas m
            ON m.MTA_ID = t.MTA_ID

            INNER JOIN clientes c
            ON c.CLI_ID = m.CLI_ID

            WHERE c.CLI_ID = ?
                AND TMP_Ativo = 'S'

            ORDER BY TMP_ID DESC

        ");





        $sql->execute([
            $clienteId
        ]);





        return $sql->fetchAll(
            PDO::FETCH_ASSOC
        );
    }



    public function listarPorClienteConta($clienteId,$metaId)
    {
        $sql=$this->db->prepare("SELECT t.*,m.MTA_Nome FROM templates_meta t INNER JOIN meta_contas m ON m.MTA_ID=t.MTA_ID WHERE m.CLI_ID=? AND t.MTA_ID=? AND t.TMP_Ativo='S' AND m.MTA_Ativo='S' ORDER BY t.TMP_ID DESC");
        $sql->execute([(int)$clienteId,(int)$metaId]);
        return $sql->fetchAll(PDO::FETCH_ASSOC);
    }

    public function listarAprovadosParaEnvioPorCliente($clienteId)
    {
        $sql = $this->db->prepare("
            SELECT
                t.*,
                m.MTA_Nome
            FROM templates_meta t
            INNER JOIN meta_contas m
                ON m.MTA_ID = t.MTA_ID
            INNER JOIN clientes c
                ON c.CLI_ID = m.CLI_ID
            WHERE c.CLI_ID = ?
                AND t.TMP_Ativo = 'S'
                AND t.TMP_Status = 'APPROVED'
                AND m.MTA_Ativo = 'S'
            ORDER BY t.TMP_ID DESC
        ");

        $sql->execute([$clienteId]);

        return $sql->fetchAll(PDO::FETCH_ASSOC);
    }

    public function listarAprovadosParaPartner($clienteId, $metaId)
    {
        $sql = $this->db->prepare("
            SELECT t.*
            FROM templates_meta t
            INNER JOIN meta_contas m ON m.MTA_ID = t.MTA_ID
            WHERE m.CLI_ID = ?
              AND t.MTA_ID = ?
              AND t.TMP_Ativo = 'S'
              AND t.TMP_Status = 'APPROVED'
              AND m.MTA_Ativo = 'S'
            ORDER BY t.TMP_Nome ASC, t.TMP_Idioma ASC, t.TMP_ID ASC
        ");
        $sql->execute([(int)$clienteId,(int)$metaId]);
        return $sql->fetchAll(PDO::FETCH_ASSOC);
    }

    public function buscarAprovadoParaEnvioPorCliente($id, $clienteId)
    {
        $sql = $this->db->prepare("
            SELECT t.*
            FROM templates_meta t
            INNER JOIN meta_contas m
                ON m.MTA_ID = t.MTA_ID
            WHERE t.TMP_ID = ?
                AND m.CLI_ID = ?
                AND t.TMP_Ativo = 'S'
                AND t.TMP_Status = 'APPROVED'
                AND m.MTA_Ativo = 'S'
            LIMIT 1
        ");

        $sql->execute([$id, $clienteId]);

        return $sql->fetch(PDO::FETCH_ASSOC);
    }


    public function extrairVariaveis($componentes)
    {
        $componentes =
            json_decode(
                $componentes,
                true
            );

        $variaveis = [];





        foreach($componentes as $comp){

            if(isset($comp['text'])){

                preg_match_all(
                    '/{{(.*?)}}/',
                    $comp['text'],
                    $matches
                );





                if(isset($matches[1])){

                    foreach($matches[1] as $var){

                        $variaveis[] = $var;

                    }

                }

            }

        }





        return array_unique(
            $variaveis
        );
    }

    public function buscar($id)
    {
        $sql = $this->db->prepare("

            SELECT *
            FROM templates_meta
            WHERE TMP_ID = ?
                AND TMP_Ativo = 'S'

        ");





        $sql->execute([$id]);





        return $sql->fetch(
            PDO::FETCH_ASSOC
        );
    }

    public function buscarPorCliente($id, $clienteId)
    {
        $sql = $this->db->prepare("
            SELECT t.*
            FROM templates_meta t
            INNER JOIN meta_contas m
                ON m.MTA_ID = t.MTA_ID
            WHERE t.TMP_ID = ?
            AND m.CLI_ID = ?
            AND t.TMP_Ativo = 'S'
            AND m.MTA_Ativo = 'S'
            LIMIT 1
        "
        );

        $sql->execute([
            $id,
            $clienteId
        ]);

        return $sql->fetch(PDO::FETCH_ASSOC);
    }

    public function inativarAusentes(
        $metaId,
        $idsMeta
    )
    {
        if(empty($idsMeta)){

            $sql = $this->db->prepare("
                UPDATE templates_meta
                SET TMP_Ativo = 'N'
                WHERE MTA_ID = ?
            ");

            $sql->execute([$metaId]);

            return;
        }

        $placeholders = implode(
            ',',
            array_fill(
                0,
                count($idsMeta),
                '?'
            )
        );

        $params = array_merge(
            [$metaId],
            $idsMeta
        );

        $sql = $this->db->prepare("
            UPDATE templates_meta
            SET TMP_Ativo = 'N'
            WHERE MTA_ID = ?
            AND TMP_MetaId NOT IN ($placeholders)
        ");

        $sql->execute($params);
    }

    public function inativar($id, $clienteId)
    {
        $sql = $this->db->prepare("

            UPDATE templates_meta t
            INNER JOIN meta_contas m
                ON m.MTA_ID = t.MTA_ID

            SET t.TMP_Ativo = 'N'

            WHERE t.TMP_ID = ?
            AND m.CLI_ID = ?

        ");

        return $sql->execute([
            $id,
            $clienteId
        ]);
    }

}