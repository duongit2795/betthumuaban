<?php
defined('APP') or exit;

/**
 * Xác nhận 2 lớp cho hành động xử phạt của lệnh tự tạo (cảnh cáo / cấm chat / đuổi / cấm).
 * Thay vì xử lý ngay, bot gửi hồ sơ người bị xử lý + 10 tin nhắn gần nhất cho người kích hoạt
 * (chat riêng; chưa Start bot thì gửi trong nhóm) kèm nút ✅ Xác nhận / ❌ Huỷ.
 * Chỉ người kích hoạt hoặc quản trị viên nhóm bấm được. Yêu cầu hết hạn sau 24 giờ.
 */
class ModConfirm
{
    const ACTIONS = ['warn', 'mute', 'kick', 'ban'];
    const TTL = 86400;
    const LABEL = ['warn' => ['⚠️', 'CẢNH CÁO', 'Cảnh cáo'], 'mute' => ['🔇', 'CẤM CHAT', 'Cấm chat'], 'kick' => ['👢', 'ĐUỔI', 'Đuổi'], 'ban' => ['⛔', 'CẤM KHỎI NHÓM', 'Cấm']];

    /** Tạo yêu cầu xác nhận và gửi cho người kích hoạt. Trả về true nếu đã gửi được. */
    public static function request(Telegram $api, array $group, array $subject, array $action, array $actorMember, string $actor, ?array $evidence, array $msg): bool
    {
        $type = $action['type'];
        $id = DB::insert('mod_confirms', [
            'group_id' => (int)$group['id'],
            'target_tg_id' => $subject['tg_user_id'],
            'actor_tg_id' => $actorMember['tg_user_id'],
            'action' => $type,
            'payload' => json_encode(['actor' => $actor, 'reason' => (string)($action['reason'] ?? ''), 'minutes' => $action['minutes'] ?? null, 'evidence' => $evidence], JSON_UNESCAPED_UNICODE),
            'status' => 'pending',
            'created_at' => now(),
        ]);
        $text = self::card($group, $subject, $type, $action, $evidence, $actorMember);
        $kb = ['inline_keyboard' => [[
            ['text' => '✅ Xác nhận ' . mb_strtolower(self::LABEL[$type][2]), 'callback_data' => "mc:ok:$id"],
            ['text' => '❌ Huỷ', 'callback_data' => "mc:no:$id"],
        ]]];
        // Lớp 1: gửi riêng cho người kích hoạt
        $res = $api->trySend($actorMember['tg_user_id'], $text, ['reply_markup' => $kb, 'link_preview_options' => ['is_disabled' => true]]);
        $where = 'dm';
        if (empty($res['message_id'])) {
            // Chưa Start bot: gửi trong nhóm, nhắc người kích hoạt
            $extra = ['reply_markup' => $kb, 'link_preview_options' => ['is_disabled' => true]];
            if (isset($msg['message_thread_id']) && !empty($msg['is_topic_message'])) $extra['message_thread_id'] = $msg['message_thread_id'];
            $res = $api->trySend($group['chat_id'], Repo::mention($actorMember) . " cần xác nhận:\n\n" . $text, $extra);
            $where = 'group';
        }
        if (empty($res['message_id'])) {
            DB::run("UPDATE mod_confirms SET status = 'failed' WHERE id = ?", [$id]);
            return false;
        }
        DB::run('UPDATE mod_confirms SET chat_id = ?, message_id = ? WHERE id = ?', [$res['chat']['id'] ?? ($where === 'dm' ? $actorMember['tg_user_id'] : $group['chat_id']), $res['message_id'], $id]);
        return true;
    }

