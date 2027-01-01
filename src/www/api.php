<?php
// Home Map API: login, roles, and storage of one JSON file per apartment.
declare(strict_types=1);
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$PRIVATE = getenv('HOMEMAP_PRIVATE') ?: dirname(__DIR__) . '/private';

function out($data, int $code = 200): void {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}
function fail(string $msg, int $code = 400): void { out(['error' => $msg], $code); }

if (!is_file("$PRIVATE/config.php")) fail('Server is not configured: private/config.php is missing.', 500);
$CFG = require "$PRIVATE/config.php";

// ---------- small private files (users, failed logins) ----------
function readJson(string $file): array {
    if (!is_file($file)) return [];
    $d = json_decode((string)file_get_contents($file), true);
    if (!is_array($d)) fail('A private data file is damaged: ' . basename($file), 500);
    return $d;
}
function writeJson(string $file, array $data): void {
    $tmp = $file . '.' . bin2hex(random_bytes(4));
    if (file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT), LOCK_EX) === false || !rename($tmp, $file))
        fail('Cannot write to the private folder.', 500);
}
$USERS = "$PRIVATE/users.json";
function locked(callable $fn) {
    global $PRIVATE;
    $h = fopen("$PRIVATE/lock", 'c');
    flock($h, LOCK_EX);
    try { return $fn(); } finally { flock($h, LOCK_UN); fclose($h); }
}

// ---------- storage ----------
function encodeData($data): string {
    return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
}

class Conflict extends Exception {}

class LocalStore {
    const KEEP = 50;
    const KEEP_DAYS = 90;
    function __construct(private string $dir) {
        if (!is_dir("$dir/history") && !mkdir("$dir/history", 0700, true)) fail('Cannot create data folder.', 500);
    }
    private function file(string $id): string { return "{$this->dir}/$id.json"; }
    function ids(): array { return array_map(fn($f) => basename($f, '.json'), glob("{$this->dir}/*.json") ?: []); }
    function get(string $id, ?string $ref = null): ?array {
        $f = $ref === null ? $this->file($id) : "{$this->dir}/history/$id/$ref.json";
        if (!is_file($f)) return null;
        $raw = file_get_contents($f);
        if ($ref !== null) { $raw = json_decode($raw)->content; }
        return ['content' => $raw, 'sha' => sha1($raw)];
    }
    private function record(string $id, string $content, string $msg, string $user): void {
        $d = "{$this->dir}/history/$id";
        if (!is_dir($d)) mkdir($d, 0700, true);
        $ref = sprintf('%014d%s', (int)(microtime(true) * 1000), bin2hex(random_bytes(3)));
        $this->write("$d/$ref.json", json_encode(['author' => $user, 'date' => gmdate('c'), 'message' => $msg, 'content' => $content]));
        $this->prune($d);
    }
    // Keep the newest versions, plus the first and last version of each day. The daily ones mean that
    // someone who saves junk many times cannot push the good data out of the history.
    private function prune(string $d): void {
        $files = glob("$d/*.json") ?: [];
        rsort($files);
        $day = fn($f) => gmdate('Ymd', intdiv((int)substr(basename($f), 0, 14), 1000));
        $days = [];
        foreach ($files as $i => $f) {                       // newest first
            $today = $day($f);
            $lastOfDay = !isset($days[$today]);
            $days[$today] = true;
            $firstOfDay = !isset($files[$i + 1]) || $day($files[$i + 1]) !== $today;
            if ($i < self::KEEP || (($lastOfDay || $firstOfDay) && count($days) <= self::KEEP_DAYS)) continue;
            unlink($f);
        }
    }
    // Write to a temporary file first, so a reader never sees half a file.
    private function write(string $file, string $content): void {
        $tmp = "$file.tmp";
        if (file_put_contents($tmp, $content) !== strlen($content) || !rename($tmp, $file)) fail('Could not save. Is the disk full?', 500);
    }
    function put(string $id, string $content, ?string $sha, string $msg, string $user): string {
        return locked(function () use ($id, $content, $sha, $msg, $user) {
            $cur = $this->get($id);
            if (($cur['sha'] ?? null) !== $sha) throw new Conflict();
            $this->write($this->file($id), $content);
            $this->record($id, $content, $msg, $user);
            return sha1($content);
        });
    }
    function delete(string $id, string $msg, string $user): void {
        if (is_file($this->file($id))) unlink($this->file($id));
    }
    function history(string $id): array {
        $files = glob("{$this->dir}/history/$id/*.json") ?: [];
        rsort($files);
        return array_map(function ($f) {
            $d = json_decode(file_get_contents($f), true);
            return ['ref' => basename($f, '.json'), 'author' => $d['author'], 'date' => $d['date'], 'message' => $d['message']];
        }, $files);
    }
}

