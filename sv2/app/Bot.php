<?php
defined('APP') or exit;

/** Xử lý update Telegram (webhook) */
class Bot
{
    /** Lệnh có sẵn: tên => [phạm vi, mô tả, cú pháp] */
    const COMMANDS = [
        'help' => ['member', 'Danh sách lệnh', '/help'],
        'rules' => ['member', 'Nội quy nhóm', '/rules'],
        'me' => ['member', 'Điểm & thông tin của bạn', '/me'],
        'top' => ['member', 'Bảng xếp hạng điểm', '/top'],
        'diemdanh' => ['member', 'Điểm danh nhận điểm mỗi ngày', '/diemdanh'],
        'admins' => ['member', 'Gọi quản trị viên', '/admins [nội dung]'],
        'id' => ['member', 'Xem ID', '/id'],
        'warn' => ['admin', 'Cảnh cáo', '/warn [lý do]'],
        'unwarn' => ['admin', 'Gỡ 1 cảnh cáo', '/unwarn'],
        'mute' => ['admin', 'Cấm chat', '/mute [30m|2h|1d] [lý do]'],
        'unmute' => ['admin', 'Bỏ cấm chat', '/unmute'],
        'kick' => ['admin', 'Đuổi khỏi nhóm', '/kick [lý do]'],
        'ban' => ['admin', 'Cấm khỏi nhóm', '/ban [lý do]'],
        'unban' => ['admin', 'Gỡ cấm', '/unban @username|ID'],
        'addpoints' => ['admin', 'Cộng / trừ điểm', '/addpoints 10 [lý do]'],
        'del' => ['admin', 'Xoá tin được reply', '/del'],
        'pin' => ['admin', 'Ghim tin được reply', '/pin'],
        'unpin' => ['admin', 'Bỏ ghim tin được reply', '/unpin'],
        'setrules' => ['admin', 'Đặt nội quy', '/setrules nội dung'],
        'reload' => ['admin', 'Làm mới danh sách admin', '/reload'],
    ];
    const HIT_JOIN = -8;
    const HIT_ADMINS = -5;

    private array $bot;
    private Tg $api;
    private int $me;

    public function __construct(array $bot)
    {
        $this->bot = $bot;
        $this->api = new Tg($bot['token']);
        $this->me = (int)($bot['tg_bot_id'] ?: explode(':', $bot['token'])[0]);
        $this->bot['tg_bot_id'] = $this->me;
    }

    public function handle(array $u): void
    {
        if (isset($u['message'])) $this->onMessage($u['message']);
        elseif (isset($u['edited_message'])) $this->onMessage($u['edited_message'], true);
        elseif (isset($u['callback_query'])) $this->onCallback($u['callback_query']);
        elseif (isset($u['chat_member'])) $this->onChatMember($u['chat_member']);
        elseif (isset($u['my_chat_member'])) $this->onMyChatMember($u['my_chat_member']);
        elseif (isset($u['chat_join_request']) && $this->isGroup($u['chat_join_request']['chat'])) {
            Guard::joinRequest($this->api, Store::upsertGroup($u['chat_join_request']['chat'], (int)$this->bot['id']), $u['chat_join_request']);
        }
    }

    private function isGroup(array $chat): bool { return in_array($chat['type'] ?? '', ['group', 'supergroup'], true); }

    public function isAdmin(array $g, int $uid): bool
    {
        return in_array($uid, Store::admins($g, $this->api), false);
    }

    private function reply(array $msg, string $text, array $extra = []): ?array
    {
        return $this->api->trySend($msg['chat']['id'], $text, ['reply_parameters' => ['message_id' => $msg['message_id'], 'allow_sending_without_reply' => true]] + $extra);
    }

    private function del($chat, $mid, ?string $note = null): void
    {
        $this->api->tryCall('deleteMessage', ['chat_id' => $chat, 'message_id' => $mid]);
        if ($note) Chat::markDeleted($chat, $mid, $note);
    }

