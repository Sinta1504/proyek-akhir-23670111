<?php

declare(strict_types=1);

$waktuMulai = microtime(true);

require_once __DIR__ . '/koneksi.php';
require_once __DIR__ . '/jwt.php';
require_once __DIR__ . '/fungsi.php';
require_once __DIR__ . '/services/eksternal.php';

// CORS dasar untuk kebutuhan client web lokal / Docker
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$requestUri = $_SERVER['REQUEST_URI'] ?? '/';
$path = parse_url($requestUri, PHP_URL_PATH) ?: '/';

// Normalisasi base path subfolder otomatis (mis. /TWS/proyek-akhir-23670111/server/...)
$scriptName = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
$scriptDir = rtrim(dirname($scriptName), '/');
if ($scriptDir !== '' && $scriptDir !== '/' && stripos($path, $scriptDir . '/') === 0) {
    $path = substr($path, strlen($scriptDir));
} elseif ($scriptDir !== '' && $scriptDir !== '/' && strcasecmp($path, $scriptDir) === 0) {
    $path = '/';
}

// Hapus segmen /index.php jika ada
if (stripos($path, '/index.php') === 0) {
    $path = substr($path, strlen('/index.php'));
}

// Normalisasi prefix tambahan jika ada
foreach (['/server', '/api'] as $prefix) {
    if (strcasecmp($path, $prefix) === 0) {
        $path = '/';
        break;
    }
    if (stripos($path, $prefix . '/') === 0) {
        $path = substr($path, strlen($prefix));
        break;
    }
}

$path = '/' . trim($path, '/');
if ($path === '//') {
    $path = '/';
}

if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

try {
    $pdo = buat_koneksi_pdo();
} catch (Throwable $e) {
    kirim_json(503, [
        'status' => 'error',
        'message' => 'Koneksi database gagal.',
        'detail' => env_ambil('APP_ENV', 'local') === 'local' ? $e->getMessage() : null,
    ]);
}

$claimsSaatIni = null;
$tokenAda = ambil_bearer_token();
if ($tokenAda !== null) {
    try {
        $claimsSaatIni = verifikasi_jwt($tokenAda);
    } catch (Throwable) {
        $claimsSaatIni = null;
    }
}

$usernameLog = isset($claimsSaatIni['username']) ? (string) $claimsSaatIni['username'] : null;

$selesaiDanLog = static function (int $statusCode, array $payload, ?string $catatan = null) use ($pdo, $method, &$path, $waktuMulai, &$usernameLog): void {
    $durasiMs = (int) round((microtime(true) - $waktuMulai) * 1000);
    catat_log_request($pdo, $method, $path, $statusCode, $durasiMs, $usernameLog, $catatan);
    kirim_json($statusCode, $payload);
};

// Health check
if ($method === 'GET' && ($path === '/' || $path === '/health')) {
    $selesaiDanLog(200, [
        'status' => 'ok',
        'service' => 'API Buku & Peminjaman (TWS)',
        'timestamp' => date(DATE_ATOM),
    ]);
}

// F1: Pendaftaran akun (selalu role terendah: anggota)
if ($method === 'POST' && $path === '/auth/register') {
    $input = baca_json_body();
    $hasilValidasi = validasi_register($input);
    if (!empty($hasilValidasi['errors'])) {
        $selesaiDanLog(422, [
            'status' => 'error',
            'message' => 'Validasi pendaftaran gagal.',
            'errors' => $hasilValidasi['errors'],
        ]);
    }

    $data = $hasilValidasi['data'];
    $cek = $pdo->prepare('SELECT id FROM users WHERE username = :u OR email = :e LIMIT 1');
    $cek->execute([':u' => $data['username'], ':e' => $data['email']]);
    if ($cek->fetch()) {
        $selesaiDanLog(409, [
            'status' => 'error',
            'message' => 'Username atau email sudah terdaftar.',
        ]);
    }

    $hash = password_hash($data['password'], PASSWORD_BCRYPT);
    $ins = $pdo->prepare(
        'INSERT INTO users (nama, username, email, password_hash, role)
         VALUES (:nama, :username, :email, :hash, :role)'
    );
    $ins->execute([
        ':nama' => $data['nama'],
        ':username' => $data['username'],
        ':email' => $data['email'],
        ':hash' => $hash,
        ':role' => 'anggota',
    ]);

    $newId = (int) $pdo->lastInsertId();
    $selesaiDanLog(201, [
        'status' => 'success',
        'message' => 'Registrasi berhasil.',
        'data' => [
            'id' => $newId,
            'nama' => $data['nama'],
            'username' => $data['username'],
            'email' => $data['email'],
            'role' => 'anggota',
        ],
    ]);
}

