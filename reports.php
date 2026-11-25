<?php
/**
 * HydroFilt – Reports
 * File: pages/reports.php
 *
 * Shows summary statistics from sensor_readings and alerts.
 * Provides CSV export for users with export_reports permission.
 *
 * CSV export is triggered by GET ?export=csv with optional date range.
 * The export does NOT require a separate endpoint — it runs inline,
 * outputs headers, and exits before any HTML is rendered.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

requireLogin();
requireRole(ROLE_ADMIN);
requirePermission('view_reports');

$pdo = getDB();

// ── Date range ────────────────────────────────────────────────────────────
$defaultDays = 7;
try {
    $dd = $pdo->query(
        'SELECT setting_value FROM system_settings
         WHERE setting_key = "report_default_days"'
    )->fetchColumn();
    if ($dd) $defaultDays = (int)$dd;
} catch (PDOException) {}

$dateFrom = get('date_from', date('Y-m-d', strtotime("-{$defaultDays} days")));
$dateTo   = get('date_to',   date('Y-m-d'));

// Validate
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) $dateFrom = date('Y-m-d', strtotime("-{$defaultDays} days"));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo))   $dateTo   = date('Y-m-d');

$dtFrom = $dateFrom . ' 00:00:00';
$dtTo   = $dateTo   . ' 23:59:59';

// Current monitoring thresholds. The current hardware uses one turbidity
// sensor, stored in the turbidity field (legacy ESP32 key mapped by the API).
$t = getMonitoringLimits($pdo);
$t['tds_max'] = null;
try {
    $tdsMax = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'tds_max'")->fetchColumn();
    if (is_numeric($tdsMax) && is_finite((float)$tdsMax) && (float)$tdsMax >= 0) {
        $t['tds_max'] = (float)$tdsMax;
    }
} catch (PDOException) {}

// Match Reading History: any violation is abnormal; normal requires all four
// readings and a configured TDS limit. Unknown readings are counted in neither.
$phMin = (float)$t['ph_min'];
$phMax = (float)$t['ph_max'];
$turbidityMax = (float)$t['turbidity_before_max'];
$tempMin = (float)$t['temp_min'];
$tempMax = (float)$t['temp_max'];
$abnormalSql = "(
    (sr.ph IS NOT NULL AND (sr.ph < {$phMin} OR sr.ph > {$phMax})) OR
    (sr.turbidity IS NOT NULL AND (sr.turbidity < 0 OR sr.turbidity > {$turbidityMax})) OR
    (sr.temperature IS NOT NULL AND (sr.temperature < {$tempMin} OR sr.temperature > {$tempMax}))
)";
if ($t['tds_max'] !== null) {
    $tdsMax = $t['tds_max'];
    $abnormalSql = "({$abnormalSql} OR (sr.tds IS NOT NULL AND (sr.tds < 0 OR sr.tds > {$tdsMax})))";
}
$missingSql = 'sr.ph IS NULL OR sr.turbidity IS NULL OR sr.temperature IS NULL OR sr.tds IS NULL';
$otherwiseStatus = $t['tds_max'] !== null ? 'NORMAL' : 'UNKNOWN';
$readingStatusSql = "CASE WHEN {$abnormalSql} THEN 'ABNORMAL'
    WHEN {$missingSql} THEN 'NO DATA' ELSE '{$otherwiseStatus}' END";


// ── CSV EXPORT ────────────────────────────────────────────────────────────
if (get('export') === 'csv') {
    requirePermission('export_reports');

    try {
        $stmt = $pdo->prepare(
            "SELECT sr.id, sr.recorded_at, sr.ph,
                    sr.turbidity AS turbidity,
                    sr.temperature, sr.tds, sr.filtration_status,
                    sr.wifi_status, sr.gsm_status, sr.source,
                    d.device_name, {$readingStatusSql} AS reading_status
             FROM   sensor_readings sr
             LEFT JOIN devices d ON sr.device_id = d.id
             WHERE  sr.recorded_at BETWEEN :from AND :to
             ORDER  BY sr.recorded_at ASC, sr.id ASC"
        );
        $stmt->execute([':from' => $dtFrom, ':to' => $dtTo]);
        $exportRows = $stmt->fetchAll();
    } catch (PDOException) {
        $exportRows = [];
    }

    logExportReport(
        (int)sessionGet('user_id'),
        (string)sessionGet('username', ''),
        'sensor readings CSV',
        $dateFrom . ' to ' . $dateTo
    );

    $filename = 'hydrofilt_report_' . $dateFrom . '_to_' . $dateTo . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');

    $out = fopen('php://output', 'w');
    // UTF-8 BOM for Excel compatibility
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, [
        'ID', 'Recorded At', 'pH', 'Turbidity (NTU)', 'Temperature (°C)',
        'TDS (ppm)', 'Filtration Status', 'Wi-Fi', 'GSM', 'Source', 'Device', 'Reading Status'
    ]);
    foreach ($exportRows as $row) {
        fputcsv($out, [
            $row['id'],
            $row['recorded_at'],
            $row['ph']               ?? '',
            $row['turbidity']        ?? '',
            $row['temperature']      ?? '',
            $row['tds']              ?? '',
            $row['filtration_status'],
            $row['wifi_status'] ? 'Connected' : 'Disconnected',
            $row['gsm_status']  ? 'Available' : 'Unavailable',
            $row['source'],
            $row['device_name'] ?? '',
            $row['reading_status'],
        ]);
    }
    fclose($out);
    exit;
}

// ── Summary statistics ────────────────────────────────────────────────────
$stats = [
    'total_readings'  => 0,
    'normal_readings' => 0,
    'abnormal_readings' => 0,
    'avg_ph'          => null,
    'avg_turbidity'   => null,
    'avg_temp'        => null,
    'avg_tds'         => null,
];

try {
    $row = $pdo->prepare(
        "SELECT COUNT(*) AS total_readings,
           AVG(ph) AS avg_ph, AVG(turbidity) AS avg_turbidity,
           AVG(temperature) AS avg_temp, AVG(tds) AS avg_tds,
           SUM(reading_status = 'ABNORMAL') AS abnormal_readings,
           SUM(reading_status = 'NORMAL') AS normal_readings
         FROM (
             SELECT sr.ph, sr.turbidity, sr.temperature, sr.tds,
                    {$readingStatusSql} AS reading_status
             FROM sensor_readings sr
             WHERE sr.recorded_at BETWEEN :from AND :to
         ) period_readings"
    );
    $row->execute([':from' => $dtFrom, ':to' => $dtTo]);
    $s = $row->fetch();
    if ($s) {
        $stats['avg_tds'] = $s['avg_tds'] !== null ? (float)$s['avg_tds'] : null;
        $stats['total_readings']  = (int)$s['total_readings'];
        $stats['avg_ph']          = $s['avg_ph']          !== null ? (float)$s['avg_ph']          : null;
        $stats['abnormal_readings'] = (int)$s['abnormal_readings'];
        $stats['normal_readings'] = (int)$s['normal_readings'];
        $stats['avg_turbidity']   = $s['avg_turbidity'] !== null ? (float)$s['avg_turbidity'] : null;
        $stats['avg_temp']        = $s['avg_temp']         !== null ? (float)$s['avg_temp']        : null;
    }
} catch (PDOException) {}

// ── Alert summary ─────────────────────────────────────────────────────────
$alertStats = ['total' => 0, 'critical' => 0, 'warning' => 0];
try {
    $aRows = $pdo->prepare(
        'SELECT severity, COUNT(*) AS n
         FROM alerts
         WHERE created_at BETWEEN :from AND :to
         GROUP BY severity'
    );
    $aRows->execute([':from' => $dtFrom, ':to' => $dtTo]);
    foreach ($aRows->fetchAll() as $ar) {
        $alertStats['total']  += (int)$ar['n'];
        if (isset($alertStats[$ar['severity']])) {
            $alertStats[$ar['severity']] += (int)$ar['n'];
        }
    }
} catch (PDOException) {}

// ── Filtration events ─────────────────────────────────────────────────────
$filtrationCount = 0;
try {
    $fc = $pdo->prepare(
        'SELECT COUNT(*) FROM filtration_logs
         WHERE created_at BETWEEN :from AND :to
           AND action = "started"'
    );
    $fc->execute([':from' => $dtFrom, ':to' => $dtTo]);
    $filtrationCount = (int)$fc->fetchColumn();
} catch (PDOException) {}

function statCard(string $label, ?float $value, string $unit, float $min, float $max, string $fmt = '%.2f'): string {
    if ($value === null) {
        return '<div class="text-muted text-center py-3"><i class="bi bi-dash-circle fs-2 d-block mb-1"></i>No Data</div>';
    }
    $inRange = ($value >= $min && $value <= $max);
    $cls     = $inRange ? 'text-success' : 'text-danger';
    $badge   = $inRange
        ? '<span class="badge bg-success">Within Range</span>'
        : '<span class="badge bg-danger">Out of Range</span>';
    return '<div class="text-center">
        <div class="fw-bold fs-2 ' . $cls . '">' . sprintf($fmt, $value) . ' <small class="fs-6 fw-normal text-muted">' . htmlspecialchars($unit) . '</small></div>
        <div class="mt-1">' . $badge . '</div>
        <div class="text-muted small mt-1">Average over period</div>
    </div>';
}

$pageTitle = 'Reports';
include __DIR__ . '/includes/header.php';
?>

<!-- Date range form + Export -->
<div class="card hf-card mb-4">
    <div class="card-body py-2">
        <form method="GET" action=""
              class="row g-2 align-items-end">
            <div class="col-sm-6 col-md-3 col-lg-2">
                <label class="form-label small fw-semibold mb-1">From</label>
                <input type="date" name="date_from"
                       class="form-control form-control-sm hf-input"
                       value="<?= e($dateFrom) ?>"
                       max="<?= date('Y-m-d') ?>">
            </div>
            <div class="col-sm-6 col-md-3 col-lg-2">
                <label class="form-label small fw-semibold mb-1">To</label>
                <input type="date" name="date_to"
                       class="form-control form-control-sm hf-input"
                       value="<?= e($dateTo) ?>"
                       max="<?= date('Y-m-d') ?>">
            </div>
            <div class="col-sm-auto d-flex gap-2">
                <button type="submit" class="btn btn-sm hf-btn-primary">
                    <i class="bi bi-funnel me-1"></i>Filter
                </button>
                <?php if (hasPermission('export_reports')): ?>
                    <a href="<?= url('pages/reports.php') ?>?export=csv&date_from=<?= urlencode($dateFrom) ?>&date_to=<?= urlencode($dateTo) ?>"
                       class="btn btn-sm btn-outline-success">
                        <i class="bi bi-download me-1"></i>Export CSV
                    </a>
                <?php endif; ?>
            </div>
            <div class="col-sm-auto ms-md-auto">
                <span class="text-muted small">
                    Reporting period:
                    <strong><?= e(formatDate($dateFrom . ' 00:00:00', 'M d, Y')) ?></strong>
                    &ndash;
                    <strong><?= e(formatDate($dateTo . ' 23:59:59', 'M d, Y')) ?></strong>
                </span>
            </div>
        </form>
    </div>
</div>

<!-- ── Summary stats row ────────────────────────────────────────────────── -->
<div class="row g-3 mb-4">

    <div class="col-sm-6 col-lg-4">
        <div class="card hf-card text-center py-3">
            <div class="hf-sensor-icon text-primary"><i class="bi bi-database"></i></div>
            <div class="fw-bold fs-3 text-primary"><?= number_format($stats['total_readings']) ?></div>
            <div class="small text-muted">Total Readings</div>
        </div>
    </div>
    <div class="col-sm-6 col-lg-4">
        <div class="card hf-card text-center py-3">
            <div class="hf-sensor-icon text-warning"><i class="bi bi-bell"></i></div>
            <div class="fw-bold fs-3 text-warning"><?= number_format($alertStats['total']) ?></div>
            <div class="small text-muted">Total Alerts</div>
        </div>
    </div>
    <div class="col-sm-6 col-lg-4">
        <div class="card hf-card text-center py-3">
            <div class="hf-sensor-icon text-success"><i class="bi bi-filter-circle"></i></div>
            <div class="fw-bold fs-3 text-success"><?= number_format($filtrationCount) ?></div>
            <div class="small text-muted">Filtration Sessions</div>
        </div>
    </div>
</div>

<!-- ── Average sensor values ─────────────────────────────────────────────── -->
<div class="card hf-card mb-4">
    <div class="card-header hf-card-header">
        <i class="bi bi-clipboard-data me-2"></i>Reading Summary
    </div>
    <div class="card-body py-3">
        <div class="row g-3 text-center">
            <div class="col-6">
                <div class="fw-bold fs-4 text-success"><?= number_format($stats['normal_readings']) ?></div>
                <div class="small text-muted">Within Monitored Limits</div>
            </div>
            <div class="col-6">
                <div class="fw-bold fs-4 text-danger"><?= number_format($stats['abnormal_readings']) ?></div>
                <div class="small text-muted">Abnormal Readings</div>
            </div>
        </div>
    </div>
</div>

<h6 class="fw-bold text-muted text-uppercase small mb-3">
    <i class="bi bi-graph-up me-1"></i>Average Sensor Values
</h6>
<div class="row g-3 mb-4">

    <div class="col-md-3">
        <div class="card hf-card">
            <div class="card-header hf-card-header">
                <i class="bi bi-droplet-half me-1"></i>Average pH
            </div>
            <div class="card-body">
                <?= statCard('pH', $stats['avg_ph'], 'pH', $t['ph_min'], $t['ph_max'], '%.2f') ?>
            </div>
        </div>
    </div>

    <div class="col-md-3">
        <div class="card hf-card">
            <div class="card-header hf-card-header">
                <i class="bi bi-eye me-1"></i>Average Turbidity
            </div>
            <div class="card-body">
                <?= statCard('Turbidity', $stats['avg_turbidity'], 'NTU', 0, $t['turbidity_before_max'], '%.1f') ?>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card hf-card">
            <div class="card-header hf-card-header">
                <i class="bi bi-thermometer-half me-1"></i>Average Temperature
            </div>
            <div class="card-body">
                <?= statCard('Temperature', $stats['avg_temp'], '°C', $t['temp_min'], $t['temp_max'], '%.1f') ?>
            </div>
        </div>
    </div>

    <div class="col-md-3">
        <div class="card hf-card">
            <div class="card-header hf-card-header">Average TDS</div>
            <div class="card-body text-center">
                <?php if ($t['tds_max'] !== null): ?>
                    <?= statCard('TDS', $stats['avg_tds'], 'ppm', 0, $t['tds_max']) ?>
                <?php else: ?>
                <div class="fw-bold fs-2"><?= $stats['avg_tds'] !== null ? number_format($stats['avg_tds'], 2) . ' <small class="fs-6 text-muted">ppm</small>' : 'No Data' ?></div>
                <div class="text-muted small">Average of available readings. No approved monitoring threshold.</div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- ── Alert breakdown ────────────────────────────────────────────────────── -->
<div class="row g-3 mb-3">
    <div class="col-md-6">
        <div class="card hf-card">
            <div class="card-header hf-card-header">
                <i class="bi bi-bell me-2"></i>Alert Breakdown
            </div>
            <div class="card-body p-0">
                <table class="table hf-table mb-0">
                    <thead>
                        <tr><th>Severity</th><th class="text-end">Count</th></tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td><span class="badge bg-danger">Critical</span></td>
                            <td class="text-end fw-semibold"><?= $alertStats['critical'] ?></td>
                        </tr>
                        <tr>
                            <td><span class="badge bg-warning text-dark">Warning</span></td>
                            <td class="text-end fw-semibold"><?= $alertStats['warning'] ?></td>
                        </tr>
                        <tr class="table-light">
                            <td><strong>Total</strong></td>
                            <td class="text-end fw-bold"><?= $alertStats['total'] ?></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="col-md-6">
        <div class="card hf-card h-100">
            <div class="card-header hf-card-header">
                <i class="bi bi-info-circle me-2"></i>Report Notes
            </div>
            <div class="card-body small text-muted">
                Statistics are calculated from saved records within the selected reporting period.
                Filtration sessions count start records in filtration logs by creation date. Readings with missing data
                or unconfigured limits are not counted as within monitored limits.
                Average sensor values are based on available readings. This report reflects
                HydroFilt monitored parameters and configured monitoring thresholds only and
                does not certify water as safe or potable for consumption.
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
