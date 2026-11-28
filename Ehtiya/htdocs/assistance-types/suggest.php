<?php
/** Student proposal form; a suggestion is pending until an admin reviews it. */
require __DIR__.'/../includes/bootstrap.php';
need_role('student');
active_write();
$back = ui_back_context('profile');
$returnTo = input_string('return_to', 'get') === 'create' ? 'create' : '';
$cancelUrl = $returnTo === 'create' ? app_url('requests/create.php') : $back['url'];
$name = '';
$details = '';
$err = '';
$errField = '';
$isAjax = (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest')
    || str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
// Commit the suggestion and notices to active admins together so the review queue stays in sync.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    post_only();
    $name = trim(input_string('name'));
    $details = trim(input_string('details'));
    if (mb_strlen($name) < 2 || mb_strlen($name) > 100) {
        $err = 'اسم النوع مطلوب (من 2 إلى 100 حرف).';
        $errField = 'name';
    } elseif (mb_strlen($details) > 1000) {
        $err = 'تفاصيل الاقتراح يجب ألا تتجاوز 1000 حرف.';
        $errField = 'details';
    } else {
        try {
            $pdo->beginTransaction();
            if (!lock_active_student((int)me()['id'])) {
                throw new RuntimeException('الحساب لم يعد نشطًا.');
            }
            $dupType = $pdo->prepare('SELECT id, is_active FROM assistance_types WHERE LOWER(TRIM(name)) = LOWER(?) LIMIT 1');
            $dupType->execute([$name]);
            $existingType = $dupType->fetch();
            if ($existingType) {
                $errField = 'name';
                throw new RuntimeException((int)$existingType['is_active'] === 1 ? 'نوع المساعدة هذا موجود بالفعل في القائمة.' : 'نوع المساعدة هذا مسجل مسبقاً لدى الإدارة.');
            }
            $dupSuggestion = $pdo->prepare("SELECT id FROM assistance_type_suggestions WHERE status='pending' AND LOWER(TRIM(suggested_name)) = LOWER(?) LIMIT 1");
            $dupSuggestion->execute([$name]);
            if ($dupSuggestion->fetch()) {
                $errField = 'name';
                throw new RuntimeException('يوجد اقتراح مماثل قيد المراجعة حالياً.');
            }
            $pdo->prepare('INSERT INTO assistance_type_suggestions(student_id,suggested_name,details) VALUES(?,?,?)')->execute([me()['id'],$name,$details !== '' ? $details : null]);
            foreach ($pdo->query("SELECT id FROM users WHERE role='admin' AND status='active'") as $admin) {
                notify((int)$admin['id'], 'assistance_type_suggestion', 'اقتراح نوع مساعدة', 'ورد اقتراح جديد لمراجعته.', '/admin/assistance_types.php');
            }
            $pdo->commit();
            $successMsg = 'تم إرسال اقتراحك، وسيتم مراجعته من إدارة المنصة';
            if ($isAjax) {
                header('Content-Type: application/json; charset=UTF-8');
                echo json_encode(['ok' => true, 'message' => $successMsg], JSON_UNESCAPED_UNICODE);
                exit;
            }
            flash($successMsg);
            go($returnTo === 'create' ? '/requests/create.php' : '/assistance-types/suggest.php');
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if (!($exception instanceof RuntimeException) || $exception instanceof PDOException) {
                error_log('[Ehtiyaj] Assistance suggestion failed: '.$exception->getMessage());
                $errField = 'general';
            }
            $err = ($exception instanceof RuntimeException && !($exception instanceof PDOException))
                ? $exception->getMessage()
                : 'تعذر إرسال الاقتراح. لم تُحفظ العملية.';
        }
    }
    if ($isAjax && $err !== '') {
        http_response_code(422);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['ok' => false, 'field' => $errField ?: 'general', 'error' => $err], JSON_UNESCAPED_UNICODE);
        exit;
    }
}
header_ui('اقتراح نوع'); ?>
<?= page_back_link($cancelUrl, $returnTo === 'create' ? 'العودة إلى إنشاء طلب' : $back['label']) ?>
<header class="ux-page-header">
    <div><span class="eyebrow"><i class="bi bi-lightbulb" aria-hidden="true"></i> مشاركة المجتمع</span><h1>اقتراح نوع مساعدة</h1><p>سيصل الاقتراح إلى الإدارة للمراجعة ولا ينشر مباشرة.</p></div>
</header>
<section class="card suggestion-form-card">
    <?php if ($err !== ''): ?>
        <div class="alert alert-danger mb-3" role="alert"><i class="bi bi-exclamation-circle" aria-hidden="true"></i> <?= e($err) ?></div>
    <?php endif; ?>
    <form method="post"<?= $returnTo === 'create' ? ' action="' . e(app_url('assistance-types/suggest.php?return_to=create')) . '"' : '' ?>>
        <input type="hidden" name="csrf" value="<?=e(csrf())?>">
        <div class="suggestion-form-field"><label class="form-label" for="suggestion-name">اسم نوع المساعدة المقترح <span class="required" aria-hidden="true">*</span></label><input id="suggestion-name" name="name" minlength="2" maxlength="100" class="form-control" value="<?= e($name) ?>" required></div>
        <div class="suggestion-form-field"><label class="form-label" for="suggestion-details">تفاصيل أو سبب الاقتراح <span class="optional-label">اختياري</span></label><textarea id="suggestion-details" name="details" class="form-control" rows="3" maxlength="1000"><?= e($details) ?></textarea></div>
        <div class="d-flex flex-wrap gap-2"><button class="btn btn-primary" type="submit">إرسال الاقتراح</button><a class="btn btn-outline-secondary" href="<?= e($cancelUrl) ?>">إلغاء</a></div>
    </form>
</section>
<?php footer_ui(); ?>