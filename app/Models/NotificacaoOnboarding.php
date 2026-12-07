<?php

namespace Models;

use Core\Database;
use PDO;
use Services\EventoNotificacao;

class NotificacaoOnboarding
{
    private $db;
    public function __construct($db = null){ $this->db = $db ?: Database::getInstance(); }

    public function listarPendentesConexao($ultimoId = 0, $limite = 100)
    {
        $limite = max(1, min(500, (int)$limite));
        $sql = $this->db->prepare("SELECT c.CLI_ID, c.CLI_Nome, c.CLI_NomeFantasia, c.CLI_Email, c.CLI_Telefone, c.CLI_DataCadastro, c.CLI_DataLiberacao, c.CLI_Ativo FROM clientes c WHERE c.CLI_ID > ? AND c.CLI_Ativo='S' AND c.CLI_DataCadastro <= DATE_SUB(NOW(), INTERVAL 24 HOUR) AND (c.CLI_DataLiberacao IS NULL OR c.CLI_DataLiberacao='') AND NOT EXISTS (SELECT 1 FROM meta_contas m WHERE m.CLI_ID=c.CLI_ID AND m.MTA_Ativo='S' AND COALESCE(m.MTA_WabaId,'')<>'' AND COALESCE(m.MTA_PhoneNumberId,'')<>'') AND NOT EXISTS (SELECT 1 FROM notificacoes n WHERE n.CLI_ID=c.CLI_ID AND n.NOT_Tipo=? AND n.NOT_Canal='whatsapp' AND n.NOT_Status IN ('enviada','processando','erro_definitivo')) ORDER BY c.CLI_ID ASC LIMIT {$limite}");
        $sql->execute([(int)$ultimoId, EventoNotificacao::CADASTRO_PENDENTE_CONEXAO]);
        return $sql->fetchAll(PDO::FETCH_ASSOC);
    }

    public function continuaSemConexao($clienteId)
    {
        $sql = $this->db->prepare("SELECT 1 FROM clientes c WHERE c.CLI_ID=? AND c.CLI_Ativo='S' AND c.CLI_DataCadastro <= DATE_SUB(NOW(), INTERVAL 24 HOUR) AND (c.CLI_DataLiberacao IS NULL OR c.CLI_DataLiberacao='') AND NOT EXISTS (SELECT 1 FROM meta_contas m WHERE m.CLI_ID=c.CLI_ID AND m.MTA_Ativo='S' AND COALESCE(m.MTA_WabaId,'')<>'' AND COALESCE(m.MTA_PhoneNumberId,'')<>'') LIMIT 1");
        $sql->execute([(int)$clienteId]); return (bool)$sql->fetchColumn();
    }

    public function listarTrialTresDias(int $ultimoId, int $limite, ?int $clienteId = null): array
    {
        $limite = max(1, min(500, $limite));
        $filtroCliente = $clienteId === null ? '' : 'AND c.CLI_ID = ?';
        $sql = $this->db->prepare("
            SELECT c.CLI_ID, c.CLI_Nome, c.CLI_NomeFantasia, c.CLI_Email, c.CLI_Telefone
            FROM clientes c
            LEFT JOIN consumo_mensal cm ON cm.CLI_ID = c.CLI_ID AND cm.CMS_AnoMes = ?
            WHERE c.CLI_ID > ? $filtroCliente
              AND c.CLI_Ativo = 'S' AND c.CLI_StatusCadastro = 'ativo' AND c.CLI_StatusPagamento = 'pendente'
              AND COALESCE(c.CLI_TipoConta, '') <> 'cliente_partner_vinculado'
              AND NOT EXISTS (
                  SELECT 1 FROM parceiros_api p
                  WHERE p.CLI_ID = c.CLI_ID AND c.CLI_TipoConta = 'cliente_partner'
                    AND p.PAR_Ativo = 'S' AND p.PAR_StatusCadastro = 'aprovado'
              )
              AND c.CLI_DataLiberacao > DATE_SUB(NOW(), INTERVAL 5 DAY)
              AND c.CLI_DataLiberacao <= DATE_SUB(NOW(), INTERVAL 4 DAY)
              AND COALESCE(cm.CMS_Mensagens, 0) < 200
              AND NOT EXISTS (
                  SELECT 1 FROM notificacoes n
                  WHERE n.CLI_ID = c.CLI_ID AND n.NOT_Tipo = ? AND n.NOT_Canal = 'whatsapp'
                    AND n.NOT_Status IN ('enviada', 'processando', 'erro_definitivo')
              )
            ORDER BY c.CLI_ID ASC LIMIT $limite
        ");
        $params = [date('Ym'), $ultimoId];
        if ($clienteId !== null) {
            $params[] = $clienteId;
        }
        $params[] = EventoNotificacao::TRIAL_3_DIAS;
        $sql->execute($params);
        return $sql->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function elegivelPorDados(array $cliente, $agora = null)
    {
        $agora = $agora ?: new \DateTimeImmutable();
        $cadastro = !empty($cliente['CLI_DataCadastro']) ? new \DateTimeImmutable($cliente['CLI_DataCadastro']) : null;
        return ($cliente['CLI_Ativo'] ?? '') === 'S' && $cadastro && $cadastro <= $agora->modify('-24 hours') && empty($cliente['CLI_DataLiberacao']) && empty($cliente['meta_conectada']);
    }
}
