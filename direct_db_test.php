<?php
/**
 * DIRECT Database Test - Bypass All Application Code
 * This tests the database connection with ZERO abstraction
 */

// Force show ALL errors
error_reporting(E_ALL);
ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');

?><!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Direct DB Test</title>
    <style>
        body { font-family: Arial, sans-serif; max-width: 1000px; margin: 40px auto; padding: 20px; background: #f5f5f5; }
        .box { background: white; padding: 20px; margin: 20px 0; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.1); }
        h2 { color: #333; border-bottom: 2px solid #168eea; padding-bottom: 10px; }
        .success { color: #28a745; font-weight: bold; }
        .error { color: #dc3545; font-weight: bold; }
        .warning { color: #ffc107; font-weight: bold; }
        code { background: #f4f4f4; padding: 2px 6px; border-radius: 3px; font-family: 'Courier New', monospace; }
        pre { background: #2d2d2d; color: #f8f8f2; padding: 15px; border-radius: 5px; overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; margin: 15px 0; }
        th, td { padding: 12px; text-align: left; border-bottom: 1px solid #ddd; }
        th { background: #168eea; color: white; }
        .step { background: #e3f2fd; padding: 10px; margin: 10px 0; border-left: 4px solid #168eea; }
    </style>
</head>
<body>

<h2>🔧 Direct Database Connection Test</h2>
<p><strong>Purpose:</strong> Test database connection with ZERO application code interference</p>

<?php

// HARDCODED credentials - testing directly
$credentials = [
    'host' => 'srv1040.hstgr.io',
    'port' => '3306',
    'dbname' => 'u988863428_hydrofilt_db',
    'user' => 'u988863428_hydrofilt_name',
    'pass' => '@Hydrofit1',
];

echo "<div class='box'>";
echo "<h3>📋 Testing with these credentials:</h3>";
echo "<table>";
echo "<tr><th>Parameter</th><th>Value</th></tr>";
echo "<tr><td>Host</td><td><code>{$credentials['host']}</code></td></tr>";
echo "<tr><td>Port</td><td><code>{$credentials['port']}</code></td></tr>";
echo "<tr><td>Database</td><td><code>{$credentials['dbname']}</code></td></tr>";
echo "<tr><td>Username</td><td><code>{$credentials['user']}</code></td></tr>";
echo "<tr><td>Password</td><td><code>" . str_repeat('•', strlen($credentials['pass'])) . "</code> (length: " . strlen($credentials['pass']) . ")</td></tr>";
echo "</table>";
echo "</div>";

// TEST 1: Connect to MySQL server (without selecting database)
echo "<div class='box'>";
echo "<h3>TEST 1: Connect to MySQL Server</h3>";
echo "<div class='step'>→ Attempting to connect to <code>{$credentials['host']}:{$credentials['port']}</code>...</div>";

$dsn1 = "mysql:host={$credentials['host']};port={$credentials['port']};charset=utf8mb4";

try {
    $pdo = new PDO($dsn1, $credentials['user'], $credentials['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 10,
    ]);
    
    echo "<p class='success'>✓ SUCCESS! Connected to MySQL server!</p>";
    
    // Get MySQL version
    $version = $pdo->query('SELECT VERSION()')->fetchColumn();
    echo "<p>MySQL Version: <code>{$version}</code></p>";
    
    // Show all databases user can access
    echo "<h4>Databases accessible by user '{$credentials['user']}':</h4>";
    $stmt = $pdo->query('SHOW DATABASES');
    $databases = $stmt->fetchAll(PDO::FETCH_COLUMN);
    
    echo "<ul>";
    $targetFound = false;
    foreach ($databases as $db) {
        $highlight = ($db === $credentials['dbname']) ? ' style="color: #28a745; font-weight: bold;"' : '';
        echo "<li{$highlight}><code>{$db}</code>";
        if ($db === $credentials['dbname']) {
            echo " <span class='success'>← TARGET DATABASE</span>";
            $targetFound = true;
        }
        echo "</li>";
    }
    echo "</ul>";
    
    if (!$targetFound) {
        echo "<p class='error'>✗ TARGET DATABASE NOT FOUND!</p>";
        echo "<p><strong>The database <code>{$credentials['dbname']}</code> does not exist!</strong></p>";
        echo "<p><strong>Solution:</strong> Create it in Hostinger cPanel → Databases → MySQL Databases</p>";
    }
    
    echo "</div>";
    
    // TEST 2: Connect to specific database
    if ($targetFound) {
        echo "<div class='box'>";
        echo "<h3>TEST 2: Connect to Target Database</h3>";
        echo "<div class='step'>→ Attempting to connect to database <code>{$credentials['dbname']}</code>...</div>";
        
        $dsn2 = $dsn1 . ";dbname={$credentials['dbname']}";
        
        try {
            $pdo2 = new PDO($dsn2, $credentials['user'], $credentials['pass'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => 10,
            ]);
            
            echo "<p class='success'>✓ SUCCESS! Connected to database '{$credentials['dbname']}'!</p>";
            
            // List tables
            echo "<h4>Tables in database:</h4>";
            $stmt = $pdo2->query('SHOW TABLES');
            $tables = $stmt->fetchAll(PDO::FETCH_COLUMN);
            
            if (count($tables) > 0) {
                echo "<ul>";
                foreach ($tables as $table) {
                    // Get row count
                    try {
                        $count = $pdo2->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
                        echo "<li><code>{$table}</code> - {$count} rows</li>";
                    } catch (Exception $e) {
                        echo "<li><code>{$table}</code> - (can't count rows)</li>";
                    }
                }
                echo "</ul>";
                
                // Check critical tables
                $requiredTables = ['users', 'roles', 'permissions'];
                $missingTables = array_diff($requiredTables, $tables);
                
                if (empty($missingTables)) {
                    echo "<p class='success'>✓ All critical tables exist!</p>";
                    
                    // Test users table
                    echo "<h4>Users Table Test:</h4>";
                    try {
                        $stmt = $pdo2->query('SELECT id, username, email, role_id, is_active FROM users LIMIT 5');
                        $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
                        
                        if (count($users) > 0) {
                            echo "<p class='success'>✓ Found " . count($users) . " user(s)</p>";
                            echo "<table>";
                            echo "<tr><th>ID</th><th>Username</th><th>Email</th><th>Role ID</th><th>Active</th></tr>";
                            foreach ($users as $user) {
                                echo "<tr>";
                                echo "<td>{$user['id']}</td>";
                                echo "<td>{$user['username']}</td>";
                                echo "<td>{$user['email']}</td>";
                                echo "<td>{$user['role_id']}</td>";
                                echo "<td>" . ($user['is_active'] ? 'Yes' : 'No') . "</td>";
                                echo "</tr>";
                            }
                            echo "</table>";
                        } else {
                            echo "<p class='warning'>⚠ Users table exists but is EMPTY. No users to login with!</p>";
                        }
                    } catch (Exception $e) {
                        echo "<p class='error'>✗ Error querying users table: " . htmlspecialchars($e->getMessage()) . "</p>";
                    }
                    
                } else {
                    echo "<p class='error'>✗ Missing required tables: " . implode(', ', $missingTables) . "</p>";
                    echo "<p><strong>Solution:</strong> Import the database schema (SQL file)</p>";
                }
                
            } else {
                echo "<p class='error'>✗ Database exists but has NO TABLES!</p>";
                echo "<p><strong>Solution:</strong> Import your database schema SQL file</p>";
            }
            
        } catch (PDOException $e) {
            echo "<p class='error'>✗ FAILED to connect to database!</p>";
            echo "<pre>" . htmlspecialchars($e->getMessage()) . "</pre>";
        }
        
        echo "</div>";
    }
    
} catch (PDOException $e) {
    echo "<p class='error'>✗ FAILED to connect to MySQL server!</p>";
    echo "<h4>Error Details:</h4>";
    echo "<pre>" . htmlspecialchars($e->getMessage()) . "</pre>";
    
    echo "<h4>Diagnosis:</h4>";
    $msg = $e->getMessage();
    
    if (strpos($msg, '2002') !== false || strpos($msg, 'Connection refused') !== false) {
        echo "<p class='error'><strong>Issue:</strong> Cannot reach the MySQL server</p>";
        echo "<p><strong>Possible causes:</strong></p>";
        echo "<ul>";
        echo "<li>Hostname '<code>{$credentials['host']}</code>' is incorrect</li>";
        echo "<li>MySQL server is down</li>";
        echo "<li>Port {$credentials['port']} is blocked</li>";
        echo "</ul>";
    } elseif (strpos($msg, '1045') !== false || strpos($msg, 'Access denied') !== false) {
        echo "<p class='error'><strong>Issue:</strong> Authentication failed</p>";
        echo "<p><strong>Possible causes:</strong></p>";
        echo "<ul>";
        echo "<li>Username or password is incorrect</li>";
        echo "<li>User doesn't exist on this MySQL server</li>";
        echo "<li>User doesn't have permission to connect from this location</li>";
        echo "</ul>";
        echo "<p><strong>Solution:</strong> Verify credentials in Hostinger cPanel → Databases → MySQL Databases</p>";
    }
}

echo "</div>";

?>

<div class="box">
    <h3>📝 Next Steps</h3>
    <ol>
        <li>Review the test results above</li>
        <li>If database doesn't exist: Create it in cPanel</li>
        <li>If tables are missing: Import the SQL schema file</li>
        <li>If users are missing: Run the user creation script</li>
    </ol>
</div>

<p><a href="login.php">← Back to Login</a></p>

</body>
</html>
