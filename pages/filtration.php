<?php
/**
 * HydroFilt Water Control
 * Manual filtration commands and confirmed device status.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/sensor_reading_storage.php';

requireLogin();

$pdo = getDB();
$canControl = hasPermission('control_filtration');

// A command the ESP32 fetched but never confirmed (e.g. Wi-Fi dropped during the
// request) would otherwise stay "sent" forever and keep the controls locked.
// The ESP32 normally confirms within a few seconds, so fail it after 45 s.
// The real pump state still comes from the ESP32's sensor readings.
try {
    $pdo->exec(
        "UPDATE filtration_commands
            SET status = 'failed',
                executed_at = NOW(),
                result_note = 'No confirmation from ESP32 within 45 seconds (connection interrupted). Please try again.'
          WHERE status = 'sent'
            AND sent_at IS NOT NULL
            AND sent_at < NOW() - INTERVAL 45 SECOND"
    );
} catch (PDOException) {
}

if (get('ajax') === 'command_status') {
    header('Content-Type: application/json; charset=utf-8');
    $commandId = (int)get('command_id');
    if ($commandId <= 0) {
        echo json_encode(['success' => false, 'message' => 'Invalid command.']);
        exit;
    }

    try {
        $commandStatement = $pdo->prepare(
            'SELECT id, command, status, result_note, executed_at
             FROM filtration_commands
             WHERE id = :id
             LIMIT 1'
        );
        $commandStatement->execute([':id' => $commandId]);
        $command = $commandStatement->fetch();
        echo json_encode([
            'success' => (bool)$command,
            'command' => $command ?: null,
        ], JSON_UNESCAPED_UNICODE);
    } catch (PDOException) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Could not retrieve command status.']);
    }
    exit;
}

$settings = sensorReadingLimits($pdo) + [
    'device_offline_threshold_seconds' => 120,
    'filtration_refresh_ms' => 4000,
];

try {
    $settingRows = $pdo->query(
        'SELECT setting_key, setting_value FROM system_settings
         WHERE setting_key IN ("device_offline_threshold_seconds", "filtration_refresh_ms")'
    )->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach ($settingRows as $key => $value) {
        $settings[$key] = (float)$value;
    }
} catch (PDOException) {
}

$latest = null;
try {
    $latest = latestSensorReading($pdo);
} catch (PDOException) {
}

$pendingCommand = null;
try {
    $pendingCommand = $pdo->query(
        'SELECT fc.id, fc.command, fc.status, fc.requested_at, u.full_name AS requested_by_name
         FROM filtration_commands fc
         LEFT JOIN users u ON fc.requested_by = u.id
         WHERE fc.command IN (\'pump_on\', \'pump_off\')
           AND fc.status IN (\'pending\', \'sent\')
         ORDER BY fc.requested_at DESC
         LIMIT 1'
    )->fetch() ?: null;
} catch (PDOException) {
}

$recentActivity = [];
try {
    $recentActivity = $pdo->query(
        'SELECT fc.command, fc.status, fc.requested_at, fc.executed_at, fc.result_note,
                u.full_name AS requested_by_name
         FROM filtration_commands fc
         LEFT JOIN users u ON fc.requested_by = u.id
         ORDER BY fc.requested_at DESC, fc.id DESC
         LIMIT 10'
    )->fetchAll();
} catch (PDOException) {
}

$confirmedStart = null;
try {
    $confirmedStart = $pdo->query(
        'SELECT fc.executed_at, fc.requested_at, u.full_name AS requested_by_name
         FROM filtration_commands fc
         LEFT JOIN users u ON fc.requested_by = u.id
         WHERE fc.command = "pump_on" AND fc.status = "executed"
         ORDER BY COALESCE(fc.executed_at, fc.requested_at) DESC
         LIMIT 1'
    )->fetch() ?: null;
} catch (PDOException) {
}

$hasData = $latest !== null;
$offlineSeconds = (int)$settings['device_offline_threshold_seconds'];
$deviceOnline = $hasData && !empty($latest['last_seen_at'])
    && (time() - strtotime($latest['last_seen_at'])) < $offlineSeconds;
$deviceId = $hasData ? (int)$latest['device_id'] : 1;
$filtrationStatus = $deviceOnline ? strtolower((string)$latest['filtration_status']) : 'unknown';
$isRunning = $deviceOnline && in_array($filtrationStatus, ['on', 'running'], true);
$isConfirmedStopped = $deviceOnline && in_array($filtrationStatus, ['off', 'idle', 'completed'], true);
$hasConfirmedState = $isRunning || $isConfirmedStopped;

// A heartbeat alone does not make an old sensor sample current.
$readingTime = $latest ? strtotime((string)($latest['recorded_at'] ?? '')) : false;
$readingFresh = $deviceOnline && $readingTime !== false
    && $readingTime <= time() && (time() - $readingTime) < $offlineSeconds;
$tds = $readingFresh && isset($latest['tds']) ? (float)$latest['tds'] : null;

$ph = $readingFresh && $latest['ph'] !== null ? (float)$latest['ph'] : null;
$turbidity = $readingFresh && $latest['turbidity_before'] !== null ? (float)$latest['turbidity_before'] : null;
$temperature = $readingFresh && $latest['temperature'] !== null ? (float)$latest['temperature'] : null;

function filtrationReasons(?float $ph, ?float $turbidity, ?float $temperature, ?float $tds, array $settings): array
{
    $reasons = [];
    if ($ph !== null && ($ph < $settings['ph_min'] || $ph > $settings['ph_max'])) {
        $reasons[] = [
            'reason' => 'pH is outside the configured range',
            'reading' => number_format($ph, 2) . ' pH',
            'limit' => $settings['ph_min'] . '–' . $settings['ph_max'] . ' pH',
        ];
    }
    if ($turbidity !== null && ($turbidity < 0 || $turbidity > $settings['turbidity_before_max'])) {
        $reasons[] = [
            'reason' => 'Turbidity exceeds the configured limit',
            'reading' => number_format($turbidity, 1) . ' NTU',
            'limit' => '≤ ' . $settings['turbidity_before_max'] . ' NTU',
        ];
    }
    if ($temperature !== null && ($temperature < $settings['temp_min'] || $temperature > $settings['temp_max'])) {
        $reasons[] = [
            'reason' => 'Temperature is outside the configured range',
            'reading' => number_format($temperature, 1) . ' °C',
            'limit' => $settings['temp_min'] . '–' . $settings['temp_max'] . ' °C',
        ];
    }
    if ($tds !== null && $settings['tds_max'] !== null && ($tds < 0 || $tds > $settings['tds_max'])) {
        $reasons[] = [
            'reason' => 'TDS is outside the configured range',
            'reading' => number_format($tds, 1) . ' ppm',
            'limit' => '0–' . $settings['tds_max'] . ' ppm',
        ];
    }
    return $reasons;
}

function filtrationCommandBadge(string $status): string
{
    return match ($status) {
        'pending' => '<span class="badge bg-warning text-dark">Pending</span>',
        'sent' => '<span class="badge bg-info text-dark">Sent</span>',
        'executed' => '<span class="badge bg-success">Confirmed</span>',
        'failed' => '<span class="badge bg-danger">Failed</span>',
        'cancelled' => '<span class="badge bg-secondary">Cancelled</span>',
        default => '<span class="badge bg-secondary">' . htmlspecialchars(ucfirst($status)) . '</span>',
    };
}

$reasons = filtrationReasons($ph, $turbidity, $temperature, $tds, $settings);
$hasCurrentReadings = $ph !== null || $turbidity !== null || $temperature !== null || $tds !== null;
$condition = !$hasCurrentReadings ? 'no_data' : ($reasons ? 'attention' : 'normal');
$conditionLabel = match ($condition) {
    'attention' => 'NEEDS FILTRATION',
    'normal' => 'WITHIN MONITORED LIMITS',
    default => 'NO DATA',
};
$conditionClass = match ($condition) {
    'attention' => 'alert-warning',
    'normal' => 'alert-success',
    default => 'alert-secondary',
};
$conditionIcon = match ($condition) {
    'attention' => 'bi-exclamation-triangle-fill',
    'normal' => 'bi-check-circle-fill',
    default => 'bi-dash-circle',
};

$pageTitle = 'Water Control';
include dirname(__DIR__) . '/includes/header.php';
?>

<script>
window.HydroFiltFiltration = {
    commandUrl: '<?= url('filtration_command.php') ?>',
    statusUrl: '<?= url('latest_reading.php') ?>',
    commandStatusUrl: '<?= url('pages/filtration.php') ?>',
    csrfToken: '<?= htmlspecialchars(getCsrfToken(), ENT_QUOTES, 'UTF-8') ?>',
    deviceId: <?= $deviceId ?>,
    refreshMs: <?= max(1000, (int)$settings['filtration_refresh_ms']) ?>,
    filtrationOn: <?= $isRunning ? 'true' : 'false' ?>,
    filtStatus: '<?= htmlspecialchars($filtrationStatus, ENT_QUOTES, 'UTF-8') ?>',
    deviceOnline: <?= $deviceOnline ? 'true' : 'false' ?>,
    canControl: <?= $canControl ? 'true' : 'false' ?>,
    hasPending: <?= $pendingCommand ? 'true' : 'false' ?>,
    pendingAction: '<?= $pendingCommand ? ($pendingCommand['command'] === 'pump_on' ? 'start' : 'stop') : '' ?>',
    pendingCommandId: <?= $pendingCommand ? (int)$pendingCommand['id'] : 0 ?>,
    freshnessSeconds: <?= $offlineSeconds ?>,
    serverTime: <?= time() * 1000 ?>,
    timezoneOffset: <?= json_encode(date('P')) ?>,
    initialReading: <?= json_encode($latest, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
    thresholds: {
        phMin: <?= (float)$settings['ph_min'] ?>,
        phMax: <?= (float)$settings['ph_max'] ?>,
        turbidityMax: <?= (float)$settings['turbidity_before_max'] ?>,
        tempMin: <?= (float)$settings['temp_min'] ?>,
        tempMax: <?= (float)$settings['temp_max'] ?>,
        tdsMax: <?= json_encode($settings['tds_max']) ?>
    },
    hasCurrentReadings: <?= $hasCurrentReadings ? 'true' : 'false' ?>,
    initialReasons: <?= json_encode($reasons, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>
};
</script>


<link rel="stylesheet" href="<?= asset('css/filtration-controls.css') ?>">
<div class="hf-control-page">
<section class="card hf-card mb-3" aria-labelledby="water-condition-heading">
    <div class="card-header hf-card-header" id="water-condition-heading">
        <i class="bi bi-water me-2"></i>Water Condition
    </div>
    <div class="card-body">
        <div class="row g-2 mb-3" aria-label="Current sensor readings">
            <?php foreach ([['ph', 'pH', $ph, 'pH'], ['turbidity', 'Turbidity', $turbidity, 'NTU'], ['temperature', 'Temperature', $temperature, '°C'], ['tds', 'TDS', $tds, 'ppm']] as [$key, $label, $value, $unit]): ?>
                <div class="col-6 col-md-3">
                    <div class="hf-control-reading">
                        <div class="small text-muted"><?= e($label) ?></div>
                        <strong id="hf-reading-<?= e($key) ?>"><?= $value !== null ? e(number_format($value, $key === 'ph' ? 2 : 1) . ' ' . $unit) : 'NO DATA' ?></strong>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
        <div id="hf-water-condition" class="alert <?= $conditionClass ?> mb-0">
            <div class="d-flex align-items-center gap-2">
                <i id="hf-condition-icon" class="bi <?= $conditionIcon ?> fs-4"></i>
                <strong id="hf-condition-label"><?= $conditionLabel ?></strong>
            </div>
            <div id="hf-condition-reasons" class="mt-2 <?= $reasons ? '' : 'd-none' ?>">
                <?php foreach ($reasons as $reason): ?>
                    <div class="small mb-2">
                        <strong>Reason:</strong> <?= e($reason['reason']) ?><br>
                        <strong>Reading:</strong> <?= e($reason['reading']) ?><br>
                        <strong>Limit:</strong> <?= e($reason['limit']) ?>
                    </div>
                <?php endforeach; ?>
            </div>
            <div id="hf-condition-note" class="small mt-2 <?= $reasons ? 'd-none' : '' ?>">
                <?= $condition === 'normal'
                    ? 'Current readings are within the configured monitoring thresholds.'
                    : 'A water condition will appear after current sensor data is received.' ?>
            </div>
        </div>
    </div>
</section>

<?php
/* Pump support intentionally unavailable: existing start/stop maps to pump_on/pump_off
 * and command_result.php folds pump_state into filtration_status. Never infer pump state
 * from filtration_status or attach pump buttons to these legacy commands.
 * Required before enabling: independent fresh pump telemetry, authorized/CSRF-protected
 * pump commands and acknowledgements, and ESP32 valve-routing commands that keep the
 * pump ON (normal: A open/B closed; filtration: A closed/B open). Preserve existing
 * command confirmation and logging when implementing that protocol separately.
 */