class ForgejoStore {
    function __construct(private array $cfg) {}
    private function call(string $method, string $path, ?array $body = null): array {
        $url = rtrim($this->cfg['forgejo_url'], '/') . '/api/v1/repos/' . $this->cfg['repo'] . $path;
        $c = curl_init($url);
        curl_setopt_array($c, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_HTTPHEADER => ['Authorization: token ' . $this->cfg['token'], 'Content-Type: application/json', 'Accept: application/json'],
        ]);
        if ($body !== null) curl_setopt($c, CURLOPT_POSTFIELDS, json_encode($body));
        $res = curl_exec($c);
        $code = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        if ($res === false) fail('Cannot reach the git server.', 502);
        if ($code === 401 || $code === 403) fail('The git server refused the access token. Check config.php.', 502);
        return [$code, json_decode((string)$res, true)];
    }
    private function path(string $id): string { return "/contents/apartments/$id.json"; }
    private function ref(?string $ref = null): string { return '?ref=' . rawurlencode($ref ?? $this->cfg['branch']); }
    function ids(): array {
        [$code, $list] = $this->call('GET', '/contents/apartments' . $this->ref());
        if ($code === 404) {
            // Tell an empty list apart from a wrong repository or branch name.
            [$root] = $this->call('GET', '/branches/' . rawurlencode($this->cfg['branch']));
            if ($root !== 200) fail('Repository or branch not found. Check config.php, and that the repo has a README.', 502);
            return [];
        }
        if ($code !== 200) fail("Git server error ($code).", 502);
        $ids = [];
        foreach ($list as $f) if (preg_match('/^([a-z0-9]{6,32})\.json$/', $f['name'], $m)) $ids[] = $m[1];
        return $ids;
    }
    function get(string $id, ?string $ref = null): ?array {
        [$code, $f] = $this->call('GET', $this->path($id) . $this->ref($ref));
        if ($code === 404) return null;
        if ($code !== 200) fail("Git server error ($code).", 502);
        return ['content' => base64_decode($f['content']), 'sha' => $f['sha']];
    }
    private function meta(string $msg, string $user): array {
        return ['branch' => $this->cfg['branch'], 'message' => $msg, 'author' => ['name' => $user, 'email' => "$user@homemap.invalid"]];
    }
    function put(string $id, string $content, ?string $sha, string $msg, string $user): string {
        $body = $this->meta($msg, $user) + ['content' => base64_encode($content)];
        if ($sha !== null) $body['sha'] = $sha;
        [$code, $res] = $this->call($sha === null ? 'POST' : 'PUT', $this->path($id), $body);
        if ($code === 200 || $code === 201) return $res['content']['sha'];
        $cur = $this->get($id);
        if (($cur['sha'] ?? null) !== $sha) throw new Conflict();
        fail("The git server did not save the change ($code).", 502);
    }
    function delete(string $id, string $msg, string $user): void {
        $cur = $this->get($id);
        if (!$cur) return;
        [$code] = $this->call('DELETE', $this->path($id), $this->meta($msg, $user) + ['sha' => $cur['sha']]);
        if ($code !== 200 && $code !== 204) fail("Could not delete ($code).", 502);
    }
    function history(string $id): array {
        [$code, $list] = $this->call('GET', '/commits?limit=50&stat=false&verification=false&files=false&sha=' . rawurlencode($this->cfg['branch']) . '&path=' . rawurlencode("apartments/$id.json"));
        if ($code !== 200) fail("Git server error ($code).", 502);
        return array_map(fn($c) => [
            'ref' => $c['sha'], 'author' => $c['commit']['author']['name'],
            'date' => $c['commit']['author']['date'], 'message' => trim($c['commit']['message']),
        ], $list);
    }
}

