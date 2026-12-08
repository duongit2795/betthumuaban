<?php
defined('APP') or exit;

/**
 * Link Ân Xá: admin tạo link cho 1 thành viên đang bị xử lý (ở màn xem thông tin thành viên), copy gửi cho người đó.
 * Người đó mở link (không cần đăng nhập) → xem hình phạt + giá → xác nhận → hiện QR chuyển khoản
 * (nội dung riêng ANXA + mã) → bấm "Tôi đã chuyển tiền" → web đồng bộ ngân hàng, thấy tiền là tự ân xá.
 * Tiền vào thẳng tài khoản ngân hàng của chủ nhóm (không qua ví). Link hết hạn sau 3 ngày.
 */
class AmnestyLink
{
    const CODE = 'ANXA';
    const TTL = 259200; // 3 ngày
    const STATUS = ['pending' => 'Chờ thanh toán', 'paid' => 'Đã nhận tiền, chưa gỡ được', 'done' => 'Đã ân xá', 'cancelled' => 'Đã huỷ', 'expired' => 'Hết hạn'];

    public static function url(array $l): string
    {
        return site_url() . '/#/ax/' . $l['token'];
    }

    public static function code(array $l): string
    {
        return self::CODE . (int)$l['id'];
    }

    public static function byToken(string $token): ?array
    {
        if (!preg_match('/^[A-Za-z0-9]{16,40}$/', $token)) return null;
        $l = DB::get('SELECT * FROM amnesty_links WHERE token = ?', [$token]);
        if ($l && $l['status'] === 'pending' && (int)$l['expires_at'] < now()) {
            DB::run("UPDATE amnesty_links SET status = 'expired' WHERE id = ? AND status = 'pending'", [$l['id']]);
            $l['status'] = 'expired';
        }
        return $l;
    }

    /** Admin tạo link (dùng lại link còn hạn cùng giá nếu có) */
    public static function create(array $u, array $m): array
    {
        $group = Repo::group((int)$m['group_id']);
        if (!$group || !$group['active']) throw new HttpError('Nhóm không còn hoạt động');
        $sp = Space::ofGroup($group);
        $w = Wallet::config($sp);
        if (!$w['enabled'] || $w['account_no'] === '') throw new HttpError('Chưa bật nạp tiền / chưa có tài khoản ngân hàng nhận tiền (Nạp tiền & ân xá → Nạp tiền)');
        $cfg = Amnesty::config($sp);
        if (!$cfg['enabled']) throw new HttpError('Chưa bật tính năng Ân xá (Nạp tiền & ân xá → Ân xá)');
        $m = Amnesty::syncTelegram($group, $m['tg_user_id']) ?: $m;
        $combo = Amnesty::combo($m, $cfg);
        if (!$combo) throw new HttpError(Repo::name($m) . ' hiện không bị cấm, cấm chat hay có cảnh cáo — không cần ân xá');
        $old = DB::get("SELECT * FROM amnesty_links WHERE member_id = ? AND status = 'pending' AND expires_at > ? AND price = ? ORDER BY id DESC LIMIT 1", [$m['id'], now() + 3600, $combo['price']]);
        if ($old) return $old;
        DB::run("UPDATE amnesty_links SET status = 'cancelled' WHERE member_id = ? AND status = 'pending'", [$m['id']]);
        $id = DB::insert('amnesty_links', [
            'token' => bin2hex(random_bytes(12)), 'group_id' => (int)$group['id'], 'member_id' => (int)$m['id'], 'tg_user_id' => (string)$m['tg_user_id'],
            'space_id' => $sp, 'price' => $combo['price'], 'status' => 'pending', 'created_by' => $u['display_name'] ?: $u['username'],
            'created_at' => now(), 'expires_at' => now() + self::TTL,
        ]);
        Repo::log((int)$group['id'], $u['username'], 'amnesty_link', $m, 'Tạo link ân xá ' . Wallet::money($combo['price']));
        return DB::get('SELECT * FROM amnesty_links WHERE id = ?', [$id]);
    }

    public static function qr(array $l): ?string
    {
        $c = Wallet::config((int)$l['space_id']);
        if (!$c['account_no']) return null;
        $q = http_build_query(array_filter(['amount' => (int)$l['price'], 'addInfo' => self::code($l), 'accountName' => $c['account_name'] ?: null]));
        return 'https://img.vietqr.io/image/' . rawurlencode($c['bank']) . '-' . rawurlencode($c['account_no']) . '-compact2.png?' . $q;
    }

