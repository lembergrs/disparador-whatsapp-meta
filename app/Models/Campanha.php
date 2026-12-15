<?php

namespace Models;

use Core\Database;
use PDO;
use Services\MensagemStatusService;

class Campanha
{
    private $db;

    public function __construct()
    {
        $this->db =
            Database::getInstance();
    }

    public function gruposDisponiveis(): bool
    {
        static $disponivel;
        return $disponivel ??= (bool) $this->db->query("SHOW COLUMNS FROM campanhas LIKE 'CAM_Grupo'")->fetch();
    }

    public function listarGrupos(int $clienteId): array
    {
        if (!$this->gruposDisponiveis()) {
            return [];
        }
        $sql = $this->db->prepare('SELECT DISTINCT CAM_Grupo FROM campanhas WHERE CLI_ID = ? AND CAM_Grupo IS NOT NULL ORDER BY CAM_Grupo');
        $sql->execute([$clienteId]);
        return $sql->fetchAll(PDO::FETCH_COLUMN);
    }

    public function definirGrupo(int $id, int $clienteId, ?string $grupo): void
    {
        $sql = $this->db->prepare('UPDATE campanhas SET CAM_Grupo = ? WHERE CAM_ID = ? AND CLI_ID = ?');
        $sql->execute([$grupo, $id, $clienteId]);
    }

    public function arquivamentoDisponivel(): bool
    {
        static $disponivel;
        return $disponivel ??= (bool) $this->db->query("SHOW COLUMNS FROM campanhas LIKE 'CAM_ArquivadaEm'")->fetch();
    }

    public function definirArquivamento(int $id, int $clienteId, bool $arquivar): void
    {
        $valor = $arquivar ? 'COALESCE(CAM_ArquivadaEm, NOW())' : 'NULL';
        $sql = $this->db->prepare("UPDATE campanhas SET CAM_ArquivadaEm = $valor WHERE CAM_ID = ? AND CLI_ID = ?");
        $sql->execute([$id, $clienteId]);
    }

