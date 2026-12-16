<?php
/**
 * Products Module API Handler
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit(json_encode(['success' => false, 'message' => 'Direct access forbidden']));
}

use Core\Middleware\OwnershipValidator;
use Modules\Products\ProductService;

$service    = new ProductService();
$activeOnly = !OwnershipValidator::isElevated();
$action     = $action ?? ($_GET['action'] ?? '');

switch ($action) {
    case 'list':
        $products = $service->getProducts($activeOnly);
        echo json_encode(['success' => true, 'data' => $products, 'currency' => getCurrency()]);
        break;

    case 'detail':
        $id = (int)($_GET['id'] ?? 0);
        $product = $id > 0 ? $service->getProduct($id, $activeOnly) : null;
        if ($product) {
            echo json_encode(['success' => true, 'data' => $product, 'currency' => getCurrency()]);
        } else {
            echo json_encode(['success' => false, 'message' => 'Product not found']);
        }
        break;

    default:
        echo json_encode(['success' => false, 'message' => 'Action not supported in Products module']);
        break;
}
