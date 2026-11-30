<?php

declare(strict_types=1);
namespace App\Services;

/** Private storage for committee files; callers must enforce application authorization. */
class DriveStorage
{
    private const FILES = 'https://www.googleapis.com/drive/v3/files';
    private const UPLOAD = 'https://www.googleapis.com/upload/drive/v3/files';
    private const SCOPE = 'https://www.googleapis.com/auth/drive.file';
    private const CHUNK = 2097152;
    private ?string $token = null;
    private int $tokenUntil = 0;
    private ?string $folderId = null;

    public static function isDrivePath(string $path): bool
    {
        return strncmp($path, 'drive:', 6) === 0;
    }

    private static function validId($id): string
    {
        if (!is_string($id) || !preg_match('/^[A-Za-z0-9_-]{1,200}$/D', $id)) {
            throw new \RuntimeException('معرف التخزين غير صالح.');
        }
        return $id;
    }

    private static function pathId(string $path): string
    {
        if (!self::isDrivePath($path)) throw new \RuntimeException('مسار تخزين غير صالح.');
        return self::validId(substr($path, 6));
    }

    /** Return HTTP status, normalized headers and an open response stream. */
    protected function openRequest(string $url, string $method, array $headers, ?string $body = null): array
    {
        $parts = parse_url($url);
        if (!$parts || ($parts['scheme'] ?? '') !== 'https' ||
            !in_array($parts['host'] ?? '', ['www.googleapis.com', 'oauth2.googleapis.com'], true) ||
            isset($parts['user']) || isset($parts['pass']) || isset($parts['port']) || isset($parts['fragment'])) {
            throw new \RuntimeException('عنوان Google غير صالح.');
        }
        if ($body !== null) $headers[] = 'Content-Length: '.strlen($body);
        $options = ['method'=>$method, 'header'=>implode("\r\n", $headers), 'timeout'=>40,
            'ignore_errors'=>true, 'follow_location'=>0, 'protocol_version'=>1.1];
        if ($body !== null) $options['content'] = $body;
        $context = stream_context_create(['http'=>$options,'ssl'=>[
            'verify_peer'=>true,'verify_peer_name'=>true,'allow_self_signed'=>false]]);
        $http_response_header = [];
        $stream = @fopen($url, 'rb', false, $context);
        if ($stream === false) throw new \RuntimeException('تعذر الاتصال بخدمة التخزين.');
        $status = 0; $parsed = [];
        foreach ($http_response_header as $line) {
            if (preg_match('/^HTTP\/\S+\s+(\d{3})\b/', $line, $m)) { $status = (int)$m[1]; $parsed = []; }
            elseif (strpos($line, ':') !== false) {
                [$k,$v] = explode(':',$line,2); $parsed[strtolower(trim($k))] = trim($v);
            }
        }
        return [$status,$parsed,$stream];
    }

    protected function request(string $url, string $method, array $headers = [], ?string $body = null): array
    {
        [$status,$h,$stream] = $this->openRequest($url,$method,$headers,$body);
        try {
            $raw = stream_get_contents($stream, 1048577);
            if ($raw === false || strlen($raw) > 1048576 || (stream_get_meta_data($stream)['timed_out'] ?? false)) {
                throw new \RuntimeException('استجابة غير مكتملة من Google.');
            }
            return [$status,$h,$raw];
        } finally { fclose($stream); }
    }

    private function decode(array $response, array $accepted = [200]): array
    {
        [$status,,$raw] = $response;
        if (!in_array($status,$accepted,true)) throw new \RuntimeException('فشل طلب التخزين (HTTP '.$status.').');
        $data = json_decode($raw,true);
        if (!is_array($data)) throw new \RuntimeException('استجابة Google غير صالحة.');
        return $data;
    }

    private function auth(): array
    {
        if ($this->token === null || time() >= $this->tokenUntil) {
            $params = ['grant_type'=>'refresh_token'];
            foreach (['client_id'=>'GOOGLE_DRIVE_CLIENT_ID','client_secret'=>'GOOGLE_DRIVE_CLIENT_SECRET','refresh_token'=>'GOOGLE_DRIVE_REFRESH_TOKEN'] as $k=>$env) {
                $v = getenv($env);
                if ($v === false || trim($v) === '') throw new \RuntimeException('إعداد التخزين غير مكتمل: '.$env);
                $params[$k] = trim($v);
            }
            $data = $this->decode($this->request('https://oauth2.googleapis.com/token','POST',[
                'Content-Type: application/x-www-form-urlencoded'],http_build_query($params)));
            if (!is_string($data['access_token'] ?? null) || !preg_match('/^[A-Za-z0-9._~+\/-]+=*$/D',$data['access_token'])) {
