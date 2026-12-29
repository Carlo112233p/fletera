<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET') {
    echo json_encode(['ok' => true, 'service' => 'paps-form']);
    exit;
}

if ($method !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'method']);
    exit;
}

$raw = file_get_contents('php://input') ?: '';
if (strlen($raw) > 40000) {
    http_response_code(413);
    echo json_encode(['ok' => false, 'error' => 'too_large']);
    exit;
}

$data = json_decode($raw, true);
if (!is_array($data)) {
    $data = $_POST;
}

if (!empty($data['website'])) {
    echo json_encode(['ok' => true]);
    exit;
}

$started = (int) ($data['form_started'] ?? 0);
if ($started > 0 && (time() - $started) < 3) {
    http_response_code(429);
    echo json_encode(['ok' => false, 'error' => 'slow']);
    exit;
}

function clean(mixed $value, int $max = 2000): string {
    $text = trim((string) $value);
    $text = str_replace(["\r", "\n", "\0"], ' ', $text);
    return mb_substr($text, 0, $max);
}

function require_fields(array $data, array $fields): array {
    $out = [];
    foreach ($fields as $field => $max) {
        $value = clean($data[$field] ?? '', $max);
        if ($value === '') {
            http_response_code(422);
            echo json_encode(['ok' => false, 'error' => 'missing', 'field' => $field]);
            exit;
        }
        $out[$field] = $value;
    }
    return $out;
}

$to = 'admin@papstexaslogistics.com';

function send_via_formsubmit(string $to, array $payload, string $origin): ?array {
    if (!function_exists('curl_init')) {
        return null;
    }

    $ch = curl_init('https://formsubmit.co/ajax/' . rawurlencode($to));
    if ($ch === false) {
        return null;
    }

    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Accept: application/json',
            'Origin: ' . $origin,
            'Referer: ' . $origin . '/',
        ],
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_CONNECTTIMEOUT => 10,
    ]);

    $fsRaw = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    unset($ch);

    if (!is_string($fsRaw) || $fsRaw === '') {
        return ['success' => false, 'http' => $httpCode];
    }

    $fs = json_decode($fsRaw, true);
    return is_array($fs) ? $fs : ['success' => false, 'http' => $httpCode];
}

$kind = clean($data['form'] ?? '', 20);
$reply = '';
$fsPayload = [
    '_captcha'  => 'false',
    '_template' => 'table',
];