    /** Nội dung thẻ thông tin người bị xử lý */
    public static function card(array $group, array $m, string $type, array $action, ?array $ev, array $actorMember): string
    {
        [$ico, $title] = self::LABEL[$type];
        $m = Repo::member((int)$group['id'], $m['tg_user_id']) ?: $m;
        $gid = (int)$group['id'];
        $rank = 1 + (int)DB::val('SELECT COUNT(*) FROM tg_members WHERE group_id = ? AND is_bot = 0 AND points > ?', [$gid, (int)$m['points']]);
        $limit = (int)(Repo::settings($group)['warn_limit'] ?? 3);
        $date = fn($t) => $t ? date('H:i d/m/Y', (int)$t) : '—';
        $counts = [];
        foreach (DB::all("SELECT action, COUNT(*) AS n FROM app_logs WHERE target_tg_id = ? AND action IN ('warn','mute','kick','ban') GROUP BY action", [$m['tg_user_id']]) as $r) $counts[$r['action']] = (int)$r['n'];
        $hist = implode(' · ', array_filter([
            !empty($counts['warn']) ? "⚠️ {$counts['warn']} cảnh cáo" : null, !empty($counts['mute']) ? "🔇 {$counts['mute']} cấm chat" : null,
            !empty($counts['kick']) ? "👢 {$counts['kick']} đuổi" : null, !empty($counts['ban']) ? "⛔ {$counts['ban']} cấm" : null,
        ])) ?: 'Chưa từng bị xử lý';
        $vip = Vip::until($m['tg_user_id'], Space::ofGroupId($gid));
        $web = DB::get('SELECT username FROM app_users WHERE tg_user_id = ?', [$m['tg_user_id']]);

        $t = "$ico <b>XÁC NHẬN $title</b>\n👥 " . tg_esc($group['title']) . "\n\n"
            . '👤 <b>' . tg_esc(Repo::name($m)) . '</b>' . (!empty($m['username']) ? ' · @' . tg_esc($m['username']) : '') . "\n"
            . "🆔 <code>{$m['tg_user_id']}</code>" . (!empty($m['tag']) ? ' · 🏷 ' . tg_esc($m['tag']) : '') . ($vip && $vip > now() ? ' · 👑 VIP' : '') . "\n"
            . '⭐ Điểm: <b>' . number_format((int)$m['points'], 0, ',', '.') . "</b> (hạng #$rank) · 💬 " . number_format((int)$m['messages'], 0, ',', '.') . " tin\n"
            . "⚠️ Cảnh cáo hiện tại: {$m['warns']}/$limit\n"
            . '📥 Vào nhóm: ' . $date($m['joined_at'] ?? null) . ' · 🕒 Hoạt động: ' . $date($m['last_active'] ?? null) . "\n"
            . ($web ? '🌐 Tài khoản web: ' . tg_esc($web['username']) . "\n" : '')
            . "📜 Lịch sử: $hist\n";
        if ($type === 'mute') $t .= '⏱ Thời hạn: ' . Moderation::duration((int)($action['minutes'] ?? 60)) . "\n";
        if (!empty($action['reason'])) $t .= '📝 Lý do: ' . tg_esc($action['reason']) . "\n";
        if ($ev && (($ev['text'] ?? '') !== '' || !empty($ev['media']))) {
            $t .= "\n💬 <b>Tin nhắn bị xét:</b>\n<blockquote>" . tg_esc(mb_substr(trim(($ev['media'] && ($ev['kind'] ?? '') !== 'text' ? $ev['media'] . ' ' : '') . ($ev['text'] !== $ev['media'] ? $ev['text'] : '')), 0, 300)) . '</blockquote>';
        }
        $rows = DB::all('SELECT * FROM tg_messages WHERE group_id = ? AND tg_user_id = ? ORDER BY created_at DESC, id DESC LIMIT 10', [$gid, $m['tg_user_id']]);
        $t .= "\n🗂 <b>10 tin gần nhất</b>" . ($rows ? '' : ': chưa có (bot chỉ lưu tin từ khi được thêm vào nhóm)') . "\n";
        $lines = [];
        foreach (array_reverse($rows) as $r) {
            $body = trim(($r['kind'] !== 'text' && $r['media'] ? $r['media'] . ' ' : '') . ($r['text'] !== $r['media'] ? (string)$r['text'] : ''));
            $body = preg_replace('/\s+/u', ' ', $body);
            $lines[] = '• <i>' . date('H:i d/m', (int)$r['created_at']) . '</i> ' . ($r['deleted'] ? '🗑 ' : '') . tg_esc(mb_strlen($body) > 120 ? mb_substr($body, 0, 120) . '…' : $body);
        }
        $t .= implode("\n", $lines);
        $t .= "\n\n👮 Yêu cầu bởi: " . tg_esc(Repo::name($actorMember)) . "\n⏳ Hết hạn sau 24 giờ nếu không xác nhận.";
        return mb_substr($t, 0, 4000);
    }

