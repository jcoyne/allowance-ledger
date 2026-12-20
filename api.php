<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';

$secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
session_name('ledger');
ini_set('session.gc_maxlifetime', (string)(60 * 60 * 24 * 90));
session_set_cookie_params([
    'lifetime' => 60 * 60 * 24 * 90,
    'path' => rtrim(dirname($_SERVER['SCRIPT_NAME']), '/') . '/',
    'secure' => $secure,
    'httponly' => true,
    'samesite' => 'Strict',
]);
session_start();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

const LOCKOUT_MAX = 10;        // failed sign-ins allowed per IP and per username...
const LOCKOUT_WINDOW = 15 * 60; // ...within this many seconds

function out($data, int $code = 200): void { http_response_code($code); echo json_encode($data); exit; }
function fail(string $msg, int $code = 400): void { out(['error' => $msg], $code); }
function kid_login(string $u): ?array { $q = db()->prepare('SELECT * FROM kid_logins WHERE username = ?'); $q->execute([$u]); return $q->fetch() ?: null; }

$action = $_GET['action'] ?? '';
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
// Writes must come from the page itself (blocks cross-site form posts).
if ($isPost && ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'ledger') fail('Bad request');
$in = $isPost ? (json_decode(file_get_contents('php://input') ?: 'null', true) ?: []) : [];

