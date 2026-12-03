<?php
defined('APP') or exit;

/** Dữ liệu nhóm, thành viên, cài đặt, nhật ký (dùng chung bảng với bản chính) */
class Store
{
    /** Cài đặt nhóm (tg_groups.settings) — cùng khoá với bản chính */
    const GROUP = [
        'welcome_enabled' => true,
        'welcome_text' => "👋 Chào mừng {mention} đến với <b>{group}</b>!\nGõ /rules để xem nội quy nhóm.",
        'welcome_autodel' => 0,
        'goodbye_enabled' => false,
        'goodbye_text' => '👋 {name} đã rời nhóm.',
        'rules_text' => "1. Tôn trọng mọi người.\n2. Không spam, quảng cáo.\n3. Không gửi nội dung phản cảm.",
        'delete_service_messages' => false,
        'anti_link' => false,
        'link_whitelist' => [],
        'anti_forward' => false,
        'anti_flood' => true,
        'flood_limit' => 6,
        'flood_seconds' => 8,
        'banned_words' => [],
        'lock_photo' => false, 'lock_video' => false, 'lock_sticker' => false, 'lock_gif' => false,
        'lock_document' => false, 'lock_voice' => false, 'lock_poll' => false,
        'media_min_points' => 0,
        'media_min_types' => ['photo'],
        'violation_warn' => true,
        'mod_notify' => true,
        'mod_notify_detail' => true,
        'mod_show_admin' => true,
        'mod_show_evidence' => true,
        'warn_limit' => 3,
        'warn_action' => 'mute',
        'mute_minutes' => 60,
        'points_enabled' => true,
        'points_per_message' => 1,
        'points_cooldown' => 10,
        'points_min_length' => 3,
        'points_per_join' => 0,
        'commands_enabled' => true,
        'member_commands' => true,
        'admins_exempt' => true,
    ];

    /** Tính năng có cài đặt riêng từng nhóm (bảng group_features, cùng định dạng bản chính) */
    const FEATURES = [
        'captcha' => [
            'enabled' => false, 'mode' => 'button', 'timeout' => 120, 'attempts' => 2, 'fail_action' => 'kick',
            'skip_admin_added' => true, 'delete_join' => true,
            'text' => "👋 Chào {mention}! Để chống spam, hãy xác minh bạn là người thật trong <b>{seconds} giây</b>.\n{question}",
            'button' => '✅ Tôi không phải robot',
        ],
        'antiraid' => [
            'enabled' => false, 'threshold' => 5, 'window' => 60, 'lock_minutes' => 30, 'auto_approve' => true, 'notify_group' => true,
        ],
        'name_guard' => [
            'enabled' => false, 'words' => [], 'smart' => true, 'check_name' => true, 'check_username' => true, 'impersonate' => true,
            'action' => 'ban', 'on_join' => true, 'on_message' => true, 'on_request' => true, 'delete_msg' => true, 'notify' => true, 'allow_ids' => [],
        ],
        'require_username' => [
            'enabled' => false, 'action' => 'delete', 'cooldown' => 60, 'autodel' => 120, 'exempt_admins' => true,
            'text' => "👋 {mention}, nhóm yêu cầu thành viên phải có <b>Username Telegram</b> (dạng @tencuaban).\n📱 Cách đặt: <b>Cài đặt → Chỉnh sửa hồ sơ → Tên người dùng</b>.",
        ],
        'watermark' => [
            'enabled' => false, 'text' => '{name} · {username} · {group}', 'style' => 'tile', 'opacity' => 28, 'size' => 4, 'color' => 'white',
            'caption' => '📷 Ảnh của {tag} gửi', 'keep_caption' => true, 'exempt_admins' => true, 'documents' => true,
        ],
        'checkin' => [
            'enabled' => false, 'points' => 5, 'streak_bonus' => 1, 'streak_max' => 7, 'cmd_autodel' => 60,
        ],
    ];
    const ENUMS = [
        'warn_action' => ['mute', 'kick', 'ban'],
        'captcha.mode' => ['button', 'math'],
        'captcha.fail_action' => ['kick', 'ban', 'mute'],
        'name_guard.action' => ['ban', 'kick', 'mute', 'delete'],
        'require_username.action' => ['remind', 'delete', 'mute'],
        'watermark.style' => ['tile', 'corner', 'center'],
        'watermark.color' => ['white', 'black'],
    ];
    const MEDIA_TYPES = ['photo', 'video', 'gif', 'document', 'sticker', 'voice'];

