<?php
defined('APP') or exit;

/**
 * Lệnh tự tạo & trả lời tự động (bảng tg_rules dùng chung với bản chính).
 * KHI: /lệnh, tin chứa / đúng / bắt đầu bằng từ khoá, regex → NẾU: ai dùng, điểm, reply, chờ → THÌ: trả lời, xoá, xử lý…
 */
class Rules
{
    const TRIGGERS = ['command', 'contains', 'exact', 'starts', 'regex'];
    const ACTIONS = ['reply', 'send', 'delete', 'pin', 'points', 'warn', 'mute', 'unmute', 'kick', 'ban', 'unban'];
    const MOD = ['warn', 'mute', 'unmute', 'kick', 'ban', 'unban'];
    const HANDLED = 1;
    const DELETED = 2;

    public static function sanitize(array $in, ?array $old = null): array
    {
        $type = in_array($in['trigger_type'] ?? '', self::TRIGGERS, true) ? $in['trigger_type'] : 'command';
        $v = trim((string)($in['trigger_value'] ?? ''));
        if ($type === 'command') {
            $v = strtolower(ltrim($v, '/'));
            if (!preg_match('/^[a-z0-9_]{1,32}$/', $v)) fail('Tên lệnh chỉ gồm chữ thường không dấu, số, dấu _ (tối đa 32 ký tự)');
            if (isset(Bot::COMMANDS[$v])) fail("/$v là lệnh có sẵn của bot, hãy đặt tên khác");
        } else {
            if ($v === '') fail('Nhập từ khoá kích hoạt');
            if ($type === 'regex' && @preg_match(self::regex($v), '') === false) fail('Regex không hợp lệ');
            $v = mb_substr($v, 0, 500);
        }
        $c = (array)($in['conditions'] ?? []);
        $oc = $old ? (json_decode((string)$old['conditions'], true) ?: []) : [];
        $after = max(0, min(172800, (int)($c['autodel_after'] ?? 30)));
        $cond = array_merge($oc, [ // giữ các điều kiện bản chính có mà SV2 không hiển thị
            'who' => in_array($c['who'] ?? 'all', ['all', 'admin', 'member'], true) ? ($c['who'] ?? 'all') : 'all',
            'min_points' => max(0, (int)($c['min_points'] ?? 0)),
            'require_reply' => !empty($c['require_reply']),
            'cooldown' => max(0, min(31536000, (int)($c['cooldown'] ?? 0))),
            'autodel' => !empty($c['autodel']),
            'autodel_trigger' => !empty($c['autodel']),
            'autodel_reply' => !empty($c['autodel']),
            'autodel_after' => $after, 'autodel_trigger_after' => $after, 'autodel_reply_after' => $after,
        ]);
        $acts = [];
        foreach (array_slice((array)($in['actions'] ?? []), 0, 10) as $a) {
            $t = $a['type'] ?? '';
            if (!in_array($t, self::ACTIONS, true)) continue;
            $x = ['type' => $t, 'who' => ($a['who'] ?? 'sender') === 'target' ? 'target' : 'sender'];
            if ($t === 'reply' || $t === 'send') {
                $x['text'] = mb_substr((string)($a['text'] ?? ''), 0, 4000);
                if (trim($x['text']) === '') fail('Nội dung trả lời đang trống');
            }
            if ($t === 'points') {
                $x['amount'] = max(-100000, min(100000, (int)($a['amount'] ?? 0)));
                if (!$x['amount']) fail('Số điểm phải khác 0');
            }
            if ($t === 'mute') $x['minutes'] = max(0, min(525600, (int)($a['minutes'] ?? 60)));
            if (in_array($t, self::MOD, true)) $x['reason'] = mb_substr((string)($a['reason'] ?? ''), 0, 200);
            $acts[] = $x;
        }
        if (!$acts) fail('Thêm ít nhất 1 hành động');
        $gid = (int)($in['group_id'] ?? 0);
        if ($gid && !Store::group($gid)) fail('Nhóm không tồn tại');
        $name = trim((string)($in['name'] ?? '')) ?: ($type === 'command' ? "/$v" : mb_substr($v, 0, 60));
        return ['group_id' => $gid ?: null, 'name' => mb_substr($name, 0, 120), 'trigger_type' => $type, 'trigger_value' => $v,
            'conditions' => json_encode($cond, JSON_UNESCAPED_UNICODE), 'actions' => json_encode($acts, JSON_UNESCAPED_UNICODE),
            'enabled' => !array_key_exists('enabled', $in) || !empty($in['enabled']) ? 1 : 0, 'show_in_menu' => !empty($in['show_in_menu']) ? 1 : 0];
    }

