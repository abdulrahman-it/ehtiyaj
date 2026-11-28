<?php
/** Paginated admin monitoring list for requests, statistics cards, and multi-criteria filtering. */
require_once __DIR__.'/../includes/bootstrap.php';
require_once __DIR__ . '/includes/navigation.php';
need_role('admin');
if (array_key_exists('q', $_GET) && !is_string($_GET['q'])) {
    http_response_code(400);
    exit('عبارة البحث غير صالحة.');
}
$requestStatus = admin_filter_input('request_status');
$moderation = admin_filter_input('moderation');
$term = trim(input_string('q', 'get'));
$majorFilter = trim(input_string('major', 'get'));
$rawType = trim(input_string('type', 'get'));
$typeFilter = ($rawType !== '' && ctype_digit($rawType) && (int)$rawType > 0) ? (int)$rawType : 0;
$dateFrom = '';
$rawDateFrom = trim(input_string('date_from', 'get'));
if ($rawDateFrom !== '') {
    $dtFrom = DateTimeImmutable::createFromFormat('Y-m-d', $rawDateFrom);
    if ($dtFrom && $dtFrom->format('Y-m-d') === $rawDateFrom) {
        $dateFrom = $rawDateFrom;
    }
}
$dateTo = '';
$rawDateTo = trim(input_string('date_to', 'get'));
if ($rawDateTo !== '') {
    $dtTo = DateTimeImmutable::createFromFormat('Y-m-d', $rawDateTo);
    if ($dtTo && $dtTo->format('Y-m-d') === $rawDateTo) {
        $dateTo = $rawDateTo;
    }
}

$conditions = [];
$params = [];
if ($requestStatus !== '') { $conditions[] = 'r.status = ?'; $params[] = $requestStatus; }
if ($moderation !== '') { $conditions[] = 'r.moderation_status = ?'; $params[] = $moderation; }
if ($term !== '') {
    $searchPattern = '%' . $term . '%';
    $conditions[] = '(r.title LIKE ? OR u.full_name LIKE ?)';
    $params[] = $searchPattern;
    $params[] = $searchPattern;
}
if ($majorFilter !== '') {
    $conditions[] = 'r.major = ?';
    $params[] = $majorFilter;
}
if ($typeFilter > 0) {
    $conditions[] = 'r.assistance_type_id = ?';
    $params[] = $typeFilter;
}
if ($dateFrom !== '') {
    $conditions[] = 'r.created_at >= ?';
    $params[] = $dateFrom . ' 00:00:00';
}
if ($dateTo !== '') {
    $conditions[] = 'r.created_at <= ?';
    $params[] = $dateTo . ' 23:59:59';
}

$where = $conditions ? ' WHERE '.implode(' AND ', $conditions) : '';
$sortMap = [
    'newest' => 'r.created_at DESC, r.id DESC',
    'oldest' => 'r.created_at ASC, r.id ASC',
    'most_offers' => 'offer_count DESC, r.created_at DESC, r.id DESC',
    'least_offers' => 'offer_count ASC, r.created_at DESC, r.id DESC',
    'title_asc' => 'r.title ASC, r.id DESC',
];
$rawSort = input_string('sort', 'get');
$sort = array_key_exists($rawSort, $sortMap) ? $rawSort : 'newest';
$orderBySql = $sortMap[$sort];
$exportFormat = input_string('export', 'get');

