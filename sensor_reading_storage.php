<?php
declare(strict_types=1);

require_once __DIR__ . '/sensor_alerts.php';

/** Live snapshots are bounded, replaceable state; sensor_readings contains history only. */
function sensorState(PDO $pdo, string $key): ?array
{
    $stmt = $pdo->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ?');
    $stmt->execute([$key]);
    $value = $stmt->fetchColumn();
    return $value === false ? null : json_decode($value, true, 512, JSON_THROW_ON_ERROR);
}

function saveSensorState(PDO $pdo, string $key, array $state): void
{
    $json = json_encode($state, JSON_THROW_ON_ERROR);
    if (strlen($json) > 500) throw new RuntimeException('Sensor state exceeds settings capacity');
    // UPDATE avoids consuming the existing SMALLINT auto-increment on every poll.
    $stmt = $pdo->prepare('UPDATE system_settings SET setting_value = ? WHERE setting_key = ?');
    $stmt->execute([$json, $key]);
    if ($stmt->rowCount() === 0 && sensorState($pdo, $key) === null) {
        $stmt = $pdo->prepare('INSERT INTO system_settings (setting_key, setting_value, description)
            VALUES (?, ?, "Replaceable sensor ingestion state")');
        $stmt->execute([$key, $json]);
    }
}

function sensorReadingLimits(PDO $pdo): array
{
    $limits = getMonitoringLimits($pdo);
    $stmt = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'tds_max'");
    $raw = $stmt->fetchColumn();
    $limits['tds_max'] = is_numeric($raw) && is_finite((float)$raw) && (float)$raw >= 0 ? (float)$raw : null;
    return $limits;
}

function sensorReadingStatus(array $reading, array $limits): string
{
    $bounds = ['ph' => [$limits['ph_min'], $limits['ph_max']],
        'turbidity' => [0, $limits['turbidity_before_max']],
        'temperature' => [$limits['temp_min'], $limits['temp_max']],
        'tds' => [0, $limits['tds_max']]];
    $unknown = false;
    foreach ($bounds as $key => [$min, $max]) {
        $value = $reading[$key] ?? null;
        if ($value === null || $max === null) { $unknown = true; continue; }
        if ($value < $min || $value > $max) return 'ABNORMAL';
    }
    return $unknown ? 'UNKNOWN' : 'NORMAL';
}

/** Shared by all current-reading consumers so pump/device displays do not lag history. */
function latestSensorReading(PDO $pdo): ?array
{
    $rows = $pdo->query('SELECT s.setting_value, d.id AS device_id, d.device_name,
            d.last_seen_at, d.status AS device_db_status
        FROM devices d JOIN system_settings s
            ON s.setting_key = CONCAT("sensor_live_", d.id)')->fetchAll();
    $latest = null;
    foreach ($rows as $device) {
        $reading = json_decode($device['setting_value'], true, 512, JSON_THROW_ON_ERROR);
        unset($device['setting_value']);
        $reading = array_merge($reading, $device);
        if ($latest === null || $reading['recorded_at'] > $latest['recorded_at']) $latest = $reading;
    }
    // Existing installations still have a useful reading before their first new submission.
    if ($latest === null) {
        $latest = $pdo->query('SELECT sr.*, d.device_name, d.last_seen_at, d.status AS device_db_status
            FROM sensor_readings sr JOIN devices d ON d.id = sr.device_id
            ORDER BY sr.recorded_at DESC, sr.id DESC LIMIT 1')->fetch() ?: null;
    }
    if ($latest !== null) {
        $latest['turbidity_before'] = $latest['turbidity'];
        $latest['turbidity_after'] = null;
    }
    return $latest;
}

/** Serialize sampling, replay deduplication, snapshot replacement and alert episodes per device. */
function storeSensorReading(PDO $pdo, int $deviceId, array $reading): array
{
    $pdo->beginTransaction();
    try {
        $lock = $pdo->prepare('SELECT id FROM devices WHERE id = ? FOR UPDATE');
        $lock->execute([$deviceId]);
        if (!$lock->fetchColumn()) throw new RuntimeException('Sensor device not found');
        $limits = sensorReadingLimits($pdo);
        $status = sensorReadingStatus($reading, $limits);
        $live = sensorState($pdo, 'sensor_live_' . $deviceId);
        if ($live === null) {
            $previousLive = $pdo->prepare('SELECT recorded_at FROM sensor_readings
                WHERE device_id = ? AND source = "live" ORDER BY recorded_at DESC LIMIT 1');
            $previousLive->execute([$deviceId]);
            $live = $previousLive->fetch() ?: null;
        }
        $isCurrent = $reading['source'] === 'live'
            && ($live === null || $reading['recorded_at'] > $live['recorded_at']);
        $stateKey = 'sensor_history_' . $reading['source'] . '_' . $deviceId;
        $state = sensorState($pdo, $stateKey);

        // device + original measurement time is shared by live uploads and SD retries.
        $duplicate = $pdo->prepare('SELECT id FROM sensor_readings WHERE device_id = ? AND recorded_at = ? LIMIT 1');
        $duplicate->execute([$deviceId, $reading['recorded_at']]);
        $existingId = $duplicate->fetchColumn();
        $replayed = $state !== null && $reading['recorded_at'] <= $state['recorded_at'];
        $previousStatus = $state['status'] ?? null;
        if ($state === null || $replayed) {
            $previous = $pdo->prepare('SELECT * FROM sensor_readings WHERE device_id = ? AND recorded_at < ?
                ORDER BY recorded_at DESC, id DESC');
            $previous->execute([$deviceId, $reading['recorded_at']]);
            $previousStatus = null;
            while ($previousRow = $previous->fetch()) {
                $candidateStatus = sensorReadingStatus($previousRow, $limits);
                if ($candidateStatus !== 'UNKNOWN') { $previousStatus = $candidateStatus; break; }
            }
            $previous->closeCursor();
        }
        // Events do not restart the regular 15-minute timer.
        $time = strtotime($reading['recorded_at']);
        $regularAt = $state['regular_at'] ?? null;
        $regularDue = $regularAt === null || $time - strtotime($regularAt) >= 300;
        // On first contact / cross-source replay, reuse nearby history rather than duplicate it.
        $inWindow = $pdo->prepare('SELECT id FROM sensor_readings WHERE device_id = ?
            AND recorded_at > ? AND recorded_at <= ? AND (? = 1 OR source <> ?) LIMIT 1');
        $inWindow->execute([$deviceId, date('Y-m-d H:i:s', $time - 300), $reading['recorded_at'],
            $regularAt === null || $replayed ? 1 : 0, $reading['source']]);
        $nearbyHistory = (bool)$inWindow->fetchColumn();
        if ($replayed) $regularDue = !$nearbyHistory;
        else $regularDue = $regularDue && !$nearbyHistory;
        // Unknown is never recovery. Retain the last known status across missing samples.
        $changed = ($status === 'ABNORMAL' && $previousStatus !== 'ABNORMAL')
            || ($status === 'NORMAL' && $previousStatus === 'ABNORMAL');
        $sameSubmission = $state !== null && $reading['recorded_at'] === $state['recorded_at'];
        $save = $existingId === false && !$sameSubmission && ($regularDue || $changed);
        $readingId = $existingId === false ? null : (int)$existingId;
        if ($save) {
        $stmt = $pdo->prepare('INSERT INTO sensor_readings
            (device_id, ph, turbidity, temperature, tds, filtration_status, normal_pump_status, wifi_status, gsm_status, source, recorded_at, synced_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())');

        $stmt->execute([
            $deviceId,
            $reading['ph'],
            $reading['turbidity'],
            $reading['temperature'],
            $reading['tds'],
            $reading['filtration_status'],
            $reading['normal_pump_status'],
            $reading['wifi_status'],
            $reading['gsm_status'],
            $reading['source'],
            $reading['recorded_at']
        ]);    

            $readingId = (int)$pdo->lastInsertId();
        }
        if (!$replayed) {
            saveSensorState($pdo, $stateKey, ['recorded_at' => $reading['recorded_at'],
                'status' => $status === 'UNKNOWN' ? $previousStatus : $status,
                'regular_at' => $regularDue ? $reading['recorded_at'] : $regularAt]);
        }
        if ($isCurrent) {
            saveSensorState($pdo, 'sensor_live_' . $deviceId, ['id' => $readingId] + $reading);
            generateThresholdAlerts($pdo, $deviceId, $readingId, $reading['ph'], $reading['turbidity'], null,
                $reading['temperature'], $reading['tds'], $limits, true);
        }
        $pdo->prepare('UPDATE devices SET last_seen_at = NOW(), status = "active" WHERE id = ?')->execute([$deviceId]);
        $pdo->commit();
        return ['reading_id' => $readingId, 'history_saved' => $save];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}
