# Lipa Platform - Selcom Webhook Implementation Guide

## Overview

This document describes the complete **Hybrid Webhook + Polling** payment confirmation system for the Lipa platform. This is a production-ready, enterprise-grade implementation for processing Selcom Payment Gateway transactions.

## Architecture

```
User Payment Flow:
1. User initiates payment (Installment or Campaign)
2. System creates Selcom order with webhook URL (Base64 encoded)
3. User completes payment on Selcom page
4. Selcom sends webhook → Instant update (Primary)
5. Frontend polls status → UX feedback (Secondary)
6. Cron job polls pending → Safety net (Tertiary)
```

## File Structure

```
webhook/
├── selcom.php              # Main webhook endpoint (thin controller)
├── test.php                # Webhook testing utility
└── selcom_secure.php       # Secure variant (if needed)

core/
├── Services/
│   └── SelcomWebhookService.php   # Core webhook logic (700+ lines)
├── Helpers/
│   ├── SelcomOrderHelper.php      # Order creation helpers
│   └── SelcomPaymentHelper.php    # Payment management utilities
├── SelcomService.php              # Selcom API client

cron/
└── poll_pending_transactions.php  # Safety net polling (every 5 min)

database_webhook_upgrade.sql       # Complete database schema
```

## Database Schema

### Core Tables

#### 1. `selcom_transactions` - Transaction Master Record
```sql
- id (bigint, PK, auto)
- order_id (varchar 100, unique)          -- Selcom order reference
- transid (varchar 100)                   -- Selcom transaction ID
- reference (varchar 100)                 -- Merchant reference
- flow_type (enum: installment/campaign/order)
- amount (decimal 15,2)
- payment_status (enum: PENDING/COMPLETED/FAILED/CANCELLED/INPROGRESS/REFUNDED)
- channel (varchar 50)                  -- Payment channel (TigoPesa/MPesa/etc)
- phone (varchar 20)                    -- Customer phone
- result/resultcode (gateway response)
- raw_payload (json)                   -- Complete webhook data
- webhook_received_at (datetime)
- processed_at (datetime)
- processing_status (enum: received/processing/processed/failed/retrying)
- webhook_log_id (int)                 -- Link to webhook_logs
- related_plan_id (int)                  -- FK to installment_plans
- related_campaign_id (int)             -- FK to campaigns
- related_order_id (int)                -- FK to orders
- attempts (int, default 1)            -- Retry counter
- last_error (text)                     -- Error tracking
```

#### 2. `webhook_logs` - Audit Trail
```sql
- id (int, PK, auto)
- provider (varchar 50, default 'selcom')
- event_type (varchar 50)
- payload (longtext)                     -- Raw POST body
- headers_json (json)                    -- Request headers
- reference (varchar 100)                -- Order reference
- selcom_order_id (varchar 100)
- ip_address (varchar 45)
- processed (tinyint 1)
- status (enum: RECEIVED/PROCESSING/PROCESSED/FAILED/RETRYING)
- http_response_code (int)
- error_message (text)
- processing_time_ms (int)               -- Performance tracking
- created_at / processed_at
```

#### 3. Enhanced Existing Tables

**campaign_contributions:**
- Added: `selcom_transid`, `selcom_reference`, `receipt_number`
- Indexes for faster lookups

**installment_plan_payments:**
- Added: `selcom_transid`, `selcom_reference`
- Added: `webhook_confirmed`, `webhook_confirmed_at`

**receipts:**
- Added: `campaign_id` (for campaign contribution receipts)

## Webhook Endpoint

### URL
```
POST https://yourdomain.com/webhook/selcom.php
```

### Security Features

1. **IP Whitelisting**
   - Configurable via `selcom_webhook_ip_whitelist` setting
   - Supports CIDR notation (e.g., `37.60.224.0/24`)
   - Empty = allow all (development mode)

2. **Token Authentication**
   - Bearer token via `Authorization` header
   - Or `X-Selcom-Webhook-Token` header
   - Configured via `selcom_webhook_token` setting

3. **HMAC Signature Verification**
   - SHA256 signature in `X-Selcom-Signature` header
   - Configured via `selcom_webhook_secret` setting
   - Optional but recommended for production

4. **Idempotency**
   - Duplicate webhooks automatically detected
   - Returns 200 OK for duplicates without reprocessing

### Request Flow