require __DIR__ . '/security.php';

$store = ($CFG['storage'] ?? 'local') === 'local' ? new LocalStore("$PRIVATE/data") : new ForgejoStore($CFG);

// Only the expected shape is stored, so an edit user cannot save data that breaks the app for others.
function validApartment($d): bool {
    $text = fn($v, int $max = 100) => is_string($v) && mb_strlen($v) <= $max;
    $num = fn($v) => (is_int($v) || is_float($v)) && $v >= -100 && $v <= 200;
    $obj = function ($o, array $keys): bool {
        if (!is_object($o)) return false;
        $have = array_keys(get_object_vars($o));
        return !array_diff($have, $keys) && !array_diff($keys, $have);
    };
    $list = fn($a, int $max, callable $ok) => is_array($a) && count($a) <= $max && count(array_filter($a, $ok)) === count($a);
    $id = fn($v) => is_string($v) && preg_match('/^[a-z0-9]{6,32}$/D', $v);
    $item = fn($i) => $obj($i, ['id', 'name', 'qty', 'note']) && $id($i->id) && $text($i->name) && is_int($i->qty) && $i->qty >= 1 && $i->qty <= 1000000 && $text($i->note, 500);
    $box = fn($b) => $obj($b, ['id', 'name', 'items']) && $id($b->id) && $text($b->name) && $list($b->items, 2000, $item);
    $section = fn($s) => $obj($s, ['id', 'name', 'items', 'boxes']) && $id($s->id) && $text($s->name) && $list($s->items, 2000, $item) && $list($s->boxes, 200, $box);
    $level = fn($l) => $obj($l, ['id', 'name', 'sections']) && $id($l->id) && $text($l->name) && $list($l->sections, 30, $section);
    $rect = fn($r) => $id($r->id) && $text($r->name) && $num($r->x) && $num($r->y) && $num($r->w) && $num($r->h) && $r->w > 0 && $r->h > 0;
    $room = fn($r) => $obj($r, ['id', 'name', 'x', 'y', 'w', 'h']) && $rect($r);
    $shelf = fn($s) => $obj($s, ['id', 'name', 'x', 'y', 'w', 'h', 'levels']) && $rect($s) && $list($s->levels, 40, $level);
    if (!is_object($d)) return false;
    if (property_exists($d, 'compass') && !is_bool($d->compass)) return false;
    $core = clone $d; unset($core->compass);
    return $obj($core, ['name', 'width', 'depth', 'rooms', 'shelves']) && $text($d->name) && $num($d->width) && $num($d->depth)
        && $d->width >= 1 && $d->depth >= 1 && $list($d->rooms, 100, $room) && $list($d->shelves, 300, $shelf);
}

// ---------- session and request ----------
$method = $_SERVER['REQUEST_METHOD'];
// Only GET and POST exist. Anything else (HEAD, PUT, ...) would slip past the checks below.
if ($method !== 'GET' && $method !== 'POST') fail('Method not allowed.', 405);
$action = is_string($_GET['a'] ?? null) ? $_GET['a'] : '';

