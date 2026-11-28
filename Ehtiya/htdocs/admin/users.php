<?php
/** Search student accounts, inspect real-data analytics, export filtered lists, and apply status/major actions. */
require __DIR__.'/../includes/bootstrap.php';
require_once __DIR__ . '/includes/navigation.php';
need_role('admin');
if (array_key_exists('q', $_GET) && !is_string($_GET['q'])) {
    http_response_code(400);
    exit('عبارة البحث غير صالحة.');
}
$userStatus = admin_filter_input('user_status');
// Mutations are POST-only, CSRF-checked, and restricted to student records.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    post_only();
    $id = input_int('id');
    $action = input_string('action');
    try {
        // Lock the target row before changing a status so concurrent admin actions cannot overwrite each other.
        if ($action === 'status' && in_array(input_string('status'), ['active', 'suspended'], true)) {
            $status = input_string('status');
            $pdo->beginTransaction();
            $lock = $pdo->prepare("SELECT status FROM users WHERE id=? AND role='student' FOR UPDATE");
            $lock->execute([$id]);
            $user = $lock->fetch();
            $result = ['لم يُعثر على حساب الطالب.', 'warning'];
            if ($user && !in_array($user['status'], ['active', 'suspended'], true)) {
                $result = ['لا يمكن تغيير حالة هذا الحساب بهذه العملية.', 'warning'];
            } elseif ($user) {
                $update = $pdo->prepare("UPDATE users SET status=? WHERE id=? AND role='student' AND status IN ('active','suspended')");
                $update->execute([$status, $id]);
                if ($update->rowCount() === 1) {
                    audit($status === 'suspended' ? 'suspend' : 'reactivate', 'user', $id, 'تغيير حالة الحساب إلى '.$status);
                    $notificationType = $status === 'suspended' ? 'account_suspended' : 'account_reactivated';
                    $notificationTitle = $status === 'suspended' ? 'تم إيقاف الحساب مؤقتًا' : 'أُعيد تفعيل الحساب';
                    notify($id, $notificationType, $notificationTitle, $status === 'suspended' ? 'أوقف المدير حسابك مؤقتًا.' : 'أعاد المدير تفعيل حسابك.', '/student/account-status.php');
                    $result = ['تم تحديث حالة حساب الطالب.', 'success'];
                } else {
                    $result = ['لم تتغير حالة الحساب.', 'warning'];
                }
            }
            if (!$pdo->commit()) throw new RuntimeException('Commit failed');
            flash($result[0], $result[1]);
        // Major changes update the student's stored label only; request major snapshots remain untouched.
        } elseif ($action === 'major') {
            $major = trim(input_string('major'));
            $legacyLookup = $pdo->prepare("SELECT major FROM users WHERE id=? AND role='student'");
            $legacyLookup->execute([$id]);
            $currentMajor = $legacyLookup->fetchColumn();
            $keepsLegacy = is_string($currentMajor) && hash_equals($currentMajor, $major);
            if ($currentMajor === false) {
                flash('لم يُعثر على حساب الطالب.', 'warning');
            } elseif ($major !== '' && mb_strlen($major) <= 120 && (is_active_major($major) || $keepsLegacy)) {
                $pdo->beginTransaction();
                $lock = $pdo->prepare("SELECT id FROM users WHERE id=? AND role='student' FOR UPDATE");
                $lock->execute([$id]);
                $result = ['لم يُعثر على حساب الطالب.', 'warning'];
                if ($lock->fetch()) {
                    $change = $pdo->prepare("UPDATE users SET major=? WHERE id=? AND role='student'");
                    $change->execute([$major, $id]);
                    if ($change->rowCount() === 1) {
                        audit('change_major', 'user', $id, 'تغيير التخصص');
                        notify($id, 'major_changed', 'تم تحديث التخصص', 'غيّر المدير تخصصك إلى: ' . $major, '/student/profile.php');
                        $result = ['تم تحديث تخصص الطالب.', 'success'];
                    } else {
                        $result = ['لم يتغير تخصص الطالب.', 'warning'];
                    }
                }
                if (!$pdo->commit()) throw new RuntimeException('Commit failed');
                flash($result[0], $result[1]);
            } else {
                flash('اختر تخصصًا معتمدًا ونشطًا.', 'danger');
            }
        } else {
            flash('الإجراء المطلوب غير صالح.', 'warning');
        }
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[Ehtiyaj] Admin user operation failed: '.$exception->getMessage());
        flash('تعذر تأكيد التغيير. راجع حالة الحساب قبل إعادة المحاولة.', 'danger');
    }
    $returnUrl = admin_parent_url('users', ['q' => input_string('q', 'get'), 'page' => input_string('page', 'get'), 'per_page' => input_string('per_page', 'get'), 'user_status' => $userStatus]);
    go(substr($returnUrl, strlen(BASE_URL)));
}
// Prepare a paginated, parameterized search; form filters are preserved in detail-return links.
$term = trim(input_string('q', 'get'));
$majors = active_majors();
$searchPattern = '%'.$term.'%';
$emailFilter = trim(input_string('email', 'get'));
$majorFilter = trim(input_string('major', 'get'));
$dateFrom = '';
if (trim(input_string('date_from', 'get')) !== '') {
    $rawDateFrom = trim(input_string('date_from', 'get'));
    $dtFrom = DateTimeImmutable::createFromFormat('Y-m-d', $rawDateFrom);
    if ($dtFrom && $dtFrom->format('Y-m-d') === $rawDateFrom) {
        $dateFrom = $rawDateFrom;
    }
}
$dateTo = '';
if (trim(input_string('date_to', 'get')) !== '') {
    $rawDateTo = trim(input_string('date_to', 'get'));
    $dtTo = DateTimeImmutable::createFromFormat('Y-m-d', $rawDateTo);
    if ($dtTo && $dtTo->format('Y-m-d') === $rawDateTo) {
        $dateTo = $rawDateTo;
    }
}
$exportFormat = input_string('export', 'get');
$activityState = admin_filter_input('activity_state');

