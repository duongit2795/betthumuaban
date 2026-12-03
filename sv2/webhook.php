<?php
/** Webhook Telegram của SV2: https://domain/sv2/webhook.php?bot=ID */
require __DIR__ . '/app/boot.php';

if (!installed()) { http_response_code(503); exit; }
$botId = (int)($_GET['bot'] ?? 0);
if (!$botId || !hash_equals(Tg::webhookSecret($botId), (string)($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? ''))) { http_response_code(403); exit('forbidden'); }
$update = json_decode((string)file_get_contents('php://input'), true);
// Trả lời Telegram ngay rồi mới xử lý
http_response_code(200);
header('Content-Type: application/json');
echo '{"ok":true}';
if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
ignore_user_abort(true);
@set_time_limit(60);
if (!is_array($update)) exit;
try {
    DB::connect();
    DB::migrate();
    $bot = DB::get('SELECT * FROM tg_bots WHERE id = ? AND enabled = 1', [$botId]);
    if (!$bot) exit;
    (new Bot($bot))->handle($update);
    Chat::finishRequest();  // xoá các tin hẹn xoá ngắn
    Guard::sweep(5);        // captcha hết giờ, mở khoá chống raid
} catch (Throwable $e) {
    error_log('[sv2 webhook] ' . $e);
    try { DB::run('UPDATE tg_bots SET last_error = ? WHERE id = ?', ['SV2: ' . mb_substr($e->getMessage(), 0, 300), $botId]); } catch (Throwable $x) {}
}
