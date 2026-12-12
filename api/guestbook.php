<?php
/**
 * 방명록 API
 *   GET                          공개 글 최신 50개
 *   POST {action: create}        글 저장
 *   POST {action: reply, id}     윈터 답글 만들기 (글마다 한 번)
 */
declare(strict_types=1);
require __DIR__ . '/_common.php';
require __DIR__ . '/_winter.php';

const COLUMNS = 'id, nickname, message, ai_reply, reply_status, created_at';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    $rows = db()->query(
        'SELECT ' . COLUMNS . ' FROM guestbook WHERE NOT is_hidden ORDER BY id DESC LIMIT 50'
    )->fetchAll();
    ok(['entries' => array_map('present', $rows)]);
}

$data = input();
switch (text($data, 'action')) {
    case 'create':
        create_entry($data);
    case 'reply':
        reply_entry($data);
    default:
        fail('알 수 없는 요청입니다.', 404);
}

function present(array $row): array
{
    return [
        'id' => (int) $row['id'],
        'nickname' => $row['nickname'],
        'message' => $row['message'],
        'reply' => $row['ai_reply'],
        'reply_status' => $row['reply_status'],
        'created_at' => (new DateTimeImmutable($row['created_at']))
            ->setTimezone(new DateTimeZone('Asia/Seoul'))->format('Y.m.d H:i'),
    ];
}

function entry(int $id): array
{
    $stmt = db()->prepare('SELECT ' . COLUMNS . ' FROM guestbook WHERE id = ? AND NOT is_hidden');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if ($row === false) {
        fail('글을 찾을 수 없습니다.', 404);
    }
    return present($row);
}

/** @return never */
function create_entry(array $data): void
{
    $nickname = text($data, 'nickname');
    $message = text($data, 'message');
    if (length($nickname) < 1 || length($nickname) > 20) {
        fail('닉네임을 20자 이내로 입력해 주세요.');
    }
    if (length($message) < 1 || length($message) > 500) {
        fail('내용을 500자 이내로 입력해 주세요.');
    }

    $pdo = db();
    $visitor = visitor_hash();
    $pdo->beginTransaction();
    $pdo->query('SELECT pg_advisory_xact_lock(724003)');

    // 같은 방문자는 1분에 1건, 전체는 10분에 30건까지 (무료 AI 사용량 보호)
    $stmt = $pdo->prepare(
        "SELECT count(*) FILTER (WHERE ip_hash = ? AND created_at > now() - interval '1 minute'), count(*)
         FROM guestbook WHERE created_at > now() - interval '10 minutes'"
    );
    $stmt->execute([$visitor]);
    [$mine, $all] = $stmt->fetch(PDO::FETCH_NUM);
    if ($mine >= 1) {
        $pdo->rollBack();
        fail('글은 1분에 한 번만 남길 수 있습니다.', 429);
    }
    if ($all >= 30) {
        $pdo->rollBack();
        fail('지금은 글이 많이 몰리고 있습니다. 잠시 후 다시 시도해 주세요.', 429);
    }

    $stmt = $pdo->prepare('INSERT INTO guestbook (nickname, message, ip_hash) VALUES (?, ?, ?) RETURNING id');
    $stmt->execute([$nickname, $message, $visitor]);
    $id = (int) $stmt->fetchColumn();
    $pdo->commit();

    ok(['entry' => entry($id)]);
}

/** @return never */
function reply_entry(array $data): void
{
    $id = filter_var($data['id'] ?? null, FILTER_VALIDATE_INT);
    if ($id === false) {
        fail('글을 찾을 수 없습니다.', 404);
    }
    // 'pending'인 글만 한 번 가져간다. 다시 만들기는 관리자만 할 수 있다.
    $stmt = db()->prepare(
        "UPDATE guestbook SET reply_status = 'working'
         WHERE id = ? AND reply_status = 'pending' AND NOT is_hidden
         RETURNING nickname, message"
    );
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    $stmt = null;
    if ($row !== false) {
        write_reply($id, $row['nickname'], $row['message']);
    }
    ok(['entry' => entry($id)]);
}
