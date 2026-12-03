<?php
defined('APP') or exit;

/** Lịch sử chat nhóm (bảng tg_messages dùng chung) + hàng đợi xoá tin hẹn giờ */
class Chat
{
    const KEEP_DAYS = 30;
    const MEDIA_DIR = DATA_DIR . '/media';
    private static array $gid = [];
    private static int $soonest = 0;

    private static function gid($chatId): ?int
    {
        $k = (string)$chatId;
        if (!array_key_exists($k, self::$gid)) {
            $id = DB::val('SELECT id FROM tg_groups WHERE chat_id = ?', [$chatId]);
            self::$gid[$k] = $id ? (int)$id : null;
        }
        return self::$gid[$k];
    }

    /** [loại, nội dung, nhãn] */
    public static function describe(array $m): array
    {
        $text = (string)($m['text'] ?? $m['caption'] ?? '');
        foreach (['photo' => '📷 Ảnh', 'video' => '🎬 Video', 'animation' => '🎞 GIF', 'voice' => '🎤 Ghi âm', 'audio' => '🎵 Âm thanh',
            'video_note' => '⏺ Video tròn', 'location' => '📍 Vị trí', 'contact' => '👤 Danh bạ'] as $k => $label) {
            if (isset($m[$k])) return [$k, $text !== '' ? $text : $label, $label];
        }
        if (isset($m['sticker'])) return ['sticker', ($m['sticker']['emoji'] ?? '') . ' Sticker', '🧩 Sticker'];
        if (isset($m['document'])) return ['document', $text !== '' ? $text : ($m['document']['file_name'] ?? 'Tệp'), '📎 ' . ($m['document']['file_name'] ?? 'Tệp')];
        if (isset($m['poll'])) return ['poll', $m['poll']['question'] ?? '', '📊 Bình chọn'];
        return ['text', $text, ''];
    }

    private static function fileInfo(array $m): array
    {
        if (!empty($m['photo'])) {
            $full = end($m['photo']);
            $thumb = $m['photo'][0];
            foreach ($m['photo'] as $s) if (($s['width'] ?? 0) >= 320) { $thumb = $s; break; }
            return [$full['file_id'], $thumb['file_id'], null, $full['file_size'] ?? null, 'image/jpeg'];
        }
        foreach (['video', 'animation', 'video_note', 'sticker', 'voice', 'audio', 'document'] as $k) {
            if (empty($m[$k]['file_id'])) continue;
            $f = $m[$k];
            $mime = $f['mime_type'] ?? ['video_note' => 'video/mp4', 'voice' => 'audio/ogg', 'sticker' => !empty($f['is_video']) ? 'video/webm' : (!empty($f['is_animated']) ? 'application/x-tgsticker' : 'image/webp')][$k] ?? null;
            return [$f['file_id'], $f['thumbnail']['file_id'] ?? null, isset($f['file_name']) ? mb_substr($f['file_name'], 0, 190) : null, $f['file_size'] ?? null, $mime];
        }
        return [null, null, null, null, null];
    }

    private static function who(?array $u, ?array $sc = null): string
    {
        if ($sc) return (string)($sc['title'] ?? 'Kênh');
        if (!$u) return '';
        $n = trim(($u['first_name'] ?? '') . ' ' . ($u['last_name'] ?? ''));
        return $n !== '' ? $n : (isset($u['username']) ? '@' . $u['username'] : (string)($u['id'] ?? ''));
    }

    public static function store(array $m, ?int $gid = null, string $kind = '', string $text = ''): void
    {
        try {
            if (!in_array($m['chat']['type'] ?? '', ['group', 'supergroup'], true)) return;
            $gid = $gid ?: self::gid($m['chat']['id']);
            if (!$gid) return;
            [$k, $t, $label] = self::describe($m);
            if ($kind !== '') { $k = $kind; $t = $text; $label = ''; }
            $from = $m['from'] ?? null;
            $r = $m['reply_to_message'] ?? null;
            if ($r && !empty($r['forum_topic_created'])) $r = null;
            [$fid, $tid, $fn, $fs, $mime] = self::fileInfo($m);
            DB::insert('tg_messages', [
                'group_id' => $gid, 'message_id' => $m['message_id'], 'tg_user_id' => $from['id'] ?? ($m['sender_chat']['id'] ?? 0),
                'name' => mb_substr(self::who($from, $m['sender_chat'] ?? null), 0, 190), 'username' => $from['username'] ?? null,
                'is_bot' => !empty($from['is_bot']) ? 1 : 0, 'kind' => $k, 'media' => $label ?: null, 'text' => mb_substr($t, 0, 4000),
                'reply_to' => $r['message_id'] ?? null, 'reply_name' => $r ? mb_substr(self::who($r['from'] ?? null, $r['sender_chat'] ?? null), 0, 190) : null,
                'reply_text' => $r ? mb_substr(self::describe($r)[1], 0, 140) : null,
                'file_id' => $fid, 'thumb_id' => $tid, 'file_name' => $fn, 'file_size' => $fs, 'mime' => $mime ? mb_substr($mime, 0, 64) : null,
                'created_at' => (int)($m['date'] ?? now()) ?: now(), 'updated_at' => now(),
            ]);
        } catch (Throwable $e) { /* trùng tin: bỏ qua */ }
    }

