<?php
/**
 * HydroFilt – Dashboard
 * File: pages/dashboard.php
 *
 * Landing page after login.
 * Deliberately provides only a high-level operational summary. Detailed
 * readings, history, alerts, and filtration controls live on their own pages.
 */

declare(strict_types=1);
require_once __DIR__ . '/alert_lifecycle.php';

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/sensor_reading_storage.php';
require_once __DIR__ . '/system_status.php';

requireLogin();
requirePermission('view_dashboard');

$pdo = getDB();

// Saved monitoring limits plus non-classification operational settings.
$thresholds = getMonitoringLimits($pdo);
$thresholds['tds_max'] = null;
try {
    $rows = $pdo->query(
        'SELECT setting_key, setting_value FROM system_settings
         WHERE setting_key IN ("device_offline_threshold_seconds",
                               "dashboard_refresh_interval", "tds_max")'
    )->fetchAll();
    foreach ($rows as $r) {
        if ($r['setting_key'] !== 'tds_max' || (is_numeric($r['setting_value']) && is_finite((float)$r['setting_value']) && (float)$r['setting_value'] >= 0)) {
            $thresholds[$r['setting_key']] = (float)$r['setting_value'];
        }
    }
} catch (PDOException) {}

$t           = $thresholds;
$refreshSecs = max(5, (int)($t['dashboard_refresh_interval'] ?? 10));

// ── Latest reading ────────────────────────────────────────────────────────
$latest = null;
try {
    $latest = latestSensorReading($pdo);
} catch (PDOException) {}

$hasData     = $latest !== null;
$systemStatus = sharedSystemStatus($pdo);
$deviceOnline = $systemStatus['device'] === 'ONLINE';

// ── Latest important active alert ─────────────────────────────────────────
$latestAlert = null;
$activeAlertCount = 0;
try {
    $activeAlertCount = countActiveAlertConditions($pdo);
} catch (PDOException) {}
try {
    $latestAlert = $pdo->query(
        'SELECT id, alert_type, severity, message, created_at
         FROM alerts WHERE status = "active"
         ORDER BY FIELD(severity, "critical", "warning", "info"), created_at DESC
         LIMIT 1'
    )->fetch() ?: null;
} catch (PDOException) {}

$ph   = $deviceOnline && $hasData && $latest['ph']              !== null ? (float)$latest['ph']              : null;
$tBef = $deviceOnline && $hasData && $latest['turbidity_before'] !== null ? (float)$latest['turbidity_before'] : null;
$temp = $deviceOnline && $hasData && $latest['temperature']      !== null ? (float)$latest['temperature']      : null;
$tds = $deviceOnline && $hasData && ($latest['tds'] ?? null) !== null ? (float)$latest['tds'] : null;
$hasSensorValues = $ph !== null || $tBef !== null || $temp !== null || ($t['tds_max'] !== null && $tds !== null);

$issues = [];
if ($ph   !== null && ($ph   < $t['ph_min']   || $ph   > $t['ph_max']))  $issues[] = 'pH is outside acceptable range';
if ($tBef !== null && $tBef > $t['turbidity_before_max'])                  $issues[] = 'Turbidity exceeds threshold';
if ($temp !== null && ($temp < $t['temp_min']  || $temp > $t['temp_max'])) $issues[] = 'Temperature is outside monitored range';
if ($tds !== null && $t['tds_max'] !== null && $tds > $t['tds_max']) $issues[] = 'TDS exceeds threshold';

$useSimplifiedDashboard = false;
$pendingCommand = null;
if ($useSimplifiedDashboard) {
    try {
        $pendingCommand = $pdo->query(
            'SELECT id, command, status, requested_at
             FROM filtration_commands
             WHERE status IN ("pending", "sent")
             ORDER BY requested_at DESC
             LIMIT 1'
        )->fetch() ?: null;
    } catch (PDOException) {}
}

$waterCondition = !$hasSensorValues
    ? 'NO DATA'
    : (empty($issues) ? 'WITHIN MONITORED LIMITS' : 'NEEDS ATTENTION / NEEDS FILTRATION');