if (!is_dir("$PRIVATE/sessions")) mkdir("$PRIVATE/sessions", 0700, true);
ini_set('session.save_path', "$PRIVATE/sessions");
ini_set('session.gc_maxlifetime', '43200');
ini_set('session.gc_probability', '1');
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
// The __Host- prefix stops any other address from planting this cookie.
$cookie = $https ? '__Host-homemap' : 'homemap';
session_name($cookie);
session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Strict']);
// A session file exists only for someone who is signed in, so visitors cannot fill the disk with them.
if (isset($_COOKIE[$cookie])) {
    session_start();
    // Sign out after 12 hours without use, and after 7 days in any case.
    if (isset($_SESSION['user']) && (time() - ($_SESSION['seen'] ?? 0) > 43200 || time() - ($_SESSION['since'] ?? 0) > 604800)) $_SESSION = [];
    if (isset($_SESSION['user'])) $_SESSION['seen'] = time();
    else session_destroy();
}

$in = [];
if ($method === 'POST') {
    if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'homemap') fail('Bad request.', 403);
    // Only an admin's restore may send a large body.
    $admin = !empty(readJson($USERS)[$_SESSION['user'] ?? '']['admin']);
    $limit = $action === 'restore' && $admin ? 12000000 : 1000000;
    $raw = file_get_contents('php://input', false, null, 0, $limit + 1);
    if (strlen($raw) > $limit) fail('Too large to save (' . ($limit / 1000000) . ' MB limit).', 413);
    $in = json_decode($raw, true);
    if (!is_array($in)) fail('Bad request.');
}
function str(array $in, string $k): string { return is_string($in[$k] ?? null) ? $in[$k] : ''; }

function currentUser(): ?array {
    global $USERS;
    $name = $_SESSION['user'] ?? null;
    if ($name === null) return null;
    $u = readJson($USERS)[$name] ?? null;
    // Re-read on every request, so removed users and changed passwords take effect at once.
    if (!$u || ($_SESSION['stamp'] ?? '') !== $u['stamp']) return null;
    global $CFG;
    $has = !empty($u['totp']);
    return ['username' => $name, 'admin' => $u['admin'], 'access' => (object)$u['access'], 'twoFactor' => $has,
        'recoveryLeft' => count($u['recovery'] ?? []), 'mustEnroll' => !$has && $u['admin'] && ($CFG['require_2fa_for_admins'] ?? true)];
}
function signIn(string $name, array $u): void {
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    session_regenerate_id(true);
    $_SESSION['user'] = $name;
    $_SESSION['stamp'] = $u['stamp'];
    $_SESSION['since'] = $_SESSION['seen'] = time();
}

// Counts an attempt and refuses once any of the keys has had too many in 15 minutes.
// Counting happens before the password check, so parallel guesses are counted too.
function throttle(array $limits): void {
    global $PRIVATE;
    locked(function () use ($PRIVATE, $limits) {
        $f = array_filter(readJson("$PRIVATE/failed.json"), fn($e) => $e['t'] > time() - 900);
        foreach ($limits as $key => $max) if (($f[$key]['n'] ?? 0) >= $max) fail('Too many attempts. Wait 15 minutes.', 429);
        foreach ($limits as $key => $max) $f[$key] = ['n' => ($f[$key]['n'] ?? 0) + 1, 't' => time()];
        writeJson("$PRIVATE/failed.json", $f);
    });
}
// $forget: counters to clear. $refund: counters that only lose this one attempt.
function passed(array $forget, array $refund = []): void {
    global $PRIVATE;
    locked(function () use ($PRIVATE, $forget, $refund) {
        $f = readJson("$PRIVATE/failed.json");
        foreach ($forget as $key) unset($f[$key]);
        foreach ($refund as $key) if (isset($f[$key])) $f[$key]['n']--;
        writeJson("$PRIVATE/failed.json", $f);
    });
}
// Sensitive actions ask a signed-in person for their password again.
function confirmPassword(string $given): void {
    global $USERS, $name;
    throttle(["confirm|$name" => 5]);
    if (!password_verify($given, readJson($USERS)[$name]['hash'])) fail('Wrong password.', 403);
    passed(["confirm|$name"]);
}
function checkName(string $n): string {
    if (!preg_match('/^[a-z0-9_.-]{2,32}$/D', $n)) fail('Usernames: 2 to 32 characters, a-z 0-9 . _ -');
    return $n;
}
function hashPassword(string $p): string {
    if (strlen($p) < 10 || strlen($p) > 72) fail('Passwords need 10 to 72 characters.');
    return password_hash($p, PASSWORD_DEFAULT);
}

