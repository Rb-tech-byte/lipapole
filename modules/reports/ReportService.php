<?php
/**
 * Report Module Service
 */

namespace Modules\Reports;

use Core\Database;

class ReportService {
    /**
     * Get revenue report for the last 12 months
     */
    public function getRevenueReport($userId, $isElevated = false) {
        $db = Database::getInstance();
        $userId = (int)$userId;
        
        $sql = "SELECT month, SUM(count) AS count, SUM(revenue) AS revenue, SUM(profit) AS profit, SUM(unpaid) AS unpaid
                FROM (
                    SELECT DATE_FORMAT(p.start_date, '%Y-%m') AS month,
                           COUNT(*) AS count,
                           SUM(p.total_amount) AS revenue,
                           SUM(p.total_amount - COALESCE(pr.purchase_price, 0)) AS profit,
                           SUM(GREATEST(0, p.total_amount - COALESCE(pay.paid, 0))) AS unpaid
                    FROM installment_plans p
                    INNER JOIN users u ON p.user_id = u.user_id
                    LEFT JOIN products pr ON p.product_id = pr.product_id
                    LEFT JOIN (
                        SELECT plan_id, SUM(amount - COALESCE(refunded_amount, 0)) as paid 
                        FROM installment_plan_payments 
                        WHERE payment_status = 'paid' 
                        GROUP BY plan_id
                    ) pay ON p.plan_id = pay.plan_id
                    WHERE p.start_date >= DATE_SUB(CURDATE(), INTERVAL 12 MONTH)
                      AND p.plan_status NOT IN ('canceled', 'pending')
                    " . ($isElevated ? "" : " AND p.user_id = ?") . "
                    GROUP BY month
                ) AS combined
                GROUP BY month
                ORDER BY month ASC";
        
        $result = $isElevated ? $db->query($sql) : $db->query($sql, [$userId], "i");
        $data = [];
        while ($row = $result->fetch_assoc()) {
            $data[] = $row;
        }
        return $data;
    }
}
