<?php
/** Student request creation handler and form, including optional image attachments. */
require __DIR__.'/../includes/bootstrap.php';
require __DIR__.'/../includes/upload.php';
need_role('student');
active_write();
$back = ui_back_context('mine');
// New requests can select only active assistance types.
$types = $pdo->query('SELECT * FROM assistance_types WHERE is_active=1 ORDER BY name')->fetchAll();
$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (request_body_exceeds_post_max()) {
        http_response_code(413);
        exit('حجم الطلب المرسل يتجاوز الحد المسموح. قلل حجم الصور وأعد المحاولة.');
    }
    post_only();
    try {
        // Track moved files so they can be removed if the matching database transaction fails.
        $saved = [];
        $pdo->beginTransaction();
        if (!lock_active_student((int)me()['id'])) {
            throw new RuntimeException('الحساب لم يعد نشطًا؛ تعذر نشر الطلب.');
        }
        $title = trim(input_string('title'));
        $desc = trim(input_string('description'));
        $type = input_int('assistance_type_id');
        $typeCheck = $pdo->prepare('SELECT id FROM assistance_types WHERE id=? AND is_active=1');
        $typeCheck->execute([$type]);
        if (!$typeCheck->fetch()) {
            throw new RuntimeException('اختر نوع مساعدة متاحًا.');
        }
        $subject = trim(input_string('subject'));
        if (mb_strlen($title) < 3 || mb_strlen($title) > 180 || mb_strlen($desc) < 10 || mb_strlen($desc) > 3000 || mb_strlen($subject) > 180) {
            throw new RuntimeException('تحقق من طول العنوان والمادة والوصف (الوصف 10 إلى 3000 حرف).');
        }
        // Insert the request first so each subsequent attachment can reference its generated ID.
        $q = $pdo->prepare('INSERT INTO requests(owner_id,assistance_type_id,major,subject,title,description) VALUES(?,?,?,?,?,?)');
        $q->execute([me()['id'],$type,me()['major'],$subject !== '' ? $subject : null,$title,$desc]);
        $id = $pdo->lastInsertId();
        $files = $_FILES['images'] ?? null;
        if ($files !== null) {
            if (!is_array($files) || !isset($files['name']) || !is_array($files['name'])
                || !isset($files['tmp_name'], $files['error'], $files['size'])
                || !is_array($files['tmp_name']) || !is_array($files['error']) || !is_array($files['size'])) {
                throw new RuntimeException('بيانات الصور غير صالحة.');
            }
            $names = $files['name'];
            if (count(array_filter($names, static fn($name) => is_string($name) && $name !== '')) > 3) {
                throw new RuntimeException('يمكن إرفاق ثلاث صور كحد أقصى.');
            }
            if (count($names) > 3) {
                throw new RuntimeException('يمكن إرفاق ثلاث صور كحد أقصى.');
            }
            for ($i = 0; $i < count($names); $i++) {
                if (!is_string($names[$i] ?? null)) {
                    throw new RuntimeException('بيانات الصور غير صالحة.');
                }
                if ($names[$i] === '') {
                    continue;
                }
                $one = [
                    'name' => $names[$i],
                    'tmp_name' => $files['tmp_name'][$i] ?? null,
                    'error' => $files['error'][$i] ?? UPLOAD_ERR_NO_FILE,
                    'size' => $files['size'][$i] ?? null,
                ];
                $im = save_image($one, 'requests');
                $saved[] = $im['path'];
                $pdo->prepare('INSERT INTO request_images(request_id,storage_path,mime_type,size_bytes,sort_order) VALUES(?,?,?,?,?)')->execute([$id,$im['path'],$im['mime'],$im['size'],$i]);
            }
        }
        // Alert active admins within the same transaction as the new request.
        $admins = $pdo->query("SELECT id FROM users WHERE role='admin' AND status='active'")->fetchAll();
        foreach ($admins as $a) {
            notify($a['id'], 'new_request', 'طلب جديد', 'تم نشر طلب مساعدة جديد.', '/admin/request_view.php?id='.$id);
        }$pdo->commit();
        flash('تم نشر طلبك بنجاح. يمكن للطلاب الآن تقديم عروض للمساعدة في طلبك.');
        go('/requests/view.php?id='.$id);
    } catch (Throwable $e) {
        // Roll back related rows and remove any files that were moved before the failure.
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }foreach (($saved ?? []) as $path) {
            $disk = __DIR__.'/..'.$path;
            if (is_file($disk)) {
                @unlink($disk);
            }
        }
        if (!($e instanceof RuntimeException) || $e instanceof PDOException) {
            error_log('[Ehtiyaj] Request creation failed: '.$e->getMessage());
        }
        $err = $e instanceof RuntimeException && !($e instanceof PDOException) ? $e->getMessage() : 'تعذر حفظ الطلب.';
    }
 }header_ui('إنشاء طلب');?>
