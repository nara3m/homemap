<?php
// Maintenance actions for admins. Included by api.php, which sets $PRIVATE, $CFG, $store, $me, $in.
declare(strict_types=1);
if (!isset($me)) { http_response_code(404); exit; }

const ADMIN_ACTIONS = ['admin_status', 'update_check', 'update', 'rollback', 'backup', 'restore', 'signout_all', 'cleanup', 'mark_login', 'koofr_backup'];
if (!in_array($action, ADMIN_ACTIONS, true)) return;
needAdmin();

$WWW = __DIR__;
$MAINT = "$PRIVATE/maintenance.json";

function appVersion(string $dir): string { return is_file("$dir/version.txt") ? trim(file_get_contents("$dir/version.txt")) : 'unknown'; }

function saveMaintenance(array $values): void {
    global $MAINT;
    locked(fn() => writeJson($MAINT, array_merge(readJson($MAINT), $values)));
}

function makeBackup(): array {
    global $store, $USERS;
    $apts = [];
    foreach ($store->ids() as $id) if ($f = $store->get($id)) $apts[$id] = json_decode($f['content']);
    return ['homemapBackup' => 1, 'created' => gmdate('c'), 'apartments' => (object)$apts, 'users' => (object)readJson($USERS)];
}

function koofrReady(): bool {
    global $CFG;
    return !empty($CFG['koofr_email']) && !empty($CFG['koofr_app_password']);
}

