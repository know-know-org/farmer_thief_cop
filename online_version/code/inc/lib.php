<?php
declare(strict_types=1);

// Never show PHP errors to visitors (they can reveal paths); they go to the server log.
ini_set('display_errors', '0');

if (!is_file(__DIR__ . '/../config.php')) {
    http_response_code(500);
    exit('Missing config.php – copy config.sample.php to config.php and fill in your database details.');
}
require_once __DIR__ . '/../config.php';

/** Value of an optional setting in config.php, or the default. */
function cfg(string $name, $default)
{
    return defined($name) ? constant($name) : $default;
}

if (strlen(APP_SECRET) < 32 || APP_SECRET === 'replace-with-a-long-random-string') {
    http_response_code(500);
    exit('Please set APP_SECRET in config.php to a long random string (at least 32 characters).');
}

const ASSET_VERSION = '4';
const FARMER_POINTS = 10;
const MIN_PLAYERS   = 3;    // a cop only makes sense if others play farmer and thief
const MAX_PLAYERS   = 6;    // bigger groups: one game per group
const CARD_FILE     = ['F' => 'farmer', 'T' => 'thief', 'C' => 'cop'];
const CARD_VARIANTS = ['F' => 5, 'T' => 3, 'C' => 4];   // number of illustrations in cards/
const LANG_ORDER    = ['en', 'de', 'fr', 'it', 'es', 'pt', 'ru', 'ar', 'zh', 'ja'];   // order in the picker; other files in lang/ follow

class ApiError extends Exception
{
    public int $status;
    public function __construct(string $code, int $status = 400)
    {
        parent::__construct($code);
        $this->status = $status;
    }
}

// ---------------------------------------------------------------- database

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO(
            'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
            DB_USER,
            DB_PASS,
            [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]
        );
        // Each statement must see what other requests committed while we waited
        // for the game row lock; otherwise simultaneous last plays never end a round.
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
    }
    return $pdo;
}

function q(string $sql, array $params = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}

/** Runs $fn inside a transaction and returns its result. */
function tx(callable $fn)
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $result = $fn();
        $pdo->commit();
        return $result;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

// ---------------------------------------------------------------- security

/**
 * Headers for every response. All files are served from our own server, so the
 * Content-Security-Policy can forbid everything foreign (scripts, frames, fonts…).
 * Inline styles stay allowed because the pages set style="…" for animations and bars.
 */
function send_security_headers(): void
{
    if (headers_sent()) {
        return;
    }
    header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self'; connect-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'");
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: no-referrer');   // links contain secrets – never pass them on
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    header_remove('X-Powered-By');           // don't advertise the PHP version
}

/** A query/form parameter as a string ('' if missing or not a plain string, e.g. ?k[]=x). */
function str_param(string $key): string
{
    $v = $_POST[$key] ?? $_GET[$key] ?? '';
    return is_string($v) ? $v : '';
}

/** Refuse POST requests that a browser reports as coming from another website (CSRF). */
function reject_cross_site_post(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        return;
    }
    $site = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? '';
    if ($site !== '' && $site !== 'same-origin' && $site !== 'none') {
        http_response_code(403);
        exit('Cross-site request refused.');
    }
}

/** IP address as a keyed hash: enough to count requests, without storing the address itself. */
function client_ip_hash(): string
{
    return substr(hash_hmac('sha256', 'ip:' . ($_SERVER['REMOTE_ADDR'] ?? ''), APP_SECRET), 0, 32);
}

function retention_hours(): int
{
    return max(1, (int)cfg('DATA_RETENTION_HOURS', 72));
}

/**
 * Records the creation of a new classroom for this IP, or throws if the limit
 * (RATE_LIMIT_CLASSROOMS per DATA_RETENTION_HOURS) is reached. Call inside tx().
 */
function rate_limit_new_classroom(): void
{
    $limit = (int)cfg('RATE_LIMIT_CLASSROOMS', 100);
    if ($limit <= 0) {
        return;                                   // 0 = no limit
    }
    $ip = client_ip_hash();
    $count = (int)q(
        'SELECT COUNT(*) FROM rate_events WHERE ip_hash = ? AND created_at > NOW() - INTERVAL ? HOUR',
        [$ip, retention_hours()]
    )->fetchColumn();
    if ($count >= $limit) {
        throw new ApiError('rate_limit', 429);
    }
    q('INSERT INTO rate_events (ip_hash) VALUES (?)', [$ip]);
}

