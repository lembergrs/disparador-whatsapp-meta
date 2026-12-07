<?php

namespace Services;

use Models\NotificacaoOnboarding;

class NotificacaoOnboardingProcessor
{
    private $candidatos;
    private $notificacoes;
    public function __construct($candidatos = null, $notificacoes = null){ $this->candidatos = $candidatos ?: new NotificacaoOnboarding(); $this->notificacoes = $notificacoes ?: new NotificacaoService(); }

    public function executar($limite = 100)
    {
        $resumo = ['avaliados'=>0, 'enviados'=>0, 'ignorados'=>0, 'falhas'=>0]; $ultimoId = 0;
        do{
            $lote = $this->candidatos->listarPendentesConexao($ultimoId, $limite);
            foreach($lote as $cliente){
                $ultimoId = max($ultimoId, (int)$cliente['CLI_ID']); $resumo['avaliados']++;
                try{
                    if(!$this->candidatos->continuaSemConexao((int)$cliente['CLI_ID'])){ $resumo['ignorados']++; continue; }
                    $resultado = $this->notificacoes->disparar(EventoNotificacao::CADASTRO_PENDENTE_CONEXAO, $cliente);
                    $whatsapp = $resultado['resultados'][CanalNotificacao::WHATSAPP] ?? null;
                    if(!$whatsapp){ $resumo['ignorados']++; }
                    elseif(!empty($whatsapp['sucesso'])){ $resumo['enviados']++; }
                    else{ $resumo['falhas']++; }
                }catch(\Throwable $e){ $resumo['falhas']++; }
            }
        }while(count($lote) === (int)$limite);
        return $resumo;
    }

    public function executarAvisoTrialTresDias(int $limite = 100): array
    {
        $evento = EventoNotificacao::TRIAL_3_DIAS;
        $canal = CanalNotificacao::WHATSAPP;
        $resumo = ['avaliados'=>0, 'enviados'=>0, 'ignorados'=>0, 'falhas'=>0];
        if (!in_array($canal, $this->notificacoes->canaisAtivos($evento), true)) {
            return $resumo;
        }

        $limite = max(1, min(500, $limite));
        $ultimoId = 0;
        do {
            $lote = $this->candidatos->listarTrialTresDias($ultimoId, $limite);
            foreach ($lote as $cliente) {
                $ultimoId = (int) $cliente['CLI_ID'];
                $resumo['avaliados']++;
                try {
                    $atual = $this->candidatos->listarTrialTresDias(0, 1, $ultimoId)[0] ?? null;
                    if (!$atual) {
                        $resumo['ignorados']++;
                        continue;
                    }
                    $resultado = $this->notificacoes->dispararCanal($evento, $canal, $atual);
                    $whatsapp = $resultado['resultados'][$canal] ?? [];
                    if (!empty($whatsapp['sucesso']) && empty($whatsapp['error_code'])) {
                        $resumo['enviados']++;
                    } elseif (!$whatsapp || ($whatsapp['error_code'] ?? '') === 'envio_ja_reservado') {
                        $resumo['ignorados']++;
                    } else {
                        $resumo['falhas']++;
                    }
                } catch (\Throwable $e) {
                    $resumo['falhas']++;
                }
            }
        } while (count($lote) === $limite);

        return $resumo;
    }
}
