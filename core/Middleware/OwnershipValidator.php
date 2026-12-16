<?php
/**
 * OwnershipValidator
 * Ensures customers can only access their own records.
 * Staff and admin can access records they are authorized for.
 */

namespace Core\Middleware;

use Core\Database;
use Core\Permissions;
use Core\Http\Response;

class OwnershipValidator {

    /**
     * Verify the current user owns the resource, or has elevated access.
     *
     * @param string $table       Table name
     * @param string $idColumn    Primary key column
     * @param int    $resourceId  Resource ID being accessed
     * @param string $ownerColumn Column representing ownership (default: user_id)
     * @return bool  True if allowed
     */
    public static function owns(string $table, string $idColumn, int $resourceId, string $ownerColumn = 'user_id'): bool {
        if (self::isElevated()) {
            return true;
        }
        if (empty($_SESSION['user_id'])) {
            return false;
        }

        $identPattern = '/^[a-zA-Z_][a-zA-Z0-9_]*(\.[a-zA-Z_][a-zA-Z0-9_]*)?$/';
        if (!preg_match($identPattern, $table) || !preg_match($identPattern, $idColumn) || !preg_match($identPattern, $ownerColumn)) {
            return false;
        }

        $db = Database::getInstance();
        $sql = "SELECT {$ownerColumn} FROM {$table} WHERE {$idColumn} = ? LIMIT 1";
        $res = $db->query($sql, [$resourceId], "i");

        if (!$res || $res->num_rows === 0) {
            return false;
        }

        $row = $res->fetch_assoc();
        return isset($row[$ownerColumn]) && (int)$row[$ownerColumn] === (int)$_SESSION['user_id'];
    }

    /**
     * Same as owns(), but aborts with JSON 403 on failure (for APIs).
     */
    public static function ownsOrFail(string $table, string $idColumn, int $resourceId, string $ownerColumn = 'user_id'): void {
        if (!self::owns($table, $idColumn, $resourceId, $ownerColumn)) {
            Response::forbidden('You do not have access to this resource.');
        }
    }

    /**
     * Assert ownership for a plan_id.
     */
    public static function ownsPlan(int $planId): bool {
        return self::owns('installment_plans', 'plan_id', $planId, 'user_id');
    }

    public static function ownsPlanOrFail(int $planId): void {
        self::ownsOrFail('installment_plans', 'plan_id', $planId, 'user_id');
    }

    /**
     * Assert ownership for a payment_id.
     */
    public static function ownsPayment(int $paymentId): bool {
        if (self::isElevated()) {
            return true;
        }
        if (empty($_SESSION['user_id'])) {
            return false;
        }
        $db = Database::getInstance();
        $res = $db->query(
            "SELECT ip.user_id AS plan_owner, ipp.paid_by
             FROM installment_plan_payments ipp
             LEFT JOIN installment_plans ip ON ip.plan_id = ipp.plan_id
             WHERE ipp.payment_id = ? LIMIT 1",
            [$paymentId],
            "i"
        );
        if (!$res || $res->num_rows === 0) {
            return false;
        }
        $row = $res->fetch_assoc();
        $uid = (int)$_SESSION['user_id'];
        return ((int)($row['plan_owner'] ?? 0) === $uid) || ((int)$row['paid_by'] === $uid);
    }

    public static function ownsPaymentOrFail(int $paymentId): void {
        if (!self::ownsPayment($paymentId)) {
            Response::forbidden('You do not have access to this resource.');
        }
    }

    /**
     * Check if the current user is elevated (staff or admin).
     */
    public static function isElevated(): bool {
        if (empty($_SESSION['role'])) {
            return false;
        }
        return in_array($_SESSION['role'], [Permissions::ROLE_STAFF, Permissions::ROLE_ADMIN], true);
    }

    /**
     * Check if the current user is an admin.
     */
    public static function isAdmin(): bool {
        return !empty($_SESSION['role']) && $_SESSION['role'] === Permissions::ROLE_ADMIN;
    }

    /**
     * Check if the current user is staff.
     */
    public static function isStaff(): bool {
        return !empty($_SESSION['role']) && $_SESSION['role'] === Permissions::ROLE_STAFF;
    }

    /**
     * Check if the current user is a customer.
     */
    public static function isCustomer(): bool {
        return !empty($_SESSION['role']) && $_SESSION['role'] === Permissions::ROLE_CUSTOMER;
    }

    /**
     * Build a SQL WHERE clause that scopes queries to the current user
     * unless the user is elevated (staff/admin).
     *
     * @param string $ownerColumn Default 'user_id'
     * @return string SQL fragment like " AND user_id = 5" or ""
     */
    public static function scopeWhere(string $ownerColumn = 'user_id'): string {
        if (self::isElevated()) {
            return '';
        }
        if (empty($_SESSION['user_id'])) {
            return ' AND 1 = 0';
        }
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*(\.[a-zA-Z_][a-zA-Z0-9_]*)?$/', $ownerColumn)) {
            return ' AND 1 = 0';
        }
        $uid = (int)$_SESSION['user_id'];
        return " AND {$ownerColumn} = {$uid}";
    }

    /**
     * Same as scopeWhere but with prepared statement placeholder.
     * Returns ['sql' => ' AND user_id = ?', 'params' => [5], 'types' => 'i']
     */
    public static function scopePrepared(string $ownerColumn = 'user_id'): array {
        if (self::isElevated()) {
            return ['sql' => '', 'params' => [], 'types' => ''];
        }
        if (empty($_SESSION['user_id']) || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*(\.[a-zA-Z_][a-zA-Z0-9_]*)?$/', $ownerColumn)) {
            return ['sql' => ' AND 1 = 0', 'params' => [], 'types' => ''];
        }
        return [
            'sql'    => " AND {$ownerColumn} = ?",
            'params' => [(int)$_SESSION['user_id']],
            'types'  => 'i',
        ];
    }
}
