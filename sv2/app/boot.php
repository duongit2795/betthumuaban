<?php
/**
 * Tele Manager SV2 — bản gọn cho người tự quản lý nhóm của mình.
 * Dùng chung database (data/config.php) với bản chính ở thư mục cha.
 */
declare(strict_types=1);

define('APP', true);
define('SV2', dirname(__DIR__));                 // thư mục sv2
define('ROOT', dirname(SV2));                    // thư mục gốc website (bản chính)
define('DATA_DIR', ROOT . '/data');              // dữ liệu dùng chung
define('CONFIG_FILE', DATA_DIR . '/config.php');
define('SV2_VERSION', trim((string)@file_get_contents(SV2 . '/VERSION')) ?: '2.0.0');

error_reporting(E_ALL);
ini_set('display_errors', '0');
date_default_timezone_set('Asia/Ho_Chi_Minh');
require __DIR__ . '/polyfill.php';
mb_internal_encoding('UTF-8');

spl_autoload_register(function (string $cls) {
    $f = __DIR__ . '/' . $cls . '.php';
    if (is_file($f)) require $f;
});

function cfg(?string $key = null, $default = null)
{
    static $c = null;
    if ($c === null) $c = is_file(CONFIG_FILE) ? (require CONFIG_FILE) : [];
    if ($key === null) return $c;
    return $c[$key] ?? $default;
}

function installed(): bool { return is_file(CONFIG_FILE); }
function now(): int { return time(); }

/** Escape cho parse_mode HTML của Telegram */
function tg_esc($s): string
{
    return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], (string)$s);
}

class HttpError extends Exception
{
    public int $status;
    public function __construct(string $msg, int $status = 400)
    {
        parent::__construct($msg);
        $this->status = $status;
    }
}

function fail(string $msg, int $status = 400): void { throw new HttpError($msg, $status); }

function json_out($data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** Địa chỉ web của SV2 (VD https://domain/sv2) */
function site_url(): string
{
    $u = Settings::get('site_url');
    if ($u) return rtrim($u, '/') . '/sv2';
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/sv2/x')), '/');
    return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $dir;
}

function file_mime(string $path): string
{
    if (function_exists('mime_content_type') && ($m = @mime_content_type($path))) return $m;
    $info = @getimagesize($path);
    if (!empty($info['mime'])) return $info['mime'];
    return ['png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg'][strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
}

function php_cli_path(): string
{
    $bin = PHP_BINARY ?: '';
    if ($bin && preg_match('~^(.*)/sbin/php-fpm[0-9.]*$~', $bin, $m) && is_file($m[1] . '/bin/php')) return $m[1] . '/bin/php';
    if ($bin && preg_match('~/php[0-9.]*$~', $bin) && is_file($bin)) return $bin;
    if (defined('PHP_BINDIR') && is_file(PHP_BINDIR . '/php')) return PHP_BINDIR . '/php';
    return 'php';
}

/** "30", "30m", "2h", "1d" → phút */
function parse_minutes(?string $s): ?int
{
    if ($s === null || !preg_match('/^(\d+)\s*([mhd]|p|ph|phút|giờ|g|ngày|n)?$/iu', trim($s), $mm)) return null;
    $u = mb_strtolower($mm[2] ?? 'm');
    return (int)$mm[1] * (in_array($u, ['h', 'giờ', 'g'], true) ? 60 : (in_array($u, ['d', 'ngày', 'n'], true) ? 1440 : 1));
}

function duration(int $mins): string
{
    if ($mins <= 0) return 'vĩnh viễn';
    if ($mins % 1440 === 0) return ($mins / 1440) . ' ngày';
    if ($mins % 60 === 0) return ($mins / 60) . ' giờ';
    return $mins . ' phút';
}

/** Cài đặt chung (bảng app_settings, dùng chung với bản chính) */
class Settings
{
    const DEFAULTS = ['site_name' => 'Tele Manager', 'site_url' => '', 'cron_key' => ''];
    private static array $cache = [];

    public static function get(string $k): ?string
    {
        if (array_key_exists($k, self::$cache)) return self::$cache[$k];
        $v = null;
        try { $v = DB::val('SELECT v FROM app_settings WHERE k = ?', [$k]); } catch (Throwable $e) {}
        return self::$cache[$k] = $v ?? (self::DEFAULTS[$k] ?? null);
    }

    public static function set(string $k, string $v): void
    {
        if (DB::val('SELECT 1 FROM app_settings WHERE k = ?', [$k])) DB::run('UPDATE app_settings SET v = ? WHERE k = ?', [$v, $k]);
        else DB::insert('app_settings', ['k' => $k, 'v' => $v]);
        self::$cache[$k] = $v;
    }

    public static function json(string $k): array { return json_decode((string)self::get($k), true) ?: []; }
}
