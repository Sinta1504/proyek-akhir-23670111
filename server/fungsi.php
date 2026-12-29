<?php

declare(strict_types=1);

function kirim_json(int $statusCode, array $payload): void
{
    if (!headers_sent()) {
        http_response_code($statusCode);
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function baca_json_body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }

    $data = json_decode($raw, true);
    if (!is_array($data)) {
        kirim_json(400, [
            'status' => 'error',
            'message' => 'Format JSON pada request body tidak valid.',
        ]);
    }

    return $data;
}

function ambil_ip_klien(): string
{
    $ip = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    if (str_contains((string) $ip, ',')) {
        $parts = explode(',', (string) $ip);
        $ip = trim($parts[0]);
    }

    return substr((string) $ip, 0, 45);
}

function bersihkan_path_log(string $uri): string
{
    $path = parse_url($uri, PHP_URL_PATH) ?: '/';
    return substr((string) $path, 0, 255);
}

function catat_log_request(
    PDO $pdo,
    string $method,
    string $path,
    int $statusCode,
    int $durasiMs,
    ?string $username = null,
    ?string $catatan = null
): void {
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO log_api (waktu, username, method, path, status_code, ip_address, durasi_ms, catatan)
             VALUES (NOW(), :username, :method, :path, :status_code, :ip_address, :durasi_ms, :catatan)'
        );
        $stmt->execute([
            ':username' => $username !== null && $username !== '' ? substr($username, 0, 50) : null,
            ':method' => strtoupper(substr($method, 0, 10)),
            ':path' => bersihkan_path_log($path),
            ':status_code' => $statusCode,
            ':ip_address' => ambil_ip_klien(),
            ':durasi_ms' => max(0, $durasiMs),
            ':catatan' => $catatan !== null ? substr($catatan, 0, 255) : null,
        ]);
    } catch (Throwable) {
        // Jangan ganggu respons utama jika log gagal ditulis.
    }
}

function cek_rate_limit_login(string $identifier, int $maksPercobaan = 5, int $windowDetik = 60): array
{
    $kunci = sha1(strtolower(trim($identifier)) . '|' . ambil_ip_klien());
    $file = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'tws_rl_' . $kunci . '.json';
    $sekarang = time();

    $timestamps = [];
    if (is_file($file)) {
        $decoded = json_decode((string) @file_get_contents($file), true);
        if (is_array($decoded)) {
            foreach ($decoded as $ts) {
                if (is_int($ts) || is_numeric($ts)) {
                    $tsInt = (int) $ts;
                    if (($sekarang - $tsInt) < $windowDetik) {
                        $timestamps[] = $tsInt;
                    }
                }
            }
        }
    }

    if (count($timestamps) >= $maksPercobaan) {
        $retryAfter = max(1, $windowDetik - ($sekarang - min($timestamps)));
        return [
            'diizinkan' => false,
            'retry_after' => $retryAfter,
        ];
    }

    return [
        'diizinkan' => true,
        'retry_after' => 0,
        'file' => $file,
        'timestamps' => $timestamps,
    ];
}

function catat_percobaan_login_gagal(array $state): void
{
    if (empty($state['file'])) {
        return;
    }
    $timestamps = $state['timestamps'] ?? [];
    $timestamps[] = time();
    @file_put_contents($state['file'], json_encode($timestamps), LOCK_EX);
}

function reset_percobaan_login(array $state): void
{
    if (!empty($state['file']) && is_file($state['file'])) {
        @unlink($state['file']);
    }
}

function wajib_auth(): array
{
    $token = ambil_bearer_token();
    if ($token === null) {
        kirim_json(401, [
            'status' => 'error',
            'message' => 'Token autentikasi tidak ditemukan.',
        ]);
    }

    try {
        return verifikasi_jwt($token);
    } catch (Throwable $e) {
        $payload = [
            'status' => 'error',
            'message' => 'Token tidak valid atau sudah kedaluwarsa.',
        ];
        if (function_exists('env_ambil') && env_ambil('APP_ENV', 'local') === 'local') {
            $payload['detail'] = $e->getMessage();
        }
        kirim_json(401, $payload);
    }
}

function wajib_role(array $userClaims, array $rolesDiizinkan): void
{
    $role = (string) ($userClaims['role'] ?? '');
    if (!in_array($role, $rolesDiizinkan, true)) {
        kirim_json(403, [
            'status' => 'error',
            'message' => 'Akses ditolak untuk role Anda.',
        ]);
    }
}

function panjang_teks(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value) : strlen($value);
}

function validasi_register(array $input): array
{
    $errors = [];

    $nama = trim((string) ($input['nama'] ?? ''));
    $username = trim((string) ($input['username'] ?? ''));
    $email = trim((string) ($input['email'] ?? ''));
    $password = (string) ($input['password'] ?? '');

    $lenNama = panjang_teks($nama);
    if ($nama === '' || $lenNama < 2 || $lenNama > 100) {
        $errors['nama'] = 'Nama wajib diisi (2–100 karakter).';
    }

    if (!preg_match('/^[A-Za-z0-9]{4,30}$/', $username)) {
        $errors['username'] = 'Username harus 4–30 karakter huruf/angka tanpa spasi.';
    }

    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors['email'] = 'Format email tidak valid.';
    }

    if (strlen($password) < 8) {
        $errors['password'] = 'Password minimal 8 karakter.';
    }

    return [
        'errors' => $errors,
        'data' => [
            'nama' => $nama,
            'username' => $username,
            'email' => strtolower($email),
            'password' => $password,
        ],
    ];
}
