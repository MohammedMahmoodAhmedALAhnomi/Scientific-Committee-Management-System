<?php
namespace App\Controllers;

/** Admin-only, read-only Google Drive connection diagnostic. */
final class DriveStorageController
{
    private function request(string $url, string $method, array $headers, ?string $body = null): array
    {
        $options = ['method' => $method, 'header' => implode("\r\n", $headers),
            'timeout' => 20, 'ignore_errors' => true, 'follow_location' => 0,
            'protocol_version' => 1.1];
        if ($body !== null) $options['content'] = $body;
        $context = stream_context_create(['http' => $options, 'ssl' => [
            'verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false]]);
        $http_response_header = [];
        $response = @file_get_contents($url, false, $context);
        $status = 0;
        foreach ($http_response_header as $line) {
            if (preg_match('/^HTTP\/\S+\s+(\d{3})\b/', $line, $m)) $status = (int)$m[1];
        }
        $data = is_string($response) ? json_decode($response, true) : null;
        return [$status, is_array($data) ? $data : []];
    }

    public function test(): void
    {
        if (empty($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'admin') {
            http_response_code(403); echo 'Forbidden'; return;
        }
        header('Content-Type: text/html; charset=UTF-8');
        header('Cache-Control: no-store, private');
        header('Referrer-Policy: no-referrer');
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'; base-uri 'none'");
        $success = false; $message = ''; $details = [];
        try {
            $keys = ['GOOGLE_DRIVE_CLIENT_ID', 'GOOGLE_DRIVE_CLIENT_SECRET', 'GOOGLE_DRIVE_REFRESH_TOKEN'];
            $values = [];
            foreach ($keys as $key) {
                $value = getenv($key);
                if ($value === false || trim($value) === '') throw new \RuntimeException('متغير غير موجود: ' . $key);
                $values[] = trim($value);
            }
            if (!filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)) throw new \RuntimeException('PHP HTTPS streams غير متاحة على الخادم.');
            [$status, $token] = $this->request('https://oauth2.googleapis.com/token', 'POST', [
                'Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'], http_build_query([
                'client_id' => $values[0], 'client_secret' => $values[1], 'refresh_token' => $values[2], 'grant_type' => 'refresh_token']));
            if ($status !== 200 || empty($token['access_token']) || !is_string($token['access_token'])) {
                $known = ['invalid_grant','invalid_client','unauthorized_client','invalid_request','temporarily_unavailable'];
                $error = $token['error'] ?? '';
                throw new \RuntimeException('تعذر تجديد التفويض (HTTP ' . $status . ')' . (in_array($error, $known, true) ? ': ' . $error : ''));
            }
            if (isset($token['scope']) && is_string($token['scope']) && !in_array('https://www.googleapis.com/auth/drive.file', preg_split('/\s+/', trim($token['scope'])), true)) {
                throw new \RuntimeException('رمز التفويض لا يتضمن صلاحية drive.file المطلوبة.');
            }
            [$status, $about] = $this->request('https://www.googleapis.com/drive/v3/about?' . http_build_query(['fields' => 'user(emailAddress),storageQuota(limit,usage)']), 'GET', [
                'Authorization: Bearer ' . $token['access_token'], 'Accept: application/json']);
            if ($status !== 200) throw new \RuntimeException('تعذر الوصول إلى Google Drive (HTTP ' . $status . ').');
            $success = true;
            $message = 'نجح الاتصال بـ Google Drive وتجديد رمز الوصول.';
            $details['الحساب المفوض'] = $about['user']['emailAddress'] ?? 'لم يرجع Google عنوان البريد';
            $quota = $about['storageQuota'] ?? [];
            foreach (['limit' => 'إجمالي حصة التخزين', 'usage' => 'المساحة المستخدمة'] as $key => $label) {
                $details[$label] = isset($quota[$key]) && is_numeric($quota[$key]) ? number_format((float)$quota[$key] / 1073741824, 2) . ' GiB' : 'غير متاح من Google';
            }
            if (isset($quota['limit'], $quota['usage']) && is_numeric($quota['limit']) && is_numeric($quota['usage'])) {
                $details['المتبقي حسب Google'] = number_format(max(0, (float)$quota['limit'] - (float)$quota['usage']) / 1073741824, 2) . ' GiB';
            }
        } catch (\RuntimeException $e) { $message = $e->getMessage(); }
        catch (\Throwable $e) { $message = 'حدث خطأ غير متوقع في اختبار الاتصال.'; }
        $esc = static function ($s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); };
        echo '<!doctype html><html lang="ar" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>اختبار تخزين اللجنة العلمية</title><style>body{font:17px/1.8 Tahoma,Arial,sans-serif;background:#f1f5f9;color:#172b49;margin:0}main{max-width:680px;margin:40px auto;padding:28px;background:white;border:1px solid #dbe3ed;border-radius:14px}dt{font-weight:bold}dd{margin:0 0 12px;overflow-wrap:anywhere}.ok{color:#17643a}.err{color:#a82d24}a{color:#245c9e}</style><main><h1>اختبار اتصال Google Drive</h1><p class="'.($success?'ok':'err').'">'.$esc($message).'</p><dl>';
        foreach ($details as $label => $value) echo '<dt>'.$esc($label).'</dt><dd dir="auto">'.$esc($value).'</dd>';
        echo '</dl><p>هذا اختبار قراءة فقط؛ لا يرفع أو يحذف الملفات ولا يغيّر قاعدة البيانات.</p><a href="/admin/dashboard">العودة إلى لوحة التحكم</a></main></html>';
    }
}
