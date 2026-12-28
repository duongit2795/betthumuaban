<?php
defined('APP') or exit;

/**
 * Ủng hộ (donate): người ủng hộ nhập số tiền trên web → QR chuyển khoản nội dung UNGHO + mã.
 * Đồng bộ ngân hàng thấy nội dung UNGHO… → ghi nhận, gửi lời cảm ơn + top ủng hộ vào nhóm kèm nút "Ủng hộ".
 * Chuyển khoản ghi "UNGHO" không có mã hợp lệ vẫn được ghi nhận (Ẩn danh).
 * Theo không gian (0 = web chính, N = khách thuê): tiền vào tài khoản ngân hàng nhận tiền của không gian đó.
 */
class Donate
{
    const CODE = 'UNGHO';
    const TTL = 172800; // 2 ngày
    const DEFAULT_MESSAGE = "💝 <b>CẢM ƠN ỦNG HỘ</b>\n🙏 {name} vừa ủng hộ <b>{amount}</b>\n{message}\n🏆 <b>Top ủng hộ</b>\n{top}";
    const DEFAULT_BUTTON = '💝 Ủng hộ Domino';
    /** Mạng USDT: [tên, mẫu địa chỉ ví, link tra cứu giao dịch] */
    const NETWORKS = [
        'TRC20' => ['Tron (TRC20)', '/^T[1-9A-HJ-NP-Za-km-z]{33}$/', 'https://tronscan.org/#/transaction/'],
        'BEP20' => ['BNB Smart Chain (BEP20)', '/^0x[0-9a-fA-F]{40}$/', 'https://bscscan.com/tx/'],
        'ERC20' => ['Ethereum (ERC20)', '/^0x[0-9a-fA-F]{40}$/', 'https://etherscan.io/tx/'],
        'POLYGON' => ['Polygon', '/^0x[0-9a-fA-F]{40}$/', 'https://polygonscan.com/tx/'],
        'ARB' => ['Arbitrum One', '/^0x[0-9a-fA-F]{40}$/', 'https://arbiscan.io/tx/'],
        'SOL' => ['Solana (SPL)', '/^[1-9A-HJ-NP-Za-km-z]{32,44}$/', 'https://solscan.io/tx/'],
        'TON' => ['TON', '/^(?:[A-Za-z0-9_-]{48}|-?\d:[0-9a-fA-F]{64})$/', 'https://tonviewer.com/transaction/'],
    ];
    const USDT_PRESETS = [5, 10, 20, 50, 100];
    const STATUS = ['pending' => 'Chờ chuyển', 'review' => 'Chờ duyệt', 'paid' => 'Đã nhận', 'rejected' => 'Từ chối'];

    public static function config(int $sp = 0): array
    {
        $g = fn($k, $d) => Space::get($k, $sp, $d);
        $w = Wallet::config($sp);
        $usdt = self::usdtConfig($sp);
        return [
            // Bật khi có tài khoản ngân hàng hoặc ví USDT
            'enabled' => $g('donate_enabled', '0') === '1' && ($w['account_no'] !== '' || $usdt['ready']),
            'enabled_raw' => $g('donate_enabled', '0') === '1',
            'bank' => $w['account_no'] !== '',
            'usdt' => $usdt,
            'min' => max(1000, (int)$g('donate_min', '10000')),
            'button' => (string)($g('donate_button', '') ?: self::DEFAULT_BUTTON),
            'message' => (string)($g('donate_message', '') ?: self::DEFAULT_MESSAGE),
            'title' => (string)$g('donate_title', ''),
            'groups' => array_values(array_filter(array_map('intval', json_decode((string)$g('donate_groups', '[]'), true) ?: []))),
            'top' => max(3, min(20, (int)$g('donate_top', '5'))),
            'image' => $g('donate_image', '1') === '1', // gửi kèm ảnh bảng top
            'img' => self::imgConfig([
                'title' => $g('donate_img_title', ''), 'sub' => $g('donate_img_sub', ''), 'total' => $g('donate_img_total', ''), 'footer' => $g('donate_img_footer', ''),
                'theme' => $g('donate_img_theme', ''), 'limit' => $g('donate_img_limit', ''), 'username' => $g('donate_img_username', '1'), 'count' => $g('donate_img_count', '1'),
                'blur' => $g('donate_img_blur', 'none'),
            ]),
            'mask_text' => $g('donate_mask_text', '0') === '1', // che tên trong tin nhắn Telegram + trang ủng hộ
            'auto' => $w['enabled'] && $w['has_api'],
        ];
    }

    /** Ví USDT nhận ủng hộ (admin duyệt tay) */
    public static function usdtConfig(int $sp = 0): array
    {
        $g = fn($k, $d) => Space::get($k, $sp, $d);
        $wallets = [];
        foreach (json_decode((string)$g('donate_usdt_wallets', '[]'), true) ?: [] as $w) {
            if (isset(self::NETWORKS[$w['network'] ?? '']) && !empty($w['address'])) $wallets[] = ['network' => $w['network'], 'label' => self::NETWORKS[$w['network']][0], 'address' => (string)$w['address']];
        }
        $enabled = $g('donate_usdt_enabled', '0') === '1';
        return [
            'enabled' => $enabled, 'ready' => $enabled && (bool)$wallets, 'wallets' => $wallets,
            'rate' => max(1000, (int)$g('donate_usdt_rate', '25500')),      // 1 USDT = ? đ (tính vào tổng / top)
            'min' => max(0.1, (float)$g('donate_usdt_min', '1')),
            'presets' => self::USDT_PRESETS,
        ];
    }

    public static function usdtFmt($v): string
    {
        $v = round((float)$v, 2);
        return rtrim(rtrim(number_format($v, 2, ',', '.'), '0'), ',') . ' USDT';
    }

    private static function parseUsdt($v): float
    {
        $v = trim(str_replace(' ', '', (string)$v));
        if (preg_match('/^\d+,\d{1,6}$/', $v)) $v = str_replace(',', '.', $v);
        $v = str_replace(',', '', $v);
        return is_numeric($v) ? round((float)$v, 2) : 0.0;
    }

    public static function saveConfig(array $in, int $sp = 0): array
    {
        if (isset($in['usdt']) && is_array($in['usdt'])) {
            $u = $in['usdt'];
            // Kiểm tra ví trước, sai thì không lưu gì
            if (isset($u['wallets']) && is_array($u['wallets'])) {
                $out = [];
                foreach (array_slice($u['wallets'], 0, 5) as $w) {
                    $net = strtoupper(trim((string)($w['network'] ?? '')));
                    $addr = trim((string)($w['address'] ?? ''));
                    if ($addr === '') continue;
                    if (!isset(self::NETWORKS[$net])) throw new HttpError('Mạng USDT không hợp lệ');
                    if (!preg_match(self::NETWORKS[$net][1], $addr)) throw new HttpError('Địa chỉ ví ' . self::NETWORKS[$net][0] . ' không hợp lệ: ' . mb_substr($addr, 0, 60));
                    $out[] = ['network' => $net, 'address' => $addr];
                }
                if (!empty($u['enabled']) && !$out) throw new HttpError('Nhập ít nhất 1 địa chỉ ví USDT');
                Space::set('donate_usdt_wallets', $sp, json_encode($out));
            }
            if (array_key_exists('enabled', $u)) Space::set('donate_usdt_enabled', $sp, !empty($u['enabled']) ? '1' : '0');
            if (isset($u['rate'])) Space::set('donate_usdt_rate', $sp, (string)max(1000, min(1000000, (int)preg_replace('/\D/', '', (string)$u['rate']))));
            if (isset($u['min'])) Space::set('donate_usdt_min', $sp, (string)max(0.1, min(100000, self::parseUsdt($u['min']) ?: 1)));
        }
        if (array_key_exists('enabled', $in)) Space::set('donate_enabled', $sp, !empty($in['enabled']) ? '1' : '0');
        if (array_key_exists('image', $in)) Space::set('donate_image', $sp, !empty($in['image']) ? '1' : '0');
        if (isset($in['min'])) Space::set('donate_min', $sp, (string)max(1000, min(100000000, (int)$in['min'])));
        if (isset($in['top'])) Space::set('donate_top', $sp, (string)max(3, min(20, (int)$in['top'])));
        if (isset($in['button'])) { $b = trim(mb_substr((string)$in['button'], 0, 40)); Space::set('donate_button', $sp, $b === self::DEFAULT_BUTTON ? '' : $b); }
        if (isset($in['title'])) Space::set('donate_title', $sp, trim(mb_substr((string)$in['title'], 0, 500)));
        if (isset($in['message'])) { $m = trim((string)$in['message']); Space::set('donate_message', $sp, $m === self::DEFAULT_MESSAGE ? '' : mb_substr($m, 0, 2000)); }
        if (isset($in['img']) && is_array($in['img'])) {
            $c = self::imgConfig($in['img']);
            foreach (['title', 'sub', 'total', 'footer'] as $k) Space::set('donate_img_' . $k, $sp, $c[$k] === self::IMG_DEFAULT[$k] ? '' : ($c[$k] === '' ? '-' : $c[$k]));
            Space::set('donate_img_theme', $sp, $c['theme']);
            Space::set('donate_img_limit', $sp, (string)$c['limit']);
            Space::set('donate_img_username', $sp, $c['username'] ? '1' : '0');
            Space::set('donate_img_count', $sp, $c['count'] ? '1' : '0');
            Space::set('donate_img_blur', $sp, $c['blur']);
        }
        if (array_key_exists('mask_text', $in)) Space::set('donate_mask_text', $sp, !empty($in['mask_text']) ? '1' : '0');
        if (isset($in['groups'])) {
            $ids = array_values(array_unique(array_map('intval', array_filter((array)$in['groups'], 'is_numeric'))));
            Space::set('donate_groups', $sp, json_encode($ids));
        }
        return self::config($sp);
    }

