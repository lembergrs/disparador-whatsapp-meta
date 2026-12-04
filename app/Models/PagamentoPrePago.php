<?php

namespace Models;

use Core\Database;
use PDO;

final class PagamentoPrePago
{
    public const ORIGEM = 'pre_pago';

    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::getInstance();
    }

    public function buscar(int $cobrancaId): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM pre_pago_pagamentos WHERE COB_ID = ?');
        $stmt->execute([$cobrancaId]);

        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function buscarPorChave(int $clienteId, string $chave): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM pre_pago_pagamentos WHERE CLI_ID = ? AND PPP_Chave = ?');
        $stmt->execute([$clienteId, $chave]);

        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function buscarAtivacaoAberta(int $clienteId): ?array
    {
        $stmt = $this->db->prepare("SELECT c.*, p.PPP_Discriminacao FROM pre_pago_pagamentos p
            JOIN cobrancas c ON c.COB_ID = p.COB_ID
            WHERE p.CLI_ID = ? AND p.PPP_AtivacaoCentavos > 0
            AND c.COB_Status IN ('pendente', 'vencido') ORDER BY p.COB_ID DESC LIMIT 1");
        $stmt->execute([$clienteId]);

        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function listarComprasAbertas(int $clienteId): array
    {
        $stmt = $this->db->prepare("SELECT c.COB_ID, c.COB_LinkPagamento, c.COB_PixCopiaCola, p.PPP_Discriminacao
            FROM pre_pago_pagamentos p JOIN cobrancas c ON c.COB_ID = p.COB_ID AND c.CLI_ID = p.CLI_ID
            WHERE p.CLI_ID = ? AND p.PPP_AtivacaoCentavos = 0
            AND c.COB_Status IN ('pendente', 'vencido') ORDER BY p.COB_ID DESC");
        $stmt->execute([$clienteId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function possuiAtivacaoAberta(int $clienteId): bool
    {
        return $this->buscarAtivacaoAberta($clienteId) !== null;
    }

    public function registrar(int $cobrancaId, int $clienteId, int $planoId, string $chave, array $composicao): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO pre_pago_pagamentos (COB_ID, CLI_ID, PLA_ID, PPP_Chave, PPP_AtivacaoCentavos,
                PPP_RecargaCentavos, PPP_VagaCentavos, PPP_QuantidadeVagas, PPP_Discriminacao) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $cobrancaId, $clienteId, $planoId, $chave, $composicao['ativacao_centavos'],
            $composicao['recarga_centavos'], $composicao['vaga_centavos'], $composicao['quantidade_vagas'], $composicao['discriminacao']
        ]);
    }

    public function contarVagas(int $clienteId): int
    {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM pre_pago_vagas WHERE CLI_ID = ? AND PPV_ReembolsadoEm IS NULL AND PPV_DevolucaoAprovadaEm IS NULL');
        $stmt->execute([$clienteId]);

        return (int) $stmt->fetchColumn();
    }

    public function registrarOcupacao(int $clienteId, int $indice): void
    {
        $stmt = $this->db->prepare('SELECT PPV_ID FROM pre_pago_vagas WHERE CLI_ID = ? AND PPV_ReembolsadoEm IS NULL AND PPV_DevolucaoAprovadaEm IS NULL
            ORDER BY PPV_ID LIMIT 1 OFFSET ? FOR UPDATE');
        $stmt->bindValue(1, $clienteId, PDO::PARAM_INT);
        $stmt->bindValue(2, $indice, PDO::PARAM_INT);
        $stmt->execute();
        $vagaId = $stmt->fetchColumn();
        if (!$vagaId) {
            throw new \LogicException('Vaga adicional de usuário indisponível.');
        }

        $stmt = $this->db->prepare('UPDATE pre_pago_vagas SET PPV_PrimeiraOcupacaoEm = COALESCE(PPV_PrimeiraOcupacaoEm, NOW()) WHERE PPV_ID = ?');
        $stmt->execute([$vagaId]);
    }

    public function concederVagas(int $cobrancaId, int $clienteId, string $pagoEm, int $quantidade): void
    {
        $stmt = $this->db->prepare('INSERT INTO pre_pago_vagas (COB_ID, CLI_ID, PPV_PagoEm, PPV_Ordem) VALUES (?, ?, ?, ?)');
        for ($ordem = 1; $ordem <= $quantidade; $ordem++) {
            $stmt->execute([$cobrancaId, $clienteId, $pagoEm, $ordem]);
        }
    }
}
