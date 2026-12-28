<?php
defined('APP') or exit;

/**
 * Tạo mã QR ngay trên máy chủ (không phụ thuộc dịch vụ ngoài) + chuỗi VietQR (chuẩn NAPAS / EMVCo)
 * và vẽ ảnh PNG chuyển khoản để gửi qua Telegram (Telegram không nhận ảnh SVG của img.vietqr.io).
 * Bộ mã hoá: chế độ byte, mức sửa lỗi M, phiên bản 1–15, tự chọn mặt nạ tốt nhất.
 */
class QrCode
{
    /** Mã BIN ngân hàng (NAPAS) */
    const BIN = ['ACB' => '970416', 'VCB' => '970436', 'TCB' => '970407', 'MB' => '970422', 'VPB' => '970432', 'TPB' => '970423', 'BIDV' => '970418', 'ICB' => '970415'];

    /** Mức M: phiên bản => [số khối nhóm 1, byte dữ liệu/khối, số khối nhóm 2, byte dữ liệu/khối, byte sửa lỗi/khối] */
    const BLOCKS = [
        1 => [1, 16, 0, 0, 10], 2 => [1, 28, 0, 0, 16], 3 => [1, 44, 0, 0, 26], 4 => [2, 32, 0, 0, 18], 5 => [2, 43, 0, 0, 24],
        6 => [4, 27, 0, 0, 16], 7 => [4, 31, 0, 0, 18], 8 => [2, 38, 2, 39, 22], 9 => [3, 36, 2, 37, 22], 10 => [4, 43, 1, 44, 26],
        11 => [1, 50, 4, 51, 30], 12 => [6, 36, 2, 37, 22], 13 => [8, 37, 1, 38, 22], 14 => [4, 40, 5, 41, 24], 15 => [5, 41, 5, 42, 24],
    ];
    const ALIGN = [1 => [], 2 => [6, 18], 3 => [6, 22], 4 => [6, 26], 5 => [6, 30], 6 => [6, 34], 7 => [6, 22, 38], 8 => [6, 24, 42],
        9 => [6, 26, 46], 10 => [6, 28, 50], 11 => [6, 30, 54], 12 => [6, 32, 58], 13 => [6, 34, 62], 14 => [6, 26, 46, 66], 15 => [6, 26, 48, 70]];

    private static array $exp = [];
    private static array $log = [];

    // ================= VietQR =================
    private static function tlv(string $id, string $v): string
    {
        return $id . str_pad((string)strlen($v), 2, '0', STR_PAD_LEFT) . $v;
    }

    private static function crc16(string $s): string
    {
        $crc = 0xFFFF;
        for ($i = 0, $n = strlen($s); $i < $n; $i++) {
            $crc ^= ord($s[$i]) << 8;
            for ($b = 0; $b < 8; $b++) $crc = ($crc & 0x8000) ? (($crc << 1) ^ 0x1021) & 0xFFFF : ($crc << 1) & 0xFFFF;
        }
        return sprintf('%04X', $crc);
    }

    /** Chuỗi VietQR chuyển khoản tới tài khoản (có số tiền + nội dung). null nếu ngân hàng chưa hỗ trợ. */
    public static function vietqr(string $bank, string $account, int $amount = 0, string $content = ''): ?string
    {
        $bin = self::BIN[$bank] ?? null;
        if (!$bin || !preg_match('/^[0-9A-Za-z]{4,19}$/', $account)) return null;
        $content = trim(preg_replace('/[^A-Za-z0-9 ]/', '', $content));
        $s = self::tlv('00', '01') . self::tlv('01', $amount > 0 ? '12' : '11')
            . self::tlv('38', self::tlv('00', 'A000000727') . self::tlv('01', self::tlv('00', $bin) . self::tlv('01', $account)) . self::tlv('02', 'QRIBFTTA'))
            . self::tlv('53', '704') . ($amount > 0 ? self::tlv('54', (string)$amount) : '') . self::tlv('58', 'VN')
            . ($content !== '' ? self::tlv('62', self::tlv('08', mb_substr($content, 0, 25))) : '') . '6304';
        return $s . self::crc16($s);
    }