    // ---------- Bot được thêm / bị xoá; người dùng chặn bot ----------
    private function onMyChatMember(array $cm): void
    {
        $chat = $cm['chat'];
        $st = (string)($cm['new_chat_member']['status'] ?? '');
        if (($chat['type'] ?? '') === 'private') {
            $this->seen($chat['id'], in_array($st, ['kicked', 'left'], true));
            return;
        }
        if (!$this->isGroup($chat)) return;
        $g = Store::upsertGroup($chat, (int)$this->bot['id']);
        $actor = trim(($cm['from']['first_name'] ?? '') . ' ' . ($cm['from']['last_name'] ?? ''));
        if (in_array($st, ['left', 'kicked'], true)) {
            DB::run('UPDATE tg_groups SET active = 0, bot_is_admin = 0 WHERE id = ?', [$g['id']]);
            Store::log((int)$g['id'], $actor, 'bot_removed', null, 'Bot bị xoá khỏi nhóm');
            return;
        }
        DB::run('UPDATE tg_groups SET active = 1, bot_is_admin = ? WHERE id = ?', [$st === 'administrator' ? 1 : 0, $g['id']]);
        if (in_array($cm['old_chat_member']['status'] ?? '', ['left', 'kicked', ''], true)) {
            Store::log((int)$g['id'], $actor, 'bot_added', null, 'Bot được thêm vào nhóm');
            if ($n = $this->api->tryCall('getChatMemberCount', ['chat_id' => $chat['id']])) DB::run('UPDATE tg_groups SET member_count = ? WHERE id = ?', [$n, $g['id']]);
            $this->api->trySend($chat['id'], "🤖 Xin chào! Hãy cấp quyền <b>Quản trị viên</b> (xoá tin, cấm thành viên) để tôi quản lý nhóm.\nGõ /help để xem lệnh.");
        }
        Store::admins(Store::group((int)$g['id']), $this->api, true);
    }

    /** Người dùng đã nhắn riêng cho bot → nhận được tin nhắn riêng hàng loạt */
    private function seen($uid, bool $blocked = false): void
    {
        $bid = (int)$this->bot['id'];
        if (!DB::run('UPDATE bot_starts SET blocked = ?, updated_at = ? WHERE bot_id = ? AND tg_user_id = ?', [$blocked ? 1 : 0, now(), $bid, $uid])) {
            try { DB::insert('bot_starts', ['bot_id' => $bid, 'tg_user_id' => $uid, 'started_at' => now(), 'blocked' => $blocked ? 1 : 0, 'updated_at' => now()]); } catch (Throwable $e) {}
        }
    }

    // ---------- Trạng thái thành viên (bot là admin mới nhận) ----------
    private function onChatMember(array $cm): void
    {
        if (!$this->isGroup($cm['chat'])) return;
        $g = Store::upsertGroup($cm['chat'], (int)$this->bot['id']);
        $user = $cm['new_chat_member']['user'];
        $nm = $cm['new_chat_member'];
        $st = $nm['status'] ?? '';
        $m = Store::upsertMember((int)$g['id'], $user);
        if ($st === 'restricted') {
            $new = empty($nm['is_member']) ? 'left' : (empty($nm['can_send_messages']) ? 'muted' : 'member');
            DB::run('UPDATE tg_members SET status = ?, muted_until = ? WHERE id = ?', [$new, $new === 'muted' ? ((int)($nm['until_date'] ?? 0) ?: null) : null, $m['id']]);
        } elseif ($map = ['kicked' => 'banned', 'left' => 'left', 'member' => 'member', 'administrator' => 'member', 'creator' => 'member'][$st] ?? null) {
            DB::run('UPDATE tg_members SET status = ? WHERE id = ?', [$map, $m['id']]);
        }
        $isAdm = in_array($st, ['administrator', 'creator'], true);
        DB::run('UPDATE tg_members SET is_admin = ? WHERE id = ?', [$isAdm ? 1 : 0, $m['id']]);
        if ($isAdm || in_array($cm['old_chat_member']['status'] ?? '', ['administrator', 'creator'], true)) DB::run('UPDATE tg_groups SET admins_at = 0 WHERE id = ?', [$g['id']]);
        $old = $cm['old_chat_member'];
        $wasOut = in_array($old['status'] ?? '', ['left', 'kicked'], true) || (($old['status'] ?? '') === 'restricted' && empty($old['is_member']));
        $isIn = $st === 'member' || ($st === 'restricted' && !empty($nm['is_member']));
        if ($wasOut && $isIn && empty($user['is_bot'])) {
            $by = (int)($cm['from']['id'] ?? 0);
            $this->joined($g, $user, $by && $by != $user['id'] ? $by : null);
        } elseif (in_array($st, ['left', 'kicked'], true)) {
            Guard::captchaLeft($g, $user['id'], $this->api);
        }
    }

