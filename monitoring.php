<?php
/**
 * HydroFilt Live Monitoring
 * Shows only the current ESP32 sensor readings.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/sensor_reading_storage.php';

requireLogin();
requirePermission('view_monitoring');

$pdo = getDB();

$thresholds = getMonitoringLimits($pdo) + [
    'device_offline_threshold_seconds' => 120,
];

try {
    $rows = $pdo->query(
        'SELECT setting_key, setting_value FROM system_settings
         WHERE setting_key = "device_offline_threshold_seconds"'
    )->fetchAll();

    foreach ($rows as $row) {
        $thresholds[$row['setting_key']] = (float)$row['setting_value'];
    }
} catch (PDOException) {
}

$tdsMax = null;
try {
    $configuredTdsMax = $pdo->query(
        "SELECT setting_value FROM system_settings WHERE setting_key = 'tds_max'"
    )->fetchColumn();
    if (is_numeric($configuredTdsMax) && is_finite((float)$configuredTdsMax) && (float)$configuredTdsMax >= 0) {
        $tdsMax = (float)$configuredTdsMax;
    }
} catch (PDOException) {
}

$latest = null;
try {
    $latest = latestSensorReading($pdo);
} catch (PDOException) {
}

$hasData = $latest !== null;
$refreshSecs = 10;
$offlineSecs = (int)$thresholds['device_offline_threshold_seconds'];
$deviceOnline = $hasData && !empty($latest['last_seen_at'])
    && (time() - strtotime($latest['last_seen_at'])) < $offlineSecs;

$ph = $deviceOnline && $latest['ph'] !== null ? (float)$latest['ph'] : null;
$turbidity = $deviceOnline && $latest['turbidity_before'] !== null
    ? (float)$latest['turbidity_before']
    : null;
$temperature = $deviceOnline && $latest['temperature'] !== null ? (float)$latest['temperature'] : null;
$tds = $deviceOnline && $latest['tds'] !== null ? (float)$latest['tds'] : null;

function monitoringCardClass(?float $value, float $min, float $max): string
{
    if ($value === null) {
        return 'hf-card-sensor--unknown';
    }

    return $value >= $min && $value <= $max
        ? 'hf-card-sensor--normal'
        : 'hf-card-sensor--alert';
}

function monitoringStatus(?float $value, float $min, float $max): string
{
    if ($value === null) {
        return '<span class="badge bg-secondary"><i class="bi bi-dash-circle me-1"></i>NO DATA</span>';
    }

    if ($value >= $min && $value <= $max) {
        return '<span class="badge bg-success"><i class="bi bi-check-circle me-1"></i>NORMAL</span>';
    }

    return '<span class="badge bg-danger"><i class="bi bi-exclamation-triangle me-1"></i>ABNORMAL</span>';
}

$pageTitle = 'Live Monitoring';
include __DIR__ . '/includes/header.php';
?>

<script>
window.HydroFilt = window.HydroFilt || {};
window.HydroFilt.apiUrl = '<?= url('api/latest_reading.php') ?>';
window.HydroFilt.refreshMs = <?= $refreshSecs * 1000 ?>;
window.HydroFilt.thresholds = {
    ph_min: <?= (float)$thresholds['ph_min'] ?>,
    ph_max: <?= (float)$thresholds['ph_max'] ?>,
    turbidity_before_max: <?= (float)$thresholds['turbidity_before_max'] ?>,
    temp_min: <?= (float)$thresholds['temp_min'] ?>,
    temp_max: <?= (float)$thresholds['temp_max'] ?>
};
</script>


<div class="hf-status-bar d-flex flex-wrap align-items-center justify-content-between gap-3 mb-3">
    <div class="d-flex align-items-center gap-2">
        <span class="badge px-3 py-2 fs-6 d-flex align-items-center gap-2 <?= $deviceOnline ? 'bg-danger' : 'bg-secondary' ?>"
              id="hf-live-indicator">
            <span class="hf-dot <?= $deviceOnline ? 'hf-dot--red' : 'hf-dot--gray' ?>"
                  style="<?= $deviceOnline ? 'animation:hfPulse 1.2s infinite' : '' ?>"></span>
            LIVE MONITORING
        </span>
    </div>

    <div class="small text-muted d-flex flex-wrap align-items-center gap-3">
        <span id="hf-refresh-countdown">Refreshes in <?= $refreshSecs ?>s</span>
        <span>
            <i class="bi bi-clock me-1"></i>Last Update:
            <strong id="hf-last-update">
                <?= $hasData ? e(date('M d, Y h:i:s A', strtotime($latest['recorded_at']))) : 'No data' ?>
            </strong>
            <span id="hf-last-update-relative" class="text-muted ms-1"></span>
        </span>
    </div>
</div>

<div id="hf-connection-error"
     class="alert alert-warning hf-primary-state <?= $deviceOnline ? 'd-none' : '' ?>"
     role="status">
    <i class="bi bi-router me-2"></i>
    <span><strong>Device Offline</strong> — No sensor data is currently being received from the ESP32. Retrying automatically...</span>
</div>

<div class="row g-3">
    <div class="col-12 col-md-6 col-xl-3">
        <div class="card hf-card-sensor hf-card-sensor--unknown h-100" id="hf-card-tds">
            <div class="card-body text-center py-4">
                <div class="hf-sensor-icon fs-1"><i class="bi bi-droplet"></i></div>
                <div class="hf-sensor-label fs-6 mb-2">TDS (TOTAL DISSOLVED SOLIDS)</div>
                <div class="hf-sensor-value display-4 fw-bold" id="hf-tds-value"><?= $tds !== null ? number_format($tds, 2) : '&mdash;' ?></div>
                <div class="hf-sensor-unit mb-2">ppm</div>
                <div id="hf-tds-status"><?= $tds === null ? monitoringStatus(null, 0, 0) : '' ?></div>
                <div class="hf-sensor-range mt-2">
                    Acceptable limit: <?= $tdsMax !== null ? '&le; ' . e((string)$tdsMax) . ' ppm' : 'Not configured' ?>
                </div>
            </div>
        </div>
    </div>
    <div class="col-12 col-md-6 col-xl-3">
        <div class="card hf-card-sensor <?= monitoringCardClass($ph, $thresholds['ph_min'], $thresholds['ph_max']) ?> h-100"
             id="hf-card-ph">
            <div class="card-body text-center py-4">
                <div class="hf-sensor-icon fs-1"><i class="bi bi-droplet-half"></i></div>
                <div class="hf-sensor-label fs-6 mb-2">pH Level</div>
                <div class="hf-sensor-value display-4 fw-bold" id="hf-ph-value">
                    <?= $ph !== null ? number_format($ph, 2) : '—' ?>
                </div>
                <div class="hf-sensor-unit mb-2">pH</div>
                <div id="hf-ph-status"><?= monitoringStatus($ph, $thresholds['ph_min'], $thresholds['ph_max']) ?></div>
                <div class="hf-sensor-range mt-2">
                    Acceptable range: <?= $thresholds['ph_min'] ?>–<?= $thresholds['ph_max'] ?> pH
                </div>
            </div>
        </div>
    </div>

    <div class="col-12 col-md-6 col-xl-3">
        <div class="card hf-card-sensor <?= monitoringCardClass($turbidity, 0, $thresholds['turbidity_before_max']) ?> h-100"
             id="hf-card-turb-before">
            <div class="card-body text-center py-4">
                <div class="hf-sensor-icon fs-1"><i class="bi bi-eye"></i></div>
                <div class="hf-sensor-label fs-6 mb-2">Turbidity</div>
                <div class="hf-sensor-value display-4 fw-bold" id="hf-turb-before-value">
                    <?= $turbidity !== null ? number_format($turbidity, 1) : '—' ?>
                </div>
                <div class="hf-sensor-unit mb-2">NTU</div>
                <div id="hf-turb-before-status"><?= monitoringStatus($turbidity, 0, $thresholds['turbidity_before_max']) ?></div>
                <div class="hf-sensor-range mt-2">
                    Acceptable limit: ≤ <?= $thresholds['turbidity_before_max'] ?> NTU
                </div>
            </div>
        </div>
    </div>

    <div class="col-12 col-md-6 col-xl-3">
        <div class="card hf-card-sensor <?= monitoringCardClass($temperature, $thresholds['temp_min'], $thresholds['temp_max']) ?> h-100"
             id="hf-card-temp">
            <div class="card-body text-center py-4">
                <div class="hf-sensor-icon fs-1"><i class="bi bi-thermometer-half"></i></div>
                <div class="hf-sensor-label fs-6 mb-2">Temperature</div>
                <div class="hf-sensor-value display-4 fw-bold" id="hf-temp-value">
                    <?= $temperature !== null ? number_format($temperature, 1) : '—' ?>
                </div>
                <div class="hf-sensor-unit mb-2">°C</div>
                <div id="hf-temp-status"><?= monitoringStatus($temperature, $thresholds['temp_min'], $thresholds['temp_max']) ?></div>
                <div class="hf-sensor-range mt-2">
                    Acceptable range: <?= $thresholds['temp_min'] ?>°C–<?= $thresholds['temp_max'] ?>°C
                </div>
            </div>
        </div>
    </div>
</div>

<style>
@keyframes hfPulse {
    0%, 100% { opacity: 1; transform: scale(1); }
    50% { opacity: .4; transform: scale(1.5); }
}
</style>

<script src="<?= asset('js/monitoring.js') ?>?v=<?= filemtime(__DIR__ . '/assets/js/monitoring.js') ?>"></script>
<script>
// Keep this page's TDS placeholder and badge in sync with the shared poller.
// Manufacturer measurement limits are not water-quality thresholds.
(function () {
    var value = document.getElementById('hf-tds-value');
    var status = document.getElementById('hf-tds-status');
    var noDataBadge = <?= json_encode(monitoringStatus(null, 0, 0)) ?>;
    new MutationObserver(function () {
        var text = value.textContent.trim();
        var missing = text === 'No Data' || text === '\u2014' || text === '';
        if (missing && text !== '\u2014') value.textContent = '\u2014';
        status.innerHTML = missing ? noDataBadge : '';
    }).observe(value, { childList: true, characterData: true, subtree: true });
})();
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