$waterConditionClass = !$hasSensorValues
    ? 'alert-secondary'
    : (empty($issues) ? 'alert-success' : 'alert-warning');

$reportedPumpState = $hasData ? strtolower((string)($latest['filtration_status'] ?? '')) : '';
if ($pendingCommand) {
    $filtrationLabel = 'COMMAND PENDING';
    $filtrationClass = 'text-warning';
} elseif (!$deviceOnline) {
    $filtrationLabel = 'UNKNOWN / OFFLINE';
    $filtrationClass = 'text-secondary';
} elseif (in_array($reportedPumpState, ['on', 'running'], true)) {
    $filtrationLabel = 'RUNNING';
    $filtrationClass = 'text-success';
} elseif (in_array($reportedPumpState, ['off', 'idle', 'completed'], true)) {
    $filtrationLabel = 'NOT RUNNING';
    $filtrationClass = 'text-secondary';
} else {
    $filtrationLabel = 'UNKNOWN / OFFLINE';
    $filtrationClass = 'text-secondary';
}

// One renderer serves the initial page and Dashboard-only live refresh.
function dashboardQualityMarkup(bool $hasSensorValues, array $issues, bool $tdsConfigured): string
{
    ob_start();
    ?>
                    <div class="hf-quality-status <?= !$hasSensorValues ? 'hf-quality-status--unknown' : (empty($issues) ? 'hf-quality-status--ok' : 'hf-quality-status--warn') ?>"
                         id="dashboard-quality-block">
                        <i id="dashboard-quality-icon" class="bi <?= !$hasSensorValues ? 'bi-dash-circle' : (empty($issues) ? 'bi-check-circle-fill' : 'bi-exclamation-triangle-fill') ?> flex-shrink-0 fs-4"></i>
                        <div id="dashboard-quality-issues">
                            <?php if (!$hasSensorValues): ?>
                                <strong>Water quality status unavailable</strong>
                                <div class="small mt-1">A status will appear after a current sensor reading is received.</div>
                            <?php elseif (empty($issues)): ?>
                                <strong>Within Configured Monitoring Range</strong>
                                <div class="small mt-1">Available sensor readings are within configured thresholds.<?= $tdsConfigured ? '' : ' TDS is not classified.' ?></div>
                            <?php else: ?>
                                <strong><?= count($issues) ?> parameter<?= count($issues)>1?'s':'' ?> outside threshold</strong>
                                <ul class="mb-0 ps-3 mt-1">
                                    <?php foreach ($issues as $i): ?>
                                        <li class="text-danger small"><?= e($i) ?></li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                        </div>
                    </div>
    <?php
    return (string)ob_get_clean();
}

if (get('quality_status') === '1') {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode(['html' => dashboardQualityMarkup($hasSensorValues, $issues, $t['tds_max'] !== null)]);
    exit;
}

$pageTitle = 'System Overview';
include __DIR__ . '/includes/header.php';
?>

<!-- HydroFilt config for monitoring.js -->
<script>
window.HydroFilt = window.HydroFilt || {};
window.HydroFilt.apiUrl     = '<?= url('api/latest_reading.php') ?>';
window.HydroFilt.refreshMs  = <?= $refreshSecs * 1000 ?>;
window.HydroFilt.thresholds = {
    ph_min:               <?= (float)$t['ph_min'] ?>,
    ph_max:               <?= (float)$t['ph_max'] ?>,
    turbidity_before_max: <?= (float)$t['turbidity_before_max'] ?>,
    temp_min:             <?= (float)$t['temp_min'] ?>,
    temp_max:             <?= (float)$t['temp_max'] ?>
};
</script>

<?php if ($useSimplifiedDashboard): ?>

