<?php

namespace Models;

use Core\Database;
use Core\Auth;
use PDO;
use Services\TelefoneService;
use Services\MensagemStatusService;

class Conversa
{
    private $db;

    public function __construct($db = null)
    {
        $this->db = $db ?: Database::getInstance();
    }

    private function escopoUsuario($usuario)
    {
        $clienteId = (int) ($usuario['CLI_ID'] ?? ($usuario['cliente_id'] ?? 0));
        $metaIds = Auth::idsContasMetaPermitidas($usuario);

        return [
            'cliente_id' => $clienteId,
            'meta_ids' => $metaIds
        ];
    }

    private function aplicarEscopoUsuario(array &$where, array &$params, $usuario, $alias = 'c')
    {
        $escopo = $this->escopoUsuario($usuario);

        if($escopo['cliente_id'] <= 0 || empty($escopo['meta_ids'])){
            $where[] = '1 = 0';
            return;
        }

        $where[] = $alias . '.CLI_ID = ?';
        $params[] = $escopo['cliente_id'];

        $placeholders = implode(', ', array_fill(0, count($escopo['meta_ids']), '?'));
        $where[] = $alias . '.MTA_ID IN (' . $placeholders . ')';

        foreach($escopo['meta_ids'] as $metaId){
            $params[] = (int) $metaId;
        }
    }