<nav class="ux-breadcrumb" aria-label="مسار الصفحة"><a href="<?=e(home_url())?>">الرئيسية</a><i class="bi bi-chevron-left" aria-hidden="true"></i><span>إنشاء طلب</span></nav>
<?= page_back_link($back['url'], $back['label']) ?>
<header class="ux-page-header request-form-heading">
    <div><span class="eyebrow"><i class="bi bi-plus-circle"></i> طلب جديد</span><h1>إنشاء طلب مساعدة</h1><p>اشرح ما تحتاج إليه بوضوح؛ سيظهر طلبك للطلاب ويمكنهم إرسال عروضهم.</p></div>
</header>
<div class="request-form-layout">
    <aside class="request-form-aside">
        <span class="request-form-aside-icon"><i class="bi bi-lightbulb" aria-hidden="true"></i></span>
        <strong>طلب واضح يساعد الآخرين على مساعدتك</strong>
        <p>اذكر الموضوع وما الذي تحتاجه بالتحديد، وتجنب مشاركة معلوماتك الخاصة.</p>
    </aside>
    <div class="card request-form-card">
        <div class="request-form-card-heading"><span class="section-kicker">تفاصيل المساعدة</span><h2>معلومات الطلب</h2><p>الحقول المطلوبة موضحة بعلامة النجمة.</p></div>
        <?php if ($err) { echo '<div class="alert alert-danger" role="alert"><i class="bi bi-exclamation-circle" aria-hidden="true"></i> '.e($err).'</div>'; } ?>
        <form method="post" enctype="multipart/form-data" class="request-form">
            <input type="hidden" name="csrf" value="<?=e(csrf())?>">
            <section class="request-form-section" aria-labelledby="request-info-title">
                <div class="request-form-section-heading"><span class="request-form-step">01</span><div><h3 id="request-info-title">عن الطلب</h3><p>التصنيف الذي سيساعد الطلاب على العثور على احتياجك.</p></div></div>
                <div class="request-form-grid">
                    <div class="request-form-field"><label class="form-label" for="request-type">نوع المساعدة <span class="required" aria-hidden="true">*</span></label><select id="request-type" name="assistance_type_id" class="form-select" required><option value="">اختر نوعًا</option><?php foreach ($types as $t) {?><option value="<?=$t['id']?>"><?=e($t['name'])?></option><?php }?></select><div class="suggest-type-action-row"><button type="button" class="suggest-type-trigger" data-bs-toggle="modal" data-bs-target="#suggestTypeModal"><i class="bi bi-plus-circle" aria-hidden="true"></i><span>اقتراح نوع مساعدة جديد</span></button><noscript><a class="suggest-type-trigger" href="<?= e(app_url('assistance-types/suggest.php?return_to=create')) ?>"><i class="bi bi-plus-circle" aria-hidden="true"></i><span>اقتراح نوع مساعدة جديد</span></a></noscript></div><div id="suggest-success-banner" class="suggest-success-banner" role="status" hidden><i class="bi bi-check-circle-fill" aria-hidden="true"></i><span id="suggest-success-text"></span></div></div>
                    <div class="request-form-field"><label class="form-label" for="request-subject">المادة <span class="optional-label">اختياري</span></label><input id="request-subject" name="subject" class="form-control" maxlength="180" placeholder="مثال: قواعد البيانات"></div>
                    <div class="request-form-field request-major-field"><label class="form-label" for="request-major">التخصص</label><input id="request-major" class="form-control" value="<?=e(me()['major'])?>" readonly><small class="form-text">يُسجل الطلب على تخصص حسابك.</small></div>
                </div>
            </section>
            <section class="request-form-section" aria-labelledby="request-description-title">
                <div class="request-form-section-heading"><span class="request-form-step">02</span><div><h3 id="request-description-title">اشرح ما تحتاجه</h3><p>عنوان مختصر ووصف يمنح الطالب سياقًا كافيًا.</p></div></div>
                <div class="request-form-field"><label class="form-label" for="request-title">عنوان الطلب <span class="required" aria-hidden="true">*</span></label><input id="request-title" name="title" class="form-control" minlength="3" maxlength="180" data-count="180" required aria-describedby="title-help"><div class="field-meta"><small id="title-help">اختر عنوانًا واضحًا يلخص احتياجك.</small><small><span data-count-output>0</span>/180</small></div></div>
                <div class="request-form-field"><label class="form-label" for="request-description">التفاصيل <span class="required" aria-hidden="true">*</span></label><textarea id="request-description" name="description" class="form-control" rows="6" minlength="10" maxlength="3000" data-count="3000" required aria-describedby="description-help"></textarea><div class="field-meta"><small id="description-help">اشرح ما جربته ونوع المساعدة المطلوبة، دون مشاركة معلومات خاصة.</small><small><span data-count-output>0</span>/3000</small></div></div>
            </section>
            <section class="request-form-section request-upload-section" aria-labelledby="request-images-title">
                <div class="request-form-section-heading"><span class="request-form-step">03</span><div><h3 id="request-images-title">صور توضيحية <span class="optional-label">اختياري</span></h3><p>أرفق صورًا تساعد على شرح الطلب، إن وجدت.</p></div></div>
                <label class="upload-dropzone" for="request-images"><i class="bi bi-cloud-arrow-up" aria-hidden="true"></i><span><strong>اختر الصور لإرفاقها</strong><small>JPEG أو PNG أو WEBP · حتى 3 صور · 2MB للصورة</small></span><span class="upload-choose">اختيار الصور</span></label>
                <input id="request-images" name="images[]" type="file" accept="image/jpeg,image/png,image/webp" multiple data-image-preview="request-image-preview" aria-describedby="request-images-help" class="form-control visually-hidden">
                <div id="request-images-help" class="field-meta upload-file-count"><small>يمكنك متابعة الصور المختارة قبل النشر.</small><small data-file-count>0/3</small></div>
                <div id="request-image-preview" class="image-preview-grid" aria-live="polite"></div>
            </section>
            <div class="request-form-actions"><span><i class="bi bi-shield-check" aria-hidden="true"></i> راجع التفاصيل قبل نشر الطلب</span><button class="btn btn-primary" type="submit"><i class="bi bi-send" aria-hidden="true"></i> نشر الطلب</button></div>
        </form>
    </div>