    /** Thành viên vào nhóm (từ tin hệ thống hoặc chat_member — chỉ xử lý 1 lần). Trả về: 'name' | 'hold' | 'ok' | 'dup' */
    private function joined(array $g, array $u, ?int $addedBy): string
    {
        $gid = (int)$g['id'];
        if (!Store::cooldown(self::HIT_JOIN, $gid, $u['id'], 60)) return 'dup';
        $s = Store::settings($g);
        $m = Store::upsertMember($gid, $u, ['status' => 'member', 'joined' => true]);
        if ($m['status'] === 'left') DB::run("UPDATE tg_members SET status = 'member' WHERE id = ?", [$m['id']]);
        Store::stat($gid, 'joins');
        Store::log($gid, 'Telegram', 'join', $m);
        DB::run('UPDATE tg_groups SET member_count = member_count + 1 WHERE id = ?', [$gid]);
        $isAdm = fn(int $id) => $this->isAdmin($g, $id);
        if (Guard::nameCheck($this->api, $g, $u, $isAdm((int)$u['id']), 'join')) return 'name';
        if (Guard::raidJoin($this->api, $g, $u, $isAdm((int)$u['id']))) return 'hold';
        if ($s['points_per_join'] > 0 && $addedBy) {
            $inv = Store::member($gid, $addedBy);
            if ($inv) DB::run('UPDATE tg_members SET points = points + ? WHERE id = ?', [$s['points_per_join'], $inv['id']]);
        }
        if (Guard::captchaStart($this->api, $g, $u, $addedBy, $isAdm)) return 'hold';
        $this->welcome($g, $m);
        Guard::usernameCheck($this->api, (int)$this->bot['id'], $g, $u, null, false);
        return 'ok';
    }

    private function welcome(array $g, array $m): void
    {
        $s = Store::settings($g);
        if (!$s['welcome_enabled'] || !empty($m['is_bot'])) return;
        $r = $this->api->trySend($g['chat_id'], Store::tpl($s['welcome_text'], $m, $g));
        if (!empty($r['message_id']) && $s['welcome_autodel'] > 0) Chat::delLater($this->api, (int)$this->bot['id'], $g['chat_id'], [$r['message_id']], (int)$s['welcome_autodel']);
    }

    // ---------- Nút bấm ----------
    private function onCallback(array $cb): void
    {
        if ($cap = Guard::captchaCallback($this->api, $cb)) {
            [$res, $g, $m] = $cap;
            if ($res === 'pass' && $g && $m) {
                $this->welcome($g, $m);
                Guard::usernameCheck($this->api, (int)$this->bot['id'], $g, ['id' => (int)$m['tg_user_id'], 'username' => $m['username'], 'first_name' => $m['first_name']], null, false);
            }
            return;
        }
        if (Guard::usernameCallback($this->api, $cb)) return;
        $this->api->tryCall('answerCallbackQuery', ['callback_query_id' => $cb['id']]);
    }