```
1. Parse raw POST body (JSON or form-data)
2. Extract order_id from payload
3. Log request to webhook_logs
4. Validate source IP
5. Validate signature/token
6. Start database transaction
7. Check for duplicate (processed transactions)
8. Parse gateway status (success/pending/failed)
9. Process based on flow_type:
   - installment: Update installment_plan_payments
   - campaign: Update campaign_contributions
   - order: Update orders
10. Generate receipt
11. Send notifications (SMS/Email/In-app)
12. Log activity
13. Commit transaction
14. Return HTTP 200 with JSON response
```

### Response Format

```json
{
  "success": true,
  "message": "Webhook processed",
  "order_id": "INST-123-20240520-ABC123",
  "flow_type": "installment",
  "result": {
    "payment_id": 123,
    "plan_id": 456,
    "receipt_id": 789
  }
}
```

## Selcom API Integration

### Creating Orders

#### Installment Payment
```php
use Core\Helpers\SelcomPaymentHelper;

$result = SelcomPaymentHelper::createInstallmentPaymentOrder(
    $paymentId,           // installment_plan_payments.payment_id
    'https://lipa.com'    // Your base URL
);

// Returns:
// [
//     'success' => true,
//     'order_id' => 'INST-1-100-20240520-A1B2C3',
//     'payment_url' => 'https://checkout.selcommobile.com/...',
//     'wallet_push' => [...]  // USSD push result
// ]
```

#### Campaign Contribution
```php
$result = SelcomPaymentHelper::createCampaignContributionOrder(
    $contributionId,      // campaign_contributions.id
    'https://lipa.com'
);
```

### Wallet Push (USSD)

The system automatically triggers a wallet push when phone number is available:

```php
$selcom->walletPayment([
    'transid' => $orderRef,
    'order_id' => $orderRef,
    'msisdn' => '255712345678'
]);
```

### Checking Status

```php
$status = SelcomPaymentHelper::checkOrderStatus('INST-1-100-20240520-A1B2C3');

// Returns:
// [
//     'success' => true,
//     'status' => 'SUCCESS',
//     'payment_status' => 'COMPLETED',
//     'transid' => 'TXN123456',
//     'reference' => 'REF789'
// ]
```

## Cron Job - Safety Net Polling

### Purpose
Handles edge cases where webhooks fail:
- Network issues
- Server downtime during webhook
- Webhook not received for any reason

### Setup

#### Linux (Crontab)
```bash
# Edit crontab: crontab -e

# Run every 5 minutes
*/5 * * * * /usr/bin/php /var/www/lipa/cron/poll_pending_transactions.php >> /var/log/lipa/cron.log 2>&1
```

#### Windows (Task Scheduler)
1. Open Task Scheduler
2. Create Basic Task
3. Trigger: Daily, Repeat every 5 minutes
4. Action: Start a program
5. Program: `C:\wamp64\bin\php\php8.x\php.exe`
6. Arguments: `C:\wamp64\www\lipa\cron\poll_pending_transactions.php`

### Configuration

| Setting | Default | Description |
|---------|---------|-------------|
| `selcom_cron_poll_enabled` | 1 | Enable/disable polling |
| `selcom_poll_pending_minutes` | 10 | Wait time before checking pending |

### Logic

1. Find transactions with `processing_status IN ('received', 'processing', 'retrying')`
2. AND `payment_status IN ('PENDING', 'INPROGRESS')`
3. AND created more than X minutes ago
4. AND attempts < 50
5. Query Selcom API for each order status
6. Update local database if status changed
7. Process completed payments through webhook service

## Testing

### Webhook Test Script

```bash
# Check endpoint accessibility
GET /webhook/test.php?action=check

# Simulate successful payment
GET /webhook/test.php?action=simulate&type=success

# Simulate failed payment  
GET /webhook/test.php?action=simulate&type=failed

# Database connectivity test
GET /webhook/test.php?action=ping
```

CLI Usage:
```bash
php webhook/test.php --action=check
php webhook/test.php --action=simulate --type=success
```

### Manual Testing with cURL

```bash
# Test webhook endpoint
curl -X POST https://yourdomain.com/webhook/selcom.php \
  -H "Content-Type: application/json" \
  -H "X-Forwarded-For: 37.60.224.71" \
  -d '{
    "order_id": "TEST-123",
    "transid": "TXN999",
    "result": "SUCCESS",
    "resultcode": "000",
    "amount": "150000.00",
    "payment_status": "COMPLETED"
  }'
```

## System Settings

Configure these in your admin panel or database:

