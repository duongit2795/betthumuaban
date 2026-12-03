<?php
defined('APP') or exit;

/** PDO (SQLite / MySQL). Bảng dùng chung với bản chính; bảng riêng của SV2 có tiền tố sv2_. */
class DB
{
    private static ?PDO $pdo = null;
    private static string $driver = 'sqlite';
    const SCHEMA = 1; // phiên bản bảng riêng của SV2 (khoá app_settings: sv2_schema)

    public static function connect(?array $c = null): PDO
    {
        if (self::$pdo && $c === null) return self::$pdo;
        $c = $c ?? cfg('db');
        if (!$c) throw new RuntimeException('Chưa cấu hình database');
        self::$driver = $c['driver'];
        $o = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
        if ($c['driver'] === 'mysql') {
            $pdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $c['host'], (int)($c['port'] ?: 3306), $c['name']), $c['user'], $c['pass'], $o);
            $pdo->exec("SET time_zone = '+00:00'");
        } else {
            $pdo = new PDO('sqlite:' . DATA_DIR . '/' . $c['file'], null, null, $o);
            $pdo->exec('PRAGMA journal_mode = WAL; PRAGMA busy_timeout = 5000;');
        }
        return self::$pdo = $pdo;
    }

    public static function q(string $sql, array $p = []): PDOStatement
    {
        $st = self::connect()->prepare($sql);
        $st->execute(array_values($p));
        return $st;
    }
    public static function get(string $sql, array $p = []): ?array { $r = self::q($sql, $p)->fetch(); return $r === false ? null : $r; }
    public static function all(string $sql, array $p = []): array { return self::q($sql, $p)->fetchAll(); }
    public static function val(string $sql, array $p = []) { $r = self::q($sql, $p)->fetchColumn(); return $r === false ? null : $r; }
    public static function run(string $sql, array $p = []): int { return self::q($sql, $p)->rowCount(); }

    public static function insert(string $t, array $d): int
    {
        self::q("INSERT INTO $t (" . implode(',', array_keys($d)) . ') VALUES (' . implode(',', array_fill(0, count($d), '?')) . ')', array_values($d));
        return (int)self::connect()->lastInsertId();
    }

    public static function update(string $t, array $d, string $where, array $wp = []): int
    {
        return self::run("UPDATE $t SET " . implode(',', array_map(fn($k) => "$k = ?", array_keys($d))) . " WHERE $where", array_merge(array_values($d), $wp));
    }

    public static function in(array $ids): string
    {
        $ids = array_map('intval', $ids);
        return $ids ? implode(',', $ids) : '0';
    }

    public static function addColumn(string $t, string $c, string $def): void
    {
        try { self::connect()->exec("ALTER TABLE $t ADD COLUMN $c $def"); } catch (PDOException $e) {}
    }

    /** Tạo các bảng còn thiếu (an toàn khi chạy nhiều lần; không đụng vào bảng đã có của bản chính) */
    public static function migrate(): void
    {
        if ((int)Settings::get('sv2_schema') >= self::SCHEMA) return;
        $my = self::$driver === 'mysql';
        $pk = $my ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $big = $my ? 'BIGINT' : 'INTEGER';
        $str = $my ? 'VARCHAR(191)' : 'TEXT';
        $txt = $my ? 'MEDIUMTEXT' : 'TEXT';
        $sfx = $my ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
        $tables = [
            "app_settings (k VARCHAR(64) NOT NULL PRIMARY KEY, v $txt)",
            "app_users (id $pk, username $str NOT NULL UNIQUE, password_hash VARCHAR(255) NOT NULL, display_name $str, role VARCHAR(16) NOT NULL DEFAULT 'member',
                tg_user_id $big, link_code VARCHAR(32), disabled INT NOT NULL DEFAULT 0, created_at INT NOT NULL, last_login INT)",
            "tg_bots (id $pk, token VARCHAR(191) NOT NULL UNIQUE, tg_bot_id $big, username $str, name $str, enabled INT NOT NULL DEFAULT 1,
                status VARCHAR(16) NOT NULL DEFAULT 'stopped', last_error TEXT, created_at INT NOT NULL)",
            "tg_groups (id $pk, chat_id $big NOT NULL UNIQUE, bot_id INT, title $str, type VARCHAR(16), username $str, member_count INT DEFAULT 0,
                bot_is_admin INT DEFAULT 0, active INT NOT NULL DEFAULT 1, settings $txt, admins_json TEXT, admins_at INT DEFAULT 0, created_at INT NOT NULL, updated_at INT NOT NULL)",
            "tg_members (id $pk, group_id INT NOT NULL, tg_user_id $big NOT NULL, username $str, first_name $str, last_name $str, is_bot INT DEFAULT 0,
                is_admin INT DEFAULT 0, status VARCHAR(16) NOT NULL DEFAULT 'member', messages INT NOT NULL DEFAULT 0, points INT NOT NULL DEFAULT 0,
                warns INT NOT NULL DEFAULT 0, muted_until INT, note TEXT, last_point_at INT DEFAULT 0, flood_start INT DEFAULT 0, flood_count INT DEFAULT 0,
                joined_at INT, last_active INT, UNIQUE (group_id, tg_user_id))",
            "app_logs (id $pk, group_id INT, actor $str, action VARCHAR(32) NOT NULL, target_tg_id $big, target_name $str, detail TEXT, created_at INT NOT NULL)",
            "tg_rules (id $pk, group_id INT, name $str NOT NULL, trigger_type VARCHAR(16) NOT NULL, trigger_value TEXT NOT NULL, conditions TEXT, actions TEXT,
                enabled INT NOT NULL DEFAULT 1, show_in_menu INT NOT NULL DEFAULT 0, priority INT NOT NULL DEFAULT 0, uses INT NOT NULL DEFAULT 0, last_used INT, created_at INT NOT NULL)",
            "tg_rule_hits (rule_id INT NOT NULL, group_id INT NOT NULL, tg_user_id $big NOT NULL, last_at INT NOT NULL, PRIMARY KEY (rule_id, group_id, tg_user_id))",
            "tg_delete_queue (id $pk, bot_id INT NOT NULL, chat_id $big NOT NULL, message_id $big NOT NULL, delete_at INT NOT NULL)",
            "tg_messages (id $pk, group_id INT NOT NULL, message_id $big NOT NULL, tg_user_id $big, name $str, username $str, is_bot INT NOT NULL DEFAULT 0,
                kind VARCHAR(16) NOT NULL DEFAULT 'text', media $str, text TEXT, reply_to $big, reply_name $str, reply_text TEXT, deleted INT NOT NULL DEFAULT 0,
                note $str, edited INT NOT NULL DEFAULT 0, pinned INT NOT NULL DEFAULT 0, created_at INT NOT NULL, updated_at INT NOT NULL, UNIQUE (group_id, message_id))",
            "daily_stats (group_id INT NOT NULL, day VARCHAR(10) NOT NULL, messages INT NOT NULL DEFAULT 0, joins INT NOT NULL DEFAULT 0, leaves INT NOT NULL DEFAULT 0, PRIMARY KEY (group_id, day))",
            "checkins (id $pk, tg_user_id $big NOT NULL, group_id INT NOT NULL, day VARCHAR(10) NOT NULL, points INT NOT NULL DEFAULT 0, streak INT NOT NULL DEFAULT 1,
                created_at INT NOT NULL, UNIQUE (tg_user_id, group_id, day))",
            "captcha_pending (id $pk, group_id INT NOT NULL, tg_user_id $big NOT NULL, answer VARCHAR(32) NOT NULL, attempts INT NOT NULL DEFAULT 0, message_id $big,
                expires_at INT NOT NULL, created_at INT NOT NULL)",
            "join_events (id $pk, group_id INT NOT NULL, tg_user_id $big NOT NULL, created_at INT NOT NULL)",
            "bot_starts (bot_id INT NOT NULL, tg_user_id $big NOT NULL, started_at INT NOT NULL, blocked INT NOT NULL DEFAULT 0, updated_at INT NOT NULL, PRIMARY KEY (bot_id, tg_user_id))",
            "group_features (id $pk, group_id INT NOT NULL, feature VARCHAR(32) NOT NULL, config TEXT NOT NULL, updated_at INT NOT NULL, updated_by $str)",
            "join_requests (id $pk, group_id INT NOT NULL, tg_user_id $big NOT NULL, name $str, username $str, bio TEXT, status VARCHAR(16) NOT NULL DEFAULT 'pending',
                created_at INT NOT NULL, decided_at INT, decided_by $str)",
            // Riêng SV2: tin hẹn giờ, nhắn riêng hàng loạt
            "sv2_posts (id $pk, title $str, group_ids TEXT, text TEXT, photo $str, buttons TEXT, mode VARCHAR(16) NOT NULL DEFAULT 'interval',
                every_min INT NOT NULL DEFAULT 60, times $str, pin INT NOT NULL DEFAULT 0, del_prev INT NOT NULL DEFAULT 1, silent INT NOT NULL DEFAULT 1,
                enabled INT NOT NULL DEFAULT 1, last_run INT, next_run INT, last_msgs TEXT, runs INT NOT NULL DEFAULT 0, last_error $str, created_at INT NOT NULL)",
            "sv2_dm (id $pk, bot_id INT NOT NULL, group_ids TEXT, text TEXT, status VARCHAR(16) NOT NULL DEFAULT 'sending', total INT NOT NULL DEFAULT 0,
                sent INT NOT NULL DEFAULT 0, failed INT NOT NULL DEFAULT 0, created_by $str, created_at INT NOT NULL, finished_at INT)",
            "sv2_dm_queue (id $pk, dm_id INT NOT NULL, tg_user_id $big NOT NULL, status VARCHAR(8) NOT NULL DEFAULT 'q')",
        ];
        $pdo = self::connect();
        foreach ($tables as $t) $pdo->exec('CREATE TABLE IF NOT EXISTS ' . $t . $sfx);
        // Cột bổ sung (bản chính có thể đã thêm sẵn)
        self::addColumn('app_logs', 'meta', 'TEXT');
        self::addColumn('app_logs', 'evidence', 'TEXT');
        self::addColumn('tg_members', 'captcha_ok', 'INT NOT NULL DEFAULT 0');
        self::addColumn('tg_members', 'points_spent', 'INT NOT NULL DEFAULT 0');
        foreach (['file_id' => 'TEXT', 'thumb_id' => 'TEXT', 'file_name' => $str, 'file_size' => 'INT', 'mime' => 'VARCHAR(64)'] as $c => $d) self::addColumn('tg_messages', $c, $d);
        foreach ([
            'idx_members_points' => 'tg_members (group_id, points)', 'idx_logs_group' => 'app_logs (group_id, created_at)',
            'idx_delq_time' => 'tg_delete_queue (delete_at)', 'idx_msg_updated' => 'tg_messages (group_id, updated_at)',
            'idx_captcha_exp' => 'captcha_pending (expires_at)', 'idx_join_events' => 'join_events (group_id, created_at)',
            'idx_group_feat' => 'group_features (group_id, feature)', 'idx_sv2_dmq' => 'sv2_dm_queue (dm_id, status)',
        ] as $n => $d) {
            try { $pdo->exec($my ? "CREATE INDEX $n ON $d" : "CREATE INDEX IF NOT EXISTS $n ON $d"); } catch (PDOException $e) {}
        }
        Settings::set('sv2_schema', (string)self::SCHEMA);
    }
}