    // ---------- Tin nhắn ----------
    private function onMessage(array $msg, bool $edited = false): void
    {
        $chat = $msg['chat'];
        if (($chat['type'] ?? '') === 'private') { if (!$edited) $this->onPrivate($msg); return; }
        if (!$this->isGroup($chat)) return;
        if (isset($msg['migrate_to_chat_id'])) {
            DB::run('UPDATE tg_groups SET chat_id = ?, type = ? WHERE chat_id = ?', [$msg['migrate_to_chat_id'], 'supergroup', $chat['id']]);
            return;
        }
        if (isset($msg['migrate_from_chat_id'])) return;
        $g = Store::upsertGroup($chat, (int)$this->bot['id']);
        $gid = (int)$g['id'];
        $s = Store::settings($g);

        // Lịch sử chat trên web
        if ($edited) Chat::edited($msg);
        elseif (!empty($msg['new_chat_members'])) {
            $names = implode(', ', array_map(fn($u) => trim(($u['first_name'] ?? '') . ' ' . ($u['last_name'] ?? '')), $msg['new_chat_members']));
            Chat::store($msg, $gid, 'service', '➕ ' . $names . ' đã tham gia nhóm');
        } elseif (!empty($msg['left_chat_member'])) {
            Chat::store($msg, $gid, 'service', '➖ ' . trim(($msg['left_chat_member']['first_name'] ?? '') . ' ' . ($msg['left_chat_member']['last_name'] ?? '')) . ' đã rời nhóm');
        } elseif (isset($msg['pinned_message'])) Chat::markPinned($chat['id'], $msg['pinned_message']['message_id']);
        else Chat::store($msg, $gid);

        if (!empty($msg['new_chat_members'])) {
            $hold = false;
            foreach ($msg['new_chat_members'] as $u) {
                if ($u['id'] == $this->me || !empty($u['is_bot'])) continue;
                $by = !empty($msg['from']) && $msg['from']['id'] != $u['id'] ? (int)$msg['from']['id'] : null;
                $r = $this->joined($g, $u, $by);
                if ($r === 'name' && Store::feature('name_guard', $g)['delete_msg']) $hold = true;
                if ($r === 'hold' && Store::feature('captcha', $g)['delete_join']) $hold = true;
            }
            if ($s['delete_service_messages'] || $hold) $this->del($chat['id'], $msg['message_id']);
            return;
        }
        if (!empty($msg['left_chat_member'])) {
            $u = $msg['left_chat_member'];
            Guard::captchaLeft($g, $u['id'], $this->api);
            if ($s['delete_service_messages']) $this->del($chat['id'], $msg['message_id']);
            if ($u['id'] == $this->me) return;
            $m = Store::upsertMember($gid, $u);
            if ($m['status'] !== 'banned') DB::run("UPDATE tg_members SET status = 'left' WHERE id = ?", [$m['id']]);
            DB::run('UPDATE tg_groups SET member_count = CASE WHEN member_count > 0 THEN member_count - 1 ELSE 0 END WHERE id = ?', [$gid]);
            Store::stat($gid, 'leaves');
            Store::log($gid, 'Telegram', 'leave', $m);
            if ($s['goodbye_enabled'] && empty($u['is_bot'])) $this->api->trySend($chat['id'], Store::tpl($s['goodbye_text'], $m, $g));
            return;
        }
        if (isset($msg['new_chat_title']) || isset($msg['pinned_message']) || isset($msg['new_chat_photo'])) return;
        if (empty($msg['from']) || !empty($msg['is_automatic_forward'])) return;

        $from = $msg['from'];
        $anon = isset($msg['sender_chat']) && $msg['sender_chat']['id'] == $chat['id'];
        $m = Store::upsertMember($gid, $from);
        $isAdmin = $anon || $this->isAdmin($g, (int)$from['id']);
        $text = (string)($msg['text'] ?? $msg['caption'] ?? '');
        $human = empty($from['is_bot']) && empty($msg['sender_chat']);

        // 1. Bộ lọc vi phạm
        if (!($isAdmin && $s['admins_exempt']) && empty($from['is_bot']) && ($why = $this->violation($msg, $s, $text))) {
            $this->del($chat['id'], $msg['message_id'], $why);
            $ev = Store::evidence($msg);
            Store::log($gid, 'Bot', 'delete', $m, $why, ['source' => 'bot', 'link' => Store::link($g, $msg['message_id'])], $ev);
            if ($s['violation_warn']) {
                try { Mod::run('warn', $g, ['tgUserId' => $from['id'], 'actor' => 'Bot', 'source' => 'bot', 'reason' => $why, 'evidence' => $ev, 'api' => $this->api]); } catch (Throwable $e) {}
            } elseif (Store::cooldown(-2, $gid, $from['id'], 30)) {
                $r = $this->api->trySend($chat['id'], '🚫 ' . Store::mention($m) . ' — ' . tg_esc($why));
                if (!empty($r['message_id'])) Chat::delLater($this->api, (int)$this->bot['id'], $chat['id'], [$r['message_id']], 30);
            }
            return;
        }
        if ($edited) return;

        // 2. Tên / username / điểm tối thiểu gửi media
        if ($human && Guard::nameCheck($this->api, $g, $from, $isAdmin, 'message', $msg)) return;
        if ($human && Guard::usernameCheck($this->api, (int)$this->bot['id'], $g, $from, $msg, $isAdmin)) return;
        if ($human && !$isAdmin && Guard::mediaGate($this->api, (int)$this->bot['id'], $g, $s, $msg, $m)) return;

        // 3. Chống spam (flood)
        $t = now();
        if ($s['anti_flood'] && !$isAdmin && $human && $s['flood_limit'] > 0) {
            if ($t - (int)$m['flood_start'] > max(1, $s['flood_seconds'])) DB::run('UPDATE tg_members SET flood_start = ?, flood_count = 1 WHERE id = ?', [$t, $m['id']]);
            else {
                $cnt = (int)$m['flood_count'] + 1;
                DB::run('UPDATE tg_members SET flood_count = ? WHERE id = ?', [$cnt, $m['id']]);
                if ($cnt > $s['flood_limit']) {
                    $this->del($chat['id'], $msg['message_id'], 'Spam');
                    if ($m['status'] !== 'muted') {
                        DB::run('UPDATE tg_members SET flood_count = 0 WHERE id = ?', [$m['id']]);
                        try { Mod::run('mute', $g, ['tgUserId' => $from['id'], 'actor' => 'Bot', 'source' => 'bot', 'reason' => "Spam: hơn {$s['flood_limit']} tin trong {$s['flood_seconds']} giây", 'evidence' => Store::evidence($msg), 'api' => $this->api]); } catch (Throwable $e) {}
                    }
                    return;
                }
            }
        }

        // 4. Gọi admin bằng @admin
        if (!$isAdmin && !str_starts_with($text, '/') && preg_match('/(^|[^\w@])@admins?(?![\w])/iu', $text)) $this->callAdmins($g, $msg, $m, $text);

        // 5. Lệnh tự tạo / trả lời tự động
        $isCmd = str_starts_with($text, '/');
        $flags = $s['commands_enabled'] ? Rules::run($this->api, $this->bot, $g, $msg, $m, $isAdmin, $text, fn(int $id) => $this->isAdmin($g, $id)) : 0;

        // 6. Đóng dấu ảnh
        if (!($flags & Rules::DELETED) && (!empty($msg['photo']) || !empty($msg['document']))) {
            if (Mark::handle($this->api, $g, $msg, $m, $isAdmin)) $flags |= Rules::DELETED;
        }

        // 7. Đếm tin & điểm
        if (!($flags & Rules::DELETED)) {
            $m = DB::get('SELECT * FROM tg_members WHERE id = ?', [$m['id']]);
            $upd = ['messages' => (int)$m['messages'] + 1, 'last_active' => $t];
            $media = (bool)array_intersect(array_keys($msg), ['photo', 'video', 'voice', 'audio', 'document', 'sticker', 'animation', 'video_note']);
            if ($s['points_enabled'] && !$isCmd && $human && (mb_strlen(trim($text)) >= $s['points_min_length'] || $media) && $t - (int)$m['last_point_at'] >= $s['points_cooldown']) {
                $upd['points'] = (int)$m['points'] + (int)$s['points_per_message'];
                $upd['last_point_at'] = $t;
            }
            if ($m['status'] === 'left') $upd['status'] = 'member';
            DB::update('tg_members', $upd, 'id = ?', [$m['id']]);
            Store::stat($gid, 'messages');
        }

        // 8. Lệnh có sẵn
        if ($isCmd && $s['commands_enabled'] && !($flags & Rules::HANDLED)) $this->command($g, $s, $msg, Store::member($gid, $from['id']), $isAdmin, $text);
    }

