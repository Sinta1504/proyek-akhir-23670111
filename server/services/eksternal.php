<?php

declare(strict_types=1);

require_once __DIR__ . '/../koneksi.php';

function catat_log_eksternal(
    PDO $pdo,
    string $layanan,
    string $path,
    int $statusCode,
    int $durasiMs,
    string $catatan,
    ?string $username = null
): void {
    try {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        $stmt = $pdo->prepare(
            'INSERT INTO log_api (waktu, username, method, path, status_code, ip_address, durasi_ms, catatan)
             VALUES (NOW(), :username, :method, :path, :status_code, :ip_address, :durasi_ms, :catatan)'
        );
        $stmt->execute([
            ':username' => $username,
            ':method' => 'EXTERNAL_GET',
            ':path' => substr($layanan . ':' . $path, 0, 255),
            ':status_code' => $statusCode,
            ':ip_address' => substr((string) $ip, 0, 45),
            ':durasi_ms' => max(0, $durasiMs),
            ':catatan' => substr($catatan, 0, 255),
        ]);
    } catch (Throwable) {
        // Jangan gagalkan respons utama jika pencatatan log eksternal bermasalah.
    }
}

function ambil_json_eksternal_bercache(
    PDO $pdo,
    string $cacheKey,
    string $layanan,
    string $url,
    int $ttlDetik,
    array $fallbackData,
    ?string $username = null
): array {
    $stmt = $pdo->prepare(
        'SELECT payload, expires_at FROM cache_eksternal WHERE cache_key = :cache_key LIMIT 1'
    );
    $stmt->execute([':cache_key' => $cacheKey]);
    $cached = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($cached && strtotime((string) $cached['expires_at']) > time()) {
        $decodedCache = json_decode((string) $cached['payload'], true);
        if (is_array($decodedCache)) {
            catat_log_eksternal($pdo, $layanan, $cacheKey, 200, 0, 'cache_hit', $username);
            return [
                'sumber_data' => 'cache',
                'layanan' => $layanan,
                'durasi_ms' => 0,
                'data' => $decodedCache,
            ];
        }
    }

    $mulai = microtime(true);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 4,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_USERAGENT => 'TWS-Buku-23670111/1.0',
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
    ]);
    $raw = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);
    $durasiMs = (int) round((microtime(true) - $mulai) * 1000);

    if ($raw === false || $httpCode < 200 || $httpCode >= 300) {
        $alasan = $curlErr !== '' ? $curlErr : 'HTTP ' . $httpCode;
        catat_log_eksternal(
            $pdo,
            $layanan,
            $cacheKey,
            $httpCode > 0 ? $httpCode : 503,
            $durasiMs,
            'gagal: ' . $alasan,
            $username
        );

        if ($cached) {
            $stale = json_decode((string) $cached['payload'], true);
            if (is_array($stale)) {
                return [
                    'sumber_data' => 'stale_cache_fallback',
                    'layanan' => $layanan,
                    'durasi_ms' => $durasiMs,
                    'catatan_fallback' => $alasan,
                    'data' => $stale,
                ];
            }
        }

        return [
            'sumber_data' => 'fallback',
            'layanan' => $layanan,
            'durasi_ms' => $durasiMs,
            'catatan_fallback' => $alasan,
            'data' => $fallbackData,
        ];
    }

    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        catat_log_eksternal($pdo, $layanan, $cacheKey, 502, $durasiMs, 'json_tidak_valid', $username);
        return [
            'sumber_data' => 'fallback',
            'layanan' => $layanan,
            'durasi_ms' => $durasiMs,
            'catatan_fallback' => 'Respons JSON tidak valid',
            'data' => $fallbackData,
        ];
    }

    $exp = date('Y-m-d H:i:s', time() + max(60, $ttlDetik));
    $save = $pdo->prepare(
        'INSERT INTO cache_eksternal (cache_key, payload, expires_at)
         VALUES (:cache_key, :payload, :expires_at)
         ON DUPLICATE KEY UPDATE payload = VALUES(payload), expires_at = VALUES(expires_at)'
    );
    $save->execute([
        ':cache_key' => $cacheKey,
        ':payload' => json_encode($decoded, JSON_UNESCAPED_UNICODE),
        ':expires_at' => $exp,
    ]);

    catat_log_eksternal($pdo, $layanan, $cacheKey, $httpCode, $durasiMs, 'live_ok', $username);

    return [
        'sumber_data' => 'live',
        'layanan' => $layanan,
        'durasi_ms' => $durasiMs,
        'data' => $decoded,
    ];
}

