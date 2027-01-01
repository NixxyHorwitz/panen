<?php
declare(strict_types=1);

/**
 * Client gateway QRIS (pay.proservice.my.id).
 * - cuanpay_create()          : buat pembayaran saat user deposit
 * - cuanpay_signature_valid() : cek tanda tangan callback /qris_callback.php
 *
 * API key, secret, dan kode QRIS diisi di Console › Rekening & Pembayaran.
 */

/** Batas umur tanda tangan callback (detik). */
const CUANPAY_SIGNATURE_TTL = 300;

function cuanpay_base_url(): string {
    return rtrim(($_ENV['CUANPAY_BASE_URL'] ?? '') ?: 'https://pay.proservice.my.id', '/');
}

/** @return array{api_key:string, secret:string, qris:string} */
function cuanpay_config(PDO $pdo): array {
    return [
        'api_key' => trim(setting($pdo, 'cuanpay_api_key', '')),
        'secret'  => trim(setting($pdo, 'cuanpay_secret', '')),
        'qris'    => trim(setting($pdo, 'cuanpay_qris', '')),
    ];
}

/** Gateway siap dipakai? Secret ikut wajib: tanpa itu callback ditolak dan saldo tidak pernah masuk. */
function cuanpay_ready(PDO $pdo): bool {
    return !in_array('', cuanpay_config($pdo), true);
}

/** Reference unik untuk satu deposit. */
function cuanpay_new_reference(): string {
    return 'DEP-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(6)));
}

/** URL gambar QR hanya dipercaya bila berasal dari gateway. */
function cuanpay_is_gateway_url(string $url): bool {
    return str_starts_with($url, cuanpay_base_url() . '/');
}

/**
 * Buat pembayaran. Aman diulang: reference, amount, dan qris yang sama mengembalikan pembayaran yang sama.
 * @return array{ok:bool, message:string, pay?:array{payment_id:string, amount:int, base_amount:int, qris_image:string}}
 */
function cuanpay_create(PDO $pdo, string $reference, int $amount, int $expires_minutes): array {
    $cfg  = cuanpay_config($pdo);
    $body = json_encode([
        'reference'       => $reference,
        'amount'          => $amount,
        'qris'            => $cfg['qris'],
        'expires_minutes' => $expires_minutes,
    ]);

    $raw = false;
    $http = 0;
    for ($attempt = 1; $attempt <= 2; $attempt++) {
        $ch = curl_init(cuanpay_base_url() . '/?api=payment.create');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'X-Api-Key: ' . $cfg['api_key']],
            CURLOPT_POSTFIELDS     => $body,
        ]);
        $raw  = curl_exec($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        if ($raw !== false && $http < 500) break; // ulang hanya bila koneksi gagal / server error
    }

    $res = is_string($raw) ? json_decode($raw, true) : null;
    if ($http < 200 || $http >= 300 || !is_array($res)) {
        $detail = is_array($res) ? (string)($res['message'] ?? $res['error'] ?? '') : ($err ?: 'jawaban tidak dikenal');
        error_log("[cuanpay] create {$reference} gagal: HTTP {$http} {$detail}");
        return ['ok' => false, 'message' => $detail];
    }

    $pay = [
        'payment_id'  => (string)($res['payment_id'] ?? ''),
        'amount'      => (int)($res['amount'] ?? 0),
        'base_amount' => (int)($res['base_amount'] ?? 0),
        'qris_image'  => (string)($res['qris_image'] ?? ''),
    ];
    if (($res['reference'] ?? '') !== $reference || $pay['payment_id'] === '' || $pay['base_amount'] !== $amount
        || $pay['amount'] < $amount || !cuanpay_is_gateway_url($pay['qris_image'])) {
        error_log("[cuanpay] create {$reference}: jawaban tidak sesuai permintaan");
        return ['ok' => false, 'message' => 'Jawaban gateway tidak sesuai.'];
    }
    return ['ok' => true, 'message' => '', 'pay' => $pay];
}

/** Tanda tangan callback = HMAC-SHA256("timestamp.body", secret), berlaku 5 menit. */
function cuanpay_signature_valid(PDO $pdo, string $body, string $timestamp, string $signature): bool {
    $secret = cuanpay_config($pdo)['secret'];
    if ($secret === '' || $signature === '' || !ctype_digit($timestamp)) return false;
    return hash_equals(hash_hmac('sha256', $timestamp . '.' . $body, $secret), $signature)
        && abs(time() - (int)$timestamp) <= CUANPAY_SIGNATURE_TTL;
}
