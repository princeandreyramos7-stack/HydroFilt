<?php
declare(strict_types=1);

function validateMonitoringLimits(array $input): array
{
    $bounds = ['ph_min' => [0, 14], 'ph_max' => [0, 14],
        'turbidity_before_max' => [0, 10000], 'temp_min' => [-10, 100], 'temp_max' => [-10, 100]];
    $values = [];
    foreach ($bounds as $key => [$min, $max]) {
        $value = $input[$key] ?? null;
        if (!is_scalar($value) || !is_numeric($value) || !is_finite((float)$value)
            || (float)$value < $min || (float)$value > $max) {
            throw new InvalidArgumentException('Enter valid numbers within the input ranges shown.');
        }
        $values[$key] = round((float)$value, 2);
    }
    if ($values['ph_min'] >= $values['ph_max'] || $values['temp_min'] >= $values['temp_max']) {
        throw new InvalidArgumentException('Minimum pH and temperature must be lower than their maximum values.');
    }
    return $values;
}

function getMonitoringLimits(PDO $pdo): array
{
    $values = MONITORING_LIMITS;
    $stmt = $pdo->query('SELECT setting_key, setting_value FROM system_settings
        WHERE setting_key IN ("ph_min", "ph_max", "turbidity_before_max", "temp_min", "temp_max")');
    foreach ($stmt->fetchAll() as $row) $values[$row['setting_key']] = $row['setting_value'];
    try {
        return validateMonitoringLimits($values);
    } catch (InvalidArgumentException $e) {
        error_log('[HydroFilt] Invalid stored monitoring thresholds; using configured defaults.');
        return MONITORING_LIMITS;
    }
}

function saveMonitoringLimits(PDO $pdo, array $input, int $userId): void
{
    $values = validateMonitoringLimits($input);
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('INSERT INTO system_settings (setting_key, setting_value, description, updated_by, updated_at)
            VALUES (?, ?, "Monitoring threshold", ?, NOW())
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by), updated_at = NOW()');
        foreach ($values as $key => $value) $stmt->execute([$key, (string)$value, $userId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}
