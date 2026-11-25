<?php
/**
 * HydroFilt Reading History
 * Paginated display of previously recorded sensor readings.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

requireLogin();
requirePermission('view_history');

$pdo = getDB();

$thresholds = getMonitoringLimits($pdo);
$thresholds['tds_max'] = null;
try {
    $tdsMax = $pdo->query(
        "SELECT setting_value FROM system_settings WHERE setting_key = 'tds_max'"
    )->fetchColumn();
    if (is_numeric($tdsMax) && is_finite((float)$tdsMax) && (float)$tdsMax >= 0) {
        $thresholds['tds_max'] = (float)$tdsMax;
    }
} catch (PDOException) {
}

$dateFrom = get('date_from');
$dateTo = get('date_to');
$readingStatus = strtolower(get('reading_status', 'all'));
$perPage = 20;

$dateFromSql = '';
$dateToSql = '';
if ($dateFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
    $dateFromSql = $dateFrom . ' 00:00:00';
}
if ($dateTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
    $dateToSql = $dateTo . ' 23:59:59';
}
if ($dateFrom === '' && $dateTo === '') {
    // With no selected dates (including Reset), show today's local readings only.
    $today = date('Y-m-d');
    $dateFromSql = $today . ' 00:00:00';
    $dateToSql = $today . ' 23:59:59';
}
if (!in_array($readingStatus, ['all', 'normal', 'abnormal'], true)) {
    $readingStatus = 'all';
}

$where = ['1=1'];
$params = [];

if ($dateFromSql !== '') {
    $where[] = 'sr.recorded_at >= :date_from';
    $params[':date_from'] = $dateFromSql;
}
if ($dateToSql !== '') {
    $where[] = 'sr.recorded_at <= :date_to';
    $params[':date_to'] = $dateToSql;
}

$phMin = (float)$thresholds['ph_min'];
$phMax = (float)$thresholds['ph_max'];
$turbidityMax = (float)$thresholds['turbidity_before_max'];
$tempMin = (float)$thresholds['temp_min'];
$tempMax = (float)$thresholds['temp_max'];
$abnormalSql = "(
    (sr.ph IS NOT NULL AND (sr.ph < {$phMin} OR sr.ph > {$phMax})) OR
    (sr.turbidity IS NOT NULL AND (sr.turbidity < 0 OR sr.turbidity > {$turbidityMax})) OR
    (sr.temperature IS NOT NULL AND (sr.temperature < {$tempMin} OR sr.temperature > {$tempMax}))
)";
if ($thresholds['tds_max'] !== null) {
    $tdsMax = $thresholds['tds_max'];
    $abnormalSql = "({$abnormalSql} OR (sr.tds IS NOT NULL AND (sr.tds < 0 OR sr.tds > {$tdsMax})))";
}

if ($readingStatus === 'normal') {
    $where[] = "NOT {$abnormalSql}";
    $where[] = 'sr.ph IS NOT NULL AND sr.turbidity IS NOT NULL AND sr.temperature IS NOT NULL AND sr.tds IS NOT NULL';
    if ($thresholds['tds_max'] === null) {
        $where[] = '1=0'; // A complete NORMAL assessment requires a configured TDS limit.
    }
} elseif ($readingStatus === 'abnormal') {
    $where[] = $abnormalSql;
}

$whereSql = implode(' AND ', $where);

$totalRows = 0;
try {
    $countStatement = $pdo->prepare("SELECT COUNT(*) FROM sensor_readings sr WHERE {$whereSql}");
    $countStatement->execute($params);
    $totalRows = (int)$countStatement->fetchColumn();
} catch (PDOException) {
}

$pagination = paginate($totalRows, null, $perPage);
$offset = $pagination['offset'];

$rows = [];
try {
    $statement = $pdo->prepare(
        "SELECT sr.ph, sr.turbidity AS turbidity_before, sr.temperature, sr.tds, sr.recorded_at
         FROM sensor_readings sr
         WHERE {$whereSql}
         ORDER BY sr.recorded_at DESC
         LIMIT :limit OFFSET :offset"
    );
    foreach ($params as $key => $value) {
        $statement->bindValue($key, $value);
    }
    $statement->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $statement->bindValue(':offset', $offset, PDO::PARAM_INT);
    $statement->execute();
    $rows = $statement->fetchAll();
} catch (PDOException) {
}

function historySensorValue($value): ?float
{
    return is_numeric($value) && is_finite((float)$value) ? (float)$value : null;
}

function historyCellClass(?float $value, float $min, ?float $max): string
{
    if ($value === null) {
        return 'text-muted';
    }

    return $max === null || ($value >= $min && $value <= $max) ? '' : 'text-danger fw-semibold';
}

function historyRowIsAbnormal(?float $ph, ?float $turbidity, ?float $temperature, ?float $tds, array $thresholds): bool
{
    return ($ph !== null && ($ph < $thresholds['ph_min'] || $ph > $thresholds['ph_max']))
        || ($turbidity !== null && ($turbidity < 0 || $turbidity > $thresholds['turbidity_before_max']))
        || ($temperature !== null && ($temperature < $thresholds['temp_min'] || $temperature > $thresholds['temp_max']))
        || ($tds !== null && $thresholds['tds_max'] !== null && ($tds < 0 || $tds > $thresholds['tds_max']));
}

function historyPageUrl(int $page, string $dateFrom, string $dateTo, string $status): string
{
    $query = ['page' => $page];
    if ($dateFrom !== '') {
        $query['date_from'] = $dateFrom;
    }
    if ($dateTo !== '') {
        $query['date_to'] = $dateTo;
    }
    if ($status !== 'all') {
        $query['reading_status'] = $status;
    }

    return url('pages/history.php') . '?' . http_build_query($query);
}

$hasFilters = $dateFrom !== '' || $dateTo !== '' || $readingStatus !== 'all';
$pageTitle = 'Reading History';
include __DIR__ . '/includes/header.php';
?>


<div class="card hf-card mb-3">
    <div class="card-body py-2">
        <form method="GET" action="<?= url('pages/history.php') ?>" class="row g-2 align-items-end">
            <div class="col-6 col-md-3">
                <label for="history-date-from" class="form-label small fw-semibold mb-1">From</label>
                <input id="history-date-from" type="date" name="date_from"
                       class="form-control form-control-sm hf-input"
                       value="<?= e($dateFrom) ?>" max="<?= date('Y-m-d') ?>">
            </div>

            <div class="col-6 col-md-3">
                <label for="history-date-to" class="form-label small fw-semibold mb-1">To</label>
                <input id="history-date-to" type="date" name="date_to"
                       class="form-control form-control-sm hf-input"
                       value="<?= e($dateTo) ?>" max="<?= date('Y-m-d') ?>">
            </div>

            <div class="col-12 col-sm-6 col-md-3">
                <label for="history-reading-status" class="form-label small fw-semibold mb-1">Reading Status</label>
                <select id="history-reading-status" name="reading_status" class="form-select form-select-sm hf-input">
                    <option value="all" <?= $readingStatus === 'all' ? 'selected' : '' ?>>All</option>
                    <option value="normal" <?= $readingStatus === 'normal' ? 'selected' : '' ?>>Normal</option>
                    <option value="abnormal" <?= $readingStatus === 'abnormal' ? 'selected' : '' ?>>Abnormal</option>
                </select>
            </div>

            <div class="col-auto d-flex gap-2">
                <button type="submit" class="btn btn-sm hf-btn-primary">
                    <i class="bi bi-funnel me-1"></i>Filter
                </button>
                <a href="<?= url('pages/history.php') ?>" class="btn btn-sm btn-outline-secondary">
                    <i class="bi bi-arrow-counterclockwise me-1"></i>Reset
                </a>
            </div>
        </form>
    </div>
</div>

<div class="card hf-card">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table hf-table mb-0">
                <thead>
                    <tr>
                        <th class="text-nowrap">Date</th>
                        <th class="text-nowrap">Time</th>
                        <th class="text-center">pH</th>
                        <th class="text-center">Turbidity <small class="text-muted fw-normal">(NTU)</small></th>
                        <th class="text-center">Temperature <small class="text-muted fw-normal">(°C)</small></th>
                        <th class="text-center">TDS <small class="text-muted fw-normal">(ppm)</small></th>
                        <th class="text-center text-nowrap">Reading Status</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($rows)): ?>
                    <tr>
                        <td colspan="7" class="hf-empty-state text-center">
                            <i class="bi bi-inbox fs-2 d-block mb-2 text-muted"></i>
                            <?php if ($hasFilters): ?>
                                <span class="text-muted">No sensor readings match the selected filters.</span>
                            <?php else: ?>
                                <span class="text-muted">
                                    No sensor readings recorded yet.<br>
                                    <span class="small">Readings will appear here once the HydroFilt device sends data.</span>
                                </span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($rows as $row):
                        $ph = historySensorValue($row['ph'] ?? null);
                        $turbidity = historySensorValue($row['turbidity_before'] ?? null);
                        $temperature = historySensorValue($row['temperature'] ?? null);
                        $tds = historySensorValue($row['tds'] ?? null);
                        $hasMissingData = in_array(null, [$ph, $turbidity, $temperature, $tds], true);
                        $isAbnormal = historyRowIsAbnormal($ph, $turbidity, $temperature, $tds, $thresholds);
                        $recordedTimestamp = strtotime($row['recorded_at']);
                        $recordedDate = $recordedTimestamp ? date('M d, Y', $recordedTimestamp) : '—';
                        $recordedTime = $recordedTimestamp ? date('h:i:s A', $recordedTimestamp) : '—';
                    ?>
                    <tr>
                        <td class="small text-nowrap"><?= e($recordedDate) ?></td>
                        <td class="small text-nowrap text-muted"><?= e($recordedTime) ?></td>
                        <td class="text-center <?= historyCellClass($ph, $thresholds['ph_min'], $thresholds['ph_max']) ?>">
                            <?= $ph !== null ? number_format($ph, 2) : '<span class="text-muted">—</span>' ?>
                        </td>
                        <td class="text-center <?= historyCellClass($turbidity, 0, $thresholds['turbidity_before_max']) ?>">
                            <?= $turbidity !== null ? number_format($turbidity, 1) : '<span class="text-muted">—</span>' ?>
                        </td>
                        <td class="text-center <?= historyCellClass($temperature, $thresholds['temp_min'], $thresholds['temp_max']) ?>">
                            <?= $temperature !== null ? number_format($temperature, 1) : '<span class="text-muted">—</span>' ?>
                        </td>
                        <td class="text-center <?= historyCellClass($tds, 0, $thresholds['tds_max']) ?>">
                            <?= $tds !== null ? number_format($tds, 2) : '<span class="text-muted">&mdash;</span>' ?>
                        </td>
                        <td class="text-center">
                            <?php if ($isAbnormal): ?>
                                <span class="badge bg-danger"><i class="bi bi-exclamation-triangle me-1"></i>ABNORMAL</span>
                            <?php elseif ($hasMissingData): ?>
                                <span class="badge bg-secondary"><i class="bi bi-dash-circle me-1"></i>NO DATA</span>
                            <?php elseif ($thresholds['tds_max'] === null): ?>
                                <span class="badge bg-secondary"><i class="bi bi-dash-circle me-1"></i>UNKNOWN</span>
                            <?php else: ?>
                                <span class="badge bg-success"><i class="bi bi-check-circle me-1"></i>NORMAL</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>

        <?php if (!empty($rows)): ?>
            <div class="px-3 py-2 border-top d-flex flex-wrap justify-content-between align-items-center text-muted small gap-2">
                <span>
                    Showing <strong><?= number_format($offset + 1) ?>–<?= number_format(min($offset + $perPage, $totalRows)) ?></strong>
                    of <strong><?= number_format($totalRows) ?></strong> readings
                </span>
                <span>Page <strong><?= $pagination['page'] ?></strong> of <strong><?= $pagination['total_pages'] ?></strong></span>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php if ($pagination['total_pages'] > 1): ?>
    <nav class="mt-3" aria-label="Reading history pagination">
        <ul class="pagination pagination-sm justify-content-center gap-1">
            <li class="page-item <?= $pagination['page'] <= 1 ? 'disabled' : '' ?>">
                <a class="page-link" href="<?= historyPageUrl($pagination['page'] - 1, $dateFrom, $dateTo, $readingStatus) ?>">
                    <i class="bi bi-chevron-left me-1"></i>Previous
                </a>
            </li>
            <li class="page-item disabled">
                <span class="page-link"><?= $pagination['page'] ?> / <?= $pagination['total_pages'] ?></span>
            </li>
            <li class="page-item <?= $pagination['page'] >= $pagination['total_pages'] ? 'disabled' : '' ?>">
                <a class="page-link" href="<?= historyPageUrl($pagination['page'] + 1, $dateFrom, $dateTo, $readingStatus) ?>">
                    Next<i class="bi bi-chevron-right ms-1"></i>
                </a>
            </li>
        </ul>
    </nav>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