    private static array $fcache = [];

    // ---------- Làm sạch dữ liệu nhập theo kiểu của giá trị mặc định ----------
    public static function clean(array $defaults, array $in, string $prefix = ''): array
    {
        $out = [];
        foreach ($defaults as $k => $def) {
            if (!array_key_exists($k, $in)) continue;
            $v = $in[$k];
            if (is_bool($def)) $out[$k] = (bool)$v;
            elseif (is_int($def)) $out[$k] = max(0, min(1000000, (int)$v));
            elseif (is_array($def)) {
                $arr = is_array($v) ? $v : preg_split('/[\n,]/u', (string)$v);
                $out[$k] = array_slice(array_values(array_filter(array_map(fn($x) => trim((string)$x), $arr), 'strlen')), 0, 500);
            } else $out[$k] = mb_substr((string)$v, 0, 4000);
            $enum = self::ENUMS[$prefix . $k] ?? null;
            if ($enum && !in_array($out[$k], $enum, true)) $out[$k] = $def;
        }
        if (isset($out['media_min_types'])) $out['media_min_types'] = array_values(array_intersect($out['media_min_types'], self::MEDIA_TYPES));
        return $out;
    }

    // ---------- Nhóm ----------
    public static function group(int $id): ?array { return DB::get('SELECT * FROM tg_groups WHERE id = ?', [$id]); }

    public static function settings(array $g): array
    {
        return array_merge(self::GROUP, json_decode((string)($g['settings'] ?? '{}'), true) ?: []);
    }

    public static function saveSettings(array $g, array $patch): array
    {
        $s = array_merge(json_decode((string)($g['settings'] ?? '{}'), true) ?: [], self::clean(self::GROUP, $patch));
        DB::run('UPDATE tg_groups SET settings = ?, updated_at = ? WHERE id = ?', [json_encode($s, JSON_UNESCAPED_UNICODE), now(), $g['id']]);
        return array_merge(self::GROUP, $s);
    }

    /** Cài đặt tính năng hiệu lực cho nhóm: cài riêng (group_features) → không có thì theo cài đặt chung của bản chính */
    public static function feature(string $key, array $g): array
    {
        $gid = (int)$g['id'];
        $ck = "$key:$gid";
        if (isset(self::$fcache[$ck])) return self::$fcache[$ck];
        $def = self::FEATURES[$key];
        $raw = DB::val('SELECT config FROM group_features WHERE group_id = ? AND feature = ? ORDER BY id DESC LIMIT 1', [$gid, $key]);
        if ($raw !== null) {
            $c = array_merge($def, json_decode((string)$raw, true) ?: []);
        } else {
            $c = array_merge($def, Settings::json($key));
            $groups = array_map('intval', (array)($c['groups'] ?? []));
            if ($groups && !in_array($gid, $groups, true)) $c['enabled'] = false;
        }
        unset($c['groups'], $c['_custom']);
        // Bản chính có thể lưu dạng khác (VD captcha chế độ emoji) → đưa về giá trị SV2 hỗ trợ
        foreach ($def as $k => $v) {
            $enum = self::ENUMS["$key.$k"] ?? null;
            if ($enum && !in_array($c[$k], $enum, true)) $c[$k] = $key === 'captcha' && $k === 'mode' ? 'math' : $v;
        }
        return self::$fcache[$ck] = $c;
    }

    public static function saveFeature(string $key, array $g, array $in, string $by = ''): array
    {
        $gid = (int)$g['id'];
        $raw = DB::val('SELECT config FROM group_features WHERE group_id = ? AND feature = ? ORDER BY id DESC LIMIT 1', [$gid, $key]);
        $base = $raw !== null ? (json_decode((string)$raw, true) ?: []) : self::feature($key, $g); // giữ các khoá riêng của bản chính
        $c = array_merge($base, self::clean(self::FEATURES[$key], $in, "$key."));
        unset($c['groups'], $c['_custom']);
        DB::run('DELETE FROM group_features WHERE group_id = ? AND feature = ?', [$gid, $key]);
        DB::insert('group_features', ['group_id' => $gid, 'feature' => $key, 'config' => json_encode($c, JSON_UNESCAPED_UNICODE), 'updated_at' => now(), 'updated_by' => $by ?: null]);
        unset(self::$fcache["$key:$gid"]);
        return self::feature($key, $g);
    }

    public static function clearCache(): void { self::$fcache = []; }