if ($kind === 'rental') {
    $required = require_fields($data, [
        'contact_name' => 120,
        'email' => 160,
        'phone' => 40,
        'start_date' => 32,
        'end_date' => 32,
        'city' => 120,
        'intended_use' => 2000,
    ]);

    if (!filter_var($required['email'], FILTER_VALIDATE_EMAIL)) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'error' => 'email']);
        exit;
    }

    $phoneDigits = preg_replace('/\D+/', '', $required['phone']) ?? '';
    if (strlen($phoneDigits) < 10) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'error' => 'phone']);
        exit;
    }

    $start = DateTime::createFromFormat('Y-m-d', $required['start_date']);
    $end = DateTime::createFromFormat('Y-m-d', $required['end_date']);
    if (!$start || $start->format('Y-m-d') !== $required['start_date'] || !$end || $end->format('Y-m-d') !== $required['end_date']) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'error' => 'date']);
        exit;
    }

    if ($required['end_date'] < $required['start_date']) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'error' => 'date_order']);
        exit;
    }

    $reply = $required['email'];
    $fsPayload['_subject'] = 'Rental inquiry — Paps Texas Logistics LLC';
    $fsPayload['_replyto'] = $reply;

    foreach ($required as $key => $value) {
        $fsPayload[$key] = $value;
    }
    foreach (['company_name' => 160, 'notes' => 2000] as $key => $max) {
        $value = clean($data[$key] ?? '', $max);
        if ($value !== '') {
            $fsPayload[$key] = $value;
        }
    }
} elseif ($kind !== 'quote') {
    http_response_code(422);
    echo json_encode(['ok' => false, 'error' => 'unknown_form']);
    exit;
} else {
    $required = require_fields($data, [
        'company_name' => 160,
        'contact_name' => 120,
        'email' => 160,
        'phone' => 40,
        'pickup_zip' => 16,
        'delivery_zip' => 16,
        'pickup_datetime' => 32,
        'delivery_deadline' => 32,
        'service_type' => 80,
        'weight_lbs' => 24,
        'pieces_dimensions' => 240,
        'freight_description' => 2000,
    ]);

    if (!filter_var($required['email'], FILTER_VALIDATE_EMAIL)) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'error' => 'email']);
        exit;
    }

    if (!preg_match('/^\d{5}$/', $required['pickup_zip']) || !preg_match('/^\d{5}$/', $required['delivery_zip'])) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'error' => 'zip']);
        exit;
    }

    $phoneDigits = preg_replace('/\D+/', '', $required['phone']) ?? '';
    if (strlen($phoneDigits) < 10) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'error' => 'phone']);
        exit;
    }

    if (!is_numeric($required['weight_lbs']) || (float) $required['weight_lbs'] <= 0) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'error' => 'numeric', 'field' => 'weight_lbs']);
        exit;
    }

    $parseStamp = static function (string $value): ?DateTime {
        foreach (['Y-m-d\TH:i', 'Y-m-d\TH:i:s'] as $format) {
            $parsed = DateTime::createFromFormat($format, $value);
            if ($parsed && $parsed->format($format) === $value) {
                return $parsed;
            }
        }
        return null;
    };
    $pickup = $parseStamp($required['pickup_datetime']);
    $deadline = $parseStamp($required['delivery_deadline']);
    if (!$pickup || !$deadline) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'error' => 'datetime']);
        exit;
    }

    if ($required['delivery_deadline'] < $required['pickup_datetime']) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'error' => 'date_order']);
        exit;
    }

    $optional = [
        'has_handling' => 8,
        'loading_requirements' => 500,
        'unloading_requirements' => 500,
        'forklift' => 40,
    ];

    $reply = $required['email'];
    $fsPayload['_subject'] = 'Freight quote — Paps Texas Logistics LLC';
    $fsPayload['_replyto'] = $reply;

    foreach ($required as $key => $value) {
        $fsPayload[$key] = $value;
    }
    foreach ($optional as $key => $max) {
        $value = clean($data[$key] ?? '', $max);
        if ($value !== '') {
            $fsPayload[$key] = $value;
        }
    }
}

$ip     = $_SERVER['REMOTE_ADDR'] ?? '0';
$bucket = sys_get_temp_dir() . '/paps-form-' . hash('sha256', $ip);
if (is_file($bucket) && (time() - (int) filemtime($bucket)) < 20) {
    http_response_code(429);
    echo json_encode(['ok' => false, 'error' => 'slow']);
    exit;
}

$host   = $_SERVER['HTTP_HOST'] ?? 'www.papstexaslogistics.com';
$host   = preg_replace('/[^a-zA-Z0-9.\-:]/', '', $host) ?: 'www.papstexaslogistics.com';
$origin = 'https://www.papstexaslogistics.com';
if (!str_starts_with($host, '127.0.0.1') && !str_starts_with($host, 'localhost')) {
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'https';
    $origin = $scheme . '://' . $host;
}

$fs = send_via_formsubmit($to, $fsPayload, $origin);
if (is_array($fs) && ($fs['success'] === true || $fs['success'] === 'true')) {
    @touch($bucket);
    echo json_encode(['ok' => true, 'via' => 'formsubmit']);
    exit;
}

$lines = [];
foreach ($fsPayload as $key => $value) {
    if (str_starts_with((string) $key, '_')) {
        continue;
    }
    $lines[] = $key . ': ' . $value;
}
$subject = $fsPayload['_subject'] ?? 'Freight quote — Paps Texas Logistics LLC';
$headers = [
    'MIME-Version: 1.0',
    'Content-Type: text/plain; charset=UTF-8',
    'From: Paps Texas Logistics <noreply@papstexaslogistics.com>',
    'Reply-To: ' . $reply,
];
if (@mail($to, $subject, implode("\n", $lines), implode("\r\n", $headers))) {
    @touch($bucket);
    echo json_encode(['ok' => true, 'via' => 'mail']);
    exit;
}

http_response_code(500);
echo json_encode([
    'ok'    => false,
    'error' => 'send_failed',
    'hint'  => 'Request delivery failed. Email ' . $to . ' or call (210) 749-7995.',
]);
