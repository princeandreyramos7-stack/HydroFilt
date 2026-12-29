<?php
/**
 * Database Connection Test - PRODUCTION VERSION
 * This file helps diagnose database connection issues.
 * Upload this to your production server and access it via browser.
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

echo "<!DOCTYPE html><html><head><meta charset='UTF-8'>";
echo "<title>HydroFilt DB Connection Test</title>";
echo "<style>body{font-family:sans-serif;max-width:800px;margin:40px auto;padding:20px;}";
echo "h2{color:#168eea;}ul{line-height:1.8;}code{background:#f4f4f4;padding:2px 6px;}</style>";
echo "</head><body>";

echo "<h2>HydroFilt Database Connection Test</h2>";
echo "<p><strong>Server:</strong> " . htmlspecialchars($_SERVER['SERVER_NAME'] ?? 'Unknown') . "</p>";
echo "<p><strong>PHP Version:</strong> " . PHP_VERSION . "</p>";

// Load environment
echo "<h3>Step 1: Loading Configuration</h3>";
try {
    require_once __DIR__ . '/config.php';
    echo "<p style='color: green;'>✓ config.php loaded successfully</p>";
} catch (Exception $e) {
    echo "<p style='color: red;'>✗ Failed to load config.php: " . htmlspecialchars($e->getMessage()) . "</p>";
    exit;
}

$dbHost = hf_env('DB_HOST', '127.0.0.1');
$dbPort = hf_env('DB_PORT', '3306');
$dbName = hf_env('DB_NAME', 'hydrofilt_db');
$dbUser = hf_env('DB_USER', 'root');
$dbPass = hf_env('DB_PASS', '');

echo "<h3>Step 2: Database Configuration</h3>";
echo "<ul>";
echo "<li><strong>DB_HOST:</strong> <code>" . htmlspecialchars($dbHost) . "</code></li>";
echo "<li><strong>DB_PORT:</strong> <code>" . htmlspecialchars($dbPort) . "</code></li>";
echo "<li><strong>DB_NAME:</strong> <code>" . htmlspecialchars($dbName) . "</code></li>";
echo "<li><strong>DB_USER:</strong> <code>" . htmlspecialchars($dbUser) . "</code></li>";
echo "<li><strong>DB_PASS:</strong> <code>" . (empty($dbPass) ? '(empty)' : str_repeat('*', strlen($dbPass))) . "</code></li>";
echo "</ul>";

echo "<h3>Step 3: Connection Test</h3>";

// Test without database first
$dsn = "mysql:host={$dbHost};port={$dbPort};charset=utf8mb4";

try {
    echo "<p>→ Attempting to connect to MySQL server at <code>{$dbHost}:{$dbPort}</code>...</p>";
    $pdo = new PDO($dsn, $dbUser, $dbPass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 5,
    ]);
    echo "<p style='color: green;'><strong>✓ Successfully connected to MySQL server!</strong></p>";
    
    echo "<h3>Step 4: Database Check</h3>";
    echo "<p>→ Checking if database '<code>{$dbName}</code>' exists...</p>";
    
    $stmt = $pdo->query("SHOW DATABASES LIKE " . $pdo->quote($dbName));
    $exists = $stmt->fetch();
    
    if ($exists) {
        echo "<p style='color: green;'><strong>✓ Database '{$dbName}' exists!</strong></p>";
        
        echo "<h3>Step 5: Database Connection Test</h3>";
        echo "<p>→ Attempting to connect to database '<code>{$dbName}</code>'...</p>";
        
        try {
            $pdo = new PDO($dsn . ";dbname={$dbName}", $dbUser, $dbPass, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => 5,
            ]);
            echo "<p style='color: green;'><strong>✓ Successfully connected to database '{$dbName}'!</strong></p>";
            
            echo "<h3>Step 6: Tables Check</h3>";
            $stmt = $pdo->query("SHOW TABLES");
            $tables = $stmt->fetchAll(PDO::FETCH_COLUMN);
            
            if (count($tables) > 0) {
                echo "<p style='color: green;'><strong>✓ Found " . count($tables) . " tables:</strong></p>";
                echo "<ul>";
                foreach ($tables as $table) {
                    echo "<li><code>" . htmlspecialchars($table) . "</code></li>";
                }
                echo "</ul>";
                
                // Test a critical table
                if (in_array('users', $tables)) {
                    echo "<h3>Step 7: Users Table Test</h3>";
                    $stmt = $pdo->query("SELECT COUNT(*) as count FROM users");
                    $result = $stmt->fetch();
                    echo "<p style='color: green;'>✓ Users table has <strong>{$result['count']}</strong> records</p>";
                }
                
            } else {
                echo "<p style='color: orange;'><strong>⚠ Database exists but has NO TABLES!</strong></p>";
                echo "<p>You need to import the database schema (SQL file).</p>";
            }
            
        } catch (PDOException $e) {
            echo "<p style='color: red;'><strong>✗ Failed to connect to database!</strong></p>";
            echo "<p><strong>Error Code:</strong> " . htmlspecialchars($e->getCode()) . "</p>";
            echo "<p><strong>Error Message:</strong> " . htmlspecialchars($e->getMessage()) . "</p>";
        }
        
    } else {
        echo "<p style='color: red;'><strong>✗ Database '{$dbName}' does NOT exist!</strong></p>";
        echo "<p><strong>Action needed:</strong> Create the database in your hosting control panel or run:</p>";
        echo "<pre>CREATE DATABASE {$dbName} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;</pre>";
        
        echo "<p>All available databases:</p><ul>";
        $stmt = $pdo->query("SHOW DATABASES");
        while ($row = $stmt->fetch(PDO::FETCH_NUM)) {
            echo "<li><code>" . htmlspecialchars($row[0]) . "</code></li>";
        }
        echo "</ul>";
    }
    
} catch (PDOException $e) {
    echo "<p style='color: red;'><strong>✗ Connection failed!</strong></p>";
    echo "<p><strong>Error Code:</strong> " . htmlspecialchars($e->getCode()) . "</p>";
    echo "<p><strong>Error Message:</strong> " . htmlspecialchars($e->getMessage()) . "</p>";
    
    echo "<h3>Diagnosis:</h3>";
    $errorCode = $e->getCode();
    $errorMsg = $e->getMessage();
    
    if (strpos($errorMsg, '2002') !== false || strpos($errorMsg, 'Connection refused') !== false || strpos($errorMsg, 'php_network_getaddresses') !== false) {
        echo "<p style='background:#fff3cd;padding:15px;border-left:4px solid #ffc107;'>";
        echo "<strong>Issue:</strong> Cannot reach MySQL server at <code>{$dbHost}</code><br>";
        echo "<strong>Possible causes:</strong><br>";
        echo "• The hostname '<code>{$dbHost}</code>' is incorrect<br>";
        echo "• The MySQL server is down<br>";
        echo "• Firewall is blocking the connection<br>";
        echo "• The port {$dbPort} is incorrect<br>";
        echo "</p>";
    } elseif ($errorCode == 1045 || strpos($errorMsg, 'Access denied') !== false) {
        echo "<p style='background:#f8d7da;padding:15px;border-left:4px solid #dc3545;'>";
        echo "<strong>Issue:</strong> Authentication failed<br>";
        echo "<strong>Possible causes:</strong><br>";
        echo "• Username '<code>{$dbUser}</code>' is incorrect<br>";
        echo "• Password is incorrect<br>";
        echo "• User doesn't have permission to connect from this host<br>";
        echo "</p>";
    } elseif ($errorCode == 1049 || strpos($errorMsg, 'Unknown database') !== false) {
        echo "<p style='background:#fff3cd;padding:15px;border-left:4px solid #ffc107;'>";
        echo "<strong>Issue:</strong> Database '<code>{$dbName}</code>' doesn't exist<br>";
        echo "<strong>Solution:</strong> Create the database in your hosting control panel<br>";
        echo "</p>";
    } else {
        echo "<p style='background:#f8d7da;padding:15px;border-left:4px solid #dc3545;'>";
        echo "<strong>Unknown error.</strong> Contact your hosting provider with the error message above.<br>";
        echo "</p>";
    }
}

echo "<hr>";
echo "<p><a href='login.php' style='color:#168eea;'>← Back to Login</a></p>";
echo "</body></html>";
