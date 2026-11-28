<?php
/** Tests for admin/requests.php advanced search, multi-filters, date range, pagination preservation, and stat card links. */
$root = __DIR__ . '/../Ehtiya/htdocs/';
$reqSrc = file_get_contents($root . 'admin/requests.php');
$bootSrc = file_get_contents($root . 'includes/bootstrap.php');
require_once $root . 'admin/includes/navigation.php';

function checkReq(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    echo 'PASS: ' . $label . "\n";
}
function partReq(string $s, string $a, string $b): string {
    $i = strpos($s, $a);
    $j = $i === false ? false : strpos($s, $b, $i);
    if ($i === false || $j === false) throw new RuntimeException('Missing marker: ' . $a);
    return substr($s, $i, $j - $i);
}
function input_string(string $k, string $src = 'post', string $default = ''): string {
    return isset($_GET[$k]) && is_string($_GET[$k]) ? $_GET[$k] : $default;
}
function e($x): string { return htmlspecialchars((string)$x, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
eval(partReq($bootSrc, 'function pagination_state(', '/** Internal link helper'));

class ReqFilterStmt {
    private array $bound = [];
    public function __construct(private ReqFilterPDO $db, private string $sql) {}
    public function bindValue(int $i, $v, $type): bool { $this->bound[$i] = $v; return true; }
    public function execute(array $params = []): bool {
        $p = $params ?: array_values($this->bound);
        $this->db->executed[] = [$this->sql, $p];
        return true;
    }
    public function fetchColumn() { return 25; }
    public function fetchAll(): array { return [['id' => 1, 'title' => 'طلب تجريبي', 'full_name' => 'أحمد', 'status' => 'receiving_offers', 'moderation_status' => 'published']]; }
}
class ReqFilterPDO {
    public array $executed = [];
    public function prepare(string $sql): ReqFilterStmt { return new ReqFilterStmt($this, $sql); }
}

$filterBlock = partReq($reqSrc, "\$requestStatus = admin_filter_input('request_status');", "header_ui('طلبات المساعدة');");

// 1. Search by title or student name
$pdo = new ReqFilterPDO();
$_GET = ['q' => 'برمجة'];
eval($filterBlock);
checkReq(str_contains($pdo->executed[0][0], '(r.title LIKE ? OR u.full_name LIKE ?)'), 'search supports request title and student name together');
checkReq($pdo->executed[0][1] === ['%برمجة%', '%برمجة%'], 'search term bound safely via prepared statement');

// 2. Combined filters: search + status + moderation + major + type + date range
$pdo = new ReqFilterPDO();
$_GET = [
    'q' => 'مشروع',
    'request_status' => 'in_progress',
    'moderation' => 'published',
    'major' => 'علوم الحاسوب',
    'type' => '3',
    'date_from' => '2026-11-01',
    'date_to' => '2026-11-28',
    'per_page' => '10',
];
eval($filterBlock);
$sql = $pdo->executed[0][0];
$params = $pdo->executed[0][1];
checkReq(
    str_contains($sql, 'r.status = ?')
    && str_contains($sql, 'r.moderation_status = ?')
    && str_contains($sql, '(r.title LIKE ? OR u.full_name LIKE ?)')
    && str_contains($sql, 'r.major = ?')
    && str_contains($sql, 'r.assistance_type_id = ?')
    && str_contains($sql, 'r.created_at >= ?')
    && str_contains($sql, 'r.created_at <= ?'),
    'all multi-filters combined in WHERE clause'
);
checkReq(
    $params === ['in_progress', 'published', '%مشروع%', '%مشروع%', 'علوم الحاسوب', 3, '2026-11-01 00:00:00', '2026-11-28 23:59:59'],
    'all multi-filter parameters bound in exact order'
);

// 3. Invalid date ignored safely
$pdo = new ReqFilterPDO();
$_GET = ['date_from' => '2026-99-99', 'date_to' => 'not-a-date'];
eval($filterBlock);
checkReq(!str_contains($pdo->executed[0][0], 'r.created_at >='), 'invalid date_from ignored safely');
checkReq(!str_contains($pdo->executed[0][0], 'r.created_at <='), 'invalid date_to ignored safely');

// 4. Pagination preserves all active filters + per_page
$_GET = ['q' => 'مشروع', 'major' => 'علوم الحاسوب', 'type' => '3', 'date_from' => '2026-11-01', 'per_page' => '10', 'page' => '1'];
$pag = pagination_state(25, 10);
$pagHtml = pagination_ui($pag, 'الطلبات');
checkReq(
    str_contains($pagHtml, 'page=2')
    && str_contains($pagHtml, 'per_page=10')
    && str_contains($pagHtml, 'major=')
    && str_contains($pagHtml, 'type=3')
    && str_contains($pagHtml, 'date_from=2026-11-01')
    && str_contains($pagHtml, 'q='),
    'pagination links preserve all active filters and per_page'
);

// 5. Reset button and stat card interaction present
checkReq(str_contains($reqSrc, 'إعادة ضبط') && str_contains($reqSrc, 'admin-student-stats'), 'reset link and stat cards present');
checkReq(str_contains($reqSrc, "if (array_key_exists('q', \$_GET) && !is_string(\$_GET['q']))"), 'non-scalar search guard present');

echo "PASS: all admin requests filter scenarios completed\n";
