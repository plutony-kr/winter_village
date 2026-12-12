<?php
/**
 * 숙소 예약 API
 *   GET  ?action=info                 숙소별 최대 인원, 예약 접수 여부
 *   GET  ?action=booked&lodging=ID    이미 예약된 날짜 구간 (개인정보 없음)
 *   POST {action: create|lookup|cancel, ...}
 */
declare(strict_types=1);
require __DIR__ . '/_common.php';

const MAX_NIGHTS = 14;
const MAX_DAYS_AHEAD = 365;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    $action = $_GET['action'] ?? 'info';

    if ($action === 'info') {
        $lodgings = [];
        foreach (LODGINGS as $id => $lodging) {
            $lodgings[$id] = [
                'name' => $lodging['name'],
                'max_guests' => max_guests($id),
                'price' => $lodging['price'],
            ];
        }
        ok([
            'lodgings' => $lodgings,
            'booking_open' => booking_open(),
            'today' => today(),
            'max_nights' => MAX_NIGHTS,
            'last_date' => today('+' . MAX_DAYS_AHEAD . ' days'),
        ]);
    }

    if ($action === 'booked') {
        $lodging = lodging_id($_GET);
        $stmt = db()->prepare(
            "SELECT check_in, check_out FROM reservations
             WHERE lodging = ? AND status = 'confirmed' AND check_out > ?
             ORDER BY check_in"
        );
        $stmt->execute([$lodging, today()]);
        ok(['booked' => $stmt->fetchAll()]);
    }

    fail('알 수 없는 요청입니다.', 404);
}

$data = input();
switch (text($data, 'action')) {
    case 'create':
        create_reservation($data);
    case 'lookup':
        ok(['reservation' => present(find_reservation($data))]);
    case 'cancel':
        cancel_reservation($data);
    default:
        fail('알 수 없는 요청입니다.', 404);
}

function lodging_id(array $data): string
{
    $id = text($data, 'lodging');
    if (!isset(LODGINGS[$id])) {
        fail('숙소를 골라 주세요.');
    }
    return $id;
}

function parse_date(string $value): string
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    if ($date === false || $date->format('Y-m-d') !== $value) {
        fail('날짜를 확인해 주세요.');
    }
    return $value;
}

function phone_digits(array $data): string
{
    return (string) preg_replace('/\D/', '', text($data, 'phone'));
}

