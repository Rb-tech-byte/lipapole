<?php
/**
 * Product Module Service
 */

namespace Modules\Products;

use Core\Database;
use Core\Middleware\OwnershipValidator;
use Core\Helpers\ErrorHelper;

class ProductService {

    /**
     * Normalize and sanitize product image URLs:
     * - Allow only http(s) URLs or local assets/uploads relative paths
     * - Rewrite known expired Audio-Technica Magento cache URLs to working CDN URLs
     * - Resolve mother-domain relative `/uploads/...` and stale `http://localhost/studio/uploads/...` URLs
     * - Percent-encode unencoded brackets (`[` and `]`) in paths
     */
    public static function normalizeImageUrl(?string $url): string {
        $url = trim((string)$url);
        if ($url === '') {
            return '';
        }

        // Reject unsafe schemes (javascript:, data:, vbscript:, file:, etc.)
        if (preg_match('/^[a-zA-Z][a-zA-Z0-9+.-]*:/', $url) && !preg_match('#^https?://#i', $url)) {
            return '';
        }

        // Known expired Audio-Technica /media/catalog/product/cache/ URLs
        $knownReplacements = [
            'at2020_01a_1.png' => 'https://www.audio-technica.com/media/converted/resized/f58b029c513f90a808b472e4e0ce3726/1000x1000/catalog/product/a/t/at2020_01a1x.webp',
            'at2035_01a.png'   => 'https://m.media-amazon.com/images/I/71rCf-z8+aL._AC_SL1500_.jpg',
            'ath-m30x_01.png'  => 'https://www.audio-technica.com/media/converted/resized/40c77fda61feb6f67ba99d87a03ee0de/1000x1000/catalog/product/a/t/ath-m30x_011x.webp',
            'ath-m20x_01.png'  => 'https://www.audio-technica.com/media/converted/resized/e1188ee909ffa376b14b0d4b2feb4734/1000x1000/catalog/product/a/t/ath-m20x_011x.webp',
        ];
        if (stripos($url, 'audio-technica.com/media/catalog/product/cache/') !== false) {
            foreach ($knownReplacements as $needle => $replacement) {
                if (stripos($url, $needle) !== false) {
                    return $replacement;
                }
            }
        }

        $apiBase = rtrim((string)getSetting('ak23_api_base', 'https://ak23studiokits.com'), '/');
        if ($apiBase === '') {
            $apiBase = 'https://ak23studiokits.com';
        }

        // Fix dev-machine localhost/studio/uploads URLs
        if (preg_match('#^https?://localhost/studio(/uploads/.+)$#i', $url, $m)) {
            $url = $apiBase . $m[1];
        }

        // Resolve relative /uploads/... paths: use BASE_URL if file exists locally, otherwise mother domain
        if (preg_match('#^/?(uploads/.+)$#i', $url, $m)) {
            $relPath = $m[1];
            $localFile = ROOT_PATH . str_replace('/', DIRECTORY_SEPARATOR, $relPath);
            if (is_file($localFile)) {
                return BASE_URL . $relPath;
            }
            return $apiBase . '/' . $relPath;
        }

        // Encode raw brackets that break strict HTTP clients
        $url = str_replace(['[', ']'], ['%5B', '%5D'], $url);

        return $url;
    }

