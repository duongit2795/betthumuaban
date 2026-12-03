<?php
/** Giữ tương thích: bot nào đã đặt webhook về /sv2/webhook.php vẫn chạy bằng bộ xử lý chung của bản chính. */
require dirname(__DIR__) . '/webhook.php';
