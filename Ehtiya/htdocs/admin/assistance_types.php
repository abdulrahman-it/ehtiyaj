<?php
/** Manage assistance-type catalog records and review student suggestions. */
require __DIR__.'/../includes/bootstrap.php';
require_once __DIR__ . '/includes/navigation.php';
need_role('admin');
// Route the existing create, update, toggle, accept, and reject actions after CSRF validation.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    post_only();
    $normalizeTypeName = static fn(string $value): string => trim((string)preg_replace('/\s+/u', ' ', $value));
    $action = input_string('action');
    try {
        if ($action === 'create' || $action === 'update') {
            $name = $normalizeTypeName(input_string('name'));
            $id = input_int('id');
            if ($name === '' || mb_strlen($name) > 100 || ($action === 'update' && $id < 1)) {
                flash('اسم النوع مطلوب وبحد أقصى 100 حرف.', 'danger');
            } else {
                $pdo->beginTransaction();
                $entityExists = true;
                $changed = 1;
                if ($action === 'create') {
                    $dup = $pdo->prepare('SELECT id FROM assistance_types WHERE LOWER(TRIM(name)) = LOWER(?) LIMIT 1');
                    $dup->execute([$name]);
                    if ($dup->fetch()) {
                        throw new DomainException('اسم نوع المساعدة موجود مسبقاً');
                    }
                    $insert = $pdo->prepare('INSERT INTO assistance_types(name) VALUES(?)');
                    $insert->execute([$name]);
                    if ($insert->rowCount() !== 1) throw new RuntimeException('Type insert failed');
                    $entityId = (int)$pdo->lastInsertId();
                    $result = ['تمت إضافة نوع المساعدة.', 'success'];
                    audit('create', 'assistance_type', $entityId, 'إضافة نوع مساعدة جديد: ' . $name . ' (#' . $entityId . ') — الحالة: مفعل');
                } else {
                    $dup = $pdo->prepare('SELECT id FROM assistance_types WHERE LOWER(TRIM(name)) = LOWER(?) AND id <> ? LIMIT 1');
                    $dup->execute([$name, $id]);
                    if ($dup->fetch()) {
                        throw new DomainException('اسم نوع المساعدة موجود مسبقاً');
                    }
                    $update = $pdo->prepare('UPDATE assistance_types SET name=? WHERE id=?');
                    $update->execute([$name, $id]);
                    $changed = $update->rowCount();
                    if ($changed > 1) throw new RuntimeException('Unexpected type update count');
                    $result = ['تم تحديث نوع المساعدة.', 'success'];
                    if ($changed === 0) {
                        $exists = $pdo->prepare('SELECT id FROM assistance_types WHERE id=?');
                        $exists->execute([$id]);
                        if (!$exists->fetch()) {
                            $entityExists = false;
                            $result = ['نوع المساعدة غير موجود.', 'warning'];
                        } else {
                            $result = ['لم يتغير نوع المساعدة.', 'warning'];
                        }
                    }
                    $entityId = $id;
                    if ($entityExists && $changed === 1) {
                        audit('update', 'assistance_type', $entityId, 'تعديل اسم نوع المساعدة (#' . $entityId . ') إلى: ' . $name);
                    }
                }
                if (!$pdo->commit()) throw new RuntimeException('Commit failed');
                flash($result[0], $result[1]);
            }
        } elseif ($action === 'toggle') {
            $id = input_int('id');
            // Serialize a toggle so concurrent admins cannot derive a new state from the same stale value.
            $pdo->beginTransaction();
            $lock = $pdo->prepare('SELECT is_active, name FROM assistance_types WHERE id=? FOR UPDATE');
            $lock->execute([$id]);
            $type = $lock->fetch();
            $result = ['نوع المساعدة غير موجود.', 'warning'];
            if ($type) {
                $newState = (int)$type['is_active'] === 1 ? 0 : 1;
                $update = $pdo->prepare('UPDATE assistance_types SET is_active=? WHERE id=?');
                $update->execute([$newState, $id]);
                if ($update->rowCount() === 1) {
                    $stateLabel = $newState === 1 ? 'مفعل' : 'معطل';
                    $typeName = trim((string)($type['name'] ?? ''));
                    audit(
                        'toggle',
                        'assistance_type',
                        $id,
                        ($newState === 1 ? 'تفعيل' : 'تعطيل') . ' نوع المساعدة'
                        . ($typeName !== '' ? ': ' . $typeName : '')
                        . ' (#' . $id . ') — الحالة الجديدة: ' . $stateLabel
                    );
                    $result = ['تم تحديث حالة نوع المساعدة.', 'success'];
                } else {
                    $result = ['لم تتغير حالة نوع المساعدة.', 'warning'];
                }
            }
            if (!$pdo->commit()) throw new RuntimeException('Commit failed');
            flash($result[0], $result[1]);
        } elseif ($action === 'accept' || $action === 'reject') {
            $id = input_int('id');
            $pdo->beginTransaction();
            // Review only a still-pending suggestion; the lock protects the one-time decision and its result.
            $lock = $pdo->prepare("SELECT * FROM assistance_type_suggestions WHERE id=? AND status='pending' FOR UPDATE");
            $lock->execute([$id]);
            $suggestion = $lock->fetch();
            $result = ['الاقتراح غير موجود.', 'warning'];
            if ($suggestion) {
                $suggestedName = $normalizeTypeName((string)($suggestion['suggested_name'] ?? ''));
                if ($action === 'accept') {
                    $typeValue = optional_input_string('type_id');
                    if ($typeValue === null || !preg_match('/^[0-9]+$/D', $typeValue)) {
                        throw new DomainException('اختر نوع مساعدة صالحًا.');
                    }
                    $typeId = (int)$typeValue;
                    $targetTypeName = '';
                    if ($typeId === 0) {
                        if ($suggestedName === '' || mb_strlen($suggestedName) > 100) {
                            throw new DomainException('اسم النوع المقترح غير صالح.');
                        }
                        $dup = $pdo->prepare('SELECT id FROM assistance_types WHERE LOWER(TRIM(name)) = LOWER(?) LIMIT 1');
                        $dup->execute([$suggestedName]);
                        if ($dup->fetch()) {
                            throw new DomainException('اسم نوع المساعدة موجود مسبقاً');
                        }
                        $insert = $pdo->prepare('INSERT INTO assistance_types(name) VALUES(?)');
                        $insert->execute([$suggestedName]);
                        if ($insert->rowCount() !== 1) throw new RuntimeException('Type insert failed');
                        $typeId = (int)$pdo->lastInsertId();
                        $targetTypeName = $suggestedName;
                    } else {
                        $typeCheck = $pdo->prepare('SELECT id, name FROM assistance_types WHERE id=?');
                        $typeCheck->execute([$typeId]);
                        $existingTarget = $typeCheck->fetch();
                        if (!$existingTarget) {
                            throw new DomainException('نوع المساعدة المحدد غير موجود.');
                        }
                        $targetTypeName = trim((string)($existingTarget['name'] ?? ''));
                    }
                    $review = $pdo->prepare("UPDATE assistance_type_suggestions SET status='accepted',reviewed_by=?,resulting_type_id=? WHERE id=? AND status='pending'");
                    $review->execute([me()['id'], $typeId, $id]);
                } else {
                    $note = trim(input_string('note'));
                    $review = $pdo->prepare("UPDATE assistance_type_suggestions SET status='rejected',reviewed_by=?,note_review=? WHERE id=? AND status='pending'");
                    $review->execute([me()['id'], $note !== '' ? $note : null, $id]);
                }
                if ($review->rowCount() !== 1) {
                    throw new RuntimeException('تغيرت حالة الاقتراح.');
                }
                $accepted = $action === 'accept';
                notify((int)$suggestion['student_id'], $accepted ? 'assistance_type_suggestion_accepted' : 'assistance_type_suggestion_rejected', $accepted ? 'قُبل اقتراح نوع المساعدة' : 'رُفض اقتراح نوع المساعدة', $accepted ? 'اعتمد المدير اقتراحك.' : 'راجع المدير اقتراحك ولم يعتمده.');
                if ($accepted) {
                    audit(
                        'review_suggestion',
                        'suggestion',
                        $id,
                        'قبول اقتراح الطالب "' . $suggestedName . '" (#' . $id . ') وربطه بالنوع'
                        . ($targetTypeName !== '' ? ': ' . $targetTypeName : '')
                        . ' (#' . $typeId . ') — الحالة: مقبول'
                    );
                } else {
                    $cleanNote = $note !== '' ? mb_strimwidth((string)preg_replace('/\s+/u', ' ', $note), 0, 140, '…') : 'بدون ملاحظة';
                    audit(
                        'review_suggestion',
                        'suggestion',
                        $id,
                        'رفض اقتراح الطالب "' . $suggestedName . '" (#' . $id . ') — الحالة: مرفوض (' . $cleanNote . ')'
                    );
                }
                $result = [$accepted ? 'تم قبول الاقتراح.' : 'تم رفض الاقتراح.', 'success'];
            } else {
                $exists = $pdo->prepare('SELECT id FROM assistance_type_suggestions WHERE id=?');
                $exists->execute([$id]);
                if ($exists->fetch()) $result = ['سبق التعامل مع هذا الاقتراح؛ لم يحدث تغيير.', 'warning'];
            }
            if (!$pdo->commit()) throw new RuntimeException('Commit failed');
            flash($result[0], $result[1]);
        } else {
            flash('الإجراء المطلوب غير صالح.', 'warning');
        }
    } catch (DomainException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        flash($exception->getMessage(), 'danger');
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $isDuplicate = (string)$exception->getCode() === '23000' || (($exception->errorInfo[1] ?? null) === 1062);
        if ($isDuplicate) {
            flash('اسم نوع المساعدة موجود مسبقاً', 'danger');
        } else {
            error_log('[Ehtiyaj] Assistance type DB operation failed: ' . $exception->getMessage());
            flash('تعذر تنفيذ العملية في قاعدة البيانات. حاول مرة أخرى لاحقاً.', 'danger');
        }
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[Ehtiyaj] Assistance type operation failed: '.$exception->getMessage());
        flash('تعذر تأكيد التغيير. راجع الحالة قبل إعادة المحاولة.', 'danger');
    }
    $returnUrl = admin_parent_url('assistance-types', ['page' => input_string('page', 'get'), 'per_page' => input_string('per_page', 'get')]);
    go(substr($returnUrl, strlen(BASE_URL)));
}
if (array_key_exists('q', $_GET) && !is_string($_GET['q'])) {
    http_response_code(400);
    exit('عبارة البحث غير صالحة.');
}
$term = trim(input_string('q', 'get'));
$rawTypeStatus = input_string('type_status', 'get');
if ($rawTypeStatus !== '' && !in_array($rawTypeStatus, ['active', 'inactive'], true)) {
    http_response_code(400);
    exit('قيمة التصفية غير صالحة.');
}
$typeStatus = $rawTypeStatus;

