<?php
namespace App\Controllers;

use App\Models\File;
use App\Models\Course;
use App\Services\DriveStorage;

/** Web-only cloud storage integration. Keep the original controller for rollback. */
class DriveFileController extends FileController
{
    private const EXTENSIONS = ['pdf','doc','docx','ppt','pptx','xls','xlsx','zip','rar','7z','txt','jpg','jpeg','png','webp','gif','svg','mp3','mp4','webm','html','htm'];
    private const TYPES = ['lecture','lecture_practical','summary','assignment','model','reference'];

    private function canManage($courseId): bool
    {
        $role = $_SESSION['user_role'] ?? '';
        if (empty($_SESSION['user_id']) || !in_array($role, ['admin','manager','major_admin'], true)) return false;
        $course = Course::find((int)$courseId);
        if (!$course) return false;
        if ($role === 'admin') return true;
        $level = get_managed_level_id(); $major = get_managed_major_id();
        if ($role === 'manager' && !$level) return false;
        if ($role === 'major_admin' && !$major) return false;
        return (!$level || (int)$course->level_id === (int)$level) && (!$major || (int)$course->major_id === (int)$major);
    }

    private function fail(string $message, string $target = '/admin/files'): void
    {
        flash('error', $message); redirect(url($target));
    }

    private function inputData(): array
    {
        $course = (int)$this->postParam('course_id', 0);
        $title = trim((string)$this->postParam('title', ''));
        $type = (string)$this->postParam('file_type', 'lecture');
        $doctor = trim((string)$this->postParam('doctor_name', ''));
        if ($title === '' || mb_strlen($title) > 255 || mb_strlen($doctor) > 255 || !in_array($type, self::TYPES, true) || !$this->canManage($course)) {
            throw new \RuntimeException('تحقق من العنوان والتصنيف وصلاحية المادة الدراسية.');
        }
        return ['title'=>$title, 'course_id'=>$course, 'description'=>trim((string)$this->postParam('description','')),
            'doctor_name'=>$doctor, 'file_type'=>$type, 'is_approved'=>$this->postParam('is_approved','1') == '0' ? 0 : 1];
    }

    private function uploaded(): ?array
    {
        $f = $this->fileParam('file');
        if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return null;
        if (($f['error'] ?? -1) !== UPLOAD_ERR_OK || !is_string($f['tmp_name'] ?? null) || !is_uploaded_file($f['tmp_name'])) {
            throw new \RuntimeException('فشل استلام الملف. تحقق من حجمه وأعد المحاولة.');
        }
        $size = filesize($f['tmp_name']);
        $extension = strtolower(pathinfo((string)$f['name'], PATHINFO_EXTENSION));
        if (!$size || $size > 500 * 1024 * 1024 || !in_array($extension, self::EXTENSIONS, true)) {
            throw new \RuntimeException('حجم الملف أو امتداده غير مسموح.');
        }
        if (in_array($extension, ['html','htm'], true) && $size > 10 * 1024 * 1024) {
            throw new \RuntimeException('حجم ملخص HTML يتجاوز 10 ميجابايت.');
        }
        $name = 'file_' . bin2hex(random_bytes(16)) . '.' . $extension;
        $path = (new DriveStorage())->upload($f['tmp_name'], $name);
        return ['file_path'=>$path,'file_name'=>$name,'file_extension'=>$extension,'file_size'=>$size];
    }

    private function removeCloud(string $path): bool
    {
        if (!DriveStorage::isDrivePath($path)) return true; // Preserve legacy local files deliberately.
        try { (new DriveStorage())->trash($path); return true; }
        catch (\Throwable $e) { error_log('Committee Drive: cleanup failed'); return false; }
    }

    public function store(): void
    {
        if (!$this->isPost() || !verify_csrf()) $this->fail('طلب غير صالح.');
        try {
            $data = $this->inputData();
            $data['uploaded_by'] = (int)$_SESSION['user_id'];
            $file = $this->uploaded();
            if ($file === null) {
                if ($data['file_type'] !== 'assignment' && $data['description'] === '') throw new \RuntimeException('يرجى إرفاق ملف أو كتابة نص التكليف.');
                $file = ['file_path'=>'','file_name'=>'تكليف نصي: '.mb_substr($data['title'],0,30), 'file_extension'=>'text','file_size'=>mb_strlen($data['description'],'UTF-8')];
            }
            $data += $file;
            File::ensureColumns();
            $id = File::create($data);
            if ($id <= 0) throw new \RuntimeException('تعذر حفظ سجل الملف.');
        } catch (\Throwable $e) {
            // Do not delete an uploaded object when database outcome is uncertain.
            error_log('Committee Drive: store failed');
            $this->fail('تعذر حفظ الملف. تحقق من البيانات والاتصال أو راجع المدير. إذا رفع الملف إلى Drive ولم يظهر في النظام، راجع المجلد قبل إعادة المحاولة.','/admin/files/create');
        }
        log_activity('create','files',$id,'إضافة محتوى: '.$data['title']);
        flash('success','تم حفظ المحتوى بنجاح'); redirect(url('/admin/files'));
    }

