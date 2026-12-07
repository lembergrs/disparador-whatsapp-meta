<?php

namespace Services;

class WhatsAppInstitucionalService
{
    public const TEMPLATES = [
        EventoNotificacao::BOAS_VINDAS => ['nome'=>'boas_vindas_cadastro', 'parametros'=>['nome']],
        EventoNotificacao::CADASTRO_PENDENTE_CONEXAO => ['nome'=>'cadastro_pendente_conexao', 'parametros'=>['nome']],
        EventoNotificacao::META_CONECTADA => ['nome'=>'conexao_meta_concluida', 'parametros'=>['nome']],
    ];

    private $config;
    private $transport;

    public function __construct(?array $config = null, ?callable $transport = null)
    {
        $this->config = $config ?: [
            'phone_number_id'=>defined('WHATSAPP_INSTITUCIONAL_PHONE_NUMBER_ID') ? WHATSAPP_INSTITUCIONAL_PHONE_NUMBER_ID : '',
            'waba_id'=>defined('WHATSAPP_INSTITUCIONAL_WABA_ID') ? WHATSAPP_INSTITUCIONAL_WABA_ID : '',
            'access_token'=>defined('WHATSAPP_INSTITUCIONAL_ACCESS_TOKEN') ? WHATSAPP_INSTITUCIONAL_ACCESS_TOKEN : '',
            'api_version'=>defined('WHATSAPP_INSTITUCIONAL_API_VERSION') ? WHATSAPP_INSTITUCIONAL_API_VERSION : 'v23.0',
            'idioma'=>defined('WHATSAPP_INSTITUCIONAL_IDIOMA') ? WHATSAPP_INSTITUCIONAL_IDIOMA : 'pt_BR',
            'timeout'=>defined('WHATSAPP_INSTITUCIONAL_TIMEOUT') ? WHATSAPP_INSTITUCIONAL_TIMEOUT : 15,
        ];
        $this->transport = $transport;
    }

    public static function suporta($evento){ return isset(self::templates()[$evento]); }
    public static function template($evento){ return self::templates()[$evento]['nome'] ?? null; }

    public function preparar($evento, array $contexto)
    {
        if(!self::suporta($evento)) return $this->falha('template_nao_suportado', 'Evento sem template institucional.', false);
        $telefone = self::normalizarTelefone($contexto['telefone'] ?? '');
        if(!$telefone) return $this->falha('telefone_invalido', 'Telefone de contato inválido.', false);
        $valores = [];
        foreach(self::templates()[$evento]['parametros'] as $campo){
            $valor = trim((string) ($contexto[$campo] ?? ''));
            if($valor === '') return $this->falha('parametro_invalido', 'Parâmetro obrigatório ausente.', false);
            $valores[] = $valor;
        }
        return ['sucesso'=>true, 'telefone'=>$telefone, 'template'=>self::template($evento), 'parametros'=>$valores];
    }

    public function enviarPreparado(array $preparado)
    {
        foreach(['phone_number_id','access_token'] as $campo){
            if(trim((string) ($this->config[$campo] ?? '')) === '') return $this->falha('configuracao_ausente', 'Canal institucional indisponível por falta de configuração.', false);
        }
        $componentes = [];
        if(!empty($preparado['parametros'])){
            $params = [];
            foreach($preparado['parametros'] as $valor){ $params[] = ['type'=>'text', 'text'=>(string)$valor]; }
            $componentes[] = ['type'=>'body', 'parameters'=>$params];
        }
        $payload = ['messaging_product'=>'whatsapp', 'to'=>$preparado['telefone'], 'type'=>'template', 'template'=>[
            'name'=>$preparado['template'], 'language'=>['code'=>$this->config['idioma'] ?? 'pt_BR']
        ]];
        if($componentes) $payload['template']['components'] = $componentes;
        $url = 'https://graph.facebook.com/' . ltrim((string)($this->config['api_version'] ?? 'v23.0'), '/') . '/' . rawurlencode((string)$this->config['phone_number_id']) . '/messages';
        try{
            $resposta = $this->transport ? call_user_func($this->transport, $url, $payload, $this->config) : $this->curl($url, $payload);
        }catch(\Throwable $e){ return $this->falha('falha_rede', 'Falha temporária ao contatar a Meta.', true); }
        return $this->interpretar($resposta);
    }

    public function enviarEvento($evento, array $contexto)
    {
        $preparado = $this->preparar($evento, $contexto);
        return empty($preparado['sucesso']) ? $preparado : $this->enviarPreparado($preparado);
    }

