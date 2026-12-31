<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start([
        'cookie_httponly' => true,
        'cookie_samesite' => 'Lax',
    ]);
}

if (file_exists(__DIR__ . '/config.local.php')) {
    require_once __DIR__ . '/config.local.php';
}


const SUPABASE_URL = 'https://uocdumorxfaytxdantoz.supabase.co';
const SUPABASE_ANON_KEY = 'sb_publishable_rmtB2D9Qg_W4g_xselDYcQ_khOT_ib5';
const MIN_STOCK = 10;

function sb_service_role_key(): string {
    if (defined('SUPABASE_SERVICE_ROLE_KEY') && SUPABASE_SERVICE_ROLE_KEY !== '') {
        return (string) SUPABASE_SERVICE_ROLE_KEY;
    }
    $env = getenv('SUPABASE_SERVICE_ROLE_KEY');
    return is_string($env) ? trim($env) : '';
}

function sb_curl_json(string $method, string $url, array $headers, ?array $body = null): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => strtoupper($method),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => 20,
    ]);

    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
    }

    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    if ($raw === false) {
        return ['ok' => false, 'status' => 500, 'error' => $err ?: 'Koneksi cURL gagal', 'data' => null];
    }

    $decoded = json_decode($raw, true);
    $ok = $status >= 200 && $status < 300;

    if (!$ok) {
        $msg = is_array($decoded)
            ? ($decoded['msg'] ?? $decoded['message'] ?? $decoded['error_description'] ?? $raw)
            : $raw;
        return ['ok' => false, 'status' => $status, 'error' => (string) $msg, 'data' => $decoded];
    }

    return ['ok' => true, 'status' => $status, 'error' => null, 'data' => $decoded];
}

function sb_request(string $method, string $path, array $query = [], ?array $body = null, ?string $bearer = null): array {
    $url = rtrim(SUPABASE_URL, '/') . $path;
    if ($query) {
        $url .= '?' . http_build_query($query);
    }

    $headers = [
        'apikey: ' . SUPABASE_ANON_KEY,
        'Authorization: Bearer ' . ($bearer ?: SUPABASE_ANON_KEY),
        'Content-Type: application/json',
        'Accept: application/json',
    ];

    return sb_curl_json($method, $url, $headers, $body);
}

function sb_admin_request(string $method, string $path, array $query = [], ?array $body = null): array {
    $key = sb_service_role_key();
    if ($key === '') {
        return ['ok' => false, 'status' => 500, 'error' => 'SUPABASE_SERVICE_ROLE_KEY belum diatur.', 'data' => null];
    }

    $url = rtrim(SUPABASE_URL, '/') . $path;
    if ($query) {
        $url .= '?' . http_build_query($query);
    }

    $headers = [
        'apikey: ' . $key,
        'Authorization: Bearer ' . $key,
        'Content-Type: application/json',
        'Accept: application/json',
    ];

    return sb_curl_json($method, $url, $headers, $body);
}

function sb_auth_user(): ?array {
    $auth = $_SESSION['sb_auth'] ?? null;
    if (!is_array($auth) || empty($auth['access_token'])) {
        return null;
    }

    if (!empty($auth['expires_at']) && time() >= ((int) $auth['expires_at'] - 30) && !empty($auth['refresh_token'])) {
        $ref = sb_request('POST', '/auth/v1/token', ['grant_type' => 'refresh_token'], [
            'refresh_token' => $auth['refresh_token'],
        ]);
        if ($ref['ok'] && is_array($ref['data'])) {
            $_SESSION['sb_auth'] = [
                'access_token' => $ref['data']['access_token'],
                'refresh_token' => $ref['data']['refresh_token'] ?? $auth['refresh_token'],
                'expires_at' => time() + (int) ($ref['data']['expires_in'] ?? 3600),
                'user' => $ref['data']['user'] ?? $auth['user'],
            ];
            $auth = $_SESSION['sb_auth'];
        }
    }

    return $auth;
}

function sb_map_type_to_db(string $jenis): string {
    return match ($jenis) {
        'Masuk' => 'IN',
        'Keluar' => 'OUT',
        default => 'ADJUST',
    };
}

function sb_map_type_from_db(string $type): string {
    return match ($type) {
        'IN' => 'Masuk',
        'OUT' => 'Keluar',
        default => 'Koreksi',
    };
}

function sb_load_db(array $auth): array {
    $token = $auth['access_token'];
    $user = $auth['user'] ?? [];
    $userId = $user['id'] ?? '';
    $meta = $user['user_metadata'] ?? [];
    $actorLabel = $meta['name'] ?? $user['email'] ?? 'User';

    $prodRes = sb_request('GET', '/rest/v1/products', ['select' => '*'], null, $token);
    if (!$prodRes['ok']) {
        return ['error' => $prodRes['error'] ?: 'Gagal memuat barang.'];
    }

    $movRes = sb_request('GET', '/rest/v1/stock_movements', [
        'select' => '*',
        'order' => 'created_at.desc',
    ], null, $token);
    if (!$movRes['ok']) {
        return ['error' => $movRes['error'] ?: 'Gagal memuat riwayat mutasi.'];
    }

    $products = is_array($prodRes['data']) ? $prodRes['data'] : [];
    usort($products, static function (array $a, array $b): int {
        $sa = (string) ($a['name'] ?? $a['nama'] ?? '');
        $sb = (string) ($b['name'] ?? $b['nama'] ?? '');
        return strnatcasecmp($sa, $sb);
    });

    $byId = [];
    $items = [];
    foreach ($products as $p) {
        $harga = (float) ($p['price'] ?? $p['harga'] ?? 0);
        if (!is_finite($harga) || $harga < 0) {
            $harga = 0.0;
        }

        $item = [
            'id' => $p['id'],
            'sku' => $p['sku'],
            'nama' => $p['name'] ?? $p['nama'] ?? '',
            'kat' => $p['category'] ?? $p['kategori'] ?? 'Umum',
            'harga' => $harga,
            'stok' => (int) ($p['current_stock'] ?? $p['stok'] ?? 0),
            'sat' => $p['unit'] ?? $p['satuan'] ?? 'pcs',
            'minStock' => (int) ($p['min_stock'] ?? MIN_STOCK),
        ];
        $items[] = $item;
        $byId[$p['id']] = $item;
    }

    $movements = is_array($movRes['data']) ? $movRes['data'] : [];
    $tx = [];
    foreach ($movements as $m) {
        $prod = $byId[$m['product_id']] ?? null;
        $ts = strtotime((string) ($m['created_at'] ?? 'now')) ?: time();
        $tx[] = [
            'id' => $m['id'],
            'productId' => $m['product_id'],
            'tgl' => gmdate('Y-m-d', $ts),
            'jam' => gmdate('H:i', $ts),
            'jenis' => sb_map_type_from_db((string) ($m['type'] ?? '')),
            'sku' => $prod['sku'] ?? '-',
            'nama' => $prod['nama'] ?? 'Barang terhapus',
            'qty' => (int) ($m['qty'] ?? 0),
            'harga' => (float) ($prod['harga'] ?? 0),
            'note' => (string) ($m['note'] ?? ''),
            'oleh' => (($m['created_by'] ?? '') === $userId) ? $actorLabel : ($m['created_by'] ?: $actorLabel),
        ];
    }

    return ['items' => $items, 'tx' => $tx];
}