<?php
namespace App\Controllers;

/** Isolated administrator-only write diagnostic. No application database changes. */
final class DriveWriteTestController
{
    private const BASE = 'https://www.googleapis.com/drive/v3/files';
    private const FOLDER = 'Scientific Committee Storage';
    private string $token = '';

    private function admin(): bool
    {
        if (empty($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'admin') {
            http_response_code(403); echo 'Forbidden'; return false;
        }
        return true;
    }

    private function request(string $url, string $method, string $type = '', ?string $body = null, bool $auth = true): string
    {
        $headers = [];
        if ($auth) $headers[] = 'Authorization: Bearer ' . $this->token;
        if ($type !== '') $headers[] = 'Content-Type: ' . $type;
        if ($body !== null) $headers[] = 'Content-Length: ' . strlen($body);
        $options = ['method'=>$method, 'header'=>implode("\r\n", $headers), 'timeout'=>15,
            'ignore_errors'=>true, 'follow_location'=>0, 'protocol_version'=>1.1];
        if ($body !== null) $options['content'] = $body;
        $context = stream_context_create(['http'=>$options,'ssl'=>['verify_peer'=>true,'verify_peer_name'=>true,'allow_self_signed'=>false]]);
        $http_response_header = [];
        $raw = @file_get_contents($url, false, $context);
        $status = 0;
        foreach ($http_response_header as $line) if (preg_match('/^HTTP\/\S+\s+(\d{3})\b/', $line, $m)) $status = (int)$m[1];
        if ($raw === false || $status < 200 || $status >= 300) throw new \RuntimeException('فشل طلب Google (HTTP '.$status.').');
        return $raw;
    }

    private function json(string $raw): array
    {
        $data = json_decode($raw, true);
        if (!is_array($data)) throw new \RuntimeException('استجابة Google غير متوقعة.');
        return $data;
    }

    private function id(array $data): string
    {
        $id = $data['id'] ?? '';
        if (!is_string($id) || !preg_match('/^[A-Za-z0-9_-]+$/D', $id)) throw new \RuntimeException('لم يرجع Google معرفا صالحا.');
        return $id;
    }

    private function refresh(): void
    {
        $params = ['grant_type'=>'refresh_token'];
        foreach (['client_id'=>'GOOGLE_DRIVE_CLIENT_ID','client_secret'=>'GOOGLE_DRIVE_CLIENT_SECRET','refresh_token'=>'GOOGLE_DRIVE_REFRESH_TOKEN'] as $key=>$env) {
            $v = getenv($env);
            if ($v === false || trim($v) === '') throw new \RuntimeException('متغير غير موجود: '.$env);
            $params[$key] = trim($v);
        }
        $data = $this->json($this->request('https://oauth2.googleapis.com/token','POST','application/x-www-form-urlencoded',http_build_query($params),false));
        if (empty($data['access_token']) || !is_string($data['access_token']) || preg_match('/[\r\n]/', $data['access_token'])) throw new \RuntimeException('تعذر الحصول على رمز الوصول.');
        if (isset($data['scope']) && !in_array('https://www.googleapis.com/auth/drive.file', preg_split('/\s+/', trim((string)$data['scope'])), true)) throw new \RuntimeException('صلاحية drive.file غير موجودة.');
        $this->token = $data['access_token'];
    }

    private function folder(): string
    {
        $q = "trashed = false and 'root' in parents and mimeType = 'application/vnd.google-apps.folder' and appProperties has { key='committeeStorage' and value='main-v1' }";
        $matches = []; $page = '';
        do {
            $params = ['q'=>$q,'fields'=>'nextPageToken,incompleteSearch,files(id,name)','pageSize'=>100,'spaces'=>'drive'];
            if ($page !== '') $params['pageToken'] = $page;
            $data = $this->json($this->request(self::BASE.'?'.http_build_query($params),'GET'));
            if (!empty($data['incompleteSearch'])) throw new \RuntimeException('البحث عن مجلد النظام غير مكتمل.');
            foreach ($data['files'] ?? [] as $file) $matches[] = $this->id($file);
            $page = $data['nextPageToken'] ?? '';
            if (count($matches) > 1) throw new \RuntimeException('يوجد أكثر من مجلد للنظام؛ يلزم مراجعته قبل المتابعة.');
        } while ($page !== '');
        if ($matches) return $matches[0];
        return $this->id($this->json($this->request(self::BASE.'?fields=id','POST','application/json',json_encode([
            'name'=>self::FOLDER,'mimeType'=>'application/vnd.google-apps.folder','parents'=>['root'],'appProperties'=>['committeeStorage'=>'main-v1']
        ], JSON_THROW_ON_ERROR))));
    }

    private function trash(string $id): void
    {
        $data = $this->json($this->request(self::BASE.'/'.rawurlencode($id).'?fields=id,trashed','PATCH','application/json','{"trashed":true}'));
        if (($data['trashed'] ?? false) !== true) throw new \RuntimeException('لم يؤكد Google نقل ملف الاختبار إلى المهملات.');
    }

    private function page(array $results = [], string $error = '', string $folder = ''): void
    {
        header('Content-Type: text/html; charset=UTF-8');
        header('Cache-Control: no-store, private');
        header('Referrer-Policy: no-referrer');
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
        $e = static fn($s) => htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        if (empty($_SESSION['drive_write_csrf'])) $_SESSION['drive_write_csrf'] = bin2hex(random_bytes(32));
        echo '<!doctype html><html lang="ar" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>اختبار التخزين الفعلي</title><style>body{font:17px/1.8 Tahoma,Arial,sans-serif;background:#f1f5f9;color:#172b49}main{max-width:700px;margin:40px auto;padding:24px;background:white;border-radius:14px}button{padding:12px 20px;background:#245c9e;color:white;border:0;border-radius:8px;font:inherit;cursor:pointer}.ok{color:#17643a}.err{color:#a82d24}code{overflow-wrap:anywhere}</style><main><h1>اختبار التخزين الفعلي في Google Drive</h1><p>ينشئ أو يعيد استخدام مجلد النظام، ويرفع ملفا نصيا تجريبيا خاصا، ويتحقق من محتواه ثم ينقله إلى المهملات. لا يغير قاعدة البيانات أو ملفات المحاضرات الحالية.</p>';
        foreach ($results as $result) echo '<p class="ok">✓ '.$e($result).'</p>';
        if ($folder !== '') echo '<p>معرف مجلد النظام: <code dir="ltr">'.$e($folder).'</code></p><p><a href="https://drive.google.com/drive/folders/'.$e($folder).'">فتح المجلد في Google Drive</a></p>';
        if ($error !== '') echo '<p class="err">'.$e($error).'</p>';
        if ($error === '' && count($results) === 5) echo '<h2 class="ok">نجحت جميع اختبارات التخزين</h2>';
        echo '<form method="post" action="/admin/drive/write-test/run"><input type="hidden" name="csrf" value="'.$e($_SESSION['drive_write_csrf']).'"><button type="submit">تشغيل اختبار التخزين</button></form><p><a href="/admin/dashboard">العودة إلى لوحة التحكم</a></p></main></html>';
    }

    public function index(): void
    {
        if (!$this->admin()) return;
        $this->page();
    }

    public function run(): void
    {
        if (!$this->admin()) return;
        $csrf = $_POST['csrf'] ?? '';
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !is_string($csrf) || empty($_SESSION['drive_write_csrf']) || !hash_equals($_SESSION['drive_write_csrf'], $csrf)) {
            http_response_code(403); echo 'Invalid request'; return;
        }
        unset($_SESSION['drive_write_csrf']);
        $results = []; $error = ''; $folder = ''; $fileId = '';
        try {
            $this->refresh(); $results[] = 'تجديد رمز الوصول.';
            $folder = $this->folder(); $results[] = 'إنشاء مجلد النظام أو العثور عليه.';
            $nonce = bin2hex(random_bytes(16));
            $name = 'committee-storage-test-'.$nonce.'.txt';
            $content = 'Scientific Committee storage diagnostic: '.$nonce;
            $boundary = 'committee_'.$nonce;
            $metadata = json_encode(['name'=>$name,'parents'=>[$folder],'mimeType'=>'text/plain','appProperties'=>['committeeDiagnostic'=>$nonce]], JSON_THROW_ON_ERROR);
            $body = "--$boundary\r\nContent-Type: application/json; charset=UTF-8\r\n\r\n$metadata\r\n--$boundary\r\nContent-Type: text/plain\r\n\r\n$content\r\n--$boundary--\r\n";
            $fileId = $this->id($this->json($this->request('https://www.googleapis.com/upload/drive/v3/files?uploadType=multipart&fields=id','POST','multipart/related; boundary='.$boundary,$body)));
            $results[] = 'رفع ملف تجريبي خاص.';
            $download = $this->request(self::BASE.'/'.rawurlencode($fileId).'?alt=media','GET');
            if (!hash_equals(hash('sha256',$content),hash('sha256',$download))) throw new \RuntimeException('محتوى الملف المسترجع لا يطابق المحتوى المرفوع.');
            $results[] = 'استرجاع الملف والتحقق من تطابق المحتوى.';
        } catch (\RuntimeException $e) { $error = $e->getMessage(); }
        catch (\Throwable $e) { $error = 'خطأ غير متوقع أثناء الاختبار.'; }
        finally {
            if ($fileId !== '') {
                try { $this->trash($fileId); $results[] = 'نقل ملف الاختبار فقط إلى المهملات.'; }
                catch (\Throwable $e) { $error .= ' تعذر تنظيف الملف التجريبي؛ راجع المجلد قبل إعادة المحاولة.'; }
            }
        }
        $this->page($results, $error, $folder);
    }
}
