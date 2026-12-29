<?php
/**
 * Environment Check - Verify env.php is correctly loaded
 * Access this via browser to confirm production server has the right config
 */

header('Content-Type: text/html; charset=utf-8');
echo "<!DOCTYPE html><html><head><meta charset='UTF-8'>";
echo "<title>HydroFilt Environment Check</title>";
echo "<style>body{font-family:monospace;max-width:900px;margin:40px auto;padding:20px;background:#1e1e1e;color:#d4d4d4;}";
echo "h2{color:#4ec9b0;}code{background:#2d2d2d;padding:2px 6px;color:#ce9178;}.ok{color:#4ec9b0;}.warn{color:#dcdcaa;}.error{color:#f48771;}</style>";
echo "</head><body>";

echo "<h2>🔍 HydroFilt Environment Configuration Check</h2>";

// Try to load config
try {
    require_once __DIR__ . '/config.php';
    echo "<p class='ok'>✓ config.php loaded successfully</p>";
} catch (Exception $e) {
    echo "<p class='error'>✗ Failed to load config.php: " . htmlspecialchars($e->getMessage()) . "</p>";
    echo "</body></html>";
    exit;
}

echo "<h3>Environment Variables from env.php:</h3>";
echo "<table style='width:100%;border-collapse:collapse;'>";
echo "<tr style='background:#2d2d2d;'><th style='padding:10px;text-align:left;'>Key</th><th style='padding:10px;text-align:left;'>Value</th></tr>";

$vars = [
    'APP_ENV',
    'BASE_URL',
    'DB_HOST',
    'DB_PORT',
    'DB_NAME',
    'DB_USER',
    'DB_PASS'
];

foreach ($vars as $var) {
    $value = hf_env($var, '(not set)');
    
    // Mask password
    if ($var === 'DB_PASS' && $value !== '(not set)') {
        $displayValue = str_repeat('•', strlen($value)) . " <span class='warn'>(length: " . strlen($value) . ")</span>";
    } else {
        $displayValue = htmlspecialchars($value);
    }
    
    $class = ($value === '(not set)') ? 'error' : 'ok';
    
    echo "<tr><td style='padding:10px;border-top:1px solid #3e3e3e;'><code>{$var}</code></td>";
    echo "<td style='padding:10px;border-top:1px solid #3e3e3e;' class='{$class}'>{$displayValue}</td></tr>";
}

echo "</table>";

// Check if credentials look like production or local
echo "<h3>Environment Detection:</h3>";
$dbHost = hf_env('DB_HOST', '');
$dbUser = hf_env('DB_USER', '');

if (strpos($dbHost, 'hstgr.io') !== false || strpos($dbUser, 'u988863428') !== false) {
    echo "<p class='ok'>✓ <strong>Production (Hostinger)</strong> configuration detected</p>";
    echo "<p>DB Host: <code>" . htmlspecialchars($dbHost) . "</code></p>";
} elseif ($dbHost === '127.0.0.1' || $dbHost === 'localhost') {
    echo "<p class='warn'>⚠ <strong>Local (XAMPP)</strong> configuration detected</p>";
    echo "<p>This should be changed to production values on the live server!</p>";
} else {
    echo "<p class='error'>⚠ <strong>Unknown</strong> configuration</p>";
}

// Check file modification time
$envFile = __DIR__ . '/env.php';
if (file_exists($envFile)) {
    $modTime = filemtime($envFile);
    $modDate = date('Y-m-d H:i:s', $modTime);
    $ago = time() - $modTime;
    
    echo "<h3>File Information:</h3>";
    echo "<p>env.php last modified: <code>{$modDate}</code>";
    
    if ($ago < 300) {
        echo " <span class='ok'>(updated " . round($ago / 60, 1) . " minutes ago)</span>";
    } elseif ($ago < 3600) {
        echo " <span class='warn'>(updated " . round($ago / 60) . " minutes ago)</span>";
    } else {
        echo " <span class='error'>(updated " . round($ago / 3600, 1) . " hours ago)</span>";
    }
    echo "</p>";
}

echo "<hr style='border-color:#3e3e3e;margin:30px 0;'>";
echo "<p><a href='test_db_connection.php' style='color:#4ec9b0;'>→ Test Database Connection</a></p>";
echo "<p><a href='login.php' style='color:#4ec9b0;'>→ Back to Login</a></p>";

echo "</body></html>";