    public static function normalizarTelefone($telefone)
    {
        $original = trim((string)$telefone); $digitos = preg_replace('/\D+/', '', $original);
        $internacionalExplicito = strpos($original, '+') === 0;
        if(!$internacionalExplicito && (strlen($digitos) === 10 || strlen($digitos) === 11)) $digitos = '55' . $digitos;
        if(strlen($digitos) < 10 || strlen($digitos) > 15) return null;
        return $digitos;
    }

    public static function mascararTelefone($telefone)
    {
        $digitos = preg_replace('/\D+/', '', (string)$telefone);
        return strlen($digitos) > 6 ? substr($digitos, 0, 2) . str_repeat('*', max(3, strlen($digitos)-6)) . substr($digitos, -4) : '***';
    }

    public static function eventosConfiguraveis(): array
    {
        return array_merge(array_keys(self::TEMPLATES + self::eventosFinanceiros()), [EventoNotificacao::TRIAL_3_DIAS]);
    }

    private static function eventosFinanceiros(): array
    {
        return [
            EventoNotificacao::COBRANCA_DISPONIVEL=>['COBRANCA_DISPONIVEL',['nome','plano','valor','vencimento','link']],
            EventoNotificacao::LEMBRETE_VENCIMENTO_D3=>['LEMBRETE_VENCIMENTO_D3',['nome','plano','valor','vencimento','link']],
            EventoNotificacao::COBRANCA_VENCIDA_D1=>['COBRANCA_VENCIDA_D1',['nome','plano','valor','vencimento','dias_atraso','link']],
            EventoNotificacao::LEMBRETE_VENCIDA_D3=>['LEMBRETE_VENCIDA_D3',['nome','plano','valor','vencimento','dias_atraso','link']],
            EventoNotificacao::AVISO_SUSPENSAO_D5=>['AVISO_SUSPENSAO_D5',['nome','plano','valor','vencimento','dias_atraso','link']],
            EventoNotificacao::SUSPENSAO_INADIMPLENCIA_D7=>['SUSPENSAO_INADIMPLENCIA_D7',['nome','plano','valor','vencimento','dias_atraso','link']],
            EventoNotificacao::PAGAMENTO_CONFIRMADO=>['PAGAMENTO_CONFIRMADO',['nome','plano','valor','contexto_pagamento']],
        ];
    }

    public static function parametrosEvento(string $evento): array
    {
        if ($evento === EventoNotificacao::TRIAL_3_DIAS) {
            return ['nome'];
        }
        return self::TEMPLATES[$evento]['parametros'] ?? self::eventosFinanceiros()[$evento][1] ?? [];
    }

    public function consultarTemplatesAprovados(string $evento): array
    {
        $waba = trim((string) ($this->config['waba_id'] ?? ''));
        $token = trim((string) ($this->config['access_token'] ?? ''));
        if ($waba === '' || $token === '') {
            throw new \RuntimeException('A conta institucional do WhatsApp precisa estar configurada.');
        }
        $versao = ltrim($this->config['api_version'] ?? 'v23.0', '/');
        $retorno = MetaService::listarTemplatesDaWaba('https://graph.facebook.com/' . $versao, $waba, $token);
        if (!isset($retorno['data'])) {
            throw new \RuntimeException('Não foi possível consultar os templates da conta institucional na Meta.');
        }

        $idioma = $this->config['idioma'] ?? 'pt_BR';
        $parametros = self::parametrosEvento($evento);
        $aprovados = [];
        foreach ($retorno['data'] as $template) {
            if (($template['status'] ?? '') === 'APPROVED' && ($template['language'] ?? '') === $idioma
                && self::templateCompativel($template['components'] ?? [], count($parametros))) {
                $aprovados[] = ['id' => (string) $template['id'], 'nome' => (string) $template['name']];
            }
        }
        return $aprovados;
    }

