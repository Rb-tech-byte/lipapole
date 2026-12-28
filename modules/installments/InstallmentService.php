<?php
/**
 * Installment Module Service
 */

namespace Modules\Installments;

use Core\Database;
use Core\RBAC;
use Core\Middleware\OwnershipValidator;
use Core\Permissions;
use Core\SelcomService;
use Core\NotificationService;
use Core\Services\EmailService;
use Core\Helpers\ErrorHelper;

class InstallmentService {
    public const MAX_ACTIVE_PLANS = 3;
    private static ?bool $discountColumnsReady = null;

    /**
     * Ensure fixed-currency discount columns exist (safe/idempotent for live upgrades).
     * IMPORTANT: Always call BEFORE begin_transaction() because DDL implicitly commits.
     */
    public function ensureDiscountColumns(): bool {
        if (self::$discountColumnsReady !== null) {
            return self::$discountColumnsReady;
        }

        try {
            $conn = Database::getInstance()->getConnection();
            $planCols = [
                'original_amount' => "ALTER TABLE `installment_plans` ADD COLUMN `original_amount` decimal(12,2) DEFAULT NULL AFTER `total_amount`",
                'discount_amount' => "ALTER TABLE `installment_plans` ADD COLUMN `discount_amount` decimal(12,2) NOT NULL DEFAULT '0.00' AFTER `original_amount`",
                'plan_discount_amount' => "ALTER TABLE `installment_plans` ADD COLUMN `plan_discount_amount` decimal(12,2) NOT NULL DEFAULT '0.00' AFTER `discount_amount`",
                'discount_reason' => "ALTER TABLE `installment_plans` ADD COLUMN `discount_reason` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `plan_discount_amount`",
            ];
            $prodCols = [
                'unit_price' => "ALTER TABLE `installment_plan_products` ADD COLUMN `unit_price` decimal(12,2) DEFAULT NULL AFTER `quantity`",
                'discount_amount' => "ALTER TABLE `installment_plan_products` ADD COLUMN `discount_amount` decimal(12,2) NOT NULL DEFAULT '0.00' AFTER `unit_price`",
                'final_price' => "ALTER TABLE `installment_plan_products` ADD COLUMN `final_price` decimal(12,2) DEFAULT NULL AFTER `discount_amount`",
            ];

            $checkAndAdd = static function ($conn, string $table, array $columns): bool {
                $existing = [];
                $res = $conn->query("SHOW COLUMNS FROM `{$table}`");
                if (!$res) {
                    return false;
                }
                while ($row = $res->fetch_assoc()) {
                    $existing[$row['Field']] = true;
                }
                $res->free();

                foreach ($columns as $col => $ddl) {
                    if (!isset($existing[$col])) {
                        if (!$conn->query($ddl)) {
                            error_log("[InstallmentService] Failed adding {$table}.{$col}: " . $conn->error);
                            return false;
                        }
                    }
                }
                return true;
            };

            $okPlans = $checkAndAdd($conn, 'installment_plans', $planCols);
            $okProds = $checkAndAdd($conn, 'installment_plan_products', $prodCols);
            self::$discountColumnsReady = ($okPlans && $okProds);
        } catch (\Throwable $e) {
            error_log('[InstallmentService] ensureDiscountColumns error: ' . $e->getMessage());
            self::$discountColumnsReady = false;
        }

        return self::$discountColumnsReady;
    }

