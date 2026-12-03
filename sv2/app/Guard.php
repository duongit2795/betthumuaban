<?php
defined('APP') or exit;

/** Bảo vệ nhóm: captcha, chống raid, cấm tên chứa từ cấm, yêu cầu username */
class Guard
{
    // Mã chống lặp trong tg_rule_hits (số âm, không trùng lệnh tự tạo)
    const HIT_USERNAME = -3;
    const HIT_MEDIA = -9;
    const HIT_NAME = -6;

    // ================= Captcha =================
    public static function captchaStart(Tg $api, array $g, array $user, ?int $addedBy, callable $isAdmin): bool
    {
        $c = Store::feature('captcha', $g);
        if (!$c['enabled'] || !empty($user['is_bot']) || $isAdmin((int)$user['id'])) return false;
        if ($c['skip_admin_added'] && $addedBy && $isAdmin($addedBy)) return false;
        $gid = (int)$g['id'];
        $m = Store::upsertMember($gid, $user);
        if (!empty($m['captcha_ok'])) return false; // đã xác minh trước đây
        if (DB::val('SELECT id FROM captcha_pending WHERE group_id = ? AND tg_user_id = ?', [$gid, $user['id']])) return true;
        try {
            $api->call('restrictChatMember', ['chat_id' => $g['chat_id'], 'user_id' => $user['id'], 'permissions' => Tg::PERM_NONE,
                'use_independent_chat_permissions' => true, 'until_date' => now() + $c['timeout'] + 300]);
        } catch (Throwable $e) {
            Store::log($gid, 'Bot', 'captcha', $m, 'Không bật được captcha (bot cần quyền cấm thành viên)', ['source' => 'bot']);
            return false;
        }
        if ($c['mode'] === 'math') {
            $a = random_int(2, 12); $b = random_int(2, 12);
            [$q, $ans] = random_int(0, 1) ? ["$a + $b", $a + $b] : [max($a, $b) . ' − ' . min($a, $b), abs($a - $b)];
            $opts = [$ans];
            while (count($opts) < 4) { $x = $ans + random_int(-6, 6); if ($x >= 0 && !in_array($x, $opts, true)) $opts[] = $x; }
            shuffle($opts);
            $q = "🧮 <b>$q</b> = ?";
        } else {
            [$q, $ans, $opts] = ['', 'ok', ['ok']];
        }
        $id = DB::insert('captcha_pending', ['group_id' => $gid, 'tg_user_id' => $user['id'], 'answer' => (string)$ans, 'attempts' => 0,
            'expires_at' => now() + $c['timeout'], 'created_at' => now()]);
        $kb = $c['mode'] === 'math'
            ? [array_map(fn($o) => ['text' => (string)$o, 'callback_data' => "cap:$id:$o"], $opts)]
            : [[['text' => $c['button'], 'callback_data' => "cap:$id:ok"]]];
        $text = trim(Store::tpl($c['text'], $m, $g, ['{seconds}' => (string)$c['timeout'], '{question}' => $q]));
        $sent = $api->trySend($g['chat_id'], $text, ['reply_markup' => ['inline_keyboard' => $kb]]);
        if (!empty($sent['message_id'])) DB::run('UPDATE captcha_pending SET message_id = ? WHERE id = ?', [$sent['message_id'], $id]);
        return true;
    }