    public static function upsertGroup(array $chat, ?int $botId): array
    {
        $g = DB::get('SELECT * FROM tg_groups WHERE chat_id = ?', [$chat['id']]);
        if ($g) {
            DB::run('UPDATE tg_groups SET title = ?, type = ?, username = ?, bot_id = COALESCE(?, bot_id), active = 1, updated_at = ? WHERE id = ?',
                [$chat['title'] ?? $g['title'], $chat['type'] ?? $g['type'], $chat['username'] ?? null, $botId, now(), $g['id']]);
            return self::group((int)$g['id']);
        }
        return self::group(DB::insert('tg_groups', ['chat_id' => $chat['id'], 'bot_id' => $botId, 'title' => $chat['title'] ?? (string)$chat['id'],
            'type' => $chat['type'] ?? 'group', 'username' => $chat['username'] ?? null, 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]));
    }

    // ---------- Thành viên ----------
    public static function member(int $gid, $tgId): ?array
    {
        return DB::get('SELECT * FROM tg_members WHERE group_id = ? AND tg_user_id = ?', [$gid, $tgId]);
    }

    public static function upsertMember(int $gid, array $u, array $extra = []): array
    {
        $m = self::member($gid, $u['id']);
        if ($m) {
            $upd = ['username' => $u['username'] ?? null, 'first_name' => $u['first_name'] ?? $m['first_name'], 'last_name' => $u['last_name'] ?? null];
            if (!isset($u['first_name'])) unset($upd['username'], $upd['last_name']); // chỉ biết ID: giữ thông tin cũ
            if (!empty($extra['status']) && $m['status'] !== 'banned') $upd['status'] = $extra['status'];
            if (!empty($extra['joined'])) $upd['joined_at'] = now();
            DB::update('tg_members', $upd, 'id = ?', [$m['id']]);
            return DB::get('SELECT * FROM tg_members WHERE id = ?', [$m['id']]);
        }
        DB::insert('tg_members', ['group_id' => $gid, 'tg_user_id' => $u['id'], 'username' => $u['username'] ?? null, 'first_name' => $u['first_name'] ?? (string)$u['id'],
            'last_name' => $u['last_name'] ?? null, 'is_bot' => !empty($u['is_bot']) ? 1 : 0, 'status' => $extra['status'] ?? 'member', 'joined_at' => now()]);
        return self::member($gid, $u['id']);
    }

    public static function name(?array $m): string
    {
        if (!$m) return '';
        $n = trim(($m['first_name'] ?? '') . ' ' . ($m['last_name'] ?? ''));
        return $n !== '' ? $n : (!empty($m['username']) ? '@' . $m['username'] : (string)($m['tg_user_id'] ?? $m['id'] ?? ''));
    }

    public static function mention(array $m): string
    {
        return '<a href="tg://user?id=' . ($m['tg_user_id'] ?? $m['id']) . '">' . tg_esc(self::name($m)) . '</a>';
    }

    /** Thay biến trong văn bản admin nhập (cho phép HTML của Telegram, biến được escape) */
    public static function tpl(string $text, array $m, array $g, array $more = []): string
    {
        return strtr($text, $more + [
            '{mention}' => self::mention($m), '{name}' => tg_esc(self::name($m)),
            '{username}' => !empty($m['username']) ? '@' . tg_esc($m['username']) : tg_esc(self::name($m)),
            '{tag}' => !empty($m['username']) ? '@' . tg_esc($m['username']) : self::mention($m),
            '{id}' => (string)($m['tg_user_id'] ?? ''), '{group}' => tg_esc($g['title']), '{count}' => (string)$g['member_count'],
            '{points}' => (string)($m['points'] ?? 0),
        ]);
    }