$typeConditions = [];
$typeParams = [];
if ($term !== '') {
    $typeConditions[] = 't.name LIKE ?';
    $typeParams[] = '%' . $term . '%';
}
if ($typeStatus === 'active') {
    $typeConditions[] = 't.is_active = 1';
} elseif ($typeStatus === 'inactive') {
    $typeConditions[] = 't.is_active = 0';
}
$typeWhere = $typeConditions ? ' WHERE ' . implode(' AND ', $typeConditions) : '';

$loadError = false;
$types = [];
$allTypes = [];
$suggestions = [];
$suggestionCount = 0;
$suggestionPagination = pagination_state(0);
try {
    $typeStmt = $pdo->prepare(
        'SELECT t.id, t.name, t.is_active, t.created_at, t.updated_at, COUNT(r.id) AS request_count'
        . ' FROM assistance_types t'
        . ' LEFT JOIN requests r ON r.assistance_type_id = t.id'
        . $typeWhere
        . ' GROUP BY t.id, t.name, t.is_active, t.created_at, t.updated_at'
        . ' ORDER BY t.name'
    );
    $tIdx = 1;
    foreach ($typeParams as $param) {
        $typeStmt->bindValue($tIdx++, $param, PDO::PARAM_STR);
    }
    $typeStmt->execute();
    $types = $typeStmt->fetchAll();

    $allTypes = $typeConditions
        ? $pdo->query('SELECT id, name FROM assistance_types ORDER BY name')->fetchAll()
        : $types;

    $suggestionCount = (int)$pdo->query('SELECT COUNT(*) FROM assistance_type_suggestions')->fetchColumn();
    $suggestionPagination = pagination_state($suggestionCount);
    $suggestionQuery = $pdo->prepare(
        'SELECT s.id, s.student_id, s.suggested_name, s.details, s.status, s.resulting_type_id, s.note_review, s.created_at, u.full_name, rt.name AS resulting_type_name'
        . ' FROM assistance_type_suggestions s'
        . ' JOIN users u ON u.id=s.student_id'
        . ' LEFT JOIN assistance_types rt ON rt.id=s.resulting_type_id'
        . ' ORDER BY s.created_at DESC,s.id DESC LIMIT ? OFFSET ?'
    );
    $suggestionQuery->bindValue(1, $suggestionPagination['per_page'], PDO::PARAM_INT);
    $suggestionQuery->bindValue(2, $suggestionPagination['offset'], PDO::PARAM_INT);
    $suggestionQuery->execute();
    $suggestions = $suggestionQuery->fetchAll();
} catch (Throwable $exception) {
    error_log('[Ehtiyaj] Admin assistance types load failed: ' . $exception->getMessage());
    $loadError = true;
}
$hasActiveTypeFilters = $term !== '' || $typeStatus !== '';
$typeResetUrl = app_url('admin/assistance_types.php' . ($suggestionPagination['per_page'] !== 20 ? '?per_page=' . (int)$suggestionPagination['per_page'] : ''));
header_ui('أنواع المساعدة');?><?= admin_page_back_link('dashboard') ?><?= admin_page_intro('أنواع المساعدة', 'إدارة أنواع المساعدة ومراجعة اقتراحات الطلاب.', 'grid') ?><?php if ($loadError): ?><div class="alert alert-danger mb-3" role="alert"><i class="bi bi-exclamation-circle" aria-hidden="true"></i> تعذر تحميل بيانات أنواع المساعدة أو الاقتراحات. حاول مرة أخرى لاحقاً.</div><?php endif; ?><div class="card p-4 mb-3"><h5>إضافة نوع</h5><form method="post" class="d-flex flex-wrap gap-2"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="create"><input name="name" class="form-control flex-grow-1" maxlength="100" required aria-label="اسم نوع المساعدة الجديد" placeholder="اسم النوع"><button class="btn btn-primary text-nowrap">إضافة</button></form></div><section class="card admin-users-toolbar mb-3" aria-label="البحث والتصفية"><form method="get" class="d-flex flex-wrap admin-users-filter-grid" role="search"><input type="hidden" name="per_page" value="<?= (int)$suggestionPagination['per_page'] ?>"><div><label class="form-label" for="admin-type-search"><i class="bi bi-search" aria-hidden="true"></i> البحث في الأنواع</label><input id="admin-type-search" class="form-control" name="q" value="<?= e($term) ?>" placeholder="ابحث باسم نوع المساعدة"></div><div><label class="form-label" for="type-status-filter">حالة النوع</label><select class="form-select" id="type-status-filter" name="type_status"><option value="">كل الأنواع</option><option value="active" <?= $typeStatus === 'active' ? 'selected' : '' ?>>الأنواع المفعّلة فقط</option><option value="inactive" <?= $typeStatus === 'inactive' ? 'selected' : '' ?>>الأنواع المعطّلة فقط</option></select></div><div class="admin-users-filter-actions"><button type="submit" class="btn btn-primary"><i class="bi bi-funnel" aria-hidden="true"></i> تطبيق التصفية</button><?php if ($hasActiveTypeFilters): ?><a class="btn btn-outline-secondary" href="<?= e($typeResetUrl) ?>"><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i> إعادة ضبط</a><?php endif; ?></div></form><div class="admin-export-bar"><div class="admin-results-status"><span class="admin-export-info"><i class="bi bi-grid" aria-hidden="true"></i> النتائج المطابقة: <strong><?= number_format(count($types)) ?></strong> نوع</span><?php if ($hasActiveTypeFilters): ?><a class="admin-clear-filter-link" href="<?= e($typeResetUrl) ?>"><i class="bi bi-x-circle" aria-hidden="true"></i> إزالة التصفية</a><?php endif; ?></div></div></section><div class="card admin-data-card mb-4"><div class="table-responsive"><table class="table admin-types-table"><colgroup><col style="width:46%"><col style="width:20%"><col style="width:16%"><col style="width:18%"></colgroup><thead><tr><th>الاسم</th><th>عدد الطلبات المرتبطة</th><th>الحالة</th><th>إجراء</th></tr></thead><tbody><?php foreach ($types as $t) { $isActive = (int)$t['is_active'] === 1; ?><tr><td><form method="post" class="d-flex gap-2 align-items-center"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="update"><input type="hidden" name="id" value="<?=(int)$t['id']?>"><input name="name" class="form-control" maxlength="100" required aria-label="اسم نوع المساعدة" value="<?=e($t['name'])?>"><button class="btn btn-outline-primary text-nowrap">حفظ</button></form></td><td><span class="badge text-bg-light border"><?= (int)($t['request_count'] ?? 0) ?></span></td><td><?php if ($isActive): ?><span class="status-badge status-success">مفعل</span><?php else: ?><span class="status-badge status-secondary">معطل</span><?php endif; ?></td><td><form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?=(int)$t['id']?>"><button class="btn btn-sm <?= $isActive ? 'btn-outline-secondary' : 'btn-outline-success' ?> text-nowrap"><?= $isActive ? 'تعطيل' : 'تفعيل' ?></button></form></td></tr><?php }?><?php if (!$types): ?><tr><td colspan="4" class="empty"><?= $hasActiveTypeFilters ? 'لا توجد أنواع مساعدة مطابقة للتصفية.' : 'لا توجد أنواع مساعدة.' ?></td></tr><?php endif; ?></tbody></table></div></div><section class="mt-4" aria-label="اقتراحات الطلاب"><div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3"><h2 class="h4 mb-0">اقتراحات الطلاب</h2><span class="badge text-bg-light border">الإجمالي: <?= number_format($suggestionCount) ?></span></div><?php if ($suggestions): ?><div class="card admin-data-card mb-3"><div class="table-responsive"><table class="table admin-suggestions-table"><colgroup><col style="width:16%"><col style="width:26%"><col style="width:13%"><col style="width:14%"><col style="width:31%"></colgroup><thead><tr><th>الطالب</th><th>الاقتراح وملاحظة الطالب</th><th>تاريخ الإرسال</th><th>الحالة</th><th>إجراء المراجعة</th></tr></thead><tbody><?php foreach ($suggestions as $s) { $sStatus = (string)$s['status']; ?><tr><td><?=e($s['full_name'])?></td><td><strong><?=e($s['suggested_name'])?></strong><?php if (!empty($s['details'])): ?><div class="text-secondary small mt-1"><?=e($s['details'])?></div><?php endif; ?></td><td><span class="text-secondary small"><?=e($s['created_at'] ? date('Y-m-d H:i', strtotime((string)$s['created_at'])) : '—')?></span></td><td><span class="status-badge status-<?= e(status_class($sStatus)) ?>"><?=e(status_label((string)$s['status']))?></span></td><td><?php if ($sStatus === 'pending'): ?><div class="d-flex flex-column gap-2"><form method="post" class="d-flex flex-wrap gap-2 align-items-center" onsubmit="return confirm('هل تريد قبول هذا الاقتراح وتطبيق الخيار المحدد؟');"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="accept"><input type="hidden" name="id" value="<?=(int)$s['id']?>"><select class="form-select form-select-sm flex-grow-1" name="type_id" aria-label="نوع المساعدة للاقتراح"><option value="0">إنشاء نوع جديد</option><?php foreach ($allTypes as $t) {?><option value="<?=(int)$t['id']?>"><?=e($t['name'])?></option><?php }?></select><button class="btn btn-sm btn-success text-nowrap"><i class="bi bi-check-lg" aria-hidden="true"></i> قبول</button></form><form method="post" class="d-flex flex-wrap gap-2 align-items-center" onsubmit="return confirm('هل تريد رفض هذا الاقتراح؟');"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="reject"><input type="hidden" name="id" value="<?=(int)$s['id']?>"><input class="form-control form-control-sm flex-grow-1" name="note" aria-label="ملاحظة الرفض" placeholder="ملاحظة الرفض (اختياري)"><button class="btn btn-sm btn-outline-danger text-nowrap"><i class="bi bi-x-lg" aria-hidden="true"></i> رفض</button></form></div><?php elseif ($sStatus === 'accepted'): ?><span class="text-secondary small"><?= !empty($s['resulting_type_name']) ? 'مرتبط بالنوع: ' . e($s['resulting_type_name']) : 'تم قبول الاقتراح' ?></span><?php else: ?><span class="text-secondary small"><?= !empty($s['note_review']) ? 'ملاحظة الرفض: ' . e($s['note_review']) : 'تم رفض الاقتراح' ?></span><?php endif; ?></td></tr><?php } ?></tbody></table></div></div><?=pagination_ui($suggestionPagination, 'اقتراحات أنواع المساعدة')?><?php else: ?><div class="card admin-data-card p-4 text-center mb-3"><i class="bi bi-lightbulb fs-3 text-secondary mb-2" aria-hidden="true"></i><p class="fw-bold mb-1">لا توجد اقتراحات جديدة حالياً</p><p class="text-secondary small mb-0">ستظهر اقتراحات أنواع المساعدة الجديدة هنا عند إرسالها من الطلاب.</p></div><?php endif; ?></section><?php footer_ui();?>