    /** Nút captcha → ['pass'|'fail'|'retry'|'other', group, member] hoặc null nếu không phải nút captcha */
    public static function captchaCallback(Tg $api, array $cb): ?array
    {
        if (!preg_match('/^cap:(\d+):(.+)$/u', (string)($cb['data'] ?? ''), $mm)) return null;
        $ans = fn(string $t, bool $alert = false) => $api->tryCall('answerCallbackQuery', ['callback_query_id' => $cb['id'], 'text' => $t, 'show_alert' => $alert]);
        $p = DB::get('SELECT * FROM captcha_pending WHERE id = ?', [(int)$mm[1]]);
        if (!$p) { $ans('Yêu cầu xác minh đã hết hạn'); return ['other', null, null]; }
        if ((string)$cb['from']['id'] !== (string)$p['tg_user_id']) { $ans('Nút này dành cho thành viên mới', true); return ['other', null, null]; }
        $g = Store::group((int)$p['group_id']);
        $c = Store::feature('captcha', $g);
        if ($mm[2] === (string)$p['answer']) {
            DB::run('DELETE FROM captcha_pending WHERE id = ?', [$p['id']]);
            $perms = ($ch = $api->tryCall('getChat', ['chat_id' => $g['chat_id']])) && !empty($ch['permissions']) ? $ch['permissions'] : Tg::permAll();
            $api->tryCall('restrictChatMember', ['chat_id' => $g['chat_id'], 'user_id' => $p['tg_user_id'], 'permissions' => $perms, 'use_independent_chat_permissions' => true]);
            DB::run("UPDATE tg_members SET captcha_ok = 1, status = CASE WHEN status = 'muted' THEN 'member' ELSE status END, muted_until = NULL WHERE group_id = ? AND tg_user_id = ?", [$g['id'], $p['tg_user_id']]);
            if ($p['message_id']) $api->tryCall('deleteMessage', ['chat_id' => $g['chat_id'], 'message_id' => $p['message_id']]);
            $m = Store::member((int)$g['id'], $p['tg_user_id']);
            Store::log((int)$g['id'], 'Bot', 'captcha_ok', $m, 'Xác minh thành công', ['source' => 'bot']);
            $ans('Xác minh thành công! 🎉');
            return ['pass', $g, $m];
        }
        $att = (int)$p['attempts'] + 1;
        if ($att >= max(1, (int)$c['attempts'])) {
            $ans('Sai rồi, bạn đã hết lượt thử.', true);
            self::captchaFail($api, $g, $p, "chọn sai $att lần");
            return ['fail', $g, null];
        }
        DB::run('UPDATE captcha_pending SET attempts = ? WHERE id = ?', [$att, $p['id']]);
        $ans('Sai rồi, thử lại nhé!', true);
        return ['retry', $g, null];
    }

    private static function captchaFail(Tg $api, array $g, array $p, string $why): void
    {
        DB::run('DELETE FROM captcha_pending WHERE id = ?', [$p['id']]);
        if ($p['message_id']) $api->tryCall('deleteMessage', ['chat_id' => $g['chat_id'], 'message_id' => $p['message_id']]);
        $act = Store::feature('captcha', $g)['fail_action'];
        try {
            if ($act === 'mute') {
                $api->call('restrictChatMember', ['chat_id' => $g['chat_id'], 'user_id' => $p['tg_user_id'], 'permissions' => Tg::PERM_NONE, 'use_independent_chat_permissions' => true, 'until_date' => 0]);
                DB::run("UPDATE tg_members SET status = 'muted', muted_until = NULL WHERE group_id = ? AND tg_user_id = ?", [$g['id'], $p['tg_user_id']]);
            } else {
                Mod::run($act, $g, ['tgUserId' => $p['tg_user_id'], 'actor' => 'Bot (captcha)', 'source' => 'bot', 'reason' => "Không xác minh: $why", 'notify' => false, 'api' => $api]);
            }
        } catch (Throwable $e) {}
        Store::log((int)$g['id'], 'Bot', 'captcha_fail', Store::member((int)$g['id'], $p['tg_user_id']), "Không qua captcha ($why)", ['source' => 'bot']);
    }

    /** Người hết giờ xác minh (webhook + cron) */
    public static function sweep(int $limit = 30): void
    {
        foreach (DB::all('SELECT * FROM captcha_pending WHERE expires_at < ? ORDER BY expires_at LIMIT ' . $limit, [now()]) as $p) {
            $g = Store::group((int)$p['group_id']);
            if (!$g) { DB::run('DELETE FROM captcha_pending WHERE id = ?', [$p['id']]); continue; }
            try { self::captchaFail(Store::api($g), $g, $p, 'hết giờ'); } catch (Throwable $e) { DB::run('DELETE FROM captcha_pending WHERE id = ?', [$p['id']]); }
        }
        // Chống raid: hết thời gian khoá → mở lại
        foreach (DB::all("SELECT k, v FROM app_settings WHERE k LIKE 'sv2_raid_%'") as $r) {
            if ((int)$r['v'] > now()) continue;
            DB::run('DELETE FROM app_settings WHERE k = ?', [$r['k']]);
            $g = Store::group((int)substr($r['k'], 9));
            if ($g) {
                Store::log((int)$g['id'], 'Bot', 'raid_unlock', null, 'Hết thời gian khoá chống raid');
                if (Store::feature('antiraid', $g)['notify_group']) { try { Store::api($g)->trySend($g['chat_id'], '✅ Đã mở lại nhóm sau thời gian chống raid.'); } catch (Throwable $e) {} }
            }
        }
    }