    public static function code(array $d): string
    {
        return self::CODE . (int)$d['id'];
    }

    /** Link trang ủng hộ (gắn nhóm nếu có để lời cảm ơn gửi đúng nhóm) */
    public static function link(?array $group = null, int $sp = 0): string
    {
        return site_url() . '/#/donate' . ($group ? '/' . (int)$group['id'] : ($sp ? '/s' . $sp : ''));
    }

    /** Nhóm được chọn để gửi lời cảm ơn (đang hoạt động, thuộc không gian; admin giới hạn được) */
    public static function groups(int $sp): array
    {
        $c = self::config($sp);
        $rows = DB::all('SELECT g.id, g.title FROM tg_groups g WHERE g.active = 1 AND ' . Space::groupsSql($sp, 'g') . ' ORDER BY g.title');
        if ($c['groups']) $rows = array_values(array_filter($rows, fn($g) => in_array((int)$g['id'], $c['groups'], true)));
        return array_map(fn($g) => ['id' => (int)$g['id'], 'title' => $g['title']], $rows);
    }

    private static function displayName(array $d): string
    {
        if ($d['anon']) return 'Ẩn danh';
        if ($d['name'] !== '' && $d['name'] !== null) return $d['name'];
        return !empty($d['username']) ? '@' . $d['username'] : 'Ẩn danh';
    }

    /** Che tên: mỗi chữ giữ ký tự đầu, VD "Nguyễn Minh Anh" → "N*** M*** A***" */
    public static function maskName(string $name): string
    {
        $name = trim($name);
        if ($name === '' || $name === 'Ẩn danh') return $name;
        if ($name[0] === '@') return self::maskUser(substr($name, 1));
        $words = preg_split('/\s+/u', $name);
        $out = array_map(fn($w) => preg_match('/^[\p{L}\p{N}]/u', $w) ? mb_substr($w, 0, 1) . '***' : $w, array_slice($words, 0, 3));
        return implode(' ', $out) . (count($words) > 3 ? '…' : '');
    }

    /** Che @username, VD "minhanh" → "@mi***" */
    public static function maskUser(?string $u): string
    {
        return $u ? '@' . mb_substr($u, 0, 2) . '***' : '';
    }

    /** Che tên trong danh sách top / gần đây (khi bật "che tên" cho tin nhắn & trang ủng hộ) */
    public static function maskRows(array $rows, int $sp): array
    {
        if (!self::config($sp)['mask_text']) return $rows;
        return array_map(function ($r) {
            $r['name'] = self::maskName($r['name']);
            if (!empty($r['username'])) $r['username'] = substr(self::maskUser($r['username']), 1);
            return $r;
        }, $rows);
    }

    /** @username đã ghi (ẩn khi ủng hộ ẩn danh) */
    private static function uname(array $d): ?string
    {
        return !$d['anon'] && !empty($d['username']) ? (string)$d['username'] : null;
    }

    /** Tên + @username cho tin Telegram, VD <b>Anh Tuấn</b> (@tuan99) */
    private static function tgWho(string $name, ?string $username): string
    {
        $u = $username ? ' (@' . tg_esc($username) . ')' : '';
        return '<b>' . tg_esc($name) . '</b>' . ($username && $name === '@' . $username ? '' : $u);
    }

    /** Chuẩn hoá @username Telegram (bỏ @, kiểm tra hợp lệ) */
    public static function cleanUsername(string $s): string
    {
        $s = ltrim(trim($s), '@');
        if (preg_match('~(?:t\.me|telegram\.me)/([A-Za-z0-9_]+)~i', $s, $m)) $s = $m[1]; // dán link t.me/...
        if ($s === '') return '';
        if (!preg_match('/^[A-Za-z][A-Za-z0-9_]{3,31}$/', $s)) throw new HttpError('@username Telegram không hợp lệ (5–32 ký tự: chữ, số, dấu _)');
        return $s;
    }

    /** @username Telegram của tài khoản web đã liên kết (nếu có) */
    public static function userUsername(?array $u): string
    {
        if (!$u || empty($u['tg_user_id'])) return '';
        return (string)(DB::val("SELECT username FROM tg_members WHERE tg_user_id = ? AND username IS NOT NULL AND username <> '' ORDER BY last_active DESC LIMIT 1", [$u['tg_user_id']]) ?: '');
    }

    /** Top người ủng hộ (cộng dồn theo tài khoản web, hoặc theo tên) */
    public static function top(int $sp, int $limit = 10, ?array $extra = null): array
    {
        $rows = DB::all("SELECT * FROM donations WHERE space_id = ? AND status = 'paid' ORDER BY id", [$sp]);
        if ($extra) $rows[] = $extra;
        $agg = [];
        foreach ($rows as $r) {
            $name = self::displayName($r);
            $un = self::uname($r);
            $key = $r['anon'] ? 'anon' : ($r['user_id'] ? 'u' . $r['user_id'] : ($un ? '@' . strtolower($un) : 'n' . mb_strtolower($name)));
            $agg[$key] ??= ['name' => $name, 'username' => null, 'total' => 0, 'count' => 0];
            $agg[$key]['name'] = $name; // tên gần nhất
            if ($un) $agg[$key]['username'] = $un;
            $agg[$key]['total'] += (int)$r['paid_amount'];
            $agg[$key]['count']++;
        }
        usort($agg, fn($a, $b) => $b['total'] <=> $a['total']);
        return array_slice(array_values($agg), 0, $limit);
    }

    public static function recent(int $sp, int $limit = 10): array
    {
        return array_map(fn($r) => ['id' => (int)$r['id'], 'manual' => str_starts_with((string)$r['bank_txid'], 'manual:'), 'name' => self::displayName($r), 'username' => self::uname($r), 'amount' => (int)$r['paid_amount'], 'message' => (string)$r['message'], 'paid_at' => (int)$r['paid_at'],
            'group' => $r['group_title'] ?? null, 'usdt_label' => ($r['method'] ?? 'bank') === 'usdt' && $r['usdt'] !== null ? self::usdtFmt($r['usdt']) : null],
            DB::all("SELECT d.*, g.title AS group_title FROM donations d LEFT JOIN tg_groups g ON g.id = d.group_id WHERE d.space_id = ? AND d.status = 'paid' ORDER BY d.paid_at DESC, d.id DESC LIMIT " . (int)$limit, [$sp]));
    }

    public static function stats(int $sp, ?array $extra = null): array
    {
        return ['total' => (int)DB::val("SELECT COALESCE(SUM(paid_amount),0) FROM donations WHERE space_id = ? AND status = 'paid'", [$sp]) + ($extra ? (int)$extra['paid_amount'] : 0),
            'count' => (int)DB::val("SELECT COUNT(*) FROM donations WHERE space_id = ? AND status = 'paid'", [$sp]) + ($extra ? 1 : 0)];
    }

    // ================= Ảnh bảng top (gửi kèm lời cảm ơn và /ungho) =================
    public static function canImage(): bool
    {
        return function_exists('imagettftext') && function_exists('imagepng') && is_file(Watermark::FONT);
    }

    /** Bỏ ký tự font không vẽ được (emoji…) */
    private static function imgText(string $s, int $max): string
    {
        $s = trim(preg_replace('/[\x{10000}-\x{10FFFF}\x{2600}-\x{27BF}\x{FE0F}\x{200D}]/u', '', $s));
        return mb_strlen($s) > $max ? rtrim(mb_substr($s, 0, $max - 1)) . '…' : $s;
    }

    /** Chữ mặc định trên ảnh bảng top (biến: {group} {total} {count} {time} {date}) */
    const IMG_DEFAULT = ['title' => 'TOP ỦNG HỘ', 'sub' => '{group}', 'total' => 'Tổng: {total}  ·  {count} lượt', 'footer' => 'Cảm ơn mọi người đã ủng hộ!  ·  {time}'];
    /** Màu dải đầu ảnh: [tên, màu trên, màu dưới] */
    const IMG_THEMES = [
        'pink' => ['Hồng', [190, 24, 93], [244, 63, 94]], 'red' => ['Đỏ', [153, 27, 27], [239, 68, 68]], 'orange' => ['Cam', [194, 65, 12], [251, 146, 60]],
        'gold' => ['Vàng', [161, 98, 7], [234, 179, 8]], 'green' => ['Xanh lá', [4, 120, 87], [52, 211, 153]], 'blue' => ['Xanh dương', [29, 78, 216], [56, 189, 248]],
        'purple' => ['Tím', [109, 40, 217], [192, 132, 252]], 'dark' => ['Đen', [17, 24, 39], [71, 85, 105]],
    ];

