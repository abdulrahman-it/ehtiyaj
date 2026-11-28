<?php
/** Unit and scenario checks for Last Login, Last Activity throttling, session expiry, and admin activity filters (Fake PDO). */
$root = __DIR__ . '/../Ehtiya/htdocs/';
$bootstrapSrc = file_get_contents($root . 'includes/bootstrap.php');
$loginSrc = file_get_contents($root . 'auth/login.php');
$usersSrc = file_get_contents($root . 'admin/users.php');
require_once $root . 'admin/includes/navigation.php';

function checkAct(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    echo 'PASS: ' . $label . "\n";
}
function partAct(string $s, string $a, string $b): string {
    $i = strpos($s, $a);
    $j = $i === false ? false : strpos($s, $b, $i);
    if ($i === false || $j === false) throw new RuntimeException('Missing marker: ' . $a);
    return substr($s, $i, $j - $i);
}

// Import sync_user_activity from bootstrap.php
eval(partAct($bootstrapSrc, 'function sync_user_activity(', '/** Return the current authenticated user'));

class ActivityFakeStmt {
    public function __construct(private ActivityFakePDO $db, private string $sql) {}
    public function execute(array $params = []): bool {
        $this->db->queries[] = [$this->sql, $params];
        return true;
    }
}
class ActivityFakePDO {
    public array $queries = [];
    public function prepare(string $sql): ActivityFakeStmt {
        return new ActivityFakeStmt($this, $sql);
    }
}

// 1. Login source checks: updates last_login_at and last_activity_at only inside success branch, never on failure.
checkAct(
    str_contains($loginSrc, 'UPDATE users SET last_login_at = NOW(), last_activity_at = NOW() WHERE id = ?'),
    'login.php updates last_login_at and last_activity_at via prepared statement'
);
$failBranch = substr($loginSrc, strpos($loginSrc, "login_throttle_state(\$pairKey, 10, 900, 'record');"));
checkAct(!str_contains($failBranch, 'last_login_at') && !str_contains($failBranch, 'last_activity_at'), 'failed login does not update activity timestamps');

// 2. Throttled sync_user_activity: anonymous visitor ignored
$pdo = new ActivityFakePDO();
$_SESSION = [];
sync_user_activity(7, 600);
checkAct(count($pdo->queries) === 0, 'anonymous visitor does not update student activity');

// 3. Throttled sync_user_activity: updates when >= 600s elapsed, skips within 600s
$_SESSION = ['uid' => 7, 'last_db_activity_sync' => time() - 300];
sync_user_activity(7, 600);
checkAct(count($pdo->queries) === 0, 'activity DB update skipped within 10-minute throttle window');

// Run in a fresh closure/process-like check by testing elapsed > 600s via helper logic:
// Note: static $syncedThisRequest prevents duplicate updates in the same PHP process, so test via fresh PHP CLI invocation.
$phpBin = PHP_BINARY;
$cmdElapsed = escapeshellarg($phpBin) . ' -r ' . escapeshellarg(
    "\$src=file_get_contents('$root/includes/bootstrap.php');"
    . "\$a=strpos(\$src,'function sync_user_activity(');\$b=strpos(\$src,'/** Return the current authenticated user',\$a);"
    . "eval(substr(\$src,\$a,\$b-\$a));"
    . "class S{function __construct(public \$db,public \$s){} function execute(\$p=[]){\$this->db->q[]=[\$this->s,\$p];return true;}}"
    . "class P{public \$q=[];function prepare(\$s){return new S(\$this,\$s);}}"
    . "\$pdo=new P(); \$_SESSION=['uid'=>7,'last_db_activity_sync'=>time()-650];"
    . "sync_user_activity(7,600); sync_user_activity(7,600);"
    . "echo count(\$pdo->q)===1 ? 'PASS_SYNC_ONCE' : 'FAIL';"
);
$outSync = trim((string)shell_exec($cmdElapsed));
checkAct($outSync === 'PASS_SYNC_ONCE', 'activity DB update fires once after >=10m and deduplicates in same request');

// 4. Session 30-minute inactivity timeout check in bootstrap.php
checkAct(str_contains($bootstrapSrc, 'time() - $lastActivity > 1800'), '30-minute (1800s) session inactivity timeout preserved');
checkAct(str_contains($bootstrapSrc, "\$_SESSION['last_db_activity_sync']"), 'session stores last_db_activity_sync timestamp');

// 5. Activity state filter SQL & boundaries in admin/users.php
function input_string(string $k, string $src = 'post', string $default = ''): string {
    return isset($_GET[$k]) && is_string($_GET[$k]) ? $_GET[$k] : $default;
}
function active_majors(): array { return ['علوم الحاسب']; }
$filterStart = strpos($usersSrc, "\$term = trim(input_string('q', 'get'));");
$filterEnd = strpos($usersSrc, '// Export matching student records', $filterStart);
$filterBlock = substr($usersSrc, $filterStart, $filterEnd - $filterStart);

$expectedActivitySql = [
    'active_30' => "status = 'active' AND last_activity_at IS NOT NULL AND last_activity_at >= NOW() - INTERVAL 30 DAY",
    'inactive_30_60' => "status = 'active' AND last_activity_at IS NOT NULL AND last_activity_at < NOW() - INTERVAL 30 DAY AND last_activity_at >= NOW() - INTERVAL 60 DAY",
    'inactive_60_90' => "status = 'active' AND last_activity_at IS NOT NULL AND last_activity_at < NOW() - INTERVAL 60 DAY AND last_activity_at >= NOW() - INTERVAL 90 DAY",
    'inactive_90_plus' => "status = 'active' AND last_activity_at IS NOT NULL AND last_activity_at < NOW() - INTERVAL 90 DAY",
    'never' => 'last_activity_at IS NULL',
];

foreach ($expectedActivitySql as $state => $fragment) {
    $_GET = ['activity_state' => $state, 'q' => 'أحمد', 'major' => 'علوم الحاسب'];
    $userStatus = '';
    eval($filterBlock);
    checkAct(str_contains($whereSql, $fragment), "activity_state={$state} builds exact SQL boundary");
    checkAct(str_contains($whereSql, 'major = ?') && $filterParams === ['%أحمد%', '%أحمد%', '%أحمد%', 'علوم الحاسب'], "activity_state={$state} stays compatible with search and major filters");
}

// 6. NULL never counted as inactive 90+ and suspended/deactivated excluded from active_30
checkAct(str_contains($usersSrc, "status = 'active' AND last_activity_at IS NOT NULL AND last_activity_at < NOW() - INTERVAL 90 DAY"), '90+ days excludes NULL and non-active accounts');
checkAct(str_contains($usersSrc, "COUNT(CASE WHEN last_activity_at IS NULL THEN 1 END) AS act_never"), 'NULL activity counted as separate category');
checkAct(str_contains($usersSrc, 'لم يسجل نشاط بعد'), 'UI & export display explicit label for NULL last_activity_at');
checkAct(!str_contains($usersSrc, 'COALESCE(last_activity_at, updated_at)') && !str_contains($usersSrc, 'COALESCE(last_activity_at, created_at)'), 'updated_at and created_at are never used as fallback for last_activity_at');

echo "PASS: all user activity scenarios completed\n";
