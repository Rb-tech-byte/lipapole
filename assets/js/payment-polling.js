/**
 * Payment Status Polling Utility
 * 
 * Handles frontend polling for payment confirmation.
 * Use this on success/callback pages to check payment status in real-time.
 * 
 * Usage:
 *   const poller = new PaymentPoller('INST-123-20240520-ABC123', 'installment');
 *   poller.onSuccess = (data) => { window.location.reload(); };
 *   poller.onPending = (data) => { };
 *   poller.start();
 */

function detectPollerBaseUrl() {
    if (window.LipaConfig && window.LipaConfig.baseUrl) {
        const b = window.LipaConfig.baseUrl;
        return b.endsWith('/') ? b : b + '/';
    }
    const scripts = Array.from(document.getElementsByTagName('script'));
    const match = scripts.find(s => /\/assets\/js\/payment-polling\.js(?:\?|$)/.test(s.src || ''));
    if (match && match.src) {
        try {
            const u = new URL(match.src, window.location.origin);
            return u.pathname.replace(/\/assets\/js\/payment-polling\.js(?:\?.*)?$/, '/');
        } catch (e) {}
    }
    const path = window.location.pathname || '/';
    const idx = path.indexOf('/modules/');
    return idx >= 0 ? path.substring(0, idx + 1) : '/';
}

function escapePollerHtml(str) {
    if (str === null || str === undefined) return '';
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

class PaymentPoller {
    constructor(orderId, type = 'auto', options = {}) {
        this.orderId = orderId;
        this.type = type;
        this.options = {
            interval: options.interval || 5000,      // Poll every 5 seconds
            maxAttempts: options.maxAttempts || 24,   // 2 minutes max (24 * 5s)
            apiUrl: options.apiUrl || (detectPollerBaseUrl() + 'apis/payment_status.php'),
            ...options
        };
        
        this.attempts = 0;
        this.timer = null;
        this.safetyTimer = null;
        this.isRunning = false;
        
        // Callbacks
        this.onSuccess = null;
        this.onPending = null;
        this.onFailed = null;
        this.onError = null;
        this.onComplete = null;
    }
    
    /**
     * Start polling
     */
    start() {
        if (this.isRunning) return;
        
        this.isRunning = true;
        this.attempts = 0;
        
        // Single chained timeout to prevent overlapping requests
        this.scheduleNext(0);
        
        // Safety timeout
        this.safetyTimer = setTimeout(() => {
            if (this.isRunning) {
                this.stop();
                if (this.onComplete) this.onComplete({ timeout: true });
            }
        }, this.options.maxAttempts * this.options.interval);
    }

    scheduleNext(delayMs) {
        if (!this.isRunning) return;
        if (this.timer) {
            clearTimeout(this.timer);
        }
        this.timer = setTimeout(() => this.check(), delayMs);
    }
    
    /**
     * Stop polling
     */
    stop() {
        this.isRunning = false;
        if (this.timer) {
            clearTimeout(this.timer);
            this.timer = null;
        }
        if (this.safetyTimer) {
            clearTimeout(this.safetyTimer);
            this.safetyTimer = null;
        }
    }
    
    /**
     * Check payment status
     */
    async check() {
        this.attempts++;
        
        try {
            const response = await fetch(
                `${this.options.apiUrl}?order_id=${encodeURIComponent(this.orderId)}&type=${this.type}&_t=${Date.now()}`
            );
            
            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }
            
            const data = await response.json();
            
            console.log(`[PaymentPoller] Attempt ${this.attempts}:`, data);
            
            if (!data.success) {
                this.handleError(data.error || 'Unknown error');
                return;
            }
            
            // Handle different statuses
            switch (data.status) {
                case 'completed':
                case 'paid':
                    this.stop();
                    if (this.onSuccess) this.onSuccess(data);
                    if (this.onComplete) this.onComplete({ success: true, data });
                    break;
                    
                case 'failed':
                case 'cancelled':
                    this.stop();
                    if (this.onFailed) this.onFailed(data);
                    if (this.onComplete) this.onComplete({ success: false, data });
                    break;
                    
                case 'pending':
                case 'processing':
                    if (this.onPending) this.onPending(data);
                    
                    // Schedule next poll (faster if gateway already reports success)
                    if (this.isRunning) {
                        const nextDelay = data.gateway_status?.is_success ? 2000 : this.options.interval;
                        this.scheduleNext(nextDelay);
                    }
                    break;
                    
                case 'not_found':
                    if (this.attempts > 5) {
                        this.stop();
                        this.handleError('Transaction not found');
                    } else if (this.isRunning) {
                        this.scheduleNext(this.options.interval);
                    }
                    break;
                    
                default:
                    console.warn('[PaymentPoller] Unknown status:', data.status);
                    if (this.isRunning) {
                        this.scheduleNext(this.options.interval);
                    }
            }
            
        } catch (error) {
            console.error('[PaymentPoller] Error:', error);
            this.handleError(error.message);
            if (this.isRunning) {
                this.scheduleNext(this.options.interval);
            }
        }
    }
    
    /**
     * Handle error
     */
    handleError(message) {
        if (this.onError) {
            this.onError(message);
        }
        
        // Stop after too many errors
        if (this.attempts >= this.options.maxAttempts) {
            this.stop();
            if (this.onComplete) this.onComplete({ error: message });
        }
    }
}

