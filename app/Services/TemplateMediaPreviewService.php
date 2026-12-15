<?php

namespace Services;

use Exception;

class TemplateMediaPreviewService
{
    private $limites = [
        'IMAGE' => 5 * 1024 * 1024,
        'VIDEO' => 16 * 1024 * 1024,
        'DOCUMENT' => 10 * 1024 * 1024,
    ];

    private $extensoes = [
        'IMAGE' => ['jpg', 'jpeg', 'png', 'webp'],
        'VIDEO' => ['mp4', '3gp', '3gpp'],
        'DOCUMENT' => ['pdf'],
    ];

    private $mimes = [
        'IMAGE' => ['image/jpeg', 'image/png', 'image/webp'],
        'VIDEO' => ['video/mp4', 'video/3gpp'],
        'DOCUMENT' => ['application/pdf'],
    ];

    public function salvarCopiaPreview(array $arquivo, $tipo)
    {
        $info = $this->validarArquivo($arquivo, $tipo);
        $dir = dirname(__DIR__, 2) . '/public/uploads/templates';

        if(!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)){
            throw new Exception('Não foi possível criar a pasta de mídia dos templates.');
        }
        if(!is_writable($dir)){
            throw new Exception('A pasta de mídia dos templates não permite gravação.');
        }

        $this->garantirHtaccess($dir);

        $nomeFisico = date('YmdHis') . '_' . bin2hex(random_bytes(16)) . '.' . $info['extensao'];
        $destino = $dir . '/' . $nomeFisico;

        if(!copy($arquivo['tmp_name'], $destino)){
            throw new Exception('Não foi possível salvar a mídia de preview do template.');
        }

        @chmod($destino, 0644);
        if(!is_file($destino) || filesize($destino) !== $info['tamanho']){
            @unlink($destino);
            throw new Exception('A cópia da mídia do template não foi gravada integralmente.');
        }

