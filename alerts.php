<?php
/**
 * HydroFilt – Alerts & Notifications
 * File: pages/alerts.php
 *
 * Shows all system alerts with:
 *   - Severity filter (all / critical / warning / info)
 *   - Status filter   (all / active / acknowledged / resolved)
 *   - Type filter
 *   - Date range filter
 *   - Acknowledge action (requires acknowledge_alerts permission)
 *   - Pagination
 */

declare(strict_types=1);
require_once __DIR__ . '/alert_lifecycle.php';

require_once __DIR__ . '/includes/bootstrap.php';

requireLogin();
requirePermission('view_alerts');

$pdo       = getDB();
$currentId = (int)sessionGet('user_id');

// ── POST: Acknowledge alert ───────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'acknowledge') {
    requirePermission('acknowledge_alerts');
    verifyCsrf();

    $alertId = (int)post('alert_id');
    if ($alertId > 0) {
        try {
            $changed = acknowledgeAlertCondition($pdo, $alertId, $currentId);
            if ($changed > 0) {
                logAcknowledgeAlert($currentId, (string)sessionGet('username', ''), $alertId,
                    'condition acknowledged; ' . $changed . ' active record(s) updated');
                setFlash('success', 'Alert condition acknowledged (' . $changed . ' record(s)).');
            } else {
                setFlash('info', 'This alert is no longer active.');
            }
        } catch (PDOException $e) {
            error_log('[HydroFilt] acknowledge alert error: ' . $e->getMessage());
            setFlash('error', 'Could not acknowledge alert. Please try again.');
        }
    }
    redirect('pages/alerts.php');
}

// ── Filters ───────────────────────────────────────────────────────────────
$filterSeverity = get('severity', 'all');
$filterStatus   = get('status',   'active');
$filterType     = get('type',     'all');
$dateFrom       = get('date_from');
$dateTo         = get('date_to');

if (!in_array($filterSeverity, ['all', 'critical', 'warning'], true)) {
    $filterSeverity = 'all';
}
if (!in_array($filterStatus, ['all', 'active', 'acknowledged', 'resolved'], true)) {
    $filterStatus = 'all';
}

$where  = ['1=1'];
$params = [];

/*
if ($filterStatus === 'active') {
    // Collapse duplicates BEFORE applying date/severity filters and pagination.
    $where[] = 'a.id IN (' . activeAlertRepresentativeIdsSql() . ')';
}
*/

if ($filterSeverity !== 'all') {
    $where[]             = 'a.severity = :severity';
    $params[':severity'] = $filterSeverity;
}
if ($filterStatus !== 'all') {
    $where[]           = 'a.status = :status';
    $params[':status'] = $filterStatus;
}
if ($filterType !== 'all') {
    $where[]         = 'a.alert_type = :atype';
    $params[':atype'] = $filterType;
}
if ($dateFrom && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
    $where[]              = 'a.created_at >= :dfrom';
    $params[':dfrom']     = $dateFrom . ' 00:00:00';
}
if ($dateTo && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
    $where[]            = 'a.created_at <= :dto';
    $params[':dto']     = $dateTo . ' 23:59:59';
}

$whereSql = implode(' AND ', $where);

// ── Count ─────────────────────────────────────────────────────────────────
$totalRows = 0;
try {
    $cStmt = $pdo->prepare(
        "SELECT COUNT(*) FROM alerts a WHERE {$whereSql}"
    );
    $cStmt->execute($params);
    $totalRows = (int)$cStmt->fetchColumn();
} catch (PDOException) {}

$pg     = paginate($totalRows, null, 20);
$offset = $pg['offset'];