?>
<div class="row g-3 mb-3">
    <div class="col-md-6">
        <section class="card hf-card h-100" aria-labelledby="pump-control-heading">
            <div class="card-header hf-card-header" id="pump-control-heading"><i class="bi bi-droplet-fill me-2"></i>Pump Control</div>
            <div class="card-body">
                <p class="small text-muted">Supplies source water for both normal and filtration use.</p>
                <div id="normalPumpStatusBox" class="hf-filtration-status-off mb-3">
                    Pump Status: <strong id="normalPumpStatusText">UNKNOWN</strong>
                </div>
                <?php if ($canControl): ?>
                    <button
                        type="button"
                            id="normalPumpBtn"
                            class="btn btn-primary w-100">
                            <i class="bi bi-play-circle me-2"></i>START PUMP
                    </button>
                <?php else: ?>
                    <div class="alert alert-secondary small">You have view-only access to pump status.</div>
                <?php endif; ?>
                <p id="normalPumpNote" class="small text-muted mt-3 mb-0">
                Controls the normal water pump.
                </p>
            </div>
        </section>
    </div>
    <div class="col-md-6">
        <section class="card hf-card h-100" id="hf-filtration-panel" aria-labelledby="filtration-control-heading">
            <div class="card-header hf-card-header" id="filtration-control-heading"><i class="bi bi-filter-circle-fill me-2"></i>Filtration Control</div>
            <div class="card-body">

            <p class="small mb-3">
                Device:
                <span id="hf-device-online-indicator" class="fw-semibold <?= $deviceOnline ? 'text-success' : 'text-secondary' ?>">
                    <span class="hf-dot <?= $deviceOnline ? 'hf-dot--green' : 'hf-dot--gray' ?> me-1"></span>
                    <?= $deviceOnline ? 'Online' : 'Offline' ?>
                </span>
            </p>

            <div id="hf-filt-status-badge"
                 class="<?= $isRunning ? 'hf-filtration-status-running' : 'hf-filtration-status-off' ?> mb-3">
                <i class="bi bi-circle-fill me-2"></i>
                Filtration Status:
                <strong id="hf-filt-status-text" aria-live="polite">
                    <?= !$hasConfirmedState ? 'UNKNOWN' : ($isRunning ? 'ON' : 'OFF') ?>
                </strong>
            </div>

            <?php if ($isRunning && $confirmedStart): ?>
                <div id="hf-running-details" class="small text-muted mb-3">
                    Started: <strong><?= e(formatDate($confirmedStart['executed_at'] ?: $confirmedStart['requested_at'], 'M d, Y h:i A')) ?></strong><br>
                    Started by: <strong><?= e($confirmedStart['requested_by_name'] ?: 'System') ?></strong>
                </div>
            <?php endif; ?>

            <div id="hf-pending-notice" class="alert alert-warning small mb-3 <?= $pendingCommand ? '' : 'd-none' ?>">
                <i class="bi bi-hourglass-split me-1"></i>
                <strong id="hf-pending-cmd-text">
                    <?= $pendingCommand ? e($pendingCommand['command'] === 'pump_on' ? 'START' : 'STOP') : '' ?>
                </strong>
                command <span id="hf-pending-status-text"><?= $pendingCommand ? e($pendingCommand['status']) : '' ?></span>.
                Waiting for ESP32 confirmation.
            </div>

            <?php if ($canControl): ?>
                <div class="d-grid gap-2" id="hf-btn-area">
                    <button type="button" id="hf-btn-start"
                            class="btn hf-btn-success <?= $isRunning ? 'd-none' : '' ?>"
                            <?= ($hasConfirmedState && !$pendingCommand) ? '' : 'disabled' ?>>
                        <i class="bi bi-play-circle-fill me-2"></i>START FILTRATION
                    </button>
                    <button type="button" id="hf-btn-stop"
                            class="btn hf-btn-danger <?= $isRunning ? '' : 'd-none' ?>"
                            <?= ($hasConfirmedState && !$pendingCommand) ? '' : 'disabled' ?>>
                        <i class="bi bi-stop-circle-fill me-2"></i>STOP FILTRATION
                    </button>
                </div>
            <?php else: ?>
                <div class="alert alert-secondary small mb-0">You have view-only access to filtration status.</div>
            <?php endif; ?>

            <div id="hf-cmd-spinner" class="text-center mt-3 d-none">
                <div class="spinner-border spinner-border-sm text-primary me-2"></div>
                <span id="hf-cmd-spinner-text" class="small text-muted">Sending command...</span>
            </div>
            <div id="hf-cmd-result" class="mt-2"></div>

            <p class="text-muted small mt-3 mb-0 border-top pt-3">
                <i class="bi bi-info-circle me-1"></i>
                Start/Stop queues a manual command. The displayed filtration state changes only after the ESP32 reports its actual state.
            </p>
            <p class="small text-muted mt-2 mb-0">Existing filtration commands also control the pump. Keeping the pump on when filtration stops is not supported yet.</p>
            </div>
        </section>
    </div>