<div class="row g-3 mb-3">
    <div class="col-lg-7">
        <section class="card hf-card h-100" aria-labelledby="health-water-condition">
            <div class="card-header hf-card-header" id="health-water-condition">
                <i class="bi bi-water me-2"></i>Current Water Condition
            </div>
            <div class="card-body">
                <div class="alert <?= $waterConditionClass ?> mb-2">
                    <strong><?= e($waterCondition) ?></strong>
                </div>
                <?php if ($hasSensorValues && $issues): ?>
                    <div class="small text-muted"><?= e(implode(' • ', $issues)) ?></div>
                <?php elseif ($hasSensorValues): ?>
                    <div class="small text-muted">Based on the configured monitoring limits only; this does not certify potability.</div>
                <?php else: ?>
                    <div class="small text-muted">Waiting for the first sensor reading from the ESP32.</div>
                <?php endif; ?>
            </div>
        </section>
    </div>

    <div class="col-lg-5">
        <section class="card hf-card h-100" aria-labelledby="health-device-status">
            <div class="card-header hf-card-header" id="health-device-status">
                <i class="bi bi-cpu me-2"></i>Device Status
            </div>
            <div class="card-body d-flex flex-column justify-content-center gap-2">
                <div>
                    <span data-system-dot="device" class="hf-dot <?= $deviceOnline ? 'hf-dot--green' : 'hf-dot--red' ?> me-1"></span>
                    ESP32: <strong data-system-text="device"><?= $systemStatus['device'] ?></strong>
                </div>
                <div class="small text-muted">
                    <i class="bi bi-clock me-1"></i>Last Sensor Update:
                    <strong><?= $hasData ? e(formatDate($latest['recorded_at'], 'M d, Y h:i:s A')) : 'No data' ?></strong>
                </div>
            </div>
        </section>
    </div>
</div>

<section class="card hf-card mb-3" aria-labelledby="health-current-readings">
    <div class="card-header hf-card-header" id="health-current-readings">
        <i class="bi bi-activity me-2"></i>Current Sensor Readings
    </div>
    <div class="card-body">
        <div class="row g-3 text-center">
            <div class="col-md-4">
                <div class="text-muted small">pH</div>
                <div class="fs-3 fw-bold"><?= $ph !== null ? number_format($ph, 2) : '—' ?></div>
                <div class="small text-muted">pH</div>
            </div>
            <div class="col-md-4">
                <div class="text-muted small">Turbidity</div>
                <div class="fs-3 fw-bold"><?= $tBef !== null ? number_format($tBef, 1) : '—' ?></div>
                <div class="small text-muted">NTU</div>
            </div>
            <div class="col-md-4">
                <div class="text-muted small">Temperature</div>
                <div class="fs-3 fw-bold"><?= $temp !== null ? number_format($temp, 1) : '—' ?></div>
                <div class="small text-muted">°C</div>
            </div>
        </div>
    </div>
</section>

<div class="row g-3 mb-3">
    <div class="col-md-6">
        <section class="card hf-card h-100" aria-labelledby="health-active-alerts">
            <div class="card-header hf-card-header d-flex justify-content-between align-items-center" id="health-active-alerts">
                <span><i class="bi bi-bell-fill me-2"></i>Active Alerts</span>
                <a href="<?= url('pages/alerts.php') ?>" class="btn btn-sm bg-white text-primary border-0 fw-semibold shadow-sm">View Details</a>
            </div>
            <div class="card-body d-flex align-items-center gap-3">
                <div class="display-5 fw-bold <?= $activeAlertCount > 0 ? 'text-danger' : 'text-success' ?>"><?= $activeAlertCount ?></div>
                <div><?= $activeAlertCount > 0 ? 'active alert' . ($activeAlertCount === 1 ? '' : 's') . ' requiring review.' : 'No active alerts requiring attention.' ?></div>
            </div>
        </section>
    </div>

    <div class="col-md-6">
        <section class="card hf-card h-100" aria-labelledby="health-filtration-status">
            <div class="card-header hf-card-header d-flex justify-content-between align-items-center" id="health-filtration-status">
                <span><i class="bi bi-filter-circle me-2"></i>Filtration Status</span>
                <a href="<?= url('pages/filtration.php') ?>" class="btn btn-sm bg-white text-primary border-0 fw-semibold shadow-sm">Open Control</a>
            </div>
            <div class="card-body d-flex align-items-center">
                <strong class="fs-4 <?= $filtrationClass ?>"><?= e($filtrationLabel) ?></strong>
            </div>
        </section>
    </div>
</div>

<?php else: ?>