$whereClauses = ["role='student'", '(full_name LIKE ? OR email LIKE ? OR major LIKE ?)'];
$filterParams = [$searchPattern, $searchPattern, $searchPattern];
if ($userStatus !== '') {
    $whereClauses[] = 'status = ?';
    $filterParams[] = $userStatus;
}
if ($emailFilter !== '') {
    $whereClauses[] = 'email LIKE ?';
    $filterParams[] = '%' . $emailFilter . '%';
}
if ($majorFilter !== '') {
    $whereClauses[] = 'major = ?';
    $filterParams[] = $majorFilter;
}
if ($dateFrom !== '') {
    $whereClauses[] = 'created_at >= ?';
    $filterParams[] = $dateFrom . ' 00:00:00';
}
if ($dateTo !== '') {
    $whereClauses[] = 'created_at <= ?';
    $filterParams[] = $dateTo . ' 23:59:59';
}
if ($activityState === 'active_30') {
    $whereClauses[] = "status = 'active' AND last_activity_at IS NOT NULL AND last_activity_at >= NOW() - INTERVAL 30 DAY";
} elseif ($activityState === 'inactive_30_60') {
    $whereClauses[] = "status = 'active' AND last_activity_at IS NOT NULL AND last_activity_at < NOW() - INTERVAL 30 DAY AND last_activity_at >= NOW() - INTERVAL 60 DAY";
} elseif ($activityState === 'inactive_60_90') {
    $whereClauses[] = "status = 'active' AND last_activity_at IS NOT NULL AND last_activity_at < NOW() - INTERVAL 60 DAY AND last_activity_at >= NOW() - INTERVAL 90 DAY";
} elseif ($activityState === 'inactive_90_plus') {
    $whereClauses[] = "status = 'active' AND last_activity_at IS NOT NULL AND last_activity_at < NOW() - INTERVAL 90 DAY";
} elseif ($activityState === 'never') {
    $whereClauses[] = 'last_activity_at IS NULL';
}
$whereSql = implode(' AND ', $whereClauses);