    public function edit(): void
    {
        $file = File::find((int)$this->getParam('id'));
        if (!$file || !$this->canManage($file->course_id)) $this->fail('لا يمكنك تعديل هذا الملف.');
        parent::edit();
    }

    public function update(): void
    {
        if (!$this->isPost() || !verify_csrf()) $this->fail('طلب غير صالح.');
        $id = (int)$this->getParam('id');
        if ($id <= 0 || (int)$this->postParam('id') !== $id) $this->fail('معرف غير صالح.');
        $old = File::find($id);
        if (!$old || !$this->canManage($old->course_id)) $this->fail('لا يمكنك تعديل هذا الملف.');
        $newFile = null;
        try {
            $data = $this->inputData();
            $data['is_approved'] = $this->postParam('is_approved', 0) ? 1 : 0;
            $newFile = $this->uploaded();
            if ($newFile !== null) $data += $newFile;
            File::ensureColumns();
            $changed = File::updateRecord($id,$data);
            if ($newFile !== null && $changed <= 0) throw new \RuntimeException('تعذر تحديث سجل الملف.');
        } catch (\Throwable $e) {
            error_log('Committee Drive: update failed');
            $this->fail('تعذر تحديث الملف؛ لم نطلب حذف النسخة السابقة. راجع المجلد قبل إعادة المحاولة.','/admin/files/'.$id.'/edit');
        }
        $clean = $newFile === null || $this->removeCloud((string)$old->file_path);
        log_activity('update','files',$id,'تحديث الملف: '.$data['title']);
        flash($clean?'success':'error',$clean?'تم تحديث الملف بنجاح':'تم تحديث الملف، لكن تعذر نقل النسخة السابقة إلى المهملات.');
        redirect(url('/admin/files'));
    }

    public function delete(): void
    {
        if (!verify_csrf()) $this->fail('طلب غير صالح.');
        $id = (int)$this->getParam('id'); $file = File::find($id);
        if (!$file || !$this->canManage($file->course_id)) $this->fail('لا يمكنك حذف هذا الملف.');
        try { if (File::deleteRecord($id) <= 0) throw new \RuntimeException('Delete failed'); }
        catch (\Throwable $e) { $this->fail('تعذر حذف سجل الملف.'); }
        $clean = $this->removeCloud((string)$file->file_path);
        log_activity('delete','files',$id,'حذف الملف: '.$file->title);
        flash($clean?'success':'error',$clean?'تم حذف سجل الملف ونقل المرفق السحابي إن وجد إلى المهملات.':'تم حذف السجل، لكن تعذر نقل المرفق السحابي إلى المهملات.');
        redirect(url('/admin/files'));
    }

    public function toggleApproval(): void
    {
        $file = File::find((int)$this->getParam('id'));
        if (!$file || !$this->canManage($file->course_id)) $this->fail('لا يمكنك تعديل هذا الملف.');
        parent::toggleApproval();
    }

    private function readable($file): bool
    {
        return !empty($_SESSION['user_id']) && $file && ((bool)$file->is_approved || $this->canManage($file->course_id));
    }

    private function notFound(): void
    {
        http_response_code(404); echo 'الملف غير موجود أو غير متاح.';
    }

    private function legacyPath(string $path): ?string
    {
        $base = realpath(__DIR__.'/../../public/uploads');
        $file = realpath(__DIR__.'/../../public/'.ltrim($path,'/'));
        return $base && $file && strpos($file,$base.DIRECTORY_SEPARATOR)===0 && is_file($file) && is_readable($file) ? $file : null;
    }

