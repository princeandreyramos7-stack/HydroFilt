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
    'APP_ENV'  => 'production',

    // Leave '' to auto-detect (works on localhost, LAN IP, tunnels, and live).
    // Or set it explicitly, e.g. 'https://hydrofilt.example.com/'  (keep the trailing slash).
    'BASE_URL' => '',

    // Database (Hostinger Production)
    // For local XAMPP use: host 127.0.0.1, name hydrofilt_db, user root, empty password.
    'DB_HOST'  => 'srv1040.hstgr.io',
    'DB_PORT'  => '3306',
    'DB_NAME'  => 'u988863428_hydrofilt_db',
    'DB_USER'  => 'u988863428_hydrofilt_name',
    'DB_PASS'  => '@Hydrofit1',
];
