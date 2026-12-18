<?php
// Exercita as consultas reais com um banco isolado, sem Meta nem rede.
require_once __DIR__.'/../app/Models/ParceiroApi.php';
require_once __DIR__.'/../app/Models/ParceiroWebhookEvento.php';
require_once __DIR__.'/../app/Services/PartnerApiAuditService.php';

use Models\ParceiroApi;
use Models\ParceiroWebhookEvento;
use Services\PartnerApiAuditService;

function securityAssert($condition,string $message): void {
    if(!$condition) throw new RuntimeException($message);
}
$db=new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$db->sqliteCreateFunction('NOW',static function(){return '2026-12-18 12:00:00';},0);
$db->exec("
CREATE TABLE clientes(CLI_ID INT PRIMARY KEY,CLI_TipoConta TEXT,CLI_Ativo TEXT);
CREATE TABLE parceiros_api(PAR_ID INT PRIMARY KEY,CLI_ID INT,PAR_Nome TEXT,PAR_Identificador TEXT,PAR_Ativo TEXT,PAR_StatusCadastro TEXT,PAR_StatusApi TEXT,PAR_WebhookAtivo TEXT,PAR_WebhookUrl TEXT,PAR_WebhookEventos TEXT,PAR_WebhookSecretSalt TEXT);
CREATE TABLE parceiro_api_keys(PAK_ID INT PRIMARY KEY,PAR_ID INT,PAK_Nome TEXT,PAK_Hash TEXT,PAK_Ativo TEXT,PAK_RevogadaEm TEXT,PAK_ExpiraEm TEXT,PAK_UltimoUsoEm TEXT);
CREATE TABLE parceiro_clientes(PAC_ID INT PRIMARY KEY,PAR_ID INT,CLI_ID INT,MTA_ID INT,PAC_IdentificadorExterno TEXT,PAC_Ativo TEXT,PAC_Status TEXT,PAC_FaturavelDesde TEXT,PAC_FaturavelAte TEXT);
CREATE TABLE meta_contas(MTA_ID INT PRIMARY KEY,CLI_ID INT,MTA_Nome TEXT,MTA_NumeroTelefone TEXT,MTA_Status TEXT,MTA_OnboardingType TEXT,MTA_Ativo TEXT);
CREATE TABLE parceiro_webhook_eventos(PWE_ID INT PRIMARY KEY,PWE_EventId TEXT,PAR_ID INT,CLI_ID INT,MTA_ID INT,PWE_Tipo TEXT,PWE_Status TEXT,PWE_ReservadaEm TEXT,PWE_ProximaTentativaEm TEXT,PWE_UltimoErro TEXT,PWE_DestinoHash TEXT);
INSERT INTO clientes VALUES(1,'cliente_partner','S'),(2,'cliente','S'),(3,'cliente_partner_vinculado','S'),(4,'cliente','S');
INSERT INTO parceiros_api VALUES(1,1,'Teste','teste','S','aprovado','homologacao','S','https://example.com/hook','[]','salt');
");
$db->prepare('UPDATE parceiros_api SET PAR_WebhookEventos=?')->execute([json_encode(['message.received'])]);
$token='token-ficticio-utilizado-apenas-no-teste';
$db->prepare("INSERT INTO parceiro_api_keys VALUES(1,1,'Teste',?,'S',NULL,NULL,NULL)")->execute([hash('sha256',$token)]);
$db->exec("
INSERT INTO meta_contas VALUES(20,2,'Comum','000','conectado',NULL,'S'),(30,3,'Vinculado','000','conectado',NULL,'S'),(40,4,'Outro','000','conectado',NULL,'S');
INSERT INTO parceiro_clientes VALUES(1,1,2,20,NULL,'S','ativo',NULL,NULL),(2,1,3,30,NULL,'S','ativo','2026-12-01 00:00:00',NULL);
");
$url='https://example.com/hook';
$event=['PWE_ID'=>1,'PWE_Tipo'=>'message.received','PWE_DestinoHash'=>hash('sha256',$url)];
$db->prepare("INSERT INTO parceiro_webhook_eventos VALUES(1,'evt',1,2,20,'message.received','processando',NULL,NULL,NULL,?)")->execute([$event['PWE_DestinoHash']]);
$api=new ParceiroApi($db);
$webhook=new ParceiroWebhookEvento($db);

securityAssert($api->autenticarPorToken($token)!==null,'Homologação deve permitir chave válida.');
securityAssert(count($api->listarCanaisAutorizados(1))===2,'Canais comum e vinculado vigentes autorizados.');
securityAssert($api->buscarCanalAutorizado(1,2,20)!==null,'Canal comum autorizado sem faturamento.');
securityAssert($api->buscarCanalAutorizado(1,4,40)===null,'Canal de outro cliente sem vínculo.');
securityAssert($api->buscarCanalAutorizado(1,2,30)===null,'Combinação de cliente/canal incorreta.');
securityAssert(count($webhook->parceirosDoCanal(2,20))===1,'Webhook autorizado.');
securityAssert($webhook->destinoAutorizado($event)!==null,'Evento autorizado.');

foreach(['bloqueada','suspensa'] as $status){
    $db->prepare('UPDATE parceiros_api SET PAR_StatusApi=?')->execute([$status]);
    securityAssert($api->autenticarPorToken($token)===null,'Estado '.$status.' impede REST.');
    securityAssert(!$api->listarCanaisAutorizados(1),'Estado '.$status.' impede mídia/listagem.');
    securityAssert(!$api->buscarCanalAutorizado(1,2,20),'Estado '.$status.' impede envio.');
    securityAssert(!$webhook->parceirosDoCanal(2,20),'Estado '.$status.' impede enfileirar.');
    securityAssert(!$webhook->destinoAutorizado($event),'Estado '.$status.' impede entrega.');
    securityAssert(count($api->listarCanaisAdmin(1))===2,'Admin pode inspecionar vínculos bloqueados.');
}
$db->exec("UPDATE parceiros_api SET PAR_StatusApi='ativa'");
securityAssert($api->autenticarPorToken($token)!==null,'API ativa aceita chave válida.');
foreach(['suspenso','cancelado'] as $status){
    $db->prepare('UPDATE parceiro_clientes SET PAC_Status=? WHERE PAC_ID=1')->execute([$status]);
    securityAssert(count($api->listarCanaisAutorizados(1))===1,'Vínculo cancelado ou suspenso não aparece.');
    securityAssert(!$webhook->parceirosDoCanal(2,20),'Vínculo cancelado ou suspenso não gera evento.');
    securityAssert(!$webhook->destinoAutorizado($event),'Vínculo cancelado ou suspenso não entrega.');
}
$db->exec("UPDATE parceiro_clientes SET PAC_Status='ativo' WHERE PAC_ID=1");
$db->exec("UPDATE parceiro_clientes SET PAC_FaturavelAte='2026-12-18 12:00:00' WHERE PAC_ID=2");
securityAssert($api->buscarCanalAutorizado(1,3,30)===null,'Vigência encerrada bloqueia envio.');
securityAssert(count($api->listarCanaisAutorizados(1))===1,'Vigência encerrada bloqueia mídia.');
securityAssert(!$webhook->parceirosDoCanal(3,30),'Vigência encerrada bloqueia webhook.');
$db->exec("UPDATE parceiro_clientes SET PAC_FaturavelAte=NULL,PAC_FaturavelDesde='2026-12-19 00:00:00' WHERE PAC_ID=2");
securityAssert(!$api->buscarCanalAutorizado(1,3,30),'Vigência futura não autoriza.');
$db->exec("UPDATE clientes SET CLI_Ativo='N' WHERE CLI_ID=1");
securityAssert(!$api->autenticarPorToken($token) && !$webhook->destinoAutorizado($event),'Titular inativo bloqueia REST e evento.');
$db->exec("UPDATE clientes SET CLI_Ativo='S' WHERE CLI_ID=1");
$db->exec("UPDATE meta_contas SET MTA_Ativo='N' WHERE MTA_ID=20");
securityAssert(!$webhook->destinoAutorizado($event),'Canal desativado impede entrega.');
$db->exec("UPDATE meta_contas SET MTA_Ativo='S' WHERE MTA_ID=20");
$db->exec("UPDATE parceiros_api SET PAR_WebhookUrl='https://example.org/hook'");
securityAssert(!$webhook->destinoAutorizado($event),'URL alterada invalida evento anterior.');
$db->prepare('UPDATE parceiros_api SET PAR_WebhookUrl=?,PAR_WebhookEventos=?')->execute([$url,'[]']);
securityAssert(!$webhook->destinoAutorizado($event),'Tipo de evento removido impede entrega.');
$db->prepare('UPDATE parceiros_api SET PAR_WebhookEventos=?')->execute([json_encode(['message.received'])]);
$legacy=$event;$legacy['PWE_DestinoHash']=null;
securityAssert(!$webhook->destinoAutorizado($legacy),'Evento anterior sem destino comprovado não é transmitido.');
securityAssert($webhook->destinoAutorizado($event)!==null,'Configuração autorizada continua válida.');
$db->exec("UPDATE parceiro_api_keys SET PAK_RevogadaEm='2026-12-18 12:00:00'");
securityAssert(!$api->autenticarPorToken($token),'Revogação continua efetiva.');
$webhook->marcarNaoAutorizado(1);
securityAssert($db->query('SELECT PWE_Status FROM parceiro_webhook_eventos')->fetchColumn()==='falha','Evento negado é preservado como falha.');
$dest=PartnerApiAuditService::identificarDestino('https://example.com/caminho-secreto?sig=ficticia');
securityAssert($dest['destino_origem']==='https://example.com','Auditoria não grava caminho ou query.');
securityAssert($dest['destino_sha256']===hash('sha256','https://example.com/caminho-secreto?sig=ficticia'),'Fingerprint identifica URL exata.');
echo "Partner security authorization tests passed\n";