    public static function templateCompativel(array $componentes, int $totalParametros): bool
    {
        $corpo = null;
        foreach ($componentes as $componente) {
            $tipo = $componente['type'] ?? '';
            if ($tipo === 'BODY' && $corpo === null) {
                $corpo = (string) ($componente['text'] ?? '');
                continue;
            }
            if ($tipo === 'FOOTER') {
                continue;
            }
            // O disparo institucional envia parâmetros somente no corpo.
            if ($tipo === 'HEADER' && ($componente['format'] ?? '') === 'TEXT'
                && strpos((string) ($componente['text'] ?? ''), '{{') === false) {
                continue;
            }
            if ($tipo === 'BUTTONS') {
                foreach ($componente['buttons'] ?? [] as $botao) {
                    if (!in_array($botao['type'] ?? '', ['QUICK_REPLY', 'PHONE_NUMBER', 'URL'], true)
                        || strpos((string) ($botao['url'] ?? ''), '{{') !== false) {
                        return false;
                    }
                }
                continue;
            }
            return false;
        }
        if ($corpo === null || $corpo === '') {
            return false;
        }
        preg_match_all('/{{\s*([^{}]+?)\s*}}/', $corpo, $matches);
        $esperados = $totalParametros ? array_map('strval', range(1, $totalParametros)) : [];
        return array_values(array_unique($matches[1])) === $esperados;
    }

    private static function templates(): array
    {
        $templates = self::TEMPLATES;
        foreach(self::eventosFinanceiros() as $evento=>[$sufixo,$parametros]){

            $constante='WHATSAPP_TEMPLATE_FINANCEIRO_'.$sufixo;
            $nome=defined($constante)?trim((string)constant($constante)):'';
            if($nome!==''){$templates[$evento]=['nome'=>$nome,'parametros'=>$parametros];}
        }
        if (defined('DB_HOST')) {
            foreach (\Models\NotificacaoConfiguracao::vinculosWhatsApp() as $evento => $nome) {
                if ($nome === '') {
                    unset($templates[$evento]);
                } else {
                    $templates[$evento] = ['nome' => $nome, 'parametros' => self::parametrosEvento($evento)];
                }
            }
        }
        return $templates;
    }

    private function curl($url, array $payload)
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_POST=>true, CURLOPT_POSTFIELDS=>json_encode($payload), CURLOPT_HTTPHEADER=>['Content-Type: application/json', 'Authorization: Bearer ' . $this->config['access_token']], CURLOPT_CONNECTTIMEOUT=>5, CURLOPT_TIMEOUT=>(int)($this->config['timeout'] ?? 15)]);
        $body = curl_exec($ch); $errno = curl_errno($ch); $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        if($errno) throw new \RuntimeException('Falha de transporte.');
        return ['http_code'=>$http, 'body'=>$body];
    }

    private function interpretar(array $resposta)
    {
        $http = (int)($resposta['http_code'] ?? 0); $dados = json_decode((string)($resposta['body'] ?? ''), true);
        if($http >= 200 && $http < 300 && is_array($dados)) return ['sucesso'=>true, 'status'=>'enviada', 'message_id'=>$dados['messages'][0]['id'] ?? null];
        if(!is_array($dados)) return $this->falha('resposta_invalida', 'Resposta inválida da Meta.', $http === 0 || $http >= 500);
        $erro = is_array($dados['error'] ?? null) ? $dados['error'] : [];
        $codigo = preg_replace('/[^0-9A-Za-z_.-]/', '', (string)($erro['code'] ?? ('http_' . $http)));
        $subcodigo = preg_replace('/[^0-9]/', '', (string)($erro['error_subcode'] ?? ''));
        $codigoCompleto = 'meta_' . $codigo . ($subcodigo !== '' ? '_' . $subcodigo : '');
        // Não armazenar URLs, tokens, payloads ou detalhes potencialmente sensíveis da API.
        $descricao = trim((string)($erro['error_user_msg'] ?? $erro['message'] ?? ''));
        $descricao = preg_replace('~https?://\\S+~i', '[link removido]', $descricao);
        $descricao = preg_replace('/(access[_ -]?token|authorization|bearer|secret|password|senha)\\s*[:=]?\\s*[^\\s,;]+/i', '$1 [removido]', $descricao);
        $descricao = preg_replace('/[\\r\\n\\t]+/', ' ', $descricao);
        $descricao = mb_substr($descricao, 0, 175, 'UTF-8');
        $mensagem = 'A Meta recusou a notificação institucional.' . ($descricao !== '' ? ' ' . $descricao : '');
        return $this->falha($codigoCompleto, $mensagem, in_array($http, [429,500,502,503,504], true));
    }

    private function falha($codigo, $mensagem, $temporaria)
    {
        return ['sucesso'=>false, 'status'=>$temporaria ? 'erro_temporario' : 'erro_definitivo', 'error_code'=>$codigo, 'mensagem'=>$mensagem];
    }
}
