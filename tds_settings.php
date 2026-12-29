<?php
declare(strict_types=1);

/** Hardware documentation only: never used as a water-quality alert threshold. */
function validateTdsConfiguration(array $input): array
{
    $range = [];
    foreach (['tds_sensor_min', 'tds_sensor_max'] as $key) {
        $raw = $input[$key] ?? '';
        if (!is_scalar($raw) && $raw !== null) throw new InvalidArgumentException('Enter a numeric TDS range in ppm.');
        if ($raw === null || trim((string)$raw) === '') { $range[$key] = null; continue; }
        if (!is_numeric($raw) || !is_finite((float)$raw) || (float)$raw < 0) {
            throw new InvalidArgumentException('TDS measurement limits must be finite, non-negative numbers in ppm.');
        }
        $range[$key] = (float)$raw;
    }
    if (($range['tds_sensor_min'] === null) !== ($range['tds_sensor_max'] === null)
        || ($range['tds_sensor_min'] !== null && $range['tds_sensor_min'] >= $range['tds_sensor_max'])) {
        throw new InvalidArgumentException('Enter both TDS measurement limits with minimum below maximum, or leave both blank.');
    }
    return $range;
}

function getTdsConfiguration(PDO $pdo): array
{
    $input = [];
    $rows = $pdo->query('SELECT setting_key, setting_value FROM system_settings
        WHERE setting_key IN ("tds_sensor_min", "tds_sensor_max")')->fetchAll();
    foreach ($rows as $row) $input[$row['setting_key']] = $row['setting_value'];
    return validateTdsConfiguration($input);
}

function saveTdsConfiguration(PDO $pdo, array $input, int $userId): void
{
    $range = validateTdsConfiguration($input);
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('INSERT INTO system_settings (setting_key, setting_value, description, updated_by, updated_at)
            VALUES (?, ?, "TDS manufacturer measurement range (ppm); informational, not an alert threshold", ?, NOW())
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by), updated_at = NOW()');
        foreach ($range as $key => $value) $stmt->execute([$key, $value === null ? '' : (string)$value, $userId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}