// ── Fetch rows ────────────────────────────────────────────────────────────
$alerts = [];
try {
    $stmt = $pdo->prepare(
        "SELECT a.id, a.alert_type, a.severity, a.message,
                a.sensor_value, a.threshold_value,
                a.status, a.gsm_sent, a.created_at,
                a.acknowledged_at,
                u.full_name AS ack_by_name,
                d.device_name
         FROM   alerts a
         LEFT   JOIN users   u ON a.acknowledged_by  = u.id
         LEFT   JOIN devices d ON a.device_id         = d.id
         WHERE  {$whereSql}
         ORDER  BY a.created_at DESC, a.id DESC
         LIMIT  :lim OFFSET :off"
    );
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v);
    }
    $stmt->bindValue(':lim',  20,     PDO::PARAM_INT);
    $stmt->bindValue(':off',  $offset, PDO::PARAM_INT);
    $stmt->execute();
    $alerts = $stmt->fetchAll();
} catch (PDOException) {}

// ── Distinct alert types for filter dropdown ──────────────────────────────
$alertTypes = [];
try {
    $alertTypes = $pdo->query(
        'SELECT DISTINCT alert_type FROM alerts ORDER BY alert_type'
    )->fetchAll(PDO::FETCH_COLUMN);
} catch (PDOException) {}