    public static function captchaLeft(array $g, $uid, Tg $api): void
    {
        foreach (DB::all('SELECT * FROM captcha_pending WHERE group_id = ? AND tg_user_id = ?', [$g['id'], $uid]) as $p) {
            if ($p['message_id']) $api->tryCall('deleteMessage', ['chat_id' => $g['chat_id'], 'message_id' => $p['message_id']]);
            DB::run('DELETE FROM captcha_pending WHERE id = ?', [$p['id']]);
        }
    }

    // ================= Chống raid =================
    public static function raidLocked(int $gid): int
    {
        $u = (int)Settings::get("sv2_raid_$gid");
        return $u > now() ? $u : 0;
    }

    /** Thành viên vào nhóm. true = đã xử lý (tạm cấm chat), không chào / captcha */
    public static function raidJoin(Tg $api, array $g, array $user, bool $isAdmin): bool
    {
        $c = Store::feature('antiraid', $g);
        if (!$c['enabled'] || $isAdmin || !empty($user['is_bot'])) return false;
        $gid = (int)$g['id'];
        DB::insert('join_events', ['group_id' => $gid, 'tg_user_id' => $user['id'], 'created_at' => now()]);
        DB::run('DELETE FROM join_events WHERE created_at < ?', [now() - 86400]);
        $mute = function ($uid) use ($api, $g, $c) {
            $until = now() + $c['lock_minutes'] * 60;
            $api->tryCall('restrictChatMember', ['chat_id' => $g['chat_id'], 'user_id' => $uid, 'permissions' => Tg::PERM_NONE, 'use_independent_chat_permissions' => true, 'until_date' => $until]);
            DB::run("UPDATE tg_members SET status = 'muted', muted_until = ? WHERE group_id = ? AND tg_user_id = ?", [$until, $g['id'], $uid]);
        };
        if (self::raidLocked($gid)) { Store::upsertMember($gid, $user); $mute($user['id']); return true; }
        $recent = DB::all('SELECT DISTINCT tg_user_id FROM join_events WHERE group_id = ? AND created_at >= ?', [$gid, now() - max(5, $c['window'])]);
        if (count($recent) < max(2, $c['threshold'])) return false;
        Settings::set("sv2_raid_$gid", (string)(now() + $c['lock_minutes'] * 60));
        Store::upsertMember($gid, $user);
        foreach ($recent as $r) $mute($r['tg_user_id']);
        Store::log($gid, 'Bot', 'raid_lock', null, count($recent) . " người vào trong {$c['window']} giây → khoá {$c['lock_minutes']} phút");
        if ($c['notify_group']) $api->trySend($g['chat_id'], "🛡 <b>Phát hiện vào nhóm hàng loạt</b> (" . count($recent) . " người trong {$c['window']} giây).\nThành viên mới bị tạm cấm chat trong <b>{$c['lock_minutes']} phút</b>.");
        return true;
    }

    /** Yêu cầu tham gia (nhóm bật duyệt thành viên) */
    public static function joinRequest(Tg $api, array $g, array $req): void
    {
        $u = $req['from'];
        $gid = (int)$g['id'];
        $name = trim(($u['first_name'] ?? '') . ' ' . ($u['last_name'] ?? ''));
        DB::run("DELETE FROM join_requests WHERE group_id = ? AND tg_user_id = ? AND status = 'pending'", [$gid, $u['id']]);
        $id = DB::insert('join_requests', ['group_id' => $gid, 'tg_user_id' => $u['id'], 'name' => mb_substr($name, 0, 190), 'username' => $u['username'] ?? null,
            'bio' => isset($req['bio']) ? mb_substr($req['bio'], 0, 500) : null, 'created_at' => now()]);
        if (self::nameRequest($api, $g, $req, $id)) return;
        $c = Store::feature('antiraid', $g);
        if ($c['enabled'] && $c['auto_approve'] && !self::raidLocked($gid)) self::decide($api, $g, $id, true, 'Bot (tự duyệt)');
    }

    public static function decide(Tg $api, array $g, int $id, bool $ok, string $by): bool
    {
        $r = DB::get("SELECT * FROM join_requests WHERE id = ? AND group_id = ? AND status = 'pending'", [$id, $g['id']]);
        if (!$r) return false;
        $res = $api->tryCall($ok ? 'approveChatJoinRequest' : 'declineChatJoinRequest', ['chat_id' => $g['chat_id'], 'user_id' => $r['tg_user_id']]);
        DB::run('UPDATE join_requests SET status = ?, decided_at = ?, decided_by = ? WHERE id = ?', [$res === null ? 'expired' : ($ok ? 'approved' : 'declined'), now(), mb_substr($by, 0, 190), $id]);
        return $res !== null;
    }

