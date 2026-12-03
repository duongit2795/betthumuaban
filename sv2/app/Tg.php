<?php
defined('APP') or exit;

class TgError extends Exception
{
    public $migrateTo = null;
}

/** Client Telegram Bot API (cURL) */
class Tg
{
    const PERM_NONE = [
        'can_send_messages' => false, 'can_send_audios' => false, 'can_send_documents' => false, 'can_send_photos' => false,
        'can_send_videos' => false, 'can_send_video_notes' => false, 'can_send_voice_notes' => false, 'can_send_polls' => false,
        'can_send_other_messages' => false, 'can_add_web_page_previews' => false,
    ];
    const UPDATES = ['message', 'edited_message', 'chat_member', 'my_chat_member', 'callback_query', 'chat_join_request'];

    public string $token;
    /** Kiểm thử: thay lời gọi Telegram thật */
    public static $fake = null;

    public function __construct(string $token) { $this->token = $token; }

    public static function permAll(): array { return array_map(fn() => true, self::PERM_NONE); }

    public function call(string $method, array $params = [], int $timeout = 15)
    {
        if (self::$fake) {
            $r = (self::$fake)($method, $params);
            self::after($method, $params, $r);
            return $r;
        }
        $ch = curl_init('https://api.telegram.org/bot' . $this->token . '/' . $method);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($params, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 8]);
        $body = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);
        if ($body === false) throw new TgError('Không kết nối được Telegram: ' . $err);
        $d = json_decode((string)$body, true);
        if (!is_array($d) || empty($d['ok'])) {
            $e = new TgError($d['description'] ?? 'Telegram lỗi', (int)($d['error_code'] ?? 0));
            $e->migrateTo = $d['parameters']['migrate_to_chat_id'] ?? null;
            throw $e;
        }
        self::after($method, $params, $d['result']);
        return $d['result'];
    }

    public function tryCall(string $method, array $params = [])
    {
        try { return $this->call($method, $params); } catch (Throwable $e) { return null; }
    }

    public function send($chatId, string $text, array $extra = [])
    {
        return $this->call('sendMessage', ['chat_id' => $chatId, 'text' => $text, 'parse_mode' => 'HTML', 'link_preview_options' => ['is_disabled' => true]] + $extra);
    }

    public function trySend($chatId, string $text, array $extra = [])
    {
        try { return $this->send($chatId, $text, $extra); } catch (Throwable $e) { return null; }
    }

    /** Gửi kèm tệp (multipart): $files = ['photo' => '/đường/dẫn.jpg'] */
    public function upload(string $method, array $params, array $files)
    {
        if (self::$fake) return $this->call($method, $params + ['_files' => $files]);
        $post = [];
        foreach ($params as $k => $v) $post[$k] = is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : (is_bool($v) ? ($v ? 'true' : 'false') : (string)$v);
        foreach ($files as $k => $p) $post[$k] = new CURLFile($p, file_mime($p), basename($p));
        $ch = curl_init('https://api.telegram.org/bot' . $this->token . '/' . $method);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $post, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_CONNECTTIMEOUT => 8]);
        $body = curl_exec($ch);
        curl_close($ch);
        $d = json_decode((string)$body, true);
        if (!is_array($d) || empty($d['ok'])) throw new TgError($d['description'] ?? 'Telegram lỗi');
        self::after($method, $params, $d['result']);
        return $d['result'];
    }

    /** Gửi song song nhiều request (nhắn riêng hàng loạt) */
    public function multi(string $method, array $list): array
    {
        if (self::$fake) {
            $out = [];
            foreach ($list as $i => $p) {
                try { $out[$i] = ['ok' => true, 'result' => (self::$fake)($method, $p), 'code' => 0]; } catch (Throwable $e) { $out[$i] = ['ok' => false, 'code' => $e->getCode(), 'error' => $e->getMessage()]; }
            }
            return $out;
        }
        $mh = curl_multi_init();
        $hs = [];
        foreach ($list as $i => $p) {
            $ch = curl_init('https://api.telegram.org/bot' . $this->token . '/' . $method);
            curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($p, JSON_UNESCAPED_UNICODE),
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 8]);
            curl_multi_add_handle($mh, $ch);
            $hs[$i] = $ch;
        }
        do {
            $st = curl_multi_exec($mh, $running);
            if ($running) curl_multi_select($mh, 1.0);
        } while ($running && $st === CURLM_OK);
        $out = [];
        foreach ($hs as $i => $ch) {
            $d = json_decode((string)curl_multi_getcontent($ch), true);
            $out[$i] = is_array($d) && !empty($d['ok']) ? ['ok' => true, 'result' => $d['result'], 'code' => 0]
                : ['ok' => false, 'code' => (int)($d['error_code'] ?? 0), 'error' => $d['description'] ?? 'Lỗi kết nối', 'retry' => $d['parameters']['retry_after'] ?? null];
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);
        return $out;
    }

    /** Tải tệp Telegram về (nhị phân) */
    public function fetch(string $fileId, int $max = 20971520): string
    {
        $f = $this->call('getFile', ['file_id' => $fileId]);
        if (empty($f['file_path'])) throw new TgError('Telegram không trả về đường dẫn tệp');
        if (($f['file_size'] ?? 0) > $max) throw new TgError('Tệp quá lớn (giới hạn 20 MB của bot)');
        if (self::$fake) return (string)($f['_bin'] ?? '');
        $ch = curl_init('https://api.telegram.org/file/bot' . $this->token . '/' . $f['file_path']);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_FOLLOWLOCATION => true]);
        $bin = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if (!is_string($bin) || $bin === '' || $code !== 200) throw new TgError('Tải tệp thất bại (HTTP ' . $code . ')');
        return $bin;
    }

    /** Ghi tin bot gửi / xoá / ghim vào lịch sử chat */
    private static function after(string $method, array $p, $r): void
    {
        if (is_array($r) && isset($r['message_id']) && str_starts_with($method, 'send')) Chat::store($r);
        elseif ($method === 'deleteMessage') Chat::markDeleted($p['chat_id'], $p['message_id']);
        elseif ($method === 'pinChatMessage') Chat::markPinned($p['chat_id'], $p['message_id']);
    }

    public static function webhookSecret(int $botId): string
    {
        return substr(hash_hmac('sha256', 'wh' . $botId, (string)cfg('secret')), 0, 48); // giống bản chính
    }

    /** Trỏ webhook của bot về SV2 */
    public function setWebhook(int $botId): void
    {
        $url = site_url() . '/webhook.php?bot=' . $botId;
        if (!str_starts_with($url, 'https://')) throw new HttpError('Webhook cần HTTPS: đặt "Địa chỉ web" (https://…) ở trang Hệ thống');
        $this->call('setWebhook', ['url' => $url, 'secret_token' => self::webhookSecret($botId), 'allowed_updates' => self::UPDATES, 'max_connections' => 40]);
    }

    /** Menu lệnh "/" */
    public function setCommands(): void
    {
        $m = fn(array $l) => array_map(fn($k) => ['command' => $k, 'description' => Bot::COMMANDS[$k][1]], $l);
        $member = array_keys(array_filter(Bot::COMMANDS, fn($c) => $c[0] === 'member'));
        $this->tryCall('setMyCommands', ['commands' => $m($member), 'scope' => ['type' => 'all_group_chats']]);
        $this->tryCall('setMyCommands', ['commands' => $m(array_keys(Bot::COMMANDS)), 'scope' => ['type' => 'all_chat_administrators']]);
        $this->tryCall('setMyCommands', ['commands' => [['command' => 'start', 'description' => 'Bắt đầu'], ['command' => 'diem', 'description' => 'Xem điểm của bạn']], 'scope' => ['type' => 'all_private_chats']]);
    }
}