    /**
     * Synchronize products from the mother domain API.
     * Returns a result array with success status and counts.
     */
    public function syncFromMother(): array {
        require_once ROOT_PATH . 'core/Ak23ApiService.php';
        $api  = new \Ak23ApiService();
        $conn = getDBConnection();

        $insertedProducts = 0;
        $insertedBundles  = 0;
        $errors           = [];

        // ── 1. Sync Products ──────────────────────────────────────────────
        $pRes = $api->syncProducts();
        if (!$pRes['success']) {
            $errors[] = 'Products API: ' . ($pRes['message'] ?? 'Unknown error');
        } else {
            $products = $pRes['data']['data'] ?? $pRes['data']['products'] ?? $pRes['data'] ?? [];
            if (!is_array($products)) $products = [];

            if (!empty($products)) {
                $stmt = $conn->prepare(
                    "INSERT INTO products
                        (product_name, type, brand, category, description, image_url,
                         selling_price, slug, is_active, is_in_stock, sync_source)
                     VALUES (?, 'product', ?, ?, ?, ?, ?, ?, 1, 1, 'mother_domain')
                     ON DUPLICATE KEY UPDATE
                         type          = 'product',
                         brand         = VALUES(brand),
                         category      = VALUES(category),
                         description   = VALUES(description),
                         image_url     = VALUES(image_url),
                         selling_price = VALUES(selling_price),
                         slug          = VALUES(slug),
                         is_active     = 1"
                );

                if (!$stmt) {
                    error_log('Products prepare failed: ' . $conn->error);
                    $errors[] = ErrorHelper::getFriendlyDatabaseError($conn->error, 'Products prepare failed.');
                } else {
                    $conn->begin_transaction();
                    try {
                        foreach ($products as $p) {
                            $name = substr(trim((string)($p['name'] ?? '')), 0, 255);
                            if ($name === '') continue;
                            $brand = substr(trim((string)($p['brand'] ?? 'AK23')), 0, 100);
                            $catRaw = $p['category']['name'] ?? ($p['category'] ?? 'Equipment');
                            if (is_array($catRaw)) $catRaw = $catRaw['name'] ?? 'Equipment';
                            $cat   = substr(trim((string)$catRaw), 0, 100);
                            $desc  = is_string($p['description'] ?? '') ? ($p['description'] ?? '') : '';
                            $img   = substr(self::normalizeImageUrl($p['image_url'] ?? ($p['thumbnail'] ?? '')), 0, 500);
                            $price = max(0, floatval($p['price_tzs'] ?? $p['price'] ?? 0));
                            $slug  = substr(trim((string)($p['slug'] ?? '')), 0, 255);

                            $stmt->bind_param('sssssds', $name, $brand, $cat, $desc, $img, $price, $slug);
                            if ($stmt->execute()) {
                                $insertedProducts++;
                            } else {
                                error_log('Insert product "' . $name . '": ' . $stmt->error);
                                $errors[] = 'Insert product "' . $name . '": ' . ErrorHelper::getFriendlyDatabaseError($stmt->error, 'Failed to insert.');
                            }
                        }
                        $conn->commit();
                    } catch (\Throwable $e) {
                        $conn->rollback();
                        $errors[] = 'Products sync error: ' . $e->getMessage();
                    } finally {
                        $stmt->close();
                    }
                }
            }
        }

        // ── 2. Sync Bundles ───────────────────────────────────────────────
        $bRes = $api->syncBundles();
        if (!$bRes['success']) {
            $errors[] = 'Bundles API: ' . ($bRes['message'] ?? 'Unknown error');
        } else {
            $bundles = $bRes['data']['data'] ?? $bRes['data']['bundles'] ?? $bRes['data'] ?? [];
            if (!is_array($bundles)) $bundles = [];

            if (!empty($bundles)) {
                $stmt_b = $conn->prepare(
                    "INSERT INTO products
                        (product_name, type, brand, category, description, image_url,
                         selling_price, slug, is_active, is_in_stock, sync_source)
                     VALUES (?, 'bundle', ?, ?, ?, ?, ?, ?, 1, 1, 'mother_domain')
                     ON DUPLICATE KEY UPDATE
                         type          = 'bundle',
                         brand         = VALUES(brand),
                         category      = VALUES(category),
                         description   = VALUES(description),
                         image_url     = VALUES(image_url),
                         selling_price = VALUES(selling_price),
                         slug          = VALUES(slug),
                         is_active     = 1"
                );

                if (!$stmt_b) {
                    error_log('Bundles prepare failed: ' . $conn->error);
                    $errors[] = ErrorHelper::getFriendlyDatabaseError($conn->error, 'Bundles prepare failed.');
                } else {
                    $conn->begin_transaction();
                    try {
                        foreach ($bundles as $b) {
                            $name = substr(trim((string)($b['name'] ?? $b['title'] ?? '')), 0, 255);
                            if ($name === '') continue;
                            $brand = substr(trim((string)($b['brand'] ?? 'AK23')), 0, 100);
                            $catRaw = $b['category']['name'] ?? ($b['category'] ?? 'Bundles');
                            if (is_array($catRaw)) $catRaw = $catRaw['name'] ?? 'Bundles';
                            $cat   = substr(trim((string)$catRaw), 0, 100);
                            $desc  = is_string($b['description'] ?? '') ? ($b['description'] ?? '') : '';
                            $img   = substr(self::normalizeImageUrl($b['image_url'] ?? ($b['thumbnail'] ?? '')), 0, 500);
                            $price = max(0, floatval($b['price_tzs'] ?? $b['price'] ?? 0));
                            $slug  = substr(trim((string)($b['slug'] ?? '')), 0, 255);

                            $stmt_b->bind_param('sssssds', $name, $brand, $cat, $desc, $img, $price, $slug);
                            if ($stmt_b->execute()) {
                                $insertedBundles++;
                            } else {
                                error_log('Insert bundle "' . $name . '": ' . $stmt_b->error);
                                $errors[] = 'Insert bundle "' . $name . '": ' . ErrorHelper::getFriendlyDatabaseError($stmt_b->error, 'Failed to insert.');
                            }
                        }
                        $conn->commit();
                    } catch (\Throwable $e) {
                        $conn->rollback();
                        $errors[] = 'Bundles sync error: ' . $e->getMessage();
                    } finally {
                        $stmt_b->close();
                    }
                }
            }
        }

        // Update sync timestamp only on at least partial success
        $total = $insertedProducts + $insertedBundles;
        if ($total > 0) {
            setSetting('last_products_sync_timestamp', (string)time());
        }

        if (!empty($errors) && $total === 0) {
            return [
                'success' => false,
                'message' => 'Sync failed: ' . implode('; ', $errors),
                'products' => 0,
                'bundles'  => 0,
            ];
        }

        $msg = "Synced {$insertedProducts} products and {$insertedBundles} bundles successfully.";
        if (!empty($errors)) {
            $msg .= ' Warnings: ' . implode('; ', $errors);
        }

        return [
            'success'  => true,
            'message'  => $msg,
            'products' => $insertedProducts,
            'bundles'  => $insertedBundles,
            'warnings' => $errors,
        ];
    }

