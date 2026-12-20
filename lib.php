<?php
// Shared code for api.php and cron.php. Not reachable from the web (see .htaccess).
declare(strict_types=1);

$cfgFile = __DIR__ . '/config.php';
if (!file_exists($cfgFile)) {
    http_response_code(500);
    exit("Setup needed: copy config.sample.php to config.php and fill it in.\n");
}
$CFG = require $cfgFile;
date_default_timezone_set($CFG['timezone'] ?? 'America/Los_Angeles');

const JARS = ['spend', 'save', 'share'];

function db(): PDO
{
    static $pdo = null;
    global $CFG;
    if ($pdo) return $pdo;
    $d = $CFG['db'] ?? ['driver' => 'sqlite', 'path' => __DIR__ . '/data/ledger.sqlite'];
    if (($d['driver'] ?? 'sqlite') === 'mysql') {
        $pdo = new PDO("mysql:host={$d['host']};dbname={$d['name']};charset=utf8mb4", $d['user'], $d['pass']);
    } else {
        $dir = dirname($d['path']);
        if (!is_dir($dir)) mkdir($dir, 0700, true);
        $ht = $dir . '/.htaccess';
        if (!file_exists($ht)) @file_put_contents($ht, "Require all denied\n");
        $pdo = new PDO('sqlite:' . $d['path']);
        $pdo->exec('PRAGMA journal_mode=WAL');
        $pdo->exec('PRAGMA busy_timeout=5000');
    }
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('CREATE TABLE IF NOT EXISTS kids (
        id VARCHAR(40) PRIMARY KEY,
        name VARCHAR(80) NOT NULL,
        sp_spend INT NOT NULL, sp_save INT NOT NULL, sp_share INT NOT NULL,
        allow_cents INT NOT NULL DEFAULT 0,
        allow_day INT NOT NULL DEFAULT 6,
        allow_start VARCHAR(10) NOT NULL,
        created BIGINT NOT NULL)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS txns (
        id VARCHAR(80) PRIMARY KEY,
        kid VARCHAR(40) NOT NULL,
        type VARCHAR(10) NOT NULL,
        spend INT NOT NULL DEFAULT 0, save INT NOT NULL DEFAULT 0, share INT NOT NULL DEFAULT 0,
        note VARCHAR(120) NOT NULL DEFAULT \'\',
        date VARCHAR(10) NOT NULL,
        ts BIGINT NOT NULL,
        auto INT NOT NULL DEFAULT 0,
        skipped INT NOT NULL DEFAULT 0,
        by_user VARCHAR(40) NOT NULL DEFAULT \'\')');
    $pdo->exec('CREATE TABLE IF NOT EXISTS login_failures (
        id VARCHAR(40) PRIMARY KEY,
        ip VARCHAR(45) NOT NULL,
        username VARCHAR(40) NOT NULL,
        ts BIGINT NOT NULL)');
    // Kids' read-only sign-ins, set by a parent in the app. Parents sign in with config.php.
    $pdo->exec('CREATE TABLE IF NOT EXISTS kid_logins (
        username VARCHAR(40) PRIMARY KEY,
        kid VARCHAR(40) NOT NULL,
        hash VARCHAR(255) NOT NULL)');
    return $pdo;
}

function today(): string { return date('Y-m-d'); }
function new_id(): string { return bin2hex(random_bytes(8)); }
function valid_date($s): bool { return is_string($s) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) && checkdate((int)substr($s, 5, 2), (int)substr($s, 8, 2), (int)substr($s, 0, 4)); }

/** Split cents by a kid's percentages; any rounding remainder goes to Save. */
function split_cents(int $c, array $kid): array
{
    $spend = (int)round($c * $kid['sp_spend'] / 100);
    $share = (int)round($c * $kid['sp_share'] / 100);
    return ['spend' => $spend, 'save' => $c - $spend - $share, 'share' => $share];
}

function is_dup(PDOException $e): bool { return $e->getCode() === '23000'; }

/** Post any weekly allowance paydays that haven't been posted yet. Safe to run any number of times. */
function catch_up(): int
{
    $pdo = db();
    $added = 0;
    $end = new DateTimeImmutable(today());
    $ins = $pdo->prepare('INSERT INTO txns (id,kid,type,spend,save,share,note,date,ts,auto,by_user) VALUES (?,?,?,?,?,?,?,?,?,1,?)');
    foreach ($pdo->query('SELECT * FROM kids WHERE allow_cents > 0')->fetchAll() as $k) {
        $d = new DateTimeImmutable($k['allow_start']);
        while ((int)$d->format('w') !== (int)$k['allow_day']) $d = $d->modify('+1 day');
        for ($i = 0; $d <= $end && $i < 120; $i++, $d = $d->modify('+7 days')) {
            $date = $d->format('Y-m-d');
            $s = split_cents((int)$k['allow_cents'], $k);
            try {
                $ins->execute(['auto-' . $k['id'] . '-' . $date, $k['id'], 'deposit', $s['spend'], $s['save'], $s['share'], 'Weekly allowance', $date, $d->getTimestamp() * 1000, 'schedule']);
                $added++;
            } catch (PDOException $e) {
                if (!is_dup($e)) throw $e; // already posted (or skipped) for that date
            }
        }
    }
    return $added;
}
