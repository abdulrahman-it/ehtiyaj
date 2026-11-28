<?php
/** Paginated report queue joined to reporter, reported participant, conversation, and related request. */
require_once __DIR__.'/../includes/bootstrap.php';
require_once __DIR__ . '/includes/navigation.php';
need_role('admin');
if (array_key_exists('q', $_GET) && !is_string($_GET['q'])) {
    http_response_code(400);
    exit('عبارة البحث غير صالحة.');
}
$reportStatus = admin_filter_input('report_status');
$term = trim(input_string('q', 'get'));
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
if ($reportStatus !== '') {
    $conditions[] = 'x.status = ?';
    $params[] = $reportStatus;
}
if ($term !== '') {
    $searchPattern = '%' . $term . '%';
    $convTerm = ltrim($term, '#');
    if ($convTerm !== '' && ctype_digit($convTerm)) {
        $conditions[] = '(u.full_name LIKE ? OR ru.full_name LIKE ? OR r.title LIKE ? OR x.reason LIKE ? OR c.id = ?)';
        array_push($params, $searchPattern, $searchPattern, $searchPattern, $searchPattern, (int)$convTerm);
    } else {
        $conditions[] = '(u.full_name LIKE ? OR ru.full_name LIKE ? OR r.title LIKE ? OR x.reason LIKE ? OR CAST(c.id AS CHAR) LIKE ?)';
        array_push($params, $searchPattern, $searchPattern, $searchPattern, $searchPattern, $searchPattern);
    }
}
if ($dateFrom !== '') {
    $conditions[] = 'x.created_at >= ?';
    $params[] = $dateFrom . ' 00:00:00';
}
if ($dateTo !== '') {
    $conditions[] = 'x.created_at <= ?';
    $params[] = $dateTo . ' 23:59:59';
}

$where = $conditions ? ' WHERE ' . implode(' AND ', $conditions) : '';
$baseJoins = ' JOIN users u ON u.id=x.reporter_id'
    . ' JOIN conversations c ON c.id=x.conversation_id'
    . ' JOIN requests r ON r.id=c.request_id'
    . ' LEFT JOIN users ru ON ru.id = CASE WHEN c.owner_id = x.reporter_id THEN c.helper_id ELSE c.owner_id END';

$loadError = false;
$rows = [];
try {
    $count = $pdo->prepare('SELECT COUNT(*) FROM conversation_reports x' . $baseJoins . $where);
    $cIdx = 1;
    foreach ($params as $param) {
        $count->bindValue($cIdx++, $param, is_int($param) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $count->execute();
    $pagination = pagination_state((int)$count->fetchColumn());

    $q = $pdo->prepare('SELECT x.*, u.full_name, ru.full_name AS reported_name, c.id cid, r.title FROM conversation_reports x' . $baseJoins . $where . ' ORDER BY x.created_at DESC, x.id DESC LIMIT ? OFFSET ?');
    $index = 1;
    foreach ($params as $param) {
        $q->bindValue($index++, $param, is_int($param) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $q->bindValue($index++, $pagination['per_page'], PDO::PARAM_INT);
    $q->bindValue($index, $pagination['offset'], PDO::PARAM_INT);
    $q->execute();
    $rows = $q->fetchAll();
} catch (Throwable $exception) {
    error_log('[Ehtiyaj] Admin reports list failed: ' . $exception->getMessage());
    $loadError = true;
    $pagination = pagination_state(0);
}

$hasActiveFilters = $reportStatus !== '' || $term !== '' || $dateFrom !== '' || $dateTo !== '';
$resetUrl = app_url('admin/reports.php' . ($pagination['per_page'] !== 20 ? '?per_page=' . (int)$pagination['per_page'] : ''));

header_ui('البلاغات');
?>
<?= admin_page_back_link('dashboard') ?><?= admin_page_intro('البلاغات', 'راجع البلاغات وحالة كل منها، وتابع طرفَي المحادثة المرتبطة عند الحاجة.', 'flag') ?>
<section class="card admin-users-toolbar" id="reports-table" aria-label="البحث والتصفية">
    <form method="get" class="d-flex flex-wrap admin-users-filter-grid" role="search">
        <input type="hidden" name="per_page" value="<?= (int)$pagination['per_page'] ?>">
        <div>
            <label class="form-label" for="admin-report-search"><i class="bi bi-search" aria-hidden="true"></i> البحث في البلاغات</label>
            <input id="admin-report-search" class="form-control" name="q" value="<?= e($term) ?>" placeholder="ابحث بالمبلّغ، المبلّغ عنه، الطلب، السبب، أو رقم المحادثة">
        </div>
        <div>
            <label class="form-label" for="report-status-filter">حالة البلاغ</label>
            <select class="form-select" id="report-status-filter" name="report_status">
                <option value="">كل البلاغات</option>
                <option value="open" <?= $reportStatus === 'open' ? 'selected' : '' ?>>مفتوح</option>
                <option value="closed" <?= $reportStatus === 'closed' ? 'selected' : '' ?>>مغلق</option>
            </select>
        </div>
        <div>
            <label class="form-label" for="report-date-from">من تاريخ البلاغ</label>
            <input id="report-date-from" type="date" class="form-control" name="date_from" value="<?= e($dateFrom) ?>">
        </div>
        <div>
            <label class="form-label" for="report-date-to">إلى تاريخ البلاغ</label>
            <input id="report-date-to" type="date" class="form-control" name="date_to" value="<?= e($dateTo) ?>">
        </div>
        <div class="admin-users-filter-actions">
            <button type="submit" class="btn btn-primary"><i class="bi bi-funnel" aria-hidden="true"></i> تطبيق التصفية</button>
            <?php if ($hasActiveFilters): ?>
                <a class="btn btn-outline-secondary" href="<?= e($resetUrl) ?>"><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i> إعادة ضبط</a>
            <?php endif; ?>
        </div>
    </form>
    <div class="admin-export-bar">
        <div class="admin-results-status">
            <span class="admin-export-info"><i class="bi bi-flag" aria-hidden="true"></i> النتائج المطابقة: <strong><?= number_format($pagination['total']) ?></strong> بلاغ</span>
            <?php if ($hasActiveFilters): ?>
                <a class="admin-clear-filter-link" href="<?= e($resetUrl) ?>"><i class="bi bi-x-circle" aria-hidden="true"></i> إزالة التصفية</a>
            <?php endif; ?>
        </div>
    </div>
</section>
<div class="card admin-data-card"><div class="table-responsive"><table class="table admin-reports-table">
    <colgroup>
        <col style="width:13%">
        <col style="width:13%">
        <col style="width:18%">
        <col style="width:9%">
        <col style="width:20%">
        <col style="width:11%">
        <col style="width:9%">
        <col style="width:7%">
    </colgroup>
    <thead><tr><th>المبلّغ</th><th>المبلّغ عنه</th><th>عنوان الطلب</th><th>المحادثة</th><th>سبب البلاغ</th><th>تاريخ التقديم</th><th>الحالة</th><th></th></tr></thead><tbody>
<?php foreach ($rows as $r): ?><tr>
    <td><?=e($r['full_name'])?></td>
    <td><?=e((string)($r['reported_name'] ?? 'غير متوفر'))?></td>
    <td><?=e($r['title'])?></td>
    <td><span class="badge text-bg-light border">#<?= (int)$r['cid'] ?></span></td>
    <td><?=e(mb_strimwidth((string)$r['reason'], 0, 100, '…'))?></td>
    <td><span class="text-secondary small"><?=e($r['created_at'] ? date('Y-m-d H:i', strtotime((string)$r['created_at'])) : '—')?></span></td>
    <td><?=status_badge($r['status'])?></td>
    <td><a class="btn btn-sm btn-outline-primary" href="<?= e(admin_detail_url('report_view.php', ['id' => (int)$r['id'], 'back_report_status' => $reportStatus, 'back_q' => $term, 'back_page' => $pagination['page'], 'back_per_page' => $pagination['per_page']])) ?>">مراجعة</a></td>
</tr><?php endforeach; ?>
<?php if ($loadError): ?><tr><td colspan="8" class="empty" role="alert">تعذر تحميل البلاغات. حاول مرة أخرى لاحقًا.</td></tr><?php elseif (!$rows): ?><tr><td colspan="8" class="empty"><?= $hasActiveFilters ? 'لا توجد بلاغات مطابقة للتصفية.' : 'لا توجد بلاغات.' ?></td></tr><?php endif; ?>
</tbody></table></div></div>
<?php if (!$loadError): ?><?=pagination_ui($pagination, 'البلاغات')?><?php endif; ?>
<?php footer_ui(); ?>
