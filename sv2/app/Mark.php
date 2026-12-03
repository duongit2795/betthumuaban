<?php
defined('APP') or exit;

/** Đóng dấu ảnh chống copy: ảnh thành viên gửi → bot gửi lại bản có chữ mờ, xoá ảnh gốc */
class Mark
{
    const FONT = SV2 . '/assets/fonts/DejaVuSans-Bold.ttf';

    public static function ready(): bool
    {
        return function_exists('imagettftext') && function_exists('imagecreatefromstring') && is_file(self::FONT);
    }

    public static function label(array $c, array $user, array $g): string
    {
        $clean = fn($v) => trim(preg_replace('/\s+/u', ' ', preg_replace('/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{FE0F}\x{200D}]/u', '', (string)$v)));
        $name = $clean(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''));
        $t = strtr($c['text'], ['{name}' => $name !== '' ? $name : 'ID ' . ($user['id'] ?? ''), '{username}' => !empty($user['username']) ? '@' . $user['username'] : '',
            '{id}' => (string)($user['id'] ?? ''), '{group}' => $clean($g['title']), '{date}' => date('d/m/Y')]);
        $lines = [];
        foreach (explode("\n", $t) as $l) {
            $l = trim(preg_replace('/(\s*·\s*){2,}/u', ' · ', $l), " ·\t");
            if ($l !== '') $lines[] = $l;
        }
        return implode("\n", $lines);
    }

    /** In chữ lên ảnh → JPEG */
    public static function render(string $bin, string $text, array $c): string
    {
        $src = @imagecreatefromstring($bin);
        if (!$src) throw new RuntimeException('Không đọc được ảnh');
        $sw = imagesx($src); $sh = imagesy($src);
        $k = min(1, 2560 / max($sw, $sh));
        $w = max(1, (int)round($sw * $k)); $h = max(1, (int)round($sh * $k));
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, 255, 255, 255));
        imagecopyresampled($im, $src, 0, 0, 0, 0, $w, $h, $sw, $sh);
        imagedestroy($src);
        imagealphablending($im, true);
        $fs = max(12, (int)round($w * $c['size'] / 100));
        $alpha = 127 - (int)round(127 * min(100, $c['opacity']) / 100);
        $white = $c['color'] !== 'black';
        $fg = $white ? imagecolorallocatealpha($im, 255, 255, 255, $alpha) : imagecolorallocatealpha($im, 0, 0, 0, $alpha);
        $shc = $white ? imagecolorallocatealpha($im, 0, 0, 0, min(127, $alpha + 25)) : imagecolorallocatealpha($im, 255, 255, 255, min(127, $alpha + 25));
        $lines = array_values(array_filter(array_map('trim', explode("\n", $text)), 'strlen')) ?: ['©'];
        $draw = function (float $a, int $x, int $y, string $t) use ($im, &$fs, $fg, $shc) {
            $d = max(1, (int)round($fs / 14));
            imagettftext($im, $fs, $a, $x + $d, $y + $d, $shc, self::FONT, $t);
            imagettftext($im, $fs, $a, $x, $y, $fg, self::FONT, $t);
        };
        $box = function (string $t) use (&$fs) { $b = imagettfbbox($fs, 0, self::FONT, $t); return abs($b[2] - $b[0]); };
        if ($c['style'] === 'tile') {
            $line = implode('   ·   ', $lines);
            $tw = $box($line);
            $ang = 28; $ca = cos(deg2rad($ang)); $sa = sin(deg2rad($ang));
            $stepU = $tw + $fs * 3; $stepV = (int)($fs * 3.4);
            $R = (int)(sqrt($w * $w + $h * $h) / 2) + $stepU;
            for ($r = 0, $v = -$R; $v <= $R; $v += $stepV, $r++) {
                for ($u = -$R - ($r % 2) * $stepU / 2; $u <= $R; $u += $stepU) {
                    $x = (int)($w / 2 + $u * $ca + $v * $sa); $y = (int)($h / 2 - $u * $sa + $v * $ca);
                    if ($x < -$tw - $fs || $x > $w + $fs || $y < -$fs || $y > $h + $tw * $sa + $fs) continue;
                    $draw($ang, $x, $y, $line);
                }
            }
        } else {
            $widest = fn() => max(array_map($box, $lines));
            if ($widest() > $w * 0.92) {
                $split = [];
                foreach ($lines as $l) foreach (preg_split('/\s*·\s*/u', $l) as $p) if ($p !== '') $split[] = $p;
                $lines = $split;
            }
            while ($fs > 10 && $widest() > $w * 0.92) $fs = max(10, (int)floor($fs * 0.9));
            $lh = (int)($fs * 1.45); $pad = (int)($fs * 0.9); $total = $lh * count($lines);
            foreach ($lines as $i => $t) {
                $tw = $box($t);
                if ($c['style'] === 'center') { $x = (int)(($w - $tw) / 2); $y = (int)(($h - $total) / 2) + $lh * ($i + 1) - (int)($lh * 0.3); }
                else { $x = $w - $tw - $pad; $y = $h - $pad - $total + $lh * ($i + 1) - (int)($lh * 0.3); }
                $draw(0, max($pad, $x), $y, $t);
            }
        }
        ob_start();
        imagejpeg($im, null, 90);
        imagedestroy($im);
        return (string)ob_get_clean();
    }

    /** Ảnh mẫu đã đóng dấu (xem trước trên web) */
    public static function preview(array $c, array $g): string
    {
        if (!self::ready()) fail('Máy chủ thiếu PHP GD (có FreeType) nên chưa đóng dấu được');
        $w = 960; $h = 640; $im = imagecreatetruecolor($w, $h);
        for ($y = 0; $y < $h; $y++) { $k = $y / $h; imageline($im, 0, $y, $w, $y, imagecolorallocate($im, (int)(40 + 180 * $k), (int)(110 + 60 * (1 - $k)), (int)(200 - 120 * $k))); }
        imagefilledellipse($im, 720, 200, 300, 300, imagecolorallocate($im, 250, 230, 120));
        imagefilledrectangle($im, 80, 380, 420, 600, imagecolorallocate($im, 30, 30, 40));
        ob_start(); imagejpeg($im, null, 90); imagedestroy($im); $bin = (string)ob_get_clean();
        $u = ['id' => 123456789, 'first_name' => 'Nguyễn', 'last_name' => 'Lan', 'username' => 'lan99'];
        return 'data:image/jpeg;base64,' . base64_encode(self::render($bin, self::label($c, $u, $g), $c));
    }

    /** true = đã thay ảnh (ảnh gốc đã xoá) */
    public static function handle(Tg $api, array $g, array $msg, array $m, bool $isAdmin): bool
    {
        $c = Store::feature('watermark', $g);
        if (!$c['enabled'] || !empty($msg['sender_chat']) || !empty($msg['from']['is_bot']) || ($isAdmin && $c['exempt_admins'])) return false;
        $fid = null;
        if (!empty($msg['photo'])) $fid = end($msg['photo'])['file_id'];
        elseif ($c['documents'] && preg_match('~^image/(jpeg|png|webp)$~', (string)($msg['document']['mime_type'] ?? ''))) $fid = $msg['document']['file_id'];
        if (!$fid || !self::ready()) return false;
        $tmp = DATA_DIR . '/media/wm_' . bin2hex(random_bytes(6)) . '.jpg';
        try {
            @set_time_limit(60);
            if (!is_dir(DATA_DIR . '/media')) @mkdir(DATA_DIR . '/media', 0755, true);
            file_put_contents($tmp, self::render($api->fetch($fid), self::label($c, $msg['from'], $g), $c));
            $cap = Store::tpl($c['caption'], $m, $g);
            if ($c['keep_caption'] && trim((string)($msg['caption'] ?? '')) !== '') $cap .= "\n\n" . tg_esc(trim($msg['caption']));
            $p = ['chat_id' => $g['chat_id'], 'caption' => mb_substr($cap, 0, 1024), 'parse_mode' => 'HTML'];
            if (!empty($msg['reply_to_message']['message_id']) && empty($msg['reply_to_message']['forum_topic_created'])) $p['reply_parameters'] = ['message_id' => $msg['reply_to_message']['message_id'], 'allow_sending_without_reply' => true];
            if (!empty($msg['is_topic_message']) && isset($msg['message_thread_id'])) $p['message_thread_id'] = $msg['message_thread_id'];
            $api->upload('sendPhoto', $p, ['photo' => $tmp]);
        } catch (Throwable $e) {
            Settings::set('sv2_watermark_error', mb_substr($e->getMessage(), 0, 200) . ' · ' . date('H:i d/m'));
            return false; // lỗi → giữ ảnh gốc
        } finally {
            @unlink($tmp);
        }
        $api->tryCall('deleteMessage', ['chat_id' => $g['chat_id'], 'message_id' => $msg['message_id']]);
        Chat::markDeleted($g['chat_id'], $msg['message_id'], 'Đã đóng dấu & gửi lại');
        return true;
    }
}