function loginDaysLeft(): ?int {
    global $PRIVATE;
    $m = readJson("$PRIVATE/maintenance.json");
    if (!isset($m['lastLogin'])) return null;
    return (int)($m['interval'] ?? 120) - intdiv(time() - strtotime($m['lastLogin']), 86400);
}

// ---------- public actions ----------
if ($action === 'status') {
    $u = currentUser();
    out(['setupNeeded' => !readJson($USERS), 'user' => $u, 'loginDaysLeft' => $u && $u['admin'] ? loginDaysLeft() : null]);
}

if ($action === 'setup' && $method === 'POST') {
    $key = (string)($CFG['setup_key'] ?? '');
    if (strlen($key) < 12 || str_starts_with($key, 'CHANGE-ME')) fail('Set your own setup_key (12+ characters) in config.php first.', 500);
    if (!hash_equals($key, str($in, 'setupKey'))) { sleep(2); fail('Wrong setup key.', 403); }
    locked(function () use ($in, $USERS) {
        if (readJson($USERS)) fail('Setup is already done.', 403);
        $name = checkName(str($in, 'username'));
        $u = ['hash' => hashPassword(str($in, 'password')), 'admin' => true, 'access' => [], 'stamp' => bin2hex(random_bytes(8))];
        writeJson($USERS, [$name => $u]);
        signIn($name, $u);
    });
    out(['ok' => true]);
}

if ($action === 'login' && $method === 'POST') {
    $name = strtolower(trim(str($in, 'username')));
    if (strlen($name) > 32) fail('Wrong username or password.', 401);
    // Three limits: this address on this name, this address overall, and this name from anywhere.
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    $pair = hash('sha256', "$ip|$name"); $byIp = hash('sha256', "ip|$ip"); $byName = hash('sha256', "name|$name");
    $u = readJson($USERS)[$name] ?? null;
    // A remembered browser has its own limit, so strangers cannot lock it out.
    $device = knownDevice($name, $u);
    $limits = $device ? [hash('sha256', "device|$device") => 5] : [$pair => 5, $byIp => 30, $byName => 30];
    throttle($limits);
    // For an unknown name, hash anyway, so the answer takes as long as for a real one.
    if (!$u) { password_hash('unknown user', PASSWORD_DEFAULT); fail('Wrong username or password.', 401); }
    if (!password_verify(str($in, 'password'), $u['hash'])) fail('Wrong username or password.', 401);
    if (!empty($u['totp'])) {
        $code = str($in, 'code');
        if ($code === '') { passed([], array_keys($limits)); out(['needCode' => true]); }
        if (!useSecondFactor($name, $code)) fail('Wrong code.', 401);
    }
    if ($device) passed(array_keys($limits)); else passed([$pair], [$byIp, $byName]);
    rememberDevice($name, $u);
    signIn($name, $u);
    out(['ok' => true]);
}

// ---------- signed-in actions ----------
$me = currentUser();
if (!$me) fail('Please sign in.', 401);
$name = $me['username'];
if ($me['mustEnroll'] && !($method === 'POST' && in_array($action, ['logout', 'password', 'totp_start', 'totp_enable'], true)))
    fail('Set up two-factor sign-in first.', 403);

