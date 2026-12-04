<?php
defined('APP') or exit;

/**
 * Band người bạn ghét: thành viên trả phí từ ví (mặc định 300.000đ), nhập @username → bot cấm người đó khỏi nhóm.
 * Trừ tiền trước, cấm trên Telegram, lỗi thì hoàn tiền tự động.
 * Người bị band vẫn dùng được Ân xá (trả phí gỡ band) và Yêu cầu mở band như mọi người bị cấm khác.
 */
class HateBan
{
    const DEFAULT_MESSAGE = "😈 <b>BAND NGƯỜI BẠN GHÉT</b>\n👤 Bị band: {member}\n💸 Người trả tiền: {payer}\n💰 Phí: <b>{price}</b>\n🕒 Lúc: {time}\n\n🕊 Người bị band vẫn có thể mở band (ân xá / gửi yêu cầu) trên web.";

    public static function config(int $sp = 0): array
    {
        $g = fn($k, $d) => Space::get($k, $sp, $d);
        return [
            'enabled' => $g('hateban_enabled', '0') === '1' && Space::allows($sp, 'hateban') && ($sp === 0 || Wallet::config($sp)['enabled']),
            'enabled_raw' => $g('hateban_enabled', '0') === '1',
            'price' => max(1000, (int)$g('hateban_price', '300000')),
            'protect_vip' => $g('hateban_protect_vip', '1') === '1',
            'amnesty_extra' => max(0, (int)$g('hateban_amnesty_extra', '100000')), // phụ phí ân xá cho người bị band trả phí
            'notify' => $g('hateban_notify', '1') === '1',
            'message' => (string)($g('hateban_message', '') ?: self::DEFAULT_MESSAGE),
            'note' => (string)$g('hateban_note', ''),
        ];
    }

    public static function saveConfig(array $in, int $sp = 0): array
    {
        foreach (['enabled', 'protect_vip', 'notify'] as $k) {
            if (array_key_exists($k, $in)) Space::set("hateban_$k", $sp, !empty($in[$k]) ? '1' : '0');
        }
        if (isset($in['price'])) {
            $p = (int)$in['price'];
            if ($p < 1000) throw new HttpError('Giá band tối thiểu 1.000đ');
            Space::set('hateban_price', $sp, (string)min(1000000000, $p));
        }
        if (isset($in['amnesty_extra'])) Space::set('hateban_amnesty_extra', $sp, (string)max(0, min(1000000000, (int)$in['amnesty_extra'])));
        if (isset($in['message'])) {
            $m = trim((string)$in['message']);
            Space::set('hateban_message', $sp, $m === self::DEFAULT_MESSAGE ? '' : mb_substr($m, 0, 2000));
        }
        if (isset($in['note'])) Space::set('hateban_note', $sp, mb_substr(trim((string)$in['note']), 0, 500));
        return self::config($sp);
    }

    /** Người này đang bị cấm do band trả phí? (lần cấm gần nhất trong nhóm là band trả phí) */
    public static function isHateBanned(array $m): bool
    {
        if (($m['status'] ?? '') !== 'banned') return false;
        $meta = DB::val("SELECT meta FROM app_logs WHERE group_id = ? AND target_tg_id = ? AND action IN ('ban','unban') ORDER BY id DESC LIMIT 1", [$m['group_id'], $m['tg_user_id']]);
        return ($meta && (json_decode((string)$meta, true)['source'] ?? '') === 'hateban');
    }

    /** Phụ phí cộng thêm vào giá ân xá (0 nếu không bị band trả phí) */
    public static function amnestyExtra(array $m): int
    {
        return self::isHateBanned($m) ? self::config(Space::ofGroupId((int)$m['group_id']))['amnesty_extra'] : 0;
    }

    /** Nhóm người này được band người khác: nhóm họ đang tham gia (admin web: tất cả) */
    public static function groupIds(array $u): ?array
    {
        return Amnesty::groupIds($u);
    }

    private static function checkGroup(array $u, ?array $group): array
    {
        if (!$group || !$group['active']) throw new HttpError('Chọn nhóm', 404);
        $ids = self::groupIds($u);
        if ($ids !== null && !in_array((int)$group['id'], $ids, true)) throw new HttpError('Bạn phải đang ở trong nhóm này mới band được người khác', 403);
        $cfg = self::config(Space::ofGroup($group));
        if (!$cfg['enabled']) throw new HttpError('Nhóm này chưa bật tính năng Band người bạn ghét');
        return $cfg;
    }

    /** Lý do không band được người này (null = band được) */
    public static function blocked(array $u, array $group, array $m, array $cfg): ?string
    {
        if (!empty($m['is_bot'])) return 'Không thể band bot';
        if ($u['tg_user_id'] && (string)$u['tg_user_id'] === (string)$m['tg_user_id']) return 'Không thể tự band chính mình';
        if ($m['status'] === 'banned') return Repo::name($m) . ' đang bị band rồi';
        if (!in_array($m['status'], ['member', 'muted'], true)) return Repo::name($m) . ' hiện không ở trong nhóm';
        $admins = array_map('intval', Repo::tgAdmins($group, Repo::apiForGroup($group)));
        if (!empty($m['is_admin']) || in_array((int)$m['tg_user_id'], $admins, true)) return 'Không thể band quản trị viên nhóm';
        if ($cfg['protect_vip'] && Vip::active($m['tg_user_id'], (int)$group['id'])) return Repo::name($m) . ' là VIP, được bảo vệ khỏi band trả phí';
        return null;
    }