    private function violation(array $msg, array $s, string $text): ?string
    {
        foreach ($s['banned_words'] as $w) if ($w !== '' && $text !== '' && mb_stripos($text, $w) !== false) return 'Chứa từ cấm';
        if ($s['anti_forward'] && (isset($msg['forward_origin']) || isset($msg['forward_from']) || isset($msg['forward_from_chat']))) return 'Không được chuyển tiếp tin nhắn';
        if ($s['anti_link']) {
            $links = [];
            foreach (array_merge($msg['entities'] ?? [], $msg['caption_entities'] ?? []) as $en) {
                if ($en['type'] === 'text_link') $links[] = $en['url'];
                if ($en['type'] === 'url') $links[] = mb_substr($text, $en['offset'], $en['length']);
            }
            if (preg_match_all('~(https?://\S+|www\.\S+|t\.me/\S+|telegram\.me/\S+)~iu', $text, $mm)) $links = array_merge($links, $mm[0]);
            foreach ($links as $l) {
                $ok = false;
                foreach ($s['link_whitelist'] as $wl) if ($wl !== '' && stripos($l, $wl) !== false) { $ok = true; break; }
                if (!$ok) return 'Không được gửi link';
            }
        }
        foreach (['lock_photo' => [['photo'], 'ảnh'], 'lock_video' => [['video', 'video_note'], 'video'], 'lock_sticker' => [['sticker'], 'sticker'],
            'lock_gif' => [['animation'], 'GIF'], 'lock_voice' => [['voice', 'audio'], 'âm thanh'], 'lock_poll' => [['poll'], 'bình chọn']] as $k => [$keys, $label]) {
            if ($s[$k] && array_intersect($keys, array_keys($msg))) return "Nhóm đang khoá $label";
        }
        if ($s['lock_document'] && isset($msg['document']) && !isset($msg['animation'])) return 'Nhóm đang khoá tệp tin';
        return null;
    }

    private function callAdmins(array $g, array $msg, array $m, string $note): void
    {
        if (!Store::cooldown(self::HIT_ADMINS, (int)$g['id'], 0, 60)) return;
        $tags = [];
        foreach (DB::all('SELECT * FROM tg_members WHERE group_id = ? AND is_admin = 1 AND is_bot = 0 LIMIT 15', [$g['id']]) as $a) $tags[] = Store::mention($a);
        $note = trim(preg_replace('/(^|\s)(\/admins(@\w+)?|@admins?)(?![\w])/iu', ' ', $note));
        $this->reply($msg, '🚨 ' . Store::mention($m) . ' cần hỗ trợ' . ($note !== '' ? ': ' . tg_esc(mb_substr($note, 0, 200)) : '') . "\n" . ($tags ? implode(' ', $tags) : 'Quản trị viên'));
        Store::log((int)$g['id'], Store::name($m), 'call_admin', $m, $note !== '' ? $note : 'Gọi admin');
    }

