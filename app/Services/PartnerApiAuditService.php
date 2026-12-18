<?php
namespace Services;

use Models\ParceiroApiAuditoria;

class PartnerApiAuditService
{
    private $model;
    public function __construct($model=null){$this->model=$model ?: new ParceiroApiAuditoria();}

    public function registrar(array $parceiro,$evento,$status,$codigo,$mensagem,$payload=null,$severidade='warning')
    {
        try{
            list($snapshot,$truncado)=$this->snapshot($payload);
            $this->model->registrar([
                'parceiro_id'=>(int)($parceiro['PAR_ID']??0),
                'api_key_id'=>(int)($parceiro['PAK_ID']??0),
                'severidade'=>in_array($severidade,['info','warning','security'],true)?$severidade:'warning',
                'evento'=>substr((string)$evento,0,80),
                'metodo'=>substr((string)($_SERVER['REQUEST_METHOD']??''),0,10),
                'endpoint'=>$this->endpoint(),
                'http_status'=>(int)$status,
                'ip'=>$this->ip(),
                'erro_codigo'=>substr((string)$codigo,0,100),
                'erro_mensagem'=>substr((string)$mensagem,0,500),
                'payload'=>$snapshot,
                'payload_truncado'=>$truncado
            ]);
        }catch(\Throwable $e){
            error_log('Partner API audit: falha ao registrar evento ('.get_class($e).').');
        }
    }

    // Não armazena caminho/query (podem conter credenciais).
    public static function identificarDestino(string $url): array
    {
        $p=parse_url($url);
        $origem=is_array($p) && isset($p['scheme'],$p['host'])
            ? strtolower($p['scheme']).'://'.strtolower($p['host']).(isset($p['port'])?':'.$p['port']:'')
            : null;
        return ['destino_origem'=>$origem,'destino_sha256'=>hash('sha256',$url)];
    }

    private function endpoint(): string
    {
        $rota=(string)($_GET['url']??'');
        if($rota!=='' && preg_match('~^[a-zA-Z0-9/_-]+$~D',$rota)) return substr($rota,0,160);
        return substr((string)(parse_url((string)($_SERVER['REQUEST_URI']??''),PHP_URL_PATH)??''),0,160);
    }

    private function snapshot($payload)
    {
        if($payload===null) return [null,false];
        if(is_string($payload)){
            $decoded=json_decode($payload,true);
            $payload=is_array($decoded)?$decoded:['raw'=>$payload];
        }
        $payload=$this->sanitizar($payload);
        $json=json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        if($json===false)$json='{"snapshot":"indisponivel"}';
        $max=8192;$truncado=strlen($json)>$max;
        if($truncado)$json=substr($json,0,$max).'…';
        return [$json,$truncado];
    }

    private function sanitizar($valor,$chave='')
    {
        $sensivel=preg_match('/authorization|token|secret|password|senha|api[_-]?key|access[_-]?token/i',(string)$chave);
        if($sensivel)return '[REDACTED]';
        if(is_array($valor)){
            $out=[];foreach($valor as $k=>$v)$out[$k]=$this->sanitizar($v,(string)$k);return $out;
        }
        if(is_object($valor))return '[OBJECT]';
        if(is_string($valor) && strlen($valor)>2048)return substr($valor,0,2048).'…';
        return $valor;
    }

    private function ip()
    {
        return substr((string)($_SERVER['REMOTE_ADDR']??''),0,45);
    }
}
