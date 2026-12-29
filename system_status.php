<?php
declare(strict_types=1);

require_once __DIR__ . '/sensor_reading_storage.php';

/** Derive current connectivity without treating saved radio states as live. */
function deriveSystemStatus(?array $reading, int $timeout, ?int $now = null): array
{
    $now ??= time();
    $seen = strtotime($reading['last_seen_at'] ?? '');
    $online = $seen !== false && $now - $seen < $timeout;
    $status = ['device' => $online ? 'ONLINE' : 'OFFLINE'];
    foreach (['wifi' => 'DISCONNECTED', 'gsm' => 'UNAVAILABLE'] as $key => $negative) {
        $value = $reading[$key . '_status'] ?? null;
        $status[$key] = !$online || !in_array($value, [0, 1, '0', '1'], true)
            ? 'UNKNOWN' : ((int)$value === 1 ? ($key === 'wifi' ? 'CONNECTED' : 'AVAILABLE') : $negative);
    }
    return $status;
}

function sharedSystemStatus(PDO $pdo): array
{
    static $status;
    if ($status !== null) return $status;
    try {
        $value = $pdo->query('SELECT setting_value FROM system_settings
            WHERE setting_key = "device_offline_threshold_seconds"')->fetchColumn();
        $timeout = $value ? (int)$value : 120;
        $status = deriveSystemStatus(latestSensorReading($pdo), $timeout);
    } catch (Throwable $e) {
        $status = deriveSystemStatus(null, 120);
    }
    return $status;
}

function systemStatusColor(string $status): string
{
    return match ($status) {
        'ONLINE', 'CONNECTED', 'AVAILABLE' => 'green',
        'OFFLINE', 'DISCONNECTED' => 'red',
        'UNAVAILABLE' => 'yellow',
        default => 'gray',
    };
}