    // ---------- Lệnh có sẵn ----------
    private function command(array $g, array $s, array $msg, array $m, bool $isAdmin, string $text): void
    {
        if (!preg_match('~^/([a-zA-Z0-9_]+)(?:@([a-zA-Z0-9_]+))?(?:\s+(.*))?$~s', $text, $mm)) return;
        if (!empty($mm[2]) && strcasecmp($mm[2], (string)$this->bot['username']) !== 0) return;
        $cmd = strtolower($mm[1]);
        if ($cmd === 'start') $cmd = 'help';
        if (!isset(self::COMMANDS[$cmd])) return;
        $args = trim($mm[3] ?? '');
        $gid = (int)$g['id'];
        $chat = $msg['chat']['id'];
        if (self::COMMANDS[$cmd][0] === 'member') {
            if (!$s['member_commands'] && !$isAdmin) return;
            switch ($cmd) {
                case 'help':
                    $line = fn($k) => self::COMMANDS[$k][2] . ' – ' . self::COMMANDS[$k][1];
                    $t = "📖 <b>Lệnh thành viên</b>\n" . implode("\n", array_map($line, array_keys(array_filter(self::COMMANDS, fn($c) => $c[0] === 'member'))));
                    $custom = DB::all("SELECT trigger_value, name FROM tg_rules WHERE enabled = 1 AND show_in_menu = 1 AND trigger_type = 'command' AND (group_id IS NULL OR group_id = ?) ORDER BY trigger_value", [$gid]);
                    if ($custom) $t .= "\n\n✨ <b>Lệnh riêng</b>\n" . implode("\n", array_map(fn($r) => '/' . $r['trigger_value'] . ' – ' . $r['name'], $custom));
                    if ($isAdmin) $t .= "\n\n🛡 <b>Lệnh quản trị</b> (reply tin nhắn hoặc @username / ID)\n" . implode("\n", array_map($line, array_keys(array_filter(self::COMMANDS, fn($c) => $c[0] === 'admin'))));
                    $this->reply($msg, tg_esc_keep($t));
                    return;
                case 'rules':
                    $this->reply($msg, '📜 <b>Nội quy ' . tg_esc($g['title']) . "</b>\n\n" . $s['rules_text']);
                    return;
                case 'id':
                    $this->reply($msg, "🆔 Nhóm: <code>$chat</code>\nBạn: <code>{$m['tg_user_id']}</code>" . (isset($msg['reply_to_message']['from']) ? "\nNgười được reply: <code>{$msg['reply_to_message']['from']['id']}</code>" : ''));
                    return;
                case 'me':
                    $t = $m;
                    if ($isAdmin && ($x = $this->target($g, $msg, $args)[0])) $t = $x;
                    $rank = 1 + (int)DB::val('SELECT COUNT(*) FROM tg_members WHERE group_id = ? AND is_bot = 0 AND points > ?', [$gid, $t['points']]);
                    $st = $t['is_admin'] ? 'Quản trị viên' : (['member' => 'Thành viên', 'muted' => 'Đang bị cấm chat', 'banned' => 'Bị cấm', 'left' => 'Đã rời nhóm'][$t['status']] ?? $t['status']);
                    $this->reply($msg, '👤 <b>' . tg_esc(Store::name($t)) . "</b>\n🆔 <code>{$t['tg_user_id']}</code> · $st\n⭐ Điểm: <b>{$t['points']}</b> (hạng #$rank)\n💬 Tin nhắn: {$t['messages']}\n⚠️ Cảnh cáo: {$t['warns']}/{$s['warn_limit']}");
                    return;
                case 'top':
                    $rows = DB::all("SELECT * FROM tg_members WHERE group_id = ? AND is_bot = 0 AND status <> 'banned' AND points > 0 ORDER BY points DESC, messages DESC LIMIT 10", [$gid]);
                    if (!$rows) { $this->reply($msg, 'Chưa có dữ liệu xếp hạng.'); return; }
                    $lines = [];
                    foreach ($rows as $i => $r) $lines[] = (['🥇', '🥈', '🥉'][$i] ?? ($i + 1) . '.') . ' ' . tg_esc(Store::name($r)) . " — <b>{$r['points']}</b>";
                    $this->reply($msg, "🏆 <b>Bảng xếp hạng điểm</b>\n\n" . implode("\n", $lines));
                    return;
                case 'diemdanh':
                    $this->checkin($g, $msg, $m);
                    return;
                case 'admins':
                    $this->callAdmins($g, $msg, $m, $args);
                    return;
            }
            return;
        }
        if (!$isAdmin) { $this->reply($msg, '⛔ Lệnh này dành cho quản trị viên.'); return; }
        $actor = Store::name($m) . ' (Telegram)';
        switch ($cmd) {
            case 'reload':
                Store::admins($g, $this->api, true);
                $this->reply($msg, '✅ Đã làm mới danh sách quản trị viên.');
                return;
            case 'del':
                if (isset($msg['reply_to_message'])) $this->del($chat, $msg['reply_to_message']['message_id'], 'Admin xoá');
                $this->del($chat, $msg['message_id']);
                return;
            case 'pin':
            case 'unpin':
                if (!isset($msg['reply_to_message'])) { $this->reply($msg, 'Hãy reply tin cần ' . ($cmd === 'pin' ? 'ghim' : 'bỏ ghim') . '.'); return; }
                try { $this->api->call($cmd === 'pin' ? 'pinChatMessage' : 'unpinChatMessage', ['chat_id' => $chat, 'message_id' => $msg['reply_to_message']['message_id']]); }
                catch (Throwable $e) { $this->reply($msg, '❌ ' . tg_esc($e->getMessage())); }
                return;
            case 'setrules':
                $r = $args !== '' ? $args : (string)($msg['reply_to_message']['text'] ?? '');
                if ($r === '') { $this->reply($msg, 'Cú pháp: /setrules nội dung (hoặc reply tin chứa nội quy)'); return; }
                Store::saveSettings($g, ['rules_text' => tg_esc($r)]);
                Store::log($gid, $actor, 'settings', null, 'Cập nhật nội quy');
                $this->reply($msg, '✅ Đã cập nhật nội quy.');
                return;
        }
        [$target, $rest] = $this->target($g, $msg, $args);
        if (!$target) { $this->reply($msg, 'Hãy reply tin nhắn của thành viên hoặc nhập @username / ID.'); return; }
        if ((int)$target['tg_user_id'] === $this->me) return;
        if (in_array($cmd, ['ban', 'kick', 'mute', 'warn'], true) && $this->isAdmin($g, (int)$target['tg_user_id'])) { $this->reply($msg, '⛔ Không thể xử lý quản trị viên.'); return; }
        $evMsg = isset($msg['reply_to_message']['from']) && $msg['reply_to_message']['from']['id'] == $target['tg_user_id'] ? $msg['reply_to_message'] : null;
        $o = ['tgUserId' => $target['tg_user_id'], 'actor' => $actor, 'source' => 'telegram', 'reason' => $rest, 'evidence' => Store::evidence($evMsg), 'api' => $this->api];
        if ($cmd === 'mute') {
            $p = preg_split('/\s+/', $rest, 2);
            if (($min = parse_minutes($p[0] ?? '')) !== null) { $o['minutes'] = $min; $o['reason'] = $p[1] ?? ''; }
        }
        if ($cmd === 'addpoints') {
            $p = preg_split('/\s+/', $rest, 2);
            if (!is_numeric($p[0] ?? '')) { $this->reply($msg, 'Cú pháp: /addpoints 10 [lý do] (số âm để trừ)'); return; }
            $o['amount'] = (int)$p[0];
            $o['reason'] = $p[1] ?? '';
            $cmd = 'points';
        }
        try { Mod::run($cmd, $g, $o); } catch (Throwable $e) { $this->reply($msg, '❌ ' . tg_esc($e->getMessage())); }
    }