    /**
     * Automatically sync from mother domain if the cache is stale (10 min).
     * This is a background check called on page load only.
     */
    public function autoSyncIfStale(): void {
        static $ran = false;
        if ($ran) return;
        $ran = true;

        $lastSync = (int)getSetting('last_products_sync_timestamp', 0);
        // Only auto-sync if it's been more than 10 minutes since last sync
        if ((time() - $lastSync) < 600) return;

        try {
            $result = $this->syncFromMother();
            if (!$result['success']) {
                error_log('Auto-sync failed: ' . $result['message']);
            }
        } catch (\Exception $e) {
            error_log('Auto-sync exception: ' . $e->getMessage());
        }
    }

    /**
     * Get all products from the local database.
     * Does NOT trigger a sync — sync happens via syncFromMother().
     */
    public function getProducts(bool $activeOnly = false): array {
        $db           = Database::getInstance();
        $isSuperAdmin = OwnershipValidator::isElevated();

        $sql    = "SELECT * FROM products" . ($activeOnly ? " WHERE is_active = 1" : "") . " ORDER BY display_order ASC, product_name ASC";
        $result = $db->query($sql);

        $products = [];
        while ($row = $result->fetch_assoc()) {
            $products[] = [
                'product_id'     => (int)$row['product_id'],
                'type'           => $row['type'] ?? 'product',
                'product_name'   => $row['product_name'],
                'brand'          => $row['brand'] ?? 'AK23',
                'category'       => $row['category'] ?? 'Equipment',
                'description'    => $row['description'] ?? '',
                'selling_price'  => (float)$row['selling_price'],
                'purchase_price' => $isSuperAdmin ? (float)$row['purchase_price'] : 0,
                'image_url'      => self::normalizeImageUrl($row['image_url'] ?? ''),
                'slug'           => $row['slug'] ?? '',
                'is_active'      => (bool)$row['is_active'],
                'is_in_stock'    => (bool)$row['is_in_stock'],
                'color_code'     => $row['color_code'] ?? '#0078D4',
            ];
        }
        return $products;
    }

