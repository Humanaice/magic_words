<?php
declare(strict_types=1);

/**
 * Magic Words — Self-hosted leaderboard API (PHP 7.3+ + SQLite).
 *
 * Zero background daemons, zero external services, bounded disk usage:
 *   - GET  /api/scores.php?mode=stairs&limit=10  -> { "entries": [...] }
 *   - POST /api/scores.php  JSON { nickname, score, mode } -> { "ok": true }
 *
 * Maintenance & safety guarantees:
 *   - Keeps at most MAX_ROWS_PER_MODE scores per mode (disk stays < 1 MB).
 *   - One backup copy per weekday (scores-1..7.sqlite), next to the database.
 *   - Per-IP sliding-window rate limit stored in SQLite (auto-pruned).
 *   - Stores the SQLite file outside the web root when hosted under Opalstack
 *     (~/magicwords-data/scores.sqlite), or in .data/ protected by .htaccess.
 */

const MW_NICKNAME_MAX = 20;
const MW_SCORE_MAX = 1000000;
const MW_DEFAULT_LIMIT = 10;
const MW_MAX_LIMIT = 50;
const MW_MAX_ROWS_PER_MODE = 2000;
const MW_MAX_BODY_BYTES = 1024;
const MW_RATE_WINDOW_SECONDS = 600; // 10 minutes
const MW_RATE_MAX_SUBMITS = 12;     // max 12 submits per IP per 10 minutes
const MW_RATE_MAX_ROWS = 1000;      // hard cap on rate_limits table size

if (PHP_SAPI !== 'cli') {
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');

    $corsOrigin = getenv('MAGICWORDS_CORS_ORIGIN');
    if (is_string($corsOrigin) && $corsOrigin !== '') {
        header('Access-Control-Allow-Origin: ' . $corsOrigin);
        header('Vary: Origin');
        header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type, Accept');
    }
}

/**
 * Send a JSON response and exit (or return in CLI tests if MW_RETURN_RESPONSE is defined).
 *
 * @param int   $status
 * @param array $payload
 */
function mw_respond(int $status, array $payload): void
{
    if (PHP_SAPI !== 'cli') {
        http_response_code($status);
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit(0);
}

/**
 * Resolve a safe, writable path for the SQLite database.
 */
function mw_resolve_db_path(): string
{
    $envPath = getenv('MAGICWORDS_DB_PATH');
    if (is_string($envPath) && trim($envPath) !== '') {
        $dir = dirname($envPath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        return $envPath;
    }

    // Prefer a directory outside web root on Opalstack:
    //   /home/<user>/apps/<app>/<subapp>/api -> /home/<user>/magicwords-data/scores.sqlite
    //   /home/<user>/apps/<app>/api          -> /home/<user>/magicwords-data/scores.sqlite
    foreach (array(3, 2) as $levelsUp) {
        $appsDir = dirname(__DIR__, $levelsUp);
        $homeDir = dirname(__DIR__, $levelsUp + 1);
        if (basename($appsDir) === 'apps' && is_dir($homeDir)) {
            $outsideDir = $homeDir . '/magicwords-data';
            if (is_dir($outsideDir) || @mkdir($outsideDir, 0700, true)) {
                if (is_writable($outsideDir)) {
                    return $outsideDir . '/scores.sqlite';
                }
            }
        }
    }

    // Fallback: .data/ inside api/ (protected by .htaccess against HTTP access).
    $localDir = __DIR__ . '/.data';
    if (!is_dir($localDir)) {
        @mkdir($localDir, 0700, true);
    }
    $localHtaccess = $localDir . '/.htaccess';
    if (is_dir($localDir) && !file_exists($localHtaccess)) {
        @file_put_contents($localHtaccess, "Require all denied\nDeny from all\n");
    }
    return $localDir . '/scores.sqlite';
}

/**
 * Open and initialize the SQLite database.
 */
function mw_open_db(string $path): PDO
{
    $pdo = new PDO('sqlite:' . $path, null, null, array(
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ));

    $pdo->exec('PRAGMA busy_timeout = 3000');
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA synchronous = NORMAL');

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS scores (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            nickname   TEXT    NOT NULL CHECK (length(trim(nickname)) BETWEEN 1 AND 20),
            score      INTEGER NOT NULL CHECK (score BETWEEN 0 AND 1000000),
            mode       TEXT    NOT NULL CHECK (mode IN ('stairs', 'random')),
            created_at TEXT    NOT NULL
        )"
    );

    $pdo->exec(
        'CREATE INDEX IF NOT EXISTS scores_mode_score_idx
         ON scores (mode, score DESC, created_at ASC)'
    );

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS rate_limits (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            ip_hash    TEXT    NOT NULL,
            created_at INTEGER NOT NULL
        )'
    );

    $pdo->exec(
        'CREATE INDEX IF NOT EXISTS rate_limits_ip_time_idx
         ON rate_limits (ip_hash, created_at)'
    );

    return $pdo;
}

