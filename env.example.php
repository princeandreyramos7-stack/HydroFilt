<?php
/**
 * HydroFilt – Environment Settings TEMPLATE for the live server.
 *
 * On the live server: copy this file's values into env.php and fill them in
 * with the database details from your hosting control panel.
 */

declare(strict_types=1);

return [
    'APP_ENV'  => 'production',

    // '' = auto-detect. Or e.g. 'https://yourdomain.com/'  (trailing slash).
    'BASE_URL' => '',

    'DB_HOST'  => 'localhost',          // most shared hosts use 'localhost'
    'DB_PORT'  => '3306',
    'DB_NAME'  => 'CHANGE_ME_dbname',   // e.g. u123456789_hydrofilt
    'DB_USER'  => 'CHANGE_ME_dbuser',   // e.g. u123456789_admin
    'DB_PASS'  => 'CHANGE_ME_password',
];
