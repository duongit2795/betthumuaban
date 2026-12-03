<?php
defined('APP') or exit;

/** API JSON cho giao diện web SV2: api.php?r=đường/dẫn */
class Api
{
    private array $in;
    private ?array $user = null;

    /** Đường dẫn không cần đăng nhập */
    const PUBLIC = ['status', 'login', 'install'];

    public function __construct()
    {
        $raw = file_get_contents('php://input');
        $this->in = array_merge($_GET, $raw ? (json_decode($raw, true) ?: []) : []);
    }

    private function in(string $k, $d = null) { return $this->in[$k] ?? $d; }
    private function int(string $k, int $d = 0): int { return (int)($this->in[$k] ?? $d); }
    private function str(string $k, int $max = 4000): string { return mb_substr(trim((string)($this->in[$k] ?? '')), 0, $max); }

    public function dispatch(string $r): void
    {
        self::session();
        if (!in_array($r, self::PUBLIC, true)) {
            $this->user = self::current();
            if (!$this->user) fail('Vui lòng đăng nhập', 401);
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' && !hash_equals((string)($_SESSION['csrf'] ?? ''), (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) fail('Phiên làm việc hết hạn, hãy tải lại trang', 419);
        }
        $m = 'r_' . str_replace(['/', '-'], '_', $r);
        if (!preg_match('/^r_[a-z_]+$/', $m) || !method_exists($this, $m)) fail('Không tìm thấy API', 404);
        $out = $this->$m();
        if ($out !== null) json_out(['ok' => true] + $out);
    }