    /**
     * Compute plan pricing with optional fixed-currency per-product and plan-level discounts.
     */
    public function computePricing(array $products, array $productDiscounts = [], float $planDiscount = 0.0): array {
        $items = [];
        $originalAmount = 0.0;
        $productDiscountTotal = 0.0;

        foreach ($products as $p) {
            $pid = (int)($p['product_id'] ?? 0);
            $pname = (string)($p['product_name'] ?? ('Product #' . $pid));
            $unitPrice = round((float)($p['selling_price'] ?? 0), 2);

            $rawVal = $productDiscounts[$pid] ?? ($productDiscounts[(string)$pid] ?? 0.0);
            if ($rawVal === '' || $rawVal === null) {
                $rawDisc = 0.0;
            } elseif (is_numeric($rawVal)) {
                $rawDisc = (float)$rawVal;
            } else {
                return ['success' => false, 'message' => 'Invalid discount amount for ' . $pname];
            }

            if (!is_finite($rawDisc) || $rawDisc < 0) {
                return ['success' => false, 'message' => 'Product discount cannot be negative'];
            }

            $disc = round($rawDisc, 2);
            if ($disc > $unitPrice) {
                return ['success' => false, 'message' => 'Discount for ' . $pname . ' cannot exceed its price'];
            }

            $finalPrice = round($unitPrice - $disc, 2);
            $items[] = [
                'product_id' => $pid,
                'product_name' => $pname,
                'unit_price' => $unitPrice,
                'discount_amount' => $disc,
                'final_price' => $finalPrice,
            ];
            $originalAmount += $unitPrice;
            $productDiscountTotal += $disc;
        }

        $originalAmount = round($originalAmount, 2);
        $productDiscountTotal = round($productDiscountTotal, 2);

        if (!is_finite($planDiscount) || $planDiscount < 0) {
            return ['success' => false, 'message' => 'Plan discount cannot be negative'];
        }

        $planDiscount = round($planDiscount, 2);
        $totalDiscount = round($productDiscountTotal + $planDiscount, 2);
        $finalTotal = round($originalAmount - $totalDiscount, 2);

        if ($finalTotal < 1.0) {
            return ['success' => false, 'message' => 'Total discount is too high. Final agreed plan total must be at least 1.'];
        }

        return [
            'success' => true,
            'original_amount' => $originalAmount,
            'product_discount_total' => $productDiscountTotal,
            'plan_discount_amount' => $planDiscount,
            'discount_amount' => $totalDiscount,
            'final_total' => $finalTotal,
            'items' => $items,
        ];
    }

    /**
     * Count active/open installment plans for a user
     */
    public function getActivePlanCount($userId): int {
        $db = Database::getInstance();
        $sql = "SELECT COUNT(*) as active_count FROM installment_plans WHERE user_id = ? AND plan_status IN ('pending', 'active', 'near_expiry')";
        $res = $db->query($sql, [(int)$userId], "i");
        $row = $res ? $res->fetch_assoc() : null;

        return (int)($row['active_count'] ?? 0);
    }

    /**
     * Check if a user is eligible for a new installment plan
     */
    public function isEligible($userId) {
        return $this->getActivePlanCount($userId) < self::MAX_ACTIVE_PLANS;
    }

    /**
     * Calculate plan metrics (deposit, monthly, dates)
     */
    public function calculatePlanMetrics($productPrice) {
        $total = round((float)$productPrice, 2);
        $deposit = round($total * 0.30, 2);
        $monthly = round(($total - $deposit) / 3, 2);
        
        return [
            'total' => $total,
            'deposit' => $deposit,
            'monthly' => $monthly,
            'start_date' => date('Y-m-d'),
            'end_date' => date('Y-m-d', strtotime('+3 months'))
        ];
    }