<!-- ── Status bar ─────────────────────────────────────────────────────── -->
<style>
#system-overview .hf-status-bar,
#system-overview .hf-card {
    border: 1px solid #dfe7f0;
    border-radius: 12px;
    box-shadow: 0 3px 12px rgba(13,43,78,.05);
}
#system-overview .hf-status-bar { padding: 1.15rem 1.25rem; background: #fff; }
#system-overview .hf-status-pill { font-size: .85rem; }
#system-overview .hf-status-pill strong { font-weight: 600; }
#system-overview .hf-card-header {
    background: #f7faff;
    color: #0d2b4e;
    border-bottom: 1px solid #e5edf5;
    padding: 1rem 1.25rem;
    font-size: .95rem;
    font-weight: 600;
    border-radius: 12px 12px 0 0;
    gap: .75rem;
    flex-wrap: wrap;
}
#system-overview .card-body:not(.p-0) { padding: 1.25rem; }
#system-overview .hf-quality-status { margin: 0; padding: 1rem; border-radius: 8px; }
#system-overview .hf-quality-status strong { font-size: 1rem; }
@media (max-width: 767px) {
    #system-overview .hf-status-pill.ms-auto { margin-left: 0 !important; width: 100%; flex-wrap: wrap; }
}
</style>
<div id="system-overview">
<div class="row g-2 mb-3">
    <div class="col-12">
        <div class="hf-status-bar d-flex flex-wrap align-items-center gap-3">
            <span class="hf-status-pill fw-semibold text-dark">
                <i class="bi bi-display me-1 text-primary"></i>System Status
            </span>
            <span class="vr d-none d-md-block"></span>

            <span class="hf-status-pill">
                <span class="hf-dot hf-dot--<?= systemStatusColor($systemStatus['device']) ?>"
                      data-system-dot="device" id="hf-dot-device"></span>
                ESP32: <strong class="ms-1" data-system-text="device" id="hf-device-status">
                    <?= $systemStatus['device'] ?>
                </strong>
            </span>

            <span class="hf-status-pill">
                <span class="hf-dot hf-dot--<?= systemStatusColor($systemStatus['wifi']) ?>"
                      data-system-dot="wifi" id="hf-dot-wifi"></span>
                Wi-Fi: <strong class="ms-1" data-system-text="wifi" id="hf-wifi-status">
                    <?= $systemStatus['wifi'] ?>
                </strong>
            </span>

            <span class="hf-status-pill">
                <span class="hf-dot hf-dot--<?= systemStatusColor($systemStatus['gsm']) ?>"
                      data-system-dot="gsm" id="hf-dot-gsm"></span>
                GSM: <strong class="ms-1" data-system-text="gsm" id="hf-gsm-status">
                    <?= $systemStatus['gsm'] ?>
                </strong>
            </span>

            <span class="hf-status-pill ms-auto text-muted small">
                <i class="bi bi-clock me-1"></i>Last update:
                <strong id="hf-last-update">
                    <?= $hasData ? e(date('M d, Y h:i:s A', strtotime($latest['recorded_at']))) : '—' ?>
                </strong>
            </span>
        </div>
    </div>
</div>

<!-- No data notice -->
<div id="hf-no-data-notice"
     class="alert alert-secondary hf-primary-state <?= $hasData ? 'd-none' : '' ?>" role="status">
    <i class="bi bi-router me-2"></i>
    <span><strong>Monitoring device unavailable</strong> — waiting for ESP32 sensor data. Retrying automatically.</span>
</div>

<!-- Connection error notice -->
<div id="hf-connection-error"
     class="alert alert-warning d-none" role="alert">
    <i class="bi bi-exclamation-triangle me-2"></i>
    <span><strong>Monitoring device unavailable</strong> — waiting for ESP32 sensor data. Retrying automatically.</span>
</div>