function role(string $id): ?string {
    global $me;
    if ($me['admin']) return 'admin';
    $r = ((array)$me['access'])[$id] ?? null;
    return in_array($r, ['view', 'edit'], true) ? $r : null;
}
function need(string $id, string $level): string {
    if (!preg_match('/^[a-z0-9]{6,32}$/', $id)) fail('Unknown apartment.', 404);
    $rank = ['view' => 1, 'edit' => 2, 'admin' => 3];
    $r = role($id);
    if (!$r) fail('Unknown apartment.', 404);
    if ($rank[$r] < $rank[$level]) fail('Your role does not allow this.', 403);
    return $r;
}
function needAdmin(): void { global $me; if (!$me['admin']) fail('Admins only.', 403); }
function cleanMessage(string $m): string {
    $m = trim(preg_replace('/[\x00-\x1f\x7f]+/', ' ', $m));
    return mb_substr($m !== '' ? $m : 'Update', 0, 200);
}

require __DIR__ . '/admin.php';

if ($method === 'GET') {
    $id = (string)($_GET['id'] ?? '');
    if ($action === 'load') {
        $all = [];
        foreach ($store->ids() as $aid) {
            if (!role($aid) || !($f = $store->get($aid))) continue;
            $all[] = ['id' => $aid, 'role' => role($aid), 'sha' => $f['sha'], 'data' => json_decode($f['content'])];
        }
        out($all);
    }
    if ($action === 'history') { need($id, 'view'); out($store->history($id)); }
    if ($action === 'version') {
        need($id, 'view');
        $ref = (string)($_GET['ref'] ?? '');
        if (!preg_match('/^[a-f0-9]{14,64}$/', $ref)) fail('Unknown version.', 404);
        $f = $store->get($id, $ref);
        out(['data' => $f ? json_decode($f['content']) : null]);
    }
    if ($action === 'users') {
        needAdmin();
        $list = [];
        foreach (readJson($USERS) as $n => $u) $list[] = ['username' => (string)$n, 'admin' => $u['admin'], 'access' => (object)$u['access'], 'twoFactor' => !empty($u['totp'])];
        out($list);
    }
    fail('Unknown action.', 404);
}

if ($action === 'logout') { $_SESSION = []; session_destroy(); out(['ok' => true]); }

if ($action === 'totp_start') {
    confirmPassword(str($in, 'password'));
    // Moving to a new phone needs the old one, or a recovery code. The old key works until the new one is confirmed.
    if ($me['twoFactor']) {
        throttle(["replace|$name" => 10]);
        if (!useSecondFactor($name, str($in, 'code'))) fail('Wrong code.', 403);
        passed(["replace|$name"]);
    }
    $secret = b32encode(random_bytes(20));
    $_SESSION['pendingTotp'] = $secret;
    out(['secret' => $secret, 'uri' => 'otpauth://totp/' . rawurlencode("HomeMap:$name") . "?secret=$secret&issuer=HomeMap"]);
}
if ($action === 'totp_enable') {
    $secret = (string)($_SESSION['pendingTotp'] ?? '');
    throttle(["enroll|$name" => 10]);
    $step = $secret === '' ? null : totpStep($secret, str($in, 'code'), 0);
    if ($step === null) fail('That code does not match. Check the key and the clock on your phone.');
    $codes = array_map(fn() => bin2hex(random_bytes(8)), range(1, 8));
    $saved = locked(function () use ($USERS, $name, $secret, $step, $codes) {
        $users = readJson($USERS);
        $users[$name] = array_merge($users[$name], ['totp' => $secret, 'totpStep' => $step, 'totpFails' => 0,
            'recovery' => array_map(fn($c) => hash('sha256', $c), $codes), 'stamp' => bin2hex(random_bytes(8))]);
        writeJson($USERS, $users);
        return $users[$name];
    });
    // Outside the lock: rememberDevice takes the same lock, and a second one would wait forever.
    signIn($name, $saved);
    rememberDevice($name, $saved);
    unset($_SESSION['pendingTotp']);
    passed(["enroll|$name"]);
    out(['recovery' => $codes]);
}

