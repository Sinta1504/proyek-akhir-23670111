<?php
// =====================================================================
// test_client.php -- CLI Test Script untuk API Buku (UTS)
// Nama: Sinta Nur Fiamanila Najwa | NIM: 23670111
// =====================================================================
$base = $argv[1] ?? ($_GET['base'] ?? 'http://localhost/tws/project-uts-buku/server');
$base = rtrim($base, '/');
if (php_sapi_name() != 'cli') header('Content-Type: text/plain; charset=utf-8');

$lulus = 0;
$gagal = 0;

function panggil($method, $path, $data = null, $token = null) {
    global $base;
    $ch = curl_init($base . $path);
    $headers = ['Content-Type: application/json'];
    if ($token) $headers[] = 'Authorization: Bearer ' . $token;

    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    if ($data) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

    $response = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return ['status' => $status, 'hasil' => json_decode($response, true)];
}

function cek($judul, $kondisi) {
    global $lulus, $gagal;
    if ($kondisi) {
        echo "[LULUS] $judul\n";
        $lulus++;
    } else {
        echo "[GAGAL] $judul\n";
        $gagal++;
    }
}

echo "=== MEMULAI PENGUJIAN OTOMATIS API BUKU ===\n\n";

// 1. Test Login Admin
$res = panggil('POST', '/login', ['username' => 'admin', 'password' => 'admin123']);
cek("Login Admin Berhasil (200)", $res['status'] == 200 && isset($res['hasil']['token']));
$tokenAdmin = $res['hasil']['token'] ?? null;

// 2. Test Get Buku
$res = panggil('GET', '/buku', null, $tokenAdmin);
cek("Get Daftar Buku (200)", $res['status'] == 200 && count($res['hasil']['data']) >= 5);

// 3. Test Tambah Buku (Admin)
$isbnRandom = '978-602-' . rand(10, 99);
$res = panggil('POST', '/buku', [
    'isbn' => $isbnRandom,
    'judul' => 'Pemrograman Berorientasi Objek',
    'penulis' => 'Sinta Nur',
    'tahun_terbit' => 2026,
    'stok' => 15
], $tokenAdmin);
cek("Tambah Buku oleh Admin (201)", $res['status'] == 201);
$idBaru = $res['hasil']['id'] ?? null;

// 4. Test Hapus Buku (Admin)
if ($idBaru) {
    $res = panggil('DELETE', '/buku/' . $idBaru, null, $tokenAdmin);
    cek("Hapus Buku oleh Admin (200)", $res['status'] == 200);
}

echo "\nPengujian Selesai. Lulus: $lulus, Gagal: $gagal\n";