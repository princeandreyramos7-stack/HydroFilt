<?php
/**
 * HydroFilt – Sensor Data Submission Endpoint
 * File: api/sensor_data.php
 *
 * METHOD:  POST
 * AUTH:    Authorization: Bearer <device_token>
 *
 * Accepts a JSON body from the ESP32, validates every field,
 * updates the current snapshot, samples history, updates devices.last_seen_at,
 * and evaluates sensor values against configured thresholds to
 * automatically generate alert records when a threshold is exceeded.
 *
 * REQUEST BODY (JSON):
 * {
 *   "device_id":          "HYDROFILT-ESP32-01",   // string identifier
 *   "pH":                 6.82,                    // float or null
 *   "turbidity_before":   85.0,                    // float or null
 *   "turbidity_after":    null,                    // optional legacy compatibility field
 *   "tds":                120.5,                   // optional ppm; absent/null stays NULL
 *   "temperature":        28.4,                    // float or null
 *   "filtration_status":  "off",                   // "on" | "off"
 *   "wifi_status":        1,                       // 1 | 0 (optional, default 1)
 *   "gsm_status":         1,                       // 1 | 0 (optional, default 0)
 *   "recorded_at":        "2026-08-28T10:30:00"    // ISO 8601, optional
 * }
 *
 * SUCCESS RESPONSE:
 * { "success": true, "message": "Sensor data received", "reading_id": 42 }
 *
 * ERROR RESPONSE:
 * { "success": false, "message": "<reason>" }
 *
 * PHYSICAL SENSOR RANGES USED FOR VALIDATION (not calibration):
 *   pH:               0.00 – 14.00  (physical impossibility outside this range)
 *   turbidity:        0.00 – 10000  (NTU, extremely high = sensor error)
 *   temperature:     -10.0 – 100.0  (°C, DS18B20 range)
 */

declare(strict_types=1);

require_once __DIR__ . '/api_helpers.php';
require_once __DIR__ . '/auth_device.php';
require_once __DIR__ . '/sensor_reading_storage.php';

// ── Only accept POST ──────────────────────────────────────────────────────
requireMethod('POST');

$pdo = getDB();

// ── Authenticate the device ───────────────────────────────────────────────
$device   = authenticateDevice($pdo);
$deviceId = (int)$device['id'];

// ── Read and decode request body ──────────────────────────────────────────
$body = requireJsonBody();

// ── Input validation ──────────────────────────────────────────────────────
$errors = [];

// --- pH -------------------------------------------------------------------
if (($body['pH'] ?? $body['ph'] ?? null) === null) {
    $pH = null;
} else {
    $rawPh = $body['pH'] ?? $body['ph'] ?? null;
    if (!is_numeric($rawPh) || !is_finite((float)$rawPh)) {
        $errors[] = '"pH" must be a number.';
        $pH = null;
    } else {
        $pH = (float)$rawPh;
        if ($pH < 0.0 || $pH > 14.0) {
            $errors[] = '"pH" must be between 0.0 and 14.0. Received: ' . $pH;
            $pH = null;
        }
    }
}

// --- turbidity_before -----------------------------------------------------
if (($body['turbidity_before'] ?? null) === null) {
    $turbBefore = null;
} else {
    $rawTb = $body['turbidity_before'];
    if (!is_numeric($rawTb) || !is_finite((float)$rawTb)) {
        $errors[] = '"turbidity_before" must be a number.';
        $turbBefore = null;
    } else {
        $turbBefore = (float)$rawTb;
        if ($turbBefore < 0.0) {
            $errors[] = '"turbidity_before" cannot be negative. Received: ' . $turbBefore;
            $turbBefore = null;
        } elseif ($turbBefore > 10000.0) {
            $errors[] = '"turbidity_before" exceeds maximum plausible value (10000 NTU).';
            $turbBefore = null;
        }
    }
}

// Only one turbidity measurement is supported. No second reading is discarded silently.
$turbAfter = null; // Retained argument for the existing alert helper signature.
if (isset($body['turbidity_after'])) {
    $errors[] = '"turbidity_after" is unsupported; send the single reading as "turbidity_before".';
}

// --- temperature ----------------------------------------------------------
if (($body['temperature'] ?? null) === null) {
    $temperature = null;
} else {
    $rawTemp = $body['temperature'];
    if (!is_numeric($rawTemp) || !is_finite((float)$rawTemp)) {
        $errors[] = '"temperature" must be a number.';
        $temperature = null;
    } else {
        $temperature = (float)$rawTemp;
        if ($temperature < -10.0 || $temperature > 100.0) {
            $errors[] = '"temperature" is outside plausible DS18B20 range (-10 to 100°C). Received: ' . $temperature;
            $temperature = null;
        }
    }
}

