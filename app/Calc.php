<?php
defined('APP') or exit;

/**
 * Máy tính trong nhóm: thành viên gõ phép tính (VD 123+65, 1.500.000*3, (2+3)x4, 200k*10%)
 * → bot trả lời kết quả, tự xoá sau N giây. Tự viết bộ phân tích (không dùng eval).
 */
class Calc
{
    const DEFAULTS = [
        'enabled' => false,
        'groups' => [],             // rỗng = tất cả nhóm
        'autodel' => 60,            // tự xoá tin kết quả sau N giây (0 = không xoá)
        'delete_question' => false, // xoá luôn tin phép tính của thành viên (cùng lúc với tin kết quả)
        'reply' => true,            // trả lời vào tin phép tính
        'text' => '🧮 <code>{expr}</code> = <b>{result}</b>',
    ];
    const MAX_LEN = 120;

    public static function config(?array $group = null): array
    {
        return GroupFeature::resolve('calc', self::DEFAULTS, $group);
    }

    public static function save(array $in, ?array $group = null, string $by = ''): array
    {
        $c = self::config($group);
        if (array_key_exists('enabled', $in)) $c['enabled'] = !empty($in['enabled']);
        if (isset($in['groups'])) $c['groups'] = array_values(array_unique(array_map('intval', array_filter((array)$in['groups'], 'is_numeric'))));
        if (isset($in['autodel'])) $c['autodel'] = max(0, min(172800, (int)$in['autodel']));
        if (array_key_exists('delete_question', $in)) $c['delete_question'] = !empty($in['delete_question']);
        if (array_key_exists('reply', $in)) $c['reply'] = !empty($in['reply']);
        if (isset($in['text'])) {
            $t = trim(mb_substr((string)$in['text'], 0, 500));
            $c['text'] = $t !== '' ? $t : self::DEFAULTS['text'];
        }
        GroupFeature::store('calc', $c, $group, $by);
        return $c;
    }

    public static function appliesTo(array $group): bool
    {
        $c = self::config($group);
        return $c['enabled'] && (!$c['groups'] || in_array((int)$group['id'], $c['groups'], true));
    }

    /** Tin nhắn trong nhóm: là phép tính thì trả lời kết quả. Trả về true nếu đã trả lời. */
    public static function handle(Telegram $api, int $botId, array $group, array $msg): bool
    {
        $text = (string)($msg['text'] ?? '');
        if ($text === '' || !self::appliesTo($group)) return false;
        $r = self::evaluate($text);
        if (!$r) return false;
        $c = self::config($group);
        $out = strtr($c['text'], ['{expr}' => tg_esc($r['expr']), '{result}' => tg_esc($r['result']), '{name}' => tg_esc(Repo::name(['first_name' => $msg['from']['first_name'] ?? '', 'last_name' => $msg['from']['last_name'] ?? '']))]);
        $extra = [];
        if ($c['reply']) $extra['reply_parameters'] = ['message_id' => $msg['message_id'], 'allow_sending_without_reply' => true];
        if (!empty($msg['is_topic_message']) && !empty($msg['message_thread_id'])) $extra['message_thread_id'] = $msg['message_thread_id'];
        $sent = $api->trySend($group['chat_id'], $out, $extra);
        if ($sent && $c['autodel'] > 0) {
            DelQueue::add($api, $botId, $group['chat_id'], array_filter([$sent['message_id'] ?? null, $c['delete_question'] ? $msg['message_id'] : null]), $c['autodel']);
        }
        return (bool)$sent;
    }