    /** Người bị xử lý: reply, nhắc tên, @username hoặc ID → [member, phần còn lại] */
    private function target(array $g, array $msg, string $args): array
    {
        $gid = (int)$g['id'];
        $r = $msg['reply_to_message'] ?? null;
        if ($r && isset($r['from']) && empty($r['forum_topic_created']) && (int)$r['from']['id'] !== $this->me) return [Store::upsertMember($gid, $r['from']), $args];
        foreach ($msg['entities'] ?? [] as $en) {
            if ($en['type'] === 'text_mention' && isset($en['user'])) return [Store::upsertMember($gid, $en['user']), trim(str_replace(mb_substr($msg['text'], $en['offset'], $en['length']), '', $args))];
        }
        if ($args === '') return [null, ''];
        $p = preg_split('/\s+/', $args, 2);
        if (preg_match('/^\d{4,}$/', $p[0])) return [Store::member($gid, $p[0]) ?: Store::upsertMember($gid, ['id' => (int)$p[0]]), $p[1] ?? ''];
        if (str_starts_with($p[0], '@') && ($m = DB::get('SELECT * FROM tg_members WHERE group_id = ? AND LOWER(username) = ?', [$gid, strtolower(substr($p[0], 1))]))) return [$m, $p[1] ?? ''];
        return [null, $args];
    }