    /** Bấm nút ✅ / ❌ */
    public static function onCallback(Telegram $api, array $cb): bool
    {
        if (!preg_match('/^mc:(ok|no):(\d+)$/', (string)($cb['data'] ?? ''), $mm)) return false;
        $answer = fn(string $t, bool $alert = false) => $api->tryCall('answerCallbackQuery', ['callback_query_id' => $cb['id'], 'text' => $t, 'show_alert' => $alert]);
        $c = DB::get('SELECT * FROM mod_confirms WHERE id = ?', [(int)$mm[2]]);
        if (!$c) { $answer('Không tìm thấy yêu cầu', true); return true; }
        $group = Repo::group((int)$c['group_id']);
        if (!$group) { $answer('Nhóm không còn tồn tại', true); return true; }
        $from = $cb['from'];
        $isActor = (string)$from['id'] === (string)$c['actor_tg_id'];
        if (!$isActor && !in_array((int)$from['id'], array_map('intval', Repo::tgAdmins($group, $api)), true)) {
            $answer('Chỉ người yêu cầu hoặc quản trị viên nhóm mới xác nhận được', true);
            return true;
        }
        $chat = $cb['message']['chat']['id'] ?? null;
        $mid = $cb['message']['message_id'] ?? null;
        $finish = function (string $line) use ($api, $chat, $mid, $c) {
            if (!$chat || !$mid) return;
            $api->tryCall('editMessageReplyMarkup', ['chat_id' => $chat, 'message_id' => $mid, 'reply_markup' => ['inline_keyboard' => []]]);
            $api->trySend($chat, $line, ['reply_parameters' => ['message_id' => $mid, 'allow_sending_without_reply' => true]]);
        };
        if ($c['status'] !== 'pending') { $answer('Yêu cầu này đã được xử lý rồi'); $finish('ℹ️ Yêu cầu đã được xử lý trước đó.'); return true; }
        $who = trim(($from['first_name'] ?? '') . ' ' . ($from['last_name'] ?? '')) ?: (string)$from['id'];
        if (now() - (int)$c['created_at'] > self::TTL) {
            DB::run("UPDATE mod_confirms SET status = 'expired', decided_at = ? WHERE id = ?", [now(), $c['id']]);
            $answer('Yêu cầu đã hết hạn (quá 24 giờ)', true);
            $finish('⌛ Yêu cầu đã hết hạn, không xử lý.');
            return true;
        }
        // Chống bấm 2 lần cùng lúc
        if (!DB::run("UPDATE mod_confirms SET status = ?, decided_at = ?, decided_by = ? WHERE id = ? AND status = 'pending'", [$mm[1] === 'ok' ? 'confirmed' : 'cancelled', now(), $from['id'], $c['id']])) {
            $answer('Yêu cầu này đã được xử lý rồi');
            return true;
        }
        $p = json_decode((string)$c['payload'], true) ?: [];
        $target = Repo::member((int)$group['id'], $c['target_tg_id']) ?: ['tg_user_id' => $c['target_tg_id'], 'first_name' => (string)$c['target_tg_id']];
        $label = self::LABEL[$c['action']][2] ?? $c['action'];
        if ($mm[1] === 'no') {
            Repo::log((int)$group['id'], $who . ' (Telegram)', 'mod_cancel', $target, 'Huỷ ' . mb_strtolower($label) . ' (xác nhận 2 lớp)', ['source' => 'telegram', 'actor_tg_id' => $from['id']]);
            $answer('Đã huỷ, không xử lý');
            $finish('❌ ' . tg_esc($who) . ' đã <b>huỷ</b>: không ' . mb_strtolower($label) . ' ' . tg_esc(Repo::name($target)) . '.');
            return true;
        }
        try {
            Moderation::perform($c['action'], $group, [
                'tgUserId' => $c['target_tg_id'],
                'actor' => ($p['actor'] ?? 'Lệnh tự tạo') . ' · xác nhận bởi ' . $who,
                'actorTgId' => $from['id'],
                'source' => 'rule',
                'evidence' => $p['evidence'] ?? null,
                'reason' => (string)($p['reason'] ?? ''),
                'minutes' => $p['minutes'] ?? null,
            ]);
        } catch (Throwable $e) {
            DB::run("UPDATE mod_confirms SET status = 'pending', decided_at = NULL, decided_by = NULL WHERE id = ?", [$c['id']]);
            $answer('Lỗi: ' . mb_substr($e->getMessage(), 0, 150), true);
            return true;
        }
        $answer('Đã ' . mb_strtolower($label));
        $finish('✅ ' . tg_esc($who) . ' đã <b>xác nhận ' . mb_strtolower($label) . '</b> ' . tg_esc(Repo::name($target)) . '.');
        return true;
    }
}