    /**
     * Tính 1 chuỗi phép tính. null nếu không phải phép tính.
     * @return array{expr: string, result: string, value: float}|null
     */
    public static function evaluate(string $s)
    {
        $s = trim($s);
        if ($s === '' || mb_strlen($s) > self::MAX_LEN) return null;
        $s = rtrim($s, " =?");
        // Ký hiệu phép tính hay gõ trên điện thoại
        $s = str_replace(['×', '✕', '÷', '−', '–', '：', '＋', '＊', '／'], ['*', '*', '/', '-', '-', '/', '+', '*', '/'], $s);
        if (!preg_match('/^[\d\s.,+\-*\/xX%^()kKtTrR]+$/u', $s)) return null;
        $tokens = self::tokenize($s);
        if (!$tokens || count($tokens) > 60) return null;
        // Cần ít nhất 1 phép tính hai ngôi giữa 2 số (bỏ qua "-5", "100", "10%")
        $binary = false;
        for ($i = 1; $i < count($tokens); $i++) {
            if (in_array($tokens[$i]['t'], ['+', '-', '*', '/', '^'], true) && in_array($tokens[$i - 1]['t'], ['num', ')', '%'], true)) { $binary = true; break; }
        }
        if (!$binary) return null;
        // Tránh nhầm số điện thoại / mã (0901-234-567), ngày tháng (12/12/2026)
        foreach ($tokens as $t) if ($t['t'] === 'num' && preg_match('/^0\d/', $t['raw'])) return null;
        if (preg_match('#^\d{1,2}\s*[/\-]\s*\d{1,2}\s*[/\-]\s*\d{2,4}$#', $s)) return null;
        $p = new CalcParser($tokens);
        try {
            $v = $p->parse();
        } catch (CalcError $e) {
            return $e->getMessage() === 'div0' ? ['expr' => self::pretty($tokens), 'result' => 'không chia được cho 0', 'value' => NAN] : null;
        }
        if (!is_finite($v)) return null;
        return ['expr' => self::pretty($tokens), 'result' => self::fmt($v), 'value' => $v];
    }

    /** Tách số / phép tính. Số kiểu Việt Nam: 1.500.000 (dấu chấm hàng nghìn), 1,5 (dấu phẩy thập phân); 200k = 200.000, 2tr = 2.000.000 */
    private static function tokenize(string $s): ?array
    {
        $out = [];
        $n = strlen($s);
        $i = 0;
        while ($i < $n) {
            $ch = $s[$i];
            if ($ch === ' ' || $ch === "\t" || $ch === "\n") { $i++; continue; }
            if (ctype_digit($ch) || (($ch === '.' || $ch === ',') && $i + 1 < $n && ctype_digit($s[$i + 1]))) {
                $j = $i;
                while ($j < $n && (ctype_digit($s[$j]) || $s[$j] === '.' || $s[$j] === ',')) $j++;
                $raw = rtrim(substr($s, $i, $j - $i), '.,');
                $j = $i + strlen($raw);
                $val = self::number($raw);
                if ($val === null) return null;
                // Hậu tố k / tr
                $mul = 1;
                if ($j < $n && ($s[$j] === 'k' || $s[$j] === 'K')) { $mul = 1000; $j++; }
                elseif ($j + 1 < $n && strtolower(substr($s, $j, 2)) === 'tr') { $mul = 1000000; $j += 2; }
                $out[] = ['t' => 'num', 'v' => $val * $mul, 'raw' => substr($s, $i, $j - $i)];
                $i = $j;
                continue;
            }
            if ($ch === 'x' || $ch === 'X') $ch = '*';
            if (in_array($ch, ['+', '-', '*', '/', '^', '(', ')', '%'], true)) { $out[] = ['t' => $ch]; $i++; continue; }
            return null;
        }
        return $out;
    }

    private static function number(string $raw): ?float
    {
        if ($raw === '') return null;
        $dots = substr_count($raw, '.');
        $commas = substr_count($raw, ',');
        if ($dots && $commas) {
            // Dấu đứng sau cùng là dấu thập phân: 1.234,5 hoặc 1,234.5
            $dec = strrpos($raw, ',') > strrpos($raw, '.') ? ',' : '.';
            $th = $dec === ',' ? '.' : ',';
            if (substr_count($raw, $dec) > 1) return null;
            $raw = str_replace([$th, $dec], ['', '.'], $raw);
        } elseif ($dots > 1 || $commas > 1) {
            $sep = $dots > 1 ? '.' : ',';
            if (!preg_match('/^\d{1,3}(\\' . $sep . '\d{3})+$/', $raw)) return null;
            $raw = str_replace($sep, '', $raw);
        } elseif ($dots === 1 || $commas === 1) {
            $sep = $dots ? '.' : ',';
            // 1.500 / 1,500 = một nghìn năm trăm (đúng 3 chữ số sau dấu); 1.5 / 1,5 = một phẩy năm
            $raw = preg_match('/^\d{1,3}\\' . $sep . '\d{3}$/', $raw) ? str_replace($sep, '', $raw) : str_replace($sep, '.', $raw);
        }
        return is_numeric($raw) ? (float)$raw : null;
    }