| Setting | Description | Example |
|---------|-------------|---------|
| `selcom_vendor` | Selcom merchant ID | `SW00170027` |
| `selcom_api_key` | API key | `TILL...` |
| `selcom_api_secret` | API secret | `469b1f...` |
| `selcom_base_url` | Gateway URL | `https://apigw.selcommobile.com/v1` |
| `selcom_webhook_ip_whitelist` | Allowed IPs | `37.60.224.71,161.97.131.194` |
| `selcom_webhook_token` | Auth token | `your_secret_token` |
| `selcom_webhook_secret` | HMAC secret | `your_hmac_secret` |
| `selcom_cron_poll_enabled` | Enable polling | `1` |
| `selcom_poll_pending_minutes` | Polling delay | `10` |

## Error Handling

### Webhook Failures

1. **Database errors**: Rollback transaction, return 200 OK (retry-safe)
2. **Invalid payload**: Log error, return 200 OK
3. **Missing order**: Log error, return 200 OK
4. **Processing errors**: Log to `last_error`, increment `attempts`

### Retry Strategy

- Webhooks: Selcom handles retries (acknowledge with 200)
- Cron polling: Automatic retry up to 50 attempts
- Manual retry: Use `SelcomPaymentHelper::retryTransaction($orderId, $baseUrl)`

## Performance Considerations

### Database Indexes

All relevant fields are indexed:
- `selcom_transactions`: order_id, transid, status, flow_type, dates
- `webhook_logs`: provider, reference, status, created_at
- Foreign keys on related_plan_id, related_campaign_id

### Optimization

1. Webhook endpoint returns quickly (< 2 seconds)
2. Notifications sent post-commit (async)
3. Cron polling limited to 100 transactions per run
4. File locking prevents concurrent cron runs

## Security Checklist

- [ ] IP whitelist configured with Selcom IPs
- [ ] HMAC secret configured and verified
- [ ] Bearer token set (optional but recommended)
- [ ] HTTPS enforced on production
- [ ] Webhook endpoint not exposing sensitive data
- [ ] Log files protected from web access
- [ ] Database credentials secured

## Troubleshooting

### Webhooks Not Received

1. Check `webhook_logs` table for entries
2. Verify webhook URL is publicly accessible
3. Check IP whitelist configuration
4. Test with `webhook/test.php?action=check`
5. Review web server access logs

### Payments Not Updating

1. Check `selcom_transactions` for the order
2. Verify `processing_status` and `payment_status`
3. Review `last_error` field
4. Check Selcom API response with `checkOrderStatus()`
5. Review `activity_logs` for processing entries

### Cron Job Not Running

1. Verify cron is configured correctly
2. Check `selcom_cron_poll_enabled` setting
3. Review cron output logs
4. Test manually: `php cron/poll_pending_transactions.php`

## API Reference

### SelcomPaymentHelper Methods

| Method | Description |
|--------|-------------|
| `createInstallmentPaymentOrder($paymentId, $baseUrl)` | Create order for installment |
| `createCampaignContributionOrder($contributionId, $baseUrl)` | Create order for campaign |
| `checkOrderStatus($orderId)` | Query Selcom for status |
| `retryTransaction($oldOrderId, $baseUrl)` | Retry failed transaction |
| `getTransactionStats($period)` | Get dashboard statistics |

### SelcomService Methods

| Method | Description |
|--------|-------------|
| `createOrderMinimal($payload)` | Create Selcom order |
| `walletPayment($payload)` | Trigger USSD push |
| `checkTransactionStatus($orderId)` | Check order status |
| `refundOrder($payload)` | Process refund |
| `cancelOrder($payload)` | Cancel order |
| `normalizePhone($phone)` | Format phone numbers |

## Migration Guide

### From Old System

1. Run `database_webhook_upgrade.sql` to add new tables/columns
2. Update `core/Services/SelcomWebhookService.php` (if modified)
3. Configure new settings in admin panel
4. Set up cron job for polling
5. Test with `webhook/test.php`

### Rollback Plan

1. Disable webhook processing: `selcom_webhook_enabled = 0`
2. Use manual verification: `/admin/verify_payments.php`
3. Restore previous code version

## Support

For issues or questions:
1. Check this guide first
2. Review `activity_logs` table
3. Check `webhook_logs` for request history
4. Review error logs in `last_error` fields
5. Contact Selcom support for gateway issues

---

**Implementation Status**: ✅ Production Ready  
**Last Updated**: May 20, 2026  
**Version**: 2.0
