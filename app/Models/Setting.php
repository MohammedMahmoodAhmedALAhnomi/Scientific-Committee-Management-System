<?php
namespace App\Models;

use App\Core\Model;
use App\Config\Database;

class Setting extends Model
{
    protected static string $table = 'settings';
    private static array $cache = [];
    private static bool $loadedAll = false;

    public static function loadAll(): void
    {
        if (static::$loadedAll) return;
        $rows = Database::fetchAll('SELECT setting_key, setting_value FROM settings');
        foreach ($rows as $row) static::$cache[$row->setting_key] = $row->setting_value;
        static::$loadedAll = true;
    }

    public static function get(string $key, $default = null): ?string
    {
        if (array_key_exists($key, static::$cache)) return static::$cache[$key] ?? $default;
        $result = Database::fetch('SELECT setting_value FROM settings WHERE setting_key = ?', [$key]);
        $val = (is_object($result) && isset($result->setting_value)) ? $result->setting_value : $default;
        static::$cache[$key] = $val;
        return $val;
    }

    public static function set(string $key, string $value): void
    {
        Database::raw('INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)', [$key,$value]);
        static::$cache[$key] = $value;
    }

    public static function getAllGrouped(): array
    {
        // Do not delete existing logo settings. Keep the existing UI's legacy-key filter.
        Database::raw("INSERT IGNORE INTO settings (setting_key, setting_value, setting_type, setting_group)
                       VALUES ('google_client_id', '', 'text', 'Google OAuth (تسجيل الدخول بقوقل)'),
                              ('google_client_secret', '', 'text', 'Google OAuth (تسجيل الدخول بقوقل)')");
        $rows = Database::fetchAll("SELECT * FROM settings WHERE setting_key NOT IN ('logo_path', 'university_logo') ORDER BY setting_group, id");
        $grouped = [];
        foreach ($rows as $row) {
            static::$cache[$row->setting_key] = $row->setting_value;
            $grouped[$row->setting_group][] = $row;
        }
        return $grouped;
    }

    public static function getAllPublic(): array
    {
        $rows = Database::fetchAll('SELECT setting_key, setting_value FROM settings WHERE is_public = 1');
        $result = [];
        foreach ($rows as $row) {
            static::$cache[$row->setting_key] = $row->setting_value;
            $result[$row->setting_key] = $row->setting_value;
        }
        return $result;
    }

    public static function getAll(): array { return static::getAllPublic(); }
}