// ── Counts for summary pills ──────────────────────────────────────────────
$counts = ['active' => 0, 'acknowledged' => 0, 'critical' => 0, 'warning' => 0];
try {
    $counts['acknowledged'] = (int)$pdo->query('SELECT COUNT(*) FROM alerts WHERE status = "acknowledged"')->fetchColumn();
    $cRows = $pdo->query('SELECT a.severity, COUNT(*) AS n FROM alerts a
        JOIN (' . activeAlertRepresentativeIdsSql() . ') current_conditions ON current_conditions.id = a.id
        GROUP BY a.severity')->fetchAll();
    foreach ($cRows as $cr) {
        $counts['active'] += (int)$cr['n'];
        if (isset($counts[$cr['severity']])) $counts[$cr['severity']] += (int)$cr['n'];
    }
} catch (PDOException) {}

// ── Helpers ───────────────────────────────────────────────────────────────
function alertSeverityIcon(string $sev): string {
    return match ($sev) {
        'critical' => '<i class="bi bi-exclamation-octagon-fill text-danger"></i>',
        'warning'  => '<i class="bi bi-exclamation-triangle-fill text-warning"></i>',
        default    => '<i class="bi bi-info-circle-fill text-info"></i>',
    };
}

function alertStatusBadge(string $status): string {
    return match ($status) {
        'active'       => '<span class="badge bg-danger">ACTIVE</span>',
        'acknowledged' => '<span class="badge bg-secondary">ACKNOWLEDGED</span>',
        'resolved'     => '<span class="badge bg-success">Resolved</span>',
        default        => '<span class="badge bg-secondary">' . htmlspecialchars($status) . '</span>',
    };
}

function alertTypeLabel(string $type): string {
    return match ($type) {
        'turbidity_before', 'turbidity_after', 'turbidity', 'high_turbidity_before', 'high_turbidity_after' => 'Turbidity',
        'ph', 'pH' => 'pH',
        'temperature' => 'Temperature',
        'device_offline', 'device', 'connection', 'connection_failure' => 'Device/Connection',
        default => ucwords(str_replace('_', ' ', $type)),
    };
}

function pgQueryAlerts(int $page): string {
    return '?' . http_build_query(array_filter([
        'severity'  => get('severity', 'all') !== 'all' ? get('severity', 'all') : '',
        'status'    => get('status', 'active'),
        'type'      => get('type',     'all') !== 'all' ? get('type',     'all') : '',
        'date_from' => get('date_from'),
        'date_to'   => get('date_to'),
        'page'      => $page,
    ]));
}

function alertCounterUrl(string $filter, string $value): string {
    // Summary counts are global; links must show the matching scope without stale filters.
    $query = $filter === 'severity'
        ? ['status' => 'active', 'severity' => $value]
        : ['status' => $value];
    return url('pages/alerts.php') . '?' . http_build_query($query);
}

$hasFilters = $filterSeverity !== 'all'
    || $filterStatus !== 'all'
    || $filterType !== 'all'
    || $dateFrom !== ''
    || $dateTo !== '';

$pageTitle = 'Alerts & Notifications';
include __DIR__ . '/includes/header.php';
?>


<!-- Active alerts summary -->
    <a href="<?= alertCounterUrl('status', 'active') ?>" class="d-inline-block text-decoration-none mb-3">
        <span class="badge bg-danger fs-6 px-3 py-2">
            <i class="bi bi-bell-fill me-1"></i><?= $counts['active'] ?> Active Alerts
        </span>
    </a>

<!-- Filters -->
<div class="card hf-card mb-3">
    <div class="card-body py-2">
        <form method="GET" action="<?= url('pages/alerts.php') ?>" class="row g-2 align-items-end">

            <div class="col-sm-6 col-md-4 col-lg-2">
                <label class="form-label small fw-semibold mb-1">Severity</label>
                <select name="severity" class="form-select form-select-sm hf-input">
                    <option value="all"     <?= $filterSeverity==='all'      ?'selected':'' ?>>All</option>
                    <option value="critical"<?= $filterSeverity==='critical' ?'selected':'' ?>>Critical</option>
                    <option value="warning" <?= $filterSeverity==='warning'  ?'selected':'' ?>>Warning</option>
                </select>
            </div>

            <div class="col-sm-6 col-md-4 col-lg-2">
                <label class="form-label small fw-semibold mb-1">Status</label>
                <select name="status" class="form-select form-select-sm hf-input">
                    <option value="all"          <?= $filterStatus==='all'          ?'selected':'' ?>>All Historical Records</option>
                    <option value="active"        <?= $filterStatus==='active'        ?'selected':'' ?>>Active</option>
                    <option value="acknowledged"  <?= $filterStatus==='acknowledged'  ?'selected':'' ?>>Acknowledged</option>
                    <option value="resolved" <?= $filterStatus==='resolved' ?'selected':'' ?>>Resolved</option>
                </select>
            </div>

            <div class="col-sm-6 col-md-4 col-lg-2">
                <label class="form-label small fw-semibold mb-1">Type</label>
                <select name="type" class="form-select form-select-sm hf-input">
                    <option value="all">All Types</option>
                    <?php foreach ($alertTypes as $at): ?>
                        <option value="<?= e($at) ?>"
                            <?= $filterType === $at ? 'selected' : '' ?>>
                            <?= e(alertTypeLabel((string)$at)) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="col-sm-6 col-md-4 col-lg-2">
                <label class="form-label small fw-semibold mb-1">From</label>
                <input type="date" name="date_from"
                       class="form-control form-control-sm hf-input"
                       value="<?= e($dateFrom) ?>">
            </div>

            <div class="col-sm-6 col-md-4 col-lg-2">
                <label class="form-label small fw-semibold mb-1">To</label>
                <input type="date" name="date_to"
                       class="form-control form-control-sm hf-input"
                       value="<?= e($dateTo) ?>">
            </div>

            <div class="col-sm-auto d-flex gap-2">
                <button type="submit" class="btn btn-sm hf-btn-primary">
                    <i class="bi bi-funnel me-1"></i>Filter
                </button>
                <a href="<?= url('pages/alerts.php') ?>" class="btn btn-sm btn-outline-secondary">
                    <i class="bi bi-arrow-counterclockwise me-1"></i>Reset
                </a>
            </div>
        </form>
    </div>
</div>

<!-- Results summary -->
<p class="text-muted small mb-2">
    Showing <?= count($alerts) ?> of <?= number_format($totalRows) ?> alert<?= $totalRows !== 1 ? 's' : '' ?>
</p>

<!-- Alerts table -->
<div class="card hf-card">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table hf-table mb-0">
                <thead>
                    <tr>
                        <th>Type</th>
                        <th>Severity</th>
                        <th>Message</th>
                        <th>Reading</th>
                        <th>Limit</th>
                        <th>Status</th>
                        <th>Date / Time</th>
                        <th class="text-end">Action</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($alerts)): ?>
                    <tr>
                        <td colspan="8" class="hf-empty-state text-center">
                            <i class="bi bi-check2-all fs-2 d-block mb-2 text-success"></i>
                            <?php if ($hasFilters): ?>
                                <strong class="d-block mb-1">No matching alerts found.</strong>
                                <span class="text-muted">Try changing or resetting your filters.</span>
                            <?php else: ?>
                                <strong class="d-block mb-1">No active alerts</strong>
                                <span class="text-muted">No sensor or system issues currently require attention.</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($alerts as $al): ?>
                    <tr class="<?= $al['status'] !== 'active' ? 'opacity-75' : '' ?>">
                        <td class="small fw-semibold text-nowrap">
                            <?= e(alertTypeLabel((string)$al['alert_type'])) ?>
                            <?php if ($al['gsm_sent']): ?>
                                <span class="badge bg-info ms-1" title="SMS sent via GSM">
                                    <i class="bi bi-phone"></i>
                                </span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <span class="badge bg-<?= severityBadge($al['severity']) ?>">
                                <?= e(strtoupper($al['severity'])) ?>
                            </span>
                        </td>
                        <td style="max-width:260px">
                            <span title="<?= e($al['message']) ?>">
                                <?= e(mb_strimwidth($al['message'], 0, 90, '…')) ?>
                            </span>
                        </td>
                        <td class="text-nowrap">
                            <?= $al['sensor_value'] !== null
                                ? e(number_format((float)$al['sensor_value'], 2))
                                : '<span class="text-muted">—</span>' ?>
                        </td>
                        <td class="text-nowrap">
                            <?= $al['threshold_value'] !== null
                                ? e(number_format((float)$al['threshold_value'], 2))
                                : '<span class="text-muted">—</span>' ?>
                        </td>
                        <td><?= alertStatusBadge($al['status']) ?></td>
                        <td class="text-nowrap small text-muted">
                            <?= e(formatDate($al['created_at'], 'M d, Y h:i A')) ?>
                            <?php if ($al['acknowledged_at']): ?>
                                <div class="text-success" style="font-size:.7rem">
                                    Acknowledged <?= e(formatDate($al['acknowledged_at'], 'M d, Y h:i A')) ?>
                                </div>
                                <div class="text-success" style="font-size:.7rem">
                                    Ack by <?= e($al['ack_by_name'] ?? '—') ?>
                                </div>
                            <?php endif; ?>
                        </td>
                        <td class="text-end text-nowrap">
                            <?php if ($al['status'] === 'active' && hasPermission('acknowledge_alerts')): ?>
                                <form method="POST" action="<?= url('pages/alerts.php') ?>" class="d-inline">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action"   value="acknowledge">
                                    <input type="hidden" name="alert_id" value="<?= $al['id'] ?>">
                                    <button type="submit"
                                            class="btn btn-sm btn-outline-success"
                                            title="Mark this alert as seen"
                                            onclick="return confirm('Acknowledge this alert as seen? This does not resolve the underlying problem.')">
                                        <i class="bi bi-check2-circle me-1"></i>Acknowledge
                                    </button>
                                </form>
                            <?php else: ?>
                                <span class="text-muted small">—</span>
                            <?php endif; ?>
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
<nav class="mt-3" aria-label="Alerts pagination">
    <ul class="pagination pagination-sm justify-content-center">
        <li class="page-item <?= $pg['page'] <= 1 ? 'disabled':'' ?>">
            <a class="page-link" href="<?= url('pages/alerts.php').pgQueryAlerts($pg['page']-1) ?>">
                <i class="bi bi-chevron-left"></i>
            </a>
        </li>
        <?php for ($p = 1; $p <= $pg['total_pages']; $p++): ?>
            <li class="page-item <?= $p===$pg['page']?'active':'' ?>">
                <a class="page-link" href="<?= url('pages/alerts.php').pgQueryAlerts($p) ?>"><?= $p ?></a>
            </li>
        <?php endfor; ?>
        <li class="page-item <?= $pg['page']>=$pg['total_pages']?'disabled':'' ?>">
            <a class="page-link" href="<?= url('pages/alerts.php').pgQueryAlerts($pg['page']+1) ?>">
                <i class="bi bi-chevron-right"></i>
            </a>
        </li>
    </ul>
</nav>
<?php endif; ?>

<script>
setInterval(function () {
    window.location.reload();
}, 10000);
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