    /** Chuẩn hoá cài đặt ảnh (trống = mặc định) */
    public static function imgConfig(array $in): array
    {
        $out = [];
        foreach (self::IMG_DEFAULT as $k => $def) {
            $v = trim(str_replace(["\r", "\n"], ' ', mb_substr((string)($in[$k] ?? ''), 0, 80)));
            $out[$k] = $v === '' ? $def : $v;
        }
        // Chữ phụ / chân ảnh được phép để trống hẳn bằng dấu "-"
        foreach (['sub', 'total', 'footer'] as $k) if ($out[$k] === '-') $out[$k] = '';
        $out['theme'] = isset(self::IMG_THEMES[$in['theme'] ?? '']) ? $in['theme'] : 'pink';
        $l = (int)($in['limit'] ?? 0);
        $out['limit'] = $l ? max(3, min(20, $l)) : 10;
        $out['username'] = !in_array((string)($in['username'] ?? '1'), ['0', 'false', ''], true);
        $out['count'] = !in_array((string)($in['count'] ?? '1'), ['0', 'false', ''], true);
        $out['blur'] = in_array($in['blur'] ?? '', ['blur', 'mask'], true) ? $in['blur'] : 'none';
        return $out;
    }

    /** Làm nhoè 1 vùng ảnh (thu nhỏ rồi phóng to + Gaussian) — chữ không đọc được nhưng vẫn thấy có tên */
    private static function blurBox($im, int $x, int $y, int $w, int $h): void
    {
        if ($w < 4 || $h < 4) return;
        $tmp = imagecreatetruecolor($w, $h);
        imagecopy($tmp, $im, 0, 0, $x, $y, $w, $h);
        $sw = max(2, (int)($w / 9)); $sh = max(2, (int)($h / 9));
        $small = imagecreatetruecolor($sw, $sh);
        imagecopyresampled($small, $tmp, 0, 0, 0, 0, $sw, $sh, $w, $h);
        imagecopyresampled($tmp, $small, 0, 0, 0, 0, $w, $h, $sw, $sh);
        for ($i = 0; $i < 6; $i++) imagefilter($tmp, IMG_FILTER_GAUSSIAN_BLUR);
        imagecopy($im, $tmp, $x, $y, 0, 0, $w, $h);
        imagedestroy($small); imagedestroy($tmp);
    }

    /** Danh sách màu cho giao diện */
    public static function imgThemes(): array
    {
        return array_map(fn($k, $t) => ['id' => $k, 'name' => $t[0], 'from' => sprintf('#%02x%02x%02x', ...$t[1]), 'to' => sprintf('#%02x%02x%02x', ...$t[2])], array_keys(self::IMG_THEMES), self::IMG_THEMES);
    }

    /**
     * Vẽ ảnh PNG bảng top ủng hộ → đường dẫn tệp tạm (null nếu máy chủ thiếu GD / chưa có ai ủng hộ).
     * $opt: cài đặt ảnh (null = theo cài đặt đã lưu); $sample: chưa có ai ủng hộ thì vẽ dữ liệu mẫu (xem trước).
     */
    public static function topImage(int $sp, ?array $group = null, ?array $opt = null, bool $sample = false, ?array $extra = null): ?string
    {
        if (!self::canImage()) return null;
        $o = $opt ? self::imgConfig($opt) : self::config($sp)['img'];
        $top = self::top($sp, $o['limit'], $extra);
        $st = self::stats($sp, $extra);
        if (!$top && $sample) {
            $names = [['Nguyễn Minh Anh', 'minhanh'], ['Trần Quốc Huy', 'quochuy'], ['Lê Thảo Vy', ''], ['Phạm Gia Bảo', 'giabao'], ['Ẩn danh', ''], ['Hoàng Long', 'hlong'], ['Đỗ Mai', 'domai'], ['Vũ Khánh', ''], ['Bùi Ngọc', 'bngoc'], ['Đặng Tú', 'dtu']];
            for ($i = 0; $i < $o['limit']; $i++) {
                $n = $names[$i % count($names)];
                $top[] = ['name' => $n[0], 'username' => $n[1], 'total' => (int)(500000 / ($i + 1) / 1000) * 1000, 'count' => max(1, 5 - $i)];
            }
            $st = ['total' => array_sum(array_column($top, 'total')), 'count' => array_sum(array_column($top, 'count'))];
        }
        if (!$top) return null;
        $F = Watermark::FONT;
        $W = 900; $rowH = 92; $foot = $o['footer'] !== '' ? 70 : 34;
        $vars = ['{group}' => $group['title'] ?? Space::title($sp), '{total}' => Wallet::money($st['total']), '{count}' => (string)$st['count'], '{time}' => date('H:i d/m/Y'), '{date}' => date('d/m/Y')];
        $fill = fn($s, $max) => self::imgText(strtr($s, $vars), $max);
        $title = $fill($o['title'], 30); $sub = $fill($o['sub'], 44); $total = $fill($o['total'], 44); $footer = $fill($o['footer'], 64);
        // Chiều cao phần đầu theo số dòng chữ
        $head = 110 + ($sub !== '' ? 44 : 0) + ($total !== '' ? 48 : 0) + 28;
        $H = $head + count($top) * $rowH + $foot;
        $im = imagecreatetruecolor($W, $H);
        imagealphablending($im, true);
        $c = fn($r, $g, $b) => imagecolorallocate($im, $r, $g, $b);
        $bg = $c(243, 244, 248); $white = $c(255, 255, 255); $ink = $c(17, 24, 39); $muted = $c(107, 114, 128); $line = $c(229, 231, 235);
        imagefilledrectangle($im, 0, 0, $W, $H, $bg);
        [, $c1, $c2] = self::IMG_THEMES[$o['theme']];
        for ($y = 0; $y < $head - 20; $y++) {
            $t = $y / ($head - 20);
            imageline($im, 0, $y, $W, $y, $c((int)($c1[0] + ($c2[0] - $c1[0]) * $t), (int)($c1[1] + ($c2[1] - $c1[1]) * $t), (int)($c1[2] + ($c2[2] - $c1[2]) * $t)));
        }
        $txt = function ($size, $x, $y, $color, $s) use ($im, $F) { imagettftext($im, $size, 0, $x, $y, $color, $F, $s); };
        $width = function ($size, $s) use ($F) { $b = imagettfbbox($size, 0, $F, $s); return abs($b[2] - $b[0]); };
        $fit = function ($s, $size, $room) use ($width) { while (mb_strlen($s) > 2 && $width($size, $s) > $room) $s = rtrim(mb_substr($s, 0, mb_strlen($s) - 2)) . '…'; return $s; };
        $y = 82;
        $txt(40, 48, $y, $white, $fit($title, 40, $W - 96));
        if ($sub !== '') { $y += 42; $txt(20, 50, $y, imagecolorallocatealpha($im, 255, 255, 255, 25), $fit($sub, 20, $W - 100)); }
        if ($total !== '') { $y += 48; $txt(22, 50, $y, $white, $fit($total, 22, $W - 100)); }
        // Thẻ danh sách
        imagefilledrectangle($im, 28, $head - 34, $W - 28, $head + count($top) * $rowH + 10, $white);
        $medal = [[245, 180, 0], [156, 163, 175], [205, 127, 50]];
        foreach ($top as $i => $t) {
            $y0 = $head + $i * $rowH - 20;
            $cy = $y0 + (int)($rowH / 2);
            if ($i > 0) imageline($im, 48, $y0, $W - 48, $y0, $line);
            $n = (string)($i + 1);
            if ($i < 3) {
                imagefilledellipse($im, 90, $cy, 52, 52, $c(...$medal[$i]));
                $txt(22, 90 - (int)($width(22, $n) / 2), $cy + 11, $white, $n);
            } else {
                $txt(24, 90 - (int)($width(24, $n) / 2), $cy + 12, $muted, $n);
            }
            $amount = Wallet::money($t['total']);
            $aw = $width(26, $amount);
            $txt(26, $W - 60 - $aw, $cy + 12, $ink, $amount);
            $un = $o['username'] && $t['username'] && $t['name'] !== '@' . $t['username'] ? '@' . $t['username'] : '';
            $anon = $t['name'] === 'Ẩn danh';
            if ($o['blur'] === 'mask' && !$anon) { $t['name'] = self::maskName($t['name']); $un = $un ? self::maskUser(substr($un, 1)) : ''; }
            $meta = trim(($un ? $un : '') . ($un && $o['count'] ? '  ·  ' : '') . ($o['count'] ? $t['count'] . ' lượt' : ''));
            $name = $fit(self::imgText($t['name'], 40), 24, $W - 60 - $aw - 30 - 140);
            $txt(24, 140, $cy - ($meta !== '' ? 4 : -10), $ink, $name);
            if ($un !== '' && $o['blur'] === 'blur' && !$anon) {
                // Làm nhoè: chỉ phần @username, số lượt vẫn đọc được
                $txt(16, 142, $cy + 26, $muted, $un);
                if ($o['count']) $txt(16, 142 + $width(16, $un . '  '), $cy + 26, $muted, '·  ' . $t['count'] . ' lượt');
            } elseif ($meta !== '') $txt(16, 142, $cy + 26, $muted, $fit($meta, 16, $W - 60 - $aw - 30 - 142));
            if ($o['blur'] === 'blur' && !$anon) {
                self::blurBox($im, 134, $cy - 34, min($width(24, $name) + 14, $W - 60 - $aw - 30 - 134), 40);
                if ($un !== '') self::blurBox($im, 136, $cy + 8, $width(16, $un) + 12, 26);
            }
        }
        if ($footer !== '') $txt(18, 50, $H - 28, $muted, $fit($footer, 18, $W - 100));
        $dir = DATA_DIR . '/tmp';
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $path = $dir . '/donate_top_' . $sp . '_' . bin2hex(random_bytes(4)) . '.png';
        imagepng($im, $path, 6);
        imagedestroy($im);
        return $path;
    }

