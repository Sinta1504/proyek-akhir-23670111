<?php

declare(strict_types=1);

function muat_env(string $pathEnv): void
{
    if (!is_file($pathEnv) || !is_readable($pathEnv)) {
        return;
    }

    $barisList = file($pathEnv, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($barisList === false) {
        return;
    }

    foreach ($barisList as $baris) {
        $baris = trim($baris);
        if ($baris === '' || str_starts_with($baris, '#')) {
            continue;
        }

        $parts = explode('=', $baris, 2);
        if (count($parts) !== 2) {
            continue;
        }

        $kunci = trim($parts[0]);
        $nilai = trim($parts[1]);

        if (
            (str_starts_with($nilai, '"') && str_ends_with($nilai, '"')) ||
            (str_starts_with($nilai, "'") && str_ends_with($nilai, "'"))
        ) {
            $nilai = substr($nilai, 1, -1);
        }

        if (getenv($kunci) === false && !array_key_exists($kunci, $_ENV)) {
            putenv($kunci . '=' . $nilai);
            $_ENV[$kunci] = $nilai;
            $_SERVER[$kunci] = $nilai;
        }
    }
}

function env_ambil(string $kunci, string $default = ''): string
{
    static $sudahDimuat = false;
    if (!$sudahDimuat) {
        $rootProyek = dirname(__DIR__);
        muat_env($rootProyek . DIRECTORY_SEPARATOR . '.env');
        $sudahDimuat = true;
    }

    $val = getenv($kunci);
    if ($val !== false && $val !== '') {
        return (string) $val;
    }

    if (isset($_ENV[$kunci]) && $_ENV[$kunci] !== '') {
        return (string) $_ENV[$kunci];
    }

    return $default;
}

function buat_koneksi_pdo(): PDO
{
    $host = env_ambil('DB_HOST', '127.0.0.1');
    $port = env_ambil('DB_PORT', '3306');
    $dbName = env_ambil('DB_NAME', 'kampus_buku_uas');
    $user = env_ambil('DB_USER', 'root');
    $pass = env_ambil('DB_PASS', '');

    $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $host, $port, $dbName);

    return new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}
