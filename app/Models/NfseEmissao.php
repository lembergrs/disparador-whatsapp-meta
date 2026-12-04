<?php

namespace Models;

use Core\Database;
use PDO;

class NfseEmissao
{
    public const STATUS_PENDENTE_DADOS = 'pendente_dados';
    public const STATUS_PENDENTE = 'pendente';
    public const STATUS_PROCESSANDO = 'processando';
    public const STATUS_RECONCILIACAO_PENDENTE = 'reconciliacao_pendente';
    public const STATUS_EMITIDA = 'emitida';
    public const STATUS_ERRO_TEMPORARIO = 'erro_temporario';
    public const STATUS_ERRO_DEFINITIVO = 'erro_definitivo';
    public const STATUS_CANCELAMENTO_PENDENTE = 'cancelamento_pendente';
    public const STATUS_CANCELADA = 'cancelada';

    private $db;

    public function __construct($db = null)
    {
        $this->db = $db ?: Database::getInstance();
    }

    public static function statusPermitidos()
    {
        return array_keys(self::transicoesPermitidas());
    }

    public static function transicoesPermitidas()
    {
        return [
            self::STATUS_PENDENTE_DADOS => [self::STATUS_PENDENTE, self::STATUS_ERRO_DEFINITIVO],
            self::STATUS_PENDENTE => [self::STATUS_PROCESSANDO, self::STATUS_ERRO_DEFINITIVO],
            self::STATUS_PROCESSANDO => [self::STATUS_EMITIDA, self::STATUS_RECONCILIACAO_PENDENTE, self::STATUS_ERRO_TEMPORARIO, self::STATUS_ERRO_DEFINITIVO],
            self::STATUS_RECONCILIACAO_PENDENTE => [self::STATUS_EMITIDA, self::STATUS_ERRO_DEFINITIVO],
            self::STATUS_EMITIDA => [self::STATUS_CANCELAMENTO_PENDENTE],
            self::STATUS_ERRO_TEMPORARIO => [self::STATUS_PENDENTE, self::STATUS_PROCESSANDO, self::STATUS_ERRO_DEFINITIVO],
            self::STATUS_ERRO_DEFINITIVO => [self::STATUS_PROCESSANDO],
            self::STATUS_CANCELAMENTO_PENDENTE => [self::STATUS_CANCELADA, self::STATUS_ERRO_TEMPORARIO, self::STATUS_ERRO_DEFINITIVO],
            self::STATUS_CANCELADA => []
        ];
    }

    public static function transicaoPermitida($statusAtual, $novoStatus)
    {
        if($statusAtual === null || $statusAtual === $novoStatus){
            return true;
        }

        $transicoes = self::transicoesPermitidas();

        return in_array($novoStatus, $transicoes[$statusAtual] ?? [], true);
    }

    public static function chaveIdempotencia($cobrancaId)
    {
        return 'nfse:cobranca:' . (int) $cobrancaId . ':' . bin2hex(random_bytes(8));
    }

    public function buscarAtivaPorCobranca($cobrancaId)
    {
        $sql = $this->db->prepare("SELECT * FROM nfse_emissoes WHERE COB_ID = ? AND NFE_EmissaoAtiva = 1 ORDER BY NFE_ID DESC LIMIT 1");
        $sql->execute([(int) $cobrancaId]);

        return $sql->fetch(PDO::FETCH_ASSOC);
    }

    public function buscarPorCobranca($cobrancaId)
    {
        return $this->buscarAtivaPorCobranca($cobrancaId);
    }

    public function buscarAtivaPorClienteECobranca($clienteId, $cobrancaId)
    {
        $sql = $this->db->prepare("SELECT * FROM nfse_emissoes WHERE CLI_ID = ? AND COB_ID = ? AND NFE_EmissaoAtiva = 1 ORDER BY NFE_ID DESC LIMIT 1");
        $sql->execute([(int) $clienteId, (int) $cobrancaId]);

        return $sql->fetch(PDO::FETCH_ASSOC);
    }

    public function buscarPorClienteECobranca($clienteId, $cobrancaId)
    {
        return $this->buscarAtivaPorClienteECobranca($clienteId, $cobrancaId);
    }

    public function buscarHistoricoPorCobranca($cobrancaId)
    {
        $sql = $this->db->prepare("SELECT * FROM nfse_emissoes WHERE COB_ID = ? ORDER BY NFE_ID DESC");
        $sql->execute([(int) $cobrancaId]);

        return $sql->fetchAll(PDO::FETCH_ASSOC);
    }

