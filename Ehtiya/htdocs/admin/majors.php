<?php
/** Admin editor for the JSON-backed major catalog; the database schema has no majors table. */
require __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/includes/navigation.php';
need_role('admin');
$normalizeMajorName = static fn(string $value): string => trim((string)preg_replace('/\s+/u', ' ', $value));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    post_only();
    $action = input_string('action');
    $error = '';
    $success = '';
    // Load the current file-backed list so each edit preserves all unrelated catalog entries.
    $catalog = major_catalog();
    if ($action === 'add') {
        $name = $normalizeMajorName(input_string('name'));
        if ($name === '' || mb_strlen($name) > 120) {
            $error = 'اسم التخصص مطلوب وبحد أقصى 120 حرفًا.';
        } else {
            $exists = false;
            $normalizedLower = mb_strtolower($name, 'UTF-8');
            foreach ($catalog as $major) {
                if (mb_strtolower($normalizeMajorName($major['name']), 'UTF-8') === $normalizedLower) {
                    $exists = true;
                    break;
                }
            }
            if ($exists) {
                $error = 'التخصص موجود في القائمة بالفعل.';
            } else {
                $catalog[] = ['name' => $name, 'active' => true];
                $success = 'أُضيف التخصص إلى قائمة التسجيل والتصفية.';
            }
        }
    } elseif ($action === 'toggle') {
        $name = trim(input_string('name'));
        $found = false;
        $toggledName = '';
        $newActive = false;
        foreach ($catalog as &$major) {
            if (hash_equals($major['name'], $name)) {
                $major['active'] = !$major['active'];
                $toggledName = $major['name'];
                $newActive = (bool)$major['active'];
                $found = true;
                break;
            }
        }
        unset($major);
        if (!$found) {
            $error = 'التخصص غير موجود.';
        } else {
            $success = 'حُدثت حالة التخصص. لن تتأثر قيم users.major أو لقطات الطلبات القديمة.';
        }
    } else {
        $error = 'الإجراء غير معروف.';
    }
    // Persist only a validated catalog change; the helper performs a locked atomic file replacement.
    if ($error === '' && !write_major_catalog($catalog)) {
        $error = 'تعذر حفظ القائمة. تحقق من صلاحية الكتابة إلى config/majors.json.';
        $success = '';
    }
    if ($error === '') {
        if ($action === 'add') {
            audit('add_major', 'major', null, 'إضافة تخصص جديد: ' . $name . ' — الحالة: مفعل');
        } else {
            $stateLabel = $newActive ? 'مفعل' : 'معطل';
            audit('toggle_major', 'major', null, ($newActive ? 'تفعيل' : 'تعطيل') . ' التخصص: ' . $toggledName . ' — الحالة الجديدة: ' . $stateLabel);
        }
    }
    if ($error !== '') {
        flash($error, 'danger');
    } elseif ($success !== '') {
        flash($success, 'success');
    }
    $returnUrl = admin_parent_url('majors');
    go(substr($returnUrl, strlen(BASE_URL)));
}
$catalog = major_catalog();
$studentCounts = [];
$requestCounts = [];
try {
    foreach ($pdo->query("SELECT major, COUNT(*) AS cnt FROM users WHERE role='student' AND major IS NOT NULL AND major <> '' GROUP BY major") as $uRow) {
        $studentCounts[(string)$uRow['major']] = (int)$uRow['cnt'];
    }
    foreach ($pdo->query("SELECT major, COUNT(*) AS cnt FROM requests WHERE major IS NOT NULL AND major <> '' GROUP BY major") as $rRow) {
        $requestCounts[(string)$rRow['major']] = (int)$rRow['cnt'];
    }
} catch (Throwable $exception) {
    error_log('[Ehtiyaj] Admin majors counts failed: ' . $exception->getMessage());
}
header_ui('إدارة التخصصات');
?>
<?= admin_page_back_link('dashboard') ?><?= admin_page_intro('إدارة التخصصات', 'القائمة معتمدة للتسجيل والتصفية وتغيير تخصص الطالب؛ تعطيل خيار لا يغيّر سجلات الطلبات السابقة.', 'mortarboard') ?>
<div class="card p-4 mb-4">
    <h2 class="h5">إضافة تخصص</h2>
    <form method="post" class="d-flex flex-wrap gap-2">
        <input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="action" value="add">
        <label class="visually-hidden" for="major-name">اسم التخصص</label>
        <input id="major-name" class="form-control flex-grow-1" name="name" maxlength="120" placeholder="اسم التخصص" required>
        <button class="btn btn-primary text-nowrap" type="submit">إضافة</button>
    </form>
</div>
<div class="card admin-data-card"><div class="table-responsive"><table class="table admin-majors-table"><colgroup><col style="width:40%"><col style="width:15%"><col style="width:15%"><col style="width:15%"><col style="width:15%"></colgroup><thead><tr><th>التخصص</th><th>عدد الطلاب</th><th>عدد الطلبات</th><th>الحالة</th><th>إجراء</th></tr></thead><tbody>
<?php foreach ($catalog as $major): ?>
<?php
    $mName = $major['name'];
    $sCount = $studentCounts[$mName] ?? 0;
    $rCount = $requestCounts[$mName] ?? 0;
    $confirmAttr = $major['active'] ? ' onsubmit="return confirm(' . e(json_encode('هل تريد تعطيل التخصص «' . $mName . '»؟ لن يظهر للتسجيل أو التصفية الجديدة، مع بقاء السجلات السابقة كما هي.', JSON_UNESCAPED_UNICODE)) . ');"' : '';
?>
<tr><td><?= e($mName) ?></td><td><span class="badge text-bg-light border"><?= $sCount ?></span></td><td><span class="badge text-bg-light border"><?= $rCount ?></span></td><td><?= status_badge($major['active'] ? 'active' : 'deactivated') ?></td><td><form method="post"<?= $confirmAttr ?>><input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="action" value="toggle"><input type="hidden" name="name" value="<?= e($mName) ?>"><button class="btn btn-sm btn-outline-<?= $major['active'] ? 'danger' : 'success' ?> text-nowrap" type="submit"><?= $major['active'] ? 'تعطيل' : 'تفعيل' ?></button></form></td></tr>
<?php endforeach; ?>
<?php if (!$catalog): ?><tr><td colspan="5" class="empty">لا توجد تخصصات في القائمة.</td></tr><?php endif; ?>
</tbody></table></div></div>
<?php footer_ui(); ?>
