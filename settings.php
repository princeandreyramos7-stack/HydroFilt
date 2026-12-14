<?php
/**
 * Administrator settings for the shared monitoring thresholds.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

requireLogin();
requireRole(ROLE_ADMIN);
requirePermission('manage_settings');
$pdo = getDB();
$values = getMonitoringLimits($pdo);
$storedTds = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'tds_max'")->fetchColumn();
$values['tds_max'] = is_numeric($storedTds) && is_finite((float)$storedTds) && (float)$storedTds >= 0
    ? (float)$storedTds : 600;
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    try {
        $next = validateMonitoringLimits($_POST);
        $tdsMax = $_POST['tds_max'] ?? null;
        if (!is_scalar($tdsMax) || !is_numeric($tdsMax) || !is_finite((float)$tdsMax) || (float)$tdsMax < 0) {
            throw new InvalidArgumentException('Enter a valid, non-negative Maximum TDS in ppm.');
        }
        $next['tds_max'] = round((float)$tdsMax, 2);
        // Use the existing settings upsert, saving all six thresholds atomically.
        $pdo->beginTransaction();
        try {
            $statement = $pdo->prepare('INSERT INTO system_settings (setting_key, setting_value, description, updated_by, updated_at)
                VALUES (?, ?, "Monitoring threshold", ?, NOW())
                ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by), updated_at = NOW()');
            foreach ($next as $key => $value) $statement->execute([$key, (string)$value, (int)sessionGet('user_id')]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        logActivity((int)sessionGet('user_id'), 'UPDATE_THRESHOLDS',
            'Monitoring thresholds changed from ' . json_encode($values) . ' to ' . json_encode($next));
        setFlash('success', 'Thresholds saved. Alerts will use them on the next live reading.');
        redirect('admin/settings.php');
    } catch (InvalidArgumentException $e) {
        $error = $e->getMessage();
        foreach ($values as $key => $value) $values[$key] = is_scalar($_POST[$key] ?? null) ? (string)$_POST[$key] : '';
    } catch (PDOException $e) {
        error_log('[HydroFilt] Save thresholds: ' . $e->getMessage());
        $error = 'Could not save thresholds. Please try again.';
    }
}
$pageTitle = 'Water Monitoring Settings';
include __DIR__ . '/includes/header.php';
?>
<div class="card hf-card">
    <div class="card-body">
        <?php if ($error): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endif; ?>
        <form id="sensorThresholdForm" method="post" action="<?= url('admin/settings.php') ?>">
            <?= csrfField() ?>
            <div class="row g-3">
                <?php foreach ([
                    'ph_min' => ['Minimum pH', 0, 14], 'ph_max' => ['Maximum pH', 0, 14],
                    'turbidity_before_max' => ['Maximum Turbidity (NTU)', 0, 10000],
                    'tds_max' => ['Maximum TDS (ppm)', 0, null],
                    'temp_min' => ['Minimum Temperature (°C)', -10, 100],
                    'temp_max' => ['Maximum Temperature (°C)', -10, 100],
                ] as $key => [$label, $min, $max]): ?>
                    <div class="col-md-6">
                        <label class="form-label" for="<?= e($key) ?>"><?= e($label) ?></label>
                        <input class="form-control hf-input" type="number" step="0.01" required
                               id="<?= e($key) ?>" name="<?= e($key) ?>" min="<?= $min ?>" <?php if ($max !== null): ?>max="<?= $max ?>"<?php endif; ?> value="<?= e((string)$values[$key]) ?>">
                    </div>
                <?php endforeach; ?>
            </div>
            <button type="submit" class="btn hf-btn-primary mt-3">Save Settings</button>
        </form>
    </div>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>
