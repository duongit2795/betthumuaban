<?php
defined('APP') or exit;

/** Xử lý thành viên: dùng chung cho web, lệnh bot, bộ lọc tự động, lệnh tự tạo */
class Mod
{
    const TITLES = [
        'ban' => ['⛔', 'CẤM KHỎI NHÓM'], 'unban' => ['✅', 'GỠ CẤM'], 'kick' => ['👢', 'ĐUỔI KHỎI NHÓM'],
        'mute' => ['🔇', 'CẤM CHAT'], 'unmute' => ['🔊', 'BỎ CẤM CHAT'], 'warn' => ['⚠️', 'CẢNH CÁO'],
        'unwarn' => ['↩️', 'GỠ 1 CẢNH CÁO'], 'resetwarn' => ['🧹', 'XOÁ CẢNH CÁO'], 'points' => ['⭐', 'ĐIỂM'], 'setpoints' => ['⭐', 'ĐẶT ĐIỂM'],
    ];
    const SOURCES = ['telegram' => 'qua Telegram', 'web' => 'qua Web', 'bot' => 'Bot tự động', 'rule' => 'Lệnh tự tạo', 'auto' => 'Tự động'];

    /**
     * @param array $o tgUserId, actor, source, reason, minutes, amount, notify, evidence, api
     */
    public static function run(string $action, array $g, array $o): array
    {
        $uid = $o['tgUserId'];
        $gid = (int)$g['id'];
        $actor = $o['actor'] ?? 'system';
        $source = $o['source'] ?? 'web';
        $reason = trim((string)($o['reason'] ?? ''));
        $ev = $o['evidence'] ?? null;
        $notify = $o['notify'] ?? true;
        $api = $o['api'] ?? Store::api($g);
        $m = Store::member($gid, $uid) ?: Store::upsertMember($gid, ['id' => $uid]);
        $s = Store::settings($g);
        $chat = $g['chat_id'];
        $t = now();
        $facts = [];
        $short = '';
        $meta = ['source' => $source];

        switch ($action) {
            case 'ban':
                $api->call('banChatMember', ['chat_id' => $chat, 'user_id' => $uid]);
                DB::run("UPDATE tg_members SET status = 'banned', muted_until = NULL WHERE id = ?", [$m['id']]);
                $facts[] = ['⏱', 'Thời hạn', 'Vĩnh viễn'];
                break;
            case 'unban':
                $api->call('unbanChatMember', ['chat_id' => $chat, 'user_id' => $uid, 'only_if_banned' => true]);
                DB::run("UPDATE tg_members SET status = 'left', warns = 0 WHERE id = ?", [$m['id']]);
                $facts[] = ['ℹ️', 'Ghi chú', 'Có thể vào lại nhóm, cảnh cáo về 0'];
                break;
            case 'kick':
                $api->call('banChatMember', ['chat_id' => $chat, 'user_id' => $uid, 'until_date' => $t + 40]);
                $api->tryCall('unbanChatMember', ['chat_id' => $chat, 'user_id' => $uid, 'only_if_banned' => true]);
                DB::run("UPDATE tg_members SET status = 'left' WHERE id = ?", [$m['id']]);
                $facts[] = ['ℹ️', 'Ghi chú', 'Có thể vào lại bằng link mời'];
                break;
            case 'mute':
                $mins = max(0, (int)($o['minutes'] ?? $s['mute_minutes']));
                $until = $mins > 0 ? $t + max(60, $mins * 60) : 0;
                $api->call('restrictChatMember', ['chat_id' => $chat, 'user_id' => $uid, 'permissions' => Tg::PERM_NONE, 'use_independent_chat_permissions' => true, 'until_date' => $until]);
                DB::run("UPDATE tg_members SET status = 'muted', muted_until = ? WHERE id = ?", [$until ?: null, $m['id']]);
                $short = duration($mins);
                $facts[] = ['⏱', 'Thời hạn', $mins > 0 ? "$short (đến " . date('H:i d/m', $until) . ')' : 'Vĩnh viễn'];
                $meta += ['minutes' => $mins, 'until' => $until ?: null];
                break;
            case 'unmute':
                $perms = ($c = $api->tryCall('getChat', ['chat_id' => $chat])) && !empty($c['permissions']) ? $c['permissions'] : Tg::permAll();
                $api->call('restrictChatMember', ['chat_id' => $chat, 'user_id' => $uid, 'permissions' => $perms, 'use_independent_chat_permissions' => true]);
                DB::run("UPDATE tg_members SET status = 'member', muted_until = NULL WHERE id = ?", [$m['id']]);
                break;
            case 'warn':
                $w = (int)$m['warns'] + 1;
                $limit = (int)$s['warn_limit'];
                $sub = $s['warn_action'];
                if ($limit > 0 && $w >= $limit) {
                    DB::run('UPDATE tg_members SET warns = 0 WHERE id = ?', [$m['id']]);
                    Store::log($gid, $actor, 'warn', $m, "$w/$limit" . ($reason !== '' ? " · $reason" : ''), $meta + ['warns' => $w, 'limit' => $limit, 'escalate_to' => $sub], $ev);
                    return self::run($sub, $g, ['reason' => "Đủ $w/$limit cảnh cáo" . ($reason !== '' ? " — lần cuối: $reason" : ''), 'source' => 'auto',
                        'minutes' => $sub === 'mute' ? (int)$s['mute_minutes'] : null] + $o);
                }
                DB::run('UPDATE tg_members SET warns = ? WHERE id = ?', [$w, $m['id']]);
                $subLabel = ['ban' => 'cấm khỏi nhóm', 'kick' => 'đuổi khỏi nhóm', 'mute' => 'cấm chat ' . duration((int)$s['mute_minutes'])][$sub] ?? '';
                $facts[] = ['⚠️', 'Cảnh cáo', "<b>$w/" . ($limit ?: '∞') . '</b>' . ($limit > 0 ? ' · thêm ' . ($limit - $w) . " lần nữa sẽ bị $subLabel" : '')];
                $short = "$w/$limit";
                $meta += ['warns' => $w, 'limit' => $limit];
                break;
            case 'unwarn':
                $w = max(0, (int)$m['warns'] - 1);
                DB::run('UPDATE tg_members SET warns = ? WHERE id = ?', [$w, $m['id']]);
                $facts[] = ['⚠️', 'Cảnh cáo còn', "$w/{$s['warn_limit']}"];
                $short = "$w/{$s['warn_limit']}";
                break;
            case 'resetwarn':
                DB::run('UPDATE tg_members SET warns = 0 WHERE id = ?', [$m['id']]);
                $facts[] = ['⚠️', 'Cảnh cáo', "{$m['warns']} → 0"];
                break;
            case 'points':
                $n = (int)($o['amount'] ?? 0);
                if ($n === 0) fail('Số điểm không hợp lệ');
                $new = max(0, (int)$m['points'] + $n);
                DB::run('UPDATE tg_members SET points = ? WHERE id = ?', [$new, $m['id']]);
                $facts[] = ['⭐', $n > 0 ? 'Được cộng' : 'Bị trừ', '<b>' . ($n > 0 ? '+' : '') . "$n điểm</b> ({$m['points']} → $new)"];
                $short = ($n > 0 ? '+' : '') . $n;
                break;
            case 'setpoints':
                $n = max(0, (int)($o['amount'] ?? 0));
                DB::run('UPDATE tg_members SET points = ? WHERE id = ?', [$n, $m['id']]);
                $short = "{$m['points']} → $n";
                $notify = false;
                break;
            default:
                fail('Hành động không hợp lệ');
        }
        if ($reason !== '') $meta['reason'] = $reason;
        if ($link = Store::link($g, $ev['message_id'] ?? null)) $meta['link'] = $link;
        $detail = trim($short . ($short !== '' && $reason !== '' ? ' · ' : '') . $reason);
        Store::log($gid, $actor, $action, $m, $detail !== '' ? $detail : null, $meta, $ev);
        if ($notify && $s['mod_notify']) $api->trySend($chat, self::notice($action, $s, $m, $facts, $reason, $ev, $actor, $source));
        return DB::get('SELECT * FROM tg_members WHERE id = ?', [$m['id']]);
    }