    // ================= Đăng nhập =================
    private static function session(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) return;
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
        session_name('sv2_sess');
        if (is_dir(DATA_DIR . '/sessions') || @mkdir(DATA_DIR . '/sessions', 0700, true)) session_save_path(DATA_DIR . '/sessions');
        session_set_cookie_params(['lifetime' => 2592000, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
        ini_set('session.gc_maxlifetime', '2592000');
        session_start();
        if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }

    private static function current(): ?array
    {
        if (!installed() || empty($_SESSION['uid'])) return null;
        $u = DB::get("SELECT * FROM app_users WHERE id = ? AND disabled = 0 AND role = 'admin'", [$_SESSION['uid']]);
        return $u ?: null;
    }

    private function r_status(): array
    {
        $u = installed() ? self::current() : null;
        return ['installed' => installed(), 'csrf' => $_SESSION['csrf'], 'version' => SV2_VERSION,
            'site_name' => installed() ? Settings::get('site_name') : 'Tele Manager',
            'user' => $u ? ['id' => (int)$u['id'], 'username' => $u['username'], 'name' => $u['display_name'] ?: $u['username']] : null];
    }

    private function r_login(): array
    {
        if (!installed()) fail('Chưa cài đặt');
        $f = DATA_DIR . '/throttle_sv2_' . md5($_SERVER['REMOTE_ADDR'] ?? '') . '.json';
        $hits = array_filter(is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [], fn($t) => $t > now() - 600);
        if (count($hits) >= 8) fail('Thử sai quá nhiều lần, đợi vài phút nhé', 429);
        $u = DB::get('SELECT * FROM app_users WHERE username = ? AND disabled = 0', [$this->str('username', 64)]);
        if (!$u || $u['password_hash'] === '' || !password_verify((string)$this->in('password'), $u['password_hash'])) {
            $hits[] = now();
            @file_put_contents($f, json_encode(array_values($hits)));
            fail('Sai tên đăng nhập hoặc mật khẩu', 401);
        }
        if ($u['role'] !== 'admin') fail('Bản SV2 chỉ dành cho tài khoản quản trị', 403);
        session_regenerate_id(true);
        $_SESSION['uid'] = (int)$u['id'];
        DB::run('UPDATE app_users SET last_login = ? WHERE id = ?', [now(), $u['id']]);
        return $this->r_status();
    }

    private function r_logout(): array
    {
        $_SESSION = ['csrf' => bin2hex(random_bytes(16))];
        session_regenerate_id(true);
        return [];
    }

    /** Cài đặt lần đầu (khi chưa có bản chính) */
    private function r_install(): array
    {
        if (installed()) fail('Đã cài đặt');
        $user = $this->str('username', 32);
        $pw = (string)$this->in('password');
        if (!preg_match('/^[a-zA-Z0-9_.]{3,32}$/', $user)) fail('Tên đăng nhập 3-32 ký tự (chữ, số, _ .)');
        if (strlen($pw) < 6) fail('Mật khẩu tối thiểu 6 ký tự');
        if (!is_dir(DATA_DIR) && !@mkdir(DATA_DIR, 0755, true) || !is_writable(DATA_DIR)) fail('Thư mục data/ (cạnh thư mục sv2) không có quyền ghi');
        if ($this->in('driver') === 'mysql') {
            $db = ['driver' => 'mysql', 'host' => $this->str('db_host') ?: 'localhost', 'port' => $this->int('db_port', 3306) ?: 3306,
                'name' => $this->str('db_name'), 'user' => $this->str('db_user'), 'pass' => (string)$this->in('db_pass')];
            if (!$db['name'] || !$db['user']) fail('Nhập đủ tên database và user MySQL');
        } else {
            $db = ['driver' => 'sqlite', 'file' => 'db_' . bin2hex(random_bytes(8)) . '.sqlite'];
        }
        try { DB::connect($db); DB::migrate(); } catch (Throwable $e) { fail('Không kết nối được database: ' . $e->getMessage()); }
        DB::insert('app_users', ['username' => $user, 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => $user, 'role' => 'admin', 'created_at' => now()]);
        Settings::set('cron_key', bin2hex(random_bytes(12)));
        file_put_contents(CONFIG_FILE, "<?php\n// Tự sinh khi cài đặt. KHÔNG chia sẻ file này.\nreturn " . var_export(['db' => $db, 'secret' => bin2hex(random_bytes(32)), 'installed_at' => now()], true) . ";\n");
        @file_put_contents(DATA_DIR . '/index.html', '');
        return [];
    }

    // ================= Tổng quan =================
    private function r_dashboard(): array
    {
        $day = date('Y-m-d');
        $groups = DB::all('SELECT id, title, member_count, bot_is_admin, active FROM tg_groups WHERE active = 1 ORDER BY title');
        $stats = [];
        foreach (DB::all('SELECT day, SUM(messages) m, SUM(joins) j, SUM(leaves) l FROM daily_stats WHERE day >= ? GROUP BY day ORDER BY day', [date('Y-m-d', strtotime('-6 days'))]) as $r) $stats[$r['day']] = $r;
        $week = [];
        for ($i = 6; $i >= 0; $i--) { $d = date('Y-m-d', strtotime("-$i days")); $week[] = ['day' => $d, 'messages' => (int)($stats[$d]['m'] ?? 0), 'joins' => (int)($stats[$d]['j'] ?? 0), 'leaves' => (int)($stats[$d]['l'] ?? 0)]; }
        $bots = DB::all('SELECT id, username, enabled, last_error FROM tg_bots ORDER BY id');
        $warn = [];
        if (!$bots) $warn[] = ['Chưa có bot nào', '/bots'];
        foreach ($groups as $g) if (!$g['bot_is_admin']) $warn[] = ['Bot chưa là quản trị viên ở nhóm ' . $g['title'], '/g/' . $g['id']];
        $cron = (int)Settings::get('sv2_cron_last');
        if (now() - $cron > 600) $warn[] = [$cron ? 'Cron SV2 không chạy từ ' . date('H:i d/m', $cron) : 'Chưa cài cron cho SV2 (cần cho tin hẹn giờ, nhắn riêng, hết hạn captcha)', '/system'];
        return [
            'groups' => array_map(fn($g) => ['id' => (int)$g['id'], 'title' => $g['title'], 'members' => (int)$g['member_count'], 'admin' => (int)$g['bot_is_admin']], $groups),
            'today' => ['messages' => (int)DB::val('SELECT SUM(messages) FROM daily_stats WHERE day = ?', [$day]), 'joins' => (int)DB::val('SELECT SUM(joins) FROM daily_stats WHERE day = ?', [$day]),
                'actions' => (int)DB::val("SELECT COUNT(*) FROM app_logs WHERE created_at >= ? AND action IN ('warn','mute','kick','ban','delete')", [strtotime('today')])],
            'members' => (int)DB::val('SELECT SUM(member_count) FROM tg_groups WHERE active = 1'),
            'week' => $week, 'warnings' => $warn,
            'pending' => (int)DB::val("SELECT COUNT(*) FROM join_requests WHERE status = 'pending'"),
            'logs' => $this->logRows('1=1', [], 8),
        ];
    }

    // ================= Nhóm =================
    private function group(?int $id = null): array
    {
        $g = Store::group($id ?? $this->int('id'));
        if (!$g) fail('Không tìm thấy nhóm', 404);
        return $g;
    }

    private function r_groups(): array
    {
        return ['groups' => array_map(fn($g) => ['id' => (int)$g['id'], 'title' => $g['title'], 'username' => $g['username'], 'members' => (int)$g['member_count'],
            'active' => (int)$g['active'], 'admin' => (int)$g['bot_is_admin'], 'bot' => $g['bot'], 'chat_id' => (string)$g['chat_id'],
            'today' => (int)DB::val('SELECT messages FROM daily_stats WHERE group_id = ? AND day = ?', [$g['id'], date('Y-m-d')])],
            DB::all('SELECT g.*, b.username bot FROM tg_groups g LEFT JOIN tg_bots b ON b.id = g.bot_id ORDER BY g.active DESC, g.title'))];
    }

    private function r_group(): array
    {
        $g = $this->group();
        $f = [];
        foreach (array_keys(Store::FEATURES) as $k) $f[$k] = Store::feature($k, $g);
        return ['group' => ['id' => (int)$g['id'], 'title' => $g['title'], 'username' => $g['username'], 'chat_id' => (string)$g['chat_id'], 'members' => (int)$g['member_count'],
            'active' => (int)$g['active'], 'admin' => (int)$g['bot_is_admin'], 'raid_until' => Guard::raidLocked((int)$g['id'])],
            'settings' => Store::settings($g), 'features' => $f, 'watermark_ready' => Mark::ready(),
            'counts' => DB::get("SELECT COUNT(*) total, SUM(CASE WHEN status = 'muted' THEN 1 ELSE 0 END) muted, SUM(CASE WHEN status = 'banned' THEN 1 ELSE 0 END) banned,
                SUM(CASE WHEN warns > 0 THEN 1 ELSE 0 END) warned FROM tg_members WHERE group_id = ? AND is_bot = 0", [$g['id']]),
            'pending' => (int)DB::val("SELECT COUNT(*) FROM join_requests WHERE group_id = ? AND status = 'pending'", [$g['id']])];
    }

    /** Lưu cài đặt nhóm + tính năng (1 lần bấm) */
    private function r_group_save(): array
    {
        $g = $this->group();
        Store::saveSettings($g, (array)$this->in('settings', []));
        foreach ((array)$this->in('features', []) as $k => $c) if (isset(Store::FEATURES[$k]) && is_array($c)) Store::saveFeature($k, $g, $c, $this->user['username']);
        Store::log((int)$g['id'], $this->user['username'] . ' (Web)', 'settings', null, 'Cập nhật cài đặt nhóm');
        return $this->r_group();
    }

    /** Chép cài đặt của nhóm này sang các nhóm khác */
    private function r_group_copy(): array
    {
        $src = $this->group();
        $ids = array_filter(array_map('intval', (array)$this->in('to', [])), fn($i) => $i !== (int)$src['id']);
        if (!$ids) fail('Chọn nhóm nhận cài đặt');
        $keep = ['welcome_text', 'goodbye_text', 'rules_text'];
        $s = Store::settings($src);
        if (!$this->in('texts')) foreach ($keep as $k) unset($s[$k]);
        foreach ($ids as $id) {
            $g = $this->group($id);
            Store::saveSettings($g, $s);
            foreach (array_keys(Store::FEATURES) as $k) Store::saveFeature($k, $g, Store::feature($k, $src), $this->user['username']);
            Store::log($id, $this->user['username'] . ' (Web)', 'settings', null, 'Chép cài đặt từ nhóm ' . $src['title']);
        }
        return ['copied' => count($ids)];
    }

    private function r_group_sync(): array
    {
        $g = $this->group();
        $api = Store::api($g);
        try {
            $c = $api->call('getChat', ['chat_id' => $g['chat_id']]);
            DB::run('UPDATE tg_groups SET title = ?, username = ?, active = 1 WHERE id = ?', [$c['title'] ?? $g['title'], $c['username'] ?? null, $g['id']]);
            if ($n = $api->tryCall('getChatMemberCount', ['chat_id' => $g['chat_id']])) DB::run('UPDATE tg_groups SET member_count = ? WHERE id = ?', [$n, $g['id']]);
        } catch (TgError $e) {
            if ($e->migrateTo) DB::run('UPDATE tg_groups SET chat_id = ?, type = ? WHERE id = ?', [$e->migrateTo, 'supergroup', $g['id']]);
            else fail('Telegram: ' . $e->getMessage());
        }
        Store::admins($this->group(), $api, true);
        return $this->r_group();
    }

    private function r_group_send(): array
    {
        $g = $this->group();
        $text = $this->str('text');
        if ($text === '') fail('Nhập nội dung');
        $api = Store::api($g);
        try {
            $r = $api->send($g['chat_id'], $text, ['disable_notification' => (bool)$this->in('silent')]);
        } catch (TgError $e) {
            fail('Telegram: ' . $e->getMessage());
        }
        if ($this->in('pin')) $api->tryCall('pinChatMessage', ['chat_id' => $g['chat_id'], 'message_id' => $r['message_id'], 'disable_notification' => true]);
        Store::log((int)$g['id'], $this->user['username'] . ' (Web)', 'send', null, mb_substr(strip_tags($text), 0, 200));
        return [];
    }

    private function r_group_raid(): array
    {
        $g = $this->group();
        $mins = $this->int('minutes');
        if ($mins > 0) Settings::set('sv2_raid_' . $g['id'], (string)(now() + $mins * 60));
        else DB::run('DELETE FROM app_settings WHERE k = ?', ['sv2_raid_' . $g['id']]);
        Store::log((int)$g['id'], $this->user['username'] . ' (Web)', $mins > 0 ? 'raid_lock' : 'raid_unlock', null, $mins > 0 ? "Khoá thành viên mới $mins phút" : 'Mở khoá');
        return ['raid_until' => Guard::raidLocked((int)$g['id'])];
    }

    private function r_group_leave(): array
    {
        $g = $this->group();
        Store::api($g)->tryCall('leaveChat', ['chat_id' => $g['chat_id']]);
        DB::run('UPDATE tg_groups SET active = 0 WHERE id = ?', [$g['id']]);
        return [];
    }

    private function r_group_delete(): array
    {
        $g = $this->group();
        foreach (['tg_members', 'app_logs', 'daily_stats', 'tg_messages', 'group_features', 'join_requests', 'checkins'] as $t) DB::run("DELETE FROM $t WHERE group_id = ?", [$g['id']]);
        DB::run('DELETE FROM tg_rules WHERE group_id = ?', [$g['id']]);
        DB::run('DELETE FROM tg_groups WHERE id = ?', [$g['id']]);
        return [];
    }

    private function r_watermark_preview(): array
    {
        $g = $this->group();
        $c = array_merge(Store::feature('watermark', $g), Store::clean(Store::FEATURES['watermark'], (array)$this->in('config', []), 'watermark.'));
        return ['image' => Mark::preview($c, $g)];
    }

    // ================= Thành viên =================
    private function r_members(): array
    {
        $g = $this->group($this->int('group_id'));
        $w = ['group_id = ?', 'is_bot = 0'];
        $p = [$g['id']];
        if (($q = $this->str('q', 64)) !== '') {
            $w[] = '(first_name LIKE ? OR last_name LIKE ? OR username LIKE ? OR CAST(tg_user_id AS CHAR) = ?)';
            array_push($p, "%$q%", "%$q%", '%' . ltrim($q, '@') . '%', $q);
        }
        $f = $this->str('filter', 16);
        if (in_array($f, ['muted', 'banned', 'left'], true)) { $w[] = 'status = ?'; $p[] = $f; }
        elseif ($f === 'warned') $w[] = 'warns > 0';
        elseif ($f === 'admin') $w[] = 'is_admin = 1';
        elseif ($f === '') $w[] = "status IN ('member','muted')";
        $sort = ['points' => 'points DESC', 'messages' => 'messages DESC', 'active' => 'last_active DESC', 'joined' => 'joined_at DESC', 'warns' => 'warns DESC'][$this->str('sort', 16)] ?? 'points DESC';
        $where = implode(' AND ', $w);
        $page = max(1, $this->int('page', 1));
        $rows = DB::all("SELECT * FROM tg_members WHERE $where ORDER BY $sort, id DESC LIMIT 30 OFFSET " . (($page - 1) * 30), $p);
        return ['members' => array_map([$this, 'memberRow'], $rows), 'total' => (int)DB::val("SELECT COUNT(*) FROM tg_members WHERE $where", $p), 'page' => $page];
    }

    private function memberRow(array $m): array
    {
        return ['id' => (int)$m['id'], 'tg_user_id' => (string)$m['tg_user_id'], 'name' => Store::name($m), 'username' => $m['username'], 'status' => $m['status'],
            'is_admin' => (int)$m['is_admin'], 'points' => (int)$m['points'], 'messages' => (int)$m['messages'], 'warns' => (int)$m['warns'],
            'muted_until' => $m['muted_until'] ? (int)$m['muted_until'] : null, 'joined_at' => $m['joined_at'] ? (int)$m['joined_at'] : null,
            'last_active' => $m['last_active'] ? (int)$m['last_active'] : null, 'note' => $m['note']];
    }

    private function member(): array
    {
        $m = DB::get('SELECT * FROM tg_members WHERE id = ?', [$this->int('id')]);
        if (!$m) fail('Không tìm thấy thành viên', 404);
        return $m;
    }

    private function r_member(): array
    {
        $m = $this->member();
        $g = $this->group((int)$m['group_id']);
        return ['member' => $this->memberRow($m), 'group' => ['id' => (int)$g['id'], 'title' => $g['title']], 'warn_limit' => (int)Store::settings($g)['warn_limit'],
            'rank' => 1 + (int)DB::val('SELECT COUNT(*) FROM tg_members WHERE group_id = ? AND is_bot = 0 AND points > ?', [$g['id'], $m['points']]),
            'others' => DB::all('SELECT g.title, m.points, m.status FROM tg_members m JOIN tg_groups g ON g.id = m.group_id WHERE m.tg_user_id = ? AND m.group_id <> ?', [$m['tg_user_id'], $g['id']]),
            'logs' => $this->logRows('l.group_id = ? AND l.target_tg_id = ?', [$g['id'], $m['tg_user_id']], 30)];
    }

    private function r_member_act(): array
    {
        $m = $this->member();
        $g = $this->group((int)$m['group_id']);
        $a = $this->str('action', 16);
        if (!isset(Mod::TITLES[$a])) fail('Hành động không hợp lệ');
        try {
            $r = Mod::run($a, $g, ['tgUserId' => $m['tg_user_id'], 'actor' => $this->user['username'] . ' (Web)', 'source' => 'web', 'reason' => $this->str('reason', 300),
                'minutes' => $this->in('minutes') !== null ? $this->int('minutes') : null, 'amount' => $this->int('amount'), 'notify' => !$this->in('silent')]);
        } catch (TgError $e) {
            fail('Telegram: ' . $e->getMessage());
        }
        return ['member' => $this->memberRow($r)];
    }

    private function r_member_note(): array
    {
        $m = $this->member();
        DB::run('UPDATE tg_members SET note = ? WHERE id = ?', [$this->str('note', 1000), $m['id']]);
        return [];
    }

    // ================= Chat =================
    private function r_chat(): array
    {
        $g = $this->group($this->int('group_id'));
        $since = $this->int('since');
        $before = $this->int('before');
        if ($since) $rows = DB::all('SELECT * FROM tg_messages WHERE group_id = ? AND updated_at > ? ORDER BY id LIMIT 200', [$g['id'], $since]);
        else $rows = array_reverse(DB::all('SELECT * FROM tg_messages WHERE group_id = ?' . ($before ? ' AND id < ' . $before : '') . ' ORDER BY id DESC LIMIT 40', [$g['id']]));
        return ['messages' => array_map(fn($r) => ['id' => (int)$r['id'], 'mid' => (int)$r['message_id'], 'uid' => (string)$r['tg_user_id'], 'name' => $r['name'], 'username' => $r['username'],
            'bot' => (int)$r['is_bot'], 'kind' => $r['kind'], 'media' => $r['media'], 'text' => $r['text'], 'reply' => $r['reply_to'] ? ['name' => $r['reply_name'], 'text' => $r['reply_text']] : null,
            'deleted' => (int)$r['deleted'], 'note' => $r['note'], 'edited' => (int)$r['edited'], 'pinned' => (int)$r['pinned'], 'file' => $r['file_id'] ? 1 : 0,
            'file_name' => $r['file_name'], 'time' => (int)$r['created_at'], 'updated' => (int)$r['updated_at']], $rows), 'now' => now()];
    }

    /** Ảnh / tệp trong chat (GET) */
    private function r_chat_file(): ?array
    {
        $row = DB::get('SELECT * FROM tg_messages WHERE id = ?', [$this->int('id')]);
        if (!$row) fail('Không tìm thấy tin', 404);
        [$path, $mime] = Chat::download($this->group((int)$row['group_id']), $row, (bool)$this->in('thumb'));
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: private, max-age=86400');
        if ($row['file_name'] && !$this->in('thumb')) header('Content-Disposition: inline; filename="' . str_replace('"', '', $row['file_name']) . '"');
        readfile($path);
        exit;
    }

    private function r_chat_send(): array
    {
        $g = $this->group($this->int('group_id'));
        $text = $this->str('text');
        if ($text === '') fail('Nhập nội dung');
        $ex = $this->int('reply_to') ? ['reply_parameters' => ['message_id' => $this->int('reply_to'), 'allow_sending_without_reply' => true]] : [];
        try { Store::api($g)->send($g['chat_id'], $text, $ex); } catch (TgError $e) { fail('Telegram: ' . $e->getMessage()); }
        return [];
    }

    private function r_chat_delete(): array
    {
        $row = DB::get('SELECT * FROM tg_messages WHERE id = ?', [$this->int('id')]);
        if (!$row) fail('Không tìm thấy tin', 404);
        $g = $this->group((int)$row['group_id']);
        try { Store::api($g)->call('deleteMessage', ['chat_id' => $g['chat_id'], 'message_id' => $row['message_id']]); }
        catch (TgError $e) { fail('Telegram: ' . $e->getMessage() . ' (bot chỉ xoá được tin dưới 48 giờ)'); }
        Chat::markDeleted($g['chat_id'], $row['message_id'], 'Xoá từ web bởi ' . $this->user['username']);
        return [];
    }

    // ================= Duyệt thành viên =================
    private function r_requests(): array
    {
        $w = "r.status = 'pending'";
        $p = [];
        if ($gid = $this->int('group_id')) { $w .= ' AND r.group_id = ?'; $p[] = $gid; }
        return ['requests' => DB::all("SELECT r.*, g.title FROM join_requests r JOIN tg_groups g ON g.id = r.group_id WHERE $w ORDER BY r.id DESC LIMIT 200", $p)];
    }

    private function r_requests_decide(): array
    {
        $ok = (bool)$this->in('approve');
        $n = 0;
        foreach (array_map('intval', (array)$this->in('ids', [])) as $id) {
            $r = DB::get('SELECT group_id FROM join_requests WHERE id = ?', [$id]);
            if ($r && Guard::decide(Store::api($g = $this->group((int)$r['group_id'])), $g, $id, $ok, $this->user['username'] . ' (Web)')) $n++;
        }
        return ['done' => $n];
    }

    // ================= Nhật ký =================
    private function logRows(string $where, array $p, int $limit, int $offset = 0): array
    {
        return array_map(fn($r) => ['id' => (int)$r['id'], 'group' => $r['title'], 'group_id' => $r['group_id'] ? (int)$r['group_id'] : null, 'actor' => $r['actor'], 'action' => $r['action'],
            'target' => $r['target_name'], 'target_id' => $r['target_tg_id'] ? (string)$r['target_tg_id'] : null, 'detail' => $r['detail'], 'time' => (int)$r['created_at'],
            'meta' => json_decode((string)($r['meta'] ?? ''), true) ?: null, 'evidence' => json_decode((string)($r['evidence'] ?? ''), true) ?: null],
            DB::all("SELECT l.*, g.title FROM app_logs l LEFT JOIN tg_groups g ON g.id = l.group_id WHERE $where ORDER BY l.id DESC LIMIT $limit OFFSET $offset", $p));
    }

    private function r_logs(): array
    {
        $w = ['1=1'];
        $p = [];
        if ($gid = $this->int('group_id')) { $w[] = 'l.group_id = ?'; $p[] = $gid; }
        $groups = ['mod' => ['warn', 'unwarn', 'resetwarn', 'mute', 'unmute', 'kick', 'ban', 'unban'], 'auto' => ['delete', 'captcha_ok', 'captcha_fail', 'raid_lock', 'raid_unlock', 'name_decline'],
            'member' => ['join', 'leave', 'checkin', 'call_admin'], 'points' => ['points', 'setpoints']];
        if ($t = $groups[$this->str('type', 16)] ?? null) $w[] = "l.action IN ('" . implode("','", $t) . "')";
        if (($q = $this->str('q', 64)) !== '') { $w[] = '(l.target_name LIKE ? OR l.detail LIKE ? OR l.actor LIKE ? OR CAST(l.target_tg_id AS CHAR) = ?)'; array_push($p, "%$q%", "%$q%", "%$q%", $q); }
        $page = max(1, $this->int('page', 1));
        return ['logs' => $this->logRows(implode(' AND ', $w), $p, 50, ($page - 1) * 50), 'page' => $page];
    }

    // ================= Lệnh tự tạo =================
    private function r_rules(): array
    {
        return ['rules' => array_map([Rules::class, 'row'], DB::all('SELECT r.*, g.title group_title FROM tg_rules r LEFT JOIN tg_groups g ON g.id = r.group_id ORDER BY r.group_id IS NOT NULL, r.trigger_type, r.id')),
            'builtin' => array_map(fn($k, $c) => ['cmd' => $k, 'scope' => $c[0], 'desc' => $c[1], 'syntax' => $c[2]], array_keys(Bot::COMMANDS), Bot::COMMANDS)];
    }

    private function r_rules_save(): array
    {
        $id = $this->int('id');
        $old = $id ? DB::get('SELECT * FROM tg_rules WHERE id = ?', [$id]) : null;
        if ($id && !$old) fail('Không tìm thấy lệnh', 404);
        $d = Rules::sanitize($this->in, $old);
        if ($d['trigger_type'] === 'command' && DB::val('SELECT id FROM tg_rules WHERE trigger_type = ? AND trigger_value = ? AND id <> ? AND ' . ($d['group_id'] ? 'group_id = ?' : 'group_id IS NULL'),
            array_merge(['command', $d['trigger_value'], $id], $d['group_id'] ? [$d['group_id']] : []))) fail('Lệnh /' . $d['trigger_value'] . ' đã tồn tại');
        if ($id) DB::update('tg_rules', $d, 'id = ?', [$id]);
        else $id = DB::insert('tg_rules', $d + ['created_at' => now()]);
        return ['id' => $id];
    }

    private function r_rules_toggle(): array
    {
        DB::run('UPDATE tg_rules SET enabled = 1 - enabled WHERE id = ?', [$this->int('id')]);
        return [];
    }

    private function r_rules_delete(): array
    {
        DB::run('DELETE FROM tg_rules WHERE id = ?', [$this->int('id')]);
        DB::run('DELETE FROM tg_rule_hits WHERE rule_id = ?', [$this->int('id')]);
        return [];
    }

    // ================= Tin hẹn giờ =================
    private function postRow(array $p): array
    {
        return ['id' => (int)$p['id'], 'title' => $p['title'], 'group_ids' => json_decode((string)$p['group_ids'], true) ?: [], 'text' => $p['text'], 'photo' => $p['photo'] ? 1 : 0,
            'buttons' => implode("\n", array_map(fn($row) => implode(' ;; ', array_map(fn($b) => $b['text'] . ' | ' . $b['url'], $row)), json_decode((string)$p['buttons'], true) ?: [])),
            'mode' => $p['mode'], 'every_min' => (int)$p['every_min'], 'times' => $p['times'], 'pin' => (int)$p['pin'], 'del_prev' => (int)$p['del_prev'], 'silent' => (int)$p['silent'],
            'enabled' => (int)$p['enabled'], 'last_run' => $p['last_run'] ? (int)$p['last_run'] : null, 'next_run' => $p['next_run'] ? (int)$p['next_run'] : null,
            'runs' => (int)$p['runs'], 'last_error' => $p['last_error']];
    }

    private function r_posts(): array
    {
        return ['posts' => array_map([$this, 'postRow'], DB::all('SELECT * FROM sv2_posts ORDER BY enabled DESC, id DESC')),
            'groups' => DB::all('SELECT id, title FROM tg_groups WHERE active = 1 ORDER BY title'), 'cron' => (int)Settings::get('sv2_cron_last')];
    }

    private function r_posts_save(): array
    {
        $id = $this->int('id');
        $old = $id ? DB::get('SELECT * FROM sv2_posts WHERE id = ?', [$id]) : null;
        $photo = $old['photo'] ?? null;
        if (($img = (string)$this->in('image')) !== '') { // ảnh mới (data URI)
            if (!preg_match('~^data:image/(jpeg|png|webp|gif);base64,(.+)$~', $img, $mm)) fail('Ảnh không hợp lệ');
            $bin = base64_decode($mm[2], true);
            if (!$bin || strlen($bin) > 8 * 1048576) fail('Ảnh tối đa 8 MB');
            if (!is_dir(Jobs::POST_DIR)) @mkdir(Jobs::POST_DIR, 0755, true);
            @file_put_contents(Jobs::POST_DIR . '/index.html', '');
            $photo = 'p_' . bin2hex(random_bytes(8)) . '.' . ($mm[1] === 'jpeg' ? 'jpg' : $mm[1]);
            file_put_contents(Jobs::POST_DIR . '/' . $photo, $bin);
        }
        if ($this->in('remove_image')) $photo = null;
        if ($old && $old['photo'] && $old['photo'] !== $photo) @unlink(Jobs::POST_DIR . '/' . basename($old['photo']));
        $d = Jobs::sanitizePost($this->in + ['photo' => $photo]) + ['photo' => $photo];
        $d['next_run'] = !$d['enabled'] ? null : ($this->in('start_now') ? now() : Jobs::nextRun($d));
        if ($old) DB::update('sv2_posts', $d, 'id = ?', [$id]);
        else $id = DB::insert('sv2_posts', $d + ['created_at' => now()]);
        return ['post' => $this->postRow(DB::get('SELECT * FROM sv2_posts WHERE id = ?', [$id]))];
    }

    private function r_posts_run(): array
    {
        $p = DB::get('SELECT * FROM sv2_posts WHERE id = ?', [$this->int('id')]);
        if (!$p) fail('Không tìm thấy', 404);
        [$ok, $err] = Jobs::sendPost($p);
        if (!$ok && $err) fail($err);
        return ['sent' => $ok, 'error' => $err];
    }

    private function r_posts_toggle(): array
    {
        $p = DB::get('SELECT * FROM sv2_posts WHERE id = ?', [$this->int('id')]);
        if (!$p) fail('Không tìm thấy', 404);
        $on = $p['enabled'] ? 0 : 1;
        DB::run('UPDATE sv2_posts SET enabled = ?, next_run = ? WHERE id = ?', [$on, $on ? Jobs::nextRun($p) : null, $p['id']]);
        return [];
    }

    private function r_posts_delete(): array
    {
        $p = DB::get('SELECT * FROM sv2_posts WHERE id = ?', [$this->int('id')]);
        if ($p && $p['photo']) @unlink(Jobs::POST_DIR . '/' . basename($p['photo']));
        DB::run('DELETE FROM sv2_posts WHERE id = ?', [$this->int('id')]);
        return [];
    }

    // ================= Nhắn riêng hàng loạt =================
    private function r_dm(): array
    {
        $bot = DB::get('SELECT * FROM tg_bots WHERE enabled = 1 ORDER BY id LIMIT 1');
        $count = $bot ? count(Jobs::dmRecipients((int)$bot['id'], array_map('intval', (array)$this->in('group_ids', [])))) : 0;
        return ['jobs' => DB::all('SELECT * FROM sv2_dm ORDER BY id DESC LIMIT 20'), 'count' => $count, 'bot' => $bot ? $bot['username'] : null,
            'started' => $bot ? (int)DB::val('SELECT COUNT(*) FROM bot_starts WHERE bot_id = ? AND blocked = 0', [$bot['id']]) : 0];
    }

    private function r_dm_create(): array
    {
        $bot = DB::get('SELECT * FROM tg_bots WHERE enabled = 1 ORDER BY id LIMIT 1');
        if (!$bot) fail('Chưa có bot');
        $text = $this->str('text');
        if ($text === '') fail('Nhập nội dung');
        $id = Jobs::dmCreate((int)$bot['id'], array_map('intval', (array)$this->in('group_ids', [])), $text, $this->user['username']);
        return ['id' => $id];
    }

    private function r_dm_cancel(): array
    {
        DB::run("UPDATE sv2_dm SET status = 'cancelled', finished_at = ? WHERE id = ? AND status = 'sending'", [now(), $this->int('id')]);
        return [];
    }

    // ================= Bot =================
    private function r_bots(): array
    {
        $out = [];
        $sv2 = site_url() . '/webhook.php';
        foreach (DB::all('SELECT * FROM tg_bots ORDER BY id') as $b) {
            $info = $this->in('check') ? (new Tg($b['token']))->tryCall('getWebhookInfo') : null;
            $url = (string)($info['url'] ?? '');
            $out[] = ['id' => (int)$b['id'], 'username' => $b['username'], 'name' => $b['name'], 'enabled' => (int)$b['enabled'], 'last_error' => $b['last_error'],
                'groups' => (int)DB::val('SELECT COUNT(*) FROM tg_groups WHERE bot_id = ? AND active = 1', [$b['id']]),
                'webhook' => $info === null ? null : ['url' => $url, 'target' => $url === '' ? 'none' : (str_starts_with($url, $sv2) ? 'sv2' : 'main'),
                    'pending' => (int)($info['pending_update_count'] ?? 0), 'error' => $info['last_error_message'] ?? null]];
        }
        return ['bots' => $out, 'site' => site_url()];
    }

    private function r_bots_add(): array
    {
        $token = $this->str('token', 191);
        if (!preg_match('/^\d+:[\w-]{30,}$/', $token)) fail('Token không đúng định dạng (lấy từ @BotFather)');
        if (DB::val('SELECT id FROM tg_bots WHERE token = ?', [$token])) fail('Bot đã có trong danh sách');
        $api = new Tg($token);
        try { $me = $api->call('getMe'); } catch (TgError $e) { fail('Token không hợp lệ: ' . $e->getMessage()); }
        $id = DB::insert('tg_bots', ['token' => $token, 'tg_bot_id' => $me['id'], 'username' => $me['username'] ?? '', 'name' => $me['first_name'] ?? '', 'enabled' => 1, 'status' => 'running', 'created_at' => now()]);
        $warn = null;
        try { $api->setWebhook($id); $api->setCommands(); } catch (Throwable $e) { $warn = $e->getMessage(); }
        return ['id' => $id, 'warning' => $warn];
    }

    /** Trỏ webhook về SV2 hoặc về bản chính */
    private function r_bots_webhook(): array
    {
        $b = DB::get('SELECT * FROM tg_bots WHERE id = ?', [$this->int('id')]);
        if (!$b) fail('Không tìm thấy bot', 404);
        $api = new Tg($b['token']);
        try {
            if ($this->str('target', 8) === 'main') {
                $url = (Settings::get('site_url') ? rtrim(Settings::get('site_url'), '/') : preg_replace('~/sv2$~', '', site_url())) . '/webhook.php?bot=' . $b['id'];
                $api->call('setWebhook', ['url' => $url, 'secret_token' => Tg::webhookSecret((int)$b['id']), 'allowed_updates' => array_merge(Tg::UPDATES, ['message_reaction']), 'max_connections' => 40]);
            } else {
                $api->setWebhook((int)$b['id']);
                $api->setCommands();
            }
        } catch (Throwable $e) {
            fail($e->getMessage());
        }
        DB::run('UPDATE tg_bots SET last_error = NULL WHERE id = ?', [$b['id']]);
        return [];
    }

    private function r_bots_toggle(): array
    {
        DB::run('UPDATE tg_bots SET enabled = 1 - enabled WHERE id = ?', [$this->int('id')]);
        return [];
    }

    private function r_bots_delete(): array
    {
        $b = DB::get('SELECT * FROM tg_bots WHERE id = ?', [$this->int('id')]);
        if ($b) (new Tg($b['token']))->tryCall('deleteWebhook');
        DB::run('DELETE FROM tg_bots WHERE id = ?', [$this->int('id')]);
        return [];
    }

    // ================= Hệ thống =================
    private function r_system(): array
    {
        if (!Settings::get('cron_key')) Settings::set('cron_key', bin2hex(random_bytes(12)));
        return ['site_name' => Settings::get('site_name'), 'site_url' => Settings::get('site_url'), 'sv2_url' => site_url(),
            'cron' => php_cli_path() . ' ' . SV2 . '/cron.php', 'cron_url' => site_url() . '/cron.php?key=' . Settings::get('cron_key'),
            'cron_last' => (int)Settings::get('sv2_cron_last'), 'version' => SV2_VERSION, 'php' => PHP_VERSION, 'db' => cfg('db')['driver'] ?? '',
            'gd' => Mark::ready(), 'admins' => DB::all("SELECT id, username, display_name, last_login FROM app_users WHERE role = 'admin' AND disabled = 0 ORDER BY id"),
            'me' => (int)$this->user['id']];
    }

    private function r_system_save(): array
    {
        $url = rtrim($this->str('site_url', 191), '/');
        if ($url !== '' && !preg_match('~^https?://[^\s/]+(/\S*)?$~', $url)) fail('Địa chỉ web không hợp lệ');
        $url = preg_replace('~/sv2$~', '', $url);
        Settings::set('site_url', $url);
        if ($this->str('site_name', 80) !== '') Settings::set('site_name', $this->str('site_name', 80));
        return $this->r_system();
    }

    private function r_account_password(): array
    {
        if (!password_verify((string)$this->in('current'), $this->user['password_hash'])) fail('Mật khẩu hiện tại không đúng');
        if (strlen((string)$this->in('new')) < 6) fail('Mật khẩu mới tối thiểu 6 ký tự');
        DB::run('UPDATE app_users SET password_hash = ? WHERE id = ?', [password_hash((string)$this->in('new'), PASSWORD_DEFAULT), $this->user['id']]);
        return [];
    }

    private function r_admins_add(): array
    {
        $u = $this->str('username', 32);
        if (!preg_match('/^[a-zA-Z0-9_.]{3,32}$/', $u)) fail('Tên đăng nhập 3-32 ký tự (chữ, số, _ .)');
        if (strlen((string)$this->in('password')) < 6) fail('Mật khẩu tối thiểu 6 ký tự');
        $old = DB::get('SELECT * FROM app_users WHERE username = ?', [$u]);
        if ($old) DB::run("UPDATE app_users SET role = 'admin', disabled = 0, password_hash = ? WHERE id = ?", [password_hash((string)$this->in('password'), PASSWORD_DEFAULT), $old['id']]);
        else DB::insert('app_users', ['username' => $u, 'password_hash' => password_hash((string)$this->in('password'), PASSWORD_DEFAULT), 'display_name' => $u, 'role' => 'admin', 'created_at' => now()]);
        return [];
    }

    private function r_admins_remove(): array
    {
        if ($this->int('id') === (int)$this->user['id']) fail('Không thể tự xoá chính mình');
        DB::run("UPDATE app_users SET role = 'member' WHERE id = ?", [$this->int('id')]);
        return [];
    }
}
