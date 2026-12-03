<?php
/**
 * Tác vụ định kỳ SV2 — aaPanel > Cron > Shell Script, mỗi 1 phút:
 *   /www/server/php/83/bin/php /www/wwwroot/domain/sv2/cron.php
 * (Dùng cron này THAY cho cron.php của bản chính khi bot đã chuyển sang SV2.)
 */
require __DIR__ . '/app/boot.php';
if (!installed()) exit("not installed\n");
DB::connect();
DB::migrate();
if (PHP_SAPI !== 'cli' && !hash_equals((string)Settings::get('cron_key'), (string)($_GET['key'] ?? ''))) { http_response_code(403); exit('forbidden'); }
@set_time_limit(70);
Settings::set('sv2_cron_last', (string)now());
$jobs = [
    fn() => Mod::sweepMutes(),
    fn() => Chat::processDeletes(500),
    fn() => Guard::sweep(50),
    fn() => Jobs::runPosts(),
    fn() => Chat::cleanup(),
    fn() => DB::run('DELETE FROM app_logs WHERE created_at < ?', [now() - 180 * 86400]),
    fn() => Jobs::runDm(40),
];
foreach ($jobs as $j) {
    try { $j(); } catch (Throwable $e) { error_log('[sv2 cron] ' . $e->getMessage()); }
}
echo "ok\n";
