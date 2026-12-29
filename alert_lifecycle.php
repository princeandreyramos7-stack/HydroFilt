<?php
declare(strict_types=1);

const HYDROFILT_SENSOR_ALERT_TYPES = ['ph_low', 'ph_high', 'high_turbidity_before', 'temp_low', 'temp_high', 'tds_high'];

/** One representative per unacknowledged condition; retain separate operational events.
 * Prefer the highest recorded severity, then the oldest matching record for stable pagination.
 */
function activeAlertRepresentativeIdsSql(): string
{
    return 'SELECT COALESCE(MIN(CASE WHEN severity = "critical" THEN id END),
                           MIN(CASE WHEN severity = "warning" THEN id END), MIN(id)) AS id
        FROM alerts WHERE status = "active"
        GROUP BY device_id, alert_type,
            CASE WHEN alert_type IN ("ph_low", "ph_high", "high_turbidity_before", "temp_low", "temp_high", "tds_high")
                 THEN 0 ELSE id END';
}

function countActiveAlertConditions(PDO $pdo): int
{
    return (int)$pdo->query('SELECT COUNT(*) FROM (' . activeAlertRepresentativeIdsSql() . ') active_conditions')->fetchColumn();
}

/** One unresolved episode per device/type. Acknowledgement suppresses repeats until recovery. */
function applyThresholdAlertState(PDO $pdo, int $deviceId, ?int $readingId, array $checks, array $evaluatedTypes, bool $currentSnapshot = false): void
{
    $ownsTransaction = !$pdo->inTransaction();
    if ($currentSnapshot && $ownsTransaction) throw new LogicException('Current snapshot requires the ingestion transaction');
    if ($ownsTransaction) $pdo->beginTransaction();
    try {
        // Serialize competing submissions and acknowledgements without adding a schema constraint.
        $lock = $pdo->prepare('SELECT id FROM devices WHERE id = ? FOR UPDATE');
        $lock->execute([$deviceId]);
        if (!$lock->fetchColumn()) throw new RuntimeException('Alert device not found');

        // SD replay and out-of-order uploads must not change the current alert state.
        if (!$currentSnapshot) {
            $latest = $pdo->prepare('SELECT id FROM sensor_readings
                WHERE device_id = ? AND source = "live"
                ORDER BY recorded_at DESC, id DESC LIMIT 1');
            $latest->execute([$deviceId]);
            if ((int)$latest->fetchColumn() !== $readingId) {
                if ($ownsTransaction) $pdo->commit();
                return;
            }
        }

        $abnormal = array_column($checks, null, 'type');
        $resolve = $pdo->prepare('UPDATE alerts SET status = "resolved"
            WHERE device_id = ? AND alert_type = ? AND status IN ("active", "acknowledged")');
        $existing = $pdo->prepare('SELECT status, created_at FROM alerts
            WHERE device_id = ? AND alert_type = ? AND status IN ("active", "acknowledged")
            ORDER BY created_at DESC
            LIMIT 1 FOR UPDATE');
        $insert = $pdo->prepare('INSERT INTO alerts
            (device_id, sensor_reading_id, alert_type, severity, message, sensor_value, threshold_value, status, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, "active", NOW())');

        foreach ($evaluatedTypes as $type) {
            if (!isset($abnormal[$type])) {
                $resolve->execute([$deviceId, $type]);
                continue;
            }
            $existing->execute([$deviceId, $type]);
            $existingAlert = $existing->fetch(PDO::FETCH_ASSOC);
                if ($existingAlert && !empty($existingAlert['created_at'])) {
                    $lastAlertTime = strtotime($existingAlert['created_at']);

                if ($lastAlertTime !== false && (time() - $lastAlertTime) < 300) {
                    continue;
                }
            }
            $c = $abnormal[$type];
            $insert->execute([$deviceId, $readingId, $type, $c['severity'], $c['message'], $c['sensor'], $c['threshold']]);
        }
        if ($ownsTransaction) $pdo->commit();
    } catch (Throwable $e) {
        if ($ownsTransaction && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/** Acknowledge a sensor condition including its legacy duplicate rows; other events stay individual. */
function acknowledgeAlertCondition(PDO $pdo, int $alertId, int $userId): int
{
    $pdo->beginTransaction();
    try {
        $find = $pdo->prepare('SELECT device_id FROM alerts WHERE id = ?');
        $find->execute([$alertId]);
        $device = $find->fetch();
        if (!$device) { $pdo->commit(); return 0; }
        if ($device['device_id'] !== null) {
            $lock = $pdo->prepare('SELECT id FROM devices WHERE id = ? FOR UPDATE');
            $lock->execute([$device['device_id']]);
            $lock->fetchColumn();
        }
        $find = $pdo->prepare('SELECT device_id, alert_type, status FROM alerts WHERE id = ? FOR UPDATE');
        $find->execute([$alertId]);
        $alert = $find->fetch();
        if (!$alert || $alert['status'] !== 'active') { $pdo->commit(); return 0; }
        $condition = $alert['device_id'] !== null && in_array($alert['alert_type'], HYDROFILT_SENSOR_ALERT_TYPES, true);
        $where = $condition ? 'device_id = ? AND alert_type = ?' : 'id = ?';
        $args = $condition ? [$alert['device_id'], $alert['alert_type']] : [$alertId];
        $stmt = $pdo->prepare('UPDATE alerts SET status = "acknowledged", acknowledged_by = ?, acknowledged_at = NOW()
            WHERE status = "active" AND ' . $where);
        $stmt->execute(array_merge([$userId], $args));
        $changed = $stmt->rowCount();
        $pdo->commit();
        return $changed;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}
