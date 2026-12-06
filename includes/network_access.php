<?php

declare(strict_types=1);

/**
 * "LAN only" access mode.
 *
 * When app_settings.lan_only_mode = '1', every page (public site included)
 * answers 403 unless the request comes from a private network address.
 * Toggled by the registrar under Admin → Settings; enforced by
 * enforce_lan_only_mode(), which config/app.php runs on every request.
 *
 * Emergency off switch (e.g. the registrar locked themselves out):
 *   - set the environment variable LAN_ONLY_FORCE_OFF=1, or
 *   - UPDATE trac_jhs_sarms.app_settings SET setting_value = '0'
 *     WHERE setting_key = 'lan_only_mode';
 */

const LAN_ONLY_SETTING = 'lan_only_mode';

/**
 * True for addresses that can only be reached from inside a local network:
 * RFC 1918 (10/8, 172.16/12, 192.168/16), loopback, link-local, and the
 * IPv6 equivalents (::1, fc00::/7 unique-local, fe80::/10 link-local).
 */
function is_private_network_ip(string $ip): bool
{
    $ip = trim($ip);

    // IPv4-mapped IPv6 ("::ffff:192.168.1.5") → plain IPv4.
    if (stripos($ip, '::ffff:') === 0 && filter_var(substr($ip, 7), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        $ip = substr($ip, 7);
    }

    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        $long = ip2long($ip);
        $ranges = [
            ['10.0.0.0', 8],
            ['172.16.0.0', 12],
            ['192.168.0.0', 16],
            ['127.0.0.0', 8],
            ['169.254.0.0', 16],
        ];
        foreach ($ranges as [$base, $bits]) {
            $mask = -1 << (32 - $bits);
            if (($long & $mask) === (ip2long($base) & $mask)) {
                return true;
            }
        }
        return false;
    }

    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
        $bin = inet_pton($ip);
        if ($bin === false) {
            return false;
        }
        if ($bin === inet_pton('::1')) {
            return true;
        }
        $b0 = ord($bin[0]);
        $b1 = ord($bin[1]);
        return ($b0 & 0xFE) === 0xFC                    // fc00::/7
            || ($b0 === 0xFE && ($b1 & 0xC0) === 0x80); // fe80::/10
    }

    return false;
}

/**
 * Every client address this request claims to have passed through: the
 * socket peer plus all forwarding headers. A client can ADD fake entries
 * but cannot remove the real one a proxy appends, so requiring all of them
 * to be private cannot be spoofed from the internet.
 *
 * @return list<string> raw values; unparsable ones are kept so they fail the check
 */
function request_client_addresses(): array
{
    $addrs = [(string) ($_SERVER['REMOTE_ADDR'] ?? '')];

    foreach (['HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'HTTP_CF_CONNECTING_IP', 'HTTP_TRUE_CLIENT_IP'] as $h) {
        if (!empty($_SERVER[$h])) {
            foreach (explode(',', (string) $_SERVER[$h]) as $part) {
                $addrs[] = $part;
            }
        }
    }

    // RFC 7239: Forwarded: for=192.0.2.60;proto=http, for="[2001:db8::1]:4711"
    if (!empty($_SERVER['HTTP_FORWARDED'])) {
        foreach (explode(',', (string) $_SERVER['HTTP_FORWARDED']) as $elem) {
            if (preg_match('/(?:^|;)\s*for=("?)([^";]*)\1/i', trim($elem), $m)) {
                $addrs[] = $m[2];
            } else {
                $addrs[] = trim($elem);
            }
        }
    }

    return array_map(static function (string $a): string {
        $a = trim($a);
        // "[v6]:port" or "[v6]" → v6; "a.b.c.d:port" → a.b.c.d
        if (preg_match('/^\[([^\]]+)\](?::\d+)?$/', $a, $m)) {
            return $m[1];
        }
        if (preg_match('/^(\d{1,3}(?:\.\d{1,3}){3}):\d+$/', $a, $m)) {
            return $m[1];
        }
        return $a;
    }, $addrs);
}

function request_is_from_lan(): bool
{
    foreach (request_client_addresses() as $addr) {
        if (!is_private_network_ip($addr)) {
            return false;
        }
    }
    return true;
}

function lan_only_force_off(): bool
{
    return in_array(strtolower((string) getenv('LAN_ONLY_FORCE_OFF')), ['1', 'true', 'yes', 'on'], true);
}

/** The stored setting (ignores the LAN_ONLY_FORCE_OFF override). */
function lan_only_setting_on(): bool
{
    try {
        $stmt = db()->prepare('SELECT setting_value FROM trac_jhs_sarms.app_settings WHERE setting_key = :key');
        $stmt->execute(['key' => LAN_ONLY_SETTING]);
        return $stmt->fetchColumn() === '1';
    } catch (PDOException) {
        // Table/row missing (older database): treat as off.
        return false;
    }
}

function lan_only_mode_active(): bool
{
    return !lan_only_force_off() && lan_only_setting_on();
}

/**
 * Called from config/app.php on every web request. Answers 403 and stops
 * when LAN-only mode is on and the request is not from the local network.
 */
function enforce_lan_only_mode(): void
{
    if (PHP_SAPI === 'cli') {
        return;
    }
    // Render's load balancer probes this from outside; it exposes nothing.
    $script = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    if ($script === 'healthcheck.php') {
        return;
    }
    if (!lan_only_mode_active() || request_is_from_lan()) {
        return;
    }

    http_response_code(403);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    echo <<<'HTML'
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>School network only — TRAC JHS SARMS</title>
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<style>
  body{font:16px/1.5 -apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif;color:#e9efe9;background:#0a1612;margin:0;padding:48px 20px;}
  .wrap{max-width:560px;margin:0 auto;background:#11221c;border:1px solid #1c3a2e;border-radius:10px;padding:28px;}
  h1{margin:0 0 8px;font-size:20px;color:#d4a72c;}
  p{margin:0 0 12px;color:#c4d4cb;}
</style>
</head>
<body>
<div class="wrap">
  <h1>Available on the school network only</h1>
  <p>This system can only be opened from a computer or phone connected to the school's local network.</p>
  <p>Connect to the school Wi-Fi or LAN and try again, or contact the registrar's office.</p>
</div>
</body>
</html>
HTML;
    exit;
}
