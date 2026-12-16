<?php
/**
 * Developed by Renatus Bernard
 * Website: https://wolinet.com
 * StudioPay Equipment Catalog - Redesigned with Glassmorphism & Orange #FC5B00
 */

require_once '../../core/config.php';
require_once ROOT_PATH . 'core/Ak23ApiService.php';

use Modules\Products\ProductService;
use Core\Middleware\AuthMiddleware;
use Core\Helpers\SecurityHelper;

AuthMiddleware::requireAuth();

$username = $_SESSION['username'];
$user_id = $_SESSION['user_id'];
$isAdmin = AuthMiddleware::isAdmin();
$current_page = 'products';

$productService = new ProductService();

// Handle AJAX requests
if (isset($_GET['action'])) {
    header('Content-Type: application/json');

    try {
        switch ($_GET['action']) {
            case 'getProducts':
                $products = $productService->getProducts(!hasPermission('manage_settings'));
                echo json_encode(['success' => true, 'data' => $products, 'currency' => getCurrency()]);
                exit();

            case 'syncFromMother':
                if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
                    http_response_code(405);
                    echo json_encode(['success' => false, 'message' => 'POST method required']);
                    exit();
                }
                SecurityHelper::requireValidCSRF();
                if (!hasPermission('manage_settings')) {
                    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
                    exit();
                }
                // Reset the cooldown timestamp so sync always runs on manual trigger
                setSetting('last_products_sync_timestamp', '0');
                $syncResult = $productService->syncFromMother();
                if ($syncResult['success']) {
                    $total = ($syncResult['products'] ?? 0) + ($syncResult['bundles'] ?? 0);
                    logActivity($user_id, $username, 'Catalog Sync', "Synced {$total} items from mother domain");
                    \Core\NotificationService::create($user_id, "Catalog Synced", $syncResult['message'], "success", "modules/products/catalog.php");
                } else {
                    logActivity($user_id, $username, 'Catalog Sync Failed', $syncResult['message']);
                }
                echo json_encode($syncResult);
                exit();

            case 'createProduct':
                if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
                    http_response_code(405);
                    echo json_encode(['success' => false, 'message' => 'POST method required']);
                    exit();
                }
                SecurityHelper::requireValidCSRF();
                if (!hasPermission('manage_settings')) {
                    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
                    exit();
                }
                $data = [
                    'product_name' => trim((string)($_POST['product_name'] ?? '')),
                    'brand' => trim((string)($_POST['brand'] ?? 'AK23')),
                    'category' => trim((string)($_POST['category'] ?? 'Equipment')),
                    'description' => trim((string)($_POST['description'] ?? '')),
                    'selling_price' => floatval($_POST['selling_price'] ?? 0),
                    'image_url' => trim((string)($_POST['image_url'] ?? '')),
                    'is_active' => intval($_POST['is_active'] ?? 1),
                    'is_in_stock' => intval($_POST['is_in_stock'] ?? 1),
                    'type' => $_POST['type'] ?? 'product'
                ];
                if (empty($data['product_name']) || $data['selling_price'] <= 0) {
                    echo json_encode(['success' => false, 'message' => 'Product name and positive selling price are required']);
                    exit();
                }
                $res = $productService->createProduct($data);
                if ($res) {
                    logActivity($user_id, $username, 'Catalog Add', "Added new product: " . $data['product_name']);
                    \Core\NotificationService::create($user_id, "Product Created", "Product '" . $data['product_name'] . "' created successfully.", "success", "modules/products/catalog.php");
                    echo json_encode(['success' => true, 'message' => 'Product created successfully!']);
                } else {
                    echo json_encode(['success' => false, 'message' => 'Failed to create product']);
                }
                exit();

            case 'updateProduct':
                if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
                    http_response_code(405);
                    echo json_encode(['success' => false, 'message' => 'POST method required']);
                    exit();
                }
                SecurityHelper::requireValidCSRF();
                if (!hasPermission('manage_settings')) {
                    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
                    exit();
                }
                $id = intval($_POST['product_id'] ?? 0);
                if ($id <= 0) {
                    echo json_encode(['success' => false, 'message' => 'Invalid Product ID']);
                    exit();
                }
                $existingProduct = $productService->getProduct($id, false);
                if (!$existingProduct) {
                    echo json_encode(['success' => false, 'message' => 'Product not found']);
                    exit();
                }
                $data = [
                    'product_name' => trim((string)($_POST['product_name'] ?? '')),
                    'brand' => trim((string)($_POST['brand'] ?? 'AK23')),
                    'category' => trim((string)($_POST['category'] ?? 'Equipment')),
                    'description' => trim((string)($_POST['description'] ?? '')),
                    'selling_price' => floatval($_POST['selling_price'] ?? 0),
                    'image_url' => trim((string)($_POST['image_url'] ?? '')),
                    'is_active' => isset($_POST['is_active']) ? intval($_POST['is_active']) : ($existingProduct['is_active'] ? 1 : 0),
                    'is_in_stock' => isset($_POST['is_in_stock']) ? intval($_POST['is_in_stock']) : ($existingProduct['is_in_stock'] ? 1 : 0),
                    'type' => $_POST['type'] ?? 'product'
                ];
                if (empty($data['product_name']) || $data['selling_price'] <= 0) {
                    echo json_encode(['success' => false, 'message' => 'Product name and positive selling price are required']);
                    exit();
                }
                $res = $productService->updateProduct($id, $data);
                if ($res) {
                    logActivity($user_id, $username, 'Catalog Update', "Updated product ID $id: " . $data['product_name']);
                    \Core\NotificationService::create($user_id, "Product Updated", "Product '" . $data['product_name'] . "' updated successfully.", "info", "modules/products/catalog.php");
                    echo json_encode(['success' => true, 'message' => 'Product updated successfully!']);
                } else {
                    echo json_encode(['success' => false, 'message' => 'Failed to update product']);
                }
                exit();

            case 'deleteProduct':
                if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
                    http_response_code(405);
                    echo json_encode(['success' => false, 'message' => 'POST method required']);
                    exit();
                }
                SecurityHelper::requireValidCSRF();
                if (!hasPermission('manage_settings')) {
                    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
                    exit();
                }
                $id = intval($_POST['product_id'] ?? 0);
                if ($id <= 0) {
                    echo json_encode(['success' => false, 'message' => 'Invalid Product ID']);
                    exit();
                }
                $res = $productService->deleteProduct($id);
                if ($res) {
                    logActivity($user_id, $username, 'Catalog Delete', "Deleted/deactivated product ID $id");
                    \Core\NotificationService::create($user_id, "Product Removed", "Product ID $id was removed from active catalog.", "danger", "modules/products/catalog.php");
                    echo json_encode(['success' => true, 'message' => 'Product removed successfully!']);
                } else {
                    echo json_encode(['success' => false, 'message' => 'Failed to remove product']);
                }
                exit();

            case 'bulkDelete':
                if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
                    http_response_code(405);
                    echo json_encode(['success' => false, 'message' => 'POST method required']);
                    exit();
                }
                SecurityHelper::requireValidCSRF();
                if (!hasPermission('manage_settings')) {
                    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
                    exit();
                }
                $ids = array_filter(explode(',', $_POST['product_ids'] ?? ''));
                $count = 0;
                foreach ($ids as $id) {
                    $id = intval($id);
                    if ($id > 0 && $productService->deleteProduct($id)) {
                        $count++;
                    }
                }
                if ($count > 0) {
                    logActivity($user_id, $username, 'Catalog Bulk Delete', "Removed $count products");
                    \Core\NotificationService::create($user_id, "Bulk Remove", "$count products removed.", "danger", "modules/products/catalog.php");
                    echo json_encode(['success' => true, 'message' => "$count products removed successfully!"]);
                } else {
                    echo json_encode(['success' => false, 'message' => 'No products removed. Please select valid products.']);
                }
                exit();

            case 'resetEmpty':
                if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
                    http_response_code(405);
                    echo json_encode(['success' => false, 'message' => 'POST method required']);
                    exit();
                }
                SecurityHelper::requireValidCSRF();
                if (!hasPermission('manage_settings')) {
                    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
                    exit();
                }
                $conn = getDBConnection();
                $conn->begin_transaction();
                try {
                    // Delete unreferenced products safely; soft-deactivate referenced products
                    $conn->query("DELETE p FROM products p
                                  LEFT JOIN installment_plans ip ON ip.product_id = p.product_id
                                  LEFT JOIN installment_plan_products ipp ON ipp.product_id = p.product_id
                                  LEFT JOIN order_items oi ON oi.product_id = p.product_id
                                  WHERE ip.product_id IS NULL AND ipp.product_id IS NULL AND oi.product_id IS NULL");
                    $conn->query("UPDATE products SET is_active = 0");
                    $conn->commit();
                } catch (\Throwable $e) {
                    $conn->rollback();
                    throw $e;
                }
                
                logActivity($user_id, $username, 'Catalog Reset', "Cleared unreferenced products and deactivated referenced catalog items");
                \Core\NotificationService::create($user_id, "Catalog Reset", "Catalog was cleared/deactivated.", "danger", "modules/products/catalog.php");
                echo json_encode(['success' => true, 'message' => 'Catalog cleared successfully!']);
                exit();

            case 'checkApiStatus':
                if (!hasPermission('manage_settings')) {
                    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
                    exit();
                }
                $api = new Ak23ApiService();
                $status = $api->isReachable();
                echo json_encode([
                    'success'   => true,
                    'reachable' => $status['reachable'],
                    'message'   => $status['message'],
                    'api_base'  => getSetting('ak23_api_base', 'https://www.ak23studiokits.com'),
                ]);
                exit();

            case 'importFromJson':
                if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
                    http_response_code(405);
                    echo json_encode(['success' => false, 'message' => 'POST method required']);
                    exit();
                }
                SecurityHelper::requireValidCSRF();
                if (!hasPermission('manage_settings')) {
                    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
                    exit();
                }
                $rawJson  = $_POST['json_data'] ?? '';
                $type     = in_array($_POST['item_type'] ?? 'product', ['product', 'bundle'], true) ? $_POST['item_type'] : 'product';
                if (empty($rawJson)) {
                    echo json_encode(['success' => false, 'message' => 'No JSON data provided']);
                    exit();
                }
                $items = json_decode($rawJson, true);
                if (json_last_error() !== JSON_ERROR_NONE) {
                    echo json_encode(['success' => false, 'message' => 'Invalid JSON: ' . json_last_error_msg()]);
                    exit();
                }
                // Accept both a bare array or a wrapped {data:[...]} object
                if (isset($items['data']) && is_array($items['data'])) $items = $items['data'];
                if (!is_array($items) || empty($items)) {
                    echo json_encode(['success' => false, 'message' => 'JSON must be an array of products']);
                    exit();
                }
                $conn    = getDBConnection();
                $stmt    = $conn->prepare(
                    "INSERT INTO products (product_name, type, brand, category, description,
                                          image_url, selling_price, slug, is_active, is_in_stock, sync_source)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, 1, 'json_import')
                     ON DUPLICATE KEY UPDATE
                         type=VALUES(type), brand=VALUES(brand), category=VALUES(category),
                         description=VALUES(description), image_url=VALUES(image_url),
                         selling_price=VALUES(selling_price), slug=VALUES(slug), is_active=1"
                );
                if (!$stmt) {
                    echo json_encode(['success' => false, 'message' => 'DB prepare failed: ' . $conn->error]);
                    exit();
                }
                $imported = 0; $skipped = 0;
                $conn->begin_transaction();
                foreach ($items as $item) {
                    $name  = substr(trim((string)($item['name'] ?? $item['product_name'] ?? $item['title'] ?? '')), 0, 255);
                    if ($name === '') { $skipped++; continue; }
                    $itype = in_array($item['type'] ?? $type, ['product', 'bundle'], true) ? ($item['type'] ?? $type) : 'product';
                    $brand = substr(trim((string)($item['brand'] ?? 'AK23')), 0, 100);
                    $cat   = substr(trim((string)(is_array($item['category'] ?? null) ? ($item['category']['name'] ?? 'Equipment') : ($item['category'] ?? 'Equipment'))), 0, 100);
                    $desc  = is_string($item['description'] ?? '') ? ($item['description'] ?? '') : '';
                    $img   = substr(ProductService::normalizeImageUrl($item['image_url'] ?? $item['thumbnail'] ?? ''), 0, 500);
                    $price = max(0, floatval($item['price_tzs'] ?? $item['selling_price'] ?? $item['price'] ?? 0));
                    $slug  = substr(trim((string)($item['slug'] ?? '')), 0, 255);
                    $stmt->bind_param('ssssssds', $name, $itype, $brand, $cat, $desc, $img, $price, $slug);
                    if ($stmt->execute()) $imported++; else $skipped++;
                }
                $stmt->close();
                $conn->commit();
                setSetting('last_products_sync_timestamp', (string)time());
                logActivity($user_id, $username, 'Catalog JSON Import', "Imported $imported products via JSON");
                echo json_encode(['success' => true, 'message' => "Imported {$imported} products successfully. Skipped: {$skipped}.", 'imported' => $imported, 'skipped' => $skipped]);
                exit();

            default:
                echo json_encode(['success' => false, 'message' => 'Invalid action']);
                exit();
        }
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        exit();
    }
}