try {
    if ($action === 'login' && $isPost) {
        $u = mb_substr(strtolower(trim((string)($in['user'] ?? ''))), 0, 40);
        $ip = $_SERVER['REMOTE_ADDR'];
        $pdo = db();
        // Record the attempt before checking, so parallel requests count against each other.
        $attempt = new_id();
        $pdo->prepare('INSERT INTO login_failures (id,ip,username,ts) VALUES (?,?,?,?)')->execute([$attempt, $ip, $u, time()]);
        $q = $pdo->prepare('SELECT SUM(ip = ?), SUM(username = ?) FROM login_failures WHERE ts > ?');
        $q->execute([$ip, $u, time() - LOCKOUT_WINDOW]);
        if (max(array_map('intval', $q->fetch(PDO::FETCH_NUM))) > LOCKOUT_MAX) {
            $pdo->prepare('DELETE FROM login_failures WHERE id = ?')->execute([$attempt]);
            fail('Too many failed sign-ins. Try again in ' . intdiv(LOCKOUT_WINDOW, 60) . ' minutes.', 429);
        }
        $hash = $CFG['users'][$u] ?? kid_login($u)['hash'] ?? null;
        // For an unknown username, still verify against a real hash so the reply takes just as long.
        if (!password_verify((string)($in['pass'] ?? ''), $hash ?? current($CFG['users'])) || !$hash) {
            $pdo->prepare('DELETE FROM login_failures WHERE ts <= ?')->execute([time() - LOCKOUT_WINDOW]);
            sleep(1); fail('Wrong username or password.', 401);
        }
        $pdo->prepare('DELETE FROM login_failures WHERE ip = ? OR username = ?')->execute([$ip, $u]);
        session_regenerate_id(true);
        $_SESSION['user'] = $u;
        out(['ok' => true]);
    }
    if ($action === 'logout' && $isPost) { $_SESSION = []; session_destroy(); out(['ok' => true]); }

    $me = $_SESSION['user'] ?? null;
    if (!$me) fail('Please sign in.', 401);
    $pdo = db();
    // A kid signs in to see only their own page; everything else is for parents.
    $myKid = isset($CFG['users'][$me]) ? null : (kid_login($me)['kid'] ?? fail('Please sign in.', 401));
    if ($myKid && $action !== 'state') fail('Only a parent can change this.', 403);

    switch ($action) {
        case 'state':
            catch_up();
            $q = $pdo->prepare('SELECT * FROM kids WHERE ? IS NULL OR id = ? ORDER BY created'); $q->execute([$myKid, $myKid]);
            $logins = $myKid ? [] : $pdo->query('SELECT kid, username FROM kid_logins')->fetchAll(PDO::FETCH_KEY_PAIR);
            $kids = array_map(fn($k) => [
                'id' => $k['id'], 'name' => $k['name'], 'created' => (int)$k['created'],
                'split' => ['spend' => (int)$k['sp_spend'], 'save' => (int)$k['sp_save'], 'share' => (int)$k['sp_share']],
                'allowance' => ['cents' => (int)$k['allow_cents'], 'day' => (int)$k['allow_day'], 'start' => $k['allow_start']],
                'login' => $logins[$k['id']] ?? '',
            ], $q->fetchAll());
            $q = $pdo->prepare('SELECT * FROM txns WHERE ? IS NULL OR kid = ?'); $q->execute([$myKid, $myKid]);
            $txns = array_map(fn($t) => [
                'id' => $t['id'], 'kid' => $t['kid'], 'type' => $t['type'],
                'spend' => (int)$t['spend'], 'save' => (int)$t['save'], 'share' => (int)$t['share'],
                'note' => $t['note'], 'date' => $t['date'], 'ts' => (int)$t['ts'],
                'auto' => (bool)$t['auto'], 'skipped' => (bool)$t['skipped'],
            ], $q->fetchAll());
            out(['me' => $me, 'role' => $myKid ? 'kid' : 'parent', 'today' => today(), 'kids' => $kids, 'txns' => $txns]);

        case 'saveKid':
            $name = trim((string)($in['name'] ?? ''));
            if ($name === '' || mb_strlen($name) > 40) fail('Enter a name (up to 40 characters).');
            $sp = array_map(fn($j) => (int)($in['split'][$j] ?? -1), array_combine(JARS, JARS));
            foreach ($sp as $v) if ($v < 0 || $v > 100) fail('Percentages must be 0–100.');
            if (array_sum($sp) !== 100) fail('The three percentages need to add up to 100.');
            $ac = max(0, (int)($in['allowance']['cents'] ?? 0));
            $day = (int)($in['allowance']['day'] ?? 6);
            if ($day < 0 || $day > 6) fail('Pick a payday.');
            $open = array_map(fn($j) => max(0, (int)($in['opening'][$j] ?? 0)), array_combine(JARS, JARS));
            $login = strtolower(trim((string)($in['login'] ?? '')));
            $pw = (string)($in['password'] ?? '');
            if ($login !== '' && !preg_match('/^[a-z0-9._-]{1,40}$/', $login)) fail('Usernames can use letters, numbers, dots, dashes and underscores (up to 40).');
            if ($login !== '' && isset($CFG['users'][$login])) fail('That username is taken.');
            if ($pw !== '' && strlen($pw) < 8) fail('Use at least 8 characters for the password.');

            $pdo->beginTransaction();
            $id = (string)($in['id'] ?? '');
            $old = null;
            if ($id !== '') {
                $q = $pdo->prepare('SELECT * FROM kids WHERE id = ?'); $q->execute([$id]); $old = $q->fetch() ?: null;
                if (!$old) fail('That kid no longer exists.');
            } else $id = new_id();
            $start = ($old && (int)$old['allow_cents'] === $ac && (int)$old['allow_day'] === $day) ? $old['allow_start'] : today();
            if ($old) {
                $pdo->prepare('UPDATE kids SET name=?, sp_spend=?, sp_save=?, sp_share=?, allow_cents=?, allow_day=?, allow_start=? WHERE id=?')
                    ->execute([$name, $sp['spend'], $sp['save'], $sp['share'], $ac, $day, $start, $id]);
            } else {
                $pdo->prepare('INSERT INTO kids (id,name,sp_spend,sp_save,sp_share,allow_cents,allow_day,allow_start,created) VALUES (?,?,?,?,?,?,?,?,?)')
                    ->execute([$id, $name, $sp['spend'], $sp['save'], $sp['share'], $ac, $day, $start, (int)(microtime(true) * 1000)]);
            }
            $oid = 'open-' . $id;
            $q = $pdo->prepare('SELECT date FROM txns WHERE id = ?'); $q->execute([$oid]); $oldDate = $q->fetchColumn();
            $pdo->prepare('DELETE FROM txns WHERE id = ?')->execute([$oid]);
            if (array_sum($open) > 0) {
                $pdo->prepare('INSERT INTO txns (id,kid,type,spend,save,share,note,date,ts,by_user) VALUES (?,?,?,?,?,?,?,?,?,?)')
                    ->execute([$oid, $id, 'opening', $open['spend'], $open['save'], $open['share'], 'Opening balance', $oldDate ?: today(), 1, $me]);
            }
            $q = $pdo->prepare('SELECT hash FROM kid_logins WHERE kid = ?'); $q->execute([$id]); $oldHash = $q->fetchColumn();
            $pdo->prepare('DELETE FROM kid_logins WHERE kid = ?')->execute([$id]);
            if ($login !== '') {
                if ($pw === '' && !$oldHash) fail("Set a password for $name's sign-in.");
                try {
                    $pdo->prepare('INSERT INTO kid_logins (username,kid,hash) VALUES (?,?,?)')
                        ->execute([$login, $id, $pw !== '' ? password_hash($pw, PASSWORD_DEFAULT) : $oldHash]);
                } catch (PDOException $e) {
                    if (!is_dup($e)) throw $e;
                    fail('That username is taken.');
                }
            }
            $pdo->commit();
            out(['ok' => true, 'id' => $id]);

        case 'deleteKid':
            $id = (string)($in['id'] ?? '');
            $pdo->beginTransaction();
            $pdo->prepare('DELETE FROM txns WHERE kid = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM kids WHERE id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM kid_logins WHERE kid = ?')->execute([$id]);
            $pdo->commit();
            out(['ok' => true]);

        case 'addTxn':
            $q = $pdo->prepare('SELECT * FROM kids WHERE id = ?'); $q->execute([(string)($in['kid'] ?? '')]);
            $kid = $q->fetch();
            if (!$kid) fail('That kid no longer exists.');
            $c = (int)($in['cents'] ?? 0);
            if ($c <= 0 || $c > 100000000) fail('Enter an amount above $0.');
            $date = valid_date($in['date'] ?? null) ? $in['date'] : today();
            $note = mb_substr(trim((string)($in['note'] ?? '')), 0, 80);
            $row = ['spend' => 0, 'save' => 0, 'share' => 0];
            if (($in['type'] ?? '') === 'deposit') {
                $row = split_cents($c, $kid);
                $type = 'deposit';
            } elseif (($in['type'] ?? '') === 'withdraw') {
                $jar = (string)($in['jar'] ?? '');
                if (!in_array($jar, JARS, true)) fail('Pick a jar.');
                $q = $pdo->prepare("SELECT COALESCE(SUM($jar),0) FROM txns WHERE kid = ? AND skipped = 0"); $q->execute([$kid['id']]);
                $bal = (int)$q->fetchColumn();
                if ($c > $bal) fail('Only $' . number_format($bal / 100, 2) . ' is in ' . ucfirst($jar) . '.');
                $row[$jar] = -$c;
                $type = 'withdraw';
            } else fail('Unknown entry type.');
            $pdo->prepare('INSERT INTO txns (id,kid,type,spend,save,share,note,date,ts,by_user) VALUES (?,?,?,?,?,?,?,?,?,?)')
                ->execute([new_id(), $kid['id'], $type, $row['spend'], $row['save'], $row['share'], $note, $date, (int)(microtime(true) * 1000), $me]);
            out(['ok' => true]);

        case 'deleteTxn':
            $q = $pdo->prepare('SELECT * FROM txns WHERE id = ?'); $q->execute([(string)($in['id'] ?? '')]);
            $t = $q->fetch();
            if (!$t) out(['ok' => true]);
            if ($t['type'] === 'opening') fail('Change opening balances with Edit.');
            if ((int)$t['auto']) $pdo->prepare('UPDATE txns SET skipped = 1 WHERE id = ?')->execute([$t['id']]); // so the schedule won't re-add it
            else $pdo->prepare('DELETE FROM txns WHERE id = ?')->execute([$t['id']]);
            out(['ok' => true]);
    }
    fail('Unknown action.', 404);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error_log('allowance ledger: ' . $e->getMessage());
    fail('Server error. Please try again.', 500);
}