// One WebDAV request to Koofr. The address is fixed here and in config.php, never taken from the browser.
function koofr(string $method, string $path, ?string $body = null): int {
    global $CFG;
    $c = curl_init(rtrim($CFG['koofr_url'] ?? 'https://app.koofr.net/dav/Koofr', '/') . '/' . $path);
    curl_setopt_array($c, [
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 40,
        CURLOPT_USERPWD => $CFG['koofr_email'] . ':' . $CFG['koofr_app_password'], CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
    ]);
    if ($body !== null) {
        curl_setopt($c, CURLOPT_POSTFIELDS, $body);
        curl_setopt($c, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    }
    $ok = curl_exec($c);
    if ($ok === false) fail('Cannot reach Koofr. No backup was made.', 502);
    $code = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    if ($code === 401 || $code === 403) fail('Koofr refused the login. Check koofr_email and koofr_app_password.', 502);
    return $code;
}

function download(string $url, int $max = 5000000): string {
    $body = '';
    $c = curl_init($url);
    $opts = [
        CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5, CURLOPT_TIMEOUT => 40,
        CURLOPT_HTTPHEADER => ['User-Agent: homemap-updater', 'Accept: application/vnd.github+json'],
        CURLOPT_WRITEFUNCTION => function ($c, $chunk) use (&$body, $max) { $body .= $chunk; return strlen($body) > $max ? 0 : strlen($chunk); },
    ];
    if (str_starts_with($url, 'https://')) $opts[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTPS;
    curl_setopt_array($c, $opts);
    $ok = curl_exec($c);
    $code = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    if ($code === 403 || $code === 429) fail('GitHub is limiting requests from this server. Try again in an hour.', 502);
    if ($code === 404) fail('No release found. Check update_repo, that the repo is public, and that a release exists.', 502);
    if ($ok === false || $code !== 200) fail('Download from GitHub failed.', 502);
    return $body;
}

function latestRelease(): array {
    global $CFG;
    $repo = (string)($CFG['update_repo'] ?? '');
    if (!preg_match('#^[A-Za-z0-9-]+/[A-Za-z0-9._-]+$#', $repo) || str_starts_with($repo, 'your-github-user/'))
        fail("Set 'update_repo' in config.php first.");
    $api = $CFG['update_api'] ?? 'https://api.github.com';        // overridden only by tests
    $prefix = $CFG['update_prefix'] ?? "https://github.com/$repo/releases/download/";
    $r = json_decode(download("$api/repos/$repo/releases/latest"), true);
    $sig = '';
    foreach ($r['assets'] ?? [] as $a)
        if ($a['name'] === 'homemap.tar.gz.sig' && str_starts_with($a['browser_download_url'], $prefix)) $sig = $a['browser_download_url'];
    foreach ($r['assets'] ?? [] as $a)
        if ($a['name'] === 'homemap.tar.gz' && str_starts_with($a['browser_download_url'], $prefix))
            return ['tag' => $r['tag_name'], 'notes' => (string)($r['body'] ?? ''), 'url' => $a['browser_download_url'], 'digest' => (string)($a['digest'] ?? ''), 'sig' => $sig];
    fail('The latest release has no homemap.tar.gz.', 502);
}

// Read only the web files from the release. Paths are checked, so nothing can be written elsewhere.
function webFiles(string $targz): array {
    $tar = @gzdecode($targz, 20000000);
    if ($tar === false) fail('The download is damaged.', 502);
    $files = [];
    for ($p = 0; $p + 512 <= strlen($tar);) {
        $head = substr($tar, $p, 512);
        if (trim($head, "\0") === '') break;
        $path = rtrim(substr($head, 0, 100), "\0");
        $size = (int)octdec(trim(substr($head, 124, 12), " \0"));
        $type = $head[156];
        if (($type === '0' || $type === "\0") && str_starts_with($path, 'homemap/www/')) {
            $rel = substr($path, strlen('homemap/www/'));
            if (!preg_match('#^([A-Za-z0-9_-]+/){0,2}([A-Za-z0-9_-][A-Za-z0-9_.-]*\.(php|html|js|css|txt|svg|png|ico|json|webmanifest)|\.htaccess)$#', $rel))
                fail("Unexpected file in the release: $rel", 502);
            $files[$rel] = substr($tar, $p + 512, $size);
        }
        $p += 512 + (int)(ceil($size / 512) * 512);
    }
    foreach (['index.html', 'app.js', 'api.php', 'admin.php', 'security.php', 'version.txt'] as $must)
        if (!isset($files[$must])) fail("The release is incomplete: $must is missing.", 502);
    foreach ($files as $rel => $code) {
        if (!str_ends_with($rel, '.php')) continue;
        try { token_get_all($code, TOKEN_PARSE); } catch (ParseError) { fail("The release has a PHP error in $rel. Nothing was changed.", 502); }
    }
    return $files;
}

function listFiles(string $dir, string $base = ''): array {
    $out = [];
    foreach (scandir("$dir/$base") as $f) {
        if ($f === '.' || $f === '..') continue;
        if (is_dir("$dir/$base$f")) $out = array_merge($out, listFiles($dir, "$base$f/"));
        else $out[] = "$base$f";
    }
    return $out;
}

function install(array $files, string $www): void {
    // api.php goes last, so it never runs ahead of the files it needs.
    uksort($files, fn($a, $b) => ($a === 'api.php') <=> ($b === 'api.php'));
    foreach ($files as $rel => $content) {
        $to = "$www/$rel";
        if (!is_dir(dirname($to))) mkdir(dirname($to), 0755, true);
        $tmp = "$to.new";
        if (file_put_contents($tmp, $content) === false || !rename($tmp, $to)) fail("Cannot write $rel.", 500);
    }
    if (function_exists('opcache_reset')) @opcache_reset();
}

function saveBackup(string $www, string $to): void {
    if (is_dir($to)) foreach (listFiles($to) as $f) unlink("$to/$f");
    else mkdir($to, 0700, true);
    foreach (listFiles($www) as $f) {
        if (!is_dir(dirname("$to/$f"))) mkdir(dirname("$to/$f"), 0700, true);
        if (!copy("$www/$f", "$to/$f")) fail('Could not back up the current version. Nothing was changed.', 500);
    }
}

function readBackup(string $dir): array {
    $files = [];
    foreach (listFiles($dir) as $f) $files[$f] = file_get_contents("$dir/$f");
    return $files;
}

if ($action === 'admin_status') {
    $size = 0;
    foreach (listFiles($PRIVATE) as $f) $size += (int)@filesize("$PRIVATE/$f");
    $checks = [
        ['PHP 8.0 or newer (' . PHP_VERSION . ')', PHP_VERSION_ID >= 80000],
        ['PHP extensions curl, mbstring, zlib', extension_loaded('curl') && extension_loaded('mbstring') && extension_loaded('zlib')],
        ['Private folder writable', is_writable($PRIVATE)],
        ['App folder writable (needed for updates)', is_writable($WWW)],
        ['Private folder is outside the web root', !str_starts_with((string)realpath($PRIVATE), realpath($WWW) . '/')],
        ['Connection is HTTPS', $https],
        ['PHP extensions openssl and sodium', extension_loaded('openssl') && extension_loaded('sodium')],
        ['Backup passphrase set', strlen((string)($CFG['backup_passphrase'] ?? '')) >= 16],
    ];
    $count = null;
    // ids() ends the request with its own message if the data store cannot be reached.
    $count = count($store->ids());
    $checks[] = ['Inventory storage reachable', true];
    out([
        'version' => appVersion($WWW),
        'previous' => is_file("$PRIVATE/backup/version.txt") ? appVersion("$PRIVATE/backup") : null,
        'checks' => $checks, 'apartments' => $count, 'users' => count(readJson($USERS)),
        'privateBytes' => $size, 'loginDaysLeft' => loginDaysLeft(), 'lastLogin' => readJson($MAINT)['lastLogin'] ?? null,
        'repo' => $CFG['update_repo'] ?? '', 'ip' => $_SERVER['REMOTE_ADDR'] ?? '',
        'storage' => ($CFG['storage'] ?? 'local') === 'local' ? 'on this server' : 'in a git repository',
        'signed' => !empty($CFG['release_public_key']), 'koofr' => koofrReady(), 'lastBackup' => readJson($MAINT)['lastBackup'] ?? null,
    ]);
}

if ($method === 'GET') {
    if ($action === 'update_check') {
        $r = latestRelease();
        out(['tag' => $r['tag'], 'notes' => $r['notes'], 'current' => appVersion($WWW)]);
    }
    fail('Unknown action.', 404);
}

if ($action === 'update') {
    confirmPassword(str($in, 'password'));
    $r = latestRelease();
    if ($r['tag'] !== str($in, 'tag')) fail('A newer release appeared. Check for updates again.', 409);
    $data = download($r['url']);
    if (!hash_equals($r['digest'], 'sha256:' . hash('sha256', $data))) fail('Checksum does not match. Nothing was changed.', 502);
    $public = (string)($CFG['release_public_key'] ?? '');
    if ($public !== '') {
        if ($r['sig'] === '') fail('This release is not signed. Nothing was changed.', 403);
        $key = (string)base64_decode($public, true);
        $signature = (string)base64_decode(trim(download($r['sig'], 1000)), true);
        if (strlen($key) !== 32 || strlen($signature) !== 64 || !sodium_crypto_sign_verify_detached($signature, $data, $key))
            fail('The signature is not valid. Nothing was changed.', 403);
    }
    $files = webFiles($data);
    // The version inside the file must be the release's own, and newer: an old signed file cannot be replayed.
    $new = trim($files['version.txt']);
    if ($new !== $r['tag'] || version_compare(ltrim($new, 'v'), ltrim(appVersion($WWW), 'v'), '<='))
        fail('The release is not newer than what is installed. Nothing was changed.', 409);
    locked(function () use ($files, $WWW, $PRIVATE) {
        saveBackup($WWW, "$PRIVATE/backup");
        install($files, $WWW);
    });
    out(['version' => appVersion($WWW)]);
}

if ($action === 'rollback') {
    confirmPassword(str($in, 'password'));
    locked(function () use ($WWW, $PRIVATE) {
        if (!is_file("$PRIVATE/backup/api.php")) fail('There is no previous version.');
        $old = readBackup("$PRIVATE/backup");
        saveBackup($WWW, "$PRIVATE/backup");   // so a rollback can itself be undone
        install($old, $WWW);
    });
    out(['version' => appVersion($WWW)]);
}

if ($action === 'backup') {
    confirmPassword(str($in, 'password'));
    out(sealBackup(makeBackup()));
}

// No password prompt: one click, and the file can only go to the account set in config.php.
if ($action === 'koofr_backup') {
    if (!koofrReady()) fail('Set koofr_email and koofr_app_password in config.php first.');
    backupPassphrase();
    $folder = (string)($CFG['koofr_folder'] ?? 'HomeInventory');
    if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $folder)) fail('koofr_folder may use letters, numbers, _ and - only.');
    try { $zone = new DateTimeZone($CFG['timezone'] ?? 'Europe/Vienna'); } catch (Exception) { $zone = new DateTimeZone('UTC'); }
    $file = (new DateTime('now', $zone))->format('Ymd_Hi') . '_HomeInventory_Backup.json';
    $code = koofr('MKCOL', $folder);                       // 405 means the folder is already there
    if (!in_array($code, [200, 201, 405], true)) fail("Koofr could not create the folder ($code).", 502);
    $code = koofr('PUT', "$folder/$file", encodeData(sealBackup(makeBackup())));
    if (!in_array($code, [200, 201, 204], true)) fail("Koofr did not accept the file ($code). No backup was made.", 502);
    saveMaintenance(['lastBackup' => gmdate('c')]);
    out(['file' => "$folder/$file"]);
}

