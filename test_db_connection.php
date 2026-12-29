<?php
/**
 * Database Connection Test
 * This file helps diagnose database connection issues.
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

echo "<h2>HydroFilt Database Connection Test</h2>";

// Load environment
require_once __DIR__ . '/config.php';

$dbHost = hf_env('DB_HOST', '127.0.0.1');
$dbPort = hf_env('DB_PORT', '3306');
$dbName = hf_env('DB_NAME', 'hydrofilt_db');
$dbUser = hf_env('DB_USER', 'root');
$dbPass = hf_env('DB_PASS', '');

echo "<h3>Configuration:</h3>";
echo "<ul>";
echo "<li><strong>DB_HOST:</strong> " . htmlspecialchars($dbHost) . "</li>";
echo "<li><strong>DB_PORT:</strong> " . htmlspecialchars($dbPort) . "</li>";
echo "<li><strong>DB_NAME:</strong> " . htmlspecialchars($dbName) . "</li>";
echo "<li><strong>DB_USER:</strong> " . htmlspecialchars($dbUser) . "</li>";
echo "<li><strong>DB_PASS:</strong> " . (empty($dbPass) ? '(empty)' : '(set)') . "</li>";
echo "</ul>";

echo "<h3>Connection Test:</h3>";

$dsn = "mysql:host={$dbHost};port={$dbPort};charset=utf8mb4";

try {
    echo "<p>1. Testing connection to MySQL server (without selecting database)...</p>";
    $pdo = new PDO($dsn, $dbUser, $dbPass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    echo "<p style='color: green;'>✓ Successfully connected to MySQL server!</p>";
    
    echo "<p>2. Checking if database '{$dbName}' exists...</p>";
    $stmt = $pdo->query("SHOW DATABASES LIKE " . $pdo->quote($dbName));
    $exists = $stmt->fetch();
    
    if ($exists) {
        echo "<p style='color: green;'>✓ Database '{$dbName}' exists!</p>";
        
        echo "<p>3. Testing connection to database '{$dbName}'...</p>";
        $pdo = new PDO($dsn . ";dbname={$dbName}", $dbUser, $dbPass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        echo "<p style='color: green;'>✓ Successfully connected to database '{$dbName}'!</p>";
        
        echo "<p>4. Checking tables in database...</p>";
        $stmt = $pdo->query("SHOW TABLES");
        $tables = $stmt->fetchAll(PDO::FETCH_COLUMN);
        
        if (count($tables) > 0) {
            echo "<p style='color: green;'>✓ Found " . count($tables) . " tables:</p>";
            echo "<ul>";
            foreach ($tables as $table) {
                echo "<li>" . htmlspecialchars($table) . "</li>";
            }
            echo "</ul>";
        } else {
            echo "<p style='color: orange;'>⚠ Database exists but has no tables. You may need to import the database schema.</p>";
        }
        
    } else {
        echo "<p style='color: red;'>✗ Database '{$dbName}' does NOT exist!</p>";
        echo "<p><strong>Action needed:</strong> Create the database using phpMyAdmin or MySQL command:</p>";
        echo "<pre>CREATE DATABASE {$dbName} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;</pre>";
    }
    
} catch (PDOException $e) {
    echo "<p style='color: red;'>✗ Connection failed!</p>";
    echo "<p><strong>Error:</strong> " . htmlspecialchars($e->getMessage()) . "</p>";
    
    if (strpos($e->getMessage(), '2002') !== false || strpos($e->getMessage(), 'Connection refused') !== false) {
        echo "<p><strong>Diagnosis:</strong> MySQL server is not running.</p>";
        echo "<p><strong>Solution:</strong> Start MySQL from XAMPP Control Panel.</p>";
    } elseif (strpos($e->getMessage(), '1045') !== false || strpos($e->getMessage(), 'Access denied') !== false) {
        echo "<p><strong>Diagnosis:</strong> Username or password is incorrect.</p>";
        echo "<p><strong>Solution:</strong> Check your credentials in env.php.</p>";
    }
}

echo "<hr>";
echo "<p><a href='login.php'>← Back to Login</a></p>";
