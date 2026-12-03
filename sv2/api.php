<?php
require __DIR__ . '/app/boot.php';
try {
    if (installed()) { DB::connect(); DB::migrate(); }
    (new Api())->dispatch(trim((string)($_GET['r'] ?? 'status'), '/'));
} catch (HttpError $e) {
    json_out(['ok' => false, 'error' => $e->getMessage()], $e->status);
} catch (Throwable $e) {
    error_log('[sv2] ' . $e);
    json_out(['ok' => false, 'error' => 'Lỗi máy chủ: ' . $e->getMessage()], 500);
}