/**
 * Deletes games older than DATA_RETENTION_HOURS, and classrooms (with their
 * players) that have no game left. Runs at most every 10 minutes; the home page
 * triggers it.
 */
function maybe_cleanup(): void
{
    q("INSERT IGNORE INTO meta (k, t) VALUES ('cleanup', '2000-01-01')");
    $due = q("UPDATE meta SET t = NOW() WHERE k = 'cleanup' AND t < NOW() - INTERVAL 10 MINUTE")->rowCount();
    if (!$due) {
        return;                                   // done recently (or another request is doing it right now)
    }
    $h = retention_hours();
    q('DELETE m FROM moves m JOIN games g ON g.id = m.game_id WHERE g.created_at < NOW() - INTERVAL ? HOUR', [$h]);
    q('DELETE gp FROM game_players gp JOIN games g ON g.id = gp.game_id WHERE g.created_at < NOW() - INTERVAL ? HOUR', [$h]);
    q('DELETE FROM games WHERE created_at < NOW() - INTERVAL ? HOUR', [$h]);
    $orphan = 'c.created_at < NOW() - INTERVAL ? HOUR AND NOT EXISTS (SELECT 1 FROM games g WHERE g.classroom_id = c.id)';
    q("DELETE p FROM players p JOIN classrooms c ON c.id = p.classroom_id WHERE $orphan", [$h]);
    q("DELETE c FROM classrooms c WHERE $orphan", [$h]);
    q('DELETE FROM rate_events WHERE created_at < NOW() - INTERVAL ? HOUR', [$h]);
}

// ---------------------------------------------------------------- links & keys
// Links carry an HMAC of the classroom id, so ids can't be probed.

function sign(string $purpose, int $id, int $len): string
{
    return substr(hash_hmac('sha256', $purpose . ':' . $id, APP_SECRET), 0, $len);
}

function join_hash(int $c): string { return sign('join', $c, 16); }
function host_key(int $c): string  { return sign('host', $c, 24); }

function classroom_exists(int $c): bool
{
    return $c > 0 && (bool)q('SELECT 1 FROM classrooms WHERE id = ?', [$c])->fetchColumn();
}

function valid_join(int $c, string $h): bool
{
    return $c > 0 && hash_equals(join_hash($c), $h) && classroom_exists($c);
}

function valid_host(int $c, string $k): bool
{
    return $c > 0 && hash_equals(host_key($c), $k) && classroom_exists($c);
}

/**
 * Teacher key of this request: from the parameter k (teacher link) or from the
 * cookie that host.php sets, so the key doesn't have to stay in the address bar.
 */
function request_host_key(int $c): string
{
    $k = $_POST['k'] ?? $_GET['k'] ?? $_COOKIE['ftc_h' . $c] ?? '';
    return is_string($k) ? $k : '';
}

/**
 * Session cookie (ends when the browser is closed), so the next person at a shared
 * school computer can't open the control panel. The teacher link always works.
 */
function set_host_cookie(int $c): void
{
    setcookie('ftc_h' . $c, host_key($c), [
        'expires'  => 0,
        'path'     => base_path() . '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => is_https(),
    ]);
}

function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

function base_path(): string
{
    return rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
}

