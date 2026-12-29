<?php

declare(strict_types=1);

require_once __DIR__ . '/koneksi.php';

function base64url_encode(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function base64url_decode(string $data): string|false
{
    $remainder = strlen($data) % 4;
    if ($remainder > 0) {
        $data .= str_repeat('=', 4 - $remainder);
    }

    return base64_decode(strtr($data, '-_', '+/'), true);
}

function jwt_secret(): string
{
    $secret = env_ambil('JWT_SECRET', '');
    if (strlen($secret) < 16) {
        throw new RuntimeException('JWT_SECRET belum diatur atau terlalu pendek di .env');
    }

    return $secret;
}

function jwt_ttl_detik(): int
{
    $ttl = (int) env_ambil('JWT_TTL', '3600');
    if ($ttl <= 0) {
        return 3600;
    }

    return min($ttl, 3600);
}

function buat_jwt(int $userId, string $username, string $role): string
{
    $now = time();
    $exp = $now + jwt_ttl_detik();

    $header = base64url_encode(json_encode([
        'typ' => 'JWT',
        'alg' => 'HS256',
    ], JSON_THROW_ON_ERROR));

    $payload = base64url_encode(json_encode([
        'sub' => $userId,
        'username' => $username,
        'role' => $role,
        'iat' => $now,
        'exp' => $exp,
    ], JSON_THROW_ON_ERROR));

    $signingInput = $header . '.' . $payload;
    $signature = hash_hmac('sha256', $signingInput, jwt_secret(), true);

    return $signingInput . '.' . base64url_encode($signature);
}

function verifikasi_jwt(string $token): array
{
    $parts = explode('.', $token);
    if (count($parts) !== 3) {
        throw new RuntimeException('Format token tidak valid');
    }

    [$headerB64, $payloadB64, $sigB64] = $parts;

    $headerJson = base64url_decode($headerB64);
    $payloadJson = base64url_decode($payloadB64);
    $sigDecoded = base64url_decode($sigB64);

    if ($headerJson === false || $payloadJson === false || $sigDecoded === false) {
        throw new RuntimeException('Token gagal didekode');
    }

    $header = json_decode($headerJson, true);
    $payload = json_decode($payloadJson, true);

    if (!is_array($header) || !is_array($payload) || ($header['alg'] ?? '') !== 'HS256') {
        throw new RuntimeException('Header JWT tidak valid');
    }

    $signingInput = $headerB64 . '.' . $payloadB64;
    $expectedSig = hash_hmac('sha256', $signingInput, jwt_secret(), true);

    if (!hash_equals($expectedSig, $sigDecoded)) {
        throw new RuntimeException('Tanda tangan JWT tidak cocok');
    }

    $exp = (int) ($payload['exp'] ?? 0);
    if ($exp <= time()) {
        throw new RuntimeException('Token sudah kedaluwarsa');
    }

    if (!isset($payload['sub'], $payload['username'], $payload['role'])) {
        throw new RuntimeException('Payload JWT tidak lengkap');
    }

    return $payload;
}

function ambil_bearer_token(): ?string
{
    $headers = [];
    if (function_exists('getallheaders')) {
        $rawHeaders = getallheaders();
        if (is_array($rawHeaders)) {
            foreach ($rawHeaders as $k => $v) {
                $headers[strtolower((string) $k)] = (string) $v;
            }
        }
    }

    $authHeader = $headers['authorization']
        ?? $_SERVER['HTTP_AUTHORIZATION']
        ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
        ?? '';

    if (preg_match('/^Bearer\s+(\S+)$/i', trim($authHeader), $matches)) {
        return $matches[1];
    }

    return null;
}