    /** Gửi ảnh top kèm chú thích + nút; lỗi / không vẽ được thì gửi chữ. Chú thích > 1024 ký tự → ảnh rồi tin chữ. */
    public static function sendWithImage(Telegram $api, $chat, int $sp, ?array $group, string $caption, string $fallback, array $extra): void
    {
        $img = self::config($sp)['image'] ? self::topImage($sp, $group) : null;
        if ($img) {
            try {
                $short = mb_strlen(strip_tags($caption)) <= 1000;
                $api->callMultipart('sendPhoto', ['chat_id' => $chat] + ($short ? ['caption' => $caption, 'parse_mode' => 'HTML'] + $extra : []), ['photo' => $img]);
                if (!$short) $api->trySend($chat, $caption, $extra);
                @unlink($img);
                return;
            } catch (Throwable $e) {
                @unlink($img);
            }
        }
        $api->trySend($chat, $fallback, $extra);
    }

    /** Dòng top cho tin nhắn Telegram */
    public static function topText(int $sp, int $limit, ?array $extra = null): string
    {
        $medal = ['🥇', '🥈', '🥉'];
        $lines = [];
        foreach (self::maskRows(self::top($sp, $limit, $extra), $sp) as $i => $t) $lines[] = ($medal[$i] ?? ($i + 1) . '.') . ' ' . str_replace(['<b>', '</b>'], '', self::tgWho($t['name'], $t['username'])) . ' — <b>' . Wallet::money($t['total']) . '</b>';
        return $lines ? implode("\n", $lines) : 'Chưa có ai ủng hộ';
    }

    /** Link mở chat riêng với bot của nhóm và chạy lệnh ủng hộ: t.me/bot?start=ungho_ID */
    public static function botLink(?array $group): ?string
    {
        $botId = $group['bot_id'] ?? null;
        $un = $botId ? DB::val('SELECT username FROM tg_bots WHERE id = ?', [$botId]) : null;
        return $un ? 'https://t.me/' . $un . '?start=ungho' . ($group ? '_' . (int)$group['id'] : '') : null;
    }

    /** Nút dưới tin cảm ơn / lệnh /ungho: chuyển sang bot (chat riêng), kèm nút web nếu web chạy https */
    public static function button(?array $group, int $sp): array
    {
        $rows = [];
        if ($bl = self::botLink($group)) $rows[] = [['text' => self::config($sp)['button'], 'url' => $bl]];
        $url = self::link($group, $sp);
        if (str_starts_with($url, 'https://')) $rows[] = [['text' => $bl ? '🌐 Ủng hộ trên web' : self::config($sp)['button'], 'url' => $url]];
        return $rows ? ['reply_markup' => ['inline_keyboard' => $rows]] : [];
    }

    // ================= Ủng hộ ngay trong chat riêng với bot =================
    const PRESETS = [20000, 50000, 100000, 200000, 500000];

    /** Không gian + nhóm cho lượt ủng hộ qua bot */
    private static function botTarget(array $bot, int $gid): array
    {
        $g = $gid ? Repo::group($gid) : null;
        if ($g && (!$g['active'] || (int)$g['bot_id'] !== (int)$bot['id'])) $g = null;
        $sp = $g ? Space::ofGroup($g) : (Tenant::botOwner((int)$bot['id']) ?? 0);
        return [$sp, $g];
    }

    /** /ungho trong chat riêng (hoặc mở từ nút dưới tin cảm ơn): chọn số tiền, hoặc /ungho 50000 */
    public static function privateStart(Telegram $api, array $bot, array $msg, int $gid, string $arg): void
    {
        [$sp, $g] = self::botTarget($bot, $gid);
        $c = self::config($sp);
        $chat = $msg['chat']['id'];
        if (!$c['enabled']) { $api->trySend($chat, '💝 Tính năng ủng hộ chưa được bật.'); return; }
        $gidv = $g ? (int)$g['id'] : 0;
        // /ungho tx ID MÃ: gửi mã giao dịch USDT cho lượt đã tạo
        if (preg_match('/^tx\s+(\d+)\s+(\S+)/i', trim($arg), $mt)) {
            $d = DB::get('SELECT * FROM donations WHERE id = ?', [(int)$mt[1]]);
            if (!$d || (string)$d['tg_user_id'] !== (string)$msg['from']['id']) { $api->trySend($chat, '❌ Không tìm thấy lượt ủng hộ #' . (int)$mt[1]); return; }
            try { $d = self::usdtSent($d, $mt[2]); } catch (HttpError $e) { $api->trySend($chat, '❌ ' . tg_esc($e->getMessage())); return; }
            $api->trySend($chat, $d['status'] === 'review' ? '✅ Đã gửi mã giao dịch cho admin. Admin duyệt xong bot sẽ gửi lời cảm ơn vào nhóm.' : 'Lượt ủng hộ này đã được xử lý: ' . (self::STATUS[$d['status']] ?? $d['status']) . '.');
            return;
        }
        if (preg_match('/^usdt\b\s*([\d.,]*)/i', trim($arg), $mu)) {
            if (!$c['usdt']['ready']) { $api->trySend($chat, '💵 Chưa bật ủng hộ bằng USDT.'); return; }
            if ($mu[1] !== '') self::botUsdt($api, $bot, $msg['from'], $chat, $gidv, self::parseUsdt($mu[1]));
            else self::usdtMenu($api, $chat, $gidv, $sp);
            return;
        }
        $amount = (int)preg_replace('/\D/', '', $arg);
        if ($amount > 0 && $c['bank']) { self::botCreate($api, $bot, $msg['from'], $chat, $gidv, $amount); return; }
        $s = self::stats($sp);
        $t = "💝 <b>ỦNG HỘ" . ($g ? ' · ' . tg_esc($g['title']) : '') . "</b>" . ($c['title'] !== '' ? "\n" . tg_esc($c['title']) : '')
            . "\n\n💰 Tổng đã nhận: <b>" . Wallet::money($s['total']) . "</b> · {$s['count']} lượt\n\n🏆 <b>Top ủng hộ</b>\n" . self::topText($sp, $c['top'])
            . ($c['bank'] ? "\n\n👇 Chọn số tiền muốn ủng hộ, hoặc gõ <code>/" . Commands::name('donate') . " 30000</code> (tối thiểu " . Wallet::money($c['min']) . ')' : "\n\n👇 Bấm nút bên dưới để ủng hộ");
        $btn = $c['bank'] ? array_map(fn($a) => ['text' => Wallet::money($a), 'callback_data' => 'dn:a:' . $gidv . ':' . $a], array_values(array_filter(self::PRESETS, fn($a) => $a >= $c['min']))) : [];
        $rows = array_chunk($btn, 3);
        if ($c['usdt']['ready']) $rows[] = [['text' => '💵 Ủng hộ bằng USDT', 'callback_data' => 'dn:u:' . $gidv]];
        $api->trySend($chat, $t, ['reply_markup' => ['inline_keyboard' => $rows]]);
    }

    /** Tạo lượt ủng hộ từ Telegram → gửi QR chuyển khoản + nút "Tôi đã chuyển tiền" */
    public static function botCreate(Telegram $api, array $bot, array $from, $chat, int $gid, int $amount): void
    {
        [$sp, $g] = self::botTarget($bot, $gid);
        $u = DB::get('SELECT * FROM app_users WHERE tg_user_id = ?', [$from['id']]);
        try {
            $d = self::create($u ?: null, ['amount' => $amount, 'sp' => $sp, 'group_id' => $g ? (int)$g['id'] : 0,
                'name' => trim(($from['first_name'] ?? '') . ' ' . ($from['last_name'] ?? '')), 'username' => $from['username'] ?? '']);
        } catch (HttpError $e) {
            $api->trySend($chat, '❌ ' . tg_esc($e->getMessage()));
            return;
        }
        DB::run('UPDATE donations SET tg_user_id = ? WHERE id = ?', [$from['id'], $d['id']]);
        $v = self::view($d);
        $p = $v['pay'];
        $cap = "💝 <b>Ủng hộ " . Wallet::money($v['amount']) . "</b>\n\n🏦 " . tg_esc($p['bank']) . "\n💳 STK: <code>" . tg_esc($p['account_no']) . '</code>'
            . ($p['account_name'] ? "\n👤 " . tg_esc($p['account_name']) : '') . "\n💰 Số tiền: <code>" . $v['amount'] . "</code>\n📝 Nội dung: <code>" . $v['content'] . '</code>'
            . "\n\n⚠️ Ghi <b>đúng nội dung " . $v['content'] . "</b>. Chuyển xong bấm nút bên dưới.";
        $kb = ['reply_markup' => ['inline_keyboard' => [[['text' => '✅ Tôi đã chuyển tiền', 'callback_data' => 'dn:c:' . $d['id']]]]]];
        // Ảnh QR tạo tại máy chủ (img.vietqr.io giờ trả SVG — Telegram không nhận làm ảnh)
        if ($p['account_no']) QrCode::send($api, $chat, Wallet::config((int)$d['space_id']), (int)$v['amount'], $v['content'], $cap, $kb);
        else $api->trySend($chat, $cap, $kb);
    }