// Restore only adds what is missing. It never overwrites an existing apartment or user.
if ($action === 'restore') {
    confirmPassword(str($in, 'password'));
    $b = json_decode(file_get_contents('php://input'))->backup ?? null;
    if (is_object($b)) $b = openBackup($b, str($in, 'passphrase'));
    if (!is_object($b) || ($b->homemapBackup ?? null) !== 1) fail('That is not a Home Map backup file.');
    $added = ['apartments' => 0, 'users' => 0, 'skipped' => 0];
    $have = $store->ids();
    foreach ((array)($b->apartments ?? []) as $id => $data) {
        $id = (string)$id;
        if (!preg_match('/^[a-z0-9]{6,32}$/', $id) || in_array($id, $have, true)) continue;
        if (!validApartment($data)) { $added['skipped']++; continue; }
        $store->put($id, encodeData($data), null, 'Restore from backup', $name);
        $added['apartments']++;
    }
    // Users only when asked for: an old backup would bring back people you have deleted since.
    if (!empty($in['withUsers'])) locked(function () use ($b, $USERS, &$added) {
        $users = readJson($USERS);
        foreach (json_decode(json_encode($b->users ?? []), true) as $n => $u) {
            $n = (string)$n;
            if (isset($users[$n]) || !preg_match('/^[a-z0-9_.-]{2,32}$/', $n) || !is_string($u['hash'] ?? null)) continue;
            $users[$n] = array_intersect_key($u, array_flip(['totp', 'totpStep', 'recovery']))
                + ['hash' => $u['hash'], 'admin' => ($u['admin'] ?? false) === true, 'access' => (array)($u['access'] ?? []), 'stamp' => bin2hex(random_bytes(8))];
            $added['users']++;
        }
        writeJson($USERS, $users);
    });
    out($added);
}

