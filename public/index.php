<?php
declare(strict_types=1);

// Private root: /var/www/sysmgr (web root is /var/www/html/sysmgr). Override with SYSMGR_PRIVATE env if needed.
require (getenv('SYSMGR_PRIVATE') ?: dirname(__DIR__, 2) . '/sysmgr') . '/src/bootstrap.php';

if (isset($_GET['logout'])) { session_destroy(); header('Location: index.php', true, 303); exit; }

auth_required($config);

$page = preg_replace('/[^a-z]/', '', $_GET['p'] ?? 'info') ?: 'info';
if (!isset(Html::PAGES[$page])) { http_response_code(404); exit('no such page'); }

if (is_post()) csrf_check();

require SYSMGR_ROOT . "/src/pages/$page.php";