    /** Nút trong chat riêng: dn:a:NHÓM:SỐTIỀN (chọn số tiền), dn:c:ID (tôi đã chuyển tiền) */
    public static function onCallback(Telegram $api, array $bot, array $cb): bool
    {
        if (!preg_match('/^dn:(a|c|u|ua|un|us|ok|no):(\d+)(?::([\w.]+))?$/', (string)($cb['data'] ?? ''), $m)) return false;
        $answer = fn(string $t, bool $alert = false) => $api->tryCall('answerCallbackQuery', ['callback_query_id' => $cb['id'], 'text' => $t, 'show_alert' => $alert]);
        $chat = $cb['message']['chat']['id'] ?? $cb['from']['id'];
        $clearKb = function () use ($api, $cb, $chat) {
            if (isset($cb['message']['message_id'])) $api->tryCall('editMessageReplyMarkup', ['chat_id' => $chat, 'message_id' => $cb['message']['message_id'], 'reply_markup' => ['inline_keyboard' => []]]);
        };
        if ($m[1] === 'u') {
            [$sp] = self::botTarget($bot, (int)$m[2]);
            if (!self::usdtConfig($sp)['ready']) { $answer('Chưa bật ủng hộ bằng USDT', true); return true; }
            $answer('');
            self::usdtMenu($api, $chat, (int)$m[2], $sp);
            return true;
        }
        if ($m[1] === 'ua' || $m[1] === 'un') {
            // ua:NHÓM:SỐ → nhiều mạng thì hỏi mạng (un:NHÓM:SỐ_MẠNG)
            [$sp] = self::botTarget($bot, (int)$m[2]);
            $uc = self::usdtConfig($sp);
            if (!$uc['ready']) { $answer('Chưa bật ủng hộ bằng USDT', true); return true; }
            if ($m[1] === 'ua' && count($uc['wallets']) > 1) {
                $answer('');
                $api->trySend($chat, '🌐 Chọn mạng chuyển <b>' . self::usdtFmt($m[3] ?? 0) . '</b>:', ['reply_markup' => ['inline_keyboard' => array_map(fn($w) => [['text' => $w['label'], 'callback_data' => 'dn:un:' . (int)$m[2] . ':' . ($m[3] ?? '0') . '_' . $w['network']]], $uc['wallets'])]]);
                return true;
            }
            [$amt, $net] = array_pad(explode('_', (string)($m[3] ?? '0'), 2), 2, '');
            $answer('Đang tạo thông tin ví…');
            self::botUsdt($api, $bot, $cb['from'], $chat, (int)$m[2], (float)$amt, $net);
            return true;
        }
        if ($m[1] === 'us') {
            $d = DB::get('SELECT * FROM donations WHERE id = ?', [(int)$m[2]]);
            if (!$d || (string)$d['tg_user_id'] !== (string)$cb['from']['id']) { $answer('Không tìm thấy lượt ủng hộ', true); return true; }
            if ($d['status'] === 'paid') { $answer('Admin đã duyệt, cảm ơn bạn!', true); $clearKb(); return true; }
            if ($d['status'] === 'rejected') { $answer('Lượt ủng hộ này đã bị từ chối', true); return true; }
            self::usdtSent($d);
            $answer('Đã báo admin. Admin kiểm tra ví rồi duyệt, bot sẽ gửi lời cảm ơn vào nhóm.', true);
            $clearKb();
            $api->trySend($chat, '⏳ Đang chờ admin duyệt lượt ủng hộ <b>#' . $d['id'] . '</b>. Gửi kèm mã giao dịch để duyệt nhanh hơn: <code>/' . Commands::name('donate') . ' tx ' . $d['id'] . ' MÃ_GIAO_DỊCH</code>');
            return true;
        }
        if ($m[1] === 'ok' || $m[1] === 'no') {
            $d = DB::get('SELECT * FROM donations WHERE id = ?', [(int)$m[2]]);
            if (!$d) { $answer('Không tìm thấy lượt ủng hộ', true); return true; }
            $sp = (int)$d['space_id'];
            if (!in_array((string)$cb['from']['id'], self::reviewerIds($sp), true)) { $answer('Chỉ admin mới duyệt được', true); return true; }
            $by = (string)(DB::val('SELECT username FROM app_users WHERE tg_user_id = ? ORDER BY id LIMIT 1', [$cb['from']['id']]) ?: 'tg' . $cb['from']['id']);
            try {
                $d = $m[1] === 'ok' ? self::approve($sp, (int)$d['id'], [], $by) : self::reject($sp, (int)$d['id'], '', $by);
            } catch (HttpError $e) { $answer($e->getMessage(), true); $clearKb(); return true; }
            $answer($m[1] === 'ok' ? 'Đã duyệt, đã gửi lời cảm ơn vào nhóm' : 'Đã từ chối');
            $clearKb();
            $api->trySend($chat, ($m[1] === 'ok' ? '✅ Đã duyệt' : '❌ Đã từ chối') . ' lượt ủng hộ #' . $d['id'] . ' — ' . self::amountLabel($d));
            return true;
        }
        if ($m[1] === 'a') {
            $answer('Đang tạo mã QR…');
            self::botCreate($api, $bot, $cb['from'], $chat, (int)$m[2], (int)($m[3] ?? 0));
            return true;
        }
        $d = DB::get('SELECT * FROM donations WHERE id = ?', [(int)$m[2]]);
        if (!$d || (string)$d['tg_user_id'] !== (string)$cb['from']['id']) { $answer('Không tìm thấy lượt ủng hộ', true); return true; }
        if ($d['status'] === 'pending') {
            $wait = 10 - (now() - (int)$d['checked_at']);
            if ($wait > 0) { $answer("Vui lòng đợi {$wait} giây rồi kiểm tra lại", true); return true; }
            DB::run('UPDATE donations SET checked_at = ? WHERE id = ?', [now(), $d['id']]);
            Wallet::sync(true, (int)$d['space_id']);
            $d = DB::get('SELECT * FROM donations WHERE id = ?', [$d['id']]);
        }
        if ($d['status'] !== 'paid') {
            $answer(Wallet::config((int)$d['space_id'])['has_api'] ? 'Chưa thấy tiền về. Ngân hàng có thể chậm 1–2 phút, bấm lại sau ít phút.' : 'Admin sẽ xác nhận khi nhận được tiền.', true);
            return true;
        }
        $answer('Đã nhận tiền, cảm ơn bạn!');
        if (isset($cb['message']['message_id'])) $api->tryCall('editMessageReplyMarkup', ['chat_id' => $chat, 'message_id' => $cb['message']['message_id'], 'reply_markup' => ['inline_keyboard' => []]]);
        return true;
    }

    /** Tạo yêu cầu ủng hộ → trả về bản ghi (kèm token để kiểm tra) */
    public static function create(?array $u, array $in): array
    {
        $gid = (int)($in['group_id'] ?? 0);
        $group = $gid ? Repo::group($gid) : null;
        if ($gid && (!$group || !$group['active'])) throw new HttpError('Nhóm không còn hoạt động');
        $sp = $group ? Space::ofGroup($group) : max(0, (int)($in['sp'] ?? 0));
        if ($sp && !Space::valid($sp)) throw new HttpError('Không tìm thấy', 404);
        $c = self::config($sp);
        if (!$c['enabled']) throw new HttpError('Tính năng ủng hộ đang tắt');
        if ($group && !in_array((int)$group['id'], array_column(self::groups($sp), 'id'), true)) $group = null;
        $usdt = null; $net = null;
        if (($in['method'] ?? '') === 'usdt') {
            // USDT: người ủng hộ tự chuyển vào ví, admin duyệt tay
            $uc = $c['usdt'];
            if (!$uc['ready']) throw new HttpError('Chưa bật ủng hộ bằng USDT');
            $usdt = self::parseUsdt($in['usdt'] ?? ($in['amount'] ?? ''));
            if ($usdt < $uc['min']) throw new HttpError('Tối thiểu ' . self::usdtFmt($uc['min']));
            if ($usdt > 1000000) throw new HttpError('Số tiền quá lớn');
            $net = strtoupper((string)($in['network'] ?? ''));
            if (!in_array($net, array_column($uc['wallets'], 'network'), true)) $net = $uc['wallets'][0]['network'];
            $amount = (int)round($usdt * $uc['rate']);
        } else {
            if (!$c['bank']) throw new HttpError('Chưa có tài khoản ngân hàng nhận ủng hộ');
            $amount = (int)preg_replace('/\D/', '', (string)($in['amount'] ?? ''));
            if ($amount < $c['min']) throw new HttpError('Số tiền ủng hộ tối thiểu ' . Wallet::money($c['min']));
            if ($amount > 500000000) throw new HttpError('Số tiền quá lớn');
        }
        $name = trim(mb_substr(strip_tags((string)($in['name'] ?? '')), 0, 40));
        $username = self::cleanUsername((string)($in['username'] ?? '')) ?: self::userUsername($u);
        if ($name === '' && $u) $name = (string)($u['display_name'] ?: $u['username']);
        $id = DB::insert('donations', [
            'token' => bin2hex(random_bytes(12)), 'space_id' => $sp, 'group_id' => $group ? (int)$group['id'] : null,
            'user_id' => $u ? (int)$u['id'] : null, 'name' => $name, 'username' => $username !== '' ? $username : null, 'anon' => !empty($in['anon']) ? 1 : 0,
            'message' => trim(mb_substr(strip_tags((string)($in['message'] ?? '')), 0, 200)), 'amount' => $amount,
            'status' => 'pending', 'created_at' => now(), 'expires_at' => now() + self::TTL,
            'method' => $usdt !== null ? 'usdt' : 'bank', 'usdt' => $usdt !== null ? (string)$usdt : null, 'network' => $net,
        ]);
        return DB::get('SELECT * FROM donations WHERE id = ?', [$id]);
    }

