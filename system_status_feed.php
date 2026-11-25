<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/system_status.php';
requireLogin();
header('Content-Type: application/json');
header('Cache-Control: no-store');
echo json_encode(sharedSystemStatus(getDB()));