    public function totalConversasNaoLidasPorUsuario($usuario)
    {
        $where = [
            "c.CVS_Ativo = 'S'",
            "c.CVS_NaoLida = 'S'"
        ];
        $params = [];

        $this->aplicarEscopoUsuario($where, $params, $usuario, 'c');

        $sql = $this->db->prepare("
            SELECT COUNT(DISTINCT c.CVS_ID)
            FROM conversas c
            WHERE " . implode(' AND ', $where) . "
        " );

        $sql->execute($params);

        return (int) $sql->fetchColumn();
    }

    public function buscarOuCriar($clienteId, $metaId, $numero, $nome = null, $criarContato = true)
    {
        $normalizado = TelefoneService::normalizar($numero);
        if($criarContato){
            try{
                (new Contato())->salvar([
                    'cliente_id' => $clienteId,
                    'nome' => $nome ?: $numero,
                    'telefone' => $numero,
                    'dados_json' => json_encode([]),
                ]);
            }catch(\Throwable $e){}
        }

        $variantes = TelefoneService::variantes($numero);
        $placeholders = implode(',', array_fill(0, count($variantes), '?'));
        $sql = $this->db->prepare("
            SELECT *
            FROM conversas
            WHERE CLI_ID = ?
            AND MTA_ID = ?
            AND (CVS_NumeroNormalizado IN ({$placeholders}) OR CVS_Numero IN ({$placeholders}))
            AND CVS_Ativo = 'S'
            ORDER BY CVS_DataUltimaMensagem DESC, CVS_ID DESC
            LIMIT 1
        ");

        $sql->execute(array_merge([$clienteId, $metaId], $variantes, $variantes));

        $conversa = $sql->fetch(PDO::FETCH_ASSOC);

        if($conversa){
            if(empty($conversa['CVS_NumeroNormalizado'])){ $this->atualizarNumeroNormalizado($conversa['CVS_ID'], $normalizado); }
            return $conversa['CVS_ID'];
        }

        $sql = $this->db->prepare("
            INSERT INTO conversas
            (
                CLI_ID,
                MTA_ID,
                CVS_Numero,
                CVS_NumeroNormalizado,
                CVS_Nome,
                CVS_DataUltimaMensagem,
                CVS_DataAtualizacao
            )
            VALUES
            (
                ?, ?, ?, ?, ?, NOW(), NOW()
            )
        ");

        try{
            $sql->execute([
                $clienteId,
                $metaId,
                $numero,
                $normalizado,
                $nome
            ]);

            return $this->db->lastInsertId();
        }catch(\PDOException $e){
            if((string) $e->getCode() !== '23000'){
                throw $e;
            }

            // A chave unica da conversa ativa resolve a corrida entre workers.
            $sql = $this->db->prepare("
                SELECT CVS_ID
                FROM conversas
                WHERE CLI_ID = ?
                AND MTA_ID = ?
                AND CVS_NumeroNormalizado = ?
                AND CVS_Ativo = 'S'
                ORDER BY CVS_ID DESC
                LIMIT 1
            ");
            $sql->execute([$clienteId, $metaId, $normalizado]);
            $conversaId = $sql->fetchColumn();

            if($conversaId){
                return $conversaId;
            }

            throw $e;
        }
    }

    public function salvarMensagem($dados)
    {
        return $this->inserirMensagem($dados);
    }

    private function inserirMensagem($dados)
    {
        $colunas = ['CVS_ID', 'MSG_Direcao'];
        $params = [$dados['conversa_id'], $dados['direcao']];

        $camposOpcionais = [
            'MSG_Origem' => $dados['origem'] ?? 'api',
            'MSG_MediaId' => $dados['media_id'] ?? null,
            'MSG_MediaMimeType' => $dados['media_mime_type'] ?? null,
            'MSG_MediaNome' => $dados['media_nome'] ?? null,
            'MSG_MediaSha256' => $dados['media_sha256'] ?? null,
            'MSG_ReacaoMessageId' => $dados['reacao_message_id'] ?? null,
            'MSG_ReacaoEmoji' => $dados['reacao_emoji'] ?? null,
            'MSG_AtualizadoEm' => date('Y-m-d H:i:s')
        ];

        foreach($camposOpcionais as $coluna => $valor){
            if($this->colunaConversaMensagemExiste($coluna)){
                $colunas[] = $coluna;
                $params[] = $valor;
            }
        }

        $colunas = array_merge($colunas, [
            'MSG_Tipo',
            'MSG_Texto',
            'MSG_MetaMessageId',
            'MSG_Status',
            'MSG_Retorno',
            'MSG_DataMensagem'
        ]);
        $params = array_merge($params, [
            $dados['tipo'] ?? 'text',
            $dados['texto'] ?? null,
            $dados['message_id'] ?? null,
            $dados['status'] ?? null,
            json_encode($dados['retorno'] ?? [], JSON_UNESCAPED_UNICODE),
            $dados['data_mensagem'] ?? date('Y-m-d H:i:s')
        ]);

        $placeholders = implode(', ', array_fill(0, count($colunas), '?'));
        $sql = $this->db->prepare(
            'INSERT INTO conversa_mensagens (' . implode(', ', $colunas) . ') VALUES (' . $placeholders . ')'
        );
        $sql->execute($params);
        $mensagemId = (int) $this->db->lastInsertId();

        $resumo = $this->resumoMensagem($dados);
        if($resumo !== null){
            if(($dados['resumo_mode'] ?? 'normal') === 'history'){
                $this->atualizarResumoHistorico(
                    $dados['conversa_id'],
                    $resumo,
                    $dados['data_mensagem'] ?? null
                );
            }else{
                $this->atualizarResumo(
                    $dados['conversa_id'],
                    $resumo,
                    $dados['direcao']
                );
            }
        }

        return $mensagemId;
    }

    public function buscarMensagemPorMetaIdConta($metaId, $messageId)
    {
        if((int) $metaId <= 0 || trim((string) $messageId) === '') return null;
        $sql = $this->db->prepare("SELECT m.* FROM conversa_mensagens m INNER JOIN conversas c ON c.CVS_ID=m.CVS_ID WHERE c.MTA_ID=? AND m.MSG_MetaMessageId=? ORDER BY m.MSG_ID ASC LIMIT 1");
        $sql->execute([(int) $metaId, (string) $messageId]);
        return $sql->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function salvarMensagemIdempotente(array $dados, $metaId)
    {
        return $this->ingerirMensagemIdempotente($metaId, $dados, function() use ($dados){
            return $dados['conversa_id'] ?? null;
        });
    }

    public function ingerirMensagemIdempotente($metaId, array $dados, callable $resolverConversa)
    {
        $messageId = trim((string) ($dados['message_id'] ?? ''));
        if($messageId === '' || (int) $metaId <= 0){
            return ['id'=>null, 'created'=>false];
        }

        $iniciouTransacao = !$this->db->inTransaction();
        if($iniciouTransacao) $this->db->beginTransaction();

        try{
            $lock = $this->db->prepare('SELECT MTA_ID FROM meta_contas WHERE MTA_ID=? FOR UPDATE');
            $lock->execute([(int) $metaId]);
            if(!$lock->fetchColumn()) throw new \RuntimeException('Conta Meta não encontrada para persistência da mensagem.');

            $existente = $this->buscarMensagemPorMetaIdConta($metaId, $messageId);
            if($existente){
                $enriched = false;
                if(($dados['permitir_enriquecimento_history'] ?? false) === true){
                    $enriched = $this->enriquecerPlaceholderHistorico($existente, $dados);
                }
                if($iniciouTransacao) $this->db->commit();
                return ['id'=>(int) $existente['MSG_ID'], 'created'=>false, 'enriched'=>$enriched];
            }

            $conversaId = (int) call_user_func($resolverConversa);
            if($conversaId <= 0) throw new \RuntimeException('Conversa não pôde ser resolvida para persistência da mensagem.');
            $dados['conversa_id'] = $conversaId;
            $id = (int) $this->inserirMensagem($dados);
            if($iniciouTransacao) $this->db->commit();
            return ['id'=>$id, 'created'=>true];
        }catch(\Throwable $e){
            if($iniciouTransacao && $this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    public function enriquecerPlaceholderHistorico(array $existente, array $dados)
    {
        $tiposMidia = ['image','video','document','audio','sticker'];
        if(($existente['MSG_Origem'] ?? null) !== 'history' || ($existente['MSG_Tipo'] ?? null) !== 'media_placeholder' || !in_array($dados['tipo'] ?? null, $tiposMidia, true)){
            return false;
        }

        $statusAtual = $existente['MSG_Status'] ?? null;
        $statusNovo = $dados['status'] ?? null;
        $statusFinal = MensagemStatusService::podeAvancar($statusAtual, $statusNovo) ? $statusNovo : $statusAtual;
        $sets = ['MSG_Tipo=?', 'MSG_Texto=?', 'MSG_Retorno=?', 'MSG_Status=?', 'MSG_AtualizadoEm=NOW()'];
        $params = [
            $dados['tipo'],
            $dados['texto'] ?? '',
            json_encode($dados['retorno'] ?? [], JSON_UNESCAPED_UNICODE),
            $statusFinal
        ];
        foreach([
            'MSG_MediaId'=>'media_id',
            'MSG_MediaMimeType'=>'media_mime_type',
            'MSG_MediaNome'=>'media_nome',
            'MSG_MediaSha256'=>'media_sha256'
        ] as $coluna=>$chave){
            if($this->colunaConversaMensagemExiste($coluna)){
                $sets[] = $coluna . '=?';
                $params[] = $dados[$chave] ?? null;
            }
        }
        $params[] = (int)$existente['MSG_ID'];
        $sql = $this->db->prepare("UPDATE conversa_mensagens SET " . implode(',', $sets) . " WHERE MSG_ID=? AND MSG_Origem='history' AND MSG_Tipo='media_placeholder'");
        $sql->execute($params);
        return $sql->rowCount() === 1;
    }

    private function colunaConversaMensagemExiste($coluna)
    {
        static $cache = [];
        if(array_key_exists($coluna, $cache)) return $cache[$coluna];
        try{
            $sql = $this->db->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='conversa_mensagens' AND COLUMN_NAME=?");
            $sql->execute([$coluna]);
            return $cache[$coluna] = ((int) $sql->fetchColumn() > 0);
        }catch(\Throwable $e){
            return $cache[$coluna] = false;
        }
    }

    private function resumoMensagem(array $dados)
    {
        $tipo = strtolower(trim((string) ($dados['tipo'] ?? 'text')));
        $texto = trim((string) ($dados['texto'] ?? ''));

        if($tipo === 'reaction'){
            return null;
        }

        $rotulos = [
            'audio' => '🎤 Áudio',
            'image' => '📷 Imagem',
            'document' => '📄 Documento',
            'video' => '🎥 Vídeo',
            'sticker' => 'Figurinha'
        ];

        if(isset($rotulos[$tipo])){
            $placeholder = '[' . strtoupper($tipo) . ']';
            if($texto === '' || strtoupper($texto) === $placeholder){
                return $rotulos[$tipo];
            }

            if(in_array($tipo, ['image', 'document', 'video'], true)){
                return $rotulos[$tipo] . ': ' . $texto;
            }

            return $rotulos[$tipo];
        }

        return $texto;
    }

    public function atualizarResumo($conversaId, $ultimaMensagem, $direcao)
    {
        if($direcao == 'recebida'){

            $sql = $this->db->prepare("

                UPDATE conversas
                SET
                    CVS_UltimaMensagem = ?,
                    CVS_DataUltimaMensagem = NOW(),
                    CVS_NaoLida = 'S',
                    CVS_QtdeNaoLidas = CVS_QtdeNaoLidas + 1,
                    CVS_DataAtualizacao = NOW()
                WHERE CVS_ID = ?

            ");

            return $sql->execute([
                $ultimaMensagem,
                $conversaId
            ]);

        }

        $sql = $this->db->prepare("

            UPDATE conversas
            SET
                CVS_UltimaMensagem = ?,
                CVS_DataUltimaMensagem = NOW(),
                CVS_DataAtualizacao = NOW()
            WHERE CVS_ID = ?

        ");

        return $sql->execute([
            $ultimaMensagem,
            $conversaId
        ]);
    }

    public function atualizarResumoHistorico($conversaId, $ultimaMensagem, $dataMensagem)
    {
        if(!$dataMensagem || !strtotime((string) $dataMensagem)) return false;

        $sql = $this->db->prepare("
            UPDATE conversas
            SET CVS_UltimaMensagem = ?,
                CVS_DataUltimaMensagem = ?,
                CVS_DataAtualizacao = NOW()
            WHERE CVS_ID = ?
            AND (CVS_UltimaMensagem IS NULL OR CVS_DataUltimaMensagem IS NULL OR CVS_DataUltimaMensagem < ?)
        ");

        return $sql->execute([
            $ultimaMensagem,
            $dataMensagem,
            $conversaId,
            $dataMensagem
        ]);
    }

    public function listarConversas(
        $clienteId,
        $busca = '',
        $status = '',
        $etiqueta = '',
        $usuario = null,
        $responsavel = '',
        $manterConversaId = null,
        ?array $cursor = null
    )
    {
        $where = [];
        $params = [];

        $where[] = "c.CVS_Ativo = 'S'";

        if($usuario){
            $this->aplicarEscopoUsuario($where, $params, $usuario, 'c');
        }else{
            $where[] = "c.CLI_ID = ?";
            $params[] = $clienteId;
        }

        $busca = trim($busca);
        $status = trim($status);
        $etiqueta = (int) $etiqueta;
        $responsavel = trim((string) $responsavel);
        $manterConversaId = (int) $manterConversaId;

        if($busca !== ''){
            $trecho = '%' . strtr($busca, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $criterios = ["c.CVS_Nome LIKE ? ESCAPE '!'"];
            $params[] = $trecho;

            $buscaNumerica = TelefoneService::somenteDigitos($busca);
            if($buscaNumerica !== ''){
                $criterios[] = 'c.CVS_Numero LIKE ?';
                $params[] = '%' . $buscaNumerica . '%';

                $variantesBusca = TelefoneService::variantes($buscaNumerica);
                if($variantesBusca){
                    $placeholders = implode(',', array_fill(0, count($variantesBusca), '?'));
                    $criterios[] = "c.CVS_NumeroNormalizado IN ($placeholders)";
                    foreach($variantesBusca as $variante){
                        $params[] = $variante;
                    }
                }
            }

            $criterios[] = "EXISTS (
                SELECT 1
                FROM conversa_mensagens m
                WHERE m.CVS_ID = c.CVS_ID
                  AND m.MSG_Texto LIKE ? ESCAPE '!'
            )";
            $params[] = $trecho;
            $where[] = '(' . implode(' OR ', $criterios) . ')';
        }

        if($status == 'N'){

            if($manterConversaId > 0){
                $where[] = "(c.CVS_NaoLida = 'S' OR c.CVS_ID = ?)";
                $params[] = $manterConversaId;
            }else{
                $where[] = "c.CVS_NaoLida = 'S'";
            }

        }elseif($status == 'L'){

            $where[] = "c.CVS_NaoLida = 'N'";
        }

        if(
            $usuario
            &&
            ($usuario['nivel'] ?? null) == 'cliente_usuario'
        ){
            $where[] = "c.CON_Responsavel_USU_ID = ?";
            $params[] = (int) $usuario['id'];
        }elseif($responsavel !== ''){

            if($responsavel == 'sem'){
                $where[] = "c.CON_Responsavel_USU_ID IS NULL";
            }elseif((int) $responsavel > 0){
                $where[] = "c.CON_Responsavel_USU_ID = ?";
                $params[] = (int) $responsavel;
            }
        }

        if($etiqueta > 0){

            $where[] = "EXISTS (
                SELECT 1
                FROM conversa_etiqueta_vinculos vf
                INNER JOIN conversa_etiquetas ef
                    ON ef.ETQ_ID = vf.ETQ_ID
                WHERE vf.CVS_ID = c.CVS_ID
                AND ef.CLI_ID = c.CLI_ID
                AND ef.ETQ_Ativo = 'S'
                AND ef.ETQ_ID = ?
            )";

            $params[] = $etiqueta;
        }

        $paginada = $busca !== '' || in_array($status, ['L', 'N'], true) || $etiqueta > 0
            || $responsavel === 'sem' || (int) $responsavel > 0;
        $limite = $paginada ? 101 : 100;

        if($paginada && $cursor !== null){
            if($cursor['data'] === ''){
                $where[] = '(c.CVS_DataUltimaMensagem IS NULL AND c.CVS_ID < ?)';
            }else{
                $where[] = '(c.CVS_DataUltimaMensagem < ? OR c.CVS_DataUltimaMensagem IS NULL
                    OR (c.CVS_DataUltimaMensagem = ? AND c.CVS_ID < ?))';
                $params[] = $cursor['data'];
                $params[] = $cursor['data'];
            }
            $params[] = $cursor['id'];
        }

        $sql = "
            SELECT
                c.*,
                a.MTA_Nome AS ContaMetaNome,
                a.MTA_NumeroTelefone AS ContaMetaNumero,
                r.USU_Nome AS ResponsavelNome,
                r.USU_ID AS ResponsavelId,

                GROUP_CONCAT(
                    DISTINCT CONCAT(
                        e.ETQ_Nome,
                        '#',
                        e.ETQ_Cor
                    )
                    ORDER BY e.ETQ_Nome ASC
                    SEPARATOR '|'
                ) AS Etiquetas

            FROM conversas c
            LEFT JOIN meta_contas a
                ON a.MTA_ID = c.MTA_ID
                AND a.CLI_ID = c.CLI_ID

            LEFT JOIN conversa_etiqueta_vinculos v
                ON v.CVS_ID = c.CVS_ID

            LEFT JOIN conversa_etiquetas e
                ON e.ETQ_ID = v.ETQ_ID
                AND e.CLI_ID = c.CLI_ID
                AND e.ETQ_Ativo = 'S'

            LEFT JOIN usuarios r
                ON r.USU_ID = c.CON_Responsavel_USU_ID
                AND r.CLI_ID = c.CLI_ID

            WHERE " . implode(' AND ', $where) . "

            GROUP BY c.CVS_ID, a.MTA_Nome, a.MTA_NumeroTelefone

            ORDER BY c.CVS_DataUltimaMensagem DESC, c.CVS_ID DESC

            LIMIT $limite
        ";

        $query = $this->db->prepare($sql);

        $query->execute($params);

        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    public function buscarMensagemPartner($mensagemId, $clienteId, $metaId)
    {
        $sql = $this->db->prepare("
            SELECT m.*, c.CLI_ID, c.MTA_ID
            FROM conversa_mensagens m
            INNER JOIN conversas c ON c.CVS_ID = m.CVS_ID
            WHERE m.MSG_ID=? AND c.CLI_ID=? AND c.MTA_ID=?
            LIMIT 1
        ");
        $sql->execute([(int)$mensagemId,(int)$clienteId,(int)$metaId]);
        return $sql->fetch(PDO::FETCH_ASSOC) ?: false;
    }

    public function buscarMensagemAcessivel($mensagemId, $clienteId, $usuario)
    {
        $where = ['m.MSG_ID = ?'];
        $params = [(int) $mensagemId];
        $this->aplicarEscopoUsuario($where, $params, $usuario, 'c');
        $where[] = 'c.CLI_ID = ?';
        $params[] = (int) $clienteId;

        $sql = $this->db->prepare("
            SELECT m.*, c.CLI_ID, c.MTA_ID
            FROM conversa_mensagens m
            INNER JOIN conversas c ON c.CVS_ID = m.CVS_ID
            WHERE " . implode(' AND ', $where) . "
            LIMIT 1
        ");
        $sql->execute($params);
        return $sql->fetch(PDO::FETCH_ASSOC) ?: false;
    }

    public function listarMensagens($conversaId)
    {
        $sql = $this->db->prepare("
            SELECT *
            FROM (
                SELECT *
                FROM conversa_mensagens
                WHERE CVS_ID = ?
                ORDER BY MSG_DataMensagem DESC, MSG_ID DESC
                LIMIT 100
            ) mensagens_recentes
            ORDER BY MSG_DataMensagem ASC, MSG_ID ASC
        ");

        $sql->execute([$conversaId]);

        $mensagens = $sql->fetchAll(PDO::FETCH_ASSOC);
        $reacoes = [];
        foreach($mensagens as $mensagem){
            if(strtolower((string) ($mensagem['MSG_Tipo'] ?? '')) !== 'reaction') continue;
            $alvo = trim((string) ($mensagem['MSG_ReacaoMessageId'] ?? ''));
            if($alvo === '') continue;

            // O evento mais recente para o mesmo alvo/direção representa o estado atual.
            $chave = $alvo . '|' . (string) ($mensagem['MSG_Direcao'] ?? '');
            $emoji = (string) ($mensagem['MSG_ReacaoEmoji'] ?? '');
            if($emoji === ''){
                unset($reacoes[$chave]);
            }else{
                $reacoes[$chave] = [
                    'message_id'=>$alvo,
                    'direcao'=>$mensagem['MSG_Direcao'] ?? null,
                    'emoji'=>$emoji
                ];
            }
        }

        $resultado = [];
        foreach($mensagens as $mensagem){
            if(strtolower((string) ($mensagem['MSG_Tipo'] ?? '')) === 'reaction') continue;
            $messageId = trim((string) ($mensagem['MSG_MetaMessageId'] ?? ''));
            $mensagem['MSG_Reacoes'] = [];
            if($messageId !== ''){
                foreach($reacoes as $reacao){
                    if($reacao['message_id'] === $messageId){
                        $mensagem['MSG_Reacoes'][] = $reacao;
                    }
                }
            }
            $resultado[] = $mensagem;
        }

        return $resultado;
    }

    public function listarFalhasFaturamentoMetaPorNumero(int $clienteId, array $contas): array
    {
        $ids = array_map('intval', array_column($contas, 'MTA_ID'));
        if (!$ids) {
            return [];
        }

        $parametros = implode(', ', array_fill(0, count($ids), '?'));
        $sql = $this->db->prepare("
            SELECT cv.MTA_ID,
                   MAX(CASE WHEN msg.MSG_Status = 'failed' AND msg.MSG_CodigoErro = '131042'
                            THEN COALESCE(msg.MSG_FalhouEm, msg.MSG_DataMensagem) END) AS ultima_falha,
                   MAX(CASE WHEN msg.MSG_Status IN ('delivered', 'read')
                            THEN msg.MSG_DataMensagem END) AS ultimo_envio_entregue
            FROM conversas cv
            INNER JOIN conversa_mensagens msg ON msg.CVS_ID = cv.CVS_ID
            WHERE cv.CLI_ID = ? AND cv.MTA_ID IN ($parametros)
              AND msg.MSG_Direcao = 'enviada' AND msg.MSG_MetaMessageId IS NOT NULL
              AND (msg.MSG_Status IN ('delivered', 'read')
                   OR (msg.MSG_Status = 'failed' AND msg.MSG_CodigoErro = '131042'))
            GROUP BY cv.MTA_ID
        ");
        $sql->execute(array_merge([$clienteId], $ids));

        $falhas = [];
        foreach ($sql->fetchAll(PDO::FETCH_ASSOC) as $conta) {
            if ($conta['ultima_falha'] !== null
                && ($conta['ultimo_envio_entregue'] === null || $conta['ultimo_envio_entregue'] <= $conta['ultima_falha'])) {
                $falhas[(int) $conta['MTA_ID']] = $conta['ultima_falha'];
            }
        }

        return $falhas;
    }

    public function atualizarStatusPorMetaMessageId($messageId, $novoStatus, $dataEvento = null, array $erro = [], $metaId = null)
    {
        $novoStatus = MensagemStatusService::normalizar($novoStatus);
        $metaId = (int) $metaId;
        $permitidos = MensagemStatusService::statusAtuaisPermitidos($novoStatus);
        $aceitos = MensagemStatusService::statusAtuaisAceitosNoWebhook($novoStatus);
        if(!$novoStatus || !$permitidos || !$aceitos || trim((string)$messageId) === '' || $metaId <= 0) return false;
        $placeholdersPermitidos = implode(',', array_fill(0, count($permitidos), '?'));
        $placeholdersAceitos = implode(',', array_fill(0, count($aceitos), '?'));
        $campoData = ['sent'=>'MSG_EnviadaEm','delivered'=>'MSG_EntregueEm','read'=>'MSG_LidaEm','failed'=>'MSG_FalhouEm'][$novoStatus] ?? null;
        $setData = $campoData ? ", m.{$campoData}=COALESCE(m.{$campoData}, ?)" : '';
        $sql = $this->db->prepare("UPDATE conversa_mensagens m INNER JOIN conversas c ON c.CVS_ID=m.CVS_ID SET m.MSG_Status=CASE WHEN m.MSG_Status IS NULL OR m.MSG_Status IN ({$placeholdersPermitidos}) THEN ? ELSE m.MSG_Status END, m.MSG_CodigoErro=CASE WHEN ?='failed' THEN ? ELSE m.MSG_CodigoErro END, m.MSG_MensagemErro=CASE WHEN ?='failed' THEN ? ELSE m.MSG_MensagemErro END{$setData}, m.MSG_AtualizadoEm=CASE WHEN m.MSG_Status IS NULL OR m.MSG_Status IN ({$placeholdersPermitidos})" . ($campoData ? " OR m.{$campoData} IS NULL" : '') . " THEN NOW() ELSE m.MSG_AtualizadoEm END WHERE m.MSG_MetaMessageId=? AND c.MTA_ID=? AND m.MSG_Direcao='enviada' AND (m.MSG_Status IS NULL OR m.MSG_Status IN ({$placeholdersAceitos}))");
        $params = array_merge($permitidos, [$novoStatus, $novoStatus, $erro['codigo'] ?? null, $novoStatus, MensagemStatusService::sanitizarErro($erro['mensagem'] ?? null)]);
        if($campoData) $params[] = $dataEvento ?: date('Y-m-d H:i:s');
        $params = array_merge($params, $permitidos, [$messageId, $metaId], $aceitos);
        $sql->execute($params);
        return $sql->rowCount() > 0;
    }

    public function atualizarPricingPorMetaMessageId($messageId, array $pricing, $metaId = null)
    {
        $metaId = (int) $metaId;
        if(trim((string)$messageId) === '' || $metaId <= 0 || !$pricing) return false;
        $camposPricing = [
            'category'=>'MSG_MetaCategoria',
            'billable'=>'MSG_PricingBillable',
            'model'=>'MSG_PricingModel',
            'type'=>'MSG_PricingType',
            'market'=>'MSG_PricingMarket',
            'currency'=>'MSG_PricingCurrency'
        ];
        $sets = [];
        $paramsPricing = [];
        foreach($camposPricing as $chave=>$coluna){
            if(!array_key_exists($chave, $pricing)) continue;
            $sets[] = "{$coluna}=?";
            $paramsPricing[] = $chave === 'billable' ? ($pricing[$chave] ? 1 : 0) : $pricing[$chave];
        }
        if($sets){
            $paramsPricing[] = $messageId;
            $paramsPricing[] = $metaId;
            $pricingSql = $this->db->prepare('UPDATE conversa_mensagens m INNER JOIN conversas c ON c.CVS_ID=m.CVS_ID SET m.' . implode(',m.', $sets) . ',m.MSG_AtualizadoEm=NOW() WHERE m.MSG_MetaMessageId=? AND c.MTA_ID=? AND m.MSG_Direcao=\'enviada\'');
            $pricingSql->execute($paramsPricing);
            return $pricingSql->rowCount() > 0;
        }
        return false;
    }

    public function listarStatusMensagens($conversaId)
    {
        $sql = $this->db->prepare("SELECT MSG_ID, MSG_Status, MSG_EnviadaEm, MSG_EntregueEm, MSG_LidaEm, MSG_FalhouEm, MSG_CodigoErro, MSG_MensagemErro FROM conversa_mensagens WHERE CVS_ID=? AND MSG_Direcao='enviada' ORDER BY MSG_ID DESC LIMIT 100");
        $sql->execute([(int)$conversaId]); return $sql->fetchAll(PDO::FETCH_ASSOC);
    }

    public function buscar($conversaId, $clienteId, $usuario = null)
    {
        $where = [
            'c.CVS_ID = ?'
        ];
        $params = [
            $conversaId
        ];

        if($usuario){
            $this->aplicarEscopoUsuario($where, $params, $usuario, 'c');
        }else{
            $where[] = 'c.CLI_ID = ?';
            $params[] = $clienteId;
        }

        $sql = $this->db->prepare("
            SELECT
                c.*,
                a.MTA_Nome AS ContaMetaNome,
                a.MTA_NumeroTelefone AS ContaMetaNumero,
                r.USU_Nome AS ResponsavelNome,
                r.USU_ID AS ResponsavelId
            FROM conversas c
            LEFT JOIN meta_contas a
                ON a.MTA_ID = c.MTA_ID
                AND a.CLI_ID = c.CLI_ID
            LEFT JOIN usuarios r
                ON r.USU_ID = c.CON_Responsavel_USU_ID
                AND r.CLI_ID = c.CLI_ID
            WHERE " . implode(' AND ', $where) . "
            LIMIT 1
        ");

        $sql->execute($params);

        return $sql->fetch(PDO::FETCH_ASSOC);
    }

    public function buscarAcessivel($conversaId, $clienteId, $usuario)
    {
        $conversa = $this->buscar($conversaId, $clienteId, $usuario);

        if(
            !$conversa
            ||
            (($usuario['nivel'] ?? null) == 'cliente_usuario'
            &&
            (int) ($conversa['CON_Responsavel_USU_ID'] ?? 0) != (int) ($usuario['id'] ?? 0))
        ){
            return false;
        }

        return $conversa;
    }

    public function usuarioPodeSerResponsavel($usuarioId, $clienteId)
    {
        $sql = $this->db->prepare("
            SELECT USU_ID, USU_Nome
            FROM usuarios
            WHERE USU_ID = ?
            AND CLI_ID = ?
            AND USU_Ativo = 'S'
            AND USU_Nivel IN ('cliente_admin', 'cliente_usuario')
            LIMIT 1
        ");

        $sql->execute([
            $usuarioId,
            $clienteId
        ]);

        return $sql->fetch(PDO::FETCH_ASSOC);
    }

    public function atribuirResponsavel($conversaId, $clienteId, $usuarioId = null, $usuario = null)
    {
        $conversa = $this->buscar($conversaId, $clienteId, $usuario);

        if(!$conversa){
            return [
                'sucesso' => false,
                'erro' => 'Conversa não encontrada para este cliente.'
            ];
        }

        if($usuarioId === null){
            $sql = $this->db->prepare("
                UPDATE conversas
                SET
                    CON_Responsavel_USU_ID = NULL,
                    CVS_DataAtualizacao = NOW()
                WHERE CVS_ID = ?
                AND CLI_ID = ?
            ");

            $ok = $sql->execute([
                $conversaId,
                $clienteId
            ]);

            return [
                'sucesso' => $ok,
                'mensagem' => 'Responsável removido com sucesso.',
                'responsavel' => null
            ];
        }

        $responsavel = $this->usuarioPodeSerResponsavel(
            $usuarioId,
            $clienteId
        );

        if(!$responsavel){
            return [
                'sucesso' => false,
                'erro' => 'Responsável inválido, inativo ou de outro cliente.'
            ];
        }

        $sql = $this->db->prepare("
            UPDATE conversas
            SET
                CON_Responsavel_USU_ID = ?,
                CVS_DataAtualizacao = NOW()
            WHERE CVS_ID = ?
            AND CLI_ID = ?
        ");

        $ok = $sql->execute([
            $usuarioId,
            $conversaId,
            $clienteId
        ]);

        return [
            'sucesso' => $ok,
            'mensagem' => 'Conversa atribuída com sucesso.',
            'responsavel' => $responsavel
        ];
    }

    public function marcarComoLida($conversaId, $clienteId, $usuario = null)
    {
        $where = [
            'CVS_ID = ?'
        ];
        $params = [
            $conversaId
        ];

        if($usuario){
            $escopo = $this->escopoUsuario($usuario);

            if($escopo['cliente_id'] <= 0 || empty($escopo['meta_ids'])){
                return false;
            }

            $where[] = 'CLI_ID = ?';
            $params[] = $escopo['cliente_id'];
            $where[] = 'MTA_ID IN (' . implode(', ', array_fill(0, count($escopo['meta_ids']), '?')) . ')';

            foreach($escopo['meta_ids'] as $metaId){
                $params[] = (int) $metaId;
            }
        }else{
            $where[] = 'CLI_ID = ?';
            $params[] = $clienteId;
        }

        $sql = $this->db->prepare("
            UPDATE conversas
            SET
                CVS_NaoLida = 'N',
                CVS_QtdeNaoLidas = 0,
                CVS_DataAtualizacao = NOW()
            WHERE " . implode(' AND ', $where) . "
        ");

        return $sql->execute($params);
    }

    public function marcarComoNaoLida($conversaId, $clienteId, $usuario = null)
    {
        $where = [
            'CVS_ID = ?'
        ];
        $params = [
            $conversaId
        ];

        if($usuario){
            $escopo = $this->escopoUsuario($usuario);

            if($escopo['cliente_id'] <= 0 || empty($escopo['meta_ids'])){
                return false;
            }

            $where[] = 'CLI_ID = ?';
            $params[] = $escopo['cliente_id'];
            $where[] = 'MTA_ID IN (' . implode(', ', array_fill(0, count($escopo['meta_ids']), '?')) . ')';

            foreach($escopo['meta_ids'] as $metaId){
                $params[] = (int) $metaId;
            }
        }else{
            $where[] = 'CLI_ID = ?';
            $params[] = $clienteId;
        }

        $sql = $this->db->prepare("
            UPDATE conversas
            SET
                CVS_NaoLida = 'S',
                CVS_QtdeNaoLidas = CASE
                    WHEN CVS_QtdeNaoLidas <= 0 THEN 1
                    ELSE CVS_QtdeNaoLidas
                END,
                CVS_DataAtualizacao = NOW()
            WHERE " . implode(' AND ', $where) . "
        ");

        return $sql->execute($params);
    }

    public function ultimaMensagemRecebida($conversaId)
    {
        $sql = $this->db->prepare("

            SELECT MSG_DataMensagem

            FROM conversa_mensagens

            WHERE CVS_ID = ?
            AND MSG_Direcao = 'recebida'

            ORDER BY MSG_DataMensagem DESC

            LIMIT 1

        ");

        $sql->execute([
            $conversaId
        ]);

        return $sql->fetch(PDO::FETCH_ASSOC);
    }

    public function ultimaAtualizacaoCliente($clienteId, $usuario = null)
    {
        $where = [
            "CVS_Ativo = 'S'"
        ];
        $params = [];

        if($usuario){
            $this->aplicarEscopoUsuario($where, $params, $usuario, 'conversas');
        }else{
            $where[] = 'CLI_ID = ?';
            $params[] = $clienteId;
        }

        $sql = $this->db->prepare("
            SELECT GREATEST(
                COALESCE(MAX(COALESCE(conversas.CVS_DataAtualizacao, conversas.CVS_DataUltimaMensagem)), '1970-01-01 00:00:00'),
                COALESCE(MAX(m.MSG_AtualizadoEm), '1970-01-01 00:00:00')
            ) AS ultima
            FROM conversas
            LEFT JOIN conversa_mensagens m ON m.CVS_ID = conversas.CVS_ID
            WHERE " . implode(' AND ', $where) . "
        ");

        $sql->execute($params);

        return $sql->fetch(PDO::FETCH_ASSOC);
    }

    public function etiquetasAtivasPorTelefone(int $clienteId, int $metaId, array $telefones): array
    {
        $porVariante = [];
        foreach ($telefones as $telefone) {
            foreach (TelefoneService::variantes($telefone) as $variante) {
                $porVariante[$variante][] = $telefone;
            }
        }

        $mapa = [];
        foreach (array_chunk(array_keys($porVariante), 200) as $lote) {
            $parametros = implode(', ', array_fill(0, count($lote), '?'));
            $sql = $this->db->prepare("
                SELECT c.CVS_Numero, c.CVS_NumeroNormalizado, e.ETQ_ID
                FROM conversas c
                INNER JOIN conversa_etiqueta_vinculos v ON v.CVS_ID = c.CVS_ID
                INNER JOIN conversa_etiquetas e ON e.ETQ_ID = v.ETQ_ID AND e.CLI_ID = c.CLI_ID
                WHERE c.CLI_ID = ? AND c.MTA_ID = ? AND c.CVS_Ativo = 'S' AND e.ETQ_Ativo = 'S'
                  AND (c.CVS_NumeroNormalizado IN ($parametros) OR c.CVS_Numero IN ($parametros))
            ");
            $sql->execute(array_merge([$clienteId, $metaId], $lote, $lote));
            while ($linha = $sql->fetch(PDO::FETCH_ASSOC)) {
                $variantes = array_unique(array_filter([$linha['CVS_NumeroNormalizado'], $linha['CVS_Numero']]));
                foreach ($variantes as $variante) {
                    foreach ($porVariante[$variante] ?? [] as $telefone) {
                        $mapa[$telefone][(int) $linha['ETQ_ID']] = (int) $linha['ETQ_ID'];
                    }
                }
            }
        }
        return array_map('array_values', $mapa);
    }

    public function listarEtiquetas($clienteId)
    {
        $sql = $this->db->prepare("
            SELECT *
            FROM conversa_etiquetas
            WHERE CLI_ID = ?
            AND ETQ_Ativo = 'S'
            ORDER BY ETQ_Nome ASC
        ");

        $sql->execute([
            $clienteId
        ]);

        return $sql->fetchAll(PDO::FETCH_ASSOC);
    }

    public function etiquetasDaConversa($conversaId, $clienteId)
    {
        $sql = $this->db->prepare("
            SELECT e.*
            FROM conversa_etiquetas e
            INNER JOIN conversa_etiqueta_vinculos v
                ON v.ETQ_ID = e.ETQ_ID
            INNER JOIN conversas c
                ON c.CVS_ID = v.CVS_ID
            WHERE v.CVS_ID = ?
            AND e.CLI_ID = ?
            AND c.CLI_ID = ?
            AND e.ETQ_Ativo = 'S'
            ORDER BY e.ETQ_Nome ASC
        ");

        $sql->execute([
            $conversaId,
            $clienteId,
            $clienteId
        ]);

        return $sql->fetchAll(PDO::FETCH_ASSOC);
    }

    public function salvarEtiquetasConversa($conversaId, $clienteId, $etiquetas)
    {
        $conversa =
            $this->buscar(
                $conversaId,
                $clienteId
            );

        if(!$conversa){
            return false;
        }

        $sql = $this->db->prepare("
            DELETE v
            FROM conversa_etiqueta_vinculos v
            INNER JOIN conversa_etiquetas e
                ON e.ETQ_ID = v.ETQ_ID
            WHERE v.CVS_ID = ?
            AND e.CLI_ID = ?
        ");

        $sql->execute([
            $conversaId,
            $clienteId
        ]);

        if(!empty($etiquetas)){

            $insert = $this->db->prepare("
                INSERT IGNORE INTO conversa_etiqueta_vinculos
                (
                    CVS_ID,
                    ETQ_ID
                )
                SELECT
                    ?,
                    ETQ_ID
                FROM conversa_etiquetas
                WHERE ETQ_ID = ?
                AND CLI_ID = ?
                AND ETQ_Ativo = 'S'
                LIMIT 1
            ");

            foreach($etiquetas as $etqId){

                $etqId =
                    (int) $etqId;

                if($etqId <= 0){
                    continue;
                }

                $insert->execute([
                    $conversaId,
                    $etqId,
                    $clienteId
                ]);

            }

        }

        $this->tocarAtualizacao($conversaId, $clienteId);

        return true;
    }


    public function atualizarNumeroNormalizado($conversaId, $normalizado)
    {
        $sql = $this->db->prepare("UPDATE conversas SET CVS_NumeroNormalizado = ?, CVS_DataAtualizacao = NOW() WHERE CVS_ID = ?");
        return $sql->execute([(string)$normalizado, (int)$conversaId]);
    }

    public function listarDuplicadasNormalizadas()
    {
        $sql = $this->db->query("
            SELECT CVS_ID, CLI_ID, MTA_ID, CVS_Numero, CVS_NumeroNormalizado, CVS_QtdeNaoLidas, CVS_DataUltimaMensagem
            FROM conversas
            WHERE CVS_Ativo = 'S'
            ORDER BY CVS_DataUltimaMensagem DESC, CVS_ID DESC
            LIMIT 5000
        ");

        $grupos = [];
        foreach($sql->fetchAll(PDO::FETCH_ASSOC) as $linha){
            $normalizado = TelefoneService::normalizar($linha['CVS_NumeroNormalizado'] ?: $linha['CVS_Numero']);
            if($normalizado === ''){ continue; }
            $chave = $linha['CLI_ID'] . '|' . $linha['MTA_ID'] . '|' . $normalizado;
            if(!isset($grupos[$chave])){
                $grupos[$chave] = [
                    'CLI_ID' => $linha['CLI_ID'],
                    'MTA_ID' => $linha['MTA_ID'],
                    'numero_normalizado' => $normalizado,
                    'total_conversas' => 0,
                    'nao_lidas' => 0,
                    'ultima_mensagem' => $linha['CVS_DataUltimaMensagem'],
                ];
            }
            $grupos[$chave]['total_conversas']++;
            $grupos[$chave]['nao_lidas'] += (int)($linha['CVS_QtdeNaoLidas'] ?? 0);
            if(strtotime($linha['CVS_DataUltimaMensagem'] ?? '1970-01-01') > strtotime($grupos[$chave]['ultima_mensagem'] ?? '1970-01-01')){
                $grupos[$chave]['ultima_mensagem'] = $linha['CVS_DataUltimaMensagem'];
            }
        }

        $duplicadas = array_values(array_filter($grupos, function($grupo){ return $grupo['total_conversas'] > 1; }));
        usort($duplicadas, function($a, $b){
            return [$b['total_conversas'], strtotime($b['ultima_mensagem'] ?? '1970-01-01')] <=> [$a['total_conversas'], strtotime($a['ultima_mensagem'] ?? '1970-01-01')];
        });

        return array_slice($duplicadas, 0, 100);
    }

    public function unificarDuplicadas($clienteId, $metaId, $numeroNormalizado)
    {
        $variantes = TelefoneService::variantes($numeroNormalizado);
        $placeholders = implode(',', array_fill(0, count($variantes), '?'));
        $sql = $this->db->prepare("SELECT * FROM conversas WHERE CLI_ID = ? AND MTA_ID = ? AND CVS_Ativo = 'S' AND (CVS_NumeroNormalizado IN ({$placeholders}) OR CVS_Numero IN ({$placeholders})) ORDER BY CVS_DataUltimaMensagem DESC, CVS_ID DESC");
        $sql->execute(array_merge([(int)$clienteId, (int)$metaId], $variantes, $variantes));
        $conversas = $sql->fetchAll(PDO::FETCH_ASSOC);
        if(count($conversas) < 2){ return ['sucesso'=>false, 'mensagem'=>'Nenhuma duplicidade encontrada.']; }
        $principal = array_shift($conversas);
        $principalId = (int)$principal['CVS_ID'];
        $this->db->beginTransaction();
        try{
            foreach($conversas as $dup){
                $dupId = (int)$dup['CVS_ID'];
                $this->db->prepare('UPDATE conversa_mensagens SET CVS_ID = ? WHERE CVS_ID = ?')->execute([$principalId, $dupId]);
                $this->db->prepare('INSERT IGNORE INTO conversa_etiqueta_vinculos (CVS_ID, ETQ_ID) SELECT ?, ETQ_ID FROM conversa_etiqueta_vinculos WHERE CVS_ID = ?')->execute([$principalId, $dupId]);
                if(!empty($dup['CON_Responsavel_USU_ID']) && strtotime($dup['CVS_DataAtualizacao'] ?? '1970-01-01') >= strtotime($principal['CVS_DataAtualizacao'] ?? '1970-01-01')){
                    $this->db->prepare('UPDATE conversas SET CON_Responsavel_USU_ID = ? WHERE CVS_ID = ?')->execute([(int)$dup['CON_Responsavel_USU_ID'], $principalId]);
                }
                $this->db->prepare("UPDATE conversas SET CVS_Ativo = 'N', CVS_DataAtualizacao = NOW() WHERE CVS_ID = ?")->execute([$dupId]);
            }
            $naoLidas = (int)$this->db->query("SELECT COUNT(*) FROM conversa_mensagens WHERE CVS_ID = {$principalId} AND MSG_Direcao = 'recebida' AND MSG_Status = 'recebida'")->fetchColumn();
            $this->db->prepare("UPDATE conversas SET CVS_NumeroNormalizado = ?, CVS_QtdeNaoLidas = ?, CVS_NaoLida = CASE WHEN ? > 0 THEN 'S' ELSE 'N' END, CVS_DataAtualizacao = NOW() WHERE CVS_ID = ?")->execute([$numeroNormalizado, $naoLidas, $naoLidas, $principalId]);
            $this->db->commit();
            return ['sucesso'=>true, 'mensagem'=>'Conversas unificadas com segurança.', 'principal_id'=>$principalId];
        }catch(\Throwable $e){ $this->db->rollBack(); return ['sucesso'=>false, 'mensagem'=>'Falha ao unificar conversas.']; }
    }

    private function tocarAtualizacao($conversaId, $clienteId)
    {
        $sql = $this->db->prepare("
            UPDATE conversas
            SET CVS_DataAtualizacao = NOW()
            WHERE CVS_ID = ?
            AND CLI_ID = ?
        ");

        return $sql->execute([
            $conversaId,
            $clienteId
        ]);
    }

    public function criarEtiqueta($clienteId, $nome, $cor = 'secondary')
    {
        $sql = $this->db->prepare("
            INSERT INTO conversa_etiquetas
            (
                CLI_ID,
                ETQ_Nome,
                ETQ_Cor
            )
            VALUES
            (
                ?, ?, ?
            )
        ");

        $sql->execute([
            $clienteId,
            $nome,
            $cor
        ]);

        return $this->db->lastInsertId();
    }

}
