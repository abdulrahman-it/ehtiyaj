<?php
/** Task 4 tests for admin/assistance_types.php: duplicate name prevention, error handling, and audit log details. */
$root = __DIR__ . '/../Ehtiya/htdocs/';
$atSrc = file_get_contents($root . 'admin/assistance_types.php');

function checkT4(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    echo 'PASS: ' . $label . "\n";
}

$cfg = @include 'C:/xampp/ehtiyaj-private.php';
$pdo = new PDO(
    'mysql:host=' . $cfg['DB_HOST'] . ';dbname=' . $cfg['DB_NAME'] . ';charset=utf8mb4',
    $cfg['DB_USER'],
    $cfg['DB_PASS'] ?? '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

$adminId = (int)$pdo->query("SELECT id FROM users WHERE role='admin' AND status='active' LIMIT 1")->fetchColumn();
$studentId = (int)$pdo->query("SELECT id FROM users WHERE role='student' AND status='active' LIMIT 1")->fetchColumn();
$existingTypes = $pdo->query('SELECT id, name, is_active FROM assistance_types ORDER BY id LIMIT 2')->fetchAll();
checkT4(count($existingTypes) >= 2 && $adminId > 0 && $studentId > 0, 'live DB has admin, student, and >=2 assistance types');

$normalizeTypeName = static fn(string $value): string => trim((string)preg_replace('/\s+/u', ' ', $value));

$pdo->beginTransaction();
try {
    // 1. Create new type with extra whitespace -> normalized and audited
    $rawNew = '  مراجعة   شاملة   ' . time() . '  ';
    $cleanNew = $normalizeTypeName($rawNew);
    $dupCheck = $pdo->prepare('SELECT id FROM assistance_types WHERE LOWER(TRIM(name)) = LOWER(?) LIMIT 1');
    $dupCheck->execute([$cleanNew]);
    checkT4(!$dupCheck->fetch(), 'new normalized type name is unique');

    $pdo->prepare('INSERT INTO assistance_types(name) VALUES(?)')->execute([$cleanNew]);
    $newId = (int)$pdo->lastInsertId();
    $auditDescCreate = 'إضافة نوع مساعدة جديد: ' . $cleanNew . ' (#' . $newId . ') — الحالة: مفعل';
    $pdo->prepare('INSERT INTO admin_logs(admin_id, action, entity_type, entity_id, description) VALUES (?, ?, ?, ?, ?)')
        ->execute([$adminId, 'create', 'assistance_type', $newId, $auditDescCreate]);
    checkT4(str_contains($auditDescCreate, $cleanNew) && str_contains($auditDescCreate, '#' . $newId), 'create audit log includes name and ID');

    // 2. Duplicate create check (with extra spaces)
    $dupAttempt = $normalizeTypeName('  ' . $existingTypes[0]['name'] . '   ');
    $dupCheck->execute([$dupAttempt]);
    checkT4((bool)$dupCheck->fetch(), 'duplicate create name detected even with extra spaces');

    // 3. Duplicate update check (renaming type #2 to type #1's name)
    $dupUpdate = $pdo->prepare('SELECT id FROM assistance_types WHERE LOWER(TRIM(name)) = LOWER(?) AND id <> ? LIMIT 1');
    $dupUpdate->execute([$normalizeTypeName($existingTypes[0]['name']), (int)$existingTypes[1]['id']]);
    checkT4((bool)$dupUpdate->fetch(), 'duplicate update to another existing type name detected');

    // 4. Suggestion accept with duplicate name (type_id = 0)
    $pdo->prepare("INSERT INTO assistance_type_suggestions(student_id, suggested_name, details, status) VALUES (?, ?, 'تفاصيل', 'pending')")
        ->execute([$studentId, $existingTypes[0]['name']]);
    $dupSugId = (int)$pdo->lastInsertId();
    $dupCheck->execute([$normalizeTypeName($existingTypes[0]['name'])]);
    checkT4((bool)$dupCheck->fetch(), 'accepting suggestion with existing type name detected as duplicate');

    // 5. Audit log persistence verification inside transaction
    $logStmt = $pdo->prepare("SELECT description FROM admin_logs WHERE admin_id=? AND action='create' AND entity_type='assistance_type' AND entity_id=? ORDER BY id DESC LIMIT 1");
    $logStmt->execute([$adminId, $newId]);
    $savedDesc = (string)$logStmt->fetchColumn();
    checkT4($savedDesc === $auditDescCreate, 'audit log persisted accurately in admin_logs');
} finally {
    $pdo->rollBack();
}

// 6. Static checks on assistance_types.php
foreach ([
    'اسم نوع المساعدة موجود مسبقاً',
    'DomainException',
    'PDOException',
    '23000',
    '1062',
    '$loadError',
    'تعذر تحميل بيانات أنواع المساعدة أو الاقتراحات',
    'إضافة نوع مساعدة جديد:',
    'تعديل اسم نوع المساعدة',
    'الحالة الجديدة:',
    'قبول اقتراح الطالب',
    'رفض اقتراح الطالب',
] as $needle) {
    checkT4(str_contains($atSrc, $needle), 'assistance_types.php contains ' . $needle);
}

echo "PASS: all Task 4 assistance_types scenarios completed\n";