    /**
     * Create a new installment plan (supports multiple products & admin fixed-currency discounts)
     */
    public function createPlan($data) {
        $db = Database::getInstance();
        $conn = $db->getConnection();
        
        $userId = (int)($data['user_id'] ?? 0);
        if ($userId <= 0) {
            return ['success' => false, 'message' => 'Please select a valid user account'];
        }
        $createdBy = (int)($data['created_by'] ?? $userId);
        $productIds = $data['product_ids'] ?? [];
        
        // Support legacy single product format
        if (isset($data['product_id']) && !empty($data['product_id'])) {
            $productIds = [$data['product_id']];
        }
        $productIds = array_values(array_unique(array_filter(array_map('intval', is_array($productIds) ? $productIds : []), fn($id) => $id > 0)));
        
        if (empty($productIds)) {
            return ['success' => false, 'message' => 'No products selected'];
        }
        
        // Fetch active, in-stock product details with prepared placeholders
        $placeholders = implode(',', array_fill(0, count($productIds), '?'));
        $types = str_repeat('i', count($productIds));
        $pStmt = $conn->prepare("SELECT product_id, product_name, selling_price FROM products WHERE product_id IN ($placeholders) AND is_active = 1 AND is_in_stock = 1 AND selling_price > 0");
        $pStmt->bind_param($types, ...$productIds);
        $pStmt->execute();
        $res = $pStmt->get_result();
        
        $products = [];
        $totalAmount = 0.0;
        while ($row = $res->fetch_assoc()) {
            $products[] = $row;
            $totalAmount += (float)$row['selling_price'];
        }
        $pStmt->close();
        
        if (count($products) !== count($productIds) || $totalAmount <= 0) {
            return ['success' => false, 'message' => 'One or more selected products are unavailable or inactive'];
        }

        // Enforce admin-only fixed fiat discounts server-side
        $canApplyDiscount = OwnershipValidator::isAdmin() || RBAC::hasPermission('view_dashboard_admin');
        $productDiscounts = [];
        $planDiscount = 0.0;
        $discountReason = null;
        if ($canApplyDiscount) {
            if (!empty($data['product_discounts']) && is_array($data['product_discounts'])) {
                foreach ($data['product_discounts'] as $pidKey => $val) {
                    $pidInt = (int)$pidKey;
                    if ($pidInt > 0 && $val !== '' && $val !== null) {
                        $productDiscounts[$pidInt] = (float)$val;
                    }
                }
            }
            if (isset($data['plan_discount']) && $data['plan_discount'] !== '' && $data['plan_discount'] !== null) {
                $planDiscount = (float)$data['plan_discount'];
            }
            $trimmedReason = trim((string)($data['discount_reason'] ?? ''));
            $discountReason = $trimmedReason !== '' ? substr($trimmedReason, 0, 255) : null;
        }

        $pricing = $this->computePricing($products, $productDiscounts, $planDiscount);
        if (!$pricing['success']) {
            return $pricing;
        }
        
        $primaryProduct = $products[0];
        $displayProductName = count($products) > 1
            ? substr($primaryProduct['product_name'], 0, 220) . ' (+' . (count($products) - 1) . ' more)'
            : substr($primaryProduct['product_name'], 0, 255);
        $metrics = $this->calculatePlanMetrics($pricing['final_total']);
        
        $method = $data['method'] ?? 'Offline Cash';
        $isSelcom = ($method === 'Selcom');
        $planStatus = 'pending';
        $paymentStatus = $isSelcom ? 'pending' : 'awaiting_verification';

        // Ensure discount columns exist BEFORE opening a transaction (DDL implicitly commits)
        $hasDiscountCols = $this->ensureDiscountColumns();

        $conn->begin_transaction();
        try {
            // Lock and verify target user exists and is active
            $lockStmt = $conn->prepare("SELECT user_id, is_active FROM users WHERE user_id = ? FOR UPDATE");
            $lockStmt->bind_param("i", $userId);
            $lockStmt->execute();
            $userRow = $lockStmt->get_result()->fetch_assoc();
            $lockStmt->close();

            if (!$userRow) {
                $conn->rollback();
                return ['success' => false, 'message' => 'Selected user account was not found.'];
            }
            if ((int)($userRow['is_active'] ?? 0) !== 1) {
                $conn->rollback();
                return ['success' => false, 'message' => 'Selected user account is inactive.'];
            }

            if (empty($data['bypass_limit']) && !OwnershipValidator::isElevated()) {
                $cntStmt = $conn->prepare("SELECT COUNT(*) AS active_count FROM installment_plans WHERE user_id = ? AND plan_status IN ('pending', 'active', 'near_expiry')");
                $cntStmt->bind_param("i", $userId);
                $cntStmt->execute();
                $cntRow = $cntStmt->get_result()->fetch_assoc();
                $cntStmt->close();

                if ((int)($cntRow['active_count'] ?? 0) >= self::MAX_ACTIVE_PLANS) {
                    $conn->rollback();
                    return [
                        'success' => false,
                        'message' => 'You have reached the maximum limit of ' . self::MAX_ACTIVE_PLANS . ' active installment plans. Please complete or settle one before starting a new plan.'
                    ];
                }
            }

            if ($hasDiscountCols) {
                $sql = "INSERT INTO installment_plans (user_id, product_id, product_name, total_amount, original_amount, discount_amount, plan_discount_amount, discount_reason, initial_deposit_percent, initial_deposit_amount, monthly_amount, start_date, end_date, plan_status, created_by) 
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, 30.00, ?, ?, ?, ?, ?, ?)";
                $stmt = $conn->prepare($sql);
                $stmt->bind_param(
                    "iisddddsddsssi",
                    $userId,
                    $primaryProduct['product_id'],
                    $displayProductName,
                    $metrics['total'],
                    $pricing['original_amount'],
                    $pricing['discount_amount'],
                    $pricing['plan_discount_amount'],
                    $discountReason,
                    $metrics['deposit'],
                    $metrics['monthly'],
                    $metrics['start_date'],
                    $metrics['end_date'],
                    $planStatus,
                    $createdBy
                );
            } else {
                $sql = "INSERT INTO installment_plans (user_id, product_id, product_name, total_amount, initial_deposit_percent, initial_deposit_amount, monthly_amount, start_date, end_date, plan_status, created_by) 
                        VALUES (?, ?, ?, ?, 30.00, ?, ?, ?, ?, ?, ?)";
                $stmt = $conn->prepare($sql);
                $stmt->bind_param("iisdddsssi", $userId, $primaryProduct['product_id'], $displayProductName, $metrics['total'], $metrics['deposit'], $metrics['monthly'], $metrics['start_date'], $metrics['end_date'], $planStatus, $createdBy);
            }
            
            if (!$stmt->execute()) {
                $err = $stmt->error;
                $stmt->close();
                throw new \Exception($err);
            }
            
            $planId = $conn->insert_id;
            $stmt->close();
            
            // Insert all product associations into junction table
            if ($hasDiscountCols) {
                $stmt_pp = $conn->prepare("INSERT INTO installment_plan_products (plan_id, product_id, quantity, unit_price, discount_amount, final_price) VALUES (?, ?, 1, ?, ?, ?)");
                foreach ($pricing['items'] as $item) {
                    $pid = (int)$item['product_id'];
                    $stmt_pp->bind_param("iiddd", $planId, $pid, $item['unit_price'], $item['discount_amount'], $item['final_price']);
                    $stmt_pp->execute();
                }
                $stmt_pp->close();
            } else {
                $stmt_pp = $conn->prepare("INSERT INTO installment_plan_products (plan_id, product_id, quantity) VALUES (?, ?, 1)");
                foreach ($products as $product) {
                    $pid = (int)$product['product_id'];
                    $stmt_pp->bind_param("ii", $planId, $pid);
                    $stmt_pp->execute();
                }
                $stmt_pp->close();
            }
            
            // For Offline Cash / Manual deposits, record awaiting_verification deposit row immediately.
            // For Selcom, make_payment.php?plan_id=X&deposit=1 initiates the real Selcom transaction (avoiding orphaned pending rows).
            if (!$isSelcom) {
                $sql_pay = "INSERT INTO installment_plan_payments (plan_id, amount, payment_method, payment_status, paid_by, is_deposit) VALUES (?, ?, ?, ?, ?, 1)";
                $stmt_pay = $conn->prepare($sql_pay);
                $stmt_pay->bind_param("idssi", $planId, $metrics['deposit'], $method, $paymentStatus, $createdBy);
                $stmt_pay->execute();
                $stmt_pay->close();
            }

            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollback();
            return ErrorHelper::logAndRespond($e, 'Installment Plan Creation');
        }
        