if ($action === 'password') {
    confirmPassword(str($in, 'old'));
    locked(function () use ($in, $USERS, $name) {
        $users = readJson($USERS);
        $users[$name]['hash'] = hashPassword(str($in, 'password'));
        $users[$name]['stamp'] = bin2hex(random_bytes(8));
        writeJson($USERS, $users);
        signIn($name, $users[$name]);
    });
    out(['ok' => true]);
}

if ($action === 'user_save') {
    needAdmin();
    confirmPassword(str($in, 'adminPassword'));
    locked(function () use ($in, $USERS, $name) {
        $users = readJson($USERS);
        $n = checkName(strtolower(trim(str($in, 'username'))));
        $old = $users[$n] ?? null;
        if (!empty($in['isNew']) && $old) fail('That username already exists.');
        $admin = !empty($in['admin']);
        if ($n === $name && !$admin) fail('You cannot remove your own admin role.');
        $access = [];
        foreach ((array)($in['access'] ?? []) as $aid => $r)
            if (preg_match('/^[a-z0-9]{6,32}$/', (string)$aid) && in_array($r, ['view', 'edit'], true)) $access[$aid] = $r;
        $pw = str($in, 'password');
        // Your own password is changed on the account page, which asks for the old one.
        if ($n === $name && $pw !== '') fail('Change your own password on your account page.');
        if (!$old && $pw === '') fail('A new user needs a password.');
        $keep = $old && empty($in['reset2fa']) ? array_intersect_key($old, array_flip(['totp', 'totpStep', 'totpFails', 'recovery'])) : [];
        $users[$n] = $keep + [
            'hash' => $pw !== '' ? hashPassword($pw) : $old['hash'],
            'admin' => $admin, 'access' => $access,
            'stamp' => ($pw !== '' || !$old || !empty($in['reset2fa'])) ? bin2hex(random_bytes(8)) : $old['stamp'],
        ];
        writeJson($USERS, $users);
        if ($n === $name) $_SESSION['stamp'] = $users[$n]['stamp'];
    });
    out(['ok' => true]);
}

if ($action === 'user_delete') {
    needAdmin();
    confirmPassword(str($in, 'adminPassword'));
    locked(function () use ($in, $USERS, $name) {
        $users = readJson($USERS);
        $n = str($in, 'username');
        if ($n === $name) fail('You cannot delete yourself.');
        unset($users[$n]);
        writeJson($USERS, $users);
    });
    out(['ok' => true]);
}

try {
    if ($action === 'create') {
        needAdmin();
        if (!is_array($in['data'] ?? null)) fail('Bad request.');
        $id = bin2hex(random_bytes(6));
        $data = json_decode(file_get_contents('php://input'))->data ?? null;
        if (!validApartment($data)) fail('That is not valid apartment data.');
        $store->put($id, encodeData($data), null, cleanMessage(str($in, 'message')), $name);
        out(['id' => $id]);
    }
    if ($action === 'save') {
        $id = str($in, 'id');
        need($id, 'edit');
        // Decode again as objects, so empty objects and arrays keep their type.
        $data = json_decode(file_get_contents('php://input'))->data ?? null;
        if (!validApartment($data)) fail('That is not valid apartment data, or a list or text is too long.');
        $sha = str($in, 'sha');
        if ($sha === '') fail('Bad request.');
        out(['sha' => $store->put($id, encodeData($data), $sha, cleanMessage(str($in, 'message')), $name)]);
    }
    if ($action === 'delete') {
        needAdmin();
        $id = str($in, 'id');
        need($id, 'admin');
        confirmPassword(str($in, 'password'));
        $store->delete($id, 'Delete apartment', $name);
        // Nobody keeps access to a deleted apartment's history.
        locked(function () use ($USERS, $id) {
            $users = readJson($USERS);
            foreach ($users as &$u) unset($u['access'][$id]);
            unset($u);
            writeJson($USERS, $users);
        });
        out(['ok' => true]);
    }
} catch (Conflict) {
    fail('Someone else saved first.', 409);
}
fail('Unknown action.', 404);