    /** Phép tính viết lại cho dễ đọc: 123 + 65, 2 × 3 */
    private static function pretty(array $tokens): string
    {
        $s = '';
        foreach ($tokens as $k => $t) {
            if ($t['t'] === 'num') { $s .= $t['raw']; continue; }
            $unary = $t['t'] === '-' || $t['t'] === '+' ? ($k === 0 || in_array($tokens[$k - 1]['t'], ['+', '-', '*', '/', '^', '('], true)) : false;
            if (in_array($t['t'], ['+', '-', '*', '/'], true) && !$unary) $s .= ' ' . ['+' => '+', '-' => '-', '*' => '×', '/' => '÷'][$t['t']] . ' ';
            else $s .= $t['t'];
        }
        return trim(preg_replace('/\s+/', ' ', $s));
    }

    /** Định dạng số kiểu Việt Nam: 1.234.567,89 */
    public static function fmt(float $v): string
    {
        if (abs($v) >= 1e15) {
            [$m, $e] = explode('e', sprintf('%.6e', $v));
            return str_replace('.', ',', rtrim(rtrim($m, '0'), '.')) . ' × 10^' . (int)$e;
        }
        $neg = $v < 0;
        $v = abs($v);
        $int = floor($v);
        $dec = round($v - $int, 8);
        if ($dec >= 1) { $int += 1; $dec = 0; }
        $s = number_format($int, 0, ',', '.');
        if ($dec > 0) {
            $d = rtrim(rtrim(sprintf('%.8f', $dec), '0'), '.');
            $s .= ',' . substr($d, 2);
        }
        return ($neg && ($int > 0 || $dec > 0) ? '-' : '') . $s;
    }
}

class CalcError extends RuntimeException {}

/** Bộ phân tích đệ quy: expr = term {(+|-) term}; term = power {(*|/) power}; power = unary [^ power]; unary = (+|-) unary | postfix; postfix = primary {%} */
class CalcParser
{
    private array $t;
    private int $i = 0;
    private int $depth = 0;

    public function __construct(array $tokens) { $this->t = $tokens; }

    public function parse(): float
    {
        $v = $this->expr();
        if ($this->i !== count($this->t)) throw new CalcError('syntax');
        return $v;
    }

    private function peek(): ?string { return $this->t[$this->i]['t'] ?? null; }

    private function expr(): float
    {
        $v = $this->term();
        while (in_array($this->peek(), ['+', '-'], true)) {
            $op = $this->t[$this->i++]['t'];
            // 200 + 10% = 220 (cộng / trừ phần trăm của số trước)
            $pct = $this->isPercentTerm();
            $r = $this->term();
            if ($pct) $r = $v * $r;
            $v = $op === '+' ? $v + $r : $v - $r;
        }
        return $v;
    }

    /** Toán hạng tiếp theo chỉ là "số%" (để 200 + 10% = 220) */
    private function isPercentTerm(): bool
    {
        return ($this->t[$this->i]['t'] ?? '') === 'num' && ($this->t[$this->i + 1]['t'] ?? '') === '%'
            && !in_array($this->t[$this->i + 2]['t'] ?? '', ['*', '/', '^', '%'], true);
    }

    private function term(): float
    {
        $v = $this->power();
        while (in_array($this->peek(), ['*', '/'], true)) {
            $op = $this->t[$this->i++]['t'];
            $r = $this->power();
            if ($op === '/' && $r == 0) throw new CalcError('div0');
            $v = $op === '*' ? $v * $r : $v / $r;
        }
        return $v;
    }

    private function power(): float
    {
        $b = $this->unary();
        if ($this->peek() === '^') {
            $this->i++;
            $e = $this->power();
            if (abs($e) > 100) throw new CalcError('big');
            return $b ** $e;
        }
        return $b;
    }

    private function unary(): float
    {
        if (in_array($this->peek(), ['+', '-'], true)) {
            $op = $this->t[$this->i++]['t'];
            $v = $this->unary();
            return $op === '-' ? -$v : $v;
        }
        return $this->postfix();
    }

    private function postfix(): float
    {
        $v = $this->primary();
        while ($this->peek() === '%') { $this->i++; $v /= 100; }
        return $v;
    }

    private function primary(): float
    {
        $tk = $this->t[$this->i] ?? null;
        if (!$tk) throw new CalcError('syntax');
        if ($tk['t'] === 'num') { $this->i++; return (float)$tk['v']; }
        if ($tk['t'] === '(') {
            if (++$this->depth > 20) throw new CalcError('deep');
            $this->i++;
            $v = $this->expr();
            if ($this->peek() !== ')') throw new CalcError('syntax');
            $this->i++;
            $this->depth--;
            return $v;
        }
        throw new CalcError('syntax');
    }
}
