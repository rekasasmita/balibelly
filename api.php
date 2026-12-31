<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';

header('Content-Type: application/json; charset=utf-8');

function json_out(int $code, array $payload): never {
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

$action = $_GET['action'] ?? '';
$raw = file_get_contents('php://input') ?: '';
$input = json_decode($raw, true);
if (!is_array($input)) {
    $input = $_POST;
}

if ($action === 'login') {
    $email = trim((string) ($input['email'] ?? ''));
    $password = (string) ($input['password'] ?? '');
    if ($email === '' || $password === '') {
        json_out(400, ['error' => 'Email dan kata sandi wajib diisi.']);
    }

    $res = sb_request('POST', '/auth/v1/token', ['grant_type' => 'password'], [
        'email' => $email,
        'password' => $password,
    ]);
    if (!$res['ok'] || empty($res['data']['access_token'])) {
        json_out(401, ['error' => $res['error'] ?: 'Email atau kata sandi salah.']);
    }

    $_SESSION['sb_auth'] = [
        'access_token' => $res['data']['access_token'],
        'refresh_token' => $res['data']['refresh_token'] ?? '',
        'expires_at' => time() + (int) ($res['data']['expires_in'] ?? 3600),
        'user' => $res['data']['user'] ?? [],
    ];
    $_SESSION['ui'] = [
        'page' => (strcasecmp((string) ($res['data']['user']['user_metadata']['role'] ?? 'Owner'), 'Owner') === 0) ? 'Dashboard' : 'Data Barang',
        'cart' => [],
        'tipe' => 'Keluar',
    ];

    $db = sb_load_db($_SESSION['sb_auth']);
    json_out(200, ['ok' => true, 'db' => $db, 'ui' => $_SESSION['ui']]);
}

if ($action === 'logout') {
    $auth = $_SESSION['sb_auth'] ?? null;
    if (is_array($auth) && !empty($auth['access_token'])) {
        sb_request('POST', '/auth/v1/logout', [], null, $auth['access_token']);
    }
    unset($_SESSION['sb_auth'], $_SESSION['ui']);
    json_out(200, ['ok' => true]);
}

$auth = sb_auth_user();
if (!$auth) {
    json_out(401, ['error' => 'Sesi berakhir, silakan masuk kembali.']);
}

$token = $auth['access_token'];
$user = $auth['user'] ?? [];
$userId = (string) ($user['id'] ?? '');
$role = (string) ($user['user_metadata']['role'] ?? 'Owner');
$isOwner = strcasecmp($role, 'Owner') === 0;

if ($action === 'state') {
    $db = sb_load_db($auth);
    if (!empty($db['error'])) {
        json_out(500, ['error' => $db['error']]);
    }
    json_out(200, ['ok' => true, 'db' => $db, 'ui' => $_SESSION['ui'] ?? ['page' => 'Data Barang', 'cart' => [], 'tipe' => 'Keluar']]);
}

if ($action === 'save_ui') {
    $ui = $_SESSION['ui'] ?? ['page' => 'Data Barang', 'cart' => [], 'tipe' => 'Keluar'];
    if (isset($input['page'])) $ui['page'] = (string) $input['page'];
    if (isset($input['tipe'])) $ui['tipe'] = (string) $input['tipe'];
    if (array_key_exists('cart', $input)) {
        $ui['cart'] = is_array($input['cart']) ? $input['cart'] : [];
    }
    $_SESSION['ui'] = $ui;
    json_out(200, ['ok' => true, 'ui' => $ui]);
}

if ($action === 'add_product') {
    $sku      = strtoupper(trim((string) ($input['sku'] ?? '')));
    $nama     = trim((string) ($input['nama'] ?? ''));
    $kat      = trim((string) ($input['kat'] ?? 'Umum')) ?: 'Umum';
    $harga    = max(0, (int) round((float) ($input['harga'] ?? 0)));
    $stok     = max(0, (int) ($input['stok'] ?? 0));
    $sat      = trim((string) ($input['sat'] ?? 'pcs')) ?: 'pcs';
    $minStock = max(0, (int) ($input['min_stock'] ?? 0));

    if ($sku === '' || $nama === '') {
        json_out(400, ['error' => 'SKU dan nama barang wajib diisi.']);
    }

    $ins = sb_request('POST', '/rest/v1/products', [], [
        'sku'           => $sku,
        'name'          => $nama,
        'category'      => $kat,
        'price'         => $harga,
        'current_stock' => $stok,
        'unit'          => $sat,
        'min_stock'     => $minStock,
    ], $token);

    if (!$ins['ok']) {
        json_out(400, ['error' => $ins['error'] ?: 'Gagal menambah barang.']);
    }

    json_out(200, ['ok' => true, 'db' => sb_load_db($auth)]);
}

if ($action === 'update_product') {
    $id       = (string) ($input['id'] ?? '');
    $nama     = trim((string) ($input['nama'] ?? ''));
    $kat      = trim((string) ($input['kat'] ?? 'Umum')) ?: 'Umum';
    $harga    = max(0, (int) round((float) ($input['harga'] ?? 0)));
    $sat      = trim((string) ($input['sat'] ?? 'pcs')) ?: 'pcs';
    $minStock = max(0, (int) ($input['min_stock'] ?? 0));

    if ($id === '' || $nama === '') {
        json_out(400, ['error' => 'Data edit barang tidak valid.']);
    }

    $upd = sb_request('PATCH', '/rest/v1/products', ['id' => 'eq.' . $id], [
        'name'      => $nama,
        'category'  => $kat,
        'price'     => $harga,
        'unit'      => $sat,
        'min_stock' => $minStock,
    ], $token);

    if (!$upd['ok']) {
        json_out(400, ['error' => $upd['error'] ?: 'Gagal mengubah barang.']);
    }

    json_out(200, ['ok' => true, 'db' => sb_load_db($auth)]);
}

if ($action === 'delete_product') {
    if (!$isOwner) json_out(403, ['error' => 'Hanya Owner yang dapat menghapus barang.']);
    $id = (string) ($input['id'] ?? '');

    $del = sb_request('DELETE', '/rest/v1/products', ['id' => 'eq.' . $id], null, $token);
    if (!$del['ok']) {
        json_out(400, ['error' => $del['error'] ?: 'Gagal menghapus barang.']);
    }
    json_out(200, ['ok' => true, 'db' => sb_load_db($auth)]);
}

if ($action === 'record_movement') {
    $productId = (string) ($input['productId'] ?? '');
    $jenis = (string) ($input['jenis'] ?? 'Keluar');
    $note = (string) ($input['note'] ?? '');
    $cleanQty = (int) floor(abs((float) ($input['qty'] ?? 0)));
    $dbType = sb_map_type_to_db($jenis);

    if ($productId === '' || $cleanQty <= 0) {
        json_out(400, ['error' => 'Data mutasi tidak valid.']);
    }

    $prodRes = sb_request('GET', '/rest/v1/products', ['select' => '*', 'id' => 'eq.' . $productId], null, $token);
    $current = ($prodRes['ok'] && !empty($prodRes['data'][0])) ? $prodRes['data'][0] : null;
    if (!$current) {
        json_out(404, ['error' => 'Barang tidak ditemukan.']);
    }

    $curStock = (int) ($current['current_stock'] ?? $current['stok'] ?? 0);
    if ($dbType === 'OUT' && $curStock < $cleanQty) {
        json_out(400, ['error' => 'Stok ' . ($current['name'] ?? '') . ' tidak cukup (sisa ' . $curStock . ').']);
    }

    $nextStock = match ($dbType) {
        'IN' => $curStock + $cleanQty,
        'OUT' => $curStock - $cleanQty,
        default => $cleanQty,
    };

    $insMov = sb_request('POST', '/rest/v1/stock_movements', [], [
        'product_id' => $productId,
        'type' => $dbType,
        'qty' => $cleanQty,
        'note' => $note,
        'created_by' => $userId ?: null,
    ], $token);
    if (!$insMov['ok']) {
        json_out(400, ['error' => $insMov['error'] ?: 'Gagal mencatat mutasi.']);
    }

    $updProd = sb_request('PATCH', '/rest/v1/products', ['id' => 'eq.' . $productId], [
        'current_stock' => $nextStock,
    ], $token);
    if (!$updProd['ok']) {
        json_out(400, ['error' => $updProd['error'] ?: 'Gagal memperbarui stok.']);
    }

    json_out(200, ['ok' => true, 'db' => sb_load_db($auth)]);
}

if ($action === 'list_users') {
    if (!$isOwner) json_out(403, ['error' => 'Akses khusus Owner.']);

    $res = sb_admin_request('GET', '/auth/v1/admin/users', [
        'page' => 1,
        'per_page' => 100,
    ]);
    if (!$res['ok']) {
        json_out($res['status'] ?: 400, ['error' => $res['error'] ?: 'Gagal memuat daftar pegawai.']);
    }

    $rawUsers = $res['data']['users'] ?? (is_array($res['data']) ? $res['data'] : []);
    $users = [];
    foreach ($rawUsers as $u) {
        if (!is_array($u)) continue;
        $uMeta = is_array($u['user_metadata'] ?? null) ? $u['user_metadata'] : [];
        $users[] = [
            'id' => (string) ($u['id'] ?? ''),
            'email' => (string) ($u['email'] ?? ''),
            'name' => (string) ($uMeta['name'] ?? $uMeta['nama'] ?? ''),
            'role' => (string) ($uMeta['role'] ?? 'Pegawai'),
        ];
    }

    json_out(200, ['ok' => true, 'users' => $users]);
}

if ($action === 'create_user') {
    if (!$isOwner) json_out(403, ['error' => 'Akses khusus Owner.']);

    $name = trim((string) ($input['name'] ?? ''));
    $email = trim((string) ($input['email'] ?? ''));
    $password = (string) ($input['password'] ?? '');
    $uRole = (strcasecmp((string) ($input['role'] ?? 'Pegawai'), 'Owner') === 0) ? 'Owner' : 'Pegawai';

    if ($email === '' || strlen($password) < 6) {
        json_out(400, ['error' => 'Email wajib diisi dan kata sandi minimal 6 karakter.']);
    }

    $res = sb_admin_request('POST', '/auth/v1/admin/users', [], [
        'email' => $email,
        'password' => $password,
        'email_confirm' => true,
        'user_metadata' => [
            'name' => $name !== '' ? $name : $email,
            'role' => $uRole,
        ],
    ]);
    if (!$res['ok']) {
        json_out($res['status'] ?: 400, ['error' => $res['error'] ?: 'Gagal membuat akun pegawai.']);
    }

    json_out(200, ['ok' => true, 'user' => $res['data']]);
}

if ($action === 'update_user') {
    if (!$isOwner) json_out(403, ['error' => 'Akses khusus Owner.']);

    $id = trim((string) ($input['id'] ?? ''));
    $name = trim((string) ($input['name'] ?? ''));
    $email = trim((string) ($input['email'] ?? ''));
    $password = (string) ($input['password'] ?? '');
    $uRole = (strcasecmp((string) ($input['role'] ?? 'Pegawai'), 'Owner') === 0) ? 'Owner' : 'Pegawai';

    if ($id === '' || $email === '') {
        json_out(400, ['error' => 'ID dan email pegawai wajib diisi.']);
    }

    $payload = [
        'email' => $email,
        'user_metadata' => [
            'name' => $name !== '' ? $name : $email,
            'role' => $uRole,
        ],
    ];
    if ($password !== '') {
        if (strlen($password) < 6) {
            json_out(400, ['error' => 'Kata sandi baru minimal 6 karakter.']);
        }
        $payload['password'] = $password;
    }

    $res = sb_admin_request('PUT', '/auth/v1/admin/users/' . rawurlencode($id), [], $payload);
    if (!$res['ok']) {
        json_out($res['status'] ?: 400, ['error' => $res['error'] ?: 'Gagal memperbarui pegawai.']);
    }

    json_out(200, ['ok' => true, 'user' => $res['data']]);
}

if ($action === 'delete_user') {
    if (!$isOwner) json_out(403, ['error' => 'Akses khusus Owner.']);

    $id = trim((string) ($input['id'] ?? ''));
    if ($id === '') {
        json_out(400, ['error' => 'ID pegawai wajib diisi.']);
    }
    if ($userId !== '' && $id === $userId) {
        json_out(400, ['error' => 'Tidak bisa menghapus akun sendiri.']);
    }

    $res = sb_admin_request('DELETE', '/auth/v1/admin/users/' . rawurlencode($id));
    if (!$res['ok']) {
        json_out($res['status'] ?: 400, ['error' => $res['error'] ?: 'Gagal menghapus pegawai.']);
    }

    json_out(200, ['ok' => true]);
}

json_out(404, ['error' => 'Aksi tidak dikenal.']);