    public static function edited(array $m): void
    {
        $gid = self::gid($m['chat']['id'] ?? 0);
        if ($gid) DB::run('UPDATE tg_messages SET text = ?, edited = 1, updated_at = ? WHERE group_id = ? AND message_id = ?', [mb_substr(self::describe($m)[1], 0, 4000), now(), $gid, $m['message_id']]);
    }

    public static function markDeleted($chatId, $msgId, ?string $note = null): void
    {
        $gid = self::gid($chatId);
        if (!$gid) return;
        if ($note !== null) DB::run('UPDATE tg_messages SET deleted = 1, note = ?, updated_at = ? WHERE group_id = ? AND message_id = ?', [mb_substr($note, 0, 190), now(), $gid, $msgId]);
        else DB::run('UPDATE tg_messages SET deleted = 1, updated_at = ? WHERE group_id = ? AND message_id = ? AND deleted = 0', [now(), $gid, $msgId]);
    }

    public static function markPinned($chatId, $msgId): void
    {
        $gid = self::gid($chatId);
        if ($gid) DB::run('UPDATE tg_messages SET pinned = 1, updated_at = ? WHERE group_id = ? AND message_id = ?', [now(), $gid, $msgId]);
    }

    /** Tải ảnh / tệp của 1 tin về data/media (dùng chung) → [đường dẫn, mime] */
    public static function download(array $group, array $row, bool $thumb): array
    {
        $useThumb = $thumb && $row['thumb_id'];
        $fid = $useThumb ? $row['thumb_id'] : $row['file_id'];
        if (!$fid) fail('Tin này không có tệp đính kèm', 404);
        $mime = $useThumb ? 'image/jpeg' : ($row['mime'] ?: 'application/octet-stream');
        if ($mime === 'application/x-tgsticker') fail('Sticker động không xem được trên web', 415);
        if (!is_dir(self::MEDIA_DIR)) @mkdir(self::MEDIA_DIR, 0755, true);
        $path = self::MEDIA_DIR . '/m_' . $group['id'] . '_' . $row['message_id'] . ($useThumb ? '_t' : '_f');
        if (is_file($path) && filesize($path) > 0) return [$path, $mime];
        if (!$useThumb && (int)$row['file_size'] > 20971520) fail('Tệp lớn hơn 20 MB, hãy mở trong Telegram', 413);
        try {
            $bin = Store::api($group)->fetch($fid);
        } catch (TgError $e) {
            fail('Không tải được tệp: ' . $e->getMessage(), 502);
        }
        file_put_contents($path, $bin);
        if ($useThumb || $mime === 'application/octet-stream') $mime = file_mime($path);
        return [$path, $mime];
    }

    // ---------- Xoá tin hẹn giờ (bảng tg_delete_queue dùng chung) ----------
    public static function delLater(Tg $api, int $botId, $chatId, array $ids, int $after): void
    {
        $ids = array_values(array_filter($ids));
        if (!$ids) return;
        if ($after <= 0) {
            foreach ($ids as $id) $api->tryCall('deleteMessage', ['chat_id' => $chatId, 'message_id' => $id]);
            return;
        }
        $at = now() + $after;
        foreach ($ids as $id) DB::insert('tg_delete_queue', ['bot_id' => $botId, 'chat_id' => $chatId, 'message_id' => $id, 'delete_at' => $at]);
        if (!self::$soonest || $at < self::$soonest) self::$soonest = $at;
    }

    public static function processDeletes(int $limit = 200): int
    {
        $rows = DB::all('SELECT q.*, b.token FROM tg_delete_queue q LEFT JOIN tg_bots b ON b.id = q.bot_id WHERE q.delete_at <= ? ORDER BY q.delete_at LIMIT ' . $limit, [now()]);
        $apis = [];
        foreach ($rows as $r) {
            DB::run('DELETE FROM tg_delete_queue WHERE id = ?', [$r['id']]);
            if (!$r['token']) continue;
            $apis[$r['token']] ??= new Tg($r['token']);
            $apis[$r['token']]->tryCall('deleteMessage', ['chat_id' => $r['chat_id'], 'message_id' => $r['message_id']]);
        }
        DB::run('DELETE FROM tg_delete_queue WHERE delete_at < ?', [now() - 172800]); // Telegram chỉ cho xoá tin < 48 giờ
        return count($rows);
    }

    /** Cuối webhook: chờ các tin hẹn xoá ngắn (≤ 20 giây) rồi xoá luôn */
    public static function finishRequest(): void
    {
        self::processDeletes();
        $deadline = time() + 20;
        while (self::$soonest && self::$soonest <= $deadline) {
            if (($w = self::$soonest - time()) > 0) sleep($w);
            self::$soonest = 0;
            self::processDeletes();
            $next = (int)DB::val('SELECT MIN(delete_at) FROM tg_delete_queue');
            if ($next && $next <= $deadline) self::$soonest = $next;
        }
    }

    public static function cleanup(): void
    {
        DB::run('DELETE FROM tg_messages WHERE created_at < ?', [now() - self::KEEP_DAYS * 86400]);
        foreach (glob(self::MEDIA_DIR . '/m_*') ?: [] as $f) if (filemtime($f) < now() - 7 * 86400) @unlink($f);
    }
}