/** @return never */
function create_reservation(array $data): void
{
    if (!booking_open()) {
        fail('지금은 예약을 받지 않습니다.', 403);
    }

    $lodging = lodging_id($data);
    $checkIn = parse_date(text($data, 'check_in'));
    $checkOut = parse_date(text($data, 'check_out'));
    $guests = filter_var($data['guests'] ?? null, FILTER_VALIDATE_INT);
    $name = text($data, 'name');
    $phone = phone_digits($data);

    if ($checkIn < today()) {
        fail('지난 날짜는 예약할 수 없습니다.');
    }
    if ($checkOut <= $checkIn) {
        fail('퇴실일은 입실일보다 뒤여야 합니다.');
    }
    if ($checkIn > today('+' . MAX_DAYS_AHEAD . ' days')) {
        fail('입실일은 1년 안에서 골라 주세요.');
    }
    $nights = (new DateTimeImmutable($checkIn))->diff(new DateTimeImmutable($checkOut))->days;
    if ($nights > MAX_NIGHTS) {
        fail('한 번에 ' . MAX_NIGHTS . '박까지 예약할 수 있습니다.');
    }
    $max = max_guests($lodging);
    if ($guests === false || $guests < 1 || $guests > $max) {
        fail("인원은 1명부터 {$max}명까지입니다.");
    }
    if (length($name) < 1 || length($name) > 30) {
        fail('예약자 이름을 30자 이내로 입력해 주세요.');
    }
    if (!preg_match('/^01\d{8,9}$/', $phone)) {
        fail('휴대폰 번호를 확인해 주세요.');
    }
    if (($data['agree'] ?? false) !== true) {
        fail('개인정보 수집에 동의해 주세요.');
    }

    purge_old_reservations();
    $pdo = db();
    $visitor = visitor_hash();

    $pdo->beginTransaction();
    // 예약 접수를 한 줄로 세워, 동시에 신청해도 같은 날짜가 두 번 잡히지 않게 한다
    $pdo->query('SELECT pg_advisory_xact_lock(724002)');

    $stmt = $pdo->prepare(
        "SELECT count(*) FILTER (WHERE ip_hash = ?), count(*)
         FROM reservations WHERE created_at > now() - interval '1 hour'"
    );
    $stmt->execute([$visitor]);
    [$mine, $all] = $stmt->fetch(PDO::FETCH_NUM);
    if ($mine >= 5 || $all >= 30) {
        $pdo->rollBack();
        fail('짧은 시간에 예약이 너무 많습니다. 잠시 후 다시 시도해 주세요.', 429);
    }

    $stmt = $pdo->prepare(
        "SELECT 1 FROM reservations
         WHERE lodging = ? AND status = 'confirmed' AND check_in < ? AND check_out > ?"
    );
    $stmt->execute([$lodging, $checkOut, $checkIn]);
    if ($stmt->fetchColumn() !== false) {
        $pdo->rollBack();
        fail('그 날짜에는 이미 예약이 있습니다. 다른 날짜를 골라 주세요.', 409);
    }

    $code = new_code($pdo);
    $pdo->prepare(
        'INSERT INTO reservations (code, lodging, check_in, check_out, guests, name, phone, ip_hash)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([$code, $lodging, $checkIn, $checkOut, $guests, $name, $phone, $visitor]);
    $pdo->commit();

    ok(['reservation' => present(find_reservation(['code' => $code, 'phone' => $phone]))]);
}

/** 헷갈리는 글자(0·O, 1·I)를 뺀 8자리 예약번호 */
function new_code(PDO $pdo): string
{
    $letters = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $exists = $pdo->prepare('SELECT 1 FROM reservations WHERE code = ?');
    do {
        $code = '';
        for ($i = 0; $i < 8; $i++) {
            $code .= $letters[random_int(0, strlen($letters) - 1)];
        }
        $exists->execute([$code]);
    } while ($exists->fetchColumn() !== false);
    return $code;
}

/** 예약번호와 휴대폰 번호가 모두 맞는 예약을 찾는다. */
function find_reservation(array $data): array
{
    $code = strtoupper(text($data, 'code'));
    $phone = phone_digits($data);
    if ($code === '' || $phone === '') {
        fail('예약번호와 휴대폰 번호를 입력해 주세요.');
    }
    $stmt = db()->prepare('SELECT * FROM reservations WHERE code = ? AND phone = ?');
    $stmt->execute([$code, $phone]);
    $row = $stmt->fetch();
    if ($row === false) {
        fail('일치하는 예약이 없습니다.', 404);
    }
    return $row;
}

function present(array $row): array
{
    return [
        'code' => $row['code'],
        'lodging_name' => LODGINGS[$row['lodging']]['name'] ?? $row['lodging'],
        'check_in' => $row['check_in'],
        'check_out' => $row['check_out'],
        'guests' => (int) $row['guests'],
        'total_price' => total_price($row['lodging'], $row['check_in'], $row['check_out']),
        'name' => $row['name'],
        'status' => $row['status'],
        'cancellable' => $row['status'] === 'confirmed' && $row['check_in'] > today(),
    ];
}

/** @return never */
function cancel_reservation(array $data): void
{
    $row = find_reservation($data);
    if ($row['status'] !== 'confirmed') {
        fail('이미 취소된 예약입니다.', 409);
    }
    if ($row['check_in'] <= today()) {
        fail('취소는 입실일 전날까지만 할 수 있습니다.', 409);
    }
    db()->prepare("UPDATE reservations SET status = 'cancelled', cancelled_at = now() WHERE id = ?")
        ->execute([$row['id']]);
    ok(['reservation' => present(find_reservation($data))]);
}