    public static function row(array $r): array
    {
        return ['id' => (int)$r['id'], 'group_id' => $r['group_id'] ? (int)$r['group_id'] : null, 'group_title' => $r['group_title'] ?? null,
            'name' => $r['name'], 'trigger_type' => $r['trigger_type'], 'trigger_value' => $r['trigger_value'],
            'conditions' => json_decode((string)$r['conditions'], true) ?: [], 'actions' => json_decode((string)$r['actions'], true) ?: [],
            'enabled' => (int)$r['enabled'], 'show_in_menu' => (int)$r['show_in_menu'], 'uses' => (int)$r['uses'], 'last_used' => $r['last_used'] ? (int)$r['last_used'] : null,
            'supported' => in_array($r['trigger_type'], self::TRIGGERS, true)];
    }

    private static function regex(string $v): string { return '~' . str_replace('~', '\~', $v) . '~iu'; }
    private static function words(string $v): array { return array_values(array_filter(array_map('trim', preg_split('/[|\n]/u', $v)), 'strlen')); }

    /** Chạy khi có tin nhắn nhóm. Trả về cờ HANDLED (đã xử lý lệnh) | DELETED (tin đã bị xoá) */
    public static function run(Tg $api, array $bot, array $g, array $msg, array $m, bool $isAdmin, string $text, callable $isAdminFn): int
    {
        $rules = DB::all("SELECT * FROM tg_rules WHERE enabled = 1 AND trigger_type IN ('command','contains','exact','starts','regex') AND (group_id IS NULL OR group_id = ?) ORDER BY priority DESC, id ASC", [$g['id']]);
        if (!$rules || $text === '') return 0;
        $cmd = null; $cmdArgs = '';
        if (preg_match('~^/([a-zA-Z0-9_]+)(?:@([a-zA-Z0-9_]+))?(?:\s+(.*))?$~s', $text, $mm) && (empty($mm[2]) || strcasecmp($mm[2], (string)$bot['username']) === 0)) {
            $cmd = strtolower($mm[1]);
            $cmdArgs = trim($mm[3] ?? '');
        }
        $flags = 0; $fired = 0;
        foreach ($rules as $r) {
            $args = null;
            $v = $r['trigger_value'];
            switch ($r['trigger_type']) {
                case 'command': if ($cmd === $v) $args = $cmdArgs; break;
                case 'contains': foreach (self::words($v) as $w) if (mb_stripos($text, $w) !== false) { $args = $text; break; } break;
                case 'exact': foreach (self::words($v) as $w) if (mb_strtolower(trim($text)) === mb_strtolower($w)) { $args = ''; break; } break;
                case 'starts': foreach (self::words($v) as $w) if (mb_stripos($text, $w) === 0) { $args = trim(mb_substr($text, mb_strlen($w))); break; } break;
                case 'regex': if (@preg_match(self::regex($v), $text, $rm)) $args = $rm[1] ?? $rm[0]; break;
            }
            if ($args === null || ($r['trigger_type'] !== 'command' && $cmd !== null)) continue;
            $isCmd = $r['trigger_type'] === 'command';
            if (self::exec($api, $bot, $g, $msg, $m, $isAdmin, $r, $args, $isAdminFn, $isCmd)) $flags |= self::DELETED;
            if ($isCmd) return $flags | self::HANDLED;
            if (++$fired >= 3 || ($flags & self::DELETED)) break;
        }
        return $flags;
    }

