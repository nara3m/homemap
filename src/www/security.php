<?php
// Two-factor codes (TOTP, RFC 6238), remembered devices and encrypted backups. Included by api.php.
declare(strict_types=1);
if (!isset($PRIVATE)) { http_response_code(404); exit; }

const B32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
function b32encode(string $bytes): string {
    $bits = '';
    foreach (str_split($bytes) as $c) $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
    return implode('', array_map(fn($g) => B32[bindec(str_pad($g, 5, '0'))], str_split($bits, 5)));
}
function b32decode(string $s): string {
    $bits = '';
    foreach (str_split($s) as $c) $bits .= str_pad(decbin((int)strpos(B32, $c)), 5, '0', STR_PAD_LEFT);
    return implode('', array_map(fn($g) => chr(bindec($g)), array_filter(str_split($bits, 8), fn($g) => strlen($g) === 8)));
}
function totpAt(string $secret, int $step): string {
    $h = hash_hmac('sha1', pack('J', $step), b32decode($secret), true);
    $o = ord($h[19]) & 15;
    return str_pad((string)((unpack('N', substr($h, $o, 4))[1] & 0x7fffffff) % 1000000), 6, '0', STR_PAD_LEFT);
}
// Returns the time step the code belongs to. Each step works once, so a seen code cannot be replayed.
function totpStep(string $secret, string $code, int $after): ?int {
    $now = intdiv(time(), 30);
    foreach ([$now, $now - 1, $now + 1] as $step)
        if ($step > $after && hash_equals(totpAt($secret, $step), $code)) return $step;
    return null;
}

// Checks an authenticator or recovery code for one user and uses it up.
function useSecondFactor(string $name, string $code): bool {
    global $USERS;
    $code = strtolower(preg_replace('/[\s-]/', '', $code));
    return locked(function () use ($USERS, $name, $code) {
        $users = readJson($USERS);
        $u = $users[$name];
        $ok = false;
        // After 20 wrong codes in a row only a recovery code (or an admin reset) works.
        if (preg_match('/^\d{6}$/D', $code) && ($u['totpFails'] ?? 0) < 20) {
            $step = totpStep($u['totp'], $code, $u['totpStep'] ?? 0);
            if ($step !== null) { $u['totpStep'] = $step; $ok = true; }
        } elseif (($i = array_search(hash('sha256', $code), $u['recovery'] ?? [], true)) !== false) {
            array_splice($u['recovery'], $i, 1);
            $ok = true;
        }
        $u['totpFails'] = $ok ? 0 : ($u['totpFails'] ?? 0) + 1;
        $users[$name] = $u;
        writeJson($USERS, $users);
        return $ok;
    });
}

// A browser that has signed in before carries a signed note. It is not a login: it only means that
// strangers guessing your password cannot lock this browser out.
function deviceKey(): string {
    global $PRIVATE;
    return locked(function () use ($PRIVATE) {
        $f = "$PRIVATE/secret";
        if (!is_file($f)) { file_put_contents($f, bin2hex(random_bytes(32))); chmod($f, 0600); }
        return file_get_contents($f);
    });
}
function deviceCookie(): string { global $https; return $https ? '__Host-homemap-device' : 'homemap-device'; }
function rememberDevice(string $name, array $u): void {
    global $https;
    $id = bin2hex(random_bytes(16));
    $mac = hash_hmac('sha256', "$name|$id|{$u['stamp']}", deviceKey());
    setcookie(deviceCookie(), "$id.$mac", ['expires' => time() + 180 * 86400, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Strict']);
}
function knownDevice(string $name, ?array $u): ?string {
    $parts = explode('.', is_string($_COOKIE[deviceCookie()] ?? null) ? $_COOKIE[deviceCookie()] : '');
    if (!$u || count($parts) !== 2) return null;
    return hash_equals(hash_hmac('sha256', "$name|{$parts[0]}|{$u['stamp']}", deviceKey()), $parts[1]) ? $parts[0] : null;
}

// Backups are encrypted with AES-256-GCM. The key comes from a passphrase that is not in the file.
const KDF_ROUNDS = 600000;
function backupPassphrase(): string {
    global $CFG;
    $p = (string)($CFG['backup_passphrase'] ?? '');
    if (strlen($p) < 16) fail("Set 'backup_passphrase' (16 or more characters) in config.php first.");
    return $p;
}
function sealBackup(array $backup): array {
    $salt = random_bytes(16); $iv = random_bytes(12); $tag = '';
    $key = hash_pbkdf2('sha256', backupPassphrase(), $salt, KDF_ROUNDS, 32, true);
    $data = openssl_encrypt(json_encode($backup, JSON_UNESCAPED_UNICODE), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    if ($data === false) fail('Encryption failed. No backup was made.', 500);
    return ['homemapEncrypted' => 1, 'created' => $backup['created'], 'kdf' => 'pbkdf2-sha256', 'rounds' => KDF_ROUNDS,
        'salt' => base64_encode($salt), 'iv' => base64_encode($iv), 'tag' => base64_encode($tag), 'data' => base64_encode($data)];
}
function openBackup(object $b, string $passphrase): ?object {
    // An unencrypted file could have been written by anyone, so it is never restored.
    if (($b->homemapEncrypted ?? null) !== 1) fail('This is not an encrypted Home Map backup.');
    foreach (['salt', 'iv', 'tag', 'data'] as $k) if (!is_string($b->$k ?? null)) fail('The backup file is damaged.');
    $tag = (string)base64_decode($b->tag, true);
    if (strlen($tag) !== 16) fail('The backup file is damaged.');
    $key = hash_pbkdf2('sha256', $passphrase !== '' ? $passphrase : backupPassphrase(), (string)base64_decode($b->salt, true), KDF_ROUNDS, 32, true);
    $plain = openssl_decrypt((string)base64_decode($b->data, true), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, (string)base64_decode($b->iv, true), $tag);
    if ($plain === false) fail('Wrong backup passphrase, or the file was changed.', 403);
    return json_decode($plain);
}