    private static function notice(string $action, array $s, array $m, array $facts, string $reason, ?array $ev, string $actor, string $source): string
    {
        [$ico, $title] = self::TITLES[$action];
        $by = tg_esc(preg_replace('/\s*\((Telegram|Web)\)$/u', '', $actor)) . ' · ' . (self::SOURCES[$source] ?? $source);
        if (!$s['mod_notify_detail']) {
            $line = "$ico " . Store::mention($m) . ' — ' . mb_strtolower($title);
            foreach ($facts as [, $label, $val]) if (in_array($label, ['Thời hạn', 'Cảnh cáo', 'Được cộng', 'Bị trừ'], true)) $line .= " · $val";
            if ($reason !== '') $line .= "\n📝 " . tg_esc($reason);
            return $line . ($s['mod_show_admin'] ? "\n👮 $by" : '');
        }
        $out = ["$ico <b>$title</b>", '👤 ' . Store::mention($m) . (!empty($m['username']) ? ' (@' . tg_esc($m['username']) . ')' : '') . " · <code>{$m['tg_user_id']}</code>"];
        foreach ($facts as [$i, $label, $val]) $out[] = "$i $label: $val";
        if ($reason !== '') $out[] = '📝 Lý do: ' . tg_esc($reason);
        if ($ev && $s['mod_show_evidence'] && in_array($action, ['warn', 'mute', 'kick', 'ban'], true) && trim((string)$ev['text']) !== '') {
            $txt = trim(($ev['kind'] !== 'text' && $ev['media'] ? $ev['media'] . ' ' : '') . $ev['text']);
            $out[] = "💬 Nội dung:\n<blockquote>" . tg_esc(mb_strlen($txt) > 300 ? mb_substr($txt, 0, 300) . '…' : $txt) . '</blockquote>';
        }
        if ($s['mod_show_admin']) $out[] = "👮 Xử lý: $by";
        return implode("\n", $out);
    }

    /** Hết hạn cấm chat → cập nhật trạng thái */
    public static function sweepMutes(): void
    {
        DB::run("UPDATE tg_members SET status = 'member', muted_until = NULL WHERE status = 'muted' AND muted_until > 0 AND muted_until < ?", [now()]);
    }
}