if (in_array($exportFormat, ['csv', 'excel'], true)) {
    $csvSafe = static function (string $value): string {
        $trimmed = ltrim($value);
        if ($trimmed !== '' && in_array($trimmed[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $value;
        }
        return $value;
    };
    try {
        $exportStmt = $pdo->prepare("SELECT r.id, r.title, u.full_name, r.major, t.name AS type_name, r.status, r.moderation_status, r.created_at, (SELECT COUNT(*) FROM offers o WHERE o.request_id = r.id) AS offer_count FROM requests r JOIN users u ON u.id=r.owner_id LEFT JOIN assistance_types t ON t.id=r.assistance_type_id{$where} ORDER BY {$orderBySql}");
        $eIdx = 1;
        foreach ($params as $param) {
            $exportStmt->bindValue($eIdx++, $param, is_int($param) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $exportStmt->execute();
        $exportRows = $exportStmt->fetchAll();
    } catch (Throwable $exception) {
        error_log('[Ehtiyaj] Admin request export failed: ' . $exception->getMessage());
        http_response_code(500);
        exit('تعذر تصدير بيانات الطلبات حاليًا.');
    }
    $statusLabels = ['receiving_offers' => 'تستقبل عروضًا', 'in_progress' => 'قيد التنفيذ', 'completed' => 'مكتمل', 'cancelled' => 'ملغي'];
    $modLabels = ['published' => 'منشور', 'removed' => 'أزيل من المنصة'];
    $stamp = date('Ymd-His');
    if ($exportFormat === 'csv') {
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="ehtiyaj-requests-' . $stamp . '.csv"');
        header('X-Content-Type-Options: nosniff');
        $out = fopen('php://output', 'wb');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['المعرف', 'عنوان الطلب', 'اسم الطالب', 'التخصص', 'نوع المساعدة', 'حالة الطلب', 'حالة النشر', 'عدد العروض', 'تاريخ الإنشاء']);
        foreach ($exportRows as $row) {
            fputcsv($out, [
                (string)$row['id'],
                $csvSafe((string)$row['title']),
                $csvSafe((string)$row['full_name']),
                $csvSafe((string)$row['major']),
                $csvSafe((string)($row['type_name'] ?? 'غير محدد')),
                $statusLabels[$row['status']] ?? (string)$row['status'],
                $modLabels[$row['moderation_status']] ?? (string)$row['moderation_status'],
                (string)(int)$row['offer_count'],
                (string)$row['created_at'],
            ]);
        }
        fclose($out);
        exit;
    }
    header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
    header('Content-Disposition: attachment; filename="ehtiyaj-requests-' . $stamp . '.xls"');
    header('X-Content-Type-Options: nosniff');
    echo "\xEF\xBB\xBF";
    echo '<html lang="ar" dir="rtl"><head><meta charset="utf-8"></head><body><table border="1"><thead><tr><th>المعرف</th><th>عنوان الطلب</th><th>اسم الطالب</th><th>التخصص</th><th>نوع المساعدة</th><th>حالة الطلب</th><th>حالة النشر</th><th>عدد العروض</th><th>تاريخ الإنشاء</th></tr></thead><tbody>';
    foreach ($exportRows as $row) {
        echo '<tr>';
        echo '<td>' . e((string)$row['id']) . '</td>';
        echo '<td>' . e($csvSafe((string)$row['title'])) . '</td>';
        echo '<td>' . e($csvSafe((string)$row['full_name'])) . '</td>';
        echo '<td>' . e($csvSafe((string)$row['major'])) . '</td>';
        echo '<td>' . e($csvSafe((string)($row['type_name'] ?? 'غير محدد'))) . '</td>';
        echo '<td>' . e($statusLabels[$row['status']] ?? (string)$row['status']) . '</td>';
        echo '<td>' . e($modLabels[$row['moderation_status']] ?? (string)$row['moderation_status']) . '</td>';
        echo '<td>' . (int)$row['offer_count'] . '</td>';
        echo '<td>' . e((string)$row['created_at']) . '</td>';
        echo '</tr>';
    }
    echo '</tbody></table></body></html>';
    exit;
}

$loadError = false;
$rows = [];
$pagination = pagination_state(0);
try {
    $count = $pdo->prepare('SELECT COUNT(*) FROM requests r JOIN users u ON u.id=r.owner_id'.$where);
    $count->execute($params);
    $pagination = pagination_state((int)$count->fetchColumn());
    $q = $pdo->prepare('SELECT r.*,u.full_name,t.name AS type_name,(SELECT COUNT(*) FROM offers o WHERE o.request_id=r.id) AS offer_count FROM requests r JOIN users u ON u.id=r.owner_id LEFT JOIN assistance_types t ON t.id=r.assistance_type_id'.$where.' ORDER BY '.$orderBySql.' LIMIT ? OFFSET ?');
    $index = 1;
    foreach ($params as $param) {
        $q->bindValue($index++, $param, is_int($param) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $q->bindValue($index++, $pagination['per_page'], PDO::PARAM_INT);
    $q->bindValue($index, $pagination['offset'], PDO::PARAM_INT);
    $q->execute();
    $rows = $q->fetchAll();
} catch (Throwable $exception) {
    error_log('[Ehtiyaj] Admin request list failed: ' . $exception->getMessage());
    http_response_code(500);
    $loadError = true;
    $rows = [];
}

$hasOtherFilters = $term !== '' || $majorFilter !== '' || $typeFilter > 0 || $dateFrom !== '' || $dateTo !== '';
$hasActiveFilters = $hasOtherFilters || $requestStatus !== '' || $moderation !== '';
$activeReqFilterParams = array_filter([
    'q' => $term,
    'request_status' => $requestStatus,
    'moderation' => $moderation,
    'major' => $majorFilter,
    'type' => $typeFilter > 0 ? (string)$typeFilter : '',
    'date_from' => $dateFrom,
    'date_to' => $dateTo,
    'sort' => $sort !== 'newest' ? $sort : '',
], static fn($v): bool => $v !== '');
$perPageParam = $pagination['per_page'] !== 20 ? ['per_page' => $pagination['per_page']] : [];
$reqChartFilterUrl = static function (array $overrides) use ($activeReqFilterParams, $perPageParam): string {
    $base = $activeReqFilterParams;
    foreach ($overrides as $k => $v) {
        if ($v === '' || $v === null) {
            unset($base[$k]);
        } else {
            $base[$k] = $v;
        }
    }
    $merged = array_merge($base, $perPageParam);
    $query = $merged ? '?' . http_build_query($merged, '', '&', PHP_QUERY_RFC3986) : '';
    return app_url('admin/requests.php' . $query . '#requests-table');
};

$renderRequestsTableRegion = static function () use ($rows, $loadError, $hasActiveFilters, $sort, $reqChartFilterUrl, $requestStatus, $moderation, $pagination): string {
    unset($_GET['partial']);
    ob_start();
    ?>
    <div class="card admin-data-card"><div class="table-responsive"><table class="table admin-requests-table">
        <colgroup>
            <col style="width:19%">
            <col style="width:12%">
            <col style="width:11%">
            <col style="width:11%">
            <col style="width:12%">
            <col style="width:12%">
            <col style="width:10%">
            <col style="width:7%">
            <col style="width:6%">
        </colgroup>
        <thead><tr>
        <th><a class="admin-sort-link<?= $sort === 'title_asc' ? ' is-active' : '' ?>" data-sort-key="title_asc" href="<?= e($reqChartFilterUrl(['sort' => 'title_asc'])) ?>">العنوان <i class="bi bi-arrow-down-up" aria-hidden="true"></i></a></th>
        <th>الطالب</th>
        <th>التخصص</th>
        <th>نوع المساعدة</th>
        <th>الحالة</th>
        <th>النشر</th>
        <th><a class="admin-sort-link<?= in_array($sort, ['newest', 'oldest'], true) ? ' is-active' : '' ?>" data-sort-key="<?= $sort === 'newest' ? 'oldest' : 'newest' ?>" href="<?= e($reqChartFilterUrl(['sort' => $sort === 'newest' ? 'oldest' : 'newest'])) ?>">تاريخ الإنشاء <i class="bi bi-arrow-down-up" aria-hidden="true"></i></a></th>
        <th><a class="admin-sort-link<?= in_array($sort, ['most_offers', 'least_offers'], true) ? ' is-active' : '' ?>" data-sort-key="<?= $sort === 'most_offers' ? 'least_offers' : 'most_offers' ?>" href="<?= e($reqChartFilterUrl(['sort' => $sort === 'most_offers' ? 'least_offers' : 'most_offers'])) ?>">العروض <i class="bi bi-arrow-down-up" aria-hidden="true"></i></a></th>
        <th></th>
    </tr></thead><tbody>
    <?php foreach ($rows as $r): ?><tr>
        <td><?=e($r['title'])?></td>
        <td><?=e($r['full_name'])?></td>
        <td><?=e($r['major'])?></td>
        <td><?=e((string)($r['type_name'] ?? 'غير محدد'))?></td>
        <td><?=status_badge($r['status'])?></td>
        <td><?=status_badge($r['moderation_status'])?></td>
        <td><span class="text-secondary small"><?=e(date('Y-m-d', strtotime((string)$r['created_at'])))?></span></td>
        <td><span class="badge text-bg-light border"><?= (int)($r['offer_count'] ?? 0) ?></span></td>
        <td><a class="btn btn-sm btn-outline-primary" href="<?= e(admin_detail_url('request_view.php', ['id' => (int)$r['id'], 'back_request_status' => $requestStatus, 'back_moderation' => $moderation, 'back_page' => $pagination['page'], 'back_per_page' => $pagination['per_page']])) ?>">عرض</a></td>
    </tr><?php endforeach; ?>
    <?php if ($loadError): ?><tr><td colspan="9" class="empty" role="alert">تعذر تحميل الطلبات. حاول مرة أخرى لاحقًا.</td></tr><?php elseif (!$rows): ?><tr><td colspan="9" class="empty"><?= $hasActiveFilters ? 'لا توجد طلبات مطابقة للتصفية.' : 'لا توجد طلبات.' ?></td></tr><?php endif; ?>
    </tbody></table></div></div>
    <?php if (!$loadError): ?><?= pagination_ui($pagination, 'الطلبات') ?><?php endif; ?>
    <?php
    return (string)ob_get_clean();
};

if (input_string('partial', 'get') === 'table') {
    header('Content-Type: text/html; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    echo $renderRequestsTableRegion();
    exit;
}

header_ui('طلبات المساعدة');

$reqStatsError = false;
$reqStats = [
    'total' => null,
    'receiving_offers' => null,
    'in_progress' => null,
    'completed' => null,
    'cancelled' => null,
    'removed' => null,
];
$availableMajors = [];
$availableTypes = [];
$majorDistribution = [];
$monthlyRequests = [];
try {
    $statStmt = $pdo->prepare("SELECT
        COUNT(*) AS total,
        COUNT(CASE WHEN r.status = 'receiving_offers' THEN 1 END) AS receiving_offers,
        COUNT(CASE WHEN r.status = 'in_progress' THEN 1 END) AS in_progress,
        COUNT(CASE WHEN r.status = 'completed' THEN 1 END) AS completed,
        COUNT(CASE WHEN r.status = 'cancelled' THEN 1 END) AS cancelled,
        COUNT(CASE WHEN r.moderation_status = 'removed' THEN 1 END) AS removed
        FROM requests r JOIN users u ON u.id=r.owner_id{$where}");
    $statIdx = 1;
    foreach ($params as $param) {
        $statStmt->bindValue($statIdx++, $param, is_int($param) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $statStmt->execute();
    $statRow = $statStmt->fetch();
    if (is_array($statRow)) {
        foreach (array_keys($reqStats) as $k) {
            if (isset($statRow[$k]) && is_numeric($statRow[$k])) {
                $reqStats[$k] = (int)$statRow[$k];
            }
        }
    } else {
        $reqStatsError = true;
    }

    $majorStmt = $pdo->prepare("SELECT r.major, COUNT(*) AS cnt FROM requests r JOIN users u ON u.id=r.owner_id{$where} GROUP BY r.major ORDER BY cnt DESC, r.major ASC");
    $mIdx = 1;
    foreach ($params as $param) {
        $majorStmt->bindValue($mIdx++, $param, is_int($param) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $majorStmt->execute();
    $majorDistribution = $majorStmt->fetchAll() ?: [];

    $twelveMonthsStart = date('Y-m-01', strtotime('-11 months')) . ' 00:00:00';
    $monthBuckets = [];
    $arabicMonths = [
        '01' => 'يناير', '02' => 'فبراير', '03' => 'مارس', '04' => 'أبريل',
        '05' => 'مايو', '06' => 'يونيو', '07' => 'يوليو', '08' => 'أغسطس',
        '09' => 'سبتمبر', '10' => 'أكتوبر', '11' => 'نوفمبر', '12' => 'ديسمبر',
    ];
    for ($i = 11; $i >= 0; $i--) {
        $ym = date('Y-m', strtotime("-{$i} months"));
        $mCode = substr($ym, 5, 2);
        $yr = substr($ym, 2, 2);
        $monthBuckets[$ym] = [
            'ym' => $ym,
            'label' => ($arabicMonths[$mCode] ?? $mCode) . ' ' . substr($ym, 0, 4),
            'short' => $mCode . '/' . $yr,
            'count' => 0,
        ];
    }
    $growthConditions = array_merge($conditions, ['r.created_at >= ?']);
    $growthWhere = ' WHERE ' . implode(' AND ', $growthConditions);
    $growthParams = array_merge($params, [$twelveMonthsStart]);
    $growthStmt = $pdo->prepare("SELECT DATE_FORMAT(r.created_at, '%Y-%m') AS ym, COUNT(*) AS cnt FROM requests r JOIN users u ON u.id=r.owner_id{$growthWhere} GROUP BY ym ORDER BY ym ASC");
    $gIdx = 1;
    foreach ($growthParams as $param) {
        $growthStmt->bindValue($gIdx++, $param, is_int($param) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $growthStmt->execute();
    foreach ($growthStmt->fetchAll() as $gRow) {
        $ym = (string)($gRow['ym'] ?? '');
        if (isset($monthBuckets[$ym])) {
            $monthBuckets[$ym]['count'] = (int)$gRow['cnt'];
        }
    }
    $monthlyRequests = array_values($monthBuckets);

    $availableMajors = $pdo->query("SELECT DISTINCT major FROM requests WHERE major <> '' ORDER BY major ASC")->fetchAll(PDO::FETCH_COLUMN) ?: [];
    $availableTypes = $pdo->query('SELECT id, name FROM assistance_types ORDER BY name ASC')->fetchAll() ?: [];
} catch (Throwable $exception) {
    error_log('[Ehtiyaj] Admin request stats/charts failed: ' . $exception->getMessage());
    $reqStatsError = true;
}

if ($majorFilter !== '' && !in_array($majorFilter, $availableMajors, true)) {
    $availableMajors[] = $majorFilter;
}

$reqCsvExportUrl = app_url('admin/requests.php?' . http_build_query($activeReqFilterParams + ['export' => 'csv'], '', '&', PHP_QUERY_RFC3986));
$reqExcelExportUrl = app_url('admin/requests.php?' . http_build_query($activeReqFilterParams + ['export' => 'excel'], '', '&', PHP_QUERY_RFC3986));

$reqCardUrl = static function (array $params) use ($perPageParam): string {
    $merged = array_merge($params, $perPageParam);
    $query = $merged ? '?' . http_build_query($merged, '', '&', PHP_QUERY_RFC3986) : '';
    return app_url('admin/requests.php' . $query . '#requests-table');
};

$reqStatCards = [
    ['label' => 'إجمالي الطلبات', 'value' => $reqStats['total'], 'icon' => 'bi-journals', 'note' => 'جميع الطلبات المسجلة', 'tone' => 'primary', 'url' => $reqCardUrl([]), 'active' => !$hasActiveFilters],
    ['label' => 'تستقبل عروضًا', 'value' => $reqStats['receiving_offers'], 'icon' => 'bi-inbox', 'note' => 'بانتظار عروض المساعدة', 'tone' => 'info', 'url' => $reqCardUrl(['request_status' => 'receiving_offers']), 'active' => $requestStatus === 'receiving_offers' && $moderation === '' && !$hasOtherFilters],
    ['label' => 'قيد التنفيذ', 'value' => $reqStats['in_progress'], 'icon' => 'bi-hourglass-split', 'note' => 'طلبات جارية مع مساعد', 'tone' => 'warning', 'url' => $reqCardUrl(['request_status' => 'in_progress']), 'active' => $requestStatus === 'in_progress' && $moderation === '' && !$hasOtherFilters],
    ['label' => 'مكتملة', 'value' => $reqStats['completed'], 'icon' => 'bi-check2-circle', 'note' => 'طلبات تم إنجازها', 'tone' => 'success', 'url' => $reqCardUrl(['request_status' => 'completed']), 'active' => $requestStatus === 'completed' && $moderation === '' && !$hasOtherFilters],
    ['label' => 'ملغاة', 'value' => $reqStats['cancelled'], 'icon' => 'bi-x-circle', 'note' => 'أُلغيت من أصحابها', 'tone' => 'secondary', 'url' => $reqCardUrl(['request_status' => 'cancelled']), 'active' => $requestStatus === 'cancelled' && $moderation === '' && !$hasOtherFilters],
    ['label' => 'مزالة إداريًا', 'value' => $reqStats['removed'], 'icon' => 'bi-shield-exclamation', 'note' => 'أُزيلت لمخالفتها', 'tone' => 'danger', 'url' => $reqCardUrl(['moderation' => 'removed']), 'active' => $moderation === 'removed' && $requestStatus === '' && !$hasOtherFilters],
];

$resetUrl = app_url('admin/requests.php' . ($perPageParam ? '?' . http_build_query($perPageParam, '', '&', PHP_QUERY_RFC3986) : '') . '#requests-table');
?>
<?= admin_page_back_link('dashboard') ?><?= admin_page_intro('طلبات المساعدة', 'استعرض الطلبات وحالات النشر لمراجعتها إداريًا.', 'journals') ?>
<?php if ($reqStatsError): ?><div class="alert alert-warning" role="alert">تعذر تحميل بعض إحصائيات الطلبات.</div><?php endif; ?>
<section class="admin-student-stats" aria-label="إحصائيات الطلبات">
    <?php foreach ($reqStatCards as $card): ?>
        <a class="admin-student-stat tone-<?= e($card['tone']) ?><?= $card['active'] ? ' is-active' : '' ?>" href="<?= e($card['url']) ?>"<?= $card['active'] ? ' aria-current="page"' : '' ?>>
            <span class="admin-student-stat-icon"><i class="bi <?= e($card['icon']) ?>" aria-hidden="true"></i></span>
            <div class="admin-student-stat-copy">
                <small><?= e($card['label']) ?></small>
                <strong><?= e($card['value'] === null ? 'غير متاح' : number_format($card['value'])) ?></strong>
                <span><?= e($card['note']) ?></span>
            </div>
            <span class="admin-student-stat-cue" aria-hidden="true"><i class="bi bi-arrow-left-short"></i></span>
        </a>
    <?php endforeach; ?>
</section>

<section class="admin-student-charts admin-requests-charts" aria-label="الرسوم البيانية للطلبات">
    <article class="card admin-chart-card">
        <div class="admin-chart-head">
            <div>
                <span class="section-kicker">حالات الطلبات</span>
                <h2>توزيع الطلبات حسب الحالة</h2>
            </div>
            <?php if ($hasActiveFilters): ?><span class="admin-chart-badge">حسب التصفية</span><?php endif; ?>
        </div>
        <?php
        $totalReqChart = (int)($reqStats['total'] ?? 0);
        if ($reqStatsError || $totalReqChart === 0): ?>
            <div class="empty"><?= $reqStatsError ? 'تعذر تحميل توزيع الحالات.' : 'لا توجد طلبات مطابقة لعرض التوزيع.' ?></div>
        <?php else:
            $reqSegments = [
                ['status' => 'receiving_offers', 'label' => 'تستقبل العروض', 'count' => (int)$reqStats['receiving_offers'], 'color' => '#34779d', 'url' => $reqChartFilterUrl(['request_status' => 'receiving_offers'])],
                ['status' => 'in_progress', 'label' => 'قيد التنفيذ', 'count' => (int)$reqStats['in_progress'], 'color' => '#9a6c0b', 'url' => $reqChartFilterUrl(['request_status' => 'in_progress'])],
                ['status' => 'completed', 'label' => 'مكتملة', 'count' => (int)$reqStats['completed'], 'color' => '#21805a', 'url' => $reqChartFilterUrl(['request_status' => 'completed'])],
                ['status' => 'cancelled', 'label' => 'ملغاة', 'count' => (int)$reqStats['cancelled'], 'color' => '#5f7384', 'url' => $reqChartFilterUrl(['request_status' => 'cancelled'])],
            ];
            $radius = 52;
            $circumference = 2 * M_PI * $radius;
            $offset = 0.0;
        ?>
            <div class="admin-donut-layout">
                <svg viewBox="0 0 140 140" class="admin-donut-svg" role="img" aria-label="توزيع الطلبات حسب الحالة">
                    <circle cx="70" cy="70" r="<?= $radius ?>" fill="none" stroke="#eef3f5" stroke-width="16"/>
                    <?php foreach ($reqSegments as $seg):
                        $pct = $seg['count'] / $totalReqChart;
                        $dash = $pct * $circumference;
                        if ($dash <= 0) continue;
                        $isSegActive = $requestStatus === $seg['status'];
                    ?>
                        <a href="<?= e($seg['url']) ?>" class="donut-seg-link<?= $isSegActive ? ' is-active' : '' ?>" aria-label="تصفية الطلبات بحالة <?= e($seg['label']) ?> (<?= number_format($seg['count']) ?>)">
                            <title><?= e($seg['label']) ?>: <?= number_format($seg['count']) ?> (<?= round($pct * 100, 1) ?>%)</title>
                            <circle cx="70" cy="70" r="<?= $radius ?>" fill="none" stroke="<?= e($seg['color']) ?>" stroke-width="<?= $isSegActive ? '19' : '16' ?>" stroke-dasharray="<?= round($dash, 2) ?> <?= round($circumference, 2) ?>" stroke-dashoffset="<?= round(-$offset, 2) ?>" transform="rotate(-90 70 70)"/>
                        </a>
                    <?php $offset += $dash; endforeach; ?>
                    <text x="70" y="67" text-anchor="middle" class="donut-total"><?= number_format($totalReqChart) ?></text>
                    <text x="70" y="84" text-anchor="middle" class="donut-sub">طلب</text>
                </svg>
                <ul class="admin-chart-legend">
                    <?php foreach ($reqSegments as $seg):
                        $pctVal = round(($seg['count'] / $totalReqChart) * 100, 1);
                        $isSegActive = $requestStatus === $seg['status'];
                    ?>
                        <li>
                            <a class="legend-link<?= $isSegActive ? ' is-active' : '' ?>" href="<?= e($seg['url']) ?>">
                                <span class="legend-dot" style="background: <?= e($seg['color']) ?>"></span>
                                <span class="legend-name"><?= e($seg['label']) ?></span>
                                <strong><?= number_format($seg['count']) ?> <small>(<?= $pctVal ?>%)</small></strong>
                            </a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>
    </article>

    <article class="card admin-chart-card">
        <div class="admin-chart-head">
            <div>
                <span class="section-kicker">التخصصات الأكاديمية</span>
                <h2>الطلبات حسب التخصص</h2>
            </div>
            <?php if ($majorDistribution): ?><span class="admin-chart-badge"><?= count($majorDistribution) ?> تخصص</span><?php endif; ?>
        </div>
        <?php if ($reqStatsError || !$majorDistribution || $totalReqChart === 0): ?>
            <div class="empty">لا توجد بيانات تخصصات مطابقة للعرض.</div>
        <?php else:
            $maxMajorCnt = max(1, (int)$majorDistribution[0]['cnt']);
        ?>
            <ul class="admin-bars-list admin-bars-scroll">
                <?php foreach ($majorDistribution as $mRow):
                    $mName = (string)$mRow['major'];
                    $cnt = (int)$mRow['cnt'];
                    $barW = round(($cnt / $maxMajorCnt) * 100, 1);
                    $share = round(($cnt / $totalReqChart) * 100, 1);
                    $mUrl = $reqChartFilterUrl(['major' => $mName]);
                    $isMajorActive = $majorFilter === $mName;
                ?>
                    <li>
                        <a class="bar-item-link<?= $isMajorActive ? ' is-active' : '' ?>" href="<?= e($mUrl) ?>">
                            <div class="bar-meta"><span><?= e($mName !== '' ? $mName : 'غير محدد') ?></span><strong><?= number_format($cnt) ?> <small>(<?= $share ?>%)</small></strong></div>
                            <div class="bar-track"><span class="bar-fill" style="width: <?= $barW ?>%"></span></div>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </article>

    <article class="card admin-chart-card admin-chart-card-wide">
        <div class="admin-chart-head">
            <div>
                <span class="section-kicker">النمو الشهري</span>
                <h2>نمو الطلبات شهرياً</h2>
            </div>
            <span class="admin-chart-badge">آخر 12 شهراً</span>
        </div>
        <?php if ($reqStatsError || !$monthlyRequests): ?>
            <div class="empty">لا تتوفر بيانات لنمو الطلبات شهرياً.</div>
        <?php else:
            $maxMonthly = max(1, max(array_column($monthlyRequests, 'count')));
            $svgW = 720; $svgH = 195; $padX = 32; $padTop = 22; $padBottom = 34;
            $plotW = $svgW - ($padX * 2); $plotH = $svgH - $padTop - $padBottom;
            $points = [];
            $countM = count($monthlyRequests);
            foreach ($monthlyRequests as $idx => $mItem) {
                $x = $countM > 1 ? $padX + ($idx * ($plotW / ($countM - 1))) : $svgW / 2;
                $y = $padTop + $plotH - (($mItem['count'] / $maxMonthly) * $plotH);
                $mFrom = $mItem['ym'] . '-01';
                $mTo = date('Y-m-t', strtotime($mFrom));
                $points[] = [
                    'x' => round($x, 1),
                    'y' => round($y, 1),
                    'short' => $mItem['short'],
                    'label' => $mItem['label'],
                    'count' => $mItem['count'],
                    'url' => $reqChartFilterUrl(['date_from' => $mFrom, 'date_to' => $mTo]),
                    'active' => $dateFrom === $mFrom && $dateTo === $mTo,
                ];
            }
            $polyline = implode(' ', array_map(static fn($p): string => $p['x'] . ',' . $p['y'], $points));
            $areaPath = 'M ' . $points[0]['x'] . ' ' . ($padTop + $plotH) . ' ' . implode(' ', array_map(static fn($p): string => 'L ' . $p['x'] . ' ' . $p['y'], $points)) . ' L ' . $points[$countM - 1]['x'] . ' ' . ($padTop + $plotH) . ' Z';
        ?>
            <div class="admin-svg-wrap">
                <svg viewBox="0 0 <?= $svgW ?> <?= $svgH ?>" class="admin-growth-svg admin-requests-growth-svg" role="img" aria-label="نمو الطلبات شهرياً خلال آخر 12 شهراً">
                    <defs>
                        <linearGradient id="reqGrowthGrad" x1="0" y1="0" x2="0" y2="1">
                            <stop offset="0%" stop-color="#159b88" stop-opacity="0.26"/>
                            <stop offset="100%" stop-color="#159b88" stop-opacity="0.02"/>
                        </linearGradient>
                    </defs>
                    <line x1="<?= $padX ?>" y1="<?= $padTop + $plotH ?>" x2="<?= $svgW - $padX ?>" y2="<?= $padTop + $plotH ?>" stroke="#e2eceb" stroke-width="1"/>
                    <line x1="<?= $padX ?>" y1="<?= $padTop + ($plotH / 2) ?>" x2="<?= $svgW - $padX ?>" y2="<?= $padTop + ($plotH / 2) ?>" stroke="#eff4f6" stroke-dasharray="4 4" stroke-width="1"/>
                    <path d="<?= e($areaPath) ?>" fill="url(#reqGrowthGrad)"/>
                    <polyline points="<?= e($polyline) ?>" fill="none" stroke="#159b88" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/>
                    <?php foreach ($points as $pt): ?>
                        <a href="<?= e($pt['url']) ?>" class="svg-point-link<?= $pt['active'] ? ' is-active' : '' ?>" aria-label="<?= e($pt['label']) ?>: <?= (int)$pt['count'] ?> طلب">
                            <title><?= e($pt['label']) ?>: <?= (int)$pt['count'] ?> طلب — اضغط للتصفية</title>
                            <circle cx="<?= $pt['x'] ?>" cy="<?= $pt['y'] ?>" r="16" fill="transparent"/>
                            <circle cx="<?= $pt['x'] ?>" cy="<?= $pt['y'] ?>" r="<?= $pt['active'] ? '6' : '4.5' ?>" class="svg-point-dot" fill="<?= $pt['active'] ? '#159b88' : '#ffffff' ?>" stroke="#107b6d" stroke-width="2.5"/>
                            <text x="<?= $pt['x'] ?>" y="<?= max(13, $pt['y'] - 9) ?>" text-anchor="middle" class="svg-val"><?= (int)$pt['count'] ?></text>
                            <text x="<?= $pt['x'] ?>" y="<?= $svgH - 8 ?>" text-anchor="middle" class="svg-lbl"><?= e($pt['short']) ?></text>
                        </a>
                    <?php endforeach; ?>
                </svg>
            </div>
        <?php endif; ?>
    </article>
</section>
<section class="card admin-users-toolbar" id="requests-table" aria-label="البحث والتصفية">
    <form method="get" class="d-flex flex-wrap admin-users-filter-grid" role="search">
        <input type="hidden" name="per_page" value="<?= (int)$pagination['per_page'] ?>">
        <div>
            <label class="form-label" for="admin-request-search"><i class="bi bi-search" aria-hidden="true"></i> البحث في الطلبات</label>
            <input id="admin-request-search" class="form-control" name="q" value="<?= e($term) ?>" placeholder="ابحث بعنوان الطلب أو اسم الطالب">
        </div>
        <div>
            <label class="form-label" for="request-status-filter">حالة الطلب</label>
            <select class="form-select" id="request-status-filter" name="request_status">
                <option value="">كل حالات الطلب</option>
                <?php foreach (['receiving_offers','in_progress','completed','cancelled'] as $status): ?>
                    <option value="<?= e($status) ?>" <?= $requestStatus === $status ? 'selected' : '' ?>><?= e(status_label($status)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label class="form-label" for="moderation-filter">حالة النشر</label>
            <select class="form-select" id="moderation-filter" name="moderation">
                <option value="">كل حالات النشر</option>
                <option value="published" <?= $moderation === 'published' ? 'selected' : '' ?>>منشور</option>
                <option value="removed" <?= $moderation === 'removed' ? 'selected' : '' ?>>أزيل من المنصة</option>
            </select>
        </div>
        <div>
            <label class="form-label" for="request-major-filter">التخصص</label>
            <select class="form-select" id="request-major-filter" name="major">
                <option value="">جميع التخصصات</option>
                <?php foreach ($availableMajors as $mName): ?>
                    <option value="<?= e($mName) ?>" <?= $majorFilter === $mName ? 'selected' : '' ?>><?= e($mName) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label class="form-label" for="request-type-filter">نوع المساعدة</label>
            <select class="form-select" id="request-type-filter" name="type">
                <option value="">جميع أنواع المساعدة</option>
                <?php foreach ($availableTypes as $tRow): ?>
                    <option value="<?= (int)$tRow['id'] ?>" <?= $typeFilter === (int)$tRow['id'] ? 'selected' : '' ?>><?= e($tRow['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label class="form-label" for="request-date-from">من تاريخ الإنشاء</label>
            <input id="request-date-from" type="date" class="form-control" name="date_from" value="<?= e($dateFrom) ?>">
        </div>
        <div>
            <label class="form-label" for="request-date-to">إلى تاريخ الإنشاء</label>
            <input id="request-date-to" type="date" class="form-control" name="date_to" value="<?= e($dateTo) ?>">
        </div>
        <div>
            <label class="form-label" for="request-sort-filter">ترتيب النتائج</label>
            <select class="form-select" id="request-sort-filter" name="sort">
                <option value="newest" <?= $sort === 'newest' ? 'selected' : '' ?>>الأحدث أولاً</option>
                <option value="oldest" <?= $sort === 'oldest' ? 'selected' : '' ?>>الأقدم أولاً</option>
                <option value="most_offers" <?= $sort === 'most_offers' ? 'selected' : '' ?>>الأكثر عروضاً</option>
                <option value="least_offers" <?= $sort === 'least_offers' ? 'selected' : '' ?>>الأقل عروضاً</option>
                <option value="title_asc" <?= $sort === 'title_asc' ? 'selected' : '' ?>>العنوان (أبجدياً)</option>
            </select>
        </div>
        <div class="admin-users-filter-actions">
            <button type="submit" class="btn btn-primary"><i class="bi bi-funnel" aria-hidden="true"></i> تطبيق التصفية</button>
            <?php if ($hasActiveFilters || $sort !== 'newest'): ?>
                <a class="btn btn-outline-secondary" href="<?= e($resetUrl) ?>"><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i> إعادة ضبط</a>
            <?php endif; ?>
        </div>
    </form>
    <div class="admin-export-bar">
        <div class="admin-results-status">
            <span class="admin-export-info"><i class="bi bi-journals" aria-hidden="true"></i> النتائج المطابقة: <strong><?= number_format($pagination['total']) ?></strong> طلب</span>
            <?php if ($hasActiveFilters): ?>
                <a class="admin-clear-filter-link" href="<?= e($resetUrl) ?>"><i class="bi bi-x-circle" aria-hidden="true"></i> إزالة التصفية</a>
            <?php endif; ?>
        </div>
        <div class="admin-export-actions">
            <a class="btn btn-sm btn-outline-primary" data-req-export="csv" href="<?= e($reqCsvExportUrl) ?>"><i class="bi bi-filetype-csv" aria-hidden="true"></i> تصدير CSV</a>
            <a class="btn btn-sm btn-outline-success" data-req-export="excel" href="<?= e($reqExcelExportUrl) ?>"><i class="bi bi-file-earmark-excel" aria-hidden="true"></i> تصدير Excel</a>
        </div>
    </div>
</section>
<div id="requests-table-region" class="admin-table-region">
    <div id="requests-table-loading" class="admin-table-loading" hidden aria-live="polite">
        <span class="spinner-border spinner-border-sm" aria-hidden="true"></span>
        <span>جاري تحديث جدول الطلبات...</span>
    </div>
    <div id="requests-table-error" class="alert alert-warning mb-2" role="alert" hidden>
        تعذر تحديث جدول الطلبات. يمكنك المحاولة مرة أخرى.
    </div>
    <div id="requests-table-content">
        <?= $renderRequestsTableRegion() ?>
    </div>
</div>
<script>
(() => {
    const region = document.getElementById('requests-table-region');
    const content = document.getElementById('requests-table-content');
    const loading = document.getElementById('requests-table-loading');
    const errorBox = document.getElementById('requests-table-error');
    const sortSelect = document.getElementById('request-sort-filter');
    const csvLink = document.querySelector('[data-req-export="csv"]');
    const excelLink = document.querySelector('[data-req-export="excel"]');
    if (!region || !content || !window.fetch || !window.history?.pushState) return;

    let inFlight = false;

    const syncControlsFromUrl = (urlObj) => {
        const currentSort = urlObj.searchParams.get('sort') || 'newest';
        if (sortSelect) {
            sortSelect.value = currentSort;
        }
        const updateExportHref = (el, fmt) => {
            if (!el) return;
            const expUrl = new URL(urlObj.href);
            expUrl.searchParams.delete('partial');
            expUrl.searchParams.delete('page');
            expUrl.searchParams.set('export', fmt);
            expUrl.hash = '';
            el.href = expUrl.pathname + expUrl.search;
        };
        updateExportHref(csvLink, 'csv');
        updateExportHref(excelLink, 'excel');
    };

    const loadTableRegion = async (targetHref, pushHistory) => {
        if (inFlight) return;
        inFlight = true;
        if (errorBox) errorBox.hidden = true;
        const loadingTimer = window.setTimeout(() => {
            region.classList.add('is-loading');
            if (loading) loading.hidden = false;
        }, 250);

        const targetUrl = new URL(targetHref, window.location.origin);
        const fetchUrl = new URL(targetUrl.href);
        fetchUrl.searchParams.set('partial', 'table');
        fetchUrl.hash = '';

        try {
            const response = await fetch(fetchUrl.toString(), {
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin'
            });
            if (!response.ok) throw new Error('Request failed: ' + response.status);
            const html = await response.text();
            const prevScrollX = window.scrollX;
            const prevScrollY = window.scrollY;
            content.innerHTML = html;
            if (pushHistory) {
                const cleanUrl = targetUrl.pathname + targetUrl.search + (targetUrl.hash || '#requests-table');
                history.pushState({ requestsHref: targetUrl.pathname + targetUrl.search }, '', cleanUrl);
            }
            syncControlsFromUrl(targetUrl);
            window.scrollTo({ left: prevScrollX, top: prevScrollY, behavior: 'auto' });
        } catch (err) {
            if (errorBox) errorBox.hidden = false;
        } finally {
            window.clearTimeout(loadingTimer);
            inFlight = false;
            region.classList.remove('is-loading');
            if (loading) loading.hidden = true;
        }
    };

    region.addEventListener('click', (event) => {
        if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) {
            return;
        }
        const link = event.target.closest('a.admin-sort-link, .pagination-summary a');
        if (!link || !region.contains(link)) return;
        event.preventDefault();
        loadTableRegion(link.href, true);
    });

    window.addEventListener('popstate', () => {
        loadTableRegion(window.location.href, false);
    });
})();
</script>
<?php footer_ui(); ?>
