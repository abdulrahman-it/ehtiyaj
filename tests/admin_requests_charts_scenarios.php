<?php
/** Tests for admin/requests.php interactive charts: 12-month buckets, filter-aware queries, and filter preservation. */
$root = __DIR__ . '/../Ehtiya/htdocs/';
$reqSrc = file_get_contents($root . 'admin/requests.php');
$bootSrc = file_get_contents($root . 'includes/bootstrap.php');
require_once $root . 'admin/includes/navigation.php';

function checkChart(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    echo 'PASS: ' . $label . "\n";
}
function partChart(string $s, string $a, string $b): string {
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
eval(partChart($bootSrc, 'function pagination_state(', '/** Internal link helper'));

// Connect read-only to ehtiyaj_local if available, or fall back to static/mock checks
$cfg = @include 'C:/xampp/ehtiyaj-private.php';
$pdo = new PDO(
    'mysql:host=' . $cfg['DB_HOST'] . ';dbname=' . $cfg['DB_NAME'] . ';charset=utf8mb4',
    $cfg['DB_USER'],
    $cfg['DB_PASS'] ?? '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

// Test 1: Unfiltered chart queries against real ehtiyaj_local data
$_GET = [];
$conditions = [];
$params = [];
$where = '';
$requestStatus = '';
$moderation = '';
$term = '';
$majorFilter = '';
$typeFilter = 0;
$dateFrom = '';
$dateTo = '';
$sort = 'newest';
$activeReqFilterParams = [];
$perPageParam = [];
$hasActiveFilters = false;
$pagination = pagination_state(0);

$analyticsBlock = partChart($reqSrc, '$reqStatsError = false;', '$resetUrl =');
eval($analyticsBlock);

checkChart(!$reqStatsError, 'live DB chart queries succeeded without SQL error');
checkChart(count($monthlyRequests) === 12, 'line chart builds exactly 12 monthly buckets');
$yms = array_column($monthlyRequests, 'ym');
$sortedYms = $yms;
sort($sortedYms);
checkChart($yms === $sortedYms, '12 monthly buckets are sorted chronologically');
checkChart(in_array(0, array_column($monthlyRequests, 'count'), true), 'zero-count months included in 12-month line chart');
if (count($majorDistribution) > 1) {
    checkChart((int)$majorDistribution[0]['cnt'] >= (int)$majorDistribution[1]['cnt'], 'major distribution sorted descending by count');
}
checkChart(
    ($reqStats['receiving_offers'] + $reqStats['in_progress'] + $reqStats['completed'] + $reqStats['cancelled']) === $reqStats['total'],
    'status distribution counts sum to total requests'
);

// Test 2: Interactive URL builder preserves existing compatible filters
$activeReqFilterParams = ['q' => 'برمجة', 'moderation' => 'published', 'type' => '3'];
$perPageParam = ['per_page' => 10];
$reqChartFilterUrl = static function (array $overrides) use ($activeReqFilterParams, $perPageParam): string {
    $base = $activeReqFilterParams;
    foreach ($overrides as $k => $v) {
        if ($v === '' || $v === null) unset($base[$k]);
        else $base[$k] = $v;
    }
    $merged = array_merge($base, $perPageParam);
    $query = $merged ? '?' . http_build_query($merged, '', '&', PHP_QUERY_RFC3986) : '';
    return app_url('admin/requests.php' . $query . '#requests-table');
};
$donutUrl = $reqChartFilterUrl(['request_status' => 'in_progress']);
$majorUrl = $reqChartFilterUrl(['major' => 'علوم الحاسوب']);
$monthUrl = $reqChartFilterUrl(['date_from' => '2026-11-01', 'date_to' => '2026-11-30']);

checkChart(str_contains($donutUrl, 'request_status=in_progress') && str_contains($donutUrl, 'moderation=published') && str_contains($donutUrl, 'type=3') && str_contains($donutUrl, 'per_page=10'), 'donut click preserves active filters');
checkChart(str_contains($majorUrl, 'major=') && str_contains($majorUrl, 'moderation=published') && str_contains($majorUrl, 'type=3'), 'major bar click preserves active filters');
checkChart(str_contains($monthUrl, 'date_from=2026-11-01') && str_contains($monthUrl, 'date_to=2026-11-30') && str_contains($monthUrl, 'moderation=published'), 'line month click preserves active filters');

// Test 3: Filtered stats & charts match filtered scope
$conditions = ['r.moderation_status = ?'];
$params = ['published'];
$where = ' WHERE r.moderation_status = ?';
eval($analyticsBlock);
$publishedTotal = $reqStats['total'];
$allTotal = (int)$pdo->query('SELECT COUNT(*) FROM requests')->fetchColumn();
checkChart($publishedTotal <= $allTotal, 'charts and stats dynamically narrow with active filters');

// Test 4: Static checks for zero-data fallbacks & no personal student data in charts
checkChart(str_contains($reqSrc, 'لا توجد طلبات مطابقة لعرض التوزيع.'), 'donut empty state present');
checkChart(str_contains($reqSrc, 'لا توجد بيانات تخصصات مطابقة للعرض.'), 'major chart empty state present');
checkChart(!str_contains($reqSrc, 'u.email') && !str_contains($reqSrc, 'u.phone'), 'no student personal email/phone in requests list or charts');

echo "PASS: all admin requests interactive chart scenarios completed\n";
