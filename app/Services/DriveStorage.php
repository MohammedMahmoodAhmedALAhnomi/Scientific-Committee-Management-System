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
                throw new \RuntimeException('تعذر تجديد رمز الوصول.');
            }
            if (isset($data['scope']) && !in_array(self::SCOPE,preg_split('/\s+/',trim((string)$data['scope'])),true)) {
                throw new \RuntimeException('صلاحية التخزين غير متاحة.');
            }
            $this->token = $data['access_token'];
            $this->tokenUntil = time() + max(0,(int)($data['expires_in'] ?? 3600)-60);
        }
        return ['Authorization: Bearer '.$this->token];
    }

    /** Reuse exactly the folder created by the successful write diagnostic. */
    public function folderId(): string
    {
        if ($this->folderId !== null) return $this->folderId;
        $q = "trashed = false and 'root' in parents and mimeType = 'application/vnd.google-apps.folder' and appProperties has { key='committeeStorage' and value='main-v1' }";
        $page = ''; $ids = [];
        do {
            $params = ['q'=>$q,'fields'=>'nextPageToken,incompleteSearch,files(id)','pageSize'=>100,'spaces'=>'drive'];
            if ($page !== '') $params['pageToken'] = $page;
            $data = $this->decode($this->request(self::FILES.'?'.http_build_query($params),'GET',$this->auth()));
            if (!empty($data['incompleteSearch'])) throw new \RuntimeException('البحث عن مجلد النظام غير مكتمل.');
            foreach ($data['files'] ?? [] as $f) $ids[] = self::validId($f['id'] ?? null);
            if (count($ids)>1) throw new \RuntimeException('توجد مجلدات تخزين مكررة.');
            $page = (string)($data['nextPageToken'] ?? '');
        } while ($page !== '');
        if (count($ids)!==1) throw new \RuntimeException('مجلد النظام غير موجود. شغّل اختبار التخزين.');
        return $this->folderId = $ids[0];
    }

    /** Upload in bounded chunks; return a database locator, not a public URL. */
    public function upload(string $localPath, string $name): string
    {
        if (!is_file($localPath) || !is_readable($localPath)) throw new \RuntimeException('ملف الرفع غير متاح.');
        $size = filesize($localPath);
        if ($size === false || $size < 1 || $size > 500*1024*1024) throw new \RuntimeException('حجم الملف غير مسموح.');
        $name = preg_replace('/[\x00-\x1f\x7f]/','',basename(str_replace('\\','/',$name)));
        if (!$name || strlen($name)>255) throw new \RuntimeException('اسم الملف غير صالح.');
        $metadata = json_encode(['name'=>$name,'parents'=>[$this->folderId()],
            'mimeType'=>'application/octet-stream','appProperties'=>['committeeFile'=>'v1']],JSON_THROW_ON_ERROR);
        [$status,$h] = $this->request(self::UPLOAD.'?uploadType=resumable&fields=id,size,md5Checksum','POST',array_merge($this->auth(),[
            'Content-Type: application/json; charset=UTF-8','X-Upload-Content-Type: application/octet-stream','X-Upload-Content-Length: '.$size]),$metadata);
        $session = $h['location'] ?? '';
        $parts = parse_url($session);
        if ($status!==200 || !$parts || ($parts['scheme'] ?? '')!=='https' || ($parts['host'] ?? '')!=='www.googleapis.com' || ($parts['path'] ?? '')!=='/upload/drive/v3/files') {
            throw new \RuntimeException('تعذر بدء جلسة رفع الملف.');
        }
        $handle = fopen($localPath,'rb');
        if (!$handle) throw new \RuntimeException('تعذر قراءة الملف.');
        $offset = 0;
        try {
            while ($offset < $size) {
                if (fseek($handle,$offset)!==0) throw new \RuntimeException('تعذر قراءة جزء الملف.');
                $length = min(self::CHUNK,$size-$offset);
                $chunk = stream_get_contents($handle,$length);
                if ($chunk === false || strlen($chunk)!==$length) throw new \RuntimeException('قراءة الملف غير مكتملة.');
                $response = $this->request($session,'PUT',array_merge($this->auth(),[
                    'Content-Type: application/octet-stream','Content-Range: bytes '.$offset.'-'.($offset+$length-1).'/'.$size]),$chunk);
                [$code,$headers] = $response;
                if ($code===200 || $code===201) {
                    $data = $this->decode($response,[200,201]);
                    $id = self::validId($data['id'] ?? null);
                    $md5 = md5_file($localPath);
                    if ((string)($data['size'] ?? '') !== (string)$size || !is_string($md5) || !hash_equals($md5,(string)($data['md5Checksum'] ?? ''))) {
                        try { $this->trash('drive:'.$id); } catch (\Throwable $ignored) {}
                        throw new \RuntimeException('لم يتطابق الملف المحفوظ مع الملف المرفوع.');
                    }
                    return 'drive:'.$id;
                }
                if ($code!==308 || !preg_match('/^bytes=0-(\d+)$/D',$headers['range'] ?? '',$m)) throw new \RuntimeException('توقف رفع الملف (HTTP '.$code.').');
                $next = (int)$m[1]+1;
                if ($next <= $offset || $next > $offset+$length || $next >= $size) throw new \RuntimeException('تعذر متابعة رفع الملف.');
                $offset = $next;
            }
        } finally { fclose($handle); }
        throw new \RuntimeException('لم يؤكد Google اكتمال الرفع.');
    }

    /** Reject objects outside the private application folder. */
    private function ownedFile(string $path): array
    {
        $id = self::pathId($path);
        $data = $this->decode($this->request(self::FILES.'/'.rawurlencode($id).'?'.http_build_query([
            'fields'=>'id,parents,trashed,appProperties,size,md5Checksum']), 'GET',$this->auth()));
        if (($data['id'] ?? '')!==$id || ($data['trashed'] ?? true) ||
            ($data['appProperties']['committeeFile'] ?? '')!=='v1' || !in_array($this->folderId(),$data['parents'] ?? [],true)) {
            throw new \RuntimeException('الملف غير متاح في مجلد النظام.');
        }
        return $data;
    }

    /** Return a readable stream and length. The caller must close the stream. */
    public function openDownload(string $path): array
    {
        $meta = $this->ownedFile($path);
        [$code,$headers,$stream] = $this->openRequest(self::FILES.'/'.rawurlencode(self::pathId($path)).'?alt=media','GET',$this->auth());
        if ($code!==200 || !isset($meta['size']) || !ctype_digit((string)$meta['size']) ||
            (isset($headers['content-length']) && $headers['content-length']!==(string)$meta['size'])) {
            fclose($stream); throw new \RuntimeException('تعذر تنزيل الملف (HTTP '.$code.').');
        }
        return ['stream'=>$stream,'size'=>(int)$meta['size']];
    }

    /** Soft-delete only an object previously uploaded by this service. */
    public function trash(string $path): void
    {
        $this->ownedFile($path);
        $data = $this->decode($this->request(self::FILES.'/'.rawurlencode(self::pathId($path)).'?fields=id,trashed','PATCH',array_merge($this->auth(),['Content-Type: application/json']),'{"trashed":true}'));
        if (($data['trashed'] ?? false)!==true) throw new \RuntimeException('لم يؤكد Google نقل الملف إلى المهملات.');
    }
}
