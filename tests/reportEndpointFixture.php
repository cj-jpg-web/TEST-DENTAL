<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
session_save_path(sys_get_temp_dir());
session_start();
$_SESSION = ['user_id'=>7, 'user_role'=>$argv[1] ?? 'Admin'];
parse_str($argv[2] ?? '', $_GET);
register_shutdown_function(static function () { if (session_status() === PHP_SESSION_ACTIVE) session_destroy(); });
require __DIR__ . '/../apps/controllers/' . (($argv[3] ?? '') === 'analytics' ? 'analyticsController.php' : 'reportController.php');
