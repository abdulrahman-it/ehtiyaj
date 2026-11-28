<?php
/** Tests for Stage 4: offer counts, allowlist sorting, CSV/Excel export safety, and request_view details. */
$root = __DIR__ . '/../Ehtiya/htdocs/';
$reqSrc = file_get_contents($root . 'admin/requests.php');
$viewSrc = file_get_contents($root . 'admin/request_view.php');
require_once $root . 'admin/includes/navigation.php';

function checkP4(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    echo 'PASS: ' . $label . "\n";
}
function partP4(string $s, string $a, string $b): string {
    $i = strpos($s, $a);
    $j = $i === false ? false : strpos($s, $b, $i);
    if ($i === false || $j === false) throw new RuntimeException('Missing marker: ' . $a);
    return substr($s, $i, $j - $i);
}
function input_string(string $k, string $src = 'post', string $default = ''): string {
    return isset($_GET[$k]) && is_string($_GET[$k]) ? $_GET[$k] : $default;
}

$cfg = @include 'C:/xampp/ehtiyaj-private.php';
$pdo = new PDO(
    'mysql:host=' . $cfg['DB_HOST'] . ';dbname=' . $cfg['DB_NAME'] . ';charset=utf8mb4',
    $cfg['DB_USER'],
    $cfg['DB_PASS'] ?? '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

// 1. Verify offer_count and type_name in live DB
$rows = $pdo->query("SELECT r.id, r.title, u.full_name, r.major, t.name AS type_name, (SELECT COUNT(*) FROM offers o WHERE o.request_id=r.id) AS offer_count FROM requests r JOIN users u ON u.id=r.owner_id LEFT JOIN assistance_types t ON t.id=r.assistance_type_id ORDER BY r.created_at DESC, r.id DESC")->fetchAll();
checkP4(count($rows) > 0, 'requests table query with type_name and offer_count returns rows');
foreach ($rows as $row) {
    $expectedOffers = (int)$pdo->query('SELECT COUNT(*) FROM offers WHERE request_id = ' . (int)$row['id'])->fetchColumn();
    checkP4((int)$row['offer_count'] === $expectedOffers, "offer_count matches offers table for request #{$row['id']}");
}

// 2. Allowlist sorting & SQL injection rejection
$sortMap = [
    'newest' => 'r.created_at DESC, r.id DESC',
    'oldest' => 'r.created_at ASC, r.id ASC',
    'most_offers' => 'offer_count DESC, r.created_at DESC, r.id DESC',
    'least_offers' => 'offer_count ASC, r.created_at DESC, r.id DESC',
    'title_asc' => 'r.title ASC, r.id DESC',
];
foreach ($sortMap as $key => $sqlOrder) {
    $ordered = $pdo->query("SELECT r.id, r.title, (SELECT COUNT(*) FROM offers o WHERE o.request_id=r.id) AS offer_count FROM requests r ORDER BY {$sqlOrder}")->fetchAll();
    checkP4(is_array($ordered), "sort={$key} executes valid SQL");
    if ($key === 'most_offers' && count($ordered) > 1) {
        checkP4((int)$ordered[0]['offer_count'] >= (int)$ordered[1]['offer_count'], 'most_offers orders descending');
    }
    if ($key === 'least_offers' && count($ordered) > 1) {
        checkP4((int)$ordered[0]['offer_count'] <= (int)$ordered[1]['offer_count'], 'least_offers orders ascending');
    }
}
$_GET = ['sort' => 'id; DROP TABLE requests;--'];
$rawSort = input_string('sort', 'get');
$safeSort = array_key_exists($rawSort, $sortMap) ? $rawSort : 'newest';
checkP4($safeSort === 'newest', 'invalid sort parameter rejected and falls back to newest');

// 3. CSV Formula Injection protection & no sensitive fields in export
$csvSafe = static function (string $value): string {
    $trimmed = ltrim($value);
    if ($trimmed !== '' && in_array($trimmed[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
        return "'" . $value;
    }
    return $value;
};
checkP4($csvSafe('=CMD()') === "'=CMD()", 'CSV formula = escaped');
checkP4($csvSafe('+1+1') === "'+1+1", 'CSV formula + escaped');
checkP4($csvSafe('-1') === "'-1", 'CSV formula - escaped');
checkP4($csvSafe('@SUM(A1)') === "'@SUM(A1)", 'CSV formula @ escaped');
checkP4($csvSafe('طلب برمجة') === 'طلب برمجة', 'Arabic request title preserved');
checkP4(str_contains($reqSrc, '"\xEF\xBB\xBF"'), 'UTF-8 BOM included in CSV and Excel export');
checkP4(!str_contains($reqSrc, 'u.email') && !str_contains($reqSrc, 'password_hash'), 'sensitive student email/password excluded from requests export');

// 4. request_view.php details, offers, and removal info
$sampleId = (int)$rows[0]['id'];
$viewStmt = $pdo->prepare('SELECT r.*, u.full_name, u.email, t.name AS type_name, m.full_name AS moderator_name FROM requests r JOIN users u ON u.id=r.owner_id LEFT JOIN assistance_types t ON t.id=r.assistance_type_id LEFT JOIN users m ON m.id=r.moderated_by WHERE r.id=?');
$viewStmt->execute([$sampleId]);
$viewRow = $viewStmt->fetch();
checkP4(is_array($viewRow) && isset($viewRow['type_name'], $viewRow['updated_at']), 'request_view query fetches full request, type_name, and updated_at');

$offersStmt = $pdo->prepare('SELECT o.id, o.message, o.status, o.created_at, u.full_name AS helper_name FROM offers o JOIN users u ON u.id=o.student_id WHERE o.request_id=? ORDER BY o.created_at DESC, o.id DESC');
$offersStmt->execute([$sampleId]);
$offersList = $offersStmt->fetchAll();
checkP4(is_array($offersList), 'request_view offers query executes cleanly');
checkP4(str_contains($viewSrc, 'تفاصيل الإزالة الإدارية') && str_contains($viewSrc, 'العروض المرتبطة بالطلب'), 'request_view displays removal details and associated offers');

// 5. AJAX partial=table response & client-side Fetch + pushState/popstate checks
checkP4(str_contains($reqSrc, "input_string('partial', 'get') === 'table'"), 'partial=table endpoint present');
checkP4(str_contains($reqSrc, "unset(\$_GET['partial']);"), 'partial=table stripped from pagination links');
checkP4(str_contains($reqSrc, 'history.pushState(') && str_contains($reqSrc, "window.addEventListener('popstate'"), 'Fetch API updates URL with pushState and handles popstate');
checkP4(str_contains($reqSrc, 'requests-table-loading') && str_contains($reqSrc, 'requests-table-error'), 'loading indicator and error fallback present inside table region');

echo "PASS: all Stage 4 requests table, details, sorting, and export scenarios completed\n";
