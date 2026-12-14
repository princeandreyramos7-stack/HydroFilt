<?php
/**
 * HydroFilt – Activity Logs
 * File: admin/activity_logs.php
 *
 * Admin-only. Full audit trail viewer with:
 *   - Search by description
 *   - Filter by action slug
 *   - Filter by user
 *   - Date range filter
 *   - Paginated results (20 per page)
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

requireLogin();
requireRole(ROLE_ADMIN);
requirePermission('view_activity_logs');

$pdo = getDB();

// ── Filters ───────────────────────────────────────────────────────────────
$search      = sanitizeString(get('search'));
$filterAction = get('action_filter', 'all');
$filterUser  = (int)get('user_id', '0');
$dateFrom    = get('date_from');
$dateTo      = get('date_to');

$where  = ['1=1'];
$params = [];

if ($search !== '') {
    $where[]           = '(al.action LIKE :search OR al.description LIKE :search)';
    $params[':search'] = '%' . $search . '%';
}
if ($filterAction !== 'all' && $filterAction !== '') {
    $where[]            = 'al.action = :action';
    $params[':action']  = strtoupper($filterAction);
}
if ($filterUser > 0) {
    $where[]           = 'al.user_id = :uid';
    $params[':uid']    = $filterUser;
}
if ($dateFrom && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
    $where[]             = 'al.created_at >= :dfrom';
    $params[':dfrom']    = $dateFrom . ' 00:00:00';
}
if ($dateTo && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
    $where[]           = 'al.created_at <= :dto';
    $params[':dto']    = $dateTo . ' 23:59:59';
}

if ($dateFrom === '' && $dateTo === '') {
    // Default to today in the application's configured local timezone.
    $today = date('Y-m-d');
    $where[] = 'al.created_at >= :dfrom';
    $where[] = 'al.created_at <= :dto';
    $params[':dfrom'] = $today . ' 00:00:00';
    $params[':dto'] = $today . ' 23:59:59';
}

$whereSql = implode(' AND ', $where);

// ── Count ─────────────────────────────────────────────────────────────────
$totalRows = 0;
try {
    $cStmt = $pdo->prepare(
        "SELECT COUNT(*) FROM activity_logs al WHERE {$whereSql}"
    );
    $cStmt->execute($params);
    $totalRows = (int)$cStmt->fetchColumn();
} catch (PDOException) {}

$pg     = paginate($totalRows, null, 25);
$offset = $pg['offset'];

// ── Fetch rows ────────────────────────────────────────────────────────────
$logs = [];
try {
    $stmt = $pdo->prepare(
        "SELECT al.id, al.action, al.description, al.ip_address, al.created_at,
                u.full_name, u.username
         FROM   activity_logs al
         LEFT   JOIN users u ON al.user_id = u.id
         WHERE  {$whereSql}
         ORDER  BY al.created_at DESC
         LIMIT  :lim OFFSET :off"
    );
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v);
    }
    $stmt->bindValue(':lim',  25,     PDO::PARAM_INT);
    $stmt->bindValue(':off',  $offset, PDO::PARAM_INT);
    $stmt->execute();
    $logs = $stmt->fetchAll();
} catch (PDOException) {}

// ── Distinct actions for dropdown ─────────────────────────────────────────
$actionTypes = [];
try {
    $actionTypes = $pdo->query(
        'SELECT DISTINCT action FROM activity_logs ORDER BY action'
    )->fetchAll(PDO::FETCH_COLUMN);
} catch (PDOException) {}

// ── Users for dropdown ────────────────────────────────────────────────────
$userList = [];
try {
    $userList = $pdo->query(
        'SELECT u.id, u.full_name, u.username, r.name AS role_name
         FROM users u LEFT JOIN roles r ON r.id = u.role_id ORDER BY u.full_name'
    )->fetchAll();
} catch (PDOException) {}

usort($userList, static fn(array $a, array $b): int =>
    strcasecmp($a['full_name'] . ' (@' . $a['username'] . ')', $b['full_name'] . ' (@' . $b['username'] . ')'));

function activityActionLabel(string $action): string {
    return match ($action) {
        'REGISTER_REQUEST' => 'Registration Request',
        'REGISTRATION_CODE_CREATE' => 'Create Registration Code',
        'UPDATE_TDS_CONFIGURATION' => 'Update TDS Settings',
        'UPDATE_THRESHOLDS' => 'Update Water Monitoring Settings',
        'LOGIN_LOCKED' => 'Login Locked (Too Many Attempts)',
        default => ucwords(strtolower(str_replace('_', ' ', $action))),
    };
}

// ── Action badge colour ───────────────────────────────────────────────────
function actionBadgeClass(string $action): string {
    if ($action === 'LOGIN_LOCKED')        return 'bg-danger';
    if (str_contains($action, 'LOGIN'))       return 'bg-primary';
    if (str_contains($action, 'LOGOUT'))      return 'bg-secondary';
    if (str_contains($action, 'CREATE'))      return 'bg-success';
    if (str_contains($action, 'DELETE') || str_contains($action, 'DEACTIVATE'))
                                               return 'bg-danger';
    if (str_contains($action, 'UPDATE') || str_contains($action, 'CHANGE'))
                                               return 'bg-warning text-dark';
    if (str_contains($action, 'FILTRATION'))  return 'bg-info text-dark';
    if (str_contains($action, 'EXPORT'))      return 'bg-success bg-opacity-75';
    if (str_contains($action, 'ACKNOWLEDGE')) return 'bg-warning text-dark';
    return 'bg-secondary';
}

// ── Pagination query string builder ──────────────────────────────────────
function pgQueryLogs(int $page): string {
    return '?' . http_build_query(array_filter([
        'search'        => get('search'),
        'action_filter' => get('action_filter', 'all') !== 'all' ? get('action_filter', 'all') : '',
        'user_id'       => get('user_id', '0') !== '0' ? get('user_id', '0') : '',
        'date_from'     => get('date_from'),
        'date_to'       => get('date_to'),
        'page'          => $page,
    ]));
}

$pageTitle = 'Activity Logs';
include __DIR__ . '/includes/header.php';
?>

<style>
#activityLogFilters .form-control,
#activityLogFilters .form-select,
#activityLogFilters .btn { height: 34px; }
@media (min-width: 992px) {
    #activityLogFilters { flex-wrap: nowrap; }
    #activityLogFilters > .log-filter-field { flex: 1 1 0; width: 0; min-width: 0; }
    #activityLogFilters > .log-filter-wide { flex-grow: 1.4; }
    #activityLogFilters > .log-filter-buttons { flex: 0 0 auto; width: auto; }
}
</style>

<!-- Filters -->
<div class="card hf-card mb-3">
    <div class="card-body py-2">
        <form id="activityLogFilters" method="GET" action="<?= e(url('admin/activity_logs.php')) ?>"
              class="row g-2 align-items-end">

            <div class="col-sm-6 col-md-3 log-filter-field log-filter-wide">
                <label class="form-label small fw-semibold mb-1">Action</label>
                <select name="action_filter" class="form-select form-select-sm hf-input">
                    <option value="all">All Actions</option>
                    <?php foreach ($actionTypes as $at): ?>
                        <option value="<?= e($at) ?>"
                            <?= strtoupper($filterAction) === $at ? 'selected' : '' ?>>
                            <?= e(activityActionLabel($at)) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="col-sm-6 col-md-3 log-filter-field log-filter-wide">
                <label for="logUserToggle" class="form-label small fw-semibold mb-1">User</label>
                <?php
                $selectedUserName = 'All Users';
                foreach ($userList as $userOption) {
                    if ((int)$userOption['id'] === $filterUser) {
                        $selectedUserName = $userOption['full_name'];
                        break;
                    }
                }
                ?>
                <input type="hidden" id="logUser" name="user_id" value="<?= $filterUser ?>">
                <div class="dropdown">
                    <button type="button" id="logUserToggle" class="form-select form-select-sm hf-input text-start text-truncate"
                            data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false" aria-controls="logUserMenu"><?= e($selectedUserName) ?></button>
                    <div id="logUserMenu" class="dropdown-menu w-100 shadow-sm" aria-labelledby="logUserToggle"
                         style="max-height:300px;overflow-y:auto;min-width:240px"></div>
                </div>
            </div>

            <div class="col-sm-6 col-md-3 log-filter-field">
                <label class="form-label small fw-semibold mb-1">From</label>
                <input type="date" name="date_from"
                       class="form-control form-control-sm hf-input"
                       value="<?= e($dateFrom) ?>">
            </div>

            <div class="col-sm-6 col-md-3 log-filter-field">
                <label class="form-label small fw-semibold mb-1">To</label>
                <input type="date" name="date_to"
                       class="form-control form-control-sm hf-input"
                       value="<?= e($dateTo) ?>">
            </div>

            <div class="col-sm-auto log-filter-buttons d-flex gap-2 text-nowrap">
                <button type="submit" class="btn btn-sm hf-btn-primary">
                    <i class="bi bi-funnel me-1"></i>Filter
                </button>
                    <a href="<?= e(url('admin/activity_logs.php')) ?>"
                       class="btn btn-sm btn-outline-secondary">
                        <i class="bi bi-arrow-counterclockwise me-1"></i>Reset
                    </a>
            </div>
        </form>
    </div>
</div>

<!-- Results summary -->
<?php if (!empty($logs)): ?>
<p class="text-muted small mb-2">
    Showing <?= count($logs) ?> of <?= number_format($totalRows) ?>
    log entr<?= $totalRows === 1 ? 'y' : 'ies' ?>
    <?= $search ? ' matching "' . e($search) . '"' : '' ?>
</p>
<?php endif; ?>

<!-- Log table -->
<div class="card hf-card">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table hf-table mb-0">
                <thead>
                    <tr>
                        <th style="width:50px">#</th>
                        <th>User</th>
                        <th>Action</th>
                        <th>Description</th>
                        <th class="text-nowrap">Date &amp; Time</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($logs)): ?>
                    <tr>
                        <td colspan="5" class="text-center text-muted py-5">
                            <i class="bi bi-journal-x fs-2 d-block mb-2"></i>
                            <?= $dateFrom === '' && $dateTo === '' && $search === '' && ($filterAction === 'all' || $filterAction === '') && $filterUser === 0
                                ? 'No activity logs for today.'
                                : 'No activity log entries found.' ?>
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($logs as $log): ?>
                    <tr>
                        <td class="text-muted small"><?= e((string)$log['id']) ?></td>

                        <td>
                            <?php if ($log['full_name']): ?>
                                <div class="d-flex align-items-center gap-2">
                                    <span class="hf-avatar hf-avatar--sm flex-shrink-0">
                                        <?= strtoupper(substr($log['full_name'], 0, 1)) ?>
                                    </span>
                                    <div>
                                        <div class="small fw-semibold"><?= e($log['full_name']) ?></div>
                                        <div class="text-muted" style="font-size:.72rem">
                                            @<?= e($log['username']) ?>
                                        </div>
                                    </div>
                                </div>
                            <?php else: ?>
                                <span class="text-muted small">
                                    <i class="bi bi-gear me-1"></i>System
                                </span>
                            <?php endif; ?>
                        </td>

                        <td>
                            <span class="badge <?= actionBadgeClass($log['action']) ?>">
                                <?= e(activityActionLabel($log['action'])) ?>
                            </span>
                        </td>

                        <td>
                            <span class="small"
                                  title="<?= e($log['description'] ?? '') ?>">
                                <?= e(mb_strimwidth($log['description'] ?? '', 0, 100, '…')) ?>
                            </span>
                        </td>

                        <td class="small text-muted text-nowrap">
                            <?= e(formatDate($log['created_at'], 'M d, Y h:i:s A')) ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Pagination -->
<?php if ($pg['total_pages'] > 1): ?>
<nav class="mt-3" aria-label="Activity log pagination">
    <ul class="pagination pagination-sm justify-content-center flex-wrap">
        <li class="page-item <?= $pg['page'] <= 1 ? 'disabled' : '' ?>">
            <a class="page-link"
               href="<?= url('admin/activity_logs.php') . pgQueryLogs($pg['page'] - 1) ?>">
                <i class="bi bi-chevron-left"></i>
            </a>
        </li>

        <?php
        $start = max(1, $pg['page'] - 2);
        $end   = min($pg['total_pages'], $pg['page'] + 2);
        if ($start > 1): ?>
            <li class="page-item">
                <a class="page-link" href="<?= url('admin/activity_logs.php') . pgQueryLogs(1) ?>">1</a>
            </li>
            <?php if ($start > 2): ?>
                <li class="page-item disabled"><span class="page-link">…</span></li>
            <?php endif; ?>
        <?php endif; ?>

        <?php for ($p = $start; $p <= $end; $p++): ?>
            <li class="page-item <?= $p === $pg['page'] ? 'active' : '' ?>">
                <a class="page-link"
                   href="<?= url('admin/activity_logs.php') . pgQueryLogs($p) ?>"><?= $p ?></a>
            </li>
        <?php endfor; ?>

        <?php if ($end < $pg['total_pages']): ?>
            <?php if ($end < $pg['total_pages'] - 1): ?>
                <li class="page-item disabled"><span class="page-link">…</span></li>
            <?php endif; ?>
            <li class="page-item">
                <a class="page-link"
                   href="<?= url('admin/activity_logs.php') . pgQueryLogs($pg['total_pages']) ?>">
                    <?= $pg['total_pages'] ?>
                </a>
            </li>
        <?php endif; ?>

        <li class="page-item <?= $pg['page'] >= $pg['total_pages'] ? 'disabled' : '' ?>">
            <a class="page-link"
               href="<?= url('admin/activity_logs.php') . pgQueryLogs($pg['page'] + 1) ?>">
                <i class="bi bi-chevron-right"></i>
            </a>
        </li>
    </ul>
    <p class="text-center text-muted small">
        Page <?= $pg['page'] ?> of <?= $pg['total_pages'] ?>
        &nbsp;·&nbsp; <?= number_format($totalRows) ?> total entries
    </p>
</nav>
<?php endif; ?>

<script>
(function () {
    var user = document.getElementById('logUser');
    var toggle = document.getElementById('logUserToggle');
    var menu = document.getElementById('logUserMenu');
    var users = <?= json_encode(array_map(static fn(array $u): array => ['id' => (int)$u['id'], 'full_name' => $u['full_name'], 'role_name' => $u['role_name']], $userList), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    var groups = {
        health_worker: 'Barangay Health Workers',
        barangay_official: 'Barangay LGU Officials',
        admin: 'Administrator'
    };
    function addItem(label, action) {
        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'dropdown-item';
        button.textContent = label;
        button.addEventListener('click', action);
        menu.appendChild(button);
    }
    function selectUser(id, name) {
        user.value = String(id);
        toggle.textContent = name;
        bootstrap.Dropdown.getOrCreateInstance(toggle).hide();
        toggle.focus();
    }
    function showRoles(focus) {
        menu.replaceChildren();
        addItem('All Users', function () { selectUser(0, 'All Users'); });
        Object.keys(groups).forEach(function (role) {
            addItem(groups[role] + ' >', function () { showUsers(role); });
        });
        if (focus) menu.firstElementChild.focus();
    }
    function showUsers(role) {
        menu.replaceChildren();
        addItem('< ' + groups[role], function () { showRoles(true); });
        users.forEach(function (entry) {
            if (entry.role_name === role) {
                addItem(entry.full_name, function () { selectUser(entry.id, entry.full_name); });
            }
        });
        menu.firstElementChild.focus();
    }
    toggle.addEventListener('show.bs.dropdown', function () { showRoles(false); });
    showRoles(false);
})();
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