// F3: Login & JWT + rate limit
if ($method === 'POST' && $path === '/auth/login') {
    $input = baca_json_body();
    $identifier = trim((string) ($input['username'] ?? $input['email'] ?? ''));
    $password = (string) ($input['password'] ?? '');

    if ($identifier === '' || $password === '') {
        $selesaiDanLog(400, [
            'status' => 'error',
            'message' => 'Username/email dan password wajib diisi.',
        ]);
    }

    $rl = cek_rate_limit_login($identifier, 5, 60);
    if (!$rl['diizinkan']) {
        header('Retry-After: ' . $rl['retry_after']);
        $selesaiDanLog(429, [
            'status' => 'error',
            'message' => 'Terlalu banyak percobaan login. Coba lagi dalam ' . $rl['retry_after'] . ' detik.',
        ]);
    }

    $stmt = $pdo->prepare(
        'SELECT id, nama, username, email, password_hash, role
         FROM users WHERE username = :id1 OR email = :id2 LIMIT 1'
    );
    $stmt->execute([':id1' => $identifier, ':id2' => strtolower($identifier)]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user || !password_verify($password, (string) $user['password_hash'])) {
        catat_percobaan_login_gagal($rl);
        $selesaiDanLog(401, [
            'status' => 'error',
            'message' => 'Kredensial login tidak valid.',
        ]);
    }

    reset_percobaan_login($rl);
    $token = buat_jwt((int) $user['id'], (string) $user['username'], (string) $user['role']);
    $usernameLog = (string) $user['username'];

    $selesaiDanLog(200, [
        'status' => 'success',
        'message' => 'Login berhasil.',
        'token_type' => 'Bearer',
        'expires_in' => jwt_ttl_detik(),
        'access_token' => $token,
        'user' => [
            'id' => (int) $user['id'],
            'nama' => $user['nama'],
            'username' => $user['username'],
            'email' => $user['email'],
            'role' => $user['role'],
        ],
    ]);
}

// F3: Profil pengguna aktif
if ($method === 'GET' && $path === '/auth/me') {
    $claims = wajib_auth();
    $stmt = $pdo->prepare('SELECT id, nama, username, email, role, created_at FROM users WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => (int) $claims['sub']]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        $selesaiDanLog(404, ['status' => 'error', 'message' => 'Pengguna tidak ditemukan.']);
    }
    $selesaiDanLog(200, ['status' => 'success', 'data' => $user]);
}

// F2: Manajemen user (khusus admin)
if ($method === 'GET' && $path === '/users') {
    $claims = wajib_auth();
    wajib_role($claims, ['admin']);

    $stmt = $pdo->query('SELECT id, nama, username, email, role, created_at FROM users ORDER BY id ASC');
    $selesaiDanLog(200, ['status' => 'success', 'data' => $stmt->fetchAll()]);
}

if ($method === 'PATCH' && preg_match('#^/users/(\d+)/role$#', $path, $m)) {
    $claims = wajib_auth();
    wajib_role($claims, ['admin']);

    $targetId = (int) $m[1];
    $input = baca_json_body();
    $roleBaru = (string) ($input['role'] ?? '');
    if (!in_array($roleBaru, ['admin', 'pustakawan', 'anggota'], true)) {
        $selesaiDanLog(422, ['status' => 'error', 'message' => 'Role tidak valid.']);
    }

    $upd = $pdo->prepare('UPDATE users SET role = :role WHERE id = :id');
    $upd->execute([':role' => $roleBaru, ':id' => $targetId]);
    if ($upd->rowCount() === 0) {
        $selesaiDanLog(404, ['status' => 'error', 'message' => 'User tidak ditemukan.']);
    }
    $selesaiDanLog(200, ['status' => 'success', 'message' => 'Role user diperbarui.', 'data' => ['id' => $targetId, 'role' => $roleBaru]]);
}