    private static function exec(Tg $api, array $bot, array $g, array $msg, array $m, bool $isAdmin, array $r, string $args, callable $isAdminFn, bool $isCmd): bool
    {
        $c = json_decode((string)$r['conditions'], true) ?: [];
        $acts = json_decode((string)$r['actions'], true) ?: [];
        $chat = $msg['chat']['id'];
        $gid = (int)$g['id'];
        $sent = [];
        $deleted = false;
        $ran = false;
        $say = function (string $t) use ($api, $msg, $isCmd, &$sent) {
            if (!$isCmd) return;
            $res = $api->trySend($msg['chat']['id'], $t, ['reply_parameters' => ['message_id' => $msg['message_id'], 'allow_sending_without_reply' => true]]);
            if (!empty($res['message_id'])) $sent[] = $res['message_id'];
        };
        $tm = $msg['reply_to_message'] ?? null;
        $target = $tm && isset($tm['from']) && empty($tm['forum_topic_created']) && (string)$tm['from']['id'] !== (string)$bot['tg_bot_id'] ? Store::upsertMember($gid, $tm['from']) : null;
        $who = $c['who'] ?? 'all';
        $cd = (int)($c['cooldown'] ?? 0);
        $last = $cd > 0 ? (int)DB::val('SELECT last_at FROM tg_rule_hits WHERE rule_id = ? AND group_id = ? AND tg_user_id = ?', [$r['id'], $gid, $m['tg_user_id']]) : 0;
        if ($who === 'member' && $isAdmin) return false;
        if ($who === 'admin' && !$isAdmin) $say('⛔ Chỉ quản trị viên dùng được lệnh này.');
        elseif (($mp = (int)($c['min_points'] ?? 0)) > 0 && (int)$m['points'] < $mp) $say("⭐ Cần ít nhất <b>$mp</b> điểm (bạn có {$m['points']}).");
        elseif (!empty($c['require_reply']) && !$target) $say('↩️ Hãy reply tin nhắn của một thành viên khi dùng lệnh này.');
        elseif ($cd > 0 && ($left = $last + $cd - now()) > 0) $say('⏳ Đợi thêm <b>' . duration((int)ceil($left / 60)) . '</b> nữa nhé.');
        else {
            $ran = true;
            if ($cd > 0) Store::cooldown((int)$r['id'], $gid, $m['tg_user_id'], 0);
            DB::run('UPDATE tg_rules SET uses = uses + 1, last_used = ? WHERE id = ?', [now(), $r['id']]);
            $actor = ($isCmd ? '/' . $r['trigger_value'] : $r['name']) . ' (lệnh tự tạo)';
            foreach ($acts as $a) {
                $isT = ($a['who'] ?? 'sender') === 'target';
                $sub = $isT ? $target : $m;
                try {
                    switch ($a['type']) {
                        case 'reply':
                        case 'send':
                            $ex = $a['type'] === 'reply' ? ['reply_parameters' => ['message_id' => $isT && $tm ? $tm['message_id'] : $msg['message_id'], 'allow_sending_without_reply' => true]] : [];
                            if (!empty($msg['is_topic_message']) && isset($msg['message_thread_id'])) $ex['message_thread_id'] = $msg['message_thread_id'];
                            $res = $api->trySend($chat, self::vars((string)$a['text'], $g, $m, $target, $args), $ex);
                            if (!empty($res['message_id'])) $sent[] = $res['message_id'];
                            break;
                        case 'delete':
                            $mid = $isT ? ($tm['message_id'] ?? null) : $msg['message_id'];
                            if ($mid) { $api->tryCall('deleteMessage', ['chat_id' => $chat, 'message_id' => $mid]); if (!$isT) $deleted = true; }
                            break;
                        case 'pin':
                            $mid = $isT ? ($tm['message_id'] ?? null) : $msg['message_id'];
                            if ($mid) $api->tryCall('pinChatMessage', ['chat_id' => $chat, 'message_id' => $mid, 'disable_notification' => true]);
                            break;
                        case 'points':
                            if (!$sub) break;
                            if ($isT && $a['amount'] > 0 && $sub['tg_user_id'] == $m['tg_user_id']) { $say('🙅 Không thể tự tặng điểm cho mình.'); break 2; }
                            $cur = (int)DB::val('SELECT points FROM tg_members WHERE id = ?', [$sub['id']]);
                            DB::run('UPDATE tg_members SET points = ? WHERE id = ?', [max(0, $cur + (int)$a['amount']), $sub['id']]);
                            Store::log($gid, $actor, 'points', $sub, ($a['amount'] > 0 ? '+' : '') . $a['amount'], ['source' => 'rule']);
                            break;
                        default:
                            if (!$sub || !in_array($a['type'], self::MOD, true)) break;
                            if (in_array($a['type'], ['warn', 'mute', 'kick', 'ban'], true) && $isAdminFn((int)$sub['tg_user_id'])) { $say('⛔ Không thể xử lý quản trị viên.'); break; }
                            Mod::run($a['type'], $g, ['tgUserId' => $sub['tg_user_id'], 'actor' => $actor, 'source' => 'rule', 'reason' => $a['reason'] ?? '',
                                'minutes' => $a['minutes'] ?? null, 'evidence' => Store::evidence($isT ? $tm : $msg), 'api' => $api]);
                    }
                } catch (Throwable $e) {
                    $say('❌ ' . tg_esc($e->getMessage()));
                }
            }
        }
        // Tự động xoá lệnh + tin trả lời
        if (!empty($c['autodel']) && ($isCmd || $ran)) {
            $after = (int)($c['autodel_after'] ?? 30);
            if (!$deleted && !empty($c['autodel_trigger'])) { Chat::delLater($api, (int)$bot['id'], $chat, [$msg['message_id']], (int)($c['autodel_trigger_after'] ?? $after)); $deleted = ((int)($c['autodel_trigger_after'] ?? $after)) === 0; }
            if (!empty($c['autodel_reply'])) Chat::delLater($api, (int)$bot['id'], $chat, $sent, (int)($c['autodel_reply_after'] ?? $after));
        }
        return $deleted;
    }