    // ================= Mã hoá QR =================
    private static function gf(): void
    {
        if (self::$exp) return;
        $x = 1;
        for ($i = 0; $i < 255; $i++) { self::$exp[$i] = $x; self::$log[$x] = $i; $x <<= 1; if ($x & 0x100) $x ^= 0x11D; }
        for ($i = 255; $i < 512; $i++) self::$exp[$i] = self::$exp[$i - 255];
    }

    private static function mul(int $a, int $b): int
    {
        return ($a && $b) ? self::$exp[self::$log[$a] + self::$log[$b]] : 0;
    }

    /** Mã sửa lỗi Reed–Solomon cho 1 khối */
    private static function ecc(array $data, int $n): array
    {
        self::gf();
        $gen = [1];
        for ($i = 0; $i < $n; $i++) {
            $next = array_fill(0, count($gen) + 1, 0);
            foreach ($gen as $j => $g) { $next[$j] ^= $g; $next[$j + 1] ^= self::mul($g, self::$exp[$i]); }
            $gen = $next;
        }
        $rem = array_merge($data, array_fill(0, $n, 0));
        for ($i = 0, $len = count($data); $i < $len; $i++) {
            $c = $rem[$i];
            if ($c) for ($j = 1; $j <= $n; $j++) $rem[$i + $j] ^= self::mul($gen[$j], $c);
        }
        return array_slice($rem, count($data));
    }

