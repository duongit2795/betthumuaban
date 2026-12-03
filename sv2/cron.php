<?php
/** Giữ tương thích: cron trỏ vào /sv2/cron.php vẫn chạy tác vụ định kỳ chung của bản chính. */
require dirname(__DIR__) . '/cron.php';
