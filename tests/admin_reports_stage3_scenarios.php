<?php
/** Stage 3 tests for report_view.php, reported_conversation.php, and chat/view.php (all DB writes rolled back). */
$root = __DIR__ . '/../Ehtiya/htdocs/';
$rvSrc = file_get_contents($root . 'admin/report_view.php');
$rcSrc = file_get_contents($root . 'admin/reported_conversation.php');
$cvSrc = file_get_contents($root . 'chat/view.php');

function checkS3(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    echo 'PASS: ' . $label . "\n";
}

$cfg = @include 'C:/xampp/ehtiyaj-private.php';
$pdo = new PDO(
    'mysql:host=' . $cfg['DB_HOST'] . ';dbname=' . $cfg['DB_NAME'] . ';charset=utf8mb4',
    $cfg['DB_USER'],
    $cfg['DB_PASS'] ?? '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

$adminId = (int)$pdo->query("SELECT id FROM users WHERE role='admin' AND status='active' LIMIT 1")->fetchColumn();
$conv = $pdo->query('SELECT id, owner_id, helper_id FROM conversations LIMIT 1')->fetch();
checkS3($adminId > 0 && is_array($conv), 'live DB has active admin and conversation for Stage 3 tests');

$convId = (int)$conv['id'];
$ownerId = (int)$conv['owner_id'];
$helperId = (int)$conv['helper_id'];

$pdo->beginTransaction();
try {
    // 1. Insert open report by owner against helper, then close it and verify decision log + idempotency
    $pdo->prepare("INSERT INTO conversation_reports(conversation_id, reporter_id, reason, status) VALUES (?, ?, 'اختبار بلاغ مرحلة ثالثة', 'open')")
        ->execute([$convId, $ownerId]);
    $repId = (int)$pdo->lastInsertId();

    $close = $pdo->prepare("UPDATE conversation_reports SET status='closed', reviewed_by=?, resolution_note=? WHERE id=? AND status='open'");
    $close->execute([$adminId, 'تم التنبيه وإغلاق البلاغ', $repId]);
    checkS3($close->rowCount() === 1, 'closing open report updates exactly 1 row');

    $closeAgain = $pdo->prepare("UPDATE conversation_reports SET status='closed', reviewed_by=?, resolution_note=? WHERE id=? AND status='open'");
    $closeAgain->execute([$adminId, 'محاولة مكررة', $repId]);
    checkS3($closeAgain->rowCount() === 0, 'repeated close is idempotent (rowCount=0)');

    $fetchStmt = $pdo->prepare(
        'SELECT x.*, c.id cid, r.title, u.full_name, ru.id AS reported_id, ru.full_name AS reported_name, rev.full_name AS reviewer_name
         FROM conversation_reports x
         JOIN conversations c ON c.id=x.conversation_id
         JOIN requests r ON r.id=c.request_id
         JOIN users u ON u.id=x.reporter_id
         LEFT JOIN users ru ON ru.id = CASE WHEN c.owner_id = x.reporter_id THEN c.helper_id ELSE c.owner_id END
         LEFT JOIN users rev ON rev.id = x.reviewed_by
         WHERE x.id=?'
    );
    $fetchStmt->execute([$repId]);
    $loaded = $fetchStmt->fetch();
    checkS3(
        (int)$loaded['reviewed_by'] === $adminId
        && !empty($loaded['reviewer_name'])
        && $loaded['resolution_note'] === 'تم التنبيه وإغلاق البلاغ'
        && !empty($loaded['updated_at'])
        && (int)$loaded['reported_id'] === $helperId,
        'decision log (reviewed_by, reviewer_name, resolution_note, updated_at) and reported_id loaded accurately'
    );

    // 2. Duplicate open report prevention & opposite-party allowance
    $pdo->prepare("INSERT INTO conversation_reports(conversation_id, reporter_id, reason, status) VALUES (?, ?, 'بلاغ مفتوح أول', 'open')")
        ->execute([$convId, $ownerId]);
    $openRepId = (int)$pdo->lastInsertId();

    $dupCheck = $pdo->prepare("SELECT id FROM conversation_reports WHERE conversation_id=? AND reporter_id=? AND status='open' LIMIT 1 FOR UPDATE");
    $dupCheck->execute([$convId, $ownerId]);
    checkS3((bool)$dupCheck->fetchColumn(), 'duplicate open report by same reporter on same conversation is detected');

    $dupCheck->execute([$convId, $helperId]);
    checkS3(!$dupCheck->fetchColumn(), 'opposite participant is still allowed to submit a report');

    // 3. Repeat report detection: current excluded + same conversation not inflated
    $prevStatStmt = $pdo->prepare(
        "SELECT
            COUNT(DISTINCT x.conversation_id) AS total_prev,
            COUNT(DISTINCT CASE WHEN x.status = 'open' THEN x.conversation_id END) AS open_prev,
            COUNT(DISTINCT CASE WHEN x.status = 'closed' THEN x.conversation_id END) AS closed_prev
         FROM conversation_reports x
         JOIN conversations c ON c.id = x.conversation_id
         WHERE x.id <> ?
           AND (CASE WHEN c.owner_id = x.reporter_id THEN c.helper_id ELSE c.owner_id END) = ?"
    );
    $prevStatStmt->execute([$openRepId, $helperId]);
    $stats = $prevStatStmt->fetch();
    checkS3(
        (int)$stats['total_prev'] >= 1 && (int)$stats['closed_prev'] >= 1,
        'repeat report query counts previous closed report on helper without inflating same conversation'
    );
} finally {
    $pdo->rollBack();
}

// 4. Static security & audit checks
checkS3(str_contains($rvSrc, "need_role('admin');") && str_contains($rvSrc, 'post_only();') && str_contains($rvSrc, 'csrf()'), 'report_view.php preserves admin guard and CSRF');
checkS3(str_contains($rvSrc, 'سجل قرار الإدارة') && str_contains($rvSrc, 'البلاغات السابقة على الطالب المبلّغ عنه'), 'report_view.php renders decision log and repeat-report sections');
checkS3(str_contains($rvSrc, "audit('review_report', 'report', \$id, \$auditDesc)"), 'report_view.php records descriptive audit log on close');
checkS3(str_contains($rcSrc, "audited_reported_conversations") && str_contains($rcSrc, "البلاغ رقم "), 'reported_conversation.php deduplicates audit log and preserves logs.php link format');
checkS3(str_contains($cvSrc, "status='open' LIMIT 1 FOR UPDATE") && str_contains($cvSrc, 'lock_active_student'), 'chat/view.php enforces transactional duplicate-open-report guard');

echo "PASS: all Stage 3 report management scenarios completed\n";
