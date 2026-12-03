<?php
namespace App\Controllers;

use App\Core\Controller;
use App\Models\Setting;
use App\Config\Database;
use App\Services\DriveStorage;

class SettingController extends Controller
{
    private const MAX_IMAGE = 2097152;
    private const FORMATS = ['png'=>'image/png','jpg'=>'image/jpeg','webp'=>'image/webp','gif'=>'image/gif'];

    public function index(): void
    {
        $settings = Setting::getAllGrouped();
        $this->view('admin/settings/index', ['settings'=>$settings]);
    }

    private function formatOf(string $file): ?string
    {
        $info = @getimagesize($file);
        if (!$info || $info[0] < 1 || $info[1] < 1 || $info[0] > 4096 || $info[1] > 4096) return null;
        $format = array_search($info['mime'] ?? '', self::FORMATS, true);
        return $format === false ? null : $format;
    }

    public function update(): void
    {
        if (!$this->isPost() || !verify_csrf() || empty($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'admin') {
            redirect(url('/admin/settings'));
        }
        $settingsPost = $this->postParam('settings', []);
        if (!is_array($settingsPost)) $settingsPost = [];
        $failed = false;
        try {
            $allSettings = Database::fetchAll("SELECT id, setting_key, setting_type FROM settings WHERE setting_type != 'image'");
            foreach ($allSettings as $stg) {
                if ($stg->setting_key === 'maintenance_mode') {
                    Setting::set($stg->setting_key, isset($settingsPost[$stg->id]) ? '1' : '0');
                } elseif (isset($settingsPost[$stg->id]) && is_string($settingsPost[$stg->id])) {
                    Setting::set($stg->setting_key, trim($settingsPost[$stg->id]));
                }
            }
            $files = $this->fileParam('settings');
            if ($files && is_array($files['tmp_name'] ?? null)) {
                $storage = new DriveStorage();
                foreach ($files['tmp_name'] as $id=>$tmpName) {
                    $err = $files['error'][$id] ?? UPLOAD_ERR_NO_FILE;
                    if ($err === UPLOAD_ERR_NO_FILE) continue;
                    if ($err !== UPLOAD_ERR_OK || !is_string($tmpName) || !is_uploaded_file($tmpName)) { $failed = true; continue; }
                    $row = Database::fetch('SELECT setting_key, setting_type FROM settings WHERE id = ?', [(int)$id]);
                    if (!$row || $row->setting_type !== 'image') { $failed = true; continue; }
                    $size = filesize($tmpName);
                    $format = $this->formatOf($tmpName);
                    if (!$size || $size > self::MAX_IMAGE || !$format) { $failed = true; continue; }
                    try {
                        $locator = $storage->upload($tmpName, 'branding_'.bin2hex(random_bytes(16)).'.'.$format);
                        if (!preg_match('/^drive:([A-Za-z0-9_-]{1,200})$/D', $locator, $matches)) throw new \RuntimeException('Invalid storage locator');
                        // Existing views already render setting values through asset(). No public Drive sharing.
                        Setting::set($row->setting_key, '/branding-image/'.$matches[1].'/'.$format);
                        // Preserve previous image objects deliberately; do not delete on an uncertain DB outcome.
                    } catch (\Throwable $e) {
                        $failed = true;
                        error_log('Committee branding: image save failed ('.get_class($e).')');
                    }
                }
            }
            log_activity('update','settings',0,'تحديث الإعدادات');
        } catch (\Throwable $e) {
            $failed = true;
            error_log('Committee branding: settings update failed ('.get_class($e).')');
        }
        flash($failed ? 'error' : 'success', $failed ? 'تعذر حفظ بعض الإعدادات أو الصور. اختر صورة PNG أو JPG أو WEBP أو GIF لا تتجاوز 2 ميجابايت وأبعاد 4096 بكسل. لم يتم حذف الصورة السابقة.' : 'تم تحديث الإعدادات بنجاح');
        redirect(url('/admin/settings'));
    }

    public function image(string $id, string $format): void
    {
        if (!preg_match('/^[A-Za-z0-9_-]{1,200}$/D',$id) || !isset(self::FORMATS[$format])) { http_response_code(404); return; }
        $path = '/branding-image/'.$id.'/'.$format;
        $stream = null; $temp = null;
        try {
            // Only images currently referenced by settings may be served by this endpoint.
            $rows = Database::fetchAll("SELECT setting_key, is_public FROM settings WHERE setting_type = 'image' AND setting_value = ?", [$path]);
            if (!$rows) { http_response_code(404); return; }
            $public = false;
            foreach ($rows as $row) if ($row->setting_key === 'college_logo' || (bool)$row->is_public) $public = true;
            if (!$public && (empty($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'admin')) { http_response_code(404); return; }
            if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
            $etag = '"'.hash('sha256',$path).'"';
            header('Cache-Control: '.($public ? 'public, max-age=86400, immutable' : 'private, no-store'));
            header('ETag: '.$etag);
            header('X-Content-Type-Options: nosniff');
            header("Content-Security-Policy: default-src 'none'; sandbox");
            if ($public && ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) { http_response_code(304); return; }
            $dir = sys_get_temp_dir().'/committee-branding-v1';
            if (!is_dir($dir) && !@mkdir($dir,0700,true) && !is_dir($dir)) throw new \RuntimeException('Cache unavailable');
            $cache = $dir.'/'.hash('sha256',$path);
            if (!is_file($cache)) {
                $opened = (new DriveStorage())->openDownload('drive:'.$id);
                $stream = $opened['stream']; $size = $opened['size'];
                if ($size < 1 || $size > self::MAX_IMAGE) throw new \RuntimeException('Invalid image size');
                $temp = tempnam($dir,'image-');
                if ($temp === false) throw new \RuntimeException('Cache unavailable');
                $out = fopen($temp,'wb');
                if (!$out) throw new \RuntimeException('Cache unavailable');
                try { $written = stream_copy_to_stream($stream,$out,self::MAX_IMAGE+1); } finally { fclose($out); }
                if ($written !== $size || $this->formatOf($temp) !== $format) throw new \RuntimeException('Invalid image contents');
                if (!@rename($temp,$cache)) throw new \RuntimeException('Cache unavailable');
                $temp = null;
            }
            $size = filesize($cache);
            if (!$size || $size > self::MAX_IMAGE) throw new \RuntimeException('Invalid cache');
            header('Content-Type: '.self::FORMATS[$format]);
            header('Content-Length: '.$size);
            readfile($cache);
        } catch (\Throwable $e) {
            if (!headers_sent()) { header_remove('ETag'); header('Cache-Control: no-store'); http_response_code(502); }
            error_log('Committee branding: image read failed');
        } finally {
            if (is_resource($stream)) fclose($stream);
            if (is_string($temp) && is_file($temp)) @unlink($temp);
        }
    }
}