    /** Dữ liệu trang công khai */
    public static function view(array $l, bool $withPay): array
    {
        $m = DB::get('SELECT * FROM tg_members WHERE id = ?', [$l['member_id']]);
        $group = Repo::group((int)$l['group_id']);
        $parts = [];
        if ($m && $l['status'] === 'pending') {
            foreach (Amnesty::punishments($m) as $k => $desc) $parts[] = ['icon' => Amnesty::KINDS[$k][2], 'label' => Amnesty::KINDS[$k][1], 'desc' => $desc];
        }
        $out = [
            'status' => $l['status'], 'status_label' => self::STATUS[$l['status']] ?? $l['status'],
            'name' => $m ? Repo::name($m) : '', 'username' => $m['username'] ?? null, 'tg_user_id' => (string)$l['tg_user_id'],
            'group' => $group['title'] ?? '', 'price' => (int)$l['price'], 'expires_at' => (int)$l['expires_at'],
            'punishments' => $parts, 'result' => $l['result'], 'invite_link' => $l['status'] === 'done' ? $l['invite_link'] : null,
            'auto' => Wallet::config((int)$l['space_id'])['has_api'],
        ];
        if ($withPay && $l['status'] === 'pending') {
            $c = Wallet::config((int)$l['space_id']);
            $out['pay'] = ['bank' => Wallet::BANKS[$c['bank']] ?? $c['bank'], 'account_no' => $c['account_no'], 'account_name' => $c['account_name'], 'content' => self::code($l), 'qr' => self::qr($l)];
        }
        return $out;
    }

    /** Người được ân xá mở link: kiểm tra trạng thái thật trên Telegram trước khi cho thanh toán */
    public static function open(string $token, bool $confirm): array
    {
        $l = self::byToken($token) ?: throw new HttpError('Link ân xá không tồn tại', 404);
        if ($l['status'] === 'pending') {
            $group = Repo::group((int)$l['group_id']);
            $m = $group ? Amnesty::syncTelegram($group, $l['tg_user_id']) : null;
            if (!$m || !Amnesty::punishments($m)) {
                DB::run("UPDATE amnesty_links SET status = 'cancelled', result = ? WHERE id = ? AND status = 'pending'", ['Không còn hình phạt nào', $l['id']]);
                $l = self::byToken($token);
            }
        }
        return self::view($l, $confirm);
    }

    /** Bấm "Tôi đã chuyển tiền": đồng bộ ngân hàng ngay, thử lại ân xá nếu đã nhận tiền mà chưa gỡ được */
    public static function check(string $token): array
    {
        $l = self::byToken($token) ?: throw new HttpError('Link ân xá không tồn tại', 404);
        $key = 'axcheck_' . $l['id'];
        $last = (int)($_SESSION[$key] ?? 0);
        if ($l['status'] === 'pending' && now() - $last < 10) throw new HttpError('Vui lòng đợi ' . (10 - (now() - $last)) . ' giây rồi kiểm tra lại', 429);
        $_SESSION[$key] = now();
        if ($l['status'] === 'pending') {
            Wallet::sync(true, (int)$l['space_id']);
            $l = self::byToken($token);
        }
        if ($l['status'] === 'paid') {
            self::fulfill($l);
            $l = self::byToken($token);
        }
        return self::view($l, true);
    }

