<?php
declare(strict_types=1);
$_hf_root = dirname(__DIR__);
require_once $_hf_root . '/config.php';
require_once $_hf_root . '/database.php';
require_once $_hf_root . '/functions.php';
require_once $_hf_root . '/session.php';
require_once $_hf_root . '/csrf.php';
require_once $_hf_root . '/activity_log.php';
require_once $_hf_root . '/auth.php';
require_once $_hf_root . '/rbac.php';
initSession();
