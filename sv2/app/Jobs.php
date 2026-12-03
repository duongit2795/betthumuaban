<?php
defined('APP') or exit;

/** Việc chạy nền (cron mỗi phút): tin hẹn giờ, nhắn riêng hàng loạt */
class Jobs
{
    const POST_DIR = DATA_DIR . '/sv2';

    // ================= Tin hẹn giờ =================
    /** Lần chạy tiếp theo */
    public static function nextRun(array $p, ?int $from = null): ?int
    {
        $from = $from ?? now();
        if ($p['mode'] === 'daily') {
            $times = array_filter(array_map('trim', explode(',', (string)$p['times'])), fn($t) => preg_match('/^\d{1,2}:\d{2}$/', $t));
            if (!$times) return null;
            $best = null;
            foreach ([0, 1] as $d) foreach ($times as $t) {
                $ts = strtotime(date('Y-m-d', $from + $d * 86400) . ' ' . $t);
                if ($ts > $from && ($best === null || $ts < $best)) $best = $ts;
            }
            return $best;
        }
        return $from + max(5, (int)$p['every_min']) * 60;
    }

    public static function sanitizePost(array $in): array
    {
        $groups = array_values(array_unique(array_map('intval', (array)($in['group_ids'] ?? []))));
        if (!$groups) fail('Chọn ít nhất 1 nhóm');
        $text = trim((string)($in['text'] ?? ''));
        if ($text === '' && empty($in['photo'])) fail('Nhập nội dung tin');
        $mode = ($in['mode'] ?? '') === 'daily' ? 'daily' : 'interval';
        $times = implode(',', array_filter(array_map(fn($t) => preg_match('/^(\d{1,2}):(\d{2})$/', trim($t), $m) && $m[1] < 24 && $m[2] < 60 ? sprintf('%02d:%02d', $m[1], $m[2]) : null, preg_split('/[\s,;]+/', (string)($in['times'] ?? '')))));
        if ($mode === 'daily' && !$times) fail('Nhập giờ gửi, VD 08:00, 20:30');
        $btns = [];
        foreach (preg_split('/\n/', (string)($in['buttons'] ?? '')) as $line) { // mỗi dòng: Tên nút | https://link  (nhiều nút 1 hàng: cách bằng ;;)
            $row = [];
            foreach (explode(';;', $line) as $b) {
                [$t, $u] = array_map('trim', array_pad(explode('|', $b, 2), 2, ''));
                if ($t !== '' && preg_match('~^(https?://|tg://)\S+$~', $u)) $row[] = ['text' => mb_substr($t, 0, 64), 'url' => $u];
            }
            if ($row) $btns[] = $row;
        }
        return ['title' => mb_substr(trim((string)($in['title'] ?? '')) ?: mb_substr(strip_tags($text), 0, 40), 0, 120), 'group_ids' => json_encode($groups), 'text' => mb_substr($text, 0, 4000),
            'buttons' => json_encode($btns, JSON_UNESCAPED_UNICODE), 'mode' => $mode, 'every_min' => max(5, min(10080, (int)($in['every_min'] ?? 60))), 'times' => $times,
            'pin' => !empty($in['pin']) ? 1 : 0, 'del_prev' => !empty($in['del_prev']) ? 1 : 0, 'silent' => !empty($in['silent']) ? 1 : 0, 'enabled' => !empty($in['enabled']) ? 1 : 0];
    }

    /** Gửi 1 tin hẹn giờ tới các nhóm. Trả về [số nhóm gửi được, lỗi cuối] */
    public static function sendPost(array $p): array
    {
        $last = json_decode((string)$p['last_msgs'], true) ?: [];
        $ok = 0; $err = null;
        $kb = json_decode((string)$p['buttons'], true) ?: [];
        foreach (json_decode((string)$p['group_ids'], true) ?: [] as $gid) {
            $g = Store::group((int)$gid);
            if (!$g || !$g['active']) continue;
            try {
                $api = Store::api($g);
                if ($p['del_prev'] && !empty($last[$gid])) $api->tryCall('deleteMessage', ['chat_id' => $g['chat_id'], 'message_id' => $last[$gid]]);
                $extra = ['disable_notification' => (bool)$p['silent']] + ($kb ? ['reply_markup' => ['inline_keyboard' => $kb]] : []);
                $photo = $p['photo'] ? self::POST_DIR . '/' . basename($p['photo']) : null;
                if ($photo && is_file($photo)) {
                    $r = $api->upload('sendPhoto', ['chat_id' => $g['chat_id'], 'caption' => mb_substr($p['text'], 0, 1024), 'parse_mode' => 'HTML'] + $extra, ['photo' => $photo]);
                } else {
                    $r = $api->send($g['chat_id'], $p['text'], $extra);
                }
                $last[$gid] = $r['message_id'] ?? null;
                if ($p['pin'] && !empty($r['message_id'])) $api->tryCall('pinChatMessage', ['chat_id' => $g['chat_id'], 'message_id' => $r['message_id'], 'disable_notification' => true]);
                $ok++;
            } catch (Throwable $e) {
                $err = $g['title'] . ': ' . $e->getMessage();
            }
        }
        DB::run('UPDATE sv2_posts SET last_msgs = ?, last_run = ?, runs = runs + 1, last_error = ? WHERE id = ?', [json_encode($last), now(), $err ? mb_substr($err, 0, 190) : null, $p['id']]);
        return [$ok, $err];
    }

