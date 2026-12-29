<?php
/**
 * Environment Switcher
 * Run this from command line to switch between local and production configs
 * 
 * Usage:
 *   php switch_environment.php local
 *   php switch_environment.php production
 */

if (php_sapi_name() !== 'cli') {
    die("This script must be run from command line.\n");
}

$env = $argv[1] ?? '';

if ($env === 'local') {
    $config = [
        'APP_ENV'  => 'development',
        'BASE_URL' => '',
        'DB_HOST'  => '127.0.0.1',
        'DB_PORT'  => '3306',
        'DB_NAME'  => 'hydrofilt_db',
        'DB_USER'  => 'root',
        'DB_PASS'  => '',
    ];
    echo "Switching to LOCAL (XAMPP) environment...\n";
} elseif ($env === 'production') {
    $config = [
        'APP_ENV'  => 'production',
        'BASE_URL' => '',
        'DB_HOST'  => 'srv1040.hstgr.io',
        'DB_PORT'  => '3306',
        'DB_NAME'  => 'u988863428_hydrofilt_db',
        'DB_USER'  => 'u988863428_hydrofilt_name',
        'DB_PASS'  => '@Hydrofit1',
    ];
    echo "Switching to PRODUCTION (Hostinger) environment...\n";
} else {
    die("Usage: php switch_environment.php [local|production]\n");
}

$template = <<<'PHP'
<?php
/**
 * HydroFilt – Environment Settings  (THIS IS THE ONLY FILE TO EDIT PER SERVER)
 *
 * Local XAMPP values are below. On the live server, change the values in this
 * file to the ones your hosting provider gives you (cPanel → MySQL Databases).
 * A blank template lives in env.example.php.
 *
 * This file is blocked from browser access by .htaccess.
 */

declare(strict_types=1);

return [
    // 'development' shows PHP errors on screen; 'production' hides them.
    'APP_ENV'  => '%APP_ENV%',

    // Leave '' to auto-detect (works on localhost, LAN IP, tunnels, and live).
    // Or set it explicitly, e.g. 'https://hydrofilt.example.com/'  (keep the trailing slash).
    'BASE_URL' => '%BASE_URL%',

    // Database (%ENVIRONMENT% Environment)
    // For local XAMPP use: host 127.0.0.1, name hydrofilt_db, user root, empty password.
    'DB_HOST'  => '%DB_HOST%',
    'DB_PORT'  => '%DB_PORT%',
    'DB_NAME'  => '%DB_NAME%',
    'DB_USER'  => '%DB_USER%',
    'DB_PASS'  => '%DB_PASS%',
];

PHP;

$content = str_replace(
    ['%APP_ENV%', '%BASE_URL%', '%DB_HOST%', '%DB_PORT%', '%DB_NAME%', '%DB_USER%', '%DB_PASS%', '%ENVIRONMENT%'],
    [$config['APP_ENV'], $config['BASE_URL'], $config['DB_HOST'], $config['DB_PORT'], $config['DB_NAME'], $config['DB_USER'], $config['DB_PASS'], ucfirst($env)],
    $template
);

file_put_contents(__DIR__ . '/env.php', $content);

echo "✓ env.php updated successfully!\n";
echo "\nCurrent configuration:\n";
echo "  APP_ENV:  {$config['APP_ENV']}\n";
echo "  DB_HOST:  {$config['DB_HOST']}\n";
echo "  DB_NAME:  {$config['DB_NAME']}\n";
echo "  DB_USER:  {$config['DB_USER']}\n";
echo "  DB_PASS:  " . (empty($config['DB_PASS']) ? '(empty)' : str_repeat('*', strlen($config['DB_PASS']))) . "\n";
echo "\n";