    public static function byToken(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{24}$/', $token)) return null;
        return DB::get('SELECT * FROM donations WHERE token = ?', [$token]);
    }

    /** Thông tin chuyển khoản + trạng thái cho trang web */
    public static function view(array $d): array
    {
        $w = Wallet::config((int)$d['space_id']);
        $q = http_build_query(array_filter(['amount' => (int)$d['amount'], 'addInfo' => self::code($d), 'accountName' => $w['account_name'] ?: null]));
        if (($d['method'] ?? 'bank') === 'usdt') {
            $uc = self::usdtConfig((int)$d['space_id']);
            $wal = null;
            foreach ($uc['wallets'] as $x) if ($x['network'] === $d['network']) { $wal = $x; break; }
            return [
                'token' => $d['token'], 'method' => 'usdt', 'status' => $d['status'], 'status_label' => self::STATUS[$d['status']] ?? $d['status'],
                'amount' => (int)$d['amount'], 'paid_amount' => (int)$d['paid_amount'], 'usdt' => (float)$d['usdt'], 'usdt_label' => self::usdtFmt($d['usdt']),
                'name' => self::displayName($d), 'username' => self::uname($d), 'txhash' => (string)($d['txhash'] ?? ''),
                'network' => $d['network'], 'network_label' => self::NETWORKS[$d['network']][0] ?? $d['network'], 'address' => $wal['address'] ?? '',
                'rate' => $uc['rate'], 'note' => (string)($d['review_note'] ?? ''),
            ];
        }
        return [
            'token' => $d['token'], 'method' => 'bank', 'status' => $d['status'], 'amount' => (int)$d['amount'], 'paid_amount' => (int)$d['paid_amount'],
            'name' => self::displayName($d), 'username' => self::uname($d), 'content' => self::code($d), 'auto' => $w['enabled'] && $w['has_api'],
            'pay' => ['bank' => Wallet::BANKS[$w['bank']] ?? $w['bank'], 'account_no' => $w['account_no'], 'account_name' => $w['account_name'],
                'qr' => $w['account_no'] ? 'https://img.vietqr.io/image/' . rawurlencode($w['bank']) . '-' . rawurlencode($w['account_no']) . '-compact2.png?' . $q : null],
        ];
    }

    /** "Tôi đã chuyển tiền": đồng bộ ngân hàng ngay */
    public static function check(string $token): array
    {
        $d = self::byToken($token) ?: throw new HttpError('Không tìm thấy lượt ủng hộ', 404);
        if ($d['status'] === 'pending') {
            $key = 'dncheck_' . $d['id'];
            $last = (int)($_SESSION[$key] ?? 0);
            if (now() - $last < 10) throw new HttpError('Vui lòng đợi ' . (10 - (now() - $last)) . ' giây rồi kiểm tra lại', 429);
            $_SESSION[$key] = now();
            Wallet::sync(true, (int)$d['space_id']);
            $d = self::byToken($token);
        }
        return self::view($d);
    }