    // ---------- Quản trị viên Telegram (cache 10 phút) ----------
    public static function admins(array $g, ?Tg $api, bool $force = false): array
    {
        if (!$force && $g['admins_json'] && now() - (int)$g['admins_at'] < 600) return json_decode($g['admins_json'], true) ?: [];
        if (!$api) return json_decode($g['admins_json'] ?? '[]', true) ?: [];
        try {
            $list = $api->call('getChatAdministrators', ['chat_id' => $g['chat_id']]);
        } catch (Throwable $e) {
            return json_decode($g['admins_json'] ?? '[]', true) ?: [];
        }
        $ids = [];
        $botAdmin = 0;
        foreach ((array)$list as $a) {
            $ids[] = $a['user']['id'];
            if ((string)$a['user']['id'] === explode(':', $api->token)[0]) $botAdmin = 1;
            $m = self::upsertMember((int)$g['id'], $a['user']);
            DB::run('UPDATE tg_members SET is_admin = 1 WHERE id = ?', [$m['id']]);
        }
        DB::run('UPDATE tg_members SET is_admin = 0 WHERE group_id = ? AND tg_user_id NOT IN (' . DB::in($ids) . ')', [$g['id']]);
        DB::run('UPDATE tg_groups SET admins_json = ?, admins_at = ?, bot_is_admin = ? WHERE id = ?', [json_encode($ids), now(), $botAdmin, $g['id']]);
        return $ids;
    }

    /** Bot quản lý nhóm */
    public static function api(array $g): Tg
    {
        $b = $g['bot_id'] ? DB::get('SELECT token FROM tg_bots WHERE id = ? AND enabled = 1', [$g['bot_id']]) : null;
        $b = $b ?: DB::get('SELECT token FROM tg_bots WHERE enabled = 1 ORDER BY id LIMIT 1');
        if (!$b) fail('Chưa có bot hoạt động');
        return new Tg($b['token']);
    }

    // ---------- Thống kê, nhật ký, chống lặp ----------
    public static function stat(int $gid, string $f, int $n = 1): void
    {
        if (!in_array($f, ['messages', 'joins', 'leaves'], true)) return;
        $day = date('Y-m-d');
        if (DB::run("UPDATE daily_stats SET $f = $f + ? WHERE group_id = ? AND day = ?", [$n, $gid, $day])) return;
        try { DB::insert('daily_stats', ['group_id' => $gid, 'day' => $day, $f => $n]); } catch (Throwable $e) {}
    }

    public static function log(?int $gid, string $actor, string $action, ?array $target = null, ?string $detail = null, ?array $meta = null, ?array $evidence = null): void
    {
        $meta = $meta ? array_filter($meta, fn($v) => $v !== null && $v !== '') : null;
        DB::insert('app_logs', ['group_id' => $gid, 'actor' => mb_substr($actor ?: 'system', 0, 190), 'action' => $action,
            'target_tg_id' => $target['tg_user_id'] ?? null, 'target_name' => $target ? mb_substr(self::name($target), 0, 190) : null,
            'detail' => $detail !== null ? mb_substr($detail, 0, 1000) : null, 'created_at' => now(),
            'meta' => $meta ? json_encode($meta, JSON_UNESCAPED_UNICODE) : null, 'evidence' => $evidence ? json_encode($evidence, JSON_UNESCAPED_UNICODE) : null]);
    }

    /** Chống lặp: true nếu đã quá $seconds kể từ lần trước (và ghi nhận lần này). Dùng bảng tg_rule_hits với mã âm. */
    public static function cooldown(int $code, int $gid, $tgId, int $seconds): bool
    {
        $last = (int)DB::val('SELECT last_at FROM tg_rule_hits WHERE rule_id = ? AND group_id = ? AND tg_user_id = ?', [$code, $gid, $tgId]);
        if ($last && now() - $last < $seconds) return false;
        DB::run('DELETE FROM tg_rule_hits WHERE rule_id = ? AND group_id = ? AND tg_user_id = ?', [$code, $gid, $tgId]);
        DB::insert('tg_rule_hits', ['rule_id' => $code, 'group_id' => $gid, 'tg_user_id' => $tgId, 'last_at' => now()]);
        return true;
    }

    public static function link(array $g, ?int $msgId): ?string
    {
        if (!$msgId) return null;
        if (!empty($g['username'])) return 'https://t.me/' . $g['username'] . '/' . $msgId;
        $id = (string)$g['chat_id'];
        return str_starts_with($id, '-100') ? 'https://t.me/c/' . substr($id, 4) . '/' . $msgId : null;
    }

    public static function evidence(?array $msg): ?array
    {
        if (!$msg || empty($msg['message_id'])) return null;
        [$kind, $text, $label] = Chat::describe($msg);
        return ['message_id' => (int)$msg['message_id'], 'text' => mb_substr($text, 0, 1500), 'media' => $label ?: null, 'kind' => $kind,
            'date' => (int)($msg['date'] ?? now()), 'from' => isset($msg['from']) ? trim(($msg['from']['first_name'] ?? '') . ' ' . ($msg['from']['last_name'] ?? '')) : null];
    }
}