/**
 * Clean nickname identically to src/leaderboard/types.ts cleanNickname().
 */
function mw_clean_nickname(string $raw): string
{
    $cleaned = preg_replace('/\p{Cc}/u', '', $raw);
    if (!is_string($cleaned)) {
        $cleaned = preg_replace('/[\x00-\x1F\x7F]/', '', $raw);
    }
    $cleaned = preg_replace('/\s+/u', ' ', (string) $cleaned);
    return trim((string) $cleaned);
}

/**
 * Count Unicode code points without requiring mbstring.
 */
function mw_utf8_len(string $value): int
{
    $count = preg_match_all('/./u', $value, $matches);
    return $count === false ? strlen($value) : $count;
}

/**
 * Hash the client IP so raw IP addresses are never persisted to disk.
 */
function mw_client_ip_hash(): string
{
    $ip = isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR'])
        ? $_SERVER['REMOTE_ADDR']
        : 'unknown';
    // Behind a proxy on the same machine or network every player would share one limit:
    // use the address that proxy saw (the last hop; the others can be forged).
    $isPublic = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    if ($isPublic === false && isset($_SERVER['HTTP_X_FORWARDED_FOR']) && is_string($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $hops = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
        $last = trim($hops[count($hops) - 1]);
        if (filter_var($last, FILTER_VALIDATE_IP) !== false) {
            $ip = $last;
        }
    }
    return hash('sha256', 'magic-words-v1:' . $ip);
}

/**
 * Check and record a rate-limit hit for POST submissions.
 * Returns true if allowed, false if rate-limited.
 */
function mw_check_rate_limit(PDO $pdo, string $ipHash, int $now): bool
{
    $cutoff = $now - MW_RATE_WINDOW_SECONDS;

    // Purge expired rows so the table stays tiny.
    $purge = $pdo->prepare('DELETE FROM rate_limits WHERE created_at < :cutoff');
    $purge->execute(array(':cutoff' => $cutoff));

    $countStmt = $pdo->prepare(
        'SELECT COUNT(*) FROM rate_limits WHERE ip_hash = :ip AND created_at >= :cutoff'
    );
    $countStmt->execute(array(':ip' => $ipHash, ':cutoff' => $cutoff));
    $recentCount = (int) $countStmt->fetchColumn();

    if ($recentCount >= MW_RATE_MAX_SUBMITS) {
        return false;
    }

    $insert = $pdo->prepare(
        'INSERT INTO rate_limits (ip_hash, created_at) VALUES (:ip, :now)'
    );
    $insert->execute(array(':ip' => $ipHash, ':now' => $now));

    // Hard cap on rate_limits rows in case of distributed traffic.
    $pdo->exec(
        'DELETE FROM rate_limits WHERE id NOT IN (
            SELECT id FROM rate_limits ORDER BY created_at DESC LIMIT ' . MW_RATE_MAX_ROWS . '
        )'
    );

    return true;
}

/**
 * Copy the database once a day, keeping the last 7 days. Never breaks a request.
 */
function mw_daily_backup(PDO $pdo, string $dbPath): void
{
    $copy = dirname($dbPath) . '/scores-' . gmdate('N') . '.sqlite';
    if (is_file($copy) && gmdate('Y-m-d', (int) filemtime($copy)) === gmdate('Y-m-d')) {
        return;
    }
    try {
        $tmp = $copy . '.' . bin2hex(random_bytes(4)) . '.bak';
        $pdo->exec('VACUUM INTO ' . $pdo->quote($tmp));
        rename($tmp, $copy);
    } catch (Throwable $e) {
        error_log('[magic_words scores.php] backup: ' . $e->getMessage());
    }
}

/**
 * Handle GET /api/scores.php?mode=stairs|random&limit=10
 */
function mw_handle_get(PDO $pdo): void
{
    $mode = isset($_GET['mode']) && is_string($_GET['mode']) ? $_GET['mode'] : 'stairs';
    if ($mode !== 'stairs' && $mode !== 'random') {
        mw_respond(400, array('error' => 'Modo de jogo inválido.'));
    }

    $limit = MW_DEFAULT_LIMIT;
    if (isset($_GET['limit']) && is_numeric($_GET['limit'])) {
        $limit = (int) $_GET['limit'];
    }
    if ($limit < 1) {
        $limit = 1;
    } elseif ($limit > MW_MAX_LIMIT) {
        $limit = MW_MAX_LIMIT;
    }

    $stmt = $pdo->prepare(
        'SELECT id, nickname, score, mode, created_at
         FROM scores
         WHERE mode = :mode
         ORDER BY score DESC, created_at ASC
         LIMIT :limit'
    );
    $stmt->bindValue(':mode', $mode, PDO::PARAM_STR);
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->execute();

    $entries = array();
    while ($row = $stmt->fetch()) {
        $entries[] = array(
            'id' => (string) $row['id'],
            'nickname' => (string) $row['nickname'],
            'score' => (int) $row['score'],
            'mode' => (string) $row['mode'],
            'createdAt' => (string) $row['created_at'],
        );
    }

    mw_respond(200, array('entries' => $entries));
}