    /**
     * Get a single product by ID (local data only, no remote API call).
     */
    public function getProduct(int $id, bool $activeOnly = false): ?array {
        $db  = Database::getInstance();
        $sql = "SELECT * FROM products WHERE product_id = ?" . ($activeOnly ? " AND is_active = 1" : "");
        $res = $db->query($sql, [$id], "i");
        $row = $res->fetch_assoc();
        if (!$row) return null;

        return [
            'product_id'    => (int)$row['product_id'],
            'type'          => $row['type'] ?? 'product',
            'product_name'  => $row['product_name'],
            'brand'         => $row['brand'] ?? 'AK23',
            'category'      => $row['category'] ?? 'Equipment',
            'description'   => $row['description'] ?? '',
            'full_description' => $row['description'] ?? '',
            'image_url'     => self::normalizeImageUrl($row['image_url'] ?? ''),
            'gallery'       => [],
            'selling_price' => (float)$row['selling_price'],
            'is_active'     => (bool)$row['is_active'],
            'is_in_stock'   => (bool)$row['is_in_stock'],
            'slug'          => $row['slug'] ?? '',
            'specs'         => [],
            'features'      => [],
            'rating_average' => 0,
            'includes'      => [],
        ];
    }

    /**
     * Create a new product (manually).
     */
    public function createProduct(array $data): bool {
        $db  = Database::getInstance();
        $sql = "INSERT INTO products
                    (product_name, brand, category, description, selling_price,
                     image_url, is_active, is_in_stock, type)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)";
        $img = self::normalizeImageUrl($data['image_url'] ?? '');
        $res = $db->query($sql, [
            $data['product_name'],
            $data['brand']        ?? 'AK23',
            $data['category']     ?? 'Equipment',
            $data['description']  ?? '',
            (float)$data['selling_price'],
            $img,
            (int)($data['is_active']   ?? 1),
            (int)($data['is_in_stock'] ?? 1),
            in_array($data['type'] ?? 'product', ['product', 'bundle'], true) ? $data['type'] : 'product',
        ], "ssssdsiis");
        return $res !== false;
    }

    /**
     * Update an existing product.
     */
    public function updateProduct(int $id, array $data): bool {
        $db  = Database::getInstance();
        $sql = "UPDATE products
                SET product_name=?, brand=?, category=?, description=?,
                    selling_price=?, image_url=?, is_active=?, is_in_stock=?, type=?
                WHERE product_id=?";
        $img = self::normalizeImageUrl($data['image_url'] ?? '');
        $res = $db->query($sql, [
            $data['product_name'],
            $data['brand']        ?? 'AK23',
            $data['category']     ?? 'Equipment',
            $data['description']  ?? '',
            (float)$data['selling_price'],
            $img,
            (int)($data['is_active']   ?? 1),
            (int)($data['is_in_stock'] ?? 1),
            in_array($data['type'] ?? 'product', ['product', 'bundle'], true) ? $data['type'] : 'product',
            $id,
        ], "ssssdsiisi");
        return $res !== false;
    }

    /**
     * Delete a product, or soft-deactivate if referenced by plans or orders.
     */
    public function deleteProduct(int $id): bool {
        $db = Database::getInstance();
        $refPlan = $db->query("SELECT 1 FROM installment_plans WHERE product_id = ? LIMIT 1", [$id], "i");
        $refPlanProd = $db->query("SELECT 1 FROM installment_plan_products WHERE product_id = ? LIMIT 1", [$id], "i");
        $refOrder = $db->query("SELECT 1 FROM order_items WHERE product_id = ? LIMIT 1", [$id], "i");

        if (($refPlan && $refPlan->num_rows > 0) || ($refPlanProd && $refPlanProd->num_rows > 0) || ($refOrder && $refOrder->num_rows > 0)) {
            $res = $db->query("UPDATE products SET is_active = 0 WHERE product_id = ?", [$id], "i");
            return $res !== false;
        }

        $res = $db->query("DELETE FROM products WHERE product_id = ?", [$id], "i");
        return $res !== false;
    }
}