</div>

<div class="row">
    <div class="col-12">
        <div class="card hf-card">
            <div class="card-header hf-card-header">
                <i class="bi bi-clock-history me-2"></i>Recent Filtration Activity
            </div>
            <div class="card-body p-0">
                <?php if (empty($recentActivity)): ?>
                    <div class="hf-empty-state text-center py-4" style="min-height:auto">
                        <i class="bi bi-inbox fs-2 d-block mb-2"></i>
                        No filtration activity recorded yet.
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table hf-table mb-0">
                            <thead>
                                <tr>
                                    <th>Date &amp; Time</th>
                                    <th>Action</th>
                                    <th>Performed By</th>
                                    <th>Result</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($recentActivity as $activity):
                                $executed = $activity['status'] === 'executed';
                                $isStart = $activity['command'] === 'pump_on';
                                $actionLabel = $executed
                                    ? ($isStart ? 'Started' : 'Stopped')
                                    : ($isStart ? 'Start requested' : 'Stop requested');
                            ?>
                                <tr>
                                    <td class="small text-muted text-nowrap">
                                        <?= e(formatDate($activity['executed_at'] ?: $activity['requested_at'], 'M d, Y h:i A')) ?>
                                    </td>
                                    <td class="fw-semibold"><?= e($actionLabel) ?></td>
                                    <td class="small"><?= e($activity['requested_by_name'] ?: 'System') ?></td>
                                    <td>
                                        <?= filtrationCommandBadge((string)$activity['status']) ?>
                                        <?php if ($activity['result_note'] && !($executed && strcasecmp(trim($activity['result_note']), 'OK') === 0)): ?>
                                            <div class="small text-muted mt-1"><?= e($activity['result_note']) ?></div>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="hf-start-confirm-modal" tabindex="-1" aria-labelledby="hf-start-confirm-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="hf-start-confirm-title">Start Filtration?</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p id="hf-start-confirm-summary" class="mb-2">
                    <?= $reasons
                        ? 'Current monitored readings indicate that filtration is needed.'
                        : ($hasCurrentReadings ? 'Current monitored readings do not indicate an abnormal condition. You may still start filtration manually.' : 'No current sensor data is available. You may still request filtration manually.') ?>
                </p>
                <div id="hf-start-confirm-reasons" class="small text-muted">
                    <?php foreach ($reasons as $reason): ?>
                        <div class="mb-2">
                            <strong><?= e($reason['reason']) ?></strong><br>
                            Reading: <?= e($reason['reading']) ?><br>
                            Limit: <?= e($reason['limit']) ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn hf-btn-success" id="hf-confirm-start">Start Filtration</button>
            </div>
        </div>
    </div>
</div>

</div>
<script src="<?= asset('js/filtration-controls.js') ?>"></script>

<?php include dirname(__DIR__) . '/includes/footer.php'; ?>
