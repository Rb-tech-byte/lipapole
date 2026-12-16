<?php
/**
 * Products Module Catalog
 */

require_once '../../core/config.php';
require_once '../../core/Autoloader.php';

use Core\Middleware\AuthMiddleware;
use Core\RBAC;
use Modules\Products\ProductService;

AuthMiddleware::requireAuth();

$user_id = $_SESSION['user_id'];
$current_page = 'products';

header("Location: catalog.php");
exit;