    /**
     * Gọi từ Wallet::sync khi nội dung chuyển khoản có ANXA + mã. Trả về true nếu đã nhận (ghi bank_tx).
     */
    public static function matchPayment(string $desc, int $sp): ?array
    {
        $norm = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $desc));
        if (!preg_match('/' . self::CODE . '(\d{1,9})(?!\d)/', $norm, $mm)) return null;
        $l = DB::get('SELECT * FROM amnesty_links WHERE id = ? AND space_id = ?', [(int)$mm[1], $sp]);
        return $l ?: null;
    }

    /** Tiền đã về cho link → đánh dấu đã trả rồi ân xá. $amount < giá → không nhận (admin xử lý). */
    public static function onPaid(array $l, int $amount, string $txid): bool
    {
        if ($amount < (int)$l['price']) return false;
        if (!in_array($l['status'], ['pending', 'expired', 'cancelled'], true)) return false; // đã trả rồi: giao dịch thừa → admin xử lý
        if (!DB::run("UPDATE amnesty_links SET status = 'paid', paid_at = ?, bank_txid = ?, paid_amount = ? WHERE id = ? AND status IN ('pending','expired','cancelled')", [now(), $txid, $amount, $l['id']])) return false;
        self::fulfill(DB::get('SELECT * FROM amnesty_links WHERE id = ?', [$l['id']]));
        return true;
    }

    /** Admin xác nhận tay đã nhận tiền (khi không có API ngân hàng) */
    public static function markPaid(array $l, string $by): array
    {
        if (!in_array($l['status'], ['pending', 'expired', 'paid'], true)) throw new HttpError('Link này đã xử lý xong');
        if ($l['status'] !== 'paid') {
            DB::run("UPDATE amnesty_links SET status = 'paid', paid_at = ?, paid_amount = price, bank_txid = ? WHERE id = ? AND status IN ('pending','expired')", [now(), mb_substr("manual:$by", 0, 64), $l['id']]);
        }
        self::fulfill(DB::get('SELECT * FROM amnesty_links WHERE id = ?', [$l['id']]));
        $l = DB::get('SELECT * FROM amnesty_links WHERE id = ?', [$l['id']]);
        Repo::log((int)$l['group_id'], $by, 'amnesty_link', DB::get('SELECT * FROM tg_members WHERE id = ?', [$l['member_id']]), 'Xác nhận tay đã nhận tiền link ân xá ' . Wallet::money((int)$l['price']));
        return $l;
    }

    /** Thực hiện ân xá cho link đã nhận tiền */
    public static function fulfill(array $l): void
    {
        if ($l['status'] !== 'paid') return;
        $group = Repo::group((int)$l['group_id']);
        $m = DB::get('SELECT * FROM tg_members WHERE id = ?', [$l['member_id']]);
        if (!$group || !$m) {
            DB::run("UPDATE amnesty_links SET result = ? WHERE id = ?", ['Nhóm / thành viên không còn, admin cần xử lý', $l['id']]);
            return;
        }
        $m = Amnesty::syncTelegram($group, $m['tg_user_id']) ?: $m;
        $cfg = Amnesty::config((int)$l['space_id']);
        $parts = Amnesty::punishments($m, $cfg);
        if (!$parts) {
            DB::run("UPDATE amnesty_links SET status = 'done', done_at = ?, result = ? WHERE id = ? AND status = 'paid'", [now(), 'Đã nhận tiền nhưng không còn hình phạt nào để gỡ', $l['id']]);
            return;
        }
        try {
            $g = Amnesty::grant($group, $m, $cfg, $parts, (int)$l['price'], Repo::name($m), (string)$m['tg_user_id'], true, 'link ân xá');
        } catch (AmnestyFailed $e) {
            DB::run("UPDATE amnesty_links SET result = ? WHERE id = ?", ['Lỗi Telegram: ' . mb_substr($e->getMessage(), 0, 200) . ' — bấm kiểm tra lại sau', $l['id']]);
            return;
        }
        DB::run("UPDATE amnesty_links SET status = 'done', done_at = ?, result = ?, invite_link = ? WHERE id = ? AND status = 'paid'", [now(), 'Đã ' . mb_strtolower($g['label']), $g['invite_link'], $l['id']]);
    }

    /** Link gần đây của 1 thành viên (màn xem thông tin thành viên) */
    public static function forMember(int $memberId): ?array
    {
        $l = DB::get('SELECT * FROM amnesty_links WHERE member_id = ? ORDER BY id DESC LIMIT 1', [$memberId]);
        if (!$l) return null;
        if ($l['status'] === 'pending' && (int)$l['expires_at'] < now()) $l['status'] = 'expired';
        return self::row($l);
    }

    public static function row(array $l): array
    {
        return ['id' => (int)$l['id'], 'url' => self::url($l), 'price' => (int)$l['price'], 'status' => $l['status'], 'status_label' => self::STATUS[$l['status']] ?? $l['status'],
            'content' => self::code($l), 'created_at' => (int)$l['created_at'], 'expires_at' => (int)$l['expires_at'], 'result' => $l['result']];
    }
}