// Export matching student records (CSV UTF-8 with BOM or Excel .xls) without sensitive fields.
if (in_array($exportFormat, ['csv', 'excel'], true)) {
    $csvSafe = static function (string $value): string {
        $trimmed = ltrim($value);
        if ($trimmed !== '' && in_array($trimmed[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $value;
        }
        return $value;
    };
    try {
        $exportStmt = $pdo->prepare("SELECT id, full_name, email, major, status, last_activity_at, created_at FROM users WHERE {$whereSql} ORDER BY created_at DESC, id DESC");
        $exportStmt->execute($filterParams);
        $exportRows = $exportStmt->fetchAll();
    } catch (Throwable $exception) {
        error_log('[Ehtiyaj] Admin student export failed: ' . $exception->getMessage());
        http_response_code(500);
        exit('تعذر تصدير بيانات الطلاب حاليًا.');
    }
    $statusMap = ['active' => 'نشط', 'suspended' => 'موقوف مؤقتًا', 'deactivated' => 'معطل/محذوف ذاتيًا'];
    $stamp = date('Ymd-His');
    if ($exportFormat === 'csv') {
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="ehtiyaj-students-' . $stamp . '.csv"');
        header('X-Content-Type-Options: nosniff');
        $out = fopen('php://output', 'wb');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['المعرف', 'الاسم الكامل', 'البريد الإلكتروني', 'التخصص', 'حالة الحساب', 'آخر نشاط', 'تاريخ التسجيل']);
        foreach ($exportRows as $row) {
            $lastAct = !empty($row['last_activity_at']) ? (string)$row['last_activity_at'] : 'لم يسجل نشاط بعد';
            fputcsv($out, [
                (string)$row['id'],
                $csvSafe((string)$row['full_name']),
                $csvSafe((string)$row['email']),
                $csvSafe((string)$row['major']),
                $statusMap[$row['status']] ?? (string)$row['status'],
                $csvSafe($lastAct),
                (string)$row['created_at'],
            ]);
        }
        fclose($out);
        exit;
    }
    header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
    header('Content-Disposition: attachment; filename="ehtiyaj-students-' . $stamp . '.xls"');
    header('X-Content-Type-Options: nosniff');
    echo "\xEF\xBB\xBF";
    echo '<html lang="ar" dir="rtl"><head><meta charset="utf-8"></head><body><table border="1"><thead><tr><th>المعرف</th><th>الاسم الكامل</th><th>البريد الإلكتروني</th><th>التخصص</th><th>حالة الحساب</th><th>آخر نشاط</th><th>تاريخ التسجيل</th></tr></thead><tbody>';
    foreach ($exportRows as $row) {
        $lastAct = !empty($row['last_activity_at']) ? (string)$row['last_activity_at'] : 'لم يسجل نشاط بعد';
        echo '<tr>';
        echo '<td>' . e((string)$row['id']) . '</td>';
        echo '<td>' . e($csvSafe((string)$row['full_name'])) . '</td>';
        echo '<td>' . e($csvSafe((string)$row['email'])) . '</td>';
        echo '<td>' . e($csvSafe((string)$row['major'])) . '</td>';
        echo '<td>' . e($statusMap[$row['status']] ?? (string)$row['status']) . '</td>';
        echo '<td>' . e($csvSafe($lastAct)) . '</td>';
        echo '<td>' . e((string)$row['created_at']) . '</td>';
        echo '</tr>';
    }
    echo '</tbody></table></body></html>';
    exit;
}

$loadError = false;
$rows = [];
$pagination = pagination_state(0);
$emptyMessage = '';
try {
    $count = $pdo->prepare("SELECT COUNT(*) FROM users WHERE {$whereSql}");
    $count->execute($filterParams);
    $pagination = pagination_state((int)$count->fetchColumn());
    $q = $pdo->prepare("SELECT id,full_name,email,major,status,last_activity_at,created_at FROM users WHERE {$whereSql} ORDER BY created_at DESC,id DESC LIMIT ? OFFSET ?");
    $paramIndex = 1;
    foreach ($filterParams as $param) $q->bindValue($paramIndex++, $param, PDO::PARAM_STR);
    $q->bindValue($paramIndex++, $pagination['per_page'], PDO::PARAM_INT);
    $q->bindValue($paramIndex, $pagination['offset'], PDO::PARAM_INT);
    $q->execute();
    $rows = $q->fetchAll();
    if (!$rows) {
        $hasFilters = $term !== '' || $emailFilter !== '' || $userStatus !== '' || $majorFilter !== '' || $dateFrom !== '' || $dateTo !== '' || $activityState !== '';
        $studentCount = !$hasFilters ? $pagination['total'] : (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role='student'")->fetchColumn();
        $emptyMessage = $studentCount === 0 ? 'لا توجد حسابات طلاب مسجلة.' : 'لا توجد حسابات مطابقة للبحث أو التصفية.';
    }
} catch (Throwable $exception) {
    error_log('[Ehtiyaj] Admin user list failed: '.$exception->getMessage());
    http_response_code(500);
    $loadError = true;
    $rows = [];
}

header_ui('المستخدمون');

// Real-time statistics and chart datasets from the users table (role = 'student').
$statsError = false;
$stats = [
    'total' => null,
    'active_count' => null,
    'suspended_count' => null,
    'deactivated_count' => null,
    'today_count' => null,
    'month_count' => null,
    'act_30' => null,
    'act_30_60' => null,
    'act_60_90' => null,
    'act_90_plus' => null,
    'act_never' => null,
];
$periodStats = ['today' => 0, 'week' => 0, 'this_month' => 0, 'last_month' => 0];
$monthlyGrowth = [];
$majorDistribution = [];
$availableMajors = $majors;

try {
    $statQuery = $pdo->query("SELECT
        COUNT(*) AS total,
        COUNT(CASE WHEN status = 'active' THEN 1 END) AS active_count,
        COUNT(CASE WHEN status = 'suspended' THEN 1 END) AS suspended_count,
        COUNT(CASE WHEN status = 'deactivated' THEN 1 END) AS deactivated_count,
        COUNT(CASE WHEN created_at >= CURDATE() AND created_at < CURDATE() + INTERVAL 1 DAY THEN 1 END) AS today_count,
        COUNT(CASE WHEN created_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01') AND created_at < DATE_FORMAT(CURDATE(), '%Y-%m-01') + INTERVAL 1 MONTH THEN 1 END) AS month_count,
        COUNT(CASE WHEN created_at >= CURDATE() - INTERVAL 6 DAY AND created_at < CURDATE() + INTERVAL 1 DAY THEN 1 END) AS week_count,
        COUNT(CASE WHEN created_at >= DATE_FORMAT(CURDATE() - INTERVAL 1 MONTH, '%Y-%m-01') AND created_at < DATE_FORMAT(CURDATE(), '%Y-%m-01') THEN 1 END) AS last_month_count,
        COUNT(CASE WHEN status = 'active' AND last_activity_at IS NOT NULL AND last_activity_at >= NOW() - INTERVAL 30 DAY THEN 1 END) AS act_30,
        COUNT(CASE WHEN status = 'active' AND last_activity_at IS NOT NULL AND last_activity_at < NOW() - INTERVAL 30 DAY AND last_activity_at >= NOW() - INTERVAL 60 DAY THEN 1 END) AS act_30_60,
        COUNT(CASE WHEN status = 'active' AND last_activity_at IS NOT NULL AND last_activity_at < NOW() - INTERVAL 60 DAY AND last_activity_at >= NOW() - INTERVAL 90 DAY THEN 1 END) AS act_60_90,
        COUNT(CASE WHEN status = 'active' AND last_activity_at IS NOT NULL AND last_activity_at < NOW() - INTERVAL 90 DAY THEN 1 END) AS act_90_plus,
        COUNT(CASE WHEN last_activity_at IS NULL THEN 1 END) AS act_never
        FROM users WHERE role = 'student'");
    $statRow = $statQuery ? $statQuery->fetch() : false;
    if (is_array($statRow)) {
        foreach (array_keys($stats) as $k) {
            if (isset($statRow[$k]) && is_numeric($statRow[$k])) {
                $stats[$k] = (int)$statRow[$k];
            }
        }
        $periodStats = [
            'today' => (int)($statRow['today_count'] ?? 0),
            'week' => (int)($statRow['week_count'] ?? 0),
            'this_month' => (int)($statRow['month_count'] ?? 0),
            'last_month' => (int)($statRow['last_month_count'] ?? 0),
        ];
    } else {
        $statsError = true;
    }

    $monthBuckets = [];
    $arabicMonths = [
        '01' => 'يناير', '02' => 'فبراير', '03' => 'مارس', '04' => 'أبريل',
        '05' => 'مايو', '06' => 'يونيو', '07' => 'يوليو', '08' => 'أغسطس',
        '09' => 'سبتمبر', '10' => 'أكتوبر', '11' => 'نوفمبر', '12' => 'ديسمبر',
    ];
    for ($i = 5; $i >= 0; $i--) {
        $ym = date('Y-m', strtotime("-{$i} months"));
        $mCode = substr($ym, 5, 2);
        $monthBuckets[$ym] = ['ym' => $ym, 'label' => ($arabicMonths[$mCode] ?? $mCode) . ' ' . substr($ym, 0, 4), 'short' => $arabicMonths[$mCode] ?? $mCode, 'count' => 0];
    }
    $growthStmt = $pdo->query("SELECT DATE_FORMAT(created_at, '%Y-%m') AS ym, COUNT(*) AS cnt FROM users WHERE role='student' AND created_at >= DATE_FORMAT(CURDATE() - INTERVAL 5 MONTH, '%Y-%m-01') GROUP BY ym ORDER BY ym ASC");
    if ($growthStmt) {
        foreach ($growthStmt->fetchAll() as $gRow) {
            $ym = (string)($gRow['ym'] ?? '');
            if (isset($monthBuckets[$ym])) {
                $monthBuckets[$ym]['count'] = (int)$gRow['cnt'];
            }
        }
    }
    $monthlyGrowth = array_values($monthBuckets);

    $majorStmt = $pdo->query("SELECT major, COUNT(*) AS cnt FROM users WHERE role='student' GROUP BY major ORDER BY cnt DESC, major ASC");
    if ($majorStmt) {
        $majorDistribution = $majorStmt->fetchAll();
        foreach ($majorDistribution as $mRow) {
            $mName = (string)($mRow['major'] ?? '');
            if ($mName !== '' && !in_array($mName, $availableMajors, true)) {
                $availableMajors[] = $mName;
            }
        }
    }
} catch (Throwable $exception) {
    error_log('[Ehtiyaj] Admin student analytics failed: ' . $exception->getMessage());
    $statsError = true;
}

$activeFilterParams = array_filter([
    'q' => $term,
    'email' => $emailFilter,
    'user_status' => $userStatus,
    'major' => $majorFilter,
    'date_from' => $dateFrom,
    'date_to' => $dateTo,
    'activity_state' => $activityState,
], static fn($v): bool => $v !== '');
$csvExportUrl = app_url('admin/users.php?' . http_build_query($activeFilterParams + ['export' => 'csv'], '', '&', PHP_QUERY_RFC3986));
$excelExportUrl = app_url('admin/users.php?' . http_build_query($activeFilterParams + ['export' => 'excel'], '', '&', PHP_QUERY_RFC3986));
$hasActiveFilters = count($activeFilterParams) > 0;

$todayDate = date('Y-m-d');
$weekStartDate = date('Y-m-d', strtotime('-6 days'));
$monthStartDate = date('Y-m-01');
$monthEndDate = date('Y-m-t');
$lastMonthStartDate = date('Y-m-01', strtotime('first day of last month'));
$lastMonthEndDate = date('Y-m-t', strtotime('last day of last month'));
$perPageParam = $pagination['per_page'] !== 20 ? ['per_page' => $pagination['per_page']] : [];
$statCardUrl = static function (array $params) use ($perPageParam): string {
    $merged = array_merge($params, $perPageParam);
    $query = $merged ? '?' . http_build_query($merged, '', '&', PHP_QUERY_RFC3986) : '';
    return app_url('admin/users.php' . $query . '#users-table');
};
$chartFilterUrl = static function (array $overrides) use ($activeFilterParams, $perPageParam): string {
    $base = $activeFilterParams;
    foreach ($overrides as $k => $v) {
        if ($v === '' || $v === null) {
            unset($base[$k]);
        } else {
            $base[$k] = $v;
        }
    }
    $merged = array_merge($base, $perPageParam);
    $query = $merged ? '?' . http_build_query($merged, '', '&', PHP_QUERY_RFC3986) : '';
    return app_url('admin/users.php' . $query . '#users-table');
};

$isTotalActive = !$hasActiveFilters;
$hasOtherFilters = $term !== '' || $emailFilter !== '' || $majorFilter !== '' || $dateFrom !== '' || $dateTo !== '' || $userStatus !== '';
$isActiveOnly = $userStatus === 'active' && $term === '' && $emailFilter === '' && $majorFilter === '' && $dateFrom === '' && $dateTo === '' && $activityState === '';
$isSuspendedOnly = $userStatus === 'suspended' && $term === '' && $emailFilter === '' && $majorFilter === '' && $dateFrom === '' && $dateTo === '' && $activityState === '';
$isDeactivatedOnly = $userStatus === 'deactivated' && $term === '' && $emailFilter === '' && $majorFilter === '' && $dateFrom === '' && $dateTo === '' && $activityState === '';
$isTodayOnly = $dateFrom === $todayDate && $dateTo === $todayDate && $userStatus === '' && $term === '' && $emailFilter === '' && $majorFilter === '' && $activityState === '';
$isWeekOnly = $dateFrom === $weekStartDate && $dateTo === $todayDate && $userStatus === '' && $term === '' && $emailFilter === '' && $majorFilter === '' && $activityState === '';
$isMonthOnly = $dateFrom === $monthStartDate && $dateTo === $monthEndDate && $userStatus === '' && $term === '' && $emailFilter === '' && $majorFilter === '' && $activityState === '';
$isLastMonthOnly = $dateFrom === $lastMonthStartDate && $dateTo === $lastMonthEndDate && $userStatus === '' && $term === '' && $emailFilter === '' && $majorFilter === '' && $activityState === '';

$activeViewLabel = 'جميع الطلاب';
if ($isActiveOnly) {
    $activeViewLabel = 'الطلاب النشطون';
} elseif ($isSuspendedOnly) {
    $activeViewLabel = 'الطلاب الموقوفون مؤقتًا';
} elseif ($isDeactivatedOnly) {
    $activeViewLabel = 'الحسابات المحذوفة / المعطلة';
} elseif ($isTodayOnly) {
    $activeViewLabel = 'طلاب جدد اليوم (' . $todayDate . ')';
} elseif ($isWeekOnly) {
    $activeViewLabel = 'طلاب آخر 7 أيام';
} elseif ($isMonthOnly) {
    $activeViewLabel = 'طلاب جدد خلال الشهر الحالي';
} elseif ($isLastMonthOnly) {
    $activeViewLabel = 'طلاب الشهر السابق';
} elseif ($majorFilter !== '' && $userStatus === '' && $term === '' && $emailFilter === '' && $dateFrom === '' && $dateTo === '') {
    $activeViewLabel = 'تخصص: ' . $majorFilter;
} elseif ($activityState === 'active_30' && !$hasOtherFilters) {
    $activeViewLabel = 'نشط خلال آخر 30 يوماً';
} elseif ($activityState === 'inactive_30_60' && !$hasOtherFilters) {
    $activeViewLabel = 'غير نشط منذ 30 إلى 60 يوماً';
} elseif ($activityState === 'inactive_60_90' && !$hasOtherFilters) {
    $activeViewLabel = 'غير نشط منذ 60 إلى 90 يوماً';
} elseif ($activityState === 'inactive_90_plus' && !$hasOtherFilters) {
    $activeViewLabel = 'غير نشط منذ 90 يوماً فأكثر';
} elseif ($activityState === 'never' && !$hasOtherFilters) {
    $activeViewLabel = 'لم يسجل نشاط بعد';
} elseif ($hasActiveFilters) {
    $activeViewLabel = 'نتائج مخصصة حسب التصفية';
}

$activityCards = [
    ['key' => 'active_30', 'label' => 'نشط خلال 30 يوماً', 'value' => $stats['act_30'], 'tone' => 'success', 'icon' => 'bi-activity'],
    ['key' => 'inactive_30_60', 'label' => 'غير نشط (30–60 يوماً)', 'value' => $stats['act_30_60'], 'tone' => 'info', 'icon' => 'bi-clock'],
    ['key' => 'inactive_60_90', 'label' => 'غير نشط (60–90 يوماً)', 'value' => $stats['act_60_90'], 'tone' => 'warning', 'icon' => 'bi-hourglass-split'],
    ['key' => 'inactive_90_plus', 'label' => 'غير نشط (90+ يوماً)', 'value' => $stats['act_90_plus'], 'tone' => 'danger', 'icon' => 'bi-moon'],
    ['key' => 'never', 'label' => 'لم يسجل نشاط بعد', 'value' => $stats['act_never'], 'tone' => 'secondary', 'icon' => 'bi-dash-circle'],
];

$statCards = [
    ['label' => 'إجمالي الطلاب', 'value' => $stats['total'], 'icon' => 'bi-people', 'note' => 'جميع حسابات الطلاب المسجلة', 'tone' => 'primary', 'url' => $statCardUrl([]), 'active' => $isTotalActive],
    ['label' => 'الطلاب النشطون', 'value' => $stats['active_count'], 'icon' => 'bi-person-check', 'note' => 'حسابات فعّالة ونشطة حالياً', 'tone' => 'success', 'url' => $statCardUrl(['user_status' => 'active']), 'active' => $isActiveOnly],
    ['label' => 'الموقوفون مؤقتًا', 'value' => $stats['suspended_count'], 'icon' => 'bi-person-dash', 'note' => 'حسابات موقوفة من الإدارة', 'tone' => 'warning', 'url' => $statCardUrl(['user_status' => 'suspended']), 'active' => $isSuspendedOnly],
    ['label' => 'حسابات محذوفة / معطلة', 'value' => $stats['deactivated_count'], 'icon' => 'bi-person-x', 'note' => 'تعطيل ذاتي محفوظ في السجل', 'tone' => 'danger', 'url' => $statCardUrl(['user_status' => 'deactivated']), 'active' => $isDeactivatedOnly],
    ['label' => 'طلاب جدد اليوم', 'value' => $stats['today_count'], 'icon' => 'bi-calendar-day', 'note' => 'مسجلون منذ بداية اليوم', 'tone' => 'info', 'url' => $statCardUrl(['date_from' => $todayDate, 'date_to' => $todayDate]), 'active' => $isTodayOnly],
    ['label' => 'جدد هذا الشهر', 'value' => $stats['month_count'], 'icon' => 'bi-calendar-month', 'note' => 'مسجلون خلال الشهر الحالي', 'tone' => 'secondary', 'url' => $statCardUrl(['date_from' => $monthStartDate, 'date_to' => $monthEndDate]), 'active' => $isMonthOnly],
];
?>
<?= admin_page_back_link('dashboard') ?>
<?= admin_page_intro('إدارة الطلاب', 'لوحة إحصائية وإدارية لمتابعة حسابات الطلاب، تحليل النمو، وتصفية البيانات وتصديرها.', 'people') ?>

<?php if ($statsError): ?>
    <div class="alert alert-warning" role="alert">تعذر تحميل بعض المؤشرات الإحصائية للطلاب.</div>
<?php endif; ?>

<section class="admin-student-stats" aria-label="إحصائيات الطلاب">
    <?php foreach ($statCards as $card): ?>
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

<section class="admin-activity-stats" aria-label="إحصائيات نشاط الطلاب">
    <?php foreach ($activityCards as $aCard):
        $aActive = $activityState === $aCard['key'] && !$hasOtherFilters;
    ?>
        <a class="admin-activity-stat tone-<?= e($aCard['tone']) ?><?= $aActive ? ' is-active' : '' ?>" href="<?= e($statCardUrl(['activity_state' => $aCard['key']])) ?>"<?= $aActive ? ' aria-current="page"' : '' ?>>
            <span class="activity-stat-icon"><i class="bi <?= e($aCard['icon']) ?>" aria-hidden="true"></i></span>
            <div class="activity-stat-copy">
                <small><?= e($aCard['label']) ?></small>
                <strong><?= e($aCard['value'] === null ? 'غير متاح' : number_format($aCard['value'])) ?></strong>
            </div>
        </a>
    <?php endforeach; ?>
</section>

<section class="admin-student-charts" aria-label="الرسوم البيانية للطلاب">
    <article class="card admin-chart-card">
        <div class="admin-chart-head">
            <div>
                <span class="section-kicker">النمو الشهري</span>
                <h2>نمو تسجيل الطلاب شهرياً</h2>
            </div>
            <span class="admin-chart-badge">آخر 6 أشهر</span>
        </div>
        <?php if ($statsError || !$monthlyGrowth): ?>
            <div class="empty">لا تتوفر بيانات كافية لعرض النمو الشهري.</div>
        <?php else:
            $maxMonthly = max(1, max(array_column($monthlyGrowth, 'count')));
            $svgW = 460; $svgH = 180; $padX = 28; $padTop = 20; $padBottom = 32;
            $plotW = $svgW - ($padX * 2); $plotH = $svgH - $padTop - $padBottom;
            $points = [];
            $countM = count($monthlyGrowth);
            foreach ($monthlyGrowth as $idx => $mItem) {
                $x = $countM > 1 ? $padX + ($idx * ($plotW / ($countM - 1))) : $svgW / 2;
                $y = $padTop + $plotH - (($mItem['count'] / $maxMonthly) * $plotH);
                $mFrom = $mItem['ym'] . '-01';
                $mTo = date('Y-m-t', strtotime($mFrom));
                $points[] = [
                    'x' => round($x, 1),
                    'y' => round($y, 1),
                    'label' => $mItem['short'],
                    'fullLabel' => $mItem['label'],
                    'count' => $mItem['count'],
                    'url' => $chartFilterUrl(['date_from' => $mFrom, 'date_to' => $mTo]),
                    'active' => $dateFrom === $mFrom && $dateTo === $mTo,
                ];
            }
            $polyline = implode(' ', array_map(static fn($p): string => $p['x'] . ',' . $p['y'], $points));
            $areaPath = 'M ' . $points[0]['x'] . ' ' . ($padTop + $plotH) . ' ' . implode(' ', array_map(static fn($p): string => 'L ' . $p['x'] . ' ' . $p['y'], $points)) . ' L ' . $points[$countM - 1]['x'] . ' ' . ($padTop + $plotH) . ' Z';
        ?>
            <div class="admin-svg-wrap">
                <svg viewBox="0 0 <?= $svgW ?> <?= $svgH ?>" class="admin-growth-svg" role="img" aria-label="مخطط نمو تسجيل الطلاب شهرياً">
                    <defs>
                        <linearGradient id="studentGrowthGrad" x1="0" y1="0" x2="0" y2="1">
                            <stop offset="0%" stop-color="#159b88" stop-opacity="0.28"/>
                            <stop offset="100%" stop-color="#159b88" stop-opacity="0.02"/>
                        </linearGradient>
                    </defs>
                    <line x1="<?= $padX ?>" y1="<?= $padTop + $plotH ?>" x2="<?= $svgW - $padX ?>" y2="<?= $padTop + $plotH ?>" stroke="#e2eceb" stroke-width="1"/>
                    <line x1="<?= $padX ?>" y1="<?= $padTop + ($plotH / 2) ?>" x2="<?= $svgW - $padX ?>" y2="<?= $padTop + ($plotH / 2) ?>" stroke="#eff4f6" stroke-dasharray="4 4" stroke-width="1"/>
                    <path d="<?= e($areaPath) ?>" fill="url(#studentGrowthGrad)"/>
                    <polyline points="<?= e($polyline) ?>" fill="none" stroke="#159b88" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/>
                    <?php foreach ($points as $pt): ?>
                        <a href="<?= e($pt['url']) ?>" class="svg-point-link<?= $pt['active'] ? ' is-active' : '' ?>" aria-label="عرض طلاب <?= e($pt['fullLabel']) ?> (<?= (int)$pt['count'] ?>)">
                            <title><?= e($pt['fullLabel']) ?>: <?= (int)$pt['count'] ?> طالب — اضغط للعرض</title>
                            <circle cx="<?= $pt['x'] ?>" cy="<?= $pt['y'] ?>" r="16" fill="transparent"/>
                            <circle cx="<?= $pt['x'] ?>" cy="<?= $pt['y'] ?>" r="<?= $pt['active'] ? '6' : '4.5' ?>" class="svg-point-dot" fill="<?= $pt['active'] ? '#159b88' : '#ffffff' ?>" stroke="#107b6d" stroke-width="2.5"/>
                            <text x="<?= $pt['x'] ?>" y="<?= max(13, $pt['y'] - 9) ?>" text-anchor="middle" class="svg-val"><?= (int)$pt['count'] ?></text>
                            <text x="<?= $pt['x'] ?>" y="<?= $svgH - 8 ?>" text-anchor="middle" class="svg-lbl"><?= e($pt['label']) ?></text>
                        </a>
                    <?php endforeach; ?>
                </svg>
            </div>
        <?php endif; ?>
    </article>

    <article class="card admin-chart-card">
        <div class="admin-chart-head">
            <div>
                <span class="section-kicker">حالات الحسابات</span>
                <h2>توزيع الطلاب حسب حالة الحساب</h2>
            </div>
        </div>
        <?php
        $totalStudents = (int)($stats['total'] ?? 0);
        if ($statsError || $totalStudents === 0): ?>
            <div class="empty"><?= $statsError ? 'تعذر تحميل توزيع الحالات.' : 'لا توجد حسابات طلاب مسجلة لعرض التوزيع.' ?></div>
        <?php else:
            $statusSegments = [
                ['status' => 'active', 'label' => 'نشط', 'count' => (int)$stats['active_count'], 'color' => '#21805a', 'url' => $chartFilterUrl(['user_status' => 'active'])],
                ['status' => 'suspended', 'label' => 'موقوف مؤقتًا', 'count' => (int)$stats['suspended_count'], 'color' => '#9a6c0b', 'url' => $chartFilterUrl(['user_status' => 'suspended'])],
                ['status' => 'deactivated', 'label' => 'معطل ذاتيًا', 'count' => (int)$stats['deactivated_count'], 'color' => '#b84d56', 'url' => $chartFilterUrl(['user_status' => 'deactivated'])],
            ];
            $radius = 52;
            $circumference = 2 * M_PI * $radius;
            $offset = 0.0;
        ?>
            <div class="admin-donut-layout">
                <svg viewBox="0 0 140 140" class="admin-donut-svg" role="img" aria-label="توزيع الطلاب حسب حالة الحساب">
                    <circle cx="70" cy="70" r="<?= $radius ?>" fill="none" stroke="#eef3f5" stroke-width="16"/>
                    <?php foreach ($statusSegments as $seg):
                        $pct = $seg['count'] / $totalStudents;
                        $dash = $pct * $circumference;
                        if ($dash <= 0) continue;
                        $isSegActive = $userStatus === $seg['status'];
                    ?>
                        <a href="<?= e($seg['url']) ?>" class="donut-seg-link<?= $isSegActive ? ' is-active' : '' ?>" aria-label="عرض الطلاب بحالة <?= e($seg['label']) ?> (<?= number_format($seg['count']) ?>)">
                            <title><?= e($seg['label']) ?>: <?= number_format($seg['count']) ?> — اضغط للتصفية</title>
                            <circle cx="70" cy="70" r="<?= $radius ?>" fill="none" stroke="<?= e($seg['color']) ?>" stroke-width="<?= $isSegActive ? '19' : '16' ?>" stroke-dasharray="<?= round($dash, 2) ?> <?= round($circumference, 2) ?>" stroke-dashoffset="<?= round(-$offset, 2) ?>" transform="rotate(-90 70 70)"/>
                        </a>
                    <?php $offset += $dash; endforeach; ?>
                    <text x="70" y="67" text-anchor="middle" class="donut-total"><?= number_format($totalStudents) ?></text>
                    <text x="70" y="84" text-anchor="middle" class="donut-sub">طالب</text>
                </svg>
                <ul class="admin-chart-legend">
                    <?php foreach ($statusSegments as $seg):
                        $pctVal = round(($seg['count'] / $totalStudents) * 100, 1);
                        $isSegActive = $userStatus === $seg['status'];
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
                <h2>توزيع الطلاب حسب التخصص</h2>
            </div>
        </div>
        <?php if ($statsError || !$majorDistribution || $totalStudents === 0): ?>
            <div class="empty">لا توجد بيانات تخصصات متاحة حالياً.</div>
        <?php else:
            $topMajors = array_slice($majorDistribution, 0, 6);
            $maxMajor = max(1, (int)$topMajors[0]['cnt']);
        ?>
            <ul class="admin-bars-list">
                <?php foreach ($topMajors as $mRow):
                    $mName = (string)$mRow['major'];
                    $cnt = (int)$mRow['cnt'];
                    $barW = round(($cnt / $maxMajor) * 100, 1);
                    $share = round(($cnt / $totalStudents) * 100, 1);
                    $mUrl = $chartFilterUrl(['major' => $mName]);
                    $isMajorActive = $majorFilter === $mName;
                ?>
                    <li>
                        <a class="bar-item-link<?= $isMajorActive ? ' is-active' : '' ?>" href="<?= e($mUrl) ?>">
                            <div class="bar-meta"><span><?= e($mName) ?></span><strong><?= number_format($cnt) ?> <small>(<?= $share ?>%)</small></strong></div>
                            <div class="bar-track"><span class="bar-fill" style="width: <?= $barW ?>%"></span></div>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </article>

    <article class="card admin-chart-card">
        <div class="admin-chart-head">
            <div>
                <span class="section-kicker">المقارنة الزمنية</span>
                <h2>مقارنة التسجيلات بين الفترات الزمنية</h2>
            </div>
        </div>
        <?php if ($statsError): ?>
            <div class="empty">تعذر تحميل مقارنة الفترات الزمنية.</div>
        <?php else:
            $periodBars = [
                ['label' => 'اليوم', 'count' => $periodStats['today'], 'tone' => '#159b88', 'from' => $todayDate, 'to' => $todayDate],
                ['label' => 'آخر 7 أيام', 'count' => $periodStats['week'], 'tone' => '#107b6d', 'from' => $weekStartDate, 'to' => $todayDate],
                ['label' => 'الشهر الحالي', 'count' => $periodStats['this_month'], 'tone' => '#183d59', 'from' => $monthStartDate, 'to' => $monthEndDate],
                ['label' => 'الشهر السابق', 'count' => $periodStats['last_month'], 'tone' => '#6487a1', 'from' => $lastMonthStartDate, 'to' => $lastMonthEndDate],
            ];
            $maxPeriod = max(1, max(array_column($periodBars, 'count')));
        ?>
            <div class="admin-period-bars">
                <?php foreach ($periodBars as $pBar):
                    $hPct = round(($pBar['count'] / $maxPeriod) * 100, 1);
                    $pUrl = $chartFilterUrl(['date_from' => $pBar['from'], 'date_to' => $pBar['to']]);
                    $isPeriodActive = $dateFrom === $pBar['from'] && $dateTo === $pBar['to'];
                ?>
                    <a class="period-col<?= $isPeriodActive ? ' is-active' : '' ?>" href="<?= e($pUrl) ?>" aria-label="عرض طلاب <?= e($pBar['label']) ?> (<?= number_format($pBar['count']) ?>)">
                        <span class="period-val"><?= number_format($pBar['count']) ?></span>
                        <div class="period-track"><span class="period-fill" style="height: <?= $hPct ?>%; background: <?= e($pBar['tone']) ?>"></span></div>
                        <span class="period-lbl"><?= e($pBar['label']) ?></span>
                    </a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </article>
</section>

<section class="card admin-users-toolbar" id="users-table" aria-label="البحث والتصفية والتصدير">
    <form class="d-flex flex-wrap admin-users-filter-grid" method="get" role="search">
        <input type="hidden" name="per_page" value="<?= (int)$pagination['per_page'] ?>">
        <div>
            <label class="form-label" for="admin-user-search"><i class="bi bi-search" aria-hidden="true"></i> الاسم أو كلمة البحث</label>
            <input id="admin-user-search" class="form-control" name="q" value="<?=e($term)?>" placeholder="ابحث بالاسم أو البريد أو التخصص">
        </div>
        <div>
            <label class="form-label" for="admin-email-search">البريد الإلكتروني</label>
            <input id="admin-email-search" class="form-control" name="email" value="<?=e($emailFilter)?>" placeholder="name@example.com">
        </div>
        <div>
            <label class="form-label" for="user-status-filter">حالة الحساب</label>
            <select class="form-select" id="user-status-filter" name="user_status">
                <option value="">جميع الحالات</option>
                <option value="active" <?= $userStatus === 'active' ? 'selected' : '' ?>>نشط</option>
                <option value="suspended" <?= $userStatus === 'suspended' ? 'selected' : '' ?>>موقوف مؤقتًا</option>
                <option value="deactivated" <?= $userStatus === 'deactivated' ? 'selected' : '' ?>>محذوف / معطل ذاتيًا</option>
            </select>
        </div>
        <div>
            <label class="form-label" for="user-major-filter">التخصص</label>
            <select class="form-select" id="user-major-filter" name="major">
                <option value="">جميع التخصصات</option>
                <?php foreach ($availableMajors as $mOption): ?>
                    <option value="<?= e($mOption) ?>" <?= $majorFilter === $mOption ? 'selected' : '' ?>><?= e($mOption) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label class="form-label" for="user-date-from">من تاريخ التسجيل</label>
            <input id="user-date-from" type="date" class="form-control" name="date_from" value="<?= e($dateFrom) ?>">
        </div>
        <div>
            <label class="form-label" for="user-date-to">إلى تاريخ التسجيل</label>
            <input id="user-date-to" type="date" class="form-control" name="date_to" value="<?= e($dateTo) ?>">
        </div>
        <div>
            <label class="form-label" for="user-activity-filter">حالة النشاط</label>
            <select class="form-select" id="user-activity-filter" name="activity_state">
                <option value="">كل مستويات النشاط</option>
                <option value="active_30" <?= $activityState === 'active_30' ? 'selected' : '' ?>>نشط خلال آخر 30 يوماً</option>
                <option value="inactive_30_60" <?= $activityState === 'inactive_30_60' ? 'selected' : '' ?>>غير نشط منذ 30 إلى 60 يوماً</option>
                <option value="inactive_60_90" <?= $activityState === 'inactive_60_90' ? 'selected' : '' ?>>غير نشط منذ 60 إلى 90 يوماً</option>
                <option value="inactive_90_plus" <?= $activityState === 'inactive_90_plus' ? 'selected' : '' ?>>غير نشط منذ 90 يوماً فأكثر</option>
                <option value="never" <?= $activityState === 'never' ? 'selected' : '' ?>>لم يسجل نشاط بعد</option>
            </select>
        </div>
        <div class="admin-users-filter-actions">
            <button class="btn btn-primary" type="submit"><i class="bi bi-funnel" aria-hidden="true"></i> تطبيق التصفية</button>
            <?php if ($hasActiveFilters): ?>
                <a class="btn btn-outline-secondary" href="<?= e(app_url('admin/users.php')) ?>"><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i> إعادة ضبط</a>
            <?php endif; ?>
        </div>
    </form>
    <div class="admin-export-bar">
        <div class="admin-results-status">
            <span class="admin-export-info"><i class="bi bi-table" aria-hidden="true"></i> العرض الحالي: <strong><?= e($activeViewLabel) ?></strong> · النتائج المطابقة: <strong><?= number_format($pagination['total']) ?></strong> طالب</span>
            <?php if ($hasActiveFilters): ?>
                <a class="admin-clear-filter-link" href="<?= e(app_url('admin/users.php#users-table')) ?>"><i class="bi bi-x-circle" aria-hidden="true"></i> إزالة التصفية وعرض جميع الطلاب</a>
            <?php endif; ?>
        </div>
        <div class="admin-export-actions">
            <a class="btn btn-sm btn-outline-primary" href="<?= e($csvExportUrl) ?>"><i class="bi bi-filetype-csv" aria-hidden="true"></i> تصدير CSV</a>
            <a class="btn btn-sm btn-outline-success" href="<?= e($excelExportUrl) ?>"><i class="bi bi-file-earmark-excel" aria-hidden="true"></i> تصدير Excel</a>
        </div>
    </div>
</section>

<div class="card admin-data-card"><div class="table-responsive"><table class="table"><thead><tr><th>الاسم</th><th>البريد</th><th>التخصص</th><th>الحالة</th><th>آخر نشاط</th><th>تاريخ التسجيل</th><th>إجراء</th></tr></thead><tbody><?php foreach ($rows as $u) {?><tr><td><a class="admin-user-table-link" href="<?=e(admin_detail_url('user_view.php', ['id' => (int)$u['id'], 'back_q' => $term, 'back_user_status' => $userStatus, 'back_page' => $pagination['page'], 'back_per_page' => $pagination['per_page']]))?>"><span class="admin-table-avatar" aria-hidden="true"><?=e(mb_substr($u['full_name'], 0, 1))?></span><?=e($u['full_name'])?></a></td><td><?=e($u['email'])?></td><td><form method="post" class="d-flex gap-1"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="id" value="<?=$u['id']?>"><input type="hidden" name="action" value="major"><select class="form-select form-select-sm" name="major" aria-label="تخصص <?=e($u['full_name'])?>"><?php foreach ($majors as $major) {?><option value="<?=e($major)?>" <?=$u['major'] === $major ? 'selected' : ''?>><?=e($major)?></option><?php }if (!is_active_major($u['major'])) {?><option value="<?=e($u['major'])?>" selected><?=e($u['major'])?> (تخصص قديم معطل)</option><?php }?></select><button class="btn btn-sm btn-outline-primary">تغيير</button></form></td><td><?=status_badge($u['status'])?></td><td><?php if (!empty($u['last_activity_at'])): ?><span class="text-secondary small" title="<?= e((string)$u['last_activity_at']) ?>"><?= e(date('Y-m-d · H:i', strtotime((string)$u['last_activity_at']))) ?></span><?php else: ?><span class="text-muted small">لم يسجل نشاط بعد</span><?php endif; ?></td><td><span class="text-secondary small"><?=e(date('Y-m-d', strtotime((string)$u['created_at'])))?></span></td><td><?php if ($u['status'] !== 'deactivated') {?><form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="id" value="<?=$u['id']?>"><input type="hidden" name="action" value="status"><input type="hidden" name="status" value="<?=$u['status'] === 'active' ? 'suspended' : 'active'?>"><button class="btn btn-sm btn-outline-<?=$u['status'] === 'active' ? 'danger' : 'success'?>"><?=$u['status'] === 'active' ? 'إيقاف' : 'إعادة تفعيل'?></button></form><?php } else { ?><span class="text-secondary small">معطل ذاتياً</span><?php } ?></td></tr><?php }?><?php if ($loadError): ?><tr><td colspan="7" class="empty" role="alert">تعذر تحميل حسابات الطلاب. حاول مرة أخرى لاحقًا.</td></tr><?php elseif (!$rows): ?><tr><td colspan="7" class="empty"><?=e($emptyMessage)?></td></tr><?php endif; ?></tbody></table></div></div><?php if (!$loadError): ?><?=pagination_ui($pagination, 'المستخدمين')?><?php endif; ?><?php footer_ui();?>
