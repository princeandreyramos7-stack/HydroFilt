<?php
declare(strict_types=1);
require_once __DIR__ . '/alert_lifecycle.php';

/**
 * Compare sensor values against the administrator's centralized monitoring limits.
 * Maintains one unresolved episode per device and threshold condition.
 * Non-fatal — errors are logged but do not block the API response.
 */
function generateThresholdAlerts(
    PDO    $pdo,
    int    $deviceId,
    ?int   $readingId,
    ?float $pH,
    ?float $turbBefore,
    ?float $turbAfter,
    ?float $temperature,
    ?float $tds = null,
    ?array $limits = null,
    bool $currentSnapshot = false
): void {

    $t = $limits ?? getMonitoringLimits($pdo);

    $checks = [];

    if ($pH !== null) {
        if ($pH < (float)$t['ph_min']) {
            $checks[] = [
                'type'      => 'ph_low',
                'severity'  => 'warning',
                'message'   => sprintf(
                    'pH level is below minimum threshold. Measured: %.2f, Threshold: %.2f',
                    $pH, (float)$t['ph_min']
                ),
                'sensor'    => $pH,
                'threshold' => (float)$t['ph_min'],
            ];
        } elseif ($pH > (float)$t['ph_max']) {
            $checks[] = [
                'type'      => 'ph_high',
                'severity'  => 'warning',
                'message'   => sprintf(
                    'pH level exceeds maximum threshold. Measured: %.2f, Threshold: %.2f',
                    $pH, (float)$t['ph_max']
                ),
                'sensor'    => $pH,
                'threshold' => (float)$t['ph_max'],
            ];
        }
    }

    if ($turbBefore !== null && $turbBefore > (float)$t['turbidity_before_max']) {
        $checks[] = [
            'type'      => 'high_turbidity_before',
            'severity'  => $turbBefore > (float)$t['turbidity_before_max'] * 1.5 ? 'critical' : 'warning',
            'message'   => sprintf(
                'Turbidity exceeded threshold. Measured: %.1f NTU, Threshold: %.1f NTU',
                $turbBefore, (float)$t['turbidity_before_max']
            ),
            'sensor'    => $turbBefore,
            'threshold' => (float)$t['turbidity_before_max'],
        ];
    }

    if ($temperature !== null) {
        if ($temperature < (float)$t['temp_min']) {
            $checks[] = [
                'type'      => 'temp_low',
                'severity'  => 'warning',
                'message'   => sprintf(
                    'Water temperature below minimum threshold. Measured: %.1f°C, Threshold: %.1f°C',
                    $temperature, (float)$t['temp_min']
                ),
                'sensor'    => $temperature,
                'threshold' => (float)$t['temp_min'],
            ];
        } elseif ($temperature > (float)$t['temp_max']) {
            $checks[] = [
                'type'      => 'temp_high',
                'severity'  => 'warning',
                'message'   => sprintf(
                    'Water temperature exceeded maximum threshold. Measured: %.1f°C, Threshold: %.1f°C',
                    $temperature, (float)$t['temp_max']
                ),
                'sensor'    => $temperature,
                'threshold' => (float)$t['temp_max'],
            ];
        }
    }

    $evaluated = [];
    if ($tds !== null && isset($t['tds_max'])) {
        $evaluated[] = 'tds_high';
        if ($tds > (float)$t['tds_max']) {
            $checks[] = [
                'type' => 'tds_high', 'severity' => 'warning',
                'message' => sprintf('TDS exceeds maximum threshold. Measured: %.2f ppm, Threshold: %.2f ppm', $tds, $t['tds_max']),
                'sensor' => $tds, 'threshold' => (float)$t['tds_max'],
            ];
        }
    }
    if ($pH !== null) $evaluated = array_merge($evaluated, ['ph_low', 'ph_high']);
    if ($turbBefore !== null) $evaluated[] = 'high_turbidity_before';
    if ($temperature !== null) $evaluated = array_merge($evaluated, ['temp_low', 'temp_high']);
    try {
        applyThresholdAlertState($pdo, $deviceId, $readingId, $checks, $evaluated, $currentSnapshot);
    } catch (Throwable $e) {
        if ($currentSnapshot) throw $e; // Ingestion commits snapshot/history/alerts atomically.
        apiLog('Alert lifecycle error: ' . $e->getMessage());
    }
}
