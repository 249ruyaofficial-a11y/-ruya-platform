<?php
// =====================================================
// public/index.php — Application Entry Point
// DocumentRoot: /var/www/ruya/public
// =====================================================
define('RUYA_ROOT', dirname(__DIR__));
define('APP_BASE_PATH', '');

require_once RUYA_ROOT . '/bootstrap.php';
require_once RUYA_ROOT . '/src/Router/routes.php';

\Ruya\Router\Router::getInstance()->dispatch();
