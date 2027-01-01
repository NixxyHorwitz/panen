<?php
declare(strict_types=1);

/**
 * Otorisasi heartbeat aplikasi Android "Cuan Forwarder" (/api/heartbeat.php).
 * Pembayaran QRIS tidak lewat sini lagi, lihat lib/cuan_pay.php.
 */

/** Cek token dari header X-Forwarder-Token atau field "token" pada JSON. */
function forwarder_authorized(PDO $pdo, array $data): bool {
    $expected = setting($pdo, 'forwarder_token', '');
    if ($expected === '') return false;
    $given = (string)($_SERVER['HTTP_X_FORWARDER_TOKEN'] ?? ($data['token'] ?? ''));
    return $given !== '' && hash_equals($expected, $given);
}
