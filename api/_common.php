<?php
/**
 * 세 API가 함께 쓰는 코드: 응답, 입력, DB 연결, 설정.
 * 비밀값은 모두 환경변수에서만 읽는다.
 */
declare(strict_types=1);

// price는 1박 요금(원). index.html · reserve.html · reviews.html에도 적혀 있다.
const LODGINGS = [
    'pension'  => ['name' => '눈 쌓인 산 속 펜션', 'max_guests' => 6, 'price' => 300000],
    'cabin'    => ['name' => '노을 오두막 스테이', 'max_guests' => 4, 'price' => 200000],
    'glamping' => ['name' => '숲 글램핑',          'max_guests' => 4, 'price' => 150000],
];
const RETENTION_DAYS = 30; // 퇴실 후 예약자 정보를 지우는 기간

ini_set('display_errors', '0'); // 오류 내용(DB 접속값 등)이 화면에 나가지 않게 한다

set_exception_handler(function (Throwable $e): void {
    error_log('[winter_village] ' . get_class($e) . ': ' . $e->getMessage());
    fail('서버에서 문제가 생겼습니다. 잠시 후 다시 시도해 주세요.', 500);
});

function env(string $name): string
{
    $value = getenv($name);
    if ($value === false || $value === '') {
        $value = $_ENV[$name] ?? $_SERVER[$name] ?? '';
    }
    return (string) $value;
}

/** @return never */
function respond(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/** @return never */
function ok(array $data = []): void
{
    respond(['ok' => true] + $data);
}

/** @return never */
function fail(string $message, int $status = 400): void
{
    respond(['ok' => false, 'error' => $message], $status);
}

/**
 * POST 본문(JSON)을 읽는다. JSON 형식만 받으므로
 * 다른 사이트의 HTML 폼으로는 요청을 보낼 수 없다.
 */
function input(): array
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        fail('허용되지 않는 요청입니다.', 405);
    }
    if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) {
        fail('JSON 형식으로 보내 주세요.', 415);
    }
    $data = json_decode((string) file_get_contents('php://input', false, null, 0, 10000), true);
    if (!is_array($data)) {
        fail('요청 내용을 읽을 수 없습니다.');
    }
    return $data;
}

/** 문자열 항목을 앞뒤 공백 없이 꺼낸다. 문자열이 아니면 빈 문자열. */
function text(array $data, string $key): string
{
    $value = $data[$key] ?? '';
    return is_string($value) ? trim(str_replace("\0", '', $value)) : '';
}

/** 글자 수 (mbstring 확장 없이 UTF-8 기준) */
function length(string $value): int
{
    $count = preg_match_all('/./us', $value);
    return $count === false ? PHP_INT_MAX : $count;
}

/** UTF-8 문자열을 최대 글자 수까지 자른다. */
function cut(string $value, int $max): string
{
    return preg_match('/^.{0,' . $max . '}/us', $value, $m) ? $m[0] : '';
}

/** 도배 방지용 방문자 식별값. IP 원문은 저장하지 않는다. */
function visitor_hash(): string
{
    $forwarded = trim(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '')[0]);
    $ip = $forwarded !== '' ? $forwarded : ($_SERVER['REMOTE_ADDR'] ?? '');
    return hash('sha256', $ip . '|' . env('DB_PASSWORD'));
}

/** 한국 시간 기준 날짜 (offset: '+1 day' 같은 상대값) */
function today(string $offset = 'now'): string
{
    return (new DateTimeImmutable($offset, new DateTimeZone('Asia/Seoul')))->format('Y-m-d');
}

/** DB 연결. $close=true면 연결을 닫는다(오래 걸리는 외부 호출 전에 사용). */
function db(bool $close = false): ?PDO
{
    static $pdo = null;
    if ($close) {
        $pdo = null;
        return null;
    }
    if ($pdo === null) {
        $pdo = new PDO(
            sprintf('pgsql:host=%s;port=%s;dbname=%s', env('DB_HOST'), env('DB_PORT') ?: '5432', env('DB_NAME')),
            env('DB_USER'),
            env('DB_PASSWORD'),
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]
        );
        create_tables($pdo);
    }
    return $pdo;
}

/** 표가 없으면 만든다. */
function create_tables(PDO $pdo): void
{
    if ($pdo->query("SELECT to_regclass('settings')")->fetchColumn() !== null) {
        return;
    }
    $pdo->beginTransaction();
    $pdo->query('SELECT pg_advisory_xact_lock(724001)'); // 동시에 두 번 만들지 않게 한다
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS guestbook (
            id           SERIAL PRIMARY KEY,
            nickname     VARCHAR(20)  NOT NULL,
            message      VARCHAR(500) NOT NULL,
            ai_reply     TEXT,
            ai_model     VARCHAR(100),
            reply_status VARCHAR(10)  NOT NULL DEFAULT 'pending',
            is_hidden    BOOLEAN      NOT NULL DEFAULT FALSE,
            ip_hash      CHAR(64)     NOT NULL,
            created_at   TIMESTAMPTZ  NOT NULL DEFAULT now()
        );
        CREATE TABLE IF NOT EXISTS reservations (
            id           SERIAL PRIMARY KEY,
            code         VARCHAR(12) NOT NULL UNIQUE,
            lodging      VARCHAR(20) NOT NULL,
            check_in     DATE        NOT NULL,
            check_out    DATE        NOT NULL,
            guests       INTEGER     NOT NULL,
            name         VARCHAR(30) NOT NULL,
            phone        VARCHAR(11) NOT NULL,
            status       VARCHAR(10) NOT NULL DEFAULT 'confirmed',
            ip_hash      CHAR(64)    NOT NULL,
            created_at   TIMESTAMPTZ NOT NULL DEFAULT now(),
            cancelled_at TIMESTAMPTZ,
            CHECK (check_out > check_in)
        );
        CREATE TABLE IF NOT EXISTS settings (
            key        VARCHAR(100) PRIMARY KEY,
            value      TEXT         NOT NULL,
            updated_at TIMESTAMPTZ  NOT NULL DEFAULT now()
        );
    ");
    $pdo->commit();
}

function setting(string $key, string $default = ''): string
{
    $stmt = db()->prepare('SELECT value FROM settings WHERE key = ?');
    $stmt->execute([$key]);
    $value = $stmt->fetchColumn();
    return $value === false ? $default : (string) $value;
}

function save_setting(string $key, string $value): void
{
    db()->prepare(
        'INSERT INTO settings (key, value) VALUES (?, ?)
         ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = now()'
    )->execute([$key, $value]);
}

function booking_open(): bool
{
    return setting('booking_open', '1') === '1';
}

function max_guests(string $lodging): int
{
    return (int) setting('max_guests_' . $lodging, (string) LODGINGS[$lodging]['max_guests']);
}

/** 숙박 요금 합계: 박 수 × 1박 요금 */
function total_price(string $lodging, string $checkIn, string $checkOut): int
{
    $nights = (new DateTimeImmutable($checkIn))->diff(new DateTimeImmutable($checkOut))->days;
    return $nights * (LODGINGS[$lodging]['price'] ?? 0);
}

/** 보관 기간이 지난 예약을 지운다. */
function purge_old_reservations(): void
{
    db()->prepare('DELETE FROM reservations WHERE check_out < ?')
        ->execute([today('-' . RETENTION_DAYS . ' days')]);
}