function base_url(): string
{
    if ((string)cfg('BASE_URL', '') !== '') {
        return rtrim((string)cfg('BASE_URL', ''), '/');
    }
    return (is_https() ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . base_path();
}

function join_url(int $c): string
{
    return base_url() . '/play.php?c=' . $c . '&h=' . join_hash($c) . '&lang=' . lang();
}

/** Full teacher link including the secret key (shown only in the collapsed "teacher link" box). */
function teacher_url(int $c): string
{
    return base_url() . '/host.php?c=' . $c . '&k=' . host_key($c);
}

// ---------------------------------------------------------------- languages
// One JSON file per language in lang/. To add a language, add a file (e.g. lang/nl.json)
// with the same keys as lang/en.json; "_name" is shown in the picker, "_dir" is ltr or rtl.

/** @return array<string,string> language code => native name */
function languages(): array
{
    static $list = null;
    if ($list === null) {
        $codes = [];
        foreach (glob(__DIR__ . '/../lang/*.json') ?: [] as $file) {
            $code = basename($file, '.json');
            if (preg_match('/^[a-z]{2,3}(-[a-z0-9]+)?$/', $code)) {
                $codes[] = $code;
            }
        }
        usort($codes, function ($a, $b) {
            $ia = array_search($a, LANG_ORDER, true);
            $ib = array_search($b, LANG_ORDER, true);
            $ia = $ia === false ? 999 : $ia;
            $ib = $ib === false ? 999 : $ib;
            return $ia <=> $ib ?: strcmp($a, $b);
        });
        $list = [];
        foreach ($codes as $code) {
            $list[$code] = dict($code)['_name'] ?? $code;
        }
    }
    return $list;
}

/** Texts of one language (cached per request). Missing keys fall back to English in t(). */
function dict(string $code): array
{
    static $cache = [];
    if (!isset($cache[$code])) {
        $file = __DIR__ . '/../lang/' . $code . '.json';
        $data = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
        $cache[$code] = is_array($data) ? $data : [];
        foreach ($cache[$code] as &$text) {           // {min} and {max} are the group size limits
            $text = str_replace(['{min}', '{max}'], [(string)MIN_PLAYERS, (string)MAX_PLAYERS], $text);
        }
        unset($text);
    }
    return $cache[$code];
}

/** Current language: ?lang= (remembered in a cookie), then the cookie, then the browser setting. */
function lang(): string
{
    static $lang = null;
    if ($lang !== null) {
        return $lang;
    }
    $available = languages();
    $get = $_GET['lang'] ?? null;
    if (is_string($get) && isset($available[$get])) {
        if (!headers_sent()) {
            setcookie('lang', $get, ['expires' => time() + 31536000, 'path' => base_path() . '/', 'samesite' => 'Lax']);
        }
        return $lang = $get;
    }
    $cookie = $_COOKIE['lang'] ?? null;
    if (is_string($cookie) && isset($available[$cookie])) {
        return $lang = $cookie;
    }
    // Accept-Language, e.g. "de-CH,de;q=0.9,en;q=0.8" – take the best supported one
    $best = 'en';
    $bestQ = -1.0;
    foreach (explode(',', strtolower($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '')) as $i => $part) {
        $bits = explode(';q=', trim($part));
        $code = explode('-', trim($bits[0]))[0];
        $qv = isset($bits[1]) ? (float)$bits[1] : 1.0;
        $qv -= $i * 0.0001;                       // keep the browser's order for equal q values
        if (isset($available[$code]) && $qv > $bestQ) {
            $best = $code;
            $bestQ = $qv;
        }
    }
    return $lang = (isset($available[$best]) ? $best : (array_key_first($available) ?? 'en'));
}

function lang_dir(): string
{
    return (dict(lang())['_dir'] ?? 'ltr') === 'rtl' ? 'rtl' : 'ltr';
}

/** Texts for the JavaScript: English as the base, overwritten by the current language. */
function js_dict(): array
{
    return array_merge(dict('en'), dict(lang()));
}

function t(string $key, array $vars = []): string
{
    $s = dict(lang())[$key] ?? dict('en')[$key] ?? $key;
    foreach ($vars as $k => $v) {
        $s = str_replace('{' . $k . '}', (string)$v, $s);
    }
    return $s;
}

function h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}

function card_img(string $card, int $variant, bool $small = false): string
{
    return 'cards/' . CARD_FILE[$card] . '_' . $variant . ($small ? '_s' : '') . '.jpg';
}

// ---------------------------------------------------------------- scoring

/**
 * Points of one round.
 *
 * @param array<int,?string> $cards  player id => 'F' | 'T' | 'C' | null (did not play)
 * @param array<int,int>     $wealth player id => points before this round
 * @return array<int,int>    player id => points won (negative if robbed of wealth)
 */