// F4: Objek UTS - Buku (GET publik, mutasi pustakawan/admin)
if ($method === 'GET' && $path === '/buku') {
    $page = max(1, (int) ($_GET['page'] ?? 1));
    $perPage = max(1, min(50, (int) ($_GET['per_page'] ?? 10)));
    $offset = ($page - 1) * $perPage;
    $q = trim((string) ($_GET['q'] ?? ''));

    $allowedSort = [
        'id' => 'id',
        'judul' => 'judul',
        'penulis' => 'penulis',
        'tahun_terbit' => 'tahun_terbit',
        'stok' => 'stok',
    ];
    $sortKey = (string) ($_GET['sort'] ?? 'id');
    $sortCol = $allowedSort[$sortKey] ?? 'id';
    $orderDir = strtoupper((string) ($_GET['order'] ?? 'DESC')) === 'ASC' ? 'ASC' : 'DESC';

    $where = '';
    $params = [];
    if ($q !== '') {
        $where = 'WHERE judul LIKE :q1 OR penulis LIKE :q2 OR isbn LIKE :q3';
        $like = '%' . $q . '%';
        $params[':q1'] = $like;
        $params[':q2'] = $like;
        $params[':q3'] = $like;
    }

    $stmtCount = $pdo->prepare("SELECT COUNT(*) FROM buku $where");
    $stmtCount->execute($params);
    $total = (int) $stmtCount->fetchColumn();

    $sql = "SELECT id, isbn, judul, penulis, tahun_terbit, stok, created_at
            FROM buku $where ORDER BY $sortCol $orderDir LIMIT :limit OFFSET :offset";
    $stmt = $pdo->prepare($sql);
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v, PDO::PARAM_STR);
    }
    $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();

    $selesaiDanLog(200, [
        'status' => 'success',
        'meta' => [
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'total_pages' => (int) ceil($total / max(1, $perPage)),
        ],
        'data' => $stmt->fetchAll(),
    ]);
}