    private function sendFile($file, bool $inline, bool $count): void
    {
        $path = (string)$file->file_path; $stream = null;
        try {
            if (DriveStorage::isDrivePath($path)) {
                $opened = (new DriveStorage())->openDownload($path);
                $stream = $opened['stream']; $size = $opened['size'];
            } else {
                $local = $this->legacyPath($path);
                if (!$local) { $this->notFound(); return; }
                $stream = fopen($local,'rb'); $size = filesize($local);
                if (!$stream || $size === false) throw new \RuntimeException('Local read failed');
            }
            if ($count) File::incrementDownload((int)$file->id);
        } catch (\Throwable $e) {
            if (is_resource($stream)) fclose($stream);
            http_response_code(502); echo 'تعذر استرجاع الملف من التخزين.'; return;
        }
        $ext = strtolower((string)$file->file_extension);
        $mime = ['pdf'=>'application/pdf','png'=>'image/png','jpg'=>'image/jpeg','jpeg'=>'image/jpeg','gif'=>'image/gif','webp'=>'image/webp','mp3'=>'audio/mpeg','mp4'=>'video/mp4','webm'=>'video/webm','txt'=>'text/plain; charset=UTF-8'];
        $isHtml = in_array($ext, ['html','htm'], true);
        // Active content is always downloaded as an attachment outside preview.
        if ($isHtml && $inline) {
            $mime[$ext] = 'text/html; charset=UTF-8';
            // Enforced HTTP policy, also applies when the raw URL is opened directly.
            header("Content-Security-Policy: sandbox allow-scripts; default-src 'none'; script-src 'unsafe-inline'; style-src 'unsafe-inline'; img-src data: blob:; font-src data:; media-src data: blob:; connect-src 'none'; object-src 'none'; frame-src 'none'; worker-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'");
            header('Referrer-Policy: no-referrer');
        }
        $inline = $inline && isset($mime[$ext]);
        $filename = preg_replace('/[^A-Za-z0-9_.-]/','_',basename((string)$file->file_name)) ?: 'download';
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        header('Content-Type: '.($mime[$ext] ?? 'application/octet-stream'));
        header('Content-Disposition: '.($inline?'inline':'attachment').'; filename="'.$filename.'"');
        header('Content-Length: '.$size);
        header('Accept-Ranges: none');
        try { while (!feof($stream) && !connection_aborted()) { $chunk = fread($stream,65536); if ($chunk === false || $chunk === '') break; echo $chunk; } }
        finally { fclose($stream); }
        exit;
    }

    public function download(): void
    {
        $file = File::find((int)$this->getParam('id'));
        if (!$this->readable($file)) { $this->notFound(); return; }
        if ($file->file_extension === 'text' || empty($file->file_path)) { parent::download(); return; }
        $this->sendFile($file,false,true);
    }

    public function preview(): void
    {
        $file = File::find((int)$this->getParam('id'));
        if (!$this->readable($file) || empty($file->file_path)) { $this->notFound(); return; }
        if (($_GET['raw'] ?? '') === '1') { $this->sendFile($file,true,false); return; }
        if (!DriveStorage::isDrivePath((string)$file->file_path) && !$this->legacyPath((string)$file->file_path)) { $this->notFound(); return; }
        if (in_array(strtolower((string)$file->file_extension), ['html','htm'], true)) {
            $this->htmlPreview($file); return;
        }
        $this->view('front/file_preview',['file'=>$file,'fileExtension'=>strtolower((string)$file->file_extension),'backUrl'=>url('/courses/'.$file->course_id)]);
    }

    /** Untrusted HTML runs only in an opaque-origin sandboxed frame. */
    private function htmlPreview($file): void
    {
        $id = (int)$file->id;
        $e = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $title = $e($file->title);
        $raw = $e(url('/files/'.$id.'/preview?raw=1'));
        $download = $e(url('/files/'.$id.'/download'));
        $back = $e(url('/courses/'.(int)$file->course_id));
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        header('Content-Type: text/html; charset=UTF-8');
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; frame-src 'self'; frame-ancestors 'self'; base-uri 'none'; form-action 'none'");
        echo '<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.$title.'</title>';
        echo '<style>body{margin:0;font:15px/1.5 system-ui,sans-serif;background:#f4f6fa;color:#17243b;display:flex;flex-direction:column;height:100vh;height:100dvh}header{padding:12px 18px;background:#fff;border-bottom:1px solid #dce2ec;display:flex;align-items:center;gap:12px;flex-wrap:wrap}strong{flex:1;min-width:160px}a{padding:7px 12px;border-radius:8px;background:#245c9e;color:white;text-decoration:none}p{margin:0;padding:6px 16px;font-size:12px;color:#465569}iframe{display:block;border:0;width:100%;flex:1;min-height:0;background:#fff}</style></head><body>';
        echo '<header><strong>'.$title.'</strong><a href="'.$back.'">العودة للمادة</a><a href="'.$download.'">تحميل HTML</a></header><p>معاينة محتوى دراسي معزول — لا تدخل كلمات المرور أو البيانات الشخصية داخل الملخص.</p><iframe sandbox="allow-scripts" referrerpolicy="no-referrer" src="'.$raw.'" title="'.$title.'"></iframe></body></html>';
    }

    /** Temporary explicit response for the old unverified file API routes. */
    public function apiUnavailable(...$ignored): void
    {
        $this->json(['status'=>'error','message'=>'واجهة الملفات القديمة موقوفة مؤقتاً؛ استخدم الموقع.'],503);
    }
}