/**
 * Handle POST /api/scores.php with JSON body { nickname, score, mode }
 */
function mw_handle_post(PDO $pdo, string $rawBody): void
{
    if (strlen($rawBody) > MW_MAX_BODY_BYTES) {
        mw_respond(413, array('error' => 'Requisição grande demais.'));
    }

    $data = json_decode($rawBody, true);
    if (!is_array($data)) {
        mw_respond(400, array('error' => 'JSON inválido.'));
    }

    $rawNickname = isset($data['nickname']) && is_string($data['nickname']) ? $data['nickname'] : '';
    $nickname = mw_clean_nickname($rawNickname);
    $nickLen = mw_utf8_len($nickname);

    if ($nickLen < 1) {
        mw_respond(400, array('error' => 'Digite um apelido.'));
    }
    if ($nickLen > MW_NICKNAME_MAX) {
        mw_respond(400, array('error' => 'O apelido pode ter no máximo ' . MW_NICKNAME_MAX . ' caracteres.'));
    }

    if (!isset($data['score']) || !is_int($data['score'])) {
        mw_respond(400, array('error' => 'Pontuação inválida.'));
    }
    $score = $data['score'];
    if ($score < 0 || $score > MW_SCORE_MAX) {
        mw_respond(400, array('error' => 'Pontuação inválida.'));
    }

    $mode = isset($data['mode']) && is_string($data['mode']) ? $data['mode'] : '';
    if ($mode !== 'stairs' && $mode !== 'random') {
        mw_respond(400, array('error' => 'Modo de jogo inválido.'));
    }

    $nowTs = time();
    $ipHash = mw_client_ip_hash();

    $pdo->beginTransaction();
    try {
        if (!mw_check_rate_limit($pdo, $ipHash, $nowTs)) {
            $pdo->rollBack();
            mw_respond(429, array('error' => 'Muitos envios seguidos. Aguarde alguns minutos e tente novamente.'));
        }

        // ISO-8601 UTC timestamp with millisecond precision for deterministic tie-breaking.
        $micro = microtime(true);
        $sec = (int) floor($micro);
        $ms = (int) floor(($micro - $sec) * 1000);
        $createdAt = gmdate('Y-m-d\TH:i:s', $sec) . sprintf('.%03dZ', $ms);

        $insert = $pdo->prepare(
            'INSERT INTO scores (nickname, score, mode, created_at)
             VALUES (:nickname, :score, :mode, :created_at)'
        );
        $insert->execute(array(
            ':nickname' => $nickname,
            ':score' => $score,
            ':mode' => $mode,
            ':created_at' => $createdAt,
        ));

        // Keep only the top N scores for this mode so the database stays bounded forever.
        $prune = $pdo->prepare(
            'DELETE FROM scores
             WHERE mode = :mode
               AND id NOT IN (
                   SELECT id FROM scores
                   WHERE mode = :mode_keep
                   ORDER BY score DESC, created_at ASC
                   LIMIT ' . MW_MAX_ROWS_PER_MODE . '
               )'
        );
        $prune->execute(array(':mode' => $mode, ':mode_keep' => $mode));

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    mw_respond(201, array('ok' => true));
}

// Entrypoint (skipped only when included by a test harness that defines MW_LIBRARY_ONLY).
if (!defined('MW_LIBRARY_ONLY')) {
    $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : 'GET';

    if ($method === 'OPTIONS') {
        if (PHP_SAPI !== 'cli') {
            http_response_code(204);
        }
        exit(0);
    }

    try {
        $dbPath = mw_resolve_db_path();
        $pdo = mw_open_db($dbPath);

        if ($method === 'GET') {
            mw_handle_get($pdo);
        } elseif ($method === 'POST') {
            // Other sites can only post text/plain or forms without asking permission (CORS).
            $contentType = isset($_SERVER['CONTENT_TYPE']) ? strtolower((string) $_SERVER['CONTENT_TYPE']) : '';
            if (strpos($contentType, 'application/json') !== 0) {
                mw_respond(415, array('error' => 'Envie JSON.'));
            }
            mw_daily_backup($pdo, $dbPath);
            $rawBody = file_get_contents('php://input', false, null, 0, MW_MAX_BODY_BYTES + 1);
            mw_handle_post($pdo, is_string($rawBody) ? $rawBody : '');
        } else {
            if (PHP_SAPI !== 'cli') {
                header('Allow: GET, POST, OPTIONS');
            }
            mw_respond(405, array('error' => 'Método não permitido.'));
        }
    } catch (Throwable $e) {
        error_log('[magic_words scores.php] ' . $e->getMessage());
        mw_respond(500, array('error' => 'Erro interno no servidor do placar.'));
    }
}