        // Post-commit notifications & email
        $userQuery = $conn->prepare("SELECT full_name, email FROM users WHERE user_id = ? LIMIT 1");
        $userQuery->bind_param("i", $userId);
        $userQuery->execute();
        $user = $userQuery->get_result()->fetch_assoc();
        $userQuery->close();

        NotificationService::createBusiness($userId, 'installment_started', 'New Installment Plan Started', 
            "Your installment plan for {$displayProductName} has been created successfully.", ['plan_id' => $planId]);
        
        if (!empty($user['email'])) {
            EmailService::sendInstallmentStartedEmail($user['email'], [
                'product_name' => $displayProductName,
                'total_amount' => $metrics['total'],
                'plan_id' => $planId,
                'duration_months' => 3
            ]);
        }
        
        return [
            'success' => true,
            'plan_id' => $planId,
            'original_amount' => $pricing['original_amount'],
            'discount_amount' => $pricing['discount_amount'],
            'total_amount' => $metrics['total'],
            'deposit_status' => $paymentStatus,
            'is_selcom' => $isSelcom,
            'redirect_to_payment' => $isSelcom,
            'payment_url' => '../payments/make_payment.php?plan_id=' . $planId . ($isSelcom ? '&deposit=1' : '')
        ];
    }
    
    /**
     * Get plans scoped to the current user (customer isolation).
     * Admins/Staff see all; customers see only their own.
     */
    public function getPlansForCurrentUser($filters = []) {
        $db = Database::getInstance();
        $sql = "SELECT p.*, pr.image_url 
                FROM installment_plans p
                LEFT JOIN products pr ON p.product_id = pr.product_id
                WHERE 1=1";
        $params = [];
        $types = '';

        if (!OwnershipValidator::isElevated()) {
            $sql .= " AND p.user_id = ?";
            $params[] = (int)$_SESSION['user_id'];
            $types .= 'i';
        }

        if (!empty($filters['status'])) {
            $sql .= " AND p.plan_status = ?";
            $params[] = $filters['status'];
            $types .= 's';
        }

        $sql .= " ORDER BY p.created_at DESC";
        $res = $db->query($sql, $params, $types);
        $plans = [];
        while ($row = $res->fetch_assoc()) {
            $plans[] = $row;
        }
        return $plans;
    }

    /**
     * Get a single plan with ownership enforcement.
     */
    public function getPlan($planId) {
        $db = Database::getInstance();
        $sql = "SELECT p.*, pr.image_url 
                FROM installment_plans p
                LEFT JOIN products pr ON p.product_id = pr.product_id
                WHERE p.plan_id = ?";
        $params = [$planId];
        $types = 'i';

        if (!OwnershipValidator::isElevated()) {
            $sql .= " AND p.user_id = ?";
            $params[] = (int)$_SESSION['user_id'];
            $types .= 'i';
        }

        $res = $db->query($sql, $params, $types);
        return $res->fetch_assoc();
    }

    /**
     * Cancel an installment plan with a 15% penalty
     * Business Rule: Penalty = 15% of initial deposit
     * Refund = Total Paid - Penalty
     */
    public function cancelPlan($planId, $reason = '', $cancelledBy = null) {
        $conn = Database::getInstance()->getConnection();
        $planId = (int)$planId;
        $conn->begin_transaction();
        
        try {
            $sql = "SELECT plan_id, initial_deposit_amount, total_amount, user_id, plan_status, product_name,
                           (SELECT COALESCE(SUM(amount - COALESCE(refunded_amount, 0)), 0) FROM installment_plan_payments WHERE plan_id = ? AND payment_status = 'paid') as paid_total 
                    FROM installment_plans WHERE plan_id = ?";
            $params = [$planId, $planId];
            $types = 'ii';

            if (!OwnershipValidator::isElevated()) {
                $sql .= " AND user_id = ?";
                $params[] = (int)($_SESSION['user_id'] ?? 0);
                $types .= 'i';
            }
            $sql .= " FOR UPDATE";

            $stmt = $conn->prepare($sql);
            $stmt->bind_param($types, ...$params);
            $stmt->execute();
            $plan = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            
            if (!$plan) {
                $conn->rollback();
                return ['success' => false, 'message' => 'Plan not found or access denied'];
            }
            
            if (in_array($plan['plan_status'], ['completed', 'canceled'], true)) {
                $conn->rollback();
                return ['success' => false, 'message' => 'Plan is already ' . $plan['plan_status'] . ' and cannot be cancelled'];
            }

            $penaltyRate = 0.15;
            $paid = round((float)($plan['paid_total'] ?? 0), 2);
            $rawPenalty = round((float)$plan['initial_deposit_amount'] * $penaltyRate, 2);
            $penalty = ($paid > 0) ? min($paid, $rawPenalty) : 0.0;
            $refund = max(0.0, round($paid - $penalty, 2));
            
            $cancelledById = (!empty($cancelledBy) && (int)$cancelledBy > 0)
                ? (int)$cancelledBy
                : (!empty($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null);
            
            $sql_upd = "UPDATE installment_plans 
                       SET plan_status = 'canceled', 
                           penalty_amount = ?, 
                           refunded_amount = ?, 
                           cancelled_at = NOW(),
                           cancelled_by = ?,
                           cancellation_reason = ?
                       WHERE plan_id = ?";
            $updStmt = $conn->prepare($sql_upd);
            $updStmt->bind_param("ddisi", $penalty, $refund, $cancelledById, $reason, $planId);
            $success = $updStmt->execute();
            $updStmt->close();
            if (!$success) {
                throw new \Exception('Failed to update plan status');
            }

            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollback();
            return ErrorHelper::logAndRespond($e, 'Installment Cancellation');
        }
        
        \Core\Services\ActivityLogService::logActivity(
            (int)($cancelledById ?? 0),
            $_SESSION['username'] ?? 'system',
            'Installment Cancelled',
            "Plan #{$planId} ({$plan['product_name']}) cancelled. Paid: $paid, Penalty: $penalty, Refund: $refund. Reason: $reason"
        );
        
        NotificationService::createBusiness($plan['user_id'], 'installment_cancelled', 'Installment Plan Cancelled', 
            "Your installment plan for {$plan['product_name']} has been cancelled. Refund amount: TZS " . number_format($refund), ['plan_id' => $planId]);
        
        $userQuery = $conn->prepare("SELECT email FROM users WHERE user_id = ? LIMIT 1");
        $userQuery->bind_param("i", $plan['user_id']);
        $userQuery->execute();
        $user = $userQuery->get_result()->fetch_assoc();
        $userQuery->close();
        if (!empty($user['email'])) {
            $safeProd = htmlspecialchars((string)$plan['product_name'], ENT_QUOTES, 'UTF-8');
            $emailBody = EmailService::buildGeneralTemplate("Installment Plan Cancelled", 
                "<p>Your installment plan for <strong>{$safeProd}</strong> has been cancelled.</p>" .
                "<ul><li><strong>Penalty:</strong> TZS " . number_format($penalty) . "</li>" .
                "<li><strong>Refund Amount:</strong> TZS " . number_format($refund) . "</li></ul>");
            EmailService::sendEmail($user['email'], "Installment Plan Cancelled: " . $plan['product_name'], $emailBody);
        }
        
        return [
            'success' => true,
            'penalty' => $penalty,
            'penalty_percentage' => '15%',
            'total_paid' => $paid,
            'refund_amount' => $refund,
            'message' => "Plan cancelled. Refund: TZS " . number_format($refund) . " (Penalty: TZS " . number_format($penalty) . ")"
        ];
    }
    
    /**
     * @deprecated Use NotificationService::createBusiness instead
     */
    private function createNotification($userId, $type, $title, $message, $planId) {
        NotificationService::createBusiness($userId, $type, $title, $message, ['plan_id' => $planId]);
    }

    /**
     * Change plan status to completed if fully paid
     */
    public function autoCompletePlan($planId) {
        $db = Database::getInstance();
        $conn = $db->getConnection();
        $planId = (int)$planId;
        
        $stmt = $conn->prepare("SELECT user_id, total_amount, plan_status FROM installment_plans WHERE plan_id = ?");
        $stmt->bind_param("i", $planId);
        $stmt->execute();
        $plan = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        
        if (!$plan || in_array($plan['plan_status'], ['completed', 'canceled'], true) || (float)$plan['total_amount'] <= 0) {
            return false;
        }
        
        $payStmt = $conn->prepare("SELECT COALESCE(SUM(amount - COALESCE(refunded_amount, 0)), 0) FROM installment_plan_payments WHERE plan_id = ? AND payment_status = 'paid'");
        $payStmt->bind_param("i", $planId);
        $payStmt->execute();
        $paid = 0.0;
        $payStmt->bind_result($paid);
        $payStmt->fetch();
        $payStmt->close();
        
        if (round((float)$paid, 2) >= round((float)$plan['total_amount'], 2) - 0.01) {
            $upd = $conn->prepare("UPDATE installment_plans SET plan_status = 'completed', completed_at = COALESCE(completed_at, NOW()) WHERE plan_id = ?");
            $upd->bind_param("i", $planId);
            $upd->execute();
            $upd->close();

            // Notify user
            $userStmt = $conn->prepare("SELECT user_id, email, full_name FROM users WHERE user_id = ? LIMIT 1");
            $userStmt->bind_param("i", $plan['user_id']);
            $userStmt->execute();
            $user = $userStmt->get_result()->fetch_assoc();
            $userStmt->close();
            
            if ($user) {
                NotificationService::createBusiness($user['user_id'], 'installment_completed', 'Installment Plan Completed', 
                    "Congratulations! Your installment plan #" . $planId . " has been fully paid and completed.", ['plan_id' => $planId]);
                
                if (!empty($user['email'])) {
                    $safeName = htmlspecialchars((string)($user['full_name'] ?? 'Customer'), ENT_QUOTES, 'UTF-8');
                    $emailBody = EmailService::buildGeneralTemplate("Installment Plan Completed", 
                        "<p>Congratulations <strong>{$safeName}</strong>,</p><p>Your installment plan <strong>#" . $planId . "</strong> has been fully paid and is now marked as completed.</p>");
                    EmailService::sendEmail($user['email'], "Congratulations! Your Installment Plan is Complete", $emailBody);
                }
            }
            return true;
        }
        return false;
    }

    /**
     * Update statuses for all active/pending plans based on deadlines and payments
     */
    public function updateStatuses() {
        $db = Database::getInstance();
        $conn = $db->getConnection();
        
        // 1. Mark as COMPLETED if fully paid (subquery join)
        $fullyPaidPlans = $conn->query("SELECT p.plan_id, p.user_id, p.product_name, u.email 
                                       FROM installment_plans p 
                                       JOIN users u ON u.user_id = p.user_id
                                       WHERE p.plan_status NOT IN ('completed', 'canceled', 'expired')
                                       AND p.total_amount <= (
                                         SELECT COALESCE(SUM(pp.amount), 0) 
                                         FROM installment_plan_payments pp 
                                         WHERE pp.plan_id = p.plan_id AND pp.payment_status = 'paid'
                                       )");
        $completed_count = 0;
        while ($p = $fullyPaidPlans->fetch_assoc()) {
            $this->autoCompletePlan($p['plan_id']);
            $completed_count++;
        }

        // 2. Mark as EXPIRED if past end_date and not completed/canceled
        $expiredPlans = $conn->query("SELECT p.plan_id, p.user_id, p.product_name, u.email 
                                     FROM installment_plans p 
                                     JOIN users u ON u.user_id = p.user_id
                                     WHERE plan_status NOT IN ('completed', 'canceled', 'expired') 
                                     AND end_date < CURRENT_DATE");
        $expired_count = 0;
        while ($p = $expiredPlans->fetch_assoc()) {
            $conn->query("UPDATE installment_plans SET plan_status = 'expired', expired_at = NOW() WHERE plan_id = " . (int)$p['plan_id']);
            NotificationService::createBusiness($p['user_id'], 'installment_expired', 'Installment Plan Expired', 
                "Your installment plan for {$p['product_name']} has expired.", ['plan_id' => $p['plan_id']]);
            
            if (!empty($p['email'])) {
                $safeProd = htmlspecialchars((string)$p['product_name'], ENT_QUOTES, 'UTF-8');
                $emailBody = EmailService::buildGeneralTemplate("Installment Plan Expired", 
                    "<p>Your installment plan for <strong>{$safeProd}</strong> has expired as the deadline has passed.</p>");
                EmailService::sendEmail($p['email'], "Action Required: Installment Plan Expired", $emailBody);
            }
            $expired_count++;
        }

        // 3. Mark as NEAR_EXPIRY if within 15 days of end_date
        $nearPlans = $conn->query("SELECT p.plan_id, p.user_id, p.product_name, u.email 
                                   FROM installment_plans p 
                                   JOIN users u ON u.user_id = p.user_id
                                   WHERE plan_status = 'active' 
                                   AND end_date BETWEEN CURRENT_DATE AND DATE_ADD(CURRENT_DATE, INTERVAL 15 DAY)");
        $near_count = 0;
        while ($p = $nearPlans->fetch_assoc()) {
            $conn->query("UPDATE installment_plans SET plan_status = 'near_expiry' WHERE plan_id = " . (int)$p['plan_id']);
            NotificationService::createBusiness($p['user_id'], 'installment_expiring', 'Installment Plan Expiring Soon', 
                "Your installment plan for {$p['product_name']} is expiring in less than 15 days.", ['plan_id' => $p['plan_id']]);
            
            if (!empty($p['email'])) {
                $safeProd = htmlspecialchars((string)$p['product_name'], ENT_QUOTES, 'UTF-8');
                $emailBody = EmailService::buildGeneralTemplate("Installment Plan Expiring Soon", 
                    "<p>Friendly reminder: Your installment plan for <strong>{$safeProd}</strong> is approaching its expiry date.</p>");
                EmailService::sendEmail($p['email'], "Reminder: Installment Plan Expiring Soon", $emailBody);
            }
            $near_count++;
        }

        return [
            'completed_updated' => $completed_count,
            'expired_updated' => $expired_count,
            'near_expiry_updated' => $near_count
        ];
    }
    /**
     * Update an existing installment plan details
     */
    public function updatePlanDetails($id, $data) {
        $conn = Database::getInstance()->getConnection();
        $id = (int)$id;
        
        $totalAmountVal = round((float)($data['total_amount'] ?? 0), 2);
        $initialDepositVal = round((float)($data['initial_deposit_amount'] ?? 0), 2);
        $monthlyAmountVal = round((float)($data['monthly_amount'] ?? 0), 2);
        $startDate = trim((string)($data['start_date'] ?? ''));
        $endDate = trim((string)($data['end_date'] ?? ''));

        if ($id <= 0) {
            return ['success' => false, 'message' => 'Invalid plan ID'];
        }
        if ($totalAmountVal <= 0 || $initialDepositVal < 0 || $monthlyAmountVal < 0 || $initialDepositVal > $totalAmountVal) {
            return ['success' => false, 'message' => 'Invalid financial amounts'];
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate) || $endDate < $startDate) {
            return ['success' => false, 'message' => 'Invalid start or end date'];
        }

        $validStatuses = ['pending', 'active', 'near_expiry', 'expired', 'completed', 'canceled'];
        $hasStatus = !empty($data['plan_status']);
        if ($hasStatus && !in_array($data['plan_status'], $validStatuses, true)) {
            return ['success' => false, 'message' => 'Invalid status value: ' . $data['plan_status']];
        }
        
        $sql = "UPDATE installment_plans SET total_amount = ?, initial_deposit_amount = ?, monthly_amount = ?, start_date = ?, end_date = ? 
                WHERE plan_id = ?";
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            return ErrorHelper::logAndRespond($conn->error, 'Installment Plan Update Prepare');
        }
        $stmt->bind_param("dddssi", $totalAmountVal, $initialDepositVal, $monthlyAmountVal, $startDate, $endDate, $id);
        $result = $stmt->execute();
        $stmtErr = $stmt->error;
        $stmt->close();

        if (!$result) {
            error_log('Installment update execute failed: ' . $stmtErr);
            return ['success' => false, 'message' => ErrorHelper::getFriendlyDatabaseError($stmtErr, 'Update failed.')];
        }

        if ($hasStatus) {
            $statusStmt = $conn->prepare("UPDATE installment_plans SET plan_status = ? WHERE plan_id = ?");
            if ($statusStmt) {
                $statusStmt->bind_param("si", $data['plan_status'], $id);
                if (!$statusStmt->execute()) {
                    $err = $statusStmt->error;
                    $statusStmt->close();
                    return ['success' => false, 'message' => ErrorHelper::getFriendlyDatabaseError($err, 'Status update failed.')];
                }
                $statusStmt->close();
            }

            if ($data['plan_status'] === 'active') {
                $ts = $conn->prepare("UPDATE installment_plans SET activated_at = COALESCE(activated_at, NOW()) WHERE plan_id = ?");
                $ts->bind_param("i", $id);
                $ts->execute();
                $ts->close();
            } elseif ($data['plan_status'] === 'completed') {
                $ts = $conn->prepare("UPDATE installment_plans SET completed_at = COALESCE(completed_at, NOW()) WHERE plan_id = ?");
                $ts->bind_param("i", $id);
                $ts->execute();
                $ts->close();
            } elseif ($data['plan_status'] === 'canceled') {
                $ts = $conn->prepare("UPDATE installment_plans SET cancelled_at = COALESCE(cancelled_at, NOW()) WHERE plan_id = ?");
                $ts->bind_param("i", $id);
                $ts->execute();
                $ts->close();
            } elseif ($data['plan_status'] === 'expired') {
                $ts = $conn->prepare("UPDATE installment_plans SET expired_at = COALESCE(expired_at, NOW()) WHERE plan_id = ?");
                $ts->bind_param("i", $id);
                $ts->execute();
                $ts->close();
            }
        }
        
        return ['success' => true, 'message' => 'Plan updated successfully'];
    }
}