    // ---------- Điểm danh ----------
    private function checkin(array $g, array $msg, array $m): void
    {
        $c = Store::feature('checkin', $g);
        $gid = (int)$g['id'];
        $ids = [$msg['message_id']];
        if (!$c['enabled']) $r = $this->reply($msg, '📅 Nhóm chưa bật điểm danh.');
        else {
            $res = self::doCheckin($g, $m, $c);
            $r = $this->reply($msg, $res['ok']
                ? '📅 ' . Store::mention($m) . " điểm danh: <b>+{$res['points']} điểm</b> · chuỗi {$res['streak']} ngày 🔥\nTổng: <b>{$res['total']}</b> điểm"
                : '✅ Hôm nay bạn đã điểm danh rồi, quay lại vào ngày mai nhé! (chuỗi ' . $res['streak'] . ' ngày)');
        }
        if (!empty($r['message_id'])) $ids[] = $r['message_id'];
        if ($c['cmd_autodel'] > 0) Chat::delLater($this->api, (int)$this->bot['id'], $msg['chat']['id'], $ids, (int)$c['cmd_autodel']);
    }

    public static function doCheckin(array $g, array $m, array $c): array
    {
        $gid = (int)$g['id'];
        $today = date('Y-m-d');
        $row = DB::get('SELECT * FROM checkins WHERE tg_user_id = ? AND group_id = ? AND day = ?', [$m['tg_user_id'], $gid, $today]);
        if ($row) return ['ok' => false, 'streak' => (int)$row['streak']];
        $prev = DB::get('SELECT streak FROM checkins WHERE tg_user_id = ? AND group_id = ? AND day = ?', [$m['tg_user_id'], $gid, date('Y-m-d', strtotime('-1 day'))]);
        $streak = $prev ? (int)$prev['streak'] + 1 : 1;
        $pts = (int)$c['points'] + min($streak - 1, (int)$c['streak_max']) * (int)$c['streak_bonus'];
        try {
            DB::insert('checkins', ['tg_user_id' => $m['tg_user_id'], 'group_id' => $gid, 'day' => $today, 'points' => $pts, 'streak' => $streak, 'created_at' => now()]);
        } catch (Throwable $e) {
            return ['ok' => false, 'streak' => $streak];
        }
        DB::run('UPDATE tg_members SET points = points + ? WHERE id = ?', [$pts, $m['id']]);
        Store::log($gid, Store::name($m), 'checkin', $m, "+$pts điểm · chuỗi $streak ngày", ['source' => 'telegram']);
        return ['ok' => true, 'points' => $pts, 'streak' => $streak, 'total' => (int)$m['points'] + $pts];
    }

    // ---------- Chat riêng với bot ----------
    private function onPrivate(array $msg): void
    {
        $from = $msg['from'];
        $this->seen($from['id']);
        $text = trim((string)($msg['text'] ?? ''));
        if (preg_match('~^/diem(?:@\w+)?$~i', $text)) {
            $rows = DB::all('SELECT m.points, m.messages, g.title FROM tg_members m JOIN tg_groups g ON g.id = m.group_id WHERE m.tg_user_id = ? AND g.active = 1 ORDER BY m.points DESC LIMIT 20', [$from['id']]);
            $this->reply($msg, $rows ? "⭐ <b>Điểm của bạn</b>\n\n" . implode("\n", array_map(fn($r) => '• ' . tg_esc($r['title']) . ": <b>{$r['points']}</b> điểm · {$r['messages']} tin", $rows)) : 'Bạn chưa có điểm ở nhóm nào.');
            return;
        }
        $this->reply($msg, '👋 Xin chào <b>' . tg_esc($from['first_name'] ?? '') . "</b>!\nTôi là bot quản lý nhóm của <b>" . tg_esc(Settings::get('site_name')) . "</b>.\n"
            . "Bạn sẽ nhận thông báo riêng từ nhóm qua đây.\n\n⭐ Xem điểm: /diem\n🆔 ID của bạn: <code>{$from['id']}</code>");
    }
}

/** Escape phần mô tả lệnh nhưng giữ thẻ <b> */
function tg_esc_keep(string $t): string
{
    return str_replace(['&lt;b&gt;', '&lt;/b&gt;'], ['<b>', '</b>'], tg_esc($t));
}