    // ================= Cấm tên chứa từ cấm =================
    /** Chuẩn hoá: bỏ dấu, chữ kiểu (𝐀𝐝𝐦𝐢𝐧), chữ Nga giả Latin, số thay chữ (4dm1n) */
    public static function norm(string $s, bool $smart = true): string
    {
        if (!$smart) return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $s)));
        if (class_exists('Normalizer')) $s = (string)Normalizer::normalize($s, Normalizer::FORM_KC);
        $s = strtr(mb_strtolower($s), ['đ' => 'd', 'а' => 'a', 'в' => 'b', 'е' => 'e', 'ё' => 'e', 'к' => 'k', 'м' => 'm', 'н' => 'h', 'о' => 'o', 'р' => 'p',
            'с' => 'c', 'т' => 't', 'у' => 'y', 'х' => 'x', 'і' => 'i', 'α' => 'a', 'ε' => 'e', 'ι' => 'i', 'ο' => 'o', 'ρ' => 'p', 'τ' => 't', 'υ' => 'u',
            '0' => 'o', '1' => 'i', '3' => 'e', '4' => 'a', '5' => 's', '7' => 't', '@' => 'a', '$' => 's', '!' => 'i', '|' => 'i']);
        if (class_exists('Normalizer')) $s = preg_replace('/\p{Mn}+/u', '', (string)Normalizer::normalize($s, Normalizer::FORM_D));
        else {
            static $vi = null;
            if (!$vi) foreach (['a' => 'àáạảãâầấậẩẫăằắặẳẵ', 'e' => 'èéẹẻẽêềếệểễ', 'i' => 'ìíịỉĩ', 'o' => 'òóọỏõôồốộổỗơờớợởỡ', 'u' => 'ùúụủũưừứựửữ', 'y' => 'ỳýỵỷỹ'] as $to => $ch) foreach (mb_str_split($ch) as $x) $vi[$x] = $to;
            $s = strtr($s, $vi);
        }
        return preg_replace('/[^a-z0-9]+/', '', str_replace('l', 'i', $s));
    }

    /** [chuỗi chuẩn hoá, ranh giới âm tiết] */
    private static function tokens(string $s): array
    {
        if (class_exists('Normalizer')) $s = (string)Normalizer::normalize($s, Normalizer::FORM_KC);
        $parts = preg_split('/[^\p{L}\p{N}@$!|]+|(?<=\p{Ll})(?=\p{Lu})|(?<=\p{L})(?=\p{N})|(?<=\p{N})(?=\p{L})/u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $str = ''; $cuts = [0 => true];
        foreach ($parts as $p) {
            if (($n = self::norm($p)) === '') continue;
            $str .= $n; $cuts[strlen($str)] = true;
        }
        return [$str, $cuts];
    }

    /** Âm tiết ngắn ở đầu / cuối từ cấm phải khớp trọn: "hỗ trợ" không bắt nhầm "Hồ Trọng" */
    private static function smartHas(array $hay, string $word): bool
    {
        [$h, $cuts] = $hay;
        $wt = array_values(array_filter(array_map(fn($p) => self::norm($p), preg_split('/\s+/u', trim($word))), 'strlen'));
        $w = implode('', $wt);
        if ($w === '' || $h === '') return false;
        for ($pos = strpos($h, $w); $pos !== false; $pos = strpos($h, $w, $pos + 1)) {
            if ((strlen($wt[0]) > 3 || isset($cuts[$pos])) && (strlen(end($wt)) > 3 || isset($cuts[$pos + strlen($w)]))) return true;
        }
        return false;
    }

    public static function nameMatch(array $c, array $user, ?array $g = null): ?string
    {
        $name = trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''));
        $uname = (string)($user['username'] ?? '');
        $hay = [];
        if ($c['check_name'] && $name !== '') $hay['Tên'] = $c['smart'] ? self::tokens($name) : self::norm($name, false);
        if ($c['check_username'] && $uname !== '') $hay['Username'] = $c['smart'] ? self::tokens(str_replace('_', ' ', $uname)) : self::norm($uname, false);
        foreach ($c['words'] as $w) {
            foreach ($hay as $label => $h) {
                $hit = $c['smart'] ? self::smartHas($h, (string)$w) : (($nw = self::norm((string)$w, false)) !== '' && str_contains($h, $nw));
                if ($hit) return "$label chứa từ cấm “{$w}”";
            }
        }
        if ($c['impersonate'] && $g) {
            $me = self::norm($name); $meU = self::norm($uname);
            foreach (DB::all('SELECT tg_user_id, first_name, last_name, username FROM tg_members WHERE group_id = ? AND is_admin = 1', [$g['id']]) as $a) {
                if ((string)$a['tg_user_id'] === (string)$user['id']) continue;
                $an = self::norm(trim($a['first_name'] . ' ' . $a['last_name']));
                $au = self::norm((string)$a['username']);
                $label = trim($a['first_name'] . ' ' . $a['last_name']) ?: '@' . $a['username'];
                if ((strlen($an) >= 3 && ($me === $an || $meU === $an)) || (strlen($au) >= 4 && ($me === $au || $meU === $au || str_contains($meU, $au))))
                    return "Giả tên quản trị viên “{$label}”";
            }
        }
        return null;
    }

    /** Kiểm tra tên khi vào nhóm / nhắn tin. true = đã xử lý */
    public static function nameCheck(Tg $api, array $g, array $user, bool $isAdmin, string $when, ?array $msg = null): bool
    {
        $c = Store::feature('name_guard', $g);
        if (!$c['enabled'] || $isAdmin || !empty($user['is_bot']) || !$c['on_' . $when] || in_array((string)$user['id'], $c['allow_ids'], true)) return false;
        $why = self::nameMatch($c, $user, $g);
        if (!$why) return false;
        $gid = (int)$g['id'];
        if ($msg && $c['delete_msg']) { $api->tryCall('deleteMessage', ['chat_id' => $g['chat_id'], 'message_id' => $msg['message_id']]); Chat::markDeleted($g['chat_id'], $msg['message_id'], $why); }
        if ($c['action'] === 'delete') {
            if ($c['notify'] && Store::cooldown(self::HIT_NAME, $gid, $user['id'], 300)) {
                $r = $api->trySend($g['chat_id'], '🚫 ' . Store::mention(Store::upsertMember($gid, $user)) . ' — ' . tg_esc($why) . '. Hãy đổi tên để nhắn tin trong nhóm.');
                if (!empty($r['message_id'])) Chat::delLater($api, (int)$g['bot_id'], $g['chat_id'], [$r['message_id']], 60);
            }
            return true;
        }
        try {
            Mod::run($c['action'], $g, ['tgUserId' => $user['id'], 'actor' => 'Bot (lọc tên)', 'source' => 'bot', 'reason' => $why, 'minutes' => 0, 'notify' => $c['notify'], 'api' => $api]);
        } catch (Throwable $e) {
            Store::log($gid, 'Bot', 'name_guard', Store::upsertMember($gid, $user), "$why (bot thiếu quyền xử lý)", ['source' => 'bot']);
        }
        return true;
    }

    private static function nameRequest(Tg $api, array $g, array $req, int $reqId): bool
    {
        $c = Store::feature('name_guard', $g);
        if (!$c['enabled'] || !$c['on_request'] || in_array((string)$req['from']['id'], $c['allow_ids'], true)) return false;
        $why = self::nameMatch($c, $req['from'], $g);
        if (!$why) return false;
        self::decide($api, $g, $reqId, false, 'Bot (lọc tên)');
        Store::log((int)$g['id'], 'Bot', 'name_decline', ['tg_user_id' => $req['from']['id']] + $req['from'], "Từ chối yêu cầu tham gia: $why", ['source' => 'bot']);
        return true;
    }

    // ================= Yêu cầu username =================
    public static function usernameCheck(Tg $api, int $botId, array $g, array $user, ?array $msg, bool $isAdmin): bool
    {
        $c = Store::feature('require_username', $g);
        if (!$c['enabled'] || !empty($user['username']) || !empty($user['is_bot']) || ($isAdmin && $c['exempt_admins'])) return false;
        $gid = (int)$g['id'];
        $m = Store::upsertMember($gid, $user);
        $stop = in_array($c['action'], ['delete', 'mute'], true);
        if ($msg && $stop) { $api->tryCall('deleteMessage', ['chat_id' => $g['chat_id'], 'message_id' => $msg['message_id']]); Chat::markDeleted($g['chat_id'], $msg['message_id'], 'Chưa đặt username'); }
        if ($c['action'] === 'mute' && $m['status'] === 'muted') return true;
        if ($c['action'] !== 'mute' && !Store::cooldown(self::HIT_USERNAME, $gid, $user['id'], max(10, $c['cooldown']))) return $stop;
        if ($c['action'] === 'mute') {
            try { Mod::run('mute', $g, ['tgUserId' => $user['id'], 'actor' => 'Bot', 'source' => 'bot', 'minutes' => 0, 'reason' => 'Chưa đặt Username', 'notify' => false, 'api' => $api]); } catch (Throwable $e) {}
        }
        $text = Store::tpl($c['text'], $m, $g) . ($c['action'] === 'mute' ? "\n\n🔇 Bạn bị <b>tạm cấm chat</b> cho tới khi đặt username." : '');
        $sent = $api->trySend($g['chat_id'], $text, ['reply_markup' => ['inline_keyboard' => [[['text' => '✅ Tôi đã đặt username', 'callback_data' => 'uname:' . $user['id']]]]]]);
        if (!empty($sent['message_id']) && $c['autodel'] > 0) Chat::delLater($api, $botId, $g['chat_id'], [$sent['message_id']], $c['autodel']);
        return $stop;
    }

    public static function usernameCallback(Tg $api, array $cb): bool
    {
        if (!preg_match('/^uname:(\d+)$/', (string)($cb['data'] ?? ''), $mm)) return false;
        $ans = fn(string $t) => $api->tryCall('answerCallbackQuery', ['callback_query_id' => $cb['id'], 'text' => $t, 'show_alert' => true]);
        if ((string)$cb['from']['id'] !== $mm[1]) { $ans('Nút này dành cho người được nhắc'); return true; }
        if (empty($cb['from']['username'])) { $ans('Bạn chưa đặt username. Vào Cài đặt → Chỉnh sửa hồ sơ → Tên người dùng.'); return true; }
        $g = DB::get('SELECT * FROM tg_groups WHERE chat_id = ?', [$cb['message']['chat']['id']]);
        if ($g) {
            $m = Store::upsertMember((int)$g['id'], $cb['from']);
            if ($m['status'] === 'muted') { try { Mod::run('unmute', $g, ['tgUserId' => $m['tg_user_id'], 'actor' => 'Bot', 'source' => 'bot', 'notify' => false, 'api' => $api]); } catch (Throwable $e) {} }
        }
        $api->tryCall('deleteMessage', ['chat_id' => $cb['message']['chat']['id'], 'message_id' => $cb['message']['message_id']]);
        $ans('Cảm ơn! Bạn đã có thể chat 🎉');
        return true;
    }

    // ================= Điểm tối thiểu để gửi ảnh / media =================
    public static function mediaGate(Tg $api, int $botId, array $g, array $s, array $msg, array $m): bool
    {
        $min = (int)$s['media_min_points'];
        if ($min <= 0) return false;
        $map = ['photo' => [['photo'], 'ảnh'], 'video' => [['video', 'video_note'], 'video'], 'gif' => [['animation'], 'GIF'], 'sticker' => [['sticker'], 'sticker'], 'voice' => [['voice', 'audio'], 'âm thanh']];
        $label = null;
        foreach ((array)$s['media_min_types'] as $t) {
            if ($t === 'document' && isset($msg['document']) && !isset($msg['animation'])) { $label = 'tệp'; break; }
            if (isset($map[$t]) && array_intersect($map[$t][0], array_keys($msg))) { $label = $map[$t][1]; break; }
        }
        $pts = (int)$m['points'];
        if (!$label || $pts >= $min) return false;
        $api->tryCall('deleteMessage', ['chat_id' => $g['chat_id'], 'message_id' => $msg['message_id']]);
        $why = "Cần $min điểm để gửi $label (đang có $pts)";
        Chat::markDeleted($g['chat_id'], $msg['message_id'], $why);
        Store::log((int)$g['id'], 'Bot', 'delete', $m, $why, ['source' => 'bot']);
        if (Store::cooldown(self::HIT_MEDIA, (int)$g['id'], $m['tg_user_id'], 60)) {
            $r = $api->trySend($g['chat_id'], '🖼 ' . Store::mention($m) . " cần ít nhất <b>$min điểm</b> mới được gửi $label (bạn đang có <b>$pts</b>). Hãy trò chuyện để tích điểm nhé!");
            if (!empty($r['message_id'])) Chat::delLater($api, $botId, $g['chat_id'], [$r['message_id']], 20);
        }
        return true;
    }
}
