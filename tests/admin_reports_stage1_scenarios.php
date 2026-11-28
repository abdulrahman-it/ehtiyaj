<?php
/** Stage 1 tests for admin/reports.php: 8-column table, reporter/reported derivation, multi-field search, date/status filters, and pagination. */
$root = __DIR__ . '/../Ehtiya/htdocs/';
$repSrc = file_get_contents($root . 'admin/reports.php');
$bootSrc = file_get_contents($root . 'includes/bootstrap.php');
require_once $root . 'admin/includes/navigation.php';

function checkRep(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    echo 'PASS: ' . $label . "\n";
}
function partRep(string $s, string $a, string $b): string {
    $i = strpos($s, $a);
    $j = $i === false ? false : strpos($s, $b, $i);
    if ($i === false || $j === false) throw new RuntimeException('Missing marker: ' . $a);
    return substr($s, $i, $j - $i);
}
function input_string(string $k, string $src = 'post', string $default = ''): string {
    return isset($_GET[$k]) && is_string($_GET[$k]) ? $_GET[$k] : $default;
}
function app_url(string $p): string { return '/' . ltrim($p, '/'); }
function e($x): string { return htmlspecialchars((string)$x, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
eval(partRep($bootSrc, 'function pagination_state(', '/** Internal link helper'));

$cfg = @include 'C:/xampp/ehtiyaj-private.php';
$pdo = new PDO(
    'mysql:host=' . $cfg['DB_HOST'] . ';dbname=' . $cfg['DB_NAME'] . ';charset=utf8mb4',
    $cfg['DB_USER'],
    $cfg['DB_PASS'] ?? '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

$logicBlock = partRep($repSrc, '$reportStatus = admin_filter_input', "header_ui('البلاغات');");

// 1. Live DB unfiltered query & reporter/reported participant verification
$_GET = [];
eval($logicBlock);
checkRep(!$loadError && count($rows) > 0, 'live DB reports query returns rows');
foreach ($rows as $row) {
    $verifyStmt = $pdo->prepare('SELECT c.owner_id, c.helper_id, uo.full_name AS owner_name, uh.full_name AS helper_name FROM conversations c JOIN users uo ON uo.id=c.owner_id JOIN users uh ON uh.id=c.helper_id WHERE c.id=?');
    $verifyStmt->execute([(int)$row['cid']]);
    $conv = $verifyStmt->fetch();
    $expectedReported = ((int)$conv['owner_id'] === (int)$row['reporter_id']) ? $conv['helper_name'] : $conv['owner_name'];
    $expectedReporter = ((int)$conv['owner_id'] === (int)$row['reporter_id']) ? $conv['owner_name'] : $conv['helper_name'];
    checkRep($row['full_name'] === $expectedReporter, 'reporter full_name matches conversation participant for report #' . $row['id']);
    checkRep($row['reported_name'] === $expectedReported, 'reported_name matches opposite participant for report #' . $row['id']);
    checkRep(!empty($row['title']) && (int)$row['cid'] > 0 && !empty($row['created_at']), 'report #' . $row['id'] . ' includes title, cid, and created_at');
}

$sample = $rows[0];

// 2. Search by reporter name, reported name, request title, reason, and conversation ID
$_GET = ['q' => $sample['full_name']];
eval($logicBlock);
checkRep(count($rows) >= 1 && in_array((int)$sample['id'], array_map('intval', array_column($rows, 'id')), true), 'search by reporter name finds report');

$_GET = ['q' => $sample['reported_name']];
eval($logicBlock);
checkRep(count($rows) >= 1 && in_array((int)$sample['id'], array_map('intval', array_column($rows, 'id')), true), 'search by reported student name finds report');

$_GET = ['q' => $sample['title']];
eval($logicBlock);
checkRep(count($rows) >= 1 && in_array((int)$sample['id'], array_map('intval', array_column($rows, 'id')), true), 'search by request title finds report');

$_GET = ['q' => mb_substr((string)$sample['reason'], 0, 8)];
eval($logicBlock);
checkRep(count($rows) >= 1 && in_array((int)$sample['id'], array_map('intval', array_column($rows, 'id')), true), 'search by reason finds report');

$_GET = ['q' => '#' . (int)$sample['cid']];
eval($logicBlock);
checkRep(count($rows) >= 1 && (int)$rows[0]['cid'] === (int)$sample['cid'], 'search by #conversation_id finds exact conversation');

// 3. Combined filters + invalid date handling
$sampleDate = substr((string)$sample['created_at'], 0, 10);
$_GET = ['q' => $sample['full_name'], 'report_status' => $sample['status'], 'date_from' => $sampleDate, 'date_to' => $sampleDate, 'per_page' => '10'];
eval($logicBlock);
checkRep(!$loadError && count($rows) >= 1 && $pagination['per_page'] === 10, 'combined search, status, date range, and per_page succeed');

$_GET = ['date_from' => '2026-99-99', 'date_to' => 'not-a-date'];
eval($logicBlock);
checkRep($dateFrom === '' && $dateTo === '' && !$loadError, 'invalid date_from and date_to ignored safely');

// 4. Static checks for 8 columns, reset button, security, and no sensitive fields
foreach (['المبلّغ', 'المبلّغ عنه', 'عنوان الطلب', 'المحادثة', 'سبب البلاغ', 'تاريخ التقديم', 'الحالة', 'مراجعة'] as $col) {
    checkRep(str_contains($repSrc, $col), 'table header/action contains ' . $col);
}
checkRep(str_contains($repSrc, 'admin-reports-table') && str_contains($repSrc, '<colgroup>'), 'table uses fixed colgroup layout');
checkRep(str_contains($repSrc, "need_role('admin');") && str_contains($repSrc, 'is_string($_GET[\'q\'])'), 'admin guard and non-scalar q guard present');
checkRep(!str_contains($repSrc, 'password_hash') && !str_contains($repSrc, 'u.email') && !str_contains($repSrc, 'u.phone'), 'no sensitive student fields exposed');

echo "PASS: all Stage 1 reports scenarios completed\n";