// --- tds ------------------------------------------------------------------
$tds = null;

if (array_key_exists('tds', $body) && $body['tds'] !== null) {
    $rawTds = $body['tds'];

    if (!is_numeric($rawTds) || !is_finite((float)$rawTds)) {
        $errors[] = '"tds" must be a number.';
    } else {
        $tds = (float)$rawTds;

        if ($tds < 0.0 || $tds > 5000.0) {
            $errors[] = '"tds" is outside plausible sensor range (0 to 5000 ppm). Received: ' . $tds;
            $tds = null;
        }
    }
}

// --- filtration_status ----------------------------------------------------
$allowedFiltration = ['on', 'off'];
$rawFilt           = strtolower(trim((string)($body['filtration_status'] ?? 'off')));
if (!in_array($rawFilt, $allowedFiltration, true)) {
    $errors[] = '"filtration_status" must be "on" or "off". Received: ' . htmlspecialchars($rawFilt);
    $rawFilt   = 'off';
}
$filtrationStatus = $rawFilt;

// --- normal_pump_status ---------------------------------------------------
$allowedNormalPump = ['on', 'off'];

$rawNormalPump = strtolower(
    trim((string)($body['normal_pump_status'] ?? 'off'))
);

if (!in_array($rawNormalPump, $allowedNormalPump, true)) {
    $errors[] = '"normal_pump_status" must be "on" or "off". Received: '
        . htmlspecialchars($rawNormalPump);

    $rawNormalPump = 'off';
}

$normalPumpStatus = $rawNormalPump;

// --- wifi_status / gsm_status (optional, default safe values) -------------
$wifiStatus = isset($body['wifi_status']) ? ((int)$body['wifi_status'] === 1 ? 1 : 0) : 1;
$gsmStatus  = isset($body['gsm_status'])  ? ((int)$body['gsm_status']  === 1 ? 1 : 0) : 0;

// --- source ---------------------------------------------------------------
$allowedSources = ['live', 'sd_sync'];
$source = strtolower(trim((string)($body['source'] ?? 'live')));

if (!in_array($source, $allowedSources, true)) {
    $errors[] = '"source" must be "live" or "sd_sync".';
}

// --- recorded_at (optional, validated if provided) -----------------------
$recordedAt = null;
if (!empty($body['recorded_at'])) {
    $raw = trim((string)$body['recorded_at']);
    // Accept ISO 8601: 2026-08-28T10:30:00 or 2026-08-28 10:30:00
    $raw = str_replace('T', ' ', $raw);
    if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $raw)) {
        $ts = strtotime($raw);
        // Reject timestamps more than 24 h in the future or before year 2020
        if ($ts !== false && $ts >= mktime(0,0,0,1,1,2020) && $ts <= time() + 86400) {
            $recordedAt = $raw;
        } else {
            $errors[] = '"recorded_at" is outside acceptable range.';
        }
    } else {
        $errors[] = '"recorded_at" must be in format: YYYY-MM-DDTHH:MM:SS';
    }
}
// Fall back to server time if not provided or invalid
if ($source === 'sd_sync' && $recordedAt === null) {
    $errors[] = '"recorded_at" is required for SD synchronization so retries can be deduplicated.';
}
if ($recordedAt === null && empty($errors)) {
    $recordedAt = date('Y-m-d H:i:s');
}

// ── Abort if validation failed ────────────────────────────────────────────
if (!empty($errors)) {
    apiError(422, 'Validation failed: ' . implode(' | ', $errors));
}

// Every accepted live upload replaces the snapshot; history is sampled separately.
try {
   $result = storeSensorReading($pdo, $deviceId, [
    'ph' => $pH,
    'turbidity' => $turbBefore,
    'temperature' => $temperature,
    'tds' => $tds,
    'filtration_status' => $filtrationStatus,
    'normal_pump_status' => $normalPumpStatus,
    'wifi_status' => $wifiStatus,
    'gsm_status' => $gsmStatus,
    'source' => $source,
    'recorded_at' => $recordedAt,
]);
} catch (Throwable $e) {
    apiLog('sensor_data storage error: ' . $e->getMessage());
    apiError(500, 'Failed to store sensor data. Please try again.');
}
apiSuccess($result, 'Sensor data received.');