function score_round(array $cards, array $wealth, bool $stealWealth): array
{
    $points = array_fill_keys(array_keys($cards), 0);
    $farmers = array_keys($cards, 'F', true);
    $thieves = array_keys($cards, 'T', true);
    $cops    = array_keys($cards, 'C', true);

    if (!$thieves) {                          // peace: farmers keep their harvest
        foreach ($farmers as $p) {
            $points[$p] = FARMER_POINTS;
        }
        return $points;
    }
    if (!$farmers) {                          // nothing to steal or protect
        return $points;
    }
    if ($cops) {                              // thieves caught: cops get half the harvest
        $pool = 0;
        foreach ($farmers as $p) {
            $half = intdiv(FARMER_POINTS, 2);
            $points[$p] = FARMER_POINTS - $half;
            $pool += $half;
        }
        foreach ($cops as $p) {
            $points[$p] = intdiv($pool, count($cops));
        }
        return $points;
    }
    $pool = 0;                                // thieves get away with it
    foreach ($farmers as $p) {
        $stake = FARMER_POINTS + ($stealWealth ? max(0, $wealth[$p] ?? 0) : 0);
        $points[$p] = FARMER_POINTS - $stake;
        $pool += $stake;
    }
    foreach ($thieves as $p) {
        $points[$p] = intdiv($pool, count($thieves));
    }
    return $points;
}

// ---------------------------------------------------------------- game logic

function current_game(int $c, bool $lock = false): ?array
{
    $gid = q('SELECT current_game_id FROM classrooms WHERE id = ?', [$c])->fetchColumn();
    if (!$gid) {
        return null;
    }
    $g = q('SELECT * FROM games WHERE id = ?' . ($lock ? ' FOR UPDATE' : ''), [(int)$gid])->fetch();
    return $g ?: null;
}

function create_game(int $c, array $s): int
{
    $cap = (int)cfg('MAX_GAMES_PER_CLASSROOM', 50);
    if ($cap > 0 && (int)q('SELECT COUNT(*) FROM games WHERE classroom_id = ?', [$c])->fetchColumn() >= $cap) {
        throw new ApiError('game_cap', 429);
    }
    q(
        'INSERT INTO games (classroom_id, police_allowed, steal_wealth, anonymous, goal, rounds, expected_players)
         VALUES (?, ?, ?, ?, ?, ?, ?)',
        [$c, (int)$s['police'], (int)$s['steal'], (int)$s['anonymous'], $s['goal'], $s['rounds'], $s['players']]
    );
    $gid = (int)db()->lastInsertId();
    q('UPDATE classrooms SET current_game_id = ? WHERE id = ?', [$gid, $c]);
    return $gid;
}

/** Player of this request: token from the tab (header or param t) or from the cookie. */
function current_player(int $c): ?array
{
    $token = $_SERVER['HTTP_X_PLAYER_TOKEN'] ?? $_POST['t'] ?? $_GET['t'] ?? $_COOKIE['ftc_' . $c] ?? '';
    $token = is_string($token) ? $token : '';
    if (!preg_match('/^[0-9a-f]{32}$/', $token)) {
        return null;
    }
    $p = q('SELECT * FROM players WHERE token = ? AND classroom_id = ? AND active = 1', [$token, $c])->fetch();
    return $p ?: null;
}

function set_player_cookie(int $c, string $token, int $expires): void
{
    setcookie('ftc_' . $c, $token, [
        'expires'  => $expires,
        'path'     => base_path() . '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => is_https(),
    ]);
}

function clean_name(string $name): string
{
    // Remove invisible and control characters (zero-width spaces, right-to-left
    // overrides…) so names can't look empty or mess up the display.
    $name = preg_replace('/[\p{C}]+/u', '', $name) ?? '';
    $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
    return mb_substr($name, 0, 20);
}

