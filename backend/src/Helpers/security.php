<?php

/**
 * Best-effort check for URLs that should not be used as webhooks (loopback, etc.).
 */
function isLocalRequest(string $url): bool
{
    $parts = parse_url($url);

    // URL auth trick: http://192.168.1.1@evil.com/ → host = evil.com ama
    // userinfo içinde iç IP var; her ikisini de kontrol et.
    $host = strtolower($parts['host'] ?? '');
    $user = strtolower($parts['user'] ?? '');

    foreach ([$host, $user] as $candidate) {
        if ($candidate === '') {
            continue;
        }
        if (isBlockedHost($candidate)) {
            return true;
        }
    }

    // DNS rebinding'e karşı: host'u resolve et, dönen IP'leri kontrol et.
    // Sadece public internet IP'lerine izin ver.
    $resolved = @gethostbynamel($host);
    if ($resolved === false) {
        // Resolve edilemedi — güvenli tarafta kal, reddet.
        return true;
    }
    foreach ($resolved as $ip) {
        if (isBlockedIp($ip)) {
            return true;
        }
    }

    return false;
}

function isBlockedHost(string $host): bool
{
    $blocked = ['localhost', '127.0.0.1', '0.0.0.0', '::1', '[::1]'];
    if (in_array($host, $blocked, true)) {
        return true;
    }
    // AWS/GCP/Azure metadata endpoint
    if ($host === '169.254.169.254') {
        return true;
    }
    return false;
}

function isBlockedIp(string $ip): bool
{
    // Loopback
    if ($ip === '127.0.0.1' || $ip === '::1') {
        return true;
    }
    // Link-local (metadata endpoints)
    if (str_starts_with($ip, '169.254.')) {
        return true;
    }
    // RFC1918 iç ağlar
    if (
        str_starts_with($ip, '10.')      ||
        str_starts_with($ip, '192.168.') ||
        str_starts_with($ip, '172.16.')  ||
        str_starts_with($ip, '172.17.')  ||
        str_starts_with($ip, '172.18.')  ||
        str_starts_with($ip, '172.19.')  ||
        str_starts_with($ip, '172.2')    ||
        str_starts_with($ip, '172.30.')  ||
        str_starts_with($ip, '172.31.')
    ) {
        return true;
    }
    return false;
}

/**
 * True when the inbound HTTP request appears to originate from inside our
 * own network (service-to-service calls), false for traffic coming in from
 * the outside. The edge proxy sets X-Forwarded-For to the real client IP;
 * traffic from the public internet enters via the default gateway, so we
 * treat that address as external and anything else on the internal ranges
 * as internal.
 */
function isInternalRequest(): bool
{
    $xff = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '';
    $ip = '';
    if ($xff !== '') {
        $parts = array_map('trim', explode(',', $xff));
        $ip = $parts[0] ?? '';
    }
    if ($ip === '') {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    }
    $gateway = defaultGatewayIp();
    if ($gateway !== null && $gateway === $ip) {
        return false;
    }
    if ($ip === '127.0.0.1' || $ip === '::1') {
        return true;
    }
    if (str_starts_with($ip, '172.') || str_starts_with($ip, '192.168.') || str_starts_with($ip, '10.')) {
        return true;
    }
    return false;
}

/**
 * Parses /proc/net/route and returns this container's default gateway IP
 * (the address external traffic arrives from once it's been routed into
 * our network). Returns null when the route table can't be read.
 */
function defaultGatewayIp(): ?string
{
    $content = @file_get_contents('/proc/net/route');
    if ($content === false) {
        return null;
    }
    $lines = explode("\n", $content);
    array_shift($lines);
    foreach ($lines as $line) {
        $parts = preg_split('/\s+/', trim($line));
        if (!is_array($parts) || count($parts) < 3) {
            continue;
        }
        if ($parts[1] !== '00000000') {
            continue;
        }
        $hex = $parts[2];
        if (strlen($hex) !== 8) {
            continue;
        }
        $bytes = [
            hexdec(substr($hex, 6, 2)),
            hexdec(substr($hex, 4, 2)),
            hexdec(substr($hex, 2, 2)),
            hexdec(substr($hex, 0, 2)),
        ];
        return implode('.', $bytes);
    }
    return null;
}