    /** Ma trận QR (mảng 2 chiều true = ô đen) */
    public static function matrix(string $text): array
    {
        $bytes = array_values(unpack('C*', $text) ?: []);
        $len = count($bytes);
        $ver = 0;
        foreach (self::BLOCKS as $v => [$b1, $d1, $b2, $d2]) {
            $cap = $b1 * $d1 + $b2 * $d2;
            if (4 + ($v < 10 ? 8 : 16) + 8 * $len <= $cap * 8) { $ver = $v; break; }
        }
        if (!$ver) throw new RuntimeException('Nội dung QR quá dài');
        [$b1, $d1, $b2, $d2, $ec] = self::BLOCKS[$ver];
        $cap = $b1 * $d1 + $b2 * $d2;
        // Chuỗi bit: chế độ byte (0100) + độ dài + dữ liệu + kết thúc + đệm
        $bits = '0100' . str_pad(decbin($len), $ver < 10 ? 8 : 16, '0', STR_PAD_LEFT);
        foreach ($bytes as $b) $bits .= str_pad(decbin($b), 8, '0', STR_PAD_LEFT);
        $bits .= str_repeat('0', min(4, $cap * 8 - strlen($bits)));
        if (strlen($bits) % 8) $bits .= str_repeat('0', 8 - strlen($bits) % 8);
        $data = array_map('bindec', str_split($bits, 8));
        for ($p = 0; count($data) < $cap; $p++) $data[] = $p % 2 ? 0x11 : 0xEC;
        // Chia khối, tính sửa lỗi, xen kẽ
        $blocks = [];
        $pos = 0;
        foreach ([[$b1, $d1], [$b2, $d2]] as [$nb, $nd]) {
            for ($i = 0; $i < $nb; $i++) { $blk = array_slice($data, $pos, $nd); $pos += $nd; $blocks[] = [$blk, self::ecc($blk, $ec)]; }
        }
        $final = [];
        $maxD = max($d1, $d2);
        for ($i = 0; $i < $maxD; $i++) foreach ($blocks as [$d]) if (isset($d[$i])) $final[] = $d[$i];
        for ($i = 0; $i < $ec; $i++) foreach ($blocks as [, $e]) $final[] = $e[$i];

        $size = $ver * 4 + 17;
        $m = array_fill(0, $size, array_fill(0, $size, false));
        $fn = array_fill(0, $size, array_fill(0, $size, false));
        $set = function (int $x, int $y, bool $dark) use (&$m, &$fn) { $m[$y][$x] = $dark; $fn[$y][$x] = true; };
        // Đường định thời, ô định vị, ô căn chỉnh
        for ($i = 0; $i < $size; $i++) { $set(6, $i, $i % 2 === 0); $set($i, 6, $i % 2 === 0); }
        foreach ([[3, 3], [$size - 4, 3], [3, $size - 4]] as [$cx, $cy]) {
            for ($dy = -4; $dy <= 4; $dy++) for ($dx = -4; $dx <= 4; $dx++) {
                $x = $cx + $dx; $y = $cy + $dy;
                if ($x < 0 || $y < 0 || $x >= $size || $y >= $size) continue;
                $d = max(abs($dx), abs($dy));
                $set($x, $y, $d !== 2 && $d !== 4);
            }
        }
        $al = self::ALIGN[$ver];
        $na = count($al);
        foreach ($al as $i => $ax) foreach ($al as $j => $ay) {
            if (($i === 0 && $j === 0) || ($i === 0 && $j === $na - 1) || ($i === $na - 1 && $j === 0)) continue;
            for ($dy = -2; $dy <= 2; $dy++) for ($dx = -2; $dx <= 2; $dx++) $set($ax + $dx, $ay + $dy, max(abs($dx), abs($dy)) !== 1);
        }
        $format = function (int $mask) use ($set, $size) {
            $data = (0 << 3) | $mask; // mức M = 00
            $rem = $data;
            for ($i = 0; $i < 10; $i++) $rem = ($rem << 1) ^ (($rem >> 9) * 0x537);
            $bits = (($data << 10) | $rem) ^ 0x5412;
            $b = fn($i) => (($bits >> $i) & 1) === 1;
            for ($i = 0; $i <= 5; $i++) $set(8, $i, $b($i));
            $set(8, 7, $b(6)); $set(8, 8, $b(7)); $set(7, 8, $b(8));
            for ($i = 9; $i < 15; $i++) $set(14 - $i, 8, $b($i));
            for ($i = 0; $i < 8; $i++) $set($size - 1 - $i, 8, $b($i));
            for ($i = 8; $i < 15; $i++) $set(8, $size - 15 + $i, $b($i));
            $set(8, $size - 8, true);
        };
        $format(0); // giữ chỗ
        if ($ver >= 7) {
            $rem = $ver;
            for ($i = 0; $i < 12; $i++) $rem = ($rem << 1) ^ (($rem >> 11) * 0x1F25);
            $bits = ($ver << 12) | $rem;
            for ($i = 0; $i < 18; $i++) { $bit = (($bits >> $i) & 1) === 1; $a = $size - 11 + $i % 3; $bb = intdiv($i, 3); $set($a, $bb, $bit); $set($bb, $a, $bit); }
        }
        // Đặt dữ liệu theo đường zigzag
        $i = 0;
        $total = count($final) * 8;
        for ($right = $size - 1; $right >= 1; $right -= 2) {
            if ($right === 6) $right = 5;
            for ($vert = 0; $vert < $size; $vert++) {
                for ($j = 0; $j < 2; $j++) {
                    $x = $right - $j;
                    $y = (($right + 1) & 2) === 0 ? $size - 1 - $vert : $vert;
                    if (!$fn[$y][$x] && $i < $total) { $m[$y][$x] = (($final[$i >> 3] >> (7 - ($i & 7))) & 1) === 1; $i++; }
                }
            }
        }
        // Chọn mặt nạ có điểm phạt thấp nhất
        $masks = [
            fn($x, $y) => ($x + $y) % 2 === 0, fn($x, $y) => $y % 2 === 0, fn($x, $y) => $x % 3 === 0, fn($x, $y) => ($x + $y) % 3 === 0,
            fn($x, $y) => (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0, fn($x, $y) => ($x * $y) % 2 + ($x * $y) % 3 === 0,
            fn($x, $y) => (($x * $y) % 2 + ($x * $y) % 3) % 2 === 0, fn($x, $y) => (($x + $y) % 2 + ($x * $y) % 3) % 2 === 0,
        ];
        $best = null; $bestScore = PHP_INT_MAX; $base = $m;
        foreach ($masks as $k => $f) {
            $m = $base;
            for ($y = 0; $y < $size; $y++) for ($x = 0; $x < $size; $x++) if (!$fn[$y][$x] && $f($x, $y)) $m[$y][$x] = !$m[$y][$x];
            $format($k);
            $score = self::penalty($m);
            if ($score < $bestScore) { $bestScore = $score; $best = $m; }
        }
        return $best;
    }

    private static function penalty(array $m): int
    {
        $n = count($m);
        $p = 0; $dark = 0;
        $lines = [];
        for ($i = 0; $i < $n; $i++) {
            $row = ''; $col = '';
            for ($j = 0; $j < $n; $j++) { $row .= $m[$i][$j] ? '1' : '0'; $col .= $m[$j][$i] ? '1' : '0'; }
            $lines[] = $row; $lines[] = $col;
            $dark += substr_count($row, '1');
        }
        foreach ($lines as $l) {
            if (preg_match_all('/0{5,}|1{5,}/', $l, $mm)) foreach ($mm[0] as $run) $p += 3 + strlen($run) - 5;
            $p += 40 * (substr_count($l, '10111010000') + substr_count($l, '00001011101'));
        }
        for ($y = 0; $y < $n - 1; $y++) for ($x = 0; $x < $n - 1; $x++) {
            $c = $m[$y][$x];
            if ($c === $m[$y][$x + 1] && $c === $m[$y + 1][$x] && $c === $m[$y + 1][$x + 1]) $p += 3;
        }
        $p += 10 * intdiv(abs($dark * 20 - $n * $n * 10), $n * $n);
        return $p;
    }

    // ================= Ảnh PNG =================
    /** Ảnh chuyển khoản: mã QR + thông tin bên dưới. Trả về đường dẫn tệp PNG tạm (null nếu thiếu GD / ngân hàng chưa hỗ trợ) */
    public static function transferPng(string $bank, string $bankName, string $account, string $accountName, int $amount, string $content): ?string
    {
        if (!function_exists('imagecreatetruecolor') || !function_exists('imagepng')) return null;
        $payload = self::vietqr($bank, $account, $amount, $content);
        if (!$payload) return null;
        $m = self::matrix($payload);
        $n = count($m);
        $scale = max(6, intdiv(520, $n + 8));
        $qr = ($n + 8) * $scale;
        $font = is_file(Watermark::FONT) && function_exists('imagettftext') ? Watermark::FONT : null;
        $W = max($qr + 60, 600);
        $H = 70 + $qr + ($font ? 210 : 20);
        $im = imagecreatetruecolor($W, $H);
        $white = imagecolorallocate($im, 255, 255, 255); $black = imagecolorallocate($im, 0, 0, 0);
        $ink = imagecolorallocate($im, 17, 24, 39); $muted = imagecolorallocate($im, 107, 114, 128); $brand = imagecolorallocate($im, 220, 38, 38);
        imagefilledrectangle($im, 0, 0, $W, $H, $white);
        $center = function ($size, $y, $color, $s) use ($im, $font, $W) {
            $b = imagettfbbox($size, 0, $font, $s);
            imagettftext($im, $size, 0, (int)(($W - abs($b[2] - $b[0])) / 2), $y, $color, $font, $s);
        };
        if ($font) $center(24, 48, $brand, 'VietQR · ' . $bankName);
        $ox = (int)(($W - $qr) / 2); $oy = 64;
        for ($y = 0; $y < $n; $y++) for ($x = 0; $x < $n; $x++) {
            if ($m[$y][$x]) imagefilledrectangle($im, $ox + ($x + 4) * $scale, $oy + ($y + 4) * $scale, $ox + ($x + 5) * $scale - 1, $oy + ($y + 5) * $scale - 1, $black);
        }
        if ($font) {
            $y = $oy + $qr + 34;
            if ($accountName !== '') { $center(22, $y, $ink, $accountName); $y += 40; }
            $center(20, $y, $ink, 'STK: ' . $account); $y += 40;
            if ($amount > 0) { $center(26, $y, $brand, Wallet::money($amount)); $y += 44; }
            if ($content !== '') $center(20, $y, $muted, 'Nội dung: ' . $content);
        }
        $dir = DATA_DIR . '/tmp';
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $path = $dir . '/qr_' . bin2hex(random_bytes(6)) . '.png';
        imagepng($im, $path, 6);
        imagedestroy($im);
        return $path;
    }

    /** Ảnh QR địa chỉ ví (USDT…): tiêu đề, mã QR, địa chỉ (chia dòng) và số tiền. Trả về đường dẫn PNG tạm */
    public static function addressPng(string $address, string $title, string $amount = ''): ?string
    {
        if (!function_exists('imagecreatetruecolor') || !function_exists('imagepng') || $address === '') return null;
        $m = self::matrix($address);
        $n = count($m);
        $scale = max(6, intdiv(520, $n + 8));
        $qr = ($n + 8) * $scale;
        $font = is_file(Watermark::FONT) && function_exists('imagettftext') ? Watermark::FONT : null;
        $parts = str_split($address, 24);
        $W = max($qr + 60, 600);
        $H = 70 + $qr + ($font ? 40 + count($parts) * 34 + ($amount !== '' ? 50 : 0) : 20);
        $im = imagecreatetruecolor($W, $H);
        $white = imagecolorallocate($im, 255, 255, 255); $black = imagecolorallocate($im, 0, 0, 0);
        $ink = imagecolorallocate($im, 17, 24, 39); $brand = imagecolorallocate($im, 38, 161, 123);
        imagefilledrectangle($im, 0, 0, $W, $H, $white);
        $center = function ($size, $y, $color, $s) use ($im, $font, $W) {
            $b = imagettfbbox($size, 0, $font, $s);
            imagettftext($im, $size, 0, (int)(($W - abs($b[2] - $b[0])) / 2), $y, $color, $font, $s);
        };
        if ($font) $center(24, 48, $brand, $title);
        $ox = (int)(($W - $qr) / 2); $oy = 64;
        for ($y = 0; $y < $n; $y++) for ($x = 0; $x < $n; $x++) {
            if ($m[$y][$x]) imagefilledrectangle($im, $ox + ($x + 4) * $scale, $oy + ($y + 4) * $scale, $ox + ($x + 5) * $scale - 1, $oy + ($y + 5) * $scale - 1, $black);
        }
        if ($font) {
            $y = $oy + $qr + 30;
            foreach ($parts as $p) { $center(18, $y, $ink, $p); $y += 34; }
            if ($amount !== '') $center(26, $y + 14, $brand, $amount);
        }
        $dir = DATA_DIR . '/tmp';
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $path = $dir . '/qr_' . bin2hex(random_bytes(6)) . '.png';
        imagepng($im, $path, 6);
        imagedestroy($im);
        return $path;
    }

    /**
     * Gửi ảnh QR chuyển khoản qua Telegram (tự vẽ PNG, upload). Lỗi → gửi chữ kèm nút mở QR trên web.
     * $w: Wallet::config của không gian nhận tiền.
     */
    public static function send(Telegram $api, $chat, array $w, int $amount, string $content, string $caption, array $extra = []): void
    {
        $img = null;
        try {
            $img = self::transferPng($w['bank'], Wallet::BANKS[$w['bank']] ?? $w['bank'], $w['account_no'], (string)$w['account_name'], $amount, $content);
            if ($img) {
                $api->callMultipart('sendPhoto', ['chat_id' => $chat, 'caption' => $caption, 'parse_mode' => 'HTML'] + $extra, ['photo' => $img]);
                @unlink($img);
                return;
            }
        } catch (Throwable $e) {
            error_log('QrCode::send: ' . $e->getMessage());
        }
        if ($img) @unlink($img);
        $api->trySend($chat, $caption, $extra);
    }
}