    public static function runPosts(): int
    {
        $n = 0;
        foreach (DB::all('SELECT * FROM sv2_posts WHERE enabled = 1 AND next_run IS NOT NULL AND next_run <= ? ORDER BY next_run LIMIT 20', [now()]) as $p) {
            // Đặt lần sau trước khi gửi để không gửi trùng nếu 2 cron chạy chồng nhau
            if (!DB::run('UPDATE sv2_posts SET next_run = ? WHERE id = ? AND next_run = ?', [self::nextRun($p), $p['id'], $p['next_run']])) continue;
            self::sendPost($p);
            $n++;
        }
        return $n;
    }

    // ================= Nhắn riêng hàng loạt (người đã nhắn với bot) =================
    /** Người nhận được: thành viên các nhóm đã chọn, đã Start bot và chưa chặn bot */
    public static function dmRecipients(int $botId, array $groupIds): array
    {
        if (!$groupIds) return [];
        return array_column(DB::all('SELECT DISTINCT m.tg_user_id FROM tg_members m JOIN bot_starts b ON b.tg_user_id = m.tg_user_id AND b.bot_id = ? AND b.blocked = 0
            WHERE m.group_id IN (' . DB::in($groupIds) . ") AND m.is_bot = 0 AND m.status IN ('member','muted')", [$botId]), 'tg_user_id');
    }

    public static function dmCreate(int $botId, array $groupIds, string $text, string $by): int
    {
        $to = self::dmRecipients($botId, $groupIds);
        if (!$to) fail('Chưa có thành viên nào nhận được: thành viên cần nhắn /start cho bot trước');
        $id = DB::insert('sv2_dm', ['bot_id' => $botId, 'group_ids' => json_encode(array_map('intval', $groupIds)), 'text' => $text, 'total' => count($to), 'created_by' => $by, 'created_at' => now()]);
        foreach ($to as $u) DB::insert('sv2_dm_queue', ['dm_id' => $id, 'tg_user_id' => $u]);
        return $id;
    }

    /** Gửi trong tối đa $seconds giây, 25 tin / lượt song song */
    public static function runDm(int $seconds = 40): void
    {
        $end = microtime(true) + $seconds;
        foreach (DB::all("SELECT d.*, b.token FROM sv2_dm d JOIN tg_bots b ON b.id = d.bot_id WHERE d.status = 'sending' ORDER BY d.id") as $d) {
            $api = new Tg($d['token']);
            while (microtime(true) < $end) {
                $rows = DB::all("SELECT * FROM sv2_dm_queue WHERE dm_id = ? AND status = 'q' ORDER BY id LIMIT 25", [$d['id']]);
                if (!$rows) {
                    DB::run("UPDATE sv2_dm SET status = 'done', finished_at = ? WHERE id = ?", [now(), $d['id']]);
                    break;
                }
                DB::run('UPDATE sv2_dm_queue SET status = ? WHERE id IN (' . DB::in(array_column($rows, 'id')) . ')', ['s']); // nhận việc
                $res = $api->multi('sendMessage', array_map(fn($r) => ['chat_id' => $r['tg_user_id'], 'text' => $d['text'], 'parse_mode' => 'HTML', 'link_preview_options' => ['is_disabled' => true]], $rows));
                $sent = 0; $failed = 0; $retry = 0;
                foreach ($rows as $i => $r) {
                    $x = $res[$i];
                    if ($x['ok']) { $sent++; continue; }
                    if ((int)$x['code'] === 429) { DB::run("UPDATE sv2_dm_queue SET status = 'q' WHERE id = ?", [$r['id']]); $retry = max($retry, (int)($x['retry'] ?? 3)); continue; }
                    $failed++;
                    DB::run("UPDATE sv2_dm_queue SET status = 'f' WHERE id = ?", [$r['id']]);
                    if ((int)$x['code'] === 403) DB::run('UPDATE bot_starts SET blocked = 1, updated_at = ? WHERE bot_id = ? AND tg_user_id = ?', [now(), $d['bot_id'], $r['tg_user_id']]);
                }
                DB::run('UPDATE sv2_dm SET sent = sent + ?, failed = failed + ? WHERE id = ?', [$sent, $failed, $d['id']]);
                if ($retry) { if (microtime(true) + $retry > $end) return; sleep($retry); }
                else usleep(1100000); // ~25 tin / giây (giới hạn Telegram ~30)
            }
            if (microtime(true) >= $end) return;
        }
    }
}