/** Resolves the current round if every participant has a move. Call with the game row locked. */
function resolve_if_complete(array $g): void
{
    if ($g['status'] !== 'playing') {
        return;
    }
    $gid = (int)$g['id'];
    $round = (int)$g['current_round'];
    $participants = array_map('intval', q('SELECT player_id FROM game_players WHERE game_id = ?', [$gid])->fetchAll(PDO::FETCH_COLUMN));
    if (!$participants) {
        return;
    }
    $cards = [];
    foreach (q('SELECT player_id, card FROM moves WHERE game_id = ? AND rnd = ?', [$gid, $round]) as $m) {
        $cards[(int)$m['player_id']] = $m['card'];
    }
    foreach ($participants as $p) {
        if (!array_key_exists($p, $cards)) {
            return;                           // someone still has to play
        }
    }
    $wealth = [];
    foreach (q('SELECT player_id, COALESCE(SUM(points), 0) AS w FROM moves WHERE game_id = ? AND rnd < ? GROUP BY player_id', [$gid, $round]) as $row) {
        $wealth[(int)$row['player_id']] = (int)$row['w'];
    }
    $points = score_round($cards, $wealth, (bool)$g['steal_wealth']);
    $upd = db()->prepare('UPDATE moves SET points = ? WHERE game_id = ? AND rnd = ? AND player_id = ?');
    foreach ($points as $p => $pts) {
        $upd->execute([$pts, $gid, $round, $p]);
    }
    if ($round >= (int)$g['rounds']) {
        q("UPDATE games SET status = 'finished' WHERE id = ?", [$gid]);
    } else {
        q('UPDATE games SET current_round = ? WHERE id = ?', [$round + 1, $gid]);
    }
}

/**
 * Everything a page needs to draw the round table and scores.
 * $viewer = player id of a kid, or null for the teacher.
 */
function board(array $g, ?int $viewer): array
{
    $gid = (int)$g['id'];
    $finished = $g['status'] === 'finished';
    $hideOthers = (bool)$g['anonymous'] && !($viewer === null && $finished);

    $players = [];
    $rows = q(
        'SELECT p.id, p.name, p.v_farmer, p.v_thief, p.v_cop,
                (p.last_seen IS NOT NULL AND p.last_seen > NOW() - INTERVAL 10 SECOND) AS online
           FROM game_players gp JOIN players p ON p.id = gp.player_id
          WHERE gp.game_id = ? ORDER BY p.name',
        [$gid]
    );
    foreach ($rows as $r) {
        $id = (int)$r['id'];
        $players[$id] = [
            'id'     => $id,
            'name'   => $r['name'],
            'v'      => ['F' => (int)$r['v_farmer'], 'T' => (int)$r['v_thief'], 'C' => (int)$r['v_cop']],
            'total'  => 0,
            'played' => false,
            'online' => (bool)$r['online'],
        ];
    }

    $rounds = [];
    foreach (q('SELECT rnd, player_id, card, points FROM moves WHERE game_id = ? ORDER BY rnd', [$gid]) as $m) {
        $pid = (int)$m['player_id'];
        if (!isset($players[$pid])) {
            continue;
        }
        $n = (int)$m['rnd'];
        if ($m['points'] === null) {          // current round, not resolved yet
            $players[$pid]['played'] = true;
            continue;
        }
        $players[$pid]['total'] += (int)$m['points'];
        $show = !$hideOthers || $pid === $viewer;
        $rounds[$n] ??= ['n' => $n, 'cards' => [], 'points' => []];
        $rounds[$n]['cards'][$pid] = $show ? $m['card'] : '?';
        $rounds[$n]['points'][$pid] = $show ? (int)$m['points'] : null;
    }
    foreach ($rounds as &$r) {                // JSON objects, even when empty
        $r['cards'] = (object)$r['cards'];
        $r['points'] = (object)$r['points'];
    }
    unset($r);

    return [
        'round'   => (int)$g['current_round'],
        'players' => array_values($players),
        'rounds'  => array_values($rounds),
        'hidden'  => $hideOthers,
    ];
}

function settings_public(array $g, bool $withRounds): array
{
    $s = [
        'police'    => (bool)$g['police_allowed'],
        'steal'     => (bool)$g['steal_wealth'],
        'anonymous' => (bool)$g['anonymous'],
        'goal'      => $g['goal'],
        'expected'  => $g['expected_players'] !== null ? (int)$g['expected_players'] : null,
    ];
    if ($withRounds) {
        $s['rounds'] = (int)$g['rounds'];
    }
    return $s;
}

function active_players(int $c): array
{
    $out = [];
    $rows = q(
        'SELECT id, name, (last_seen IS NOT NULL AND last_seen > NOW() - INTERVAL 10 SECOND) AS online
           FROM players WHERE classroom_id = ? AND active = 1 ORDER BY created_at, id',
        [$c]
    );
    foreach ($rows as $r) {
        $out[] = ['id' => (int)$r['id'], 'name' => $r['name'], 'online' => (bool)$r['online']];
    }
    return $out;
}
