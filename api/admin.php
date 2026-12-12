<?php
/**
 * 관리자 API
 *   GET  ?action=me|reservations|guestbook|settings
 *   POST {action: login|logout|cancel_reservation|set_hidden|delete_entry|regenerate|save_settings}
 * login 말고는 모두 로그인한 세션에서만 동작한다.
 */
declare(strict_types=1);
require __DIR__ . '/_common.php';
require __DIR__ . '/_winter.php';

const MAX_FAILS = 5;          // 같은 방문자의 연속 실패 허용 횟수
const MAX_FAILS_TOTAL = 30;   // 주소를 바꿔 가며 시도하는 것까지 막는 전체 한도
const LOCK_SECONDS = 600;
const SESSION_SECONDS = 7200; // 이 시간 동안 사용이 없으면 로그아웃

$https = ($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
session_name('winter_admin');
session_set_cookie_params(['path' => '/', 'httponly' => true, 'secure' => $https, 'samesite' => 'Strict']);
ini_set('session.use_strict_mode', '1');
session_start();

if (!empty($_SESSION['admin']) && time() - ($_SESSION['seen'] ?? 0) > SESSION_SECONDS) {
    $_SESSION = [];
}
$loggedIn = !empty($_SESSION['admin']);
if ($loggedIn) {
    $_SESSION['seen'] = time();
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    $action = $_GET['action'] ?? 'me';
    if ($action === 'me') {
        ok(['logged_in' => $loggedIn]);
    }
    require_login($loggedIn);
    switch ($action) {
        case 'reservations':
            list_reservations();
        case 'guestbook':
            list_entries();
        case 'settings':
            show_settings();
        default:
            fail('알 수 없는 요청입니다.', 404);
    }
}

$data = input();
$action = text($data, 'action');
if ($action === 'login') {
    login($data);
}
require_login($loggedIn);

switch ($action) {
    case 'logout':
        $_SESSION = [];
        session_destroy();
        ok();
    case 'cancel_reservation':
        $stmt = db()->prepare(
            "UPDATE reservations SET status = 'cancelled', cancelled_at = now()
             WHERE id = ? AND status = 'confirmed'"
        );
        $stmt->execute([id_of($data)]);
        $stmt->rowCount() ? ok() : fail('취소할 수 있는 예약이 없습니다.', 404);
    case 'set_hidden':
        $stmt = db()->prepare('UPDATE guestbook SET is_hidden = ? WHERE id = ?');
        $stmt->execute([($data['hidden'] ?? false) === true ? 't' : 'f', id_of($data)]);
        $stmt->rowCount() ? ok() : fail('글을 찾을 수 없습니다.', 404);
    case 'delete_entry':
        $stmt = db()->prepare('DELETE FROM guestbook WHERE id = ?');
        $stmt->execute([id_of($data)]);
        $stmt->rowCount() ? ok() : fail('글을 찾을 수 없습니다.', 404);
    case 'regenerate':
        regenerate(id_of($data));
    case 'save_settings':
        save_settings($data);
    default:
        fail('알 수 없는 요청입니다.', 404);
}

function require_login(bool $loggedIn): void
{
    if (!$loggedIn) {
        fail('로그인이 필요합니다.', 401);
    }
}

function id_of(array $data): int
{
    $id = filter_var($data['id'] ?? null, FILTER_VALIDATE_INT);
    if ($id === false) {
        fail('대상을 찾을 수 없습니다.', 404);
    }
    return $id;
}

/** 실패 기록을 읽는다. 잠금 시간이 지났으면 0으로 본다. */
function fails(string $key): array
{
    $record = json_decode(setting($key), true);
    if (!is_array($record) || time() - ($record['at'] ?? 0) > LOCK_SECONDS) {
        return ['count' => 0, 'at' => 0];
    }
    return $record;
}

/** @return never */
function login(array $data): void
{
    $password = env('ADMIN_PASSWORD');
    if ($password === '') {
        fail('관리자 비밀번호가 아직 설정되지 않았습니다.', 503);
    }

    $mineKey = 'login_fail:' . visitor_hash();
    $pdo = db();
    // 시도를 한 줄로 세워, 한꺼번에 여러 번 보내 횟수 제한을 피하지 못하게 한다
    $pdo->beginTransaction();
    $pdo->query('SELECT pg_advisory_xact_lock(724004)');
    $mine = fails($mineKey);
    $total = fails('login_fail_total');
    if ($mine['count'] >= MAX_FAILS || $total['count'] >= MAX_FAILS_TOTAL) {
        $pdo->rollBack();
        fail('로그인 실패가 많아 10분간 막혔습니다.', 429);
    }

    $given = $data['password'] ?? '';
    if (!is_string($given) || !hash_equals($password, $given)) {
        save_setting($mineKey, (string) json_encode(['count' => $mine['count'] + 1, 'at' => time()]));
        save_setting('login_fail_total', (string) json_encode(['count' => $total['count'] + 1, 'at' => time()]));
        $pdo->commit();
        fail('비밀번호가 맞지 않습니다.', 401);
    }

    $pdo->prepare('DELETE FROM settings WHERE key = ?')->execute([$mineKey]);
    $pdo->commit();
    session_regenerate_id(true);
    $_SESSION = ['admin' => true, 'seen' => time()];
    ok();
}

/** @return never */
function list_reservations(): void
{
    purge_old_reservations();
    $rows = db()->query(
        'SELECT id, code, lodging, check_in, check_out, guests, name, phone, status
         FROM reservations ORDER BY check_in DESC, id DESC LIMIT 500'
    )->fetchAll();
    foreach ($rows as &$row) {
        $row['lodging_name'] = LODGINGS[$row['lodging']]['name'] ?? $row['lodging'];
        $row['total_price'] = total_price($row['lodging'], $row['check_in'], $row['check_out']);
    }
    unset($row);
    ok(['reservations' => $rows, 'today' => today()]);
}

/** @return never */
function list_entries(): void
{
    $rows = db()->query(
        "SELECT id, nickname, message, ai_reply, ai_model, reply_status, is_hidden,
                to_char(created_at AT TIME ZONE 'Asia/Seoul', 'YYYY.MM.DD HH24:MI') AS created_at
         FROM guestbook ORDER BY id DESC LIMIT 200"
    )->fetchAll();
    ok(['entries' => $rows]);
}

/** @return never */
function regenerate(int $id): void
{
    $stmt = db()->prepare("UPDATE guestbook SET reply_status = 'working' WHERE id = ? RETURNING nickname, message");
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    $stmt = null;
    if ($row === false) {
        fail('글을 찾을 수 없습니다.', 404);
    }
    session_write_close(); // AI를 기다리는 동안 다른 관리 작업이 멈추지 않게 한다

    if (!write_reply($id, $row['nickname'], $row['message'])) {
        fail('AI 답글을 만들지 못했습니다. 잠시 후 다시 시도해 주세요.', 502);
    }
    ok();
}

/** @return never */
function show_settings(): void
{
    $lodgings = [];
    foreach (LODGINGS as $id => $lodging) {
        $lodgings[$id] = ['name' => $lodging['name'], 'max_guests' => max_guests($id)];
    }
    ok(['booking_open' => booking_open(), 'lodgings' => $lodgings]);
}

/** @return never */
function save_settings(array $data): void
{
    $max = [];
    foreach (LODGINGS as $id => $lodging) {
        $value = filter_var($data['max_guests'][$id] ?? null, FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => 20]]);
        if ($value === false) {
            fail($lodging['name'] . '의 최대 인원은 1~20명으로 입력해 주세요.');
        }
        $max[$id] = $value;
    }
    save_setting('booking_open', ($data['booking_open'] ?? false) === true ? '1' : '0');
    foreach ($max as $id => $value) {
        save_setting('max_guests_' . $id, (string) $value);
    }
    ok();
}