function cari_referensi_open_library(PDO $pdo, string $query, int $limit = 5, ?string $username = null): array
{
    $bersih = trim($query);
    $limit = max(1, min(10, $limit));
    $cacheKey = 'openlibrary:' . md5(strtolower($bersih) . ':' . $limit);
    $url = 'https://openlibrary.org/search.json?q=' . rawurlencode($bersih) . '&limit=' . $limit;

    $fallback = [
        'query' => $bersih,
        'jumlah_hasil' => 0,
        'items' => [],
        'sumber_resmi' => 'https://openlibrary.org',
    ];

    $hasil = ambil_json_eksternal_bercache(
        $pdo,
        $cacheKey,
        'open_library',
        $url,
        3600,
        $fallback,
        $username
    );

    $docs = $hasil['data']['docs'] ?? [];
    if (!is_array($docs) && isset($hasil['data']['items']) && is_array($hasil['data']['items'])) {
        $hasil['sumber_resmi'] = 'https://openlibrary.org';
        return $hasil;
    }

    $items = [];
    if (is_array($docs)) {
        foreach (array_slice($docs, 0, $limit) as $doc) {
            $coverId = $doc['cover_i'] ?? null;
            $authors = is_array($doc['author_name'] ?? null) ? $doc['author_name'] : [];
            $items[] = [
                'judul' => $doc['title'] ?? '-',
                'penulis' => $authors ? implode(', ', array_slice($authors, 0, 3)) : '-',
                'tahun_terbit' => $doc['first_publish_year'] ?? null,
                'cover_url' => $coverId ? 'https://covers.openlibrary.org/b/id/' . $coverId . '-M.jpg' : null,
            ];
        }
    }

    return [
        'sumber_data' => $hasil['sumber_data'],
        'layanan' => 'open_library',
        'sumber_resmi' => 'https://openlibrary.org',
        'durasi_ms' => $hasil['durasi_ms'] ?? 0,
        'catatan_fallback' => $hasil['catatan_fallback'] ?? null,
        'query' => $bersih,
        'jumlah_hasil' => count($items),
        'items' => $items,
    ];
}

function ambil_libur_nasional_nager(PDO $pdo, int $tahun = 2027, string $negara = 'ID', ?string $username = null): array
{
    $tahun = max(2024, min(2035, $tahun));
    $negara = strtoupper(preg_replace('/[^A-Za-z]/', '', $negara) ?: 'ID');
    $cacheKey = 'nager:' . $negara . ':' . $tahun;
    $url = 'https://date.nager.at/api/v3/PublicHolidays/' . $tahun . '/' . $negara;

    $fallback = [
        'tahun' => $tahun,
        'negara' => $negara,
        'sumber_resmi' => 'https://date.nager.at',
        'items' => [
            ['tanggal' => $tahun . '-01-01', 'nama_lokal' => 'Tahun Baru Masehi', 'nama_en' => "New Year's Day"],
            ['tanggal' => $tahun . '-08-17', 'nama_lokal' => 'Hari Kemerdekaan RI', 'nama_en' => 'Independence Day'],
        ],
    ];

    $hasil = ambil_json_eksternal_bercache(
        $pdo,
        $cacheKey,
        'nager_date',
        $url,
        86400,
        $fallback,
        $username
    );

    if (isset($hasil['data']['items']) && is_array($hasil['data']['items'])) {
        $hasil['tahun'] = $tahun;
        $hasil['negara'] = $negara;
        $hasil['sumber_resmi'] = 'https://date.nager.at';
        return $hasil;
    }

    $items = [];
    if (is_array($hasil['data'])) {
        foreach ($hasil['data'] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $items[] = [
                'tanggal' => $row['date'] ?? '',
                'nama_lokal' => $row['localName'] ?? ($row['name'] ?? ''),
                'nama_en' => $row['name'] ?? '',
            ];
        }
    }

    return [
        'sumber_data' => $hasil['sumber_data'],
        'layanan' => 'nager_date',
        'sumber_resmi' => 'https://date.nager.at',
        'durasi_ms' => $hasil['durasi_ms'] ?? 0,
        'catatan_fallback' => $hasil['catatan_fallback'] ?? null,
        'tahun' => $tahun,
        'negara' => $negara,
        'jumlah_hari_libur' => count($items),
        'items' => $items,
    ];
}