</div>
<div class="modal fade ehtiyaj-modal" id="suggestTypeModal" tabindex="-1" aria-labelledby="suggestTypeModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form id="suggest-type-form" method="post" action="<?= e(app_url('assistance-types/suggest.php?return_to=create')) ?>" novalidate>
                <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
                <div class="modal-header">
                    <div class="ehtiyaj-modal-title-wrap">
                        <span class="ehtiyaj-modal-icon"><i class="bi bi-lightbulb" aria-hidden="true"></i></span>
                        <div>
                            <h2 class="modal-title h5 mb-0" id="suggestTypeModalLabel">اقتراح نوع مساعدة جديد</h2>
                            <p class="ehtiyaj-modal-subtitle mb-0">سيُراجع من إدارة المنصة قبل إتاحته للجميع</p>
                        </div>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="إغلاق"></button>
                </div>
                <div class="modal-body">
                    <div id="suggest-modal-alert" class="alert alert-danger py-2 px-3 small mb-3" role="alert" hidden></div>
                    <div class="mb-3">
                        <label class="form-label" for="modal-suggestion-name">اسم نوع المساعدة المقترح <span class="required" aria-hidden="true">*</span></label>
                        <input id="modal-suggestion-name" name="name" class="form-control" minlength="2" maxlength="100" required placeholder="مثال: مراجعة اختبار" aria-describedby="modal-suggestion-name-help modal-suggestion-name-error">
                        <div class="field-meta mt-1"><small id="modal-suggestion-name-help">مطلوب · من 2 إلى 100 حرف</small></div>
                        <div id="modal-suggestion-name-error" class="invalid-feedback"></div>
                    </div>
                    <div class="mb-0">
                        <label class="form-label" for="modal-suggestion-details">تفاصيل أو سبب الاقتراح <span class="optional-label">اختياري</span></label>
                        <textarea id="modal-suggestion-details" name="details" class="form-control ehtiyaj-modal-textarea" rows="4" maxlength="1000" placeholder="اشرح باختصار سبب الحاجة لهذا النوع" aria-describedby="modal-suggestion-details-error"></textarea>
                        <div id="modal-suggestion-details-error" class="invalid-feedback"></div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">إلغاء</button>
                    <button type="submit" id="suggest-submit-btn" class="btn btn-primary">
                        <span class="spinner-border spinner-border-sm me-1" id="suggest-submit-spinner" hidden aria-hidden="true"></span>
                        <span id="suggest-submit-label">إرسال الاقتراح</span>
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
<script>
(() => {
    const modalEl = document.getElementById('suggestTypeModal');
    const form = document.getElementById('suggest-type-form');
    const nameInput = document.getElementById('modal-suggestion-name');
    const detailsInput = document.getElementById('modal-suggestion-details');
    const nameErr = document.getElementById('modal-suggestion-name-error');
    const detailsErr = document.getElementById('modal-suggestion-details-error');
    const generalAlert = document.getElementById('suggest-modal-alert');
    const submitBtn = document.getElementById('suggest-submit-btn');
    const spinner = document.getElementById('suggest-submit-spinner');
    const submitLabel = document.getElementById('suggest-submit-label');
    const successBanner = document.getElementById('suggest-success-banner');
    const successText = document.getElementById('suggest-success-text');
    if (!modalEl || !form || !window.fetch) return;

    let inFlight = false;

    const clearErrors = () => {
        if (generalAlert) { generalAlert.hidden = true; generalAlert.textContent = ''; }
        [nameInput, detailsInput].forEach((el) => el && el.classList.remove('is-invalid'));
        [nameErr, detailsErr].forEach((el) => { if (el) el.textContent = ''; });
    };

    const showFieldError = (field, message) => {
        if (field === 'name' && nameInput && nameErr) {
            nameInput.classList.add('is-invalid');
            nameErr.textContent = message;
            nameInput.focus();
        } else if (field === 'details' && detailsInput && detailsErr) {
            detailsInput.classList.add('is-invalid');
            detailsErr.textContent = message;
            detailsInput.focus();
        } else if (generalAlert) {
            generalAlert.textContent = message;
            generalAlert.hidden = false;
        }
    };

    modalEl.addEventListener('shown.bs.modal', () => {
        clearErrors();
        if (nameInput) nameInput.focus();
    });

    modalEl.addEventListener('hidden.bs.modal', () => {
        clearErrors();
    });

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (inFlight) return;
        clearErrors();

        const nameVal = nameInput ? nameInput.value.trim() : '';
        const detailsVal = detailsInput ? detailsInput.value.trim() : '';
        if (nameVal.length < 2 || nameVal.length > 100) {
            showFieldError('name', 'اسم النوع مطلوب (من 2 إلى 100 حرف).');
            return;
        }
        if (detailsVal.length > 1000) {
            showFieldError('details', 'تفاصيل الاقتراح يجب ألا تتجاوز 1000 حرف.');
            return;
        }

        inFlight = true;
        if (submitBtn) submitBtn.disabled = true;
        if (spinner) spinner.hidden = false;
        if (submitLabel) submitLabel.textContent = 'جاري الإرسال...';

        try {
            const response = await fetch(form.action, {
                method: 'POST',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'application/json'
                },
                body: new FormData(form),
                credentials: 'same-origin'
            });
            const data = await response.json().catch(() => null);
            if (!response.ok || !data || !data.ok) {
                const msg = (data && data.error) ? data.error : 'تعذر إرسال الاقتراح. حاول مرة أخرى.';
                showFieldError((data && data.field) ? data.field : 'general', msg);
                return;
            }
            form.reset();
            if (window.bootstrap?.Modal) {
                window.bootstrap.Modal.getOrCreateInstance(modalEl).hide();
            }
            if (successBanner && successText) {
                successText.textContent = data.message || 'تم إرسال اقتراحك، وسيتم مراجعته من إدارة المنصة';
                successBanner.hidden = false;
            }
        } catch (err) {
            showFieldError('general', 'تعذر الاتصال بالخادم. حاول مرة أخرى.');
        } finally {
            inFlight = false;
            if (submitBtn) submitBtn.disabled = false;
            if (spinner) spinner.hidden = true;
            if (submitLabel) submitLabel.textContent = 'إرسال الاقتراح';
        }
    });
})();
</script>
<?php footer_ui();?>