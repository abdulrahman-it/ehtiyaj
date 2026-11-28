<?php
/** Review one conversation report, show decision history & repeat-report context, and close open reports. */
require __DIR__.'/../includes/bootstrap.php';
require_once __DIR__ . '/includes/navigation.php';
need_role('admin');
$id = input_int('id', 'get');
$q = $pdo->prepare(
    'SELECT x.*, c.id cid, c.owner_id, c.helper_id, r.id AS request_id, r.title,'
    . ' u.full_name, ru.id AS reported_id, ru.full_name AS reported_name, rev.full_name AS reviewer_name'
    . ' FROM conversation_reports x'
    . ' JOIN conversations c ON c.id=x.conversation_id'
    . ' JOIN requests r ON r.id=c.request_id'
    . ' JOIN users u ON u.id=x.reporter_id'
    . ' LEFT JOIN users ru ON ru.id = CASE WHEN c.owner_id = x.reporter_id THEN c.helper_id ELSE c.owner_id END'
    . ' LEFT JOIN users rev ON rev.id = x.reviewed_by'
    . ' WHERE x.id=?'
);
$q->execute([$id]);
$r = $q->fetch();
if (!$r) {
    http_response_code(404);
    exit('غير موجود');
}
// Closing a report updates the report record only; conversation permissions remain governed by their own lifecycle.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    post_only();
    $note = trim(input_string('note'));
    try {
        // The conditional UPDATE makes repeated submissions idempotent; audit only a successful state change.
        $pdo->beginTransaction();
        $close = $pdo->prepare("UPDATE conversation_reports SET status='closed',reviewed_by=?,resolution_note=? WHERE id=? AND status='open'");
        $close->execute([me()['id'],$note ?: null,$id]);
        if ($close->rowCount() === 1) {
            $cleanNote = $note !== '' ? mb_strimwidth((string)preg_replace('/\s+/u', ' ', $note), 0, 180, '…') : '';
            $auditDesc = $cleanNote !== ''
                ? 'إغلاق البلاغ #' . $id . ' — قرار المراجعة: ' . $cleanNote
                : 'إغلاق البلاغ #' . $id . ' بدون ملاحظة حل';
            audit('review_report', 'report', $id, $auditDesc);
            $pdo->commit();
            flash('تم إغلاق البلاغ.');
        } else {
            $pdo->rollBack();
            flash('تمت مراجعة البلاغ مسبقًا.', 'warning');
        }
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[Ehtiyaj] Report review failed: '.$exception->getMessage());
        flash('تعذر إغلاق البلاغ. لم تُحفظ العملية.', 'danger');
    }
    $returnUrl = admin_detail_url('report_view.php', ['id' => $id, 'back_report_status' => input_string('back_report_status', 'get'), 'back_q' => input_string('back_q', 'get'), 'back_page' => input_string('back_page', 'get'), 'back_per_page' => input_string('back_per_page', 'get')]);
    go(substr($returnUrl, strlen(BASE_URL)));
}

$reportedId = (int)($r['reported_id'] ?? 0);
$prevStats = ['total_prev' => 0, 'open_prev' => 0, 'closed_prev' => 0];
$prevReports = [];
if ($reportedId > 0) {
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
    $prevStatStmt->execute([$id, $reportedId]);
    $statRow = $prevStatStmt->fetch();
    if (is_array($statRow)) {
        $prevStats = [
            'total_prev' => (int)($statRow['total_prev'] ?? 0),
            'open_prev' => (int)($statRow['open_prev'] ?? 0),
            'closed_prev' => (int)($statRow['closed_prev'] ?? 0),
        ];
    }

    $prevListStmt = $pdo->prepare(
        'SELECT x.id, x.conversation_id, x.status, x.reason, x.created_at, req.title
         FROM conversation_reports x
         JOIN conversations c ON c.id = x.conversation_id
         JOIN requests req ON req.id = c.request_id
         WHERE x.id <> ?
           AND (CASE WHEN c.owner_id = x.reporter_id THEN c.helper_id ELSE c.owner_id END) = ?
         ORDER BY x.created_at DESC, x.id DESC
         LIMIT 20'
    );
    $prevListStmt->execute([$id, $reportedId]);
    $seenConv = [];
    foreach ($prevListStmt->fetchAll() as $prevRow) {
        $cidKey = (int)$prevRow['conversation_id'];
        if (isset($seenConv[$cidKey])) {
            continue;
        }
        $seenConv[$cidKey] = true;
        $prevReports[] = $prevRow;
        if (count($prevReports) >= 5) {
            break;
        }
    }
}

$backParams = [
    'report_status' => input_string('back_report_status', 'get'),
    'q' => input_string('back_q', 'get'),
    'page' => input_int('back_page', 'get', 1),
    'per_page' => input_int('back_per_page', 'get', 20),
];
$backDetailParams = [
    'back_report_status' => input_string('back_report_status', 'get'),
    'back_q' => input_string('back_q', 'get'),
    'back_page' => input_int('back_page', 'get', 1),
    'back_per_page' => input_int('back_per_page', 'get', 20),
];

header_ui('تفاصيل البلاغ');?><?= admin_page_back_link('reports', $backParams) ?><?= admin_breadcrumbs([['label' => 'لوحة الإدارة', 'url' => admin_parent_url('dashboard')], ['label' => 'البلاغات', 'url' => admin_parent_url('reports', $backParams)], ['label' => 'تفاصيل البلاغ']]) ?><?= admin_page_intro('تفاصيل البلاغ', 'مراجعة سبب البلاغ وطرفَيه والانتقال إلى المحادثة المرتبطة.', 'flag') ?><section class="card admin-detail-card admin-report-summary">
    <div class="admin-report-title"><span class="admin-report-icon"><i class="bi bi-flag" aria-hidden="true"></i></span><div><span class="section-kicker">معلومات البلاغ #<?= (int)$id ?></span><h2>بلاغ عن: <?=e($r['title'])?></h2></div><?= status_badge($r['status']) ?></div>
    <dl class="admin-report-facts">
        <div><dt>المبلّغ</dt><dd><?=e($r['full_name'])?></dd></div>
        <div><dt>المبلّغ عنه</dt><dd><?=e((string)($r['reported_name'] ?? 'غير متوفر'))?></dd></div>
        <div><dt>الطلب المرتبط</dt><dd><?=e($r['title'])?></dd></div>
        <div><dt>رقم المحادثة</dt><dd>#<?= (int)$r['cid'] ?></dd></div>
        <div><dt>تاريخ تقديم البلاغ</dt><dd><?=e($r['created_at'] ? date('Y-m-d H:i', strtotime((string)$r['created_at'])) : '—')?></dd></div>
    </dl>
    <div class="admin-report-reason"><span>سبب البلاغ</span><p><?=nl2br(e($r['reason']))?></p></div>
    <div class="admin-detail-actions"><a class="btn btn-outline-primary" href="<?= e(admin_detail_url('reported_conversation.php', ['report_id' => $id] + $backDetailParams)) ?>"><i class="bi bi-chat-square-text" aria-hidden="true"></i> مراجعة المحادثة المرتبطة</a></div>
</section>
<section class="card admin-detail-card mt-3" aria-label="البلاغات السابقة على الطالب المبلّغ عنه">
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
        <div>
            <span class="section-kicker">سجل التكرار</span>
            <h2 class="h5 mb-0">البلاغات السابقة على الطالب المبلّغ عنه</h2>
        </div>
        <div class="d-flex flex-wrap align-items-center gap-2">
            <span class="badge text-bg-light border">الإجمالي: <?= $prevStats['total_prev'] ?></span>
            <span class="status-badge status-info">مفتوحة: <?= $prevStats['open_prev'] ?></span>
            <span class="status-badge status-secondary">مغلقة: <?= $prevStats['closed_prev'] ?></span>
            <?php if (!empty($r['reported_name'])): ?>
                <a class="btn btn-sm btn-outline-secondary" href="<?= e(admin_parent_url('reports', ['q' => $r['reported_name']])) ?>">عرض جميع بلاغات الطالب</a>
            <?php endif; ?>
        </div>
    </div>
    <?php if ($prevReports): ?>
        <div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>البلاغ</th><th>الطلب</th><th>المحادثة</th><th>التاريخ</th><th>الحالة</th><th></th></tr></thead><tbody>
        <?php foreach ($prevReports as $prev): ?><tr>
            <td>#<?= (int)$prev['id'] ?></td>
            <td><?= e($prev['title']) ?></td>
            <td>#<?= (int)$prev['conversation_id'] ?></td>
            <td><span class="text-secondary small"><?= e($prev['created_at'] ? date('Y-m-d', strtotime((string)$prev['created_at'])) : '—') ?></span></td>
            <td><?= status_badge($prev['status']) ?></td>
            <td><a class="btn btn-sm btn-outline-primary" href="<?= e(admin_detail_url('report_view.php', ['id' => (int)$prev['id']] + $backDetailParams)) ?>">عرض</a></td>
        </tr><?php endforeach; ?>
        </tbody></table></div>
    <?php else: ?>
        <p class="text-secondary mb-0">لا توجد بلاغات سابقة مسجلة على هذا الطالب في محادثات أخرى.</p>
    <?php endif; ?>
</section>
<?php if ($r['status'] === 'open') {?><section class="card admin-detail-card admin-report-action mt-3"><h2 class="h5">إغلاق البلاغ</h2><p class="text-secondary small">البلاغ ما زال مفتوحاً وبانتظار قرار المراجعة. يمكنك تسجيل ملاحظة توضح الإجراء المتخذ.</p><form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><textarea name="note" class="form-control mb-3" placeholder="ملاحظة الحل (اختياري)"></textarea><button class="btn btn-primary">إغلاق البلاغ</button></form></section><?php } else { ?><section class="card admin-detail-card mt-3" aria-label="سجل قرار الإدارة"><div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3"><div><span class="section-kicker">تمت المعالجة</span><h2 class="h5 mb-0">سجل قرار الإدارة</h2></div><?= status_badge('closed') ?></div><dl class="admin-report-facts"><div><dt>أُغلق بواسطة</dt><dd><?= e((string)($r['reviewer_name'] ?: ($r['reviewed_by'] ? 'المدير #' . (int)$r['reviewed_by'] : 'غير محدد'))) ?></dd></div><div><dt>تاريخ ووقت الإغلاق</dt><dd><?= e($r['updated_at'] ? date('Y-m-d H:i', strtotime((string)$r['updated_at'])) : '—') ?></dd></div></dl><div class="admin-report-reason"><span>ملاحظة القرار / الحل</span><p><?= ($r['resolution_note'] !== null && trim((string)$r['resolution_note']) !== '') ? nl2br(e((string)$r['resolution_note'])) : 'لم تُسجّل ملاحظة حل.' ?></p></div></section><?php } footer_ui();?>