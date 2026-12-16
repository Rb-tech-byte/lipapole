<?php
namespace Core\Helpers;

use Core\SelcomService;

class SelcomOrderHelper {
    public static function createInstallmentOrder(array $payment, array $buyer, string $baseUrl): array {
        $selcom = new SelcomService();
        $orderRef = (string)$payment['order_ref'];
        $planId = (int)$payment['plan_id'];
        $phone = $selcom->normalizePhone((string)($buyer['phone'] ?? ''));

        $create = $selcom->createOrderMinimal([
            'vendor' => $selcom->getVendor(),
            'order_id' => $orderRef,
            'buyer_email' => $buyer['email'] ?? 'customer@example.com',
            'buyer_name' => $buyer['name'] ?? 'Customer',
            'buyer_phone' => $phone,
            'amount' => number_format((float)$payment['amount'], 2, '.', ''),
            'currency' => 'TZS',
            'no_of_items' => 1,
            'redirect_url' => rtrim($baseUrl, '/') . '/modules/payments/callback.php?order_id=' . urlencode($orderRef) . '&plan_id=' . $planId,
            'cancel_url' => rtrim($baseUrl, '/') . '/modules/payments/callback.php?order_id=' . urlencode($orderRef) . '&plan_id=' . $planId . '&status=cancelled',
            'webhook' => rtrim($baseUrl, '/') . '/webhook/selcom.php'
        ]);

        return self::withWalletPush($selcom, $create, $orderRef, $phone);
    }

    private static function withWalletPush(SelcomService $selcom, array $create, string $orderRef, string $phone): array {
        if (empty($create['success'])) {
            return ['success' => false, 'create' => $create];
        }

        $wallet = ['success' => false, 'message' => 'No wallet push sent'];
        if ($phone !== '') {
            $transId = 'TXN-' . preg_replace('/[^A-Za-z0-9]/', '', $orderRef) . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
            $wallet = $selcom->walletPayment([
                'transid' => $transId,
                'order_id' => $orderRef,
                'msisdn' => $phone
            ]);
        }

        return [
            'success' => $phone !== '' ? !empty($wallet['success']) : true,
            'wallet_success' => !empty($wallet['success']),
            'order_created' => true,
            'order_id' => $orderRef,
            'create' => $create,
            'wallet' => $wallet
        ];
    }
}