        return [
            'url' => BASE_URL . '/uploads/templates/' . $nomeFisico,
            'path' => $destino,
            'nome_original' => $info['nome_original'],
            'mime' => $info['mime'],
            'tamanho' => $info['tamanho'],
            'tipo' => $info['tipo']
        ];
    }


    public function copiaLocalValida($url, $tipo)
    {
        $base = parse_url(rtrim(BASE_URL, '/'));
        $partes = parse_url((string) $url);
        if(!$base || !$partes || empty($base['host']) || empty($partes['host']) ||
            isset($partes['user']) || isset($partes['pass']) ||
            isset($partes['query']) || isset($partes['fragment'])){
            return false;
        }
        $hostBase = strtolower($base['host']);
        $host = strtolower($partes['host']);
        $hosts = [$hostBase];
        if(in_array($hostBase, ['disparador.net', 'www.disparador.net'], true)){
            $hosts = ['disparador.net', 'www.disparador.net'];
        }
        if(!in_array($host, $hosts, true) ||
            strtolower($partes['scheme'] ?? '') !== strtolower($base['scheme'] ?? '') ||
            ($partes['port'] ?? null) !== ($base['port'] ?? null)){
            return false;
        }
        $prefixo = rtrim($base['path'] ?? '', '/') . '/uploads/templates/';
        $urlPath = $partes['path'] ?? '';
        if(strpos($urlPath, $prefixo) !== 0){
            return false;
        }
        $nome = substr($urlPath, strlen($prefixo));
        if(!preg_match('/^[A-Za-z0-9_-]+\.[A-Za-z0-9]+$/D', $nome)){
            return false;
        }
        $path = dirname(__DIR__, 2) . '/public/uploads/templates/' . $nome;
        return is_file($path) && is_readable($path) && filesize($path) > 0;
    }

    public function recuperarCopiaRemota($url, $tipo)
    {
        $tipo = strtoupper((string) $tipo);
        $partes = parse_url((string) $url);
        if(!isset($this->limites[$tipo]) || !$partes ||
            strtolower($partes['scheme'] ?? '') !== 'https' ||
            !preg_match('/^scontent(?:[.-][a-z0-9-]+)*\.whatsapp\.net$/D', strtolower($partes['host'] ?? '')) ||
            isset($partes['user']) || isset($partes['pass']) ||
            (isset($partes['port']) && $partes['port'] !== 443)){
            throw new Exception('Origem de mídia remota não permitida.');
        }
        $tmp = tempnam(sys_get_temp_dir(), 'tpl_media_');
        if($tmp === false){
            throw new Exception('Falha ao criar arquivo temporário.');
        }
        $fp = null;
        $curl = null;
        try{
            $fp = fopen($tmp, 'wb');
            if(!$fp){
                throw new Exception('Falha ao abrir arquivo temporário.');
            }
            $limite = $this->limites[$tipo];
            $bytes = 0;
            $curl = curl_init($url);
            curl_setopt_array($curl, [
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_WRITEFUNCTION => static function($ch, $chunk) use ($fp, $limite, &$bytes){
                    $bytes += strlen($chunk);
                    if($bytes > $limite){
                        return 0;
                    }
                    return fwrite($fp, $chunk);
                }
            ]);
            $ok = curl_exec($curl);
            $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
            fclose($fp);
            $fp = null;
            if(!$ok || $status !== 200 || $bytes <= 0){
                throw new Exception('Download de mídia falhou (HTTP ' . $status . ').');
            }
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($tmp);
            $extensoes = [
                'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp',
                'video/mp4' => 'mp4', 'video/3gpp' => '3gp', 'application/pdf' => 'pdf'
            ];
            if(!isset($extensoes[$mime]) || !in_array($mime, $this->mimes[$tipo], true)){
                throw new Exception('Formato de mídia remota inválido.');
            }
            return $this->salvarCopiaPreview([
                'tmp_name' => $tmp,
                'name' => 'media.' . $extensoes[$mime],
                'size' => filesize($tmp),
                'error' => UPLOAD_ERR_OK
            ], $tipo);
        }finally{
            if(is_resource($fp)) fclose($fp);
            if($curl !== null) curl_close($curl);
            @unlink($tmp);
        }
    }

    public function removerCopia($preview)
    {
        if(!is_array($preview) || empty($preview['path'])){
            return;
        }

        $base = realpath(dirname(__DIR__, 2) . '/public/uploads/templates');
        $arquivo = realpath($preview['path']);

        if($base && $arquivo && strpos($arquivo, $base) === 0 && is_file($arquivo)){
            @unlink($arquivo);
        }
    }

    private function validarArquivo(array $arquivo, $tipo)
    {
        $tipo = strtoupper((string) $tipo);

        if(!isset($this->limites[$tipo])){
            throw new Exception('Tipo de mídia inválido para preview.');
        }

        if(empty($arquivo) || ($arquivo['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE){
            throw new Exception('Selecione um arquivo de mídia.');
        }

        if(($arquivo['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK){
            throw new Exception('Falha ao receber o arquivo de mídia.');
        }

        $nomeOriginal = $this->nomeSeguro($arquivo['name'] ?? 'arquivo');
        $ext = strtolower(pathinfo($nomeOriginal, PATHINFO_EXTENSION));

        if(!in_array($ext, $this->extensoes[$tipo], true)){
            throw new Exception('Formato de arquivo não permitido para preview.');
        }

        $tamanho = (int) ($arquivo['size'] ?? 0);
        if($tamanho <= 0 || $tamanho > $this->limites[$tipo]){
            throw new Exception('Arquivo maior que o limite permitido para preview.');
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = (string) $finfo->file($arquivo['tmp_name']);

        if(!in_array($mime, $this->mimes[$tipo], true)){
            throw new Exception('MIME type inválido para preview.');
        }

        if($tipo === 'VIDEO'){
            MetaVideoCodecValidator::validar($arquivo['tmp_name']);
        }

        return [
            'tipo' => $tipo,
            'nome_original' => $nomeOriginal,
            'extensao' => $ext,
            'mime' => $mime,
            'tamanho' => $tamanho
        ];
    }

    private function nomeSeguro($nome)
    {
        $nome = basename((string) $nome);
        $nome = preg_replace('/[^A-Za-z0-9._-]+/', '_', $nome);
        return trim($nome, '._') ?: 'arquivo';
    }

    private function garantirHtaccess($dir)
    {
        $arquivo = rtrim($dir, '/') . '/.htaccess';

        if(is_file($arquivo)){
            return;
        }

        file_put_contents($arquivo, "Options -Indexes\nRemoveHandler .php .phtml .php3 .php4 .php5 .php7 .phar\n<FilesMatch \"\\.(php|phtml|php3|php4|php5|php7|phar)$\">\n    Require all denied\n</FilesMatch>\n");
    }
}
