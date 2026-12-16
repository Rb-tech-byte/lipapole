<?php
/**
 * Dashboard Service
 */

namespace Core;

class DashboardService {
    /**
     * Get aggregate stats for the dashboard
     */
    public function getStats($userId, $isAdmin = false) {
        $db = Database::getInstance();
        $conn = $db->getConnection();
        
        $stats = [
            'users' => [
                'total' => 0,
                'admins' => 0,
                'customers' => 0
            ],
            'installments' => [
                'total_amount' => 0,
                'paid_amount' => 0,
                'active_plans' => 0
            ]
        ];

        if ($isAdmin) {
            // Admin stats
            $res = $db->query("SELECT COUNT(*) as total,
                                      SUM(CASE WHEN role = 'admin' THEN 1 ELSE 0 END) as admins,
                                      SUM(CASE WHEN role IN ('customer','user') THEN 1 ELSE 0 END) as customers
                               FROM users WHERE is_active = 1");
            if ($res && ($row = $res->fetch_assoc())) {
                $stats['users']['total'] = (int)$row['total'];
                $stats['users']['admins'] = (int)$row['admins'];
                $stats['users']['customers'] = (int)$row['customers'];
            }
            
            $res = $db->query("SELECT COUNT(CASE WHEN plan_status = 'active' THEN 1 END) as active_plans,
                                      COALESCE(SUM(CASE WHEN plan_status != 'canceled' THEN total_amount ELSE 0 END), 0) as total_amount
                               FROM installment_plans");
            if ($res && ($row = $res->fetch_assoc())) {
                $stats['installments']['active_plans'] = (int)$row['active_plans'];
                $stats['installments']['total_amount'] = (float)$row['total_amount'];
            }

            $res = $db->query("SELECT COALESCE(SUM(amount - COALESCE(refunded_amount, 0)), 0) as paid_amount FROM installment_plan_payments WHERE payment_status = 'paid'");
            if ($res && ($row = $res->fetch_assoc())) {
                $stats['installments']['paid_amount'] = (float)$row['paid_amount'];
            }
        } else {
            // User stats
            $res = $db->query("SELECT COUNT(CASE WHEN plan_status = 'active' THEN 1 END) as active_plans,
                                      COALESCE(SUM(CASE WHEN plan_status != 'canceled' THEN total_amount ELSE 0 END), 0) as total_amount
                               FROM installment_plans WHERE user_id = ?", [$userId], "i");
            if ($res && ($row = $res->fetch_assoc())) {
                $stats['installments']['active_plans'] = (int)$row['active_plans'];
                $stats['installments']['total_amount'] = (float)$row['total_amount'];
            }

            $res = $db->query("SELECT COALESCE(SUM(ipp.amount - COALESCE(ipp.refunded_amount, 0)), 0) as paid_amount
                               FROM installment_plan_payments ipp
                               JOIN installment_plans ip ON ip.plan_id = ipp.plan_id
                               WHERE ip.user_id = ? AND ipp.payment_status = 'paid'", [$userId], "i");
            if ($res && ($row = $res->fetch_assoc())) {
                $stats['installments']['paid_amount'] = (float)$row['paid_amount'];
            }
        }
        
        return $stats;
    }

    /**
     * Get counts for expired and expiring installments
     */
    public function getAlertCounts($userId, $isAdmin = false) {
        $db = Database::getInstance();
        
        $expiredSql = "SELECT COUNT(*) AS cnt FROM installment_plans WHERE (plan_status = 'expired' OR (plan_status IN ('active','near_expiry') AND end_date < CURDATE()))";
        $expiringSql = "SELECT COUNT(*) AS cnt FROM installment_plans WHERE (plan_status = 'near_expiry' OR (plan_status = 'active' AND end_date >= CURDATE() AND end_date <= DATE_ADD(CURDATE(), INTERVAL 30 DAY)))";
        
        if (!$isAdmin) {
            $expiredSql .= " AND user_id = " . (int)$userId;
            $expiringSql .= " AND user_id = " . (int)$userId;
        }
        
        $expRes = $db->query($expiredSql);
        $expiringRes = $db->query($expiringSql);
        return [
            'expired' => $expRes ? (int)($expRes->fetch_assoc()['cnt'] ?? 0) : 0,
            'expiring' => $expiringRes ? (int)($expiringRes->fetch_assoc()['cnt'] ?? 0) : 0
        ];
    }
}