    /** Tìm người cần band theo @username / ID trong nhóm, kiểm tra trạng thái thật trên Telegram */
    public static function lookup(array $u, array $group, string $who): array
    {
        $cfg = self::checkGroup($u, $group);
        $who = trim($who);
        if (preg_match('/^\d{4,15}$/', $who)) {
            $tgId = $who;
        } elseif (preg_match('/^@?([A-Za-z0-9_]{4,32})$/', $who, $mm)) {
            $tgId = DB::val('SELECT tg_user_id FROM tg_members WHERE group_id = ? AND LOWER(username) = LOWER(?)', [$group['id'], $mm[1]]);
            if (!$tgId) throw new HttpError('Không tìm thấy @' . $mm[1] . ' trong nhóm này (người đó cần từng nhắn tin trong nhóm)', 404);
        } else {
            throw new HttpError('Nhập @username (hoặc ID Telegram) của người cần band');
        }
        try {
            $m = Amnesty::syncTelegram($group, $tgId);
        } catch (HttpError $e) {
            throw new HttpError('Không thể band bot');
        }
        if (!$m) throw new HttpError('Người này không ở trong nhóm', 404);
        if ($why = self::blocked($u, $group, $m, $cfg)) throw new HttpError($why);
        return $m;
    }

    /** Thực hiện band. Trả về [member, balance, price] */
    public static function perform(array $u, int $memberId): array
    {
        $m = DB::get('SELECT * FROM tg_members WHERE id = ?', [$memberId]) ?: throw new HttpError('Không tìm thấy thành viên', 404);
        $group = Repo::group((int)$m['group_id']);
        $cfg = self::checkGroup($u, $group);
        $sp = Space::ofGroup($group); // tiền vào ví của chủ nhóm
        $m = Amnesty::syncTelegram($group, $m['tg_user_id']) ?: $m; // trạng thái thật trước khi trừ tiền
        if ($why = self::blocked($u, $group, $m, $cfg)) throw new HttpError($why);

        $price = $cfg['price'];
        $payer = $u['display_name'] ?: $u['username'];
        $who = Repo::name($m);

        // 1. Trừ tiền (nguyên tử, không đủ thì báo lỗi)
        $balance = Wallet::debit((int)$u['id'], $price, 'hateban', "Band: $who ({$group['title']})",
            ['group_id' => (int)$group['id'], 'member_id' => (int)$m['id'], 'tg_user_id' => (string)$m['tg_user_id']], $sp);
        $txId = (int)DB::val("SELECT MAX(id) FROM wallet_tx WHERE user_id = ? AND type = 'hateban'", [$u['id']]);

        // 2. Cấm trên Telegram; lỗi → hoàn tiền
        try {
            $after = Moderation::perform('ban', $group, [
                'tgUserId' => $m['tg_user_id'], 'actor' => $payer . ' (band trả phí)', 'source' => 'hateban', 'actorTgId' => $u['tg_user_id'],
                'reason' => 'Band người bạn ghét, trả phí ' . Wallet::money($price), 'notify' => false,
                'meta' => ['hateban' => ['price' => $price, 'payer_id' => (int)$u['id'], 'payer' => $payer]],
            ]);
        } catch (Throwable $e) {
            DB::run("UPDATE wallet_tx SET type = 'hateban_fail' WHERE id = ?", [$txId]);
            Wallet::credit((int)$u['id'], $price, 'refund', "Hoàn tiền band thất bại — $who", null, ['error' => mb_substr($e->getMessage(), 0, 200)], $sp);
            throw new HttpError('Không band được trên Telegram (' . $e->getMessage() . '). Đã hoàn lại ' . Wallet::money($price) . ' vào ví.');
        }

        // 3. Thông báo
        $api = Repo::apiForGroup($group);
        if ($api) {
            if ($cfg['notify']) {
                $api->trySend($group['chat_id'], strtr($cfg['message'], [
                    '{member}' => Repo::mention($m), '{member_name}' => tg_esc($who), '{member_id}' => (string)$m['tg_user_id'],
                    '{payer}' => tg_esc($payer), '{price}' => Wallet::money($price), '{group}' => tg_esc($group['title']), '{time}' => date('H:i d/m/Y'),
                ]));
            }
            // Báo người bị band cách mở band
            $ways = [];
            if (($ac = Amnesty::config($sp))['enabled']) $ways[] = '🕊 Ân xá (gỡ band ngay, phí ' . Wallet::money($ac['price'] + $cfg['amnesty_extra']) . '): ' . tg_esc(site_url()) . '/#/amnesty' . ($sp ? "/$sp" : '');
            if (UnbanRequest::applies($group)) $ways[] = '📨 Gửi yêu cầu mở band cho admin: ' . tg_esc(UnbanRequest::link($group));
            $api->trySend($m['tg_user_id'], "😈 Bạn đã bị <b>band</b> khỏi nhóm <b>" . tg_esc($group['title']) . "</b> (band trả phí).\n"
                . ($ways ? "\nBạn vẫn có thể mở band:\n" . implode("\n", $ways) : "\nLiên hệ admin nhóm nếu muốn được mở band."));
            if ($u['tg_user_id']) {
                $api->trySend($u['tg_user_id'], "😈 Đã band <b>" . tg_esc($who) . "</b> khỏi nhóm " . tg_esc($group['title']) . ' — ' . Wallet::money($price) . "\n💳 Số dư còn: <b>" . Wallet::money($balance) . '</b>');
            }
        }
        return ['member' => $after, 'balance' => $balance, 'price' => $price, 'space' => $sp];
    }
}