    public function criarOuBuscarPorCobranca(array $cobranca, array $opcoes = [])
    {
        $cobrancaId = (int) ($cobranca['COB_ID'] ?? 0);
        $clienteId = (int) ($cobranca['CLI_ID'] ?? 0);

        if($cobrancaId <= 0 || $clienteId <= 0){
            throw new \InvalidArgumentException('Cobrança inválida para reserva de NFS-e.');
        }

        $existente = $this->buscarAtivaPorCobranca($cobrancaId);

        if($existente){
            return $existente;
        }

        $idempotencyKey = self::chaveIdempotencia($cobrancaId);
        $statusSolicitado = $opcoes['status'] ?? self::STATUS_PENDENTE_DADOS;
        $status = in_array($statusSolicitado, self::statusPermitidos(), true)
            ? $statusSolicitado
            : self::STATUS_PENDENTE_DADOS;

        $sql = $this->db->prepare("
            INSERT INTO nfse_emissoes (
                CLI_ID, COB_ID, NFE_ReferenciaPagamento, NFE_Status, NFE_IdempotencyKey,
                NFE_PrestadorCnpj, NFE_Ambiente, NFE_Competencia, NFE_ValorFiscal, NFE_DescricaoServico, NFE_Serie, NFE_EmissaoAtiva, NFE_DataReserva
            ) VALUES (
                :cliente, :cobranca, :referencia, :status, :idempotency,
                :prestador_cnpj, :ambiente, :competencia, :valor, :descricao, :serie, 1, NOW()
            )
        ");

        try{
            $sql->execute([
                ':cliente' => $clienteId,
                ':cobranca' => $cobrancaId,
                ':referencia' => $cobranca['COB_ProviderPaymentId'] ?? null,
                ':status' => $status,
                ':idempotency' => $idempotencyKey,
                ':prestador_cnpj' => isset($opcoes['prestador_cnpj']) ? preg_replace('/\D/', '', (string) $opcoes['prestador_cnpj']) : null,
                ':ambiente' => $opcoes['ambiente'] ?? null,
                ':competencia' => $opcoes['competencia'] ?? date('Y-m-d'),
                ':valor' => $opcoes['valor'] ?? ($cobranca['COB_Valor'] ?? 0),
                ':descricao' => $opcoes['descricao'] ?? null,
                ':serie' => $opcoes['serie'] ?? null
            ]);
        }catch(\PDOException $e){
            if(!$this->erroDuplicidade($e)){
                throw $e;
            }

            $existente = $this->buscarAtivaPorCobranca($cobrancaId);

            if($existente){
                return $existente;
            }

            if(strpos($e->getMessage(), 'NFE_EmissaoAtiva') !== false){
                throw new \RuntimeException('Migration de reemissão de NFS-e pendente: NFE_EmissaoAtiva não existe.');
            }

            throw $e;
        }

        return $this->buscarAtivaPorCobranca($cobrancaId);
    }


    public function prepararSnapshotFiscal($nfseId, $codigoTributacao, $descricaoServico)
    {
        $codigoTributacao = trim((string) $codigoTributacao);
        $descricaoServico = trim((string) $descricaoServico);

        if($codigoTributacao === '' || $descricaoServico === ''){
            throw new \InvalidArgumentException('Snapshot fiscal de NFS-e exige código tributário e descrição.');
        }

        $sql = $this->db->prepare("
            UPDATE nfse_emissoes
            SET NFE_CodigoTributacaoNacional = COALESCE(NFE_CodigoTributacaoNacional, :codigo),
                NFE_DescricaoServicoSnapshot = COALESCE(NFE_DescricaoServicoSnapshot, :descricao),
                NFE_DescricaoServico = COALESCE(NFE_DescricaoServico, :descricao_legado),
                NFE_DataAtualizacao = NOW()
            WHERE NFE_ID = :id
            AND NFE_Status IN (:pendente_dados, :pendente, :erro_temporario)
        ");

        $sql->execute([
            ':codigo' => $codigoTributacao,
            ':descricao' => $descricaoServico,
            ':descricao_legado' => $descricaoServico,
            ':id' => (int) $nfseId,
            ':pendente_dados' => self::STATUS_PENDENTE_DADOS,
            ':pendente' => self::STATUS_PENDENTE,
            ':erro_temporario' => self::STATUS_ERRO_TEMPORARIO
        ]);

        return $sql->rowCount() >= 0;
    }


    public function prepararContextoFiscalAntesDaReserva($nfseId, $prestadorCnpj, $ambiente, $serie)
    {
        $prestadorCnpj = preg_replace('/\D/', '', (string) $prestadorCnpj);
        $ambiente = trim((string) $ambiente);
        $serie = trim((string) $serie);

        if(strlen($prestadorCnpj) !== 14 || $ambiente === '' || $serie === ''){
            throw new \InvalidArgumentException('Contexto fiscal atual inválido para preparar reserva de numDPS.');
        }

        $sql = $this->db->prepare("
            UPDATE nfse_emissoes
            SET NFE_PrestadorCnpj = CASE
                    WHEN NFE_PrestadorCnpj IS NULL OR NFE_PrestadorCnpj = '' OR LENGTH(REPLACE(REPLACE(REPLACE(NFE_PrestadorCnpj, '.', ''), '/', ''), '-', '')) <> 14 THEN :prestador_cnpj
                    ELSE NFE_PrestadorCnpj
                END,
                NFE_Ambiente = CASE
                    WHEN NFE_Ambiente IS NULL OR NFE_Ambiente = '' OR NFE_Ambiente NOT IN ('production','sandbox','homologation','local') THEN :ambiente
                    ELSE NFE_Ambiente
                END,
                NFE_Serie = CASE
                    WHEN NFE_Serie IS NULL OR NFE_Serie = '' THEN :serie
                    ELSE NFE_Serie
                END,
                NFE_DataAtualizacao = NOW()
            WHERE NFE_ID = :id
            AND NFE_EmissaoAtiva = 1
            AND NFE_NumDps IS NULL
            AND NFE_RequestIdEmissao IS NULL
            AND NFE_Status IN (:pendente_dados, :pendente, :erro_temporario, :erro_definitivo)
        ");

        return $sql->execute([
            ':prestador_cnpj' => $prestadorCnpj,
            ':ambiente' => $ambiente,
            ':serie' => $serie,
            ':id' => (int) $nfseId,
            ':pendente_dados' => self::STATUS_PENDENTE_DADOS,
            ':pendente' => self::STATUS_PENDENTE,
            ':erro_temporario' => self::STATUS_ERRO_TEMPORARIO,
            ':erro_definitivo' => self::STATUS_ERRO_DEFINITIVO
        ]);
    }

    public function atribuirNumDps($nfseId, $numDps)
    {
        $sql = $this->db->prepare("
            UPDATE nfse_emissoes
            SET NFE_NumDps = ?, NFE_DataAtualizacao = NOW()
            WHERE NFE_ID = ?
            AND NFE_NumDps IS NULL
        ");

        $sql->execute([(string) $numDps, (int) $nfseId]);

        return $sql->rowCount() === 1;
    }

    public function atualizarStatus($nfseId, $status, array $erro = [], $statusAtualEsperado = null)
    {
        if(!in_array($status, self::statusPermitidos(), true)){
            throw new \InvalidArgumentException('Status de NFS-e inválido.');
        }

        if(!self::transicaoPermitida($statusAtualEsperado, $status)){
            throw new \InvalidArgumentException('Transição de status de NFS-e não permitida.');
        }

        $whereStatus = $statusAtualEsperado !== null ? ' AND NFE_Status = :status_atual' : " AND NFE_Status <> 'cancelada'";

        $sql = $this->db->prepare("\n            UPDATE nfse_emissoes\n            SET NFE_Status = :status,\n                NFE_UltimoErroTipo = :erro_tipo,\n                NFE_UltimoErroCodigo = :erro_codigo,\n                NFE_UltimoErroMensagem = :erro_mensagem,\n                NFE_DataAtualizacao = NOW()\n            WHERE NFE_ID = :id" . $whereStatus . "\n        ");

        $params = [
            ':status' => $status,
            ':erro_tipo' => $erro['tipo'] ?? null,
            ':erro_codigo' => $erro['codigo'] ?? null,
            ':erro_mensagem' => $this->sanitizarMensagem($erro['mensagem'] ?? null),
            ':id' => (int) $nfseId
        ];

        if($statusAtualEsperado !== null){
            $params[':status_atual'] = $statusAtualEsperado;
        }

        return $sql->execute($params);
    }


    public function buscarPorId($nfseId)
    {
        $sql = $this->db->prepare("SELECT * FROM nfse_emissoes WHERE NFE_ID = ? LIMIT 1");
        $sql->execute([(int) $nfseId]);

        return $sql->fetch(PDO::FETCH_ASSOC);
    }

    public function listarAdmin($status = null, $limit = 100)
    {
        $limit = max(1, min(200, (int) $limit));
        $params = [];
        $where = '';

        if($status !== null && $status !== ''){
            $where = 'WHERE n.NFE_Status = :status';
            $params[':status'] = $status;
        }

        $sql = $this->db->prepare("
            SELECT n.*, c.CLI_Nome, c.CLI_Email, cb.COB_Valor, cb.COB_Status, cb.COB_DataVencimento, cb.COB_DataPagamento
            FROM nfse_emissoes n
            LEFT JOIN clientes c ON c.CLI_ID = n.CLI_ID
            LEFT JOIN cobrancas cb ON cb.COB_ID = n.COB_ID
            {$where}
            ORDER BY n.NFE_ID DESC
            LIMIT {$limit}
        ");
        $sql->execute($params);

        return $sql->fetchAll(PDO::FETCH_ASSOC);
    }


    public function buscarVigentesPorCobrancas(array $cobrancaIds, $clienteId = null)
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $cobrancaIds), function($id){ return $id > 0; })));
        if(empty($ids)){
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $params = $ids;
        $filtroCliente = '';

        if($clienteId !== null){
            $filtroCliente = ' AND CLI_ID = ?';
            $params[] = (int) $clienteId;
        }

        $sql = $this->db->prepare("
            SELECT NFE_ID, CLI_ID, COB_ID, NFE_Status, NFE_DataEmissao,
                   NFE_XmlStoragePath, NFE_EmissaoAtiva
            FROM nfse_emissoes
            WHERE COB_ID IN ({$placeholders})
            {$filtroCliente}
            AND (NFE_EmissaoAtiva = 1 OR NFE_Status = 'cancelada')
            AND NFE_Status IN ('pendente_dados','pendente','processando','reconciliacao_pendente','emitida','erro_temporario','erro_definitivo','cancelamento_pendente','cancelada')
            ORDER BY COB_ID ASC,
                     CASE WHEN NFE_EmissaoAtiva = 1 THEN 0 ELSE 1 END ASC,
                     NFE_ID DESC
        ");
        $sql->execute($params);

        $vigentes = [];
        while($row = $sql->fetch(PDO::FETCH_ASSOC)){
            $cobrancaId = (int) ($row['COB_ID'] ?? 0);
            if($cobrancaId <= 0 || isset($vigentes[$cobrancaId])){
                continue;
            }

            $vigentes[$cobrancaId] = [
                'NFE_ID' => (int) ($row['NFE_ID'] ?? 0),
                'COB_ID' => $cobrancaId,
                'NFE_Status' => (string) ($row['NFE_Status'] ?? ''),
                'NFE_DataEmissao' => $row['NFE_DataEmissao'] ?? null,
                'tem_pdf' => !empty($row['NFE_XmlStoragePath']),
                'tem_xml' => !empty($row['NFE_XmlStoragePath'])
            ];
        }

        return $vigentes;
    }

    public function prepararProcessamento($nfseId, $statusAtualEsperado, ?array $snapshotEditado = null)
    {
        if (!self::transicaoPermitida($statusAtualEsperado, self::STATUS_PROCESSANDO)) {
            throw new \InvalidArgumentException('Transição de status de NFS-e não permitida.');
        }

        $camposDescricao = '';
        $filtroDescricao = '';
        $params = [
            ':status' => self::STATUS_PROCESSANDO,
            ':id' => (int) $nfseId,
            ':status_atual' => $statusAtualEsperado,
        ];
        if ($snapshotEditado !== null) {
            $camposDescricao = 'NFE_CodigoTributacaoNacional = COALESCE(NFE_CodigoTributacaoNacional, :codigo),
                NFE_DescricaoServicoSnapshot = :descricao, NFE_DescricaoServico = :descricao_legado,';
            $filtroDescricao = 'AND NFE_NumDps IS NULL';
            $params[':codigo'] = $snapshotEditado['codigo_tributacao_nacional'];
            $params[':descricao'] = $snapshotEditado['descricao_servico'];
            $params[':descricao_legado'] = $snapshotEditado['descricao_servico'];
            if (isset($snapshotEditado['valor_fiscal'])) {
                $camposDescricao .= ' NFE_ValorFiscal = :valor_fiscal,';
                $params[':valor_fiscal'] = $snapshotEditado['valor_fiscal'];
            }
        }
        $sql = $this->db->prepare("
            UPDATE nfse_emissoes
            SET {$camposDescricao}
                NFE_Status = :status,
                NFE_UltimoErroTipo = NULL,
                NFE_UltimoErroCodigo = NULL,
                NFE_UltimoErroMensagem = NULL,
                NFE_DataAtualizacao = NOW()
            WHERE NFE_ID = :id AND NFE_Status = :status_atual {$filtroDescricao}
        ");
        $sql->execute($params);

        return $sql->rowCount() === 1;
    }

    public function persistirSucessoEmissao($nfseId, array $resultado)
    {
        $sql = $this->db->prepare("
            UPDATE nfse_emissoes
            SET NFE_Status = :status,
                NFE_RequestIdEmissao = :request_id,
                NFE_IdDps = :id_dps,
                NFE_ChaveDps = :chave_dps,
                NFE_ChaveAcesso = :chave_acesso,
                NFE_DataEmissao = NOW(),
                NFE_Tentativas = NFE_Tentativas + 1,
                NFE_UltimoErroTipo = NULL,
                NFE_UltimoErroCodigo = NULL,
                NFE_UltimoErroMensagem = NULL,
                NFE_RetornoSanitizado = :retorno,
                NFE_DataAtualizacao = NOW()
            WHERE NFE_ID = :id
            AND NFE_Status = :status_atual
        ");

        return $sql->execute([
            ':status' => self::STATUS_EMITIDA,
            ':request_id' => $resultado['request_id'] ?? null,
            ':id_dps' => $resultado['id_dps'] ?? null,
            ':chave_dps' => $resultado['chave_dps'] ?? null,
            ':chave_acesso' => $resultado['chave_acesso'] ?? null,
            ':retorno' => json_encode($this->sanitizarArray($resultado['retorno_sanitizado'] ?? $resultado), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':id' => (int) $nfseId,
            ':status_atual' => self::STATUS_PROCESSANDO
        ]);
    }

    public function persistirErroEmissao($nfseId, array $resultado, $statusAtualEsperado = self::STATUS_PROCESSANDO)
    {
        $status = !empty($resultado['incerto'])
            ? self::STATUS_RECONCILIACAO_PENDENTE
            : (!empty($resultado['temporario']) ? self::STATUS_ERRO_TEMPORARIO : self::STATUS_ERRO_DEFINITIVO);

        $sql = $this->db->prepare("
            UPDATE nfse_emissoes
            SET NFE_Status = :status,
                NFE_RequestIdEmissao = COALESCE(:request_id, NFE_RequestIdEmissao),
                NFE_Tentativas = NFE_Tentativas + 1,
                NFE_UltimoErroTipo = :erro_tipo,
                NFE_UltimoErroCodigo = :erro_codigo,
                NFE_UltimoErroMensagem = :erro_mensagem,
                NFE_RetornoSanitizado = :retorno,
                NFE_DataAtualizacao = NOW()
            WHERE NFE_ID = :id
            AND NFE_Status = :status_atual
        ");

        return $sql->execute([
            ':status' => $status,
            ':request_id' => $resultado['request_id'] ?? null,
            ':erro_tipo' => $resultado['tipo_erro'] ?? null,
            ':erro_codigo' => $resultado['error_code'] ?? null,
            ':erro_mensagem' => $this->sanitizarMensagem($resultado['error_message'] ?? null),
            ':retorno' => json_encode($this->sanitizarArray($resultado['retorno_sanitizado'] ?? $resultado), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':id' => (int) $nfseId,
            ':status_atual' => $statusAtualEsperado
        ]);
    }


    public function registrarFalhaDocumento($nfseId, $tipo, $codigo, $mensagem)
    {
        $sql = $this->db->prepare("
            UPDATE nfse_emissoes
            SET NFE_UltimoErroTipo = :erro_tipo,
                NFE_UltimoErroCodigo = :erro_codigo,
                NFE_UltimoErroMensagem = :erro_mensagem,
                NFE_DataAtualizacao = NOW()
            WHERE NFE_ID = :id
            AND NFE_Status <> 'cancelada'
        ");

        return $sql->execute([
            ':erro_tipo' => $tipo,
            ':erro_codigo' => $codigo,
            ':erro_mensagem' => $this->sanitizarMensagem($mensagem),
            ':id' => (int) $nfseId
        ]);
    }


    public function persistirRequestConsulta($nfseId, array $resultado, $tipo = 'consulta')
    {
        $campoRequest = $tipo === 'cancelamento' ? 'NFE_RequestIdCancelamento' : 'NFE_RequestIdConsulta';
        $statusSet = $tipo === 'cancelamento' && !empty($resultado['sucesso']) ? ', NFE_Status = :status_cancelada, NFE_EmissaoAtiva = NULL, NFE_DataCancelamento = NOW()' : '';
        $sql = $this->db->prepare("
            UPDATE nfse_emissoes
            SET {$campoRequest} = :request_id,
                NFE_RetornoSanitizado = :retorno,
                NFE_UltimoErroTipo = :erro_tipo,
                NFE_UltimoErroCodigo = :erro_codigo,
                NFE_UltimoErroMensagem = :erro_mensagem,
                NFE_DataAtualizacao = NOW()
                {$statusSet}
            WHERE NFE_ID = :id
        ");

        $params = [
            ':request_id' => $resultado['request_id'] ?? null,
            ':retorno' => json_encode($this->sanitizarArray($resultado['retorno_sanitizado'] ?? $resultado), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':erro_tipo' => empty($resultado['sucesso']) ? ($resultado['tipo_erro'] ?? 'consulta') : null,
            ':erro_codigo' => empty($resultado['sucesso']) ? ($resultado['error_code'] ?? null) : null,
            ':erro_mensagem' => empty($resultado['sucesso']) ? $this->sanitizarMensagem($resultado['error_message'] ?? null) : null,
            ':id' => (int) $nfseId
        ];

        if($tipo === 'cancelamento' && !empty($resultado['sucesso'])){
            $params[':status_cancelada'] = self::STATUS_CANCELADA;
        }

        return $sql->execute($params);
    }

    public function arquivoPrivado($nfseId, $tipo)
    {
        $colPath = $tipo === 'pdf' ? 'NFE_PdfStoragePath' : 'NFE_XmlStoragePath';
        $colHash = $tipo === 'pdf' ? 'NFE_PdfSha256' : 'NFE_XmlSha256';
        $sql = $this->db->prepare("SELECT NFE_ID, CLI_ID, COB_ID, {$colPath} AS path, {$colHash} AS hash FROM nfse_emissoes WHERE NFE_ID = ? LIMIT 1");
        $sql->execute([(int) $nfseId]);

        return $sql->fetch(PDO::FETCH_ASSOC);
    }

    public function persistirArquivoXml($nfseId, $pathRelativo, $hash)
    {
        $sql = $this->db->prepare("
            UPDATE nfse_emissoes
            SET NFE_XmlStoragePath = :path,
                NFE_XmlSha256 = :hash,
                NFE_DataAtualizacao = NOW()
            WHERE NFE_ID = :id
        ");

        return $sql->execute([
            ':path' => $this->normalizarPathRelativo($pathRelativo),
            ':hash' => $hash,
            ':id' => (int) $nfseId
        ]);
    }

    private function normalizarPathRelativo($path)
    {
        $path = str_replace('\\', '/', (string) $path);
        $path = ltrim($path, '/');
        if(strpos($path, '..') !== false){
            throw new \InvalidArgumentException('Caminho de arquivo fiscal inválido.');
        }
        return $path;
    }

    private function sanitizarArray(array $dados)
    {
        if(class_exists('Services\\NfseSanitizer')){
            return \Services\NfseSanitizer::dados($dados);
        }
        return $dados;
    }

    public function sanitizarMensagem($mensagem)
    {
        if($mensagem === null){
            return null;
        }

        $mensagem = (string) $mensagem;
        $padroes = [
            '/Authorization\s*[:=]\s*Bearer\s+[^,;\s]+/i' => 'Authorization: Bearer ***',
            '/Bearer\s+[^,;\s]+/i' => 'Bearer ***',
            '/(API_AUTH_TOKEN|senhaCert|CERT_PASSWORD|password|senha|cert|PFX|base64)\s*[:=]\s*[^,;\s]+/i' => '$1=***',
            '/(\/[^\s,;]*)(cert|pfx|nfse)[^\s,;]*/i' => '[caminho_sensivel]'
        ];

        foreach($padroes as $padrao => $substituicao){
            $mensagem = preg_replace($padrao, $substituicao, $mensagem);
        }

        $mensagem = preg_replace('/[\r\n\t]+/', ' ', $mensagem);

        return mb_substr(trim($mensagem), 0, 1000);
    }

    private function erroDuplicidade(\PDOException $e)
    {
        $errorInfo = $e->errorInfo ?? [];
        $sqlState = (string) ($errorInfo[0] ?? $e->getCode());
        $driverCode = (string) ($errorInfo[1] ?? '');

        return $sqlState === '23000' || $driverCode === '1062';
    }
}