<!-- ── Dashboard summary ──────────────────────────────────────────────── -->
<div class="row g-3 mb-3">
    <div class="col-lg-6">
        <div class="card hf-card h-100">
            <div class="card-header hf-card-header">
                <i class="bi bi-water me-2"></i>Water Quality Status
            </div>
            <div class="card-body">
                <div id="dashboard-quality-content"><?= dashboardQualityMarkup($hasSensorValues, $issues, $t['tds_max'] !== null) ?></div>
            </div>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="card hf-card h-100">
            <div class="card-header hf-card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-bell-fill me-2"></i>Latest Important Alert</span>
                <a href="<?= url('pages/alerts.php') ?>"
                   class="btn btn-sm bg-white text-primary border-0 fw-semibold shadow-sm">
                    View All Alerts
                </a>
            </div>
            <div class="card-body p-0">
                <?php if (!$latestAlert): ?>
                    <div class="d-flex flex-column align-items-center justify-content-center text-center h-100 py-4 px-3">
                        <i class="bi bi-check2-all fs-2 d-block mb-2 text-success"></i>
                        No active alerts requiring attention.
                    </div>
                <?php else: ?>
                    <?php
                    $iconCls = match($latestAlert['severity']) {
                        'critical' => 'bi-exclamation-octagon-fill text-danger',
                        'warning'  => 'bi-exclamation-triangle-fill text-warning',
                        default    => 'bi-info-circle-fill text-info',
                    };
                    ?>
                    <div class="p-4 d-flex gap-3 align-items-start">
                        <i class="bi <?= $iconCls ?> fs-3 flex-shrink-0"></i>
                        <div>
                            <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                                <strong><?= e(in_array($latestAlert['alert_type'], ['high_turbidity_before', 'high_turbidity_after', 'turbidity_before', 'turbidity_after', 'turbidity'], true) ? 'Turbidity' : ucwords(str_replace('_', ' ', $latestAlert['alert_type']))) ?></strong>
                                <span class="badge <?= $latestAlert['severity'] === 'critical' ? 'bg-danger' : ($latestAlert['severity'] === 'warning' ? 'bg-warning text-dark' : 'bg-info') ?>">
                                    <?= e(ucfirst($latestAlert['severity'])) ?>
                                </span>
                            </div>
                            <p class="mb-2 text-muted"><?= e($latestAlert['message']) ?></p>
                            <div class="small text-muted">
                                <i class="bi bi-clock me-1"></i><?= e(formatDate($latestAlert['created_at'], 'M d, Y h:i A')) ?>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div><!-- /.row dashboard summary -->
</div><!-- /#system-overview -->

<?php endif; ?>

<!-- Load monitoring.js after config block -->
<?php if (!$useSimplifiedDashboard): ?>
<script src="<?= asset('js/monitoring.js') ?>?v=<?= filemtime(__DIR__ . '/assets/js/monitoring.js') ?>"></script>
<script>
// Reuse PHP's shared device-status decision and quality renderer on every refresh.
(function () {
    var container = document.getElementById('dashboard-quality-content');
    if (!container) return;
    var unavailable = <?= json_encode(dashboardQualityMarkup(false, [], false), JSON_HEX_TAG | JSON_HEX_AMP) ?>;
    async function refreshQuality() {
        try {
            var response = await fetch(<?= json_encode(url('pages/dashboard.php') . '?quality_status=1') ?>, {
                credentials: 'same-origin', cache: 'no-store'
            });
            if (!response.ok) throw new Error('Quality status unavailable');
            var result = await response.json();
            if (typeof result.html !== 'string') throw new Error('Invalid quality status');
            container.innerHTML = result.html;
        } catch (error) {
            container.innerHTML = unavailable;
        }
        setTimeout(refreshQuality, <?= $refreshSecs * 1000 ?>);
    }
    refreshQuality();
})();

// Keep one clear system-unavailable message if live polling fails.
(function () {
    var noData = document.getElementById('hf-no-data-notice');
    var error = document.getElementById('hf-connection-error');
    if (!noData || !error || typeof MutationObserver === 'undefined') return;

    function consolidateSystemNotice() {
        if (!error.classList.contains('d-none')) {
            noData.classList.add('d-none');
        }
    }

    new MutationObserver(consolidateSystemNotice).observe(error, {
        attributes: true,
        attributeFilter: ['class']
    });
    consolidateSystemNotice();
})();
</script>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