    /** Nội dung chuyển khoản có UNGHO? Trả về [có, mã|null] */
    public static function matchCode(string $desc): ?array
    {
        $norm = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $desc));
        if (!preg_match('/' . self::CODE . '(\d{0,9})/', $norm, $m)) return null;
        return [$m[1] !== '' ? (int)$m[1] : null];
    }

    /** Gọi từ Wallet::sync: ghi nhận tiền ủng hộ (đã ghi bank_tx). */
    public static function onPaid(?int $id, int $sp, int $amount, string $txid): array
    {
        $d = $id ? DB::get("SELECT * FROM donations WHERE id = ? AND space_id = ? AND COALESCE(method, 'bank') <> 'usdt'", [$id, $sp]) : null;
        if ($d && $d['status'] === 'pending'
            && DB::run("UPDATE donations SET status = 'paid', paid_amount = ?, paid_at = ?, bank_txid = ? WHERE id = ? AND status = 'pending'", [$amount, now(), $txid, $d['id']])) {
            $d = DB::get('SELECT * FROM donations WHERE id = ?', [$d['id']]);
        } else {
            // Không có mã / mã đã dùng → ghi lượt ủng hộ mới (giữ tên + nhóm của mã cũ nếu có)
            $nid = DB::insert('donations', [
                'token' => bin2hex(random_bytes(12)), 'space_id' => $sp, 'group_id' => $d['group_id'] ?? null, 'user_id' => $d['user_id'] ?? null,
                'name' => $d['name'] ?? '', 'username' => $d['username'] ?? null, 'tg_user_id' => $d['tg_user_id'] ?? null, 'anon' => $d ? (int)$d['anon'] : 1, 'message' => '', 'amount' => $amount, 'paid_amount' => $amount,
                'status' => 'paid', 'created_at' => now(), 'expires_at' => now(), 'paid_at' => now(), 'bank_txid' => $txid,
            ]);
            $d = DB::get('SELECT * FROM donations WHERE id = ?', [$nid]);
        }
        self::announce($d);
        return $d;
    }

    /** Admin thêm lượt ủng hộ thủ công (tính vào tổng / top như lượt thật). $announce: gửi lời cảm ơn vào nhóm */
    public static function addManual(int $sp, array $in, string $by): array
    {
        $amount = (int)preg_replace('/\D/', '', (string)($in['amount'] ?? ''));
        if ($amount < 1000) throw new HttpError('Số tiền tối thiểu 1.000đ');
        if ($amount > 500000000) throw new HttpError('Số tiền quá lớn');
        $name = trim(mb_substr(strip_tags((string)($in['name'] ?? '')), 0, 40));
        $username = self::cleanUsername((string)($in['username'] ?? ''));
        $anon = !empty($in['anon']);
        if ($name === '' && $username === '' && !$anon) throw new HttpError('Nhập tên hoặc @username (hoặc chọn ẩn danh)');
        $gid = (int)($in['group_id'] ?? 0);
        $g = $gid ? Repo::group($gid) : null;
        if ($g && Space::ofGroup($g) !== $sp) $g = null;
        $at = now();
        if (!empty($in['date']) && ($t = strtotime((string)$in['date'])) && $t <= now()) $at = $t;
        $id = DB::insert('donations', [
            'token' => bin2hex(random_bytes(12)), 'space_id' => $sp, 'group_id' => $g ? (int)$g['id'] : null, 'name' => $name,
            'username' => $username !== '' ? $username : null, 'anon' => $anon ? 1 : 0,
            'message' => trim(mb_substr(strip_tags((string)($in['message'] ?? '')), 0, 200)), 'amount' => $amount, 'paid_amount' => $amount,
            'status' => 'paid', 'created_at' => now(), 'expires_at' => now(), 'paid_at' => $at, 'bank_txid' => mb_substr("manual:$by", 0, 64),
        ]);
        $d = DB::get('SELECT * FROM donations WHERE id = ?', [$id]);
        Repo::log($g ? (int)$g['id'] : null, $by, 'donate_add', null, 'Thêm ủng hộ thủ công: ' . self::displayName($d) . ' — ' . Wallet::money($amount));
        if (!empty($in['announce'])) self::announce($d);
        return $d;
    }

    /** Admin xoá 1 lượt ủng hộ (khỏi tổng / top) */
    public static function remove(int $sp, int $id, string $by): void
    {
        $d = DB::get('SELECT * FROM donations WHERE id = ? AND space_id = ?', [$id, $sp]) ?: throw new HttpError('Không tìm thấy lượt ủng hộ', 404);
        DB::run('DELETE FROM donations WHERE id = ?', [$id]);
        Repo::log($d['group_id'] ? (int)$d['group_id'] : null, $by, 'donate_delete', null, 'Xoá lượt ủng hộ: ' . self::displayName($d) . ' — ' . Wallet::money((int)$d['paid_amount']));
    }

    /** Số tiền hiển thị: "50.000đ" hoặc "10 USDT (≈255.000đ)" */
    public static function amountLabel(array $d): string
    {
        $vnd = Wallet::money((int)($d['paid_amount'] ?: $d['amount']));
        return ($d['method'] ?? 'bank') === 'usdt' && $d['usdt'] !== null ? self::usdtFmt($d['usdt']) . ' (≈' . $vnd . ')' : $vnd;
    }

    public static function explorer(?string $network, ?string $hash): ?string
    {
        return $hash && isset(self::NETWORKS[$network]) ? self::NETWORKS[$network][2] . rawurlencode($hash) : null;
    }

    /** Người ủng hộ báo "đã chuyển USDT" (kèm mã giao dịch nếu có) → chờ admin duyệt */
    public static function usdtSent(array $d, string $txhash = ''): array
    {
        if (($d['method'] ?? '') !== 'usdt') throw new HttpError('Không phải lượt ủng hộ USDT');
        $txhash = trim($txhash);
        if ($txhash !== '' && !preg_match('/^[0-9A-Za-z_+\/=:-]{16,128}$/', $txhash)) throw new HttpError('Mã giao dịch (TxID / hash) không hợp lệ');
        if ($d['status'] === 'pending' || ($d['status'] === 'review' && $txhash !== '' && $txhash !== (string)$d['txhash'])) {
            $first = $d['status'] === 'pending';
            DB::run("UPDATE donations SET status = 'review', txhash = COALESCE(?, txhash), checked_at = ? WHERE id = ?", [$txhash !== '' ? $txhash : null, now(), $d['id']]);
            $d = DB::get('SELECT * FROM donations WHERE id = ?', [$d['id']]);
            if ($first || $txhash !== '') self::notifyAdmins($d);
        }
        return $d;
    }

    /** ID Telegram của người duyệt: admin web (không gian 0) hoặc chủ không gian (khách thuê) */
    public static function reviewerIds(int $sp): array
    {
        $rows = $sp ? DB::all('SELECT tg_user_id FROM app_users WHERE id = ? AND tg_user_id IS NOT NULL', [$sp])
            : DB::all("SELECT tg_user_id FROM app_users WHERE role = 'admin' AND disabled = 0 AND tg_user_id IS NOT NULL");
        return array_values(array_unique(array_map(fn($r) => (string)$r['tg_user_id'], $rows)));
    }

    /** Báo admin có lượt ủng hộ USDT chờ duyệt (nút Duyệt / Từ chối ngay trong Telegram) */
    public static function notifyAdmins(array $d): void
    {
        $sp = (int)$d['space_id'];
        $api = Space::api($sp);
        if (!$api) return;
        $g = $d['group_id'] ? Repo::group((int)$d['group_id']) : null;
        $link = self::explorer($d['network'], $d['txhash']);
        $t = "💵 <b>ỦNG HỘ USDT CHỜ DUYỆT</b> #{$d['id']}\n\n👤 " . self::tgWho(self::displayName($d), self::uname($d))
            . "\n💰 <b>" . self::usdtFmt($d['usdt']) . '</b> · ≈' . Wallet::money((int)$d['amount'])
            . "\n🌐 Mạng: " . tg_esc(self::NETWORKS[$d['network']][0] ?? $d['network'])
            . ($d['txhash'] ? "\n🔗 TxID: <code>" . tg_esc($d['txhash']) . '</code>' . ($link ? "\n<a href=\"" . tg_esc($link) . '">Xem giao dịch</a>' : '') : "\n🔗 Chưa nhập mã giao dịch")
            . ($g ? "\n👥 Nhóm: " . tg_esc($g['title']) : '') . ($d['message'] ? "\n💬 " . tg_esc($d['message']) : '')
            . "\n\nKiểm tra ví rồi bấm duyệt — bot sẽ gửi lời cảm ơn vào nhóm.";
        $kb = ['reply_markup' => ['inline_keyboard' => [[['text' => '✅ Duyệt', 'callback_data' => 'dn:ok:' . $d['id']], ['text' => '❌ Từ chối', 'callback_data' => 'dn:no:' . $d['id']]]]], 'link_preview_options' => ['is_disabled' => true]];
        foreach (self::reviewerIds($sp) as $tg) $api->trySend($tg, $t, $kb);
    }

    /** Danh sách chờ duyệt (USDT chưa xử lý) cho trang admin */
    public static function reviewList(int $sp): array
    {
        $rows = DB::all("SELECT d.*, g.title AS group_title FROM donations d LEFT JOIN tg_groups g ON g.id = d.group_id WHERE d.space_id = ? AND d.method = 'usdt' AND d.status IN ('pending', 'review') ORDER BY CASE WHEN d.status = 'review' THEN 0 ELSE 1 END, d.id DESC LIMIT 50", [$sp]);
        return array_map(fn($r) => ['id' => (int)$r['id'], 'status' => $r['status'], 'status_label' => self::STATUS[$r['status']], 'name' => self::displayName($r), 'username' => self::uname($r),
            'usdt' => (float)$r['usdt'], 'usdt_label' => self::usdtFmt($r['usdt']), 'amount' => (int)$r['amount'], 'network' => $r['network'], 'network_label' => self::NETWORKS[$r['network']][0] ?? $r['network'],
            'txhash' => (string)$r['txhash'], 'explorer' => self::explorer($r['network'], $r['txhash']), 'message' => (string)$r['message'], 'group' => $r['group_title'], 'created_at' => (int)$r['created_at']], $rows);
    }

    /** Admin duyệt: ghi nhận (VND để tính tổng / top), gửi lời cảm ơn vào nhóm */
    public static function approve(int $sp, int $id, array $in, string $by): array
    {
        $d = DB::get('SELECT * FROM donations WHERE id = ? AND space_id = ?', [$id, $sp]) ?: throw new HttpError('Không tìm thấy lượt ủng hộ', 404);
        if (!in_array($d['status'], ['pending', 'review'], true)) throw new HttpError('Lượt ủng hộ đã được xử lý: ' . (self::STATUS[$d['status']] ?? $d['status']));
        $usdt = isset($in['usdt']) && $in['usdt'] !== '' ? self::parseUsdt($in['usdt']) : (float)$d['usdt'];
        if ($d['method'] === 'usdt' && $usdt <= 0) throw new HttpError('Số USDT không hợp lệ');
        $vnd = isset($in['vnd']) && $in['vnd'] !== '' ? (int)preg_replace('/\D/', '', (string)$in['vnd'])
            : ($d['method'] === 'usdt' ? (int)round($usdt * self::usdtConfig($sp)['rate']) : (int)$d['amount']);
        if ($vnd < 1) throw new HttpError('Số tiền quy đổi không hợp lệ');
        if (!DB::run("UPDATE donations SET status = 'paid', usdt = ?, amount = ?, paid_amount = ?, paid_at = ?, bank_txid = ? WHERE id = ? AND status IN ('pending', 'review')",
            [$d['method'] === 'usdt' ? (string)$usdt : $d['usdt'], $vnd, $vnd, now(), mb_substr('approve:' . $by, 0, 64), $id])) throw new HttpError('Lượt ủng hộ vừa được xử lý');
        $d = DB::get('SELECT * FROM donations WHERE id = ?', [$id]);
        Repo::log($d['group_id'] ? (int)$d['group_id'] : null, $by, 'donate_approve', null, 'Duyệt ủng hộ: ' . self::displayName($d) . ' — ' . self::amountLabel($d));
        if (!array_key_exists('announce', $in) || !empty($in['announce'])) self::announce($d);
        return $d;
    }

    /** Admin từ chối (không nhận được tiền) → báo người ủng hộ */
    public static function reject(int $sp, int $id, string $note, string $by): array
    {
        $d = DB::get('SELECT * FROM donations WHERE id = ? AND space_id = ?', [$id, $sp]) ?: throw new HttpError('Không tìm thấy lượt ủng hộ', 404);
        if (!in_array($d['status'], ['pending', 'review'], true)) throw new HttpError('Lượt ủng hộ đã được xử lý: ' . (self::STATUS[$d['status']] ?? $d['status']));
        $note = trim(mb_substr(strip_tags($note), 0, 200));
        DB::run("UPDATE donations SET status = 'rejected', review_note = ? WHERE id = ?", [$note, $id]);
        $d = DB::get('SELECT * FROM donations WHERE id = ?', [$id]);
        Repo::log($d['group_id'] ? (int)$d['group_id'] : null, $by, 'donate_reject', null, 'Từ chối ủng hộ: ' . self::displayName($d) . ' — ' . self::amountLabel($d) . ($note !== '' ? ' · ' . $note : ''));
        $tg = $d['tg_user_id'] ?: ($d['user_id'] ? DB::val('SELECT tg_user_id FROM app_users WHERE id = ?', [$d['user_id']]) : null);
        if ($tg && ($api = Space::api($sp))) $api->trySend($tg, '❌ Lượt ủng hộ <b>' . self::amountLabel($d) . '</b> chưa được xác nhận (admin chưa thấy tiền về ví).' . ($note !== '' ? "\n📝 " . tg_esc($note) : '') . "\nNếu bạn đã chuyển, hãy liên hệ admin kèm mã giao dịch.");
        return $d;
    }

    /** Gửi thông tin ví USDT qua Telegram: ảnh QR địa chỉ ví + nút "Tôi đã chuyển USDT" */
    public static function sendUsdt(Telegram $api, $chat, array $d): void
    {
        $v = self::view($d);
        $cap = "💵 <b>Ủng hộ " . self::usdtFmt($v['usdt']) . "</b> (≈" . Wallet::money($v['amount']) . ")\n\n🌐 Mạng: <b>" . tg_esc($v['network_label']) . "</b>\n🏦 Địa chỉ ví:\n<code>" . tg_esc($v['address']) . '</code>'
            . "\n💰 Số lượng: <code>" . rtrim(rtrim(number_format($v['usdt'], 2, '.', ''), '0'), '.') . '</code> USDT'
            . "\n\n⚠️ Chỉ gửi <b>USDT</b> qua mạng <b>" . tg_esc($v['network_label']) . "</b>, gửi sai mạng sẽ mất tiền."
            . "\nChuyển xong bấm nút bên dưới, có thể gửi kèm mã giao dịch: <code>/" . Commands::name('donate') . ' tx ' . $d['id'] . " MÃ_GIAO_DỊCH</code>. Admin kiểm tra rồi duyệt.";
        $kb = ['reply_markup' => ['inline_keyboard' => [[['text' => '✅ Tôi đã chuyển USDT', 'callback_data' => 'dn:us:' . $d['id']]]]]];
        $img = null;
        try {
            $img = QrCode::addressPng($v['address'], 'USDT · ' . $v['network_label'], self::usdtFmt($v['usdt']));
            if ($img) { $api->callMultipart('sendPhoto', ['chat_id' => $chat, 'caption' => $cap, 'parse_mode' => 'HTML'] + $kb, ['photo' => $img]); @unlink($img); return; }
        } catch (Throwable $e) {
            error_log('Donate::sendUsdt: ' . $e->getMessage());
        }
        if ($img) @unlink($img);
        $api->trySend($chat, $cap, $kb);
    }

    /** Tạo lượt ủng hộ USDT từ Telegram */
    public static function botUsdt(Telegram $api, array $bot, array $from, $chat, int $gid, float $usdt, string $network = ''): void
    {
        [$sp, $g] = self::botTarget($bot, $gid);
        $u = DB::get('SELECT * FROM app_users WHERE tg_user_id = ?', [$from['id']]);
        try {
            $d = self::create($u ?: null, ['method' => 'usdt', 'usdt' => $usdt, 'network' => $network, 'sp' => $sp, 'group_id' => $g ? (int)$g['id'] : 0,
                'name' => trim(($from['first_name'] ?? '') . ' ' . ($from['last_name'] ?? '')), 'username' => $from['username'] ?? '']);
        } catch (HttpError $e) {
            $api->trySend($chat, '❌ ' . tg_esc($e->getMessage()));
            return;
        }
        DB::run('UPDATE donations SET tg_user_id = ? WHERE id = ?', [$from['id'], $d['id']]);
        self::sendUsdt($api, $chat, DB::get('SELECT * FROM donations WHERE id = ?', [$d['id']]));
    }

    /** Chọn số USDT trong chat riêng */
    private static function usdtMenu(Telegram $api, $chat, int $gid, int $sp): void
    {
        $uc = self::usdtConfig($sp);
        $nets = count($uc['wallets']) > 1 ? "\n🌐 Mạng: " . implode(', ', array_map(fn($w) => tg_esc($w['label']), $uc['wallets'])) . ' (chọn mạng sau khi chọn số tiền)' : "\n🌐 Mạng: " . tg_esc($uc['wallets'][0]['label']);
        $btn = array_map(fn($a) => ['text' => $a . ' USDT', 'callback_data' => 'dn:ua:' . $gid . ':' . $a], array_values(array_filter($uc['presets'], fn($a) => $a >= $uc['min'])));
        $api->trySend($chat, "💵 <b>Ủng hộ bằng USDT</b>$nets\n💱 Quy đổi: 1 USDT ≈ " . Wallet::money($uc['rate']) . "\n\n👇 Chọn số USDT, hoặc gõ <code>/" . Commands::name('donate') . ' usdt 15</code> (tối thiểu ' . self::usdtFmt($uc['min']) . ')',
            ['reply_markup' => ['inline_keyboard' => array_chunk($btn, 3)]]);
    }

    /**
     * Dựng tin cảm ơn (dùng khi gửi thật và khi xem trước trên web).
     * $extra: lượt chưa ghi nhận (xem trước trước khi duyệt) → tính luôn vào tổng / top.
     * @return array{text: string, caption: string, dm: string}
     */
    public static function thanks(array $d, ?string $template = null, ?array $extra = null): array
    {
        $sp = (int)$d['space_id'];
        $c = self::config($sp);
        $tpl = $template ?? $c['message'];
        [$who] = self::maskRows([['name' => self::displayName($d), 'username' => self::uname($d)]], $sp);
        $vars = [
            '{name}' => self::tgWho($who['name'], $who['username']), '{username}' => $who['username'] ? '@' . tg_esc($who['username']) : '', '{amount}' => self::amountLabel($d),
            '{message}' => $d['message'] !== '' && $d['message'] !== null ? '💬 <i>' . tg_esc($d['message']) . "</i>\n" : '',
            '{total}' => Wallet::money(self::stats($sp, $extra)['total']), '{time}' => date('H:i d/m/Y'),
        ];
        return [
            'text' => strtr($tpl, $vars + ['{top}' => self::topText($sp, $c['top'], $extra)]),
            'caption' => strtr($tpl, $vars + ['{top}' => self::topText($sp, 3, $extra)]), // kèm ảnh: ảnh đã có đủ top, chú thích chỉ top 3
            'dm' => '💝 Cảm ơn bạn đã ủng hộ <b>' . self::amountLabel($d) . '</b>!',
        ];
    }

    /**
     * Lượt ủng hộ để xem trước: lượt đang chờ duyệt (id, có thể sửa số USDT / số tiền) hoặc lượt mẫu (bank / usdt).
     * @return array [bản ghi giả lập đã nhận tiền, có cần cộng vào tổng / top không]
     */
    public static function previewDonation(int $sp, array $in): array
    {
        if (!empty($in['id'])) {
            $d = DB::get('SELECT * FROM donations WHERE id = ? AND space_id = ?', [(int)$in['id'], $sp]) ?: throw new HttpError('Không tìm thấy lượt ủng hộ', 404);
            $pendingRow = $d['status'] !== 'paid';
            if (($d['method'] ?? 'bank') === 'usdt' && isset($in['usdt']) && $in['usdt'] !== '') $d['usdt'] = (string)(self::parseUsdt($in['usdt']) ?: $d['usdt']);
            $vnd = isset($in['vnd']) && $in['vnd'] !== '' ? (int)preg_replace('/\D/', '', (string)$in['vnd']) : 0;
            if ($vnd > 0) $d['amount'] = $vnd;
            elseif (($d['method'] ?? 'bank') === 'usdt') $d['amount'] = (int)round((float)$d['usdt'] * self::usdtConfig($sp)['rate']);
            $d['paid_amount'] = $d['status'] === 'paid' ? (int)$d['paid_amount'] : (int)$d['amount'];
            $d['status'] = 'paid';
            return [$d, $pendingRow];
        }
        $usdt = ($in['method'] ?? '') === 'usdt';
        $uc = self::usdtConfig($sp);
        $amt = $usdt ? (int)round(10 * $uc['rate']) : 100000;
        $groups = self::config($sp)['groups'];
        return [['id' => 0, 'space_id' => $sp, 'group_id' => $groups[0] ?? null, 'user_id' => null, 'name' => 'Minh Anh', 'username' => 'minhanh_demo', 'anon' => 0,
            'message' => 'Chúc nhóm ngày càng phát triển', 'amount' => $amt, 'paid_amount' => $amt, 'status' => 'paid', 'method' => $usdt ? 'usdt' : 'bank',
            'usdt' => $usdt ? '10' : null, 'network' => $usdt ? ($uc['wallets'][0]['network'] ?? 'TRC20') : null], true];
    }

    /** Gửi lời cảm ơn vào nhóm (nhóm người ủng hộ chọn, không chọn thì các nhóm admin đã chọn) */
    public static function announce(array $d): void
    {
        $sp = (int)$d['space_id'];
        $c = self::config($sp);
        $targets = $d['group_id'] ? [(int)$d['group_id']] : $c['groups'];
        ['text' => $text, 'caption' => $caption] = self::thanks($d);
        foreach ($targets as $gid) {
            $g = Repo::group($gid);
            if (!$g || !$g['active']) continue;
            $api = Repo::apiForGroup($g);
            if ($api) self::sendWithImage($api, $g['chat_id'], $sp, $g, $caption, $text, self::button($g, $sp));
        }
        // Nhắn riêng cảm ơn người ủng hộ (nếu tài khoản web đã liên kết Telegram)
        $tg = $d['tg_user_id'] ?? null ?: ($d['user_id'] ? DB::val('SELECT tg_user_id FROM app_users WHERE id = ?', [$d['user_id']]) : null);
        if ($tg && ($api = Space::api($sp))) {
            $api->trySend($tg, self::thanks($d)['dm']);
        }
    }

    /** Tin nhắn lệnh /ungho trong nhóm */
    /** Lệnh /ungho trong nhóm: ảnh bảng top + chú thích + nút chuyển sang bot */
    public static function sendInfo(Telegram $api, array $group, array $msg): void
    {
        $sp = Space::ofGroup($group);
        $extra = self::button($group, $sp) + ['reply_parameters' => ['message_id' => $msg['message_id'], 'allow_sending_without_reply' => true]];
        if (!empty($msg['is_topic_message']) && !empty($msg['message_thread_id'])) $extra['message_thread_id'] = $msg['message_thread_id'];
        if (!self::config($sp)['enabled']) { $api->trySend($group['chat_id'], self::botText($group), $extra); return; }
        self::sendWithImage($api, $group['chat_id'], $sp, $group, self::botText($group, true), self::botText($group), $extra);
    }

    public static function botText(array $group, bool $withImage = false): string
    {
        $sp = Space::ofGroup($group);
        $c = self::config($sp);
        if (!$c['enabled']) return '💝 Tính năng ủng hộ chưa được bật.';
        $s = self::stats($sp);
        $t = "💝 <b>ỦNG HỘ</b>" . ($c['title'] !== '' ? "\n" . tg_esc($c['title']) : '')
            . "\n\n💰 Tổng đã nhận: <b>" . Wallet::money($s['total']) . "</b> · {$s['count']} lượt"
            . ($withImage ? '' : "\n\n🏆 <b>Top ủng hộ</b>\n" . self::topText($sp, 10));
        $recent = self::maskRows(self::recent($sp, 5), $sp);
        if ($recent) {
            $t .= "\n\n🕒 <b>Gần đây</b>\n" . implode("\n", array_map(fn($r) => '• ' . str_replace(['<b>', '</b>'], '', self::tgWho($r['name'], $r['username'])) . ' — ' . Wallet::money($r['amount']), $recent));
        }
        $t .= "\n\n👇 Bấm nút bên dưới để ủng hộ qua bot" . (self::botLink($group) ? '' : ': ' . tg_esc(self::link($group, $sp)));
        return $t;
    }
}