    /** Biến trong nội dung trả lời */
    public static function vars(string $text, array $g, array $m, ?array $t, string $args): string
    {
        if (!str_contains($text, '{')) return $text;
        $m = DB::get('SELECT * FROM tg_members WHERE id = ?', [$m['id']]) ?: $m;
        $u = function (?array $x, string $p) use ($g) {
            if (!$x) return [];
            return ["{{$p}name}" => tg_esc(Store::name($x)), "{{$p}mention}" => Store::mention($x), "{{$p}id}" => (string)$x['tg_user_id'],
                "{{$p}username}" => !empty($x['username']) ? '@' . tg_esc($x['username']) : tg_esc(Store::name($x)),
                "{{$p}points}" => (string)$x['points'], "{{$p}messages}" => (string)$x['messages'], "{{$p}warns}" => (string)$x['warns'],
                "{{$p}rank}" => (string)(1 + (int)DB::val('SELECT COUNT(*) FROM tg_members WHERE group_id = ? AND is_bot = 0 AND points > ?', [$g['id'], $x['points']]))];
        };
        return strtr($text, $u($m, '') + $u($t, 'target_') + ['{args}' => tg_esc($args), '{group}' => tg_esc($g['title']),
            '{count}' => (string)$g['member_count'], '{date}' => date('d/m/Y'), '{time}' => date('H:i')]);
    }
}
