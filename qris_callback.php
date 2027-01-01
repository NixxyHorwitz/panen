<?php
declare(strict_types=1);
/**
 * Callback pembayaran QRIS dari gateway pay.proservice.my.id.
 * Ditandatangani HMAC (X-Cuan-Timestamp + X-Cuan-Signature), deposit dicari dari reference.
 *
 * Jawaban selain 2xx membuat gateway mengirim ulang (maks 8x), jadi non-2xx hanya dipakai
 * untuk kegagalan yang bisa sembuh bila diulang.
 */
require_once __DIR__ . '/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

$reply = static function (array $data, int $code = 200): never {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
};

if ($_SERVER['REQUEST_METHOD'] !== 'POST') $reply(['error' => 'Method Not Allowed'], 405);

$rawBody = (string)file_get_contents('php://input');
if (!cuanpay_signature_valid($pdo, $rawBody, (string)($_SERVER['HTTP_X_CUAN_TIMESTAMP'] ?? ''), (string)($_SERVER['HTTP_X_CUAN_SIGNATURE'] ?? ''))) {
    $reply(['status' => 'unauthorized', 'error' => 'Tanda tangan callback tidak valid.'], 401);
}

$data = json_decode($rawBody, true);
if (!is_array($data)) $reply(['error' => 'Invalid JSON Payload'], 400);
if (($data['event'] ?? '') !== 'payment.paid') $reply(['status' => 'ignored', 'message' => 'Event tidak dipakai.']);

$reference = (string)($data['reference'] ?? '');
$amount    = (float)($data['amount'] ?? 0);

depo_ensure_schema($pdo);
$st = $pdo->prepare("SELECT id, status, admin_note, amount, base_amount, pay_id FROM deposits WHERE pay_ref = ?");
$st->execute([$reference]);
$row = $reference !== '' ? $st->fetch() : false;

// Callback bisa terkirim lebih dari sekali → yang sudah diproses diabaikan
// (termasuk bila depositnya kemudian dibatalkan admin: saldo tidak boleh masuk lagi)
if ($row) {
    $dup = $pdo->prepare("SELECT id FROM payment_gateway_logs WHERE deposit_id = ? AND status IN ('matched','matched_expired','matched_manual') LIMIT 1");
    $dup->execute([$row['id']]);
    if ($dupId = $dup->fetchColumn()) $reply(['status' => 'duplicate', 'log_id' => (int)$dupId, 'deposit_id' => (int)$row['id']]);
}

$pdo->prepare("INSERT INTO payment_gateway_logs (payload, status, extracted_amount) VALUES (?, 'unmatched', ?)")
    ->execute([json_encode($data, JSON_UNESCAPED_UNICODE), $amount]);
$log_id = (int)$pdo->lastInsertId();
$setLog = static function (string $status, int $depId) use ($pdo, $log_id): void {
    $pdo->prepare("UPDATE payment_gateway_logs SET status = ?, deposit_id = ? WHERE id = ?")->execute([$status, $depId, $log_id]);
};

// Tidak bisa dicocokkan otomatis: tetap 2xx (diulang pun sama), admin menindaklanjuti dari log "tidak cocok"
if (!$row) $reply(['status' => 'unmatched', 'log_id' => $log_id, 'message' => 'Reference tidak dikenal.']);

$depId = (int)$row['id'];
if ((string)($data['payment_id'] ?? '') !== (string)$row['pay_id']
    || abs($amount - (float)$row['amount']) >= 0.01
    || abs((float)($data['base_amount'] ?? 0) - (float)$row['base_amount']) >= 0.01) {
    $reply(['status' => 'unmatched', 'log_id' => $log_id, 'message' => 'Nominal atau payment_id tidak sama dengan deposit.']);
}

// Sudah di-acc manual oleh admin sebelum callback datang
if ($row['status'] === 'confirmed') {
    $setLog('matched_manual', $depId);
    $reply(['status' => 'already_confirmed', 'log_id' => $log_id, 'deposit_id' => $depId]);
}

// Bayar setelah expired / dibatalkan user tetap masuk. Yang ditolak admin harus diputuskan admin.
$closed = $row['status'] === 'rejected';
if ($closed && !in_array((string)$row['admin_note'], [DEPO_EXPIRED_NOTE, DEPO_USER_CANCEL_NOTE], true)) {
    $reply(['status' => 'unmatched', 'log_id' => $log_id, 'message' => 'Deposit sudah ditolak admin.']);
}

$res = depo_admin_confirm($pdo, $depId, true, 'Gateway QRIS');
if (!$res['ok']) {
    $setLog('failed', $depId);
    error_log("[cuanpay] callback {$reference}: " . $res['message']);
    $reply(['status' => 'failed', 'error' => 'Gagal memproses deposit.'], 500);
}
$late = $closed || !empty($data['late']);
$setLog($late ? 'matched_expired' : 'matched', $depId);

$dep = $res['dep'];
$msg = depo_confirmed_tg_text($dep, (float)$res['comm'], $late ? 'Sukses via Gateway QRIS (bayar telat)' : 'Sukses via Gateway QRIS',
    'Pembayaran terverifikasi otomatis oleh gateway (' . htmlspecialchars($reference) . ').');
if (!empty($dep['tg_msg_id'])) {
    edit_telegram_notif($pdo, (int)$dep['tg_msg_id'], $msg, []);
} else {
    send_telegram_notif($pdo, $msg, [], 'depo');
}

$reply(['status' => $late ? 'matched_expired' : 'matched', 'log_id' => $log_id, 'deposit_id' => $depId]);