$page_title = 'Equipment Catalog';
$breadcrumbs = ['Dashboard' => '../dashboard/', 'Products' => null];

ob_start();
?>

<style>
    .product-grid {
        display: grid;
        grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
        gap: 24px;
        margin-bottom: 100px;
    }
    .product-card {
        background: var(--card-bg);
        border: 1px solid var(--border-color);
        border-radius: 24px;
        padding: 20px;
        transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
        display: flex;
        flex-direction: column;
        position: relative;
    }
    .product-card:hover {
        transform: translateY(-8px);
        border-color: var(--brand-orange);
        box-shadow: 0 12px 30px rgba(252, 91, 0, 0.1);
    }
    .product-card.selected {
        border: 2px solid var(--brand-orange);
        background: rgba(252, 91, 0, 0.03);
    }
    .product-img-wrap {
        width: 100%;
        aspect-ratio: 1;
        border-radius: 16px;
        overflow: hidden;
        background: #f8fafc;
        margin-bottom: 16px;
        display: flex;
        align-items: center;
        justify-content: center;
        border: 1px solid #f1f5f9;
    }
    .product-img-wrap img {
        width: 100%;
        height: 100%;
        object-fit: cover;
    }
    .product-name {
        font-family: 'Outfit', sans-serif;
        font-size: 1.15rem;
        font-weight: 700;
        margin-bottom: 8px;
        color: var(--brand-navy);
        line-height: 1.3;
    }
    .price-tag {
        font-size: 1.3rem;
        font-weight: 800;
        color: var(--brand-orange);
    }
    .selection-bar {
        position: fixed;
        bottom: 20px;
        left: 50%;
        transform: translateX(-50%);
        width: 90%;
        max-width: 800px;
        background: rgba(15, 23, 42, 0.9);
        backdrop-filter: blur(12px);
        border-radius: 24px;
        padding: 16px 30px;
        display: none;
        justify-content: space-between;
        align-items: center;
        box-shadow: 0 10px 40px rgba(0,0,0,0.3);
        z-index: 1000;
        border: 1px solid rgba(255,255,255,0.1);
        animation: slideUp 0.4s cubic-bezier(0.4, 0, 0.2, 1);
    }
    @keyframes slideUp {
        from { transform: translate(-50%, 100px); opacity: 0; }
        to { transform: translate(-50%, 0); opacity: 1; }
    }
    .selection-info { color: white; }
    .selection-info h4 { margin: 0; font-size: 0.9rem; text-transform: uppercase; letter-spacing: 1px; color: #94a3b8; }
    .selection-info p { margin: 4px 0 0; font-size: 1.4rem; font-weight: 800; color: var(--brand-orange); }
    
    .btn-select {
        background: #f1f5f9;
        color: #475569;
        border: none;
        padding: 8px 16px;
        border-radius: 12px;
        font-weight: 700;
        font-size: 0.85rem;
        transition: 0.2s;
    }
    .btn-select.active {
        background: var(--brand-orange);
        color: white;
    }
    .quick-view-btn {
        position: absolute;
        top: 30px;
        right: 30px;
        background: white;
        width: 36px;
        height: 36px;
        border-radius: 10px;
        display: flex;
        align-items: center;
        justify-content: center;
        box-shadow: 0 4px 12px rgba(0,0,0,0.1);
        color: var(--brand-navy);
        cursor: pointer;
        opacity: 0;
        transition: 0.3s;
    }
    .product-card:hover .quick-view-btn { opacity: 1; transform: scale(1.1); }
    .deep-link-btn {
        position: absolute;
        top: 30px;
        left: 30px;
        background: white;
        width: 36px;
        height: 36px;
        border-radius: 10px;
        display: flex;
        align-items: center;
        justify-content: center;
        box-shadow: 0 4px 12px rgba(0,0,0,0.1);
        color: var(--brand-orange);
        cursor: pointer;
        opacity: 0;
        transition: 0.3s;
        text-decoration: none;
        z-index: 10;
    }
    .product-card:hover .deep-link-btn { opacity: 1; transform: scale(1.1); }
    .edit-btn {
        position: absolute;
        top: 30px;
        right: 76px;
        background: white;
        width: 36px;
        height: 36px;
        border-radius: 10px;
        display: flex;
        align-items: center;
        justify-content: center;
        box-shadow: 0 4px 12px rgba(0,0,0,0.1);
        color: #0078D4;
        cursor: pointer;
        opacity: 0;
        transition: 0.3s;
        z-index: 10;
    }
    .product-card:hover .edit-btn { opacity: 1; transform: scale(1.1); }
    .delete-btn {
        position: absolute;
        top: 30px;
        right: 122px;
        background: white;
        width: 36px;
        height: 36px;
        border-radius: 10px;
        display: flex;
        align-items: center;
        justify-content: center;
        box-shadow: 0 4px 12px rgba(0,0,0,0.1);
        color: #d9534f;
        cursor: pointer;
        opacity: 0;
        transition: 0.3s;
        z-index: 10;
    }
    .product-card:hover .delete-btn { opacity: 1; transform: scale(1.1); }
    .pagination-btn {
        background: var(--card-bg);
        border: 1px solid var(--border-color);
        color: var(--brand-navy);
        padding: 8px 16px;
        border-radius: 12px;
        font-weight: 700;
        font-size: 0.9rem;
        cursor: pointer;
        transition: all 0.3s ease;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 6px;
    }
    .pagination-btn:hover:not(:disabled) {
        border-color: var(--brand-orange);
        color: var(--brand-orange);
        transform: translateY(-2px);
        box-shadow: 0 4px 12px rgba(252, 91, 0, 0.08);
    }
    .pagination-btn.active {
        background: var(--brand-orange);
        border-color: var(--brand-orange);
        color: white;
    }
    .pagination-btn:disabled {
        opacity: 0.5;
        cursor: not-allowed;
    }
</style>

<div class="mb-24 d-flex justify-content-between align-items-center">
    <div>
        <h1 class="h3 mb-0">Equipment Catalog</h1>
        <p class="text-muted small mb-0">Select one or multiple items to create a custom installment plan.</p>
    </div>
    <div class="d-flex gap-12">
        <div class="search-box" style="width: 300px;">
            <i class="fas fa-search"></i>
            <input type="text" id="catalogSearch" class="form-control" placeholder="Search products..." onkeyup="filterCatalog()">
        </div>
        <?php if (hasPermission('manage_settings')): ?>
        <button class="btn btn-success" onclick="openAddProductModal()" style="background: #28a745; border: none; border-radius: 12px; font-weight: 700; color: white; display: inline-flex; align-items: center; gap: 8px; padding: 10px 18px;">
            <i class="fas fa-plus"></i> Add Product
        </button>
        <button class="btn btn-danger" onclick="bulkDeleteSelected()" style="background: rgba(239, 68, 68, 0.1); border: 1px solid rgba(239, 68, 68, 0.3); border-radius: 12px; font-weight: 700; color: #ef4444; display: inline-flex; align-items: center; gap: 8px; padding: 10px 18px;">
            <i class="fas fa-trash"></i> Bulk Delete
        </button>
        <button class="btn btn-warning" onclick="resetEmptyCatalog()" style="background: rgba(245, 158, 11, 0.1); border: 1px solid rgba(245, 158, 11, 0.3); border-radius: 12px; font-weight: 700; color: #f59e0b; display: inline-flex; align-items: center; gap: 8px; padding: 10px 18px;">
            <i class="fas fa-exclamation-triangle"></i> Reset Empty
        </button>
        <button class="btn btn-info" onclick="openImportJsonModal()" style="background: rgba(14,165,233,0.1); border: 1px solid rgba(14,165,233,0.3); border-radius: 12px; font-weight: 700; color: #0ea5e9; display: inline-flex; align-items: center; gap: 8px; padding: 10px 18px;" title="Import products from JSON when API is unavailable">
            <i class="fas fa-file-import"></i> Import JSON
        </button>
        <button class="btn btn-primary" onclick="syncCatalog()" id="syncBtn" style="border-radius:12px;font-weight:700;display:inline-flex;align-items:center;gap:8px;padding:10px 18px;">
            <i class="fas fa-sync" id="syncIcon"></i> <span id="syncBtnLabel">Sync</span>
            <span id="apiStatusDot" style="width:8px;height:8px;border-radius:50%;background:#94a3b8;display:inline-block;" title="Checking API..."></span>
        </button>
        <?php endif; ?>
    </div>
</div>

<div id="productGrid" class="product-grid">
    <!-- Loaded via JS -->
</div>

<!-- Pagination Controls -->
<div id="paginationControls" class="d-flex justify-content-center align-items-center gap-8 mt-24 mb-48" style="flex-wrap: wrap;">
    <!-- Loaded via JS -->
</div>

<!-- Selection Floating Bar -->
<div id="selectionBar" class="selection-bar">
    <div class="selection-info">
        <h4 id="selectedCount">0 Items Selected</h4>
        <p id="totalPrice">0 TZS</p>
    </div>
    <div class="d-flex gap-12 align-items-center">
        <button class="btn btn-link text-white text-decoration-none" onclick="clearSelection()" style="font-weight: 600;">Clear</button>
        <button class="btn btn-primary btn-lg px-4" onclick="proceedToInstallment()" style="border-radius: 16px; font-weight: 800; background: var(--brand-orange); border: none;">
            Proceed to Plan <i class="fas fa-chevron-right ms-2"></i>
        </button>
    </div>
</div>

<script>
    const isAdmin = <?php echo hasPermission('manage_settings') ? 'true' : 'false'; ?>;
    let allProducts = [];
    let filteredProducts = [];
    let selectedIds = new Set();
    let currentCurrency = 'TZS';
    let currentPage = 1;
    const itemsPerPage = 6;

    function escHtml(v) {
        return String(v ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    $(document).ready(function() {
        loadCatalog();
    });

    function loadCatalog() {
        const grid = $('#productGrid');
        grid.html('<div style="grid-column:1/-1;text-align:center;padding:60px;color:#94a3b8;"><i class="fas fa-spinner fa-spin fa-2x"></i><p style="margin-top:12px;">Loading catalog...</p></div>');
        $.getJSON('?action=getProducts')
            .done(function(r) {
                if (r.success) {
                    allProducts = r.data || [];
                    filteredProducts = [...allProducts];
                    currentCurrency = r.currency || 'TZS';
                    currentPage = 1;
                    renderCatalogPage();
                } else {
                    grid.html('<div style="grid-column:1/-1;text-align:center;padding:60px;color:#ef4444;"><i class="fas fa-exclamation-circle fa-2x"></i><p style="margin-top:12px;">Failed to load products: ' + escHtml(r.message || 'Unknown error') + '</p></div>');
                }
            })
            .fail(function(xhr) {
                grid.html('<div style="grid-column:1/-1;text-align:center;padding:60px;color:#ef4444;"><i class="fas fa-wifi fa-2x"></i><p style="margin-top:12px;">Network error loading catalog. Please refresh.</p></div>');
            });
    }

    function renderCatalogPage() {
        const grid = $('#productGrid');
        grid.empty();
        
        if (filteredProducts.length === 0) {
            const query = $('#catalogSearch').val().trim();
            if (allProducts.length === 0) {
                // Catalog is completely empty
                const syncBtn = isAdmin
                    ? `<button class="btn btn-primary" onclick="syncCatalog()" style="margin-top:16px;border-radius:12px;font-weight:700;"><i class="fas fa-sync"></i> Sync from AK23 Studio</button>
                       <button class="btn btn-success" onclick="openAddProductModal()" style="margin-top:16px;margin-left:8px;border-radius:12px;font-weight:700;"><i class="fas fa-plus"></i> Add Manually</button>`
                    : '';
                grid.html(`<div style="grid-column:1/-1;text-align:center;padding:60px;color:#64748b;">
                    <i class="fas fa-box-open fa-3x" style="margin-bottom:16px;display:block;"></i>
                    <p style="font-size:1.1rem;font-weight:600;margin-bottom:4px;">No products in the catalog yet</p>
                    <p style="font-size:0.9rem;">Use Sync to pull from the AK23 Studio catalog, or add products manually.</p>
                    ${syncBtn}
                </div>`);
            } else {
                grid.html(`<div style="grid-column:1/-1;text-align:center;padding:60px;color:#64748b;">
                    <i class="fas fa-search fa-3x" style="margin-bottom:16px;display:block;"></i>
                    <p>No products match "<strong>${escHtml(query)}</strong>".</p>
                    <button class="btn btn-secondary" onclick="$('#catalogSearch').val('');filterCatalog();" style="margin-top:12px;border-radius:10px;">Clear Search</button>
                </div>`);
            }
            $('#paginationControls').empty();
            return;
        }

        // Calculate pages
        const totalPages = Math.ceil(filteredProducts.length / itemsPerPage);
        if (currentPage > totalPages) currentPage = totalPages;
        if (currentPage < 1) currentPage = 1;

        const startIndex = (currentPage - 1) * itemsPerPage;
        const endIndex = Math.min(startIndex + itemsPerPage, filteredProducts.length);
        const pageItems = filteredProducts.slice(startIndex, endIndex);

        pageItems.forEach(p => {
            const pid = Number(p.product_id) || 0;
            const isSelected = selectedIds.has(String(pid));
            const safeImg = escHtml(p.image_url || '../../assets/img/placeholder.svg');
            const safeName = escHtml(p.product_name || '');
            const safeCat = escHtml(p.category || '');
            const safeSlug = p.slug ? encodeURIComponent(p.slug) : '';
            grid.append(`
                <div class="product-card ${isSelected ? 'selected' : ''}" id="card_${pid}">
                    ${safeSlug ? `
                    <a class="deep-link-btn" href="https://ak23studiokits.com/products/${safeSlug}" target="_blank" rel="noopener noreferrer" title="View on Mother Domain" onclick="event.stopPropagation()">
                        <i class="fas fa-external-link-alt"></i>
                    </a>` : ''}
                    <div class="quick-view-btn" onclick="quickView(${pid}); event.stopPropagation();" title="Quick View">
                        <i class="fas fa-eye"></i>
                    </div>
                    ${isAdmin ? `
                    <div class="edit-btn" onclick="openEditProductModal(${pid}); event.stopPropagation();" title="Edit Product">
                        <i class="fas fa-edit"></i>
                    </div>
                    <div class="delete-btn" onclick="deleteProduct(${pid}); event.stopPropagation();" title="Delete Product">
                        <i class="fas fa-trash-alt"></i>
                    </div>
                    ` : ''}
                    <div class="product-img-wrap">
                        <img src="${safeImg}" alt="${safeName}" onerror="this.onerror=null;this.src='../../assets/img/placeholder.svg';">
                    </div>
                    <div style="font-size: 0.7rem; color: var(--text-muted); text-transform: uppercase; font-weight: 800; letter-spacing: 0.5px;">${safeCat}</div>
                    <h3 class="product-name">${safeName}</h3>
                    <div class="mt-auto pt-12 d-flex justify-content-between align-items-center" style="border-top: 1px solid #f1f5f9; padding-top: 15px;">
                        <div class="price-tag">${Number(p.selling_price).toLocaleString()} <small style="font-size: 0.7rem;">${escHtml(currentCurrency)}</small></div>
                        <button class="btn-select ${isSelected ? 'active' : ''}" onclick="toggleSelection(${pid}, this)">
                             ${isSelected ? '<i class="fas fa-check me-1"></i> Added' : 'Add to Plan'}
                        </button>
                    </div>
                </div>
            `);
        });

        renderPaginationControls(totalPages);
    }

    function renderPaginationControls(totalPages) {
        const controls = $('#paginationControls');
        controls.empty();

        if (totalPages <= 1) return;

        // Prev Button
        const prevDisabled = currentPage === 1 ? 'disabled' : '';
        controls.append(`
            <button class="pagination-btn" onclick="changePage(${currentPage - 1})" ${prevDisabled}>
                <i class="fas fa-chevron-left"></i> Prev
            </button>
        `);

        // Page Numbers
        for (let i = 1; i <= totalPages; i++) {
            const activeClass = currentPage === i ? 'active' : '';
            controls.append(`
                <button class="pagination-btn ${activeClass}" onclick="changePage(${i})">
                    ${i}
                </button>
            `);
        }

        // Next Button
        const nextDisabled = currentPage === totalPages ? 'disabled' : '';
        controls.append(`
            <button class="pagination-btn" onclick="changePage(${currentPage + 1})" ${nextDisabled}>
                Next <i class="fas fa-chevron-right"></i>
            </button>
        `);
    }

    function changePage(page) {
        currentPage = page;
        renderCatalogPage();
        // Scroll to top of catalog section smoothly
        $('html, body').animate({
            scrollTop: $('#productGrid').offset().top - 120
        }, 400);
    }

    function toggleSelection(id, btn) {
        id = String(id);
        const card = $(`#card_${id}`);
        if (selectedIds.has(id)) {
            selectedIds.delete(id);
            $(btn).removeClass('active').html('Add to Plan');
            card.removeClass('selected');
        } else {
            selectedIds.add(id);
            $(btn).addClass('active').html('<i class="fas fa-check me-1"></i> Added');
            card.addClass('selected');
        }
        updateSelectionBar();
    }

    function updateSelectionBar() {
        const bar = $('#selectionBar');
        if (selectedIds.size > 0) {
            bar.css('display', 'flex');
            $('#selectedCount').text(`${selectedIds.size} ${selectedIds.size === 1 ? 'Item' : 'Items'} Selected`);
            
            let total = 0;
            selectedIds.forEach(id => {
                const p = allProducts.find(x => String(x.product_id) === id);
                if (p) total += Number(p.selling_price);
            });
            $('#totalPrice').text(`${total.toLocaleString()} ${currentCurrency}`);
        } else {
            bar.fadeOut();
        }
    }

    function clearSelection() {
        selectedIds.clear();
        $('.product-card').removeClass('selected');
        $('.btn-select').removeClass('active').html('Add to Plan');
        updateSelectionBar();
    }

    function proceedToInstallment() {
        if (selectedIds.size === 0) return;
        const ids = Array.from(selectedIds).join(',');
        window.location.href = `../installments/add.php?product_ids=${ids}`;
    }

    function quickView(id) {
        const p = allProducts.find(x => Number(x.product_id) === Number(id));
        if (!p) return;

        Swal.fire({
            title: escHtml(p.product_name),
            html: `
                <div style="text-align: left;">
                    <img src="${escHtml(p.image_url || '../../assets/img/placeholder.svg')}" onerror="this.onerror=null;this.src='../../assets/img/placeholder.svg';" style="width: 100%; border-radius: 12px; margin-bottom: 20px;">
                    <div style="font-size: 0.8rem; color: #64748b; text-transform: uppercase; font-weight: 800;">${escHtml(p.category || '')}</div>
                    <div style="font-size: 1.5rem; font-weight: 800; color: var(--brand-orange); margin: 10px 0;">${Number(p.selling_price).toLocaleString()} ${escHtml(currentCurrency)}</div>
                    <p style="color: #475569; line-height: 1.6; margin-bottom: 24px;">${escHtml(p.description || 'No detailed description available.')}</p>
                    ${p.slug ? `
                    <div style="margin-top: 24px;">
                        <a href="https://ak23studiokits.com/products/${encodeURIComponent(p.slug)}" target="_blank" rel="noopener noreferrer" class="btn btn-primary" style="display: flex; align-items: center; justify-content: center; gap: 8px; border-radius: 12px; padding: 12px; font-weight: 700; background: var(--brand-orange); border: none; color: white; text-decoration: none;">
                            <i class="fas fa-external-link-alt"></i> View Full Details on AK23 Studio
                        </a>
                    </div>
                    ` : ''}
                </div>
            `,
            showConfirmButton: false,
            showCloseButton: true,
            width: '600px',
            padding: '2rem'
        });
    }

    function filterCatalog() {
        const query = $('#catalogSearch').val().toLowerCase();
        filteredProducts = allProducts.filter(p => 
            p.product_name.toLowerCase().includes(query) || 
            p.category.toLowerCase().includes(query)
        );
        currentPage = 1;
        renderCatalogPage();
    }

    function openAddProductModal() {
        Swal.fire({
            title: 'Add New Equipment',
            html: `
                <form id="addProductForm" style="text-align: left; display: flex; flex-direction: column; gap: 16px; font-family: 'Outfit', sans-serif;">
                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px;">
                        <div>
                            <label style="font-weight: 700; color: var(--brand-navy); font-size: 0.85rem; margin-bottom: 6px; display: block;">Type</label>
                            <select name="type" class="form-control" style="border-radius: 12px; height: 46px; border: 1px solid #cbd5e1;">
                                <option value="product">Product</option>
                                <option value="bundle">Bundle</option>
                            </select>
                        </div>
                        <div>
                            <label style="font-weight: 700; color: var(--brand-navy); font-size: 0.85rem; margin-bottom: 6px; display: block;">Brand</label>
                            <input type="text" name="brand" placeholder="e.g. Focusrite" value="AK23" class="form-control" style="border-radius: 12px; height: 46px; border: 1px solid #cbd5e1;">
                        </div>
                    </div>
                    <div>
                        <label style="font-weight: 700; color: var(--brand-navy); font-size: 0.85rem; margin-bottom: 6px; display: block;">Product Name</label>
                        <input type="text" name="product_name" placeholder="e.g. Scarlett 2i2 4th Gen" class="form-control" style="border-radius: 12px; height: 46px; border: 1px solid #cbd5e1;" required>
                    </div>
                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px;">
                        <div>
                            <label style="font-weight: 700; color: var(--brand-navy); font-size: 0.85rem; margin-bottom: 6px; display: block;">Category</label>
                            <input type="text" name="category" placeholder="e.g. Audio Interfaces" value="Equipment" class="form-control" style="border-radius: 12px; height: 46px; border: 1px solid #cbd5e1;">
                        </div>
                        <div>
                            <label style="font-weight: 700; color: var(--brand-navy); font-size: 0.85rem; margin-bottom: 6px; display: block;">Selling Price (TZS)</label>
                            <input type="number" name="selling_price" placeholder="e.g. 500000" class="form-control" style="border-radius: 12px; height: 46px; border: 1px solid #cbd5e1;" required>
                        </div>
                    </div>
                    <div>
                        <label style="font-weight: 700; color: var(--brand-navy); font-size: 0.85rem; margin-bottom: 6px; display: block;">Image URL</label>
                        <input type="text" name="image_url" placeholder="https://..." class="form-control" style="border-radius: 12px; height: 46px; border: 1px solid #cbd5e1;">
                    </div>
                    <div>
                        <label style="font-weight: 700; color: var(--brand-navy); font-size: 0.85rem; margin-bottom: 6px; display: block;">Short Description</label>
                        <textarea name="description" rows="3" placeholder="Write a short summary..." class="form-control" style="border-radius: 12px; padding: 12px; border: 1px solid #cbd5e1; resize: none;"></textarea>
                    </div>
                </form>
            `,
            showCancelButton: true,
            confirmButtonText: '<i class="fas fa-plus mr-2"></i> Save Equipment',
            cancelButtonText: 'Cancel',
            confirmButtonColor: '#28a745',
            cancelButtonColor: '#6c757d',
            width: '600px',
            padding: '2rem',
            preConfirm: () => {
                const form = document.getElementById('addProductForm');
                const name = form.elements['product_name'].value.trim();
                const price = form.elements['selling_price'].value.trim();

                if (!name) {
                    Swal.showValidationMessage('Product name is required');
                    return false;
                }
                if (!price || parseFloat(price) <= 0) {
                    Swal.showValidationMessage('Valid selling price is required');
                    return false;
                }

                // Return serialized data
                return $(form).serialize();
            }
        }).then((result) => {
            if (result.isConfirmed) {
                Swal.fire({
                    title: 'Creating Equipment...',
                    allowOutsideClick: false,
                    didOpen: () => { Swal.showLoading(); }
                });

                $.post('?action=createProduct', result.value, function(r) {
                    Swal.close();
                    if (r.success) {
                        Swal.fire('Created!', r.message, 'success').then(() => loadCatalog());
                    } else {
                        Swal.fire('Error', r.message, 'error');
                    }
                }, 'json');
            }
        });
    }

    function openEditProductModal(id) {
        const p = allProducts.find(x => Number(x.product_id) === Number(id));
        if (!p) return;

        Swal.fire({
            title: 'Edit Equipment',
            html: `
                <form id="editProductForm" style="text-align: left; display: flex; flex-direction: column; gap: 16px; font-family: 'Outfit', sans-serif;">
                    <input type="hidden" name="product_id" value="${p.product_id}">
                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px;">
                        <div>
                            <label style="font-weight: 700; color: var(--brand-navy); font-size: 0.85rem; margin-bottom: 6px; display: block;">Type</label>
                            <select name="type" class="form-control" style="border-radius: 12px; height: 46px; border: 1px solid #cbd5e1;">
                                <option value="product" ${p.type === 'product' ? 'selected' : ''}>Product</option>
                                <option value="bundle" ${p.type === 'bundle' ? 'selected' : ''}>Bundle</option>
                            </select>
                        </div>
                        <div>
                            <label style="font-weight: 700; color: var(--brand-navy); font-size: 0.85rem; margin-bottom: 6px; display: block;">Brand</label>
                            <input type="text" name="brand" value="${escHtml(p.brand || 'AK23')}" class="form-control" style="border-radius: 12px; height: 46px; border: 1px solid #cbd5e1;">
                        </div>
                    </div>
                    <div>
                        <label style="font-weight: 700; color: var(--brand-navy); font-size: 0.85rem; margin-bottom: 6px; display: block;">Product Name</label>
                        <input type="text" name="product_name" value="${escHtml(p.product_name)}" class="form-control" style="border-radius: 12px; height: 46px; border: 1px solid #cbd5e1;" required>
                    </div>
                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px;">
                        <div>
                            <label style="font-weight: 700; color: var(--brand-navy); font-size: 0.85rem; margin-bottom: 6px; display: block;">Category</label>
                            <input type="text" name="category" value="${escHtml(p.category || 'Equipment')}" class="form-control" style="border-radius: 12px; height: 46px; border: 1px solid #cbd5e1;">
                        </div>
                        <div>
                            <label style="font-weight: 700; color: var(--brand-navy); font-size: 0.85rem; margin-bottom: 6px; display: block;">Selling Price (TZS)</label>
                            <input type="number" name="selling_price" value="${Number(p.selling_price) || 0}" class="form-control" style="border-radius: 12px; height: 46px; border: 1px solid #cbd5e1;" required>
                        </div>
                    </div>
                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px;">
                        <div>
                            <label style="font-weight: 700; color: var(--brand-navy); font-size: 0.85rem; margin-bottom: 6px; display: block;">Active Status</label>
                            <select name="is_active" class="form-control" style="border-radius: 12px; height: 46px; border: 1px solid #cbd5e1;">
                                <option value="1" ${p.is_active ? 'selected' : ''}>Active</option>
                                <option value="0" ${!p.is_active ? 'selected' : ''}>Inactive</option>
                            </select>
                        </div>
                        <div>
                            <label style="font-weight: 700; color: var(--brand-navy); font-size: 0.85rem; margin-bottom: 6px; display: block;">Stock Status</label>
                            <select name="is_in_stock" class="form-control" style="border-radius: 12px; height: 46px; border: 1px solid #cbd5e1;">
                                <option value="1" ${p.is_in_stock ? 'selected' : ''}>In Stock</option>
                                <option value="0" ${!p.is_in_stock ? 'selected' : ''}>Out of Stock</option>
                            </select>
                        </div>
                    </div>
                    <div>
                        <label style="font-weight: 700; color: var(--brand-navy); font-size: 0.85rem; margin-bottom: 6px; display: block;">Image URL</label>
                        <input type="text" name="image_url" value="${escHtml(p.image_url || '')}" class="form-control" style="border-radius: 12px; height: 46px; border: 1px solid #cbd5e1;">
                    </div>
                    <div>
                        <label style="font-weight: 700; color: var(--brand-navy); font-size: 0.85rem; margin-bottom: 6px; display: block;">Short Description</label>
                        <textarea name="description" rows="3" class="form-control" style="border-radius: 12px; padding: 12px; border: 1px solid #cbd5e1; resize: none;">${escHtml(p.description || '')}</textarea>
                    </div>
                </form>
            `,
            showCancelButton: true,
            confirmButtonText: '<i class="fas fa-save mr-2"></i> Update Equipment',
            cancelButtonText: 'Cancel',
            confirmButtonColor: '#0078D4',
            cancelButtonColor: '#6c757d',
            width: '600px',
            padding: '2rem',
            preConfirm: () => {
                const form = document.getElementById('editProductForm');
                const name = form.elements['product_name'].value.trim();
                const price = form.elements['selling_price'].value.trim();

                if (!name) {
                    Swal.showValidationMessage('Product name is required');
                    return false;
                }
                if (!price || parseFloat(price) <= 0) {
                    Swal.showValidationMessage('Valid selling price is required');
                    return false;
                }

                // Return serialized data
                return $(form).serialize();
            }
        }).then((result) => {
            if (result.isConfirmed) {
                Swal.fire({
                    title: 'Updating Equipment...',
                    allowOutsideClick: false,
                    didOpen: () => { Swal.showLoading(); }
                });

                $.post('?action=updateProduct', result.value, function(r) {
                    Swal.close();
                    if (r.success) {
                        Swal.fire('Updated!', r.message, 'success').then(() => loadCatalog());
                    } else {
                        Swal.fire('Error', r.message, 'error');
                    }
                }, 'json');
            }
        });
    }

    function deleteProduct(id) {
        const p = allProducts.find(x => Number(x.product_id) === Number(id));
        if (!p) return;

        Swal.fire({
            title: 'Delete Equipment?',
            text: `Are you sure you want to permanently delete "${p.product_name}"? This action cannot be undone.`,
            icon: 'warning',
            showCancelButton: true,
            confirmButtonText: '<i class="fas fa-trash-alt mr-2"></i> Yes, Delete',
            cancelButtonText: 'No, Cancel',
            confirmButtonColor: '#d9534f',
            cancelButtonColor: '#6c757d'
        }).then((result) => {
            if (result.isConfirmed) {
                Swal.fire({
                    title: 'Deleting Equipment...',
                    allowOutsideClick: false,
                    didOpen: () => { Swal.showLoading(); }
                });

                $.post('?action=deleteProduct', { product_id: id }, function(r) {
                    Swal.close();
                    if (r.success) {
                        Swal.fire('Deleted!', r.message, 'success').then(() => loadCatalog());
                    } else {
                        Swal.fire('Error', r.message, 'error');
                    }
                }, 'json');
            }
        });
    }

    function syncCatalog() {
        Swal.fire({
            title: 'Syncing from AK23 Studio...',
            html: 'Connecting to product catalog API. This may take a moment.',
            allowOutsideClick: false,
            didOpen: () => { Swal.showLoading(); }
        });
        $.ajax({
            url: '?action=syncFromMother',
            method: 'POST',
            dataType: 'json',
            timeout: 60000
        }).done(function(r) {
            Swal.close();
            if (r.success) {
                const total = (r.products || 0) + (r.bundles || 0);
                const warnings = (r.warnings && r.warnings.length > 0)
                    ? '<br><small style="color:#f59e0b;">⚠ ' + r.warnings.map(escHtml).join('<br>') + '</small>'
                    : '';
                if (total === 0) {
                    Swal.fire({
                        icon: 'warning',
                        title: 'Sync Complete — No Items Found',
                        html: 'The API returned 0 products. The catalog may be empty on the source, or the API is temporarily unavailable.' + warnings,
                    }).then(() => loadCatalog());
                } else {
                    Swal.fire({
                        icon: 'success',
                        title: 'Catalog Updated!',
                        html: escHtml(r.message) + warnings,
                    }).then(() => loadCatalog());
                }
            } else {
                Swal.fire({
                    icon: 'error',
                    title: 'Sync Failed',
                    html: '<b>' + escHtml(r.message || 'Could not reach product API.') + '</b><br><br>You can still add products manually using the <b>Add Product</b> button.',
                });
            }
        }).fail(function(xhr, status) {
            Swal.close();
            Swal.fire({
                icon: 'error',
                title: 'Connection Timeout',
                html: 'The sync request timed out. The remote API may be unreachable from this server.<br><br>You can still add products manually using the <b>Add Product</b> button.',
            });
        });
    }

    function openImportJsonModal() {
        Swal.fire({
            title: 'Import Catalog from JSON',
            html: `
                <div style="text-align:left; font-family:'Outfit', sans-serif;">
                    <div style="margin-bottom:12px;">
                        <label style="font-weight:700; font-size:0.85rem; display:block; margin-bottom:6px;">Default Item Type</label>
                        <select id="importItemType" class="form-control" style="border-radius:10px; height:42px;">
                            <option value="product">Product</option>
                            <option value="bundle">Bundle</option>
                        </select>
                    </div>
                    <div>
                        <label style="font-weight:700; font-size:0.85rem; display:block; margin-bottom:6px;">JSON Array or { "data": [...] }</label>
                        <textarea id="importJsonText" rows="8" class="form-control" style="border-radius:10px; font-family:monospace; font-size:12px;" placeholder='[{"name":"Item Name","selling_price":250000,"category":"Audio"}]'></textarea>
                    </div>
                </div>
            `,
            showCancelButton: true,
            confirmButtonText: '<i class="fas fa-file-import"></i> Import',
            confirmButtonColor: '#0ea5e9',
            width: '620px',
            preConfirm: () => {
                const json = document.getElementById('importJsonText').value.trim();
                const type = document.getElementById('importItemType').value;
                if (!json) {
                    Swal.showValidationMessage('Please paste valid JSON data');
                    return false;
                }
                return { json_data: json, item_type: type };
            }
        }).then((result) => {
            if (!result.isConfirmed) return;
            Swal.fire({ title: 'Importing...', allowOutsideClick: false, didOpen: () => Swal.showLoading() });
            $.post('?action=importFromJson', result.value, function(r) {
                Swal.close();
                if (r.success) {
                    Swal.fire('Imported!', r.message, 'success').then(() => loadCatalog());
                } else {
                    Swal.fire('Error', r.message || 'Import failed', 'error');
                }
            }, 'json').fail(() => {
                Swal.close();
                Swal.fire('Error', 'Request failed', 'error');
            });
        });
    }
    function bulkDeleteSelected() {
        if (selectedIds.size === 0) {
            Swal.fire('No Selection', 'Please select at least one product to delete.', 'info');
            return;
        }

        Swal.fire({
            title: 'Bulk Delete Equipment?',
            text: `Are you sure you want to permanently delete ${selectedIds.size} selected items? This action cannot be undone.`,
            icon: 'warning',
            showCancelButton: true,
            confirmButtonText: '<i class="fas fa-trash-alt mr-2"></i> Yes, Delete Selected',
            cancelButtonText: 'No, Cancel',
            confirmButtonColor: '#d9534f',
            cancelButtonColor: '#6c757d'
        }).then((result) => {
            if (result.isConfirmed) {
                Swal.fire({
                    title: 'Deleting Equipment...',
                    allowOutsideClick: false,
                    didOpen: () => { Swal.showLoading(); }
                });

                const ids = Array.from(selectedIds).join(',');
                $.post('?action=bulkDelete', { product_ids: ids }, function(r) {
                    Swal.close();
                    if (r.success) {
                        selectedIds.clear();
                        updateSelectionBar();
                        Swal.fire('Deleted!', r.message, 'success').then(() => loadCatalog());
                    } else {
                        Swal.fire('Error', r.message, 'error');
                    }
                }, 'json');
            }
        });
    }

    function resetEmptyCatalog() {
        Swal.fire({
            title: 'RESET CATALOG?',
            text: 'Are you absolutely sure you want to empty the ENTIRE catalog? All products will be permanently deleted! This action CANNOT be undone!',
            icon: 'error',
            showCancelButton: true,
            confirmButtonText: '<i class="fas fa-exclamation-triangle mr-2"></i> YES, EMPTY CATALOG',
            cancelButtonText: 'No, Cancel',
            confirmButtonColor: '#d9534f',
            cancelButtonColor: '#6c757d'
        }).then((result) => {
            if (result.isConfirmed) {
                Swal.fire({
                    title: 'Resetting Catalog...',
                    allowOutsideClick: false,
                    didOpen: () => { Swal.showLoading(); }
                });

                $.post('?action=resetEmpty', {}, function(r) {
                    Swal.close();
                    if (r.success) {
                        selectedIds.clear();
                        updateSelectionBar();
                        Swal.fire('Catalog Reset!', r.message, 'success').then(() => loadCatalog());
                    } else {
                        Swal.fire('Error', r.message, 'error');
                    }
                }, 'json');
            }
        });
    }
</script>

<?php
$content = ob_get_clean();
include CORE_PATH . 'layouts/admin.php';
?>