if ($action === 'signout_all') {
    locked(function () use ($USERS, $name) {
        $users = readJson($USERS);
        foreach ($users as &$u) $u['stamp'] = bin2hex(random_bytes(8));
        unset($u);
        writeJson($USERS, $users);
        $_SESSION['stamp'] = $users[$name]['stamp'];
    });
    out(['ok' => true]);
}

if ($action === 'cleanup') {
    confirmPassword(str($in, 'password'));
    // Clears sign-in lockouts only. Password-confirmation counters stay, or a stolen session could reset them.
    locked(fn() => writeJson("$PRIVATE/failed.json", array_filter(readJson("$PRIVATE/failed.json"), fn($k) => str_starts_with((string)$k, 'confirm|'), ARRAY_FILTER_USE_KEY)));
    $n = 0;
    foreach (glob("$PRIVATE/sessions/sess_*") ?: [] as $f) if (filemtime($f) < time() - 43200 && @unlink($f)) $n++;
    out(['removed' => $n]);
}

if ($action === 'mark_login') {
    $days = (int)($in['interval'] ?? 120);
    if (!in_array($days, [120, 180, 365], true)) fail('Bad interval.');
    saveMaintenance(['lastLogin' => gmdate('c'), 'interval' => $days]);
    out(['loginDaysLeft' => $days]);
}
fail('Unknown action.', 404);