if ($method === 'GET' && preg_match('#^/buku/(\d+)$#', $path, $m)) {
    $id = (int) $m[1];
    $stmt = $pdo->prepare('SELECT id, isbn, judul, penulis, tahun_terbit, stok, created_at FROM buku WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $id]);
    $buku = $stmt->fetch();
    if (!$buku) {
        $selesaiDanLog(404, ['status' => 'error', 'message' => 'Buku tidak ditemukan.']);
    }
    $selesaiDanLog(200, ['status' => 'success', 'data' => $buku]);
}

if ($method === 'POST' && $path === '/buku') {
    $claims = wajib_auth();
    wajib_role($claims, ['admin', 'pustakawan']);

    $input = baca_json_body();
    $isbn = trim((string) ($input['isbn'] ?? ''));
    $judul = trim((string) ($input['judul'] ?? ''));
    $penulis = trim((string) ($input['penulis'] ?? ''));
    $tahun = (int) ($input['tahun_terbit'] ?? 0);
    $stok = (int) ($input['stok'] ?? 0);

    if ($isbn === '' || $judul === '' || $penulis === '' || $tahun < 1000 || $stok < 0) {
        $selesaiDanLog(422, ['status' => 'error', 'message' => 'Data buku tidak lengkap atau tidak valid.']);
    }

    $cek = $pdo->prepare('SELECT id FROM buku WHERE isbn = :isbn LIMIT 1');
    $cek->execute([':isbn' => $isbn]);
    if ($cek->fetch()) {
        $selesaiDanLog(409, ['status' => 'error', 'message' => 'ISBN sudah terdaftar.']);
    }

    $ins = $pdo->prepare(
        'INSERT INTO buku (isbn, judul, penulis, tahun_terbit, stok)
         VALUES (:isbn, :judul, :penulis, :tahun, :stok)'
    );
    $ins->execute([
        ':isbn' => $isbn,
        ':judul' => $judul,
        ':penulis' => $penulis,
        ':tahun' => $tahun,
        ':stok' => $stok,
    ]);

    $id = (int) $pdo->lastInsertId();
    $selesaiDanLog(201, [
        'status' => 'success',
        'message' => 'Buku berhasil ditambahkan.',
        'data' => ['id' => $id, 'isbn' => $isbn, 'judul' => $judul, 'penulis' => $penulis, 'tahun_terbit' => $tahun, 'stok' => $stok],
    ]);
}

if (in_array($method, ['PUT', 'PATCH'], true) && preg_match('#^/buku/(\d+)$#', $path, $m)) {
    $claims = wajib_auth();
    wajib_role($claims, ['admin', 'pustakawan']);

    $id = (int) $m[1];
    $input = baca_json_body();
    $isbn = trim((string) ($input['isbn'] ?? ''));
    $judul = trim((string) ($input['judul'] ?? ''));
    $penulis = trim((string) ($input['penulis'] ?? ''));
    $tahun = (int) ($input['tahun_terbit'] ?? 0);
    $stok = (int) ($input['stok'] ?? 0);

    if ($isbn === '' || $judul === '' || $penulis === '' || $tahun < 1000 || $stok < 0) {
        $selesaiDanLog(422, ['status' => 'error', 'message' => 'Data buku tidak valid.']);
    }

    $upd = $pdo->prepare(
        'UPDATE buku SET isbn = :isbn, judul = :judul, penulis = :penulis, tahun_terbit = :tahun, stok = :stok WHERE id = :id'
    );
    $upd->execute([
        ':isbn' => $isbn,
        ':judul' => $judul,
        ':penulis' => $penulis,
        ':tahun' => $tahun,
        ':stok' => $stok,
        ':id' => $id,
    ]);

    if ($upd->rowCount() === 0) {
        $cekAda = $pdo->prepare('SELECT id FROM buku WHERE id = :id LIMIT 1');
        $cekAda->execute([':id' => $id]);
        if (!$cekAda->fetch()) {
            $selesaiDanLog(404, ['status' => 'error', 'message' => 'Buku tidak ditemukan.']);
        }
    }

    $selesaiDanLog(200, ['status' => 'success', 'message' => 'Buku berhasil diperbarui.']);
}

if ($method === 'DELETE' && preg_match('#^/buku/(\d+)$#', $path, $m)) {
    $claims = wajib_auth();
    wajib_role($claims, ['admin', 'pustakawan']);

    $id = (int) $m[1];
    try {
        $del = $pdo->prepare('DELETE FROM buku WHERE id = :id');
        $del->execute([':id' => $id]);
        if ($del->rowCount() === 0) {
            $selesaiDanLog(404, ['status' => 'error', 'message' => 'Buku tidak ditemukan.']);
        }
        $selesaiDanLog(200, ['status' => 'success', 'message' => 'Buku berhasil dihapus.']);
    } catch (PDOException) {
        $selesaiDanLog(409, ['status' => 'error', 'message' => 'Buku tidak dapat dihapus karena masih memiliki riwayat peminjaman.']);
    }
}

// F6: API pihak ketiga - Open Library berdasarkan buku lokal
if ($method === 'GET' && preg_match('#^/buku/(\d+)/referensi$#', $path, $m)) {
    $id = (int) $m[1];
    $stmt = $pdo->prepare('SELECT id, isbn, judul, penulis FROM buku WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $id]);
    $buku = $stmt->fetch();
    if (!$buku) {
        $selesaiDanLog(404, ['status' => 'error', 'message' => 'Buku tidak ditemukan.']);
    }

    $query = trim((string) ($_GET['q'] ?? ($buku['judul'] . ' ' . $buku['penulis'])));
    $limit = max(1, min(10, (int) ($_GET['limit'] ?? 5)));
    $hasil = cari_referensi_open_library($pdo, $query, $limit, $usernameLog);

    $selesaiDanLog(200, [
        'status' => 'success',
        'buku' => $buku,
        'referensi' => $hasil,
    ]);
}

// F6: API pihak ketiga - Nager.Date hari libur nasional
if ($method === 'GET' && $path === '/libur-nasional') {
    $tahun = (int) ($_GET['tahun'] ?? date('Y'));
    $negara = (string) ($_GET['negara'] ?? 'ID');
    $hasil = ambil_libur_nasional_nager($pdo, $tahun, $negara, $usernameLog);

    $selesaiDanLog(200, [
        'status' => 'success',
        'data' => $hasil,
    ]);
}

// F2 & F4: Resource kedua - Peminjaman (dengan kepemilikan data)
if ($method === 'GET' && $path === '/peminjaman') {
    $claims = wajib_auth();
    $role = (string) $claims['role'];
    $userId = (int) $claims['sub'];

    if (in_array($role, ['admin', 'pustakawan'], true)) {
        $stmt = $pdo->query(
            'SELECT p.id, p.user_id, u.username, u.nama AS nama_anggota,
                    p.buku_id, b.judul AS judul_buku, b.isbn,
                    p.tanggal_pinjam, p.jatuh_tempo, p.tanggal_kembali, p.status, p.created_at
             FROM peminjaman p
             JOIN users u ON u.id = p.user_id
             JOIN buku b ON b.id = p.buku_id
             ORDER BY p.id DESC'
        );
        $rows = $stmt->fetchAll();
    } else {
        $stmt = $pdo->prepare(
            'SELECT p.id, p.user_id, u.username, u.nama AS nama_anggota,
                    p.buku_id, b.judul AS judul_buku, b.isbn,
                    p.tanggal_pinjam, p.jatuh_tempo, p.tanggal_kembali, p.status, p.created_at
             FROM peminjaman p
             JOIN users u ON u.id = p.user_id
             JOIN buku b ON b.id = p.buku_id
             WHERE p.user_id = :uid
             ORDER BY p.id DESC'
        );
        $stmt->execute([':uid' => $userId]);
        $rows = $stmt->fetchAll();
    }

    $selesaiDanLog(200, ['status' => 'success', 'data' => $rows]);
}

if ($method === 'POST' && $path === '/peminjaman') {
    $claims = wajib_auth();
    $role = (string) $claims['role'];
    $actorId = (int) $claims['sub'];

    $input = baca_json_body();
    $bukuId = (int) ($input['buku_id'] ?? 0);
    $targetUserId = in_array($role, ['admin', 'pustakawan'], true)
        ? (int) ($input['user_id'] ?? $actorId)
        : $actorId;

    $tanggalPinjam = trim((string) ($input['tanggal_pinjam'] ?? date('Y-m-d')));
    $jatuhTempo = trim((string) ($input['jatuh_tempo'] ?? date('Y-m-d', strtotime('+7 days'))));

    if ($bukuId <= 0 || $targetUserId <= 0) {
        $selesaiDanLog(422, ['status' => 'error', 'message' => 'buku_id dan user_id wajib valid.']);
    }

    $pdo->beginTransaction();
    try {
        $cekBuku = $pdo->prepare('SELECT id, stok FROM buku WHERE id = :id FOR UPDATE');
        $cekBuku->execute([':id' => $bukuId]);
        $buku = $cekBuku->fetch();
        if (!$buku) {
            $pdo->rollBack();
            $selesaiDanLog(404, ['status' => 'error', 'message' => 'Buku tidak ditemukan.']);
        }
        if ((int) $buku['stok'] <= 0) {
            $pdo->rollBack();
            $selesaiDanLog(409, ['status' => 'error', 'message' => 'Stok buku sedang kosong.']);
        }

        $ins = $pdo->prepare(
            'INSERT INTO peminjaman (user_id, buku_id, tanggal_pinjam, jatuh_tempo, status)
             VALUES (:user_id, :buku_id, :tgl_pinjam, :jatuh_tempo, :status)'
        );
        $ins->execute([
            ':user_id' => $targetUserId,
            ':buku_id' => $bukuId,
            ':tgl_pinjam' => $tanggalPinjam,
            ':jatuh_tempo' => $jatuhTempo,
            ':status' => 'dipinjam',
        ]);

        $updStok = $pdo->prepare('UPDATE buku SET stok = stok - 1 WHERE id = :id');
        $updStok->execute([':id' => $bukuId]);

        $pdo->commit();
        $id = (int) $pdo->lastInsertId();
        $selesaiDanLog(201, [
            'status' => 'success',
            'message' => 'Peminjaman berhasil dicatat.',
            'data' => ['id' => $id, 'user_id' => $targetUserId, 'buku_id' => $bukuId, 'status' => 'dipinjam'],
        ]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $selesaiDanLog(500, ['status' => 'error', 'message' => 'Gagal memproses peminjaman.']);
    }
}

if (in_array($method, ['PUT', 'PATCH'], true) && preg_match('#^/peminjaman/(\d+)$#', $path, $m)) {
    $claims = wajib_auth();
    $role = (string) $claims['role'];
    $actorId = (int) $claims['sub'];
    $id = (int) $m[1];

    $stmt = $pdo->prepare('SELECT id, user_id, buku_id, status FROM peminjaman WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $id]);
    $pinjam = $stmt->fetch();
    if (!$pinjam) {
        $selesaiDanLog(404, ['status' => 'error', 'message' => 'Data peminjaman tidak ditemukan.']);
    }

    if (!in_array($role, ['admin', 'pustakawan'], true) && (int) $pinjam['user_id'] !== $actorId) {
        $selesaiDanLog(403, ['status' => 'error', 'message' => 'Anda tidak berhak mengubah data peminjaman milik orang lain.']);
    }

    $input = baca_json_body();
    $statusBaru = (string) ($input['status'] ?? $pinjam['status']);
    if (!in_array($statusBaru, ['dipinjam', 'dikembalikan', 'terlambat'], true)) {
        $selesaiDanLog(422, ['status' => 'error', 'message' => 'Status peminjaman tidak valid.']);
    }

    $tanggalKembali = $statusBaru === 'dikembalikan'
        ? (string) ($input['tanggal_kembali'] ?? date('Y-m-d'))
        : null;

    $pdo->beginTransaction();
    try {
        $upd = $pdo->prepare(
            'UPDATE peminjaman SET status = :status, tanggal_kembali = :tgl_kembali WHERE id = :id'
        );
        $upd->execute([
            ':status' => $statusBaru,
            ':tgl_kembali' => $tanggalKembali,
            ':id' => $id,
        ]);

        if ($pinjam['status'] !== 'dikembalikan' && $statusBaru === 'dikembalikan') {
            $updStok = $pdo->prepare('UPDATE buku SET stok = stok + 1 WHERE id = :id');
            $updStok->execute([':id' => (int) $pinjam['buku_id']]);
        }

        $pdo->commit();
        $selesaiDanLog(200, ['status' => 'success', 'message' => 'Status peminjaman diperbarui.']);
    } catch (Throwable) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $selesaiDanLog(500, ['status' => 'error', 'message' => 'Gagal memperbarui peminjaman.']);
    }
}

// F5: Log API (khusus admin)
if ($method === 'GET' && $path === '/logs') {
    $claims = wajib_auth();
    wajib_role($claims, ['admin']);

    $limit = max(1, min(200, (int) ($_GET['limit'] ?? 50)));
    $stmt = $pdo->prepare(
        'SELECT id, waktu, username, method, path, status_code, ip_address, durasi_ms, catatan
         FROM log_api ORDER BY id DESC LIMIT :limit'
    );
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->execute();

    $selesaiDanLog(200, ['status' => 'success', 'data' => $stmt->fetchAll()]);
}

$selesaiDanLog(404, [
    'status' => 'error',
    'message' => 'Endpoint tidak ditemukan.',
]);