/**
 * Simple status checker (one-time)
 */
async function checkPaymentStatus(orderId, type = 'auto') {
    const apiUrl = detectPollerBaseUrl() + 'apis/payment_status.php';
    
    try {
        const response = await fetch(`${apiUrl}?order_id=${encodeURIComponent(orderId)}&type=${type}`);
        const data = await response.json();
        return data;
    } catch (error) {
        return { success: false, error: error.message };
    }
}

/**
 * Auto-initialize polling from data attributes
 * 
 * HTML usage:
 *   <div id="payment-status" data-order-id="INST-123" data-type="installment" data-auto-poll="true">
 *     Status will appear here
 *   </div>
 */
document.addEventListener('DOMContentLoaded', function() {
    const pollElements = document.querySelectorAll('[data-auto-poll="true"]');
    
    pollElements.forEach(element => {
        const orderId = element.dataset.orderId;
        const type = element.dataset.type || 'auto';
        const interval = parseInt(element.dataset.interval) || 5000;
        
        if (!orderId) return;
        
        const poller = new PaymentPoller(orderId, type, { interval });
        
        poller.onSuccess = (data) => {
            element.innerHTML = `
                <div class="alert alert-success">
                    <i class="fas fa-check-circle"></i> Payment confirmed!
                    <p class="mb-0">Receipt: ${escapePollerHtml(data.receipt_number || 'N/A')}</p>
                </div>
            `;
            // Optionally reload after delay
            setTimeout(() => window.location.reload(), 2000);
        };
        
        poller.onPending = (data) => {
            element.innerHTML = `
                <div class="alert alert-warning">
                    <i class="fas fa-spinner fa-spin"></i> Processing payment...
                    <p class="mb-0 small">Please complete the payment on your phone if prompted</p>
                </div>
            `;
        };
        
        poller.onFailed = (data) => {
            element.innerHTML = `
                <div class="alert alert-danger">
                    <i class="fas fa-times-circle"></i> Payment failed or cancelled
                    <p class="mb-0"><a href="?retry=1" class="btn btn-sm btn-warning">Try Again</a></p>
                </div>
            `;
        };
        
        poller.onError = (error) => {
            element.innerHTML = `
                <div class="alert alert-secondary">
                    <i class="fas fa-exclamation-triangle"></i> Checking status...
                </div>
            `;
        };
        
        poller.start();
    });
});

// Export for module usage
if (typeof module !== 'undefined' && module.exports) {
    module.exports = { PaymentPoller, checkPaymentStatus };
}