    public function listarPorCliente($clienteId, ?string $grupo = null, bool $semGrupo = false, bool $mostrarArquivadas = false)
    {
        $filtro = '';
        $params = [$clienteId];
        if (($semGrupo || $grupo !== null) && $this->gruposDisponiveis()) {
            $filtro = $semGrupo ? 'AND CAM_Grupo IS NULL' : 'AND CAM_Grupo = ?';
            if (!$semGrupo) {
                $params[] = $grupo;
            }
        }

        if (!$mostrarArquivadas && $this->arquivamentoDisponivel()) {
            $filtro .= ' AND CAM_ArquivadaEm IS NULL';
        }

        $sql = $this->db->prepare("SELECT campanhas.*,
                (SELECT MAX(f.FIL_DataEnvio) FROM fila_envio f WHERE f.CAM_ID = campanhas.CAM_ID) AS CAM_UltimoEnvio
            FROM campanhas
            WHERE CLI_ID = ? $filtro
            ORDER BY CAM_ID DESC");
        $sql->execute($params);
        return $sql->fetchAll(PDO::FETCH_ASSOC);
    }

    public function contarFalhasPorCampanha(array $campanhas, int $clienteId): array
    {
        $totais = [];
        $ids = array_map('intval', array_column($campanhas, 'CAM_ID'));

        foreach (array_chunk($ids, 25) as $lote) {
            $parametros = implode(', ', array_fill(0, count($lote), '?'));
            $sql = $this->db->prepare("
                SELECT f.CAM_ID, f.FIL_Status, f.FIL_MessageId
                FROM fila_envio f
                INNER JOIN campanhas cp ON cp.CAM_ID = f.CAM_ID
                INNER JOIN contatos ct ON ct.CON_ID = f.CON_ID AND ct.CLI_ID = cp.CLI_ID
                WHERE f.CAM_ID IN ($parametros)
                  AND cp.CLI_ID = ?
                  AND (f.FIL_MessageId IS NOT NULL OR f.FIL_Status IN ('erro', 'failed'))
            ");
            $sql->execute(array_merge($lote, [$clienteId]));
            $fila = $sql->fetchAll(PDO::FETCH_ASSOC);
            $retornos = $this->consultarRetornosMetaDaFila($fila, $clienteId);

            foreach ($fila as $item) {
                $retorno = $retornos[$item['FIL_MessageId'] ?? ''] ?? [];
                if (self::statusRelatorio($item['FIL_Status'], $retorno) === 'erro') {
                    $campanhaId = (int) $item['CAM_ID'];
                    $totais[$campanhaId] = ($totais[$campanhaId] ?? 0) + 1;
                }
            }
        }

        return $totais;
    }

    public static function statusRelatorio(string $statusFila, array $retorno): string
    {
        $statusMeta = MensagemStatusService::normalizar($retorno['MSG_Status'] ?? null);
        if (in_array($statusMeta, ['delivered', 'read'], true)) {
            return $statusMeta;
        }

        if ($statusMeta === 'failed' || isset($retorno['codigo_falha_registrada'])
            || in_array($statusFila, ['erro', 'failed'], true)) {
            return 'erro';
        }

        if ($statusFila === 'enviado') {
            return $statusMeta === 'sent' ? 'sent' : 'aguardando_confirmacao';
        }

        return $statusFila;
    }

    public function salvar($dados)
    {
        $sql = $this->db->prepare("

            INSERT INTO campanhas (

                CLI_ID,
                TMP_ID,
                LST_ID,
                CAM_SegmentacaoJson,
                CAM_HeaderMidiaTipo,
                CAM_HeaderMidiaId,
                CAM_HeaderMidiaNome,
                CAM_HeaderMidiaMime,
                CAM_HeaderMidiaTamanho,
                CAM_Nome,
                CAM_Descricao,
                CAM_Status,
                CAM_DataAgendamento,
                CAM_TotalContatos,
                CAM_TotalEnviados,
                CAM_TotalErros,
                CAM_DataCadastro

            ) VALUES (

                ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?,
                'agendada',
                ?,
                0,0,0,
                NOW()

            )

        ");

        $sql->execute([

        $dados['cliente_id'],
        $dados['template_id'],
        $dados['lista_id'] ?? null,
        $dados['segmentacao_json'] ?? null,
        $dados['midia_header']['tipo'] ?? null,
        $dados['midia_header']['media_id'] ?? null,
        $dados['midia_header']['nome_original'] ?? null,
        $dados['midia_header']['mime'] ?? null,
        $dados['midia_header']['tamanho'] ?? null,
        $dados['nome'],
        $dados['descricao'],
        $dados['data_agendamento']

        ]);

        return $this->db->lastInsertId();
    }

    public function contarPorCliente($clienteId)
    {
        $sql = $this->db->prepare('SELECT COUNT(*) FROM campanhas WHERE CLI_ID = ?');
        $sql->execute([(int) $clienteId]);
        return (int) $sql->fetchColumn();
    }

    public function atualizarTotalContatos(
        $campanhaId,
        $total
    )
    {
        $sql = $this->db->prepare("

            UPDATE campanhas

            SET CAM_TotalContatos = ?

            WHERE CAM_ID = ?

        ");

        return $sql->execute([

            $total,
            $campanhaId

        ]);
    }

    public function buscar($id)
    {
        $sql = $this->db->prepare("

            SELECT
                c.*,
                t.TMP_Nome,
                t.TMP_Componentes,
                t.TMP_Idioma,
                t.MTA_ID,
                t.TMP_HeaderTipo,
                t.TMP_HeaderMidiaUrlExemplo,
                t.TMP_HeaderDocumentoNome

            FROM campanhas c

            LEFT JOIN templates_meta t
                ON t.TMP_ID = c.TMP_ID

            WHERE c.CAM_ID = ?

        ");

        $sql->execute([$id]);

        return $sql->fetch(PDO::FETCH_ASSOC);
    }

    public function renomear(int $id, int $clienteId, string $nome): void
    {
        $duplicada = $this->db->prepare(
            'SELECT 1 FROM campanhas WHERE CLI_ID = ? AND CAM_Nome = ? AND CAM_ID <> ? LIMIT 1'
        );
        $duplicada->execute([$clienteId, $nome, $id]);
        if ($duplicada->fetchColumn()) {
            throw new \DomainException('Já existe uma campanha com esse nome.');
        }

        $sql = $this->db->prepare('UPDATE campanhas SET CAM_Nome = ? WHERE CAM_ID = ? AND CLI_ID = ?');
        $sql->execute([$nome, $id, $clienteId]);
    }

    public function buscarPorCliente($id, $clienteId)
    {
        $sql = $this->db->prepare("
            SELECT
                c.*,
                t.TMP_Nome,
                t.TMP_Componentes,
                t.TMP_Idioma,
                t.MTA_ID,
                t.TMP_HeaderTipo,
                t.TMP_HeaderMidiaUrlExemplo,
                t.TMP_HeaderDocumentoNome
            FROM campanhas c
            LEFT JOIN templates_meta t
                ON t.TMP_ID = c.TMP_ID
            WHERE c.CAM_ID = ?
            AND c.CLI_ID = ?
            LIMIT 1
        "
        );

        $sql->execute([
            $id,
            $clienteId
        ]);

        return $sql->fetch(PDO::FETCH_ASSOC);
    }

    public function listarFila($campanhaId)
    {
        $sql = $this->db->prepare("

            SELECT
                f.*,
                c.CON_Nome,
                c.CON_Telefone

            FROM fila_envio f

            INNER JOIN contatos c
            ON c.CON_ID = f.CON_ID

            WHERE f.CAM_ID = ?

            ORDER BY f.FIL_ID ASC

        ");

        $sql->execute([$campanhaId]);

        return $sql->fetchAll(PDO::FETCH_ASSOC);
    }

    public function listarFilaPorCliente($campanhaId, $clienteId)
    {
        $sql = $this->db->prepare("
            SELECT
                f.*,
                ct.CON_Nome,
                ct.CON_Telefone,
                ct.CON_Ativo
            FROM fila_envio f
            INNER JOIN campanhas cp
                ON cp.CAM_ID = f.CAM_ID
            INNER JOIN contatos ct
                ON ct.CON_ID = f.CON_ID
                AND ct.CLI_ID = cp.CLI_ID
            WHERE f.CAM_ID = ?
            AND cp.CLI_ID = ?
            ORDER BY f.FIL_ID ASC
        "
        );

        $sql->execute([
            $campanhaId,
            $clienteId
        ]);

        return $sql->fetchAll(PDO::FETCH_ASSOC);
    }
    
    public function consultarRetornosMetaDaFila(array $fila, int $clienteId): array
    {
        $ids = array_unique(array_filter(array_column($fila, 'FIL_MessageId')));
        $retornos = [];

        foreach (array_chunk($ids, 200) as $lote) {
            $parametros = implode(', ', array_fill(0, count($lote), '?'));

            $mensagens = $this->db->prepare("
                SELECT msg.MSG_MetaMessageId, msg.MSG_Status, msg.MSG_CodigoErro, msg.MSG_MensagemErro, cv.MTA_ID
                FROM conversa_mensagens msg
                INNER JOIN conversas cv ON cv.CVS_ID = msg.CVS_ID
                WHERE msg.MSG_MetaMessageId IN ($parametros)
                  AND cv.CLI_ID = ? AND msg.MSG_Direcao = 'enviada'
                ORDER BY msg.MSG_ID ASC
            ");
            $mensagens->execute(array_merge($lote, [$clienteId]));
            foreach ($mensagens->fetchAll(PDO::FETCH_ASSOC) as $mensagem) {
                $retornos[$mensagem['MSG_MetaMessageId']] ??= $mensagem;
            }

            $falhas = $this->db->prepare("
                SELECT CFM_MessageId, CFM_Codigo
                FROM consumo_falhas_meta
                WHERE CFM_MessageId IN ($parametros)
            ");
            $falhas->execute($lote);
            foreach ($falhas->fetchAll(PDO::FETCH_ASSOC) as $falha) {
                $retornos[$falha['CFM_MessageId']]['codigo_falha_registrada'] = $falha['CFM_Codigo'];
            }
        }

        return $retornos;
    }

    public function cancelarAbertasPorCliente(int $clienteId): void
    {
        $stmt = $this->db->prepare("UPDATE campanhas SET CAM_Status = 'cancelada'
            WHERE CLI_ID = ? AND CAM_Status IN ('rascunho','agendada','processando')");
        $stmt->execute([$clienteId]);
    }

    public function cancelar($id, $clienteId)
    {
        $sql = $this->db->prepare("

            UPDATE campanhas

            SET CAM_Status = 'cancelada'

            WHERE CAM_ID = ?
            AND CLI_ID = ?
            AND CAM_Status IN ('rascunho','agendada','processando')

        ");

        $sql->execute([
            $id,
            $clienteId
        ]);
        return $sql->rowCount() === 1;
    }

    public function buscarContatoExemplo($campanhaId)
    {
        $sql = $this->db->prepare("

            SELECT
                c.*

            FROM fila_envio f

            INNER JOIN contatos c
                ON c.CON_ID = f.CON_ID

            WHERE f.CAM_ID = ?

            LIMIT 1

        ");

        $sql->execute([
            $campanhaId
        ]);

        return $sql->fetch(PDO::FETCH_ASSOC);
    }

    public function buscarContatoExemploPorCliente($campanhaId, $clienteId)
    {
        $sql = $this->db->prepare("
            SELECT c.*
            FROM fila_envio f
            INNER JOIN campanhas cp
                ON cp.CAM_ID = f.CAM_ID
            INNER JOIN contatos c
                ON c.CON_ID = f.CON_ID
                AND c.CLI_ID = cp.CLI_ID
            WHERE f.CAM_ID = ?
            AND cp.CLI_ID = ?
            LIMIT 1
        "
        );

        $sql->execute([
            $campanhaId,
            $clienteId
        ]);

        return $sql->fetch(PDO::FETCH_ASSOC);
    }

    public function reagendarPrePago(int $id, int $clienteId, string $dataAgendamento): bool
    {
        $sql = $this->db->prepare("UPDATE campanhas SET CAM_DataAgendamento = ?
            WHERE CAM_ID = ? AND CLI_ID = ? AND CAM_Status = 'agendada'
            AND CAM_DataAgendamento <> ?");
        $sql->execute([$dataAgendamento, $id, $clienteId, $dataAgendamento]);

        return $sql->rowCount() === 1;
    }

    public function reagendar($id, $clienteId, $dataAgendamento)
    {
        $sql = $this->db->prepare("

            UPDATE campanhas

            SET
                CAM_Status = 'agendada',
                CAM_DataAgendamento = ?,
                CAM_TotalEnviados = 0,
                CAM_TotalErros = 0

            WHERE CAM_ID = ?
            AND CLI_ID = ?

        ");

        return $sql->execute([

            $dataAgendamento,
            $id,
            $clienteId

        ]);
    }





    public function resetarFila($campanhaId)
    {
        $sql = $this->db->prepare("

            UPDATE fila_envio

            SET
                FIL_Status = 'pendente',
                FIL_MessageId = NULL,
                FIL_DataEnvio = NULL,
                FIL_WorkerId = NULL,
                FIL_DataReserva = NULL,
                FIL_ProximaTentativa = NULL,
                FIL_UltimoErroTipo = NULL,
                FIL_UltimoErroCodigo = NULL,
                FIL_Erro = NULL,
                FIL_Retorno = NULL,
                FIL_Tentativas = 0

            WHERE CAM_ID = ?

        ");

        return $sql->execute([
            $campanhaId
        ]);
    }

    public function resetarFilaPorCliente($campanhaId, $clienteId)
    {
        $sql = $this->db->prepare("
            UPDATE fila_envio f
            INNER JOIN campanhas c
                ON c.CAM_ID = f.CAM_ID
            SET
                f.FIL_Status = 'pendente',
                f.FIL_MessageId = NULL,
                f.FIL_DataEnvio = NULL,
                f.FIL_WorkerId = NULL,
                f.FIL_DataReserva = NULL,
                f.FIL_ProximaTentativa = NULL,
                f.FIL_UltimoErroTipo = NULL,
                f.FIL_UltimoErroCodigo = NULL,
                f.FIL_Erro = NULL,
                f.FIL_Retorno = NULL,
                f.FIL_Tentativas = 0
            WHERE f.CAM_ID = ?
            AND c.CLI_ID = ?
        "
        );

        return $sql->execute([
            $campanhaId,
            $clienteId
        ]);
    }

}
