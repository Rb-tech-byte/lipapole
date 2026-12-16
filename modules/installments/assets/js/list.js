/**
 * Installments List Management
 */

let plans = [], currency = 'Tsh';
let lastPlansJson = null;

const Installments = {
    init: function(isAdmin) {
        this.isAdmin = isAdmin;
        this.loadPlans();
    },

    loadPlans: function(callback) {
        // Only try to load if browser is online
        if (!navigator.onLine) {
            console.log('Browser is offline - skipping plans load');
            if (callback) callback();
            return;
        }
        
        ERP.ajax({
            url: ERP.baseUrl + 'apis/gateway.php?module=installments&action=list',
            method: 'GET',
            success: (r) => {
                if (!r.success) {
                    $('#plansGrid').html('<div class="empty-state"><i class="fas fa-exclamation-circle"></i><h3>Error</h3><p>' + (r.message || 'Failed to load plans.') + '</p></div>');
                    if (callback) callback();
                    return;
                }
                
                const newJson = JSON.stringify(r.data || []);
                const newCurrency = r.currency || 'Tsh';
                
                // If data hasn't changed, skip DOM re-render
                if (newJson === lastPlansJson && newCurrency === currency) {
                    if (callback) callback();
                    return;
                }
                
                lastPlansJson = newJson;
                plans = r.data || [];
                currency = newCurrency;
                this.updateKpis();
                this.renderCards();
                if (callback) callback();
            },
            error: (xhr, status, error) => {
                // Silent fail for network errors - don't spam console
                if (status === 'error' && !navigator.onLine) {
                    if (callback) callback();
                    return; // Expected when offline
                }
                console.warn('Failed to load plans:', status);
                $('#plansGrid').html('<div class="empty-state"><i class="fas fa-wifi"></i><h3>Network Error</h3><p>Could not connect to the server.</p></div>');
                if (callback) callback();
            }
        });
    },

    updateKpis: function() {
        const total = plans.length;
        const active = plans.filter(x => x.plan_status === 'active').length;
        const collected = plans.reduce((a, b) => a + Number(b.paid_total || 0), 0);
        const outstanding = plans.filter(x => x.plan_status !== 'canceled').reduce((a, b) => a + Number(b.remaining_amount || 0), 0);
        
        $('#kTotalPlans').text(total);
        $('#kActivePlans').text(active);
        $('#kCollected').text(this.formatMoney(collected));
        $('#kOutstanding').text(this.formatMoney(outstanding));
    },

    formatMoney: function(v) {
        return Number(v || 0).toLocaleString() + ' ' + currency;
    },

    
    renderCards: function() {
        const $grid = $('#plansGrid');
        
        if (!plans.length) {
            $grid.html(`
                <div class="empty-state" style="grid-column:1/-1;">
                    <i class="fas fa-receipt"></i>
                    <h3>No Plans Yet</h3>
                    <p>Start your first installment plan today and pay over time.</p>
                    <a href="add.php" class="btn-new" style="background:#FF7A00;color:#fff;padding:12px 24px;border-radius:12px;text-decoration:none;font-weight:700;display:inline-flex;align-items:center;gap:8px;"><i class="fas fa-plus"></i> Create Plan</a>
                </div>
            `);
            return;
        }
        
        const html = plans.map(p => {
            const canPay = ['active', 'pending', 'near_expiry', 'expired'].includes(p.plan_status);
            const remaining = Number(p.remaining_amount || 0);
            const isPaidOff = remaining <= 0;
            const progress = Math.max(0, Math.min(100, Number(p.progress_percent || 0)));
            
            return `
            <div class="plan-card">
                <div class="head">
                    <div style="flex:1;min-width:0;">
                        <h4 class="product">${this.esc(p.product_name) || 'Plan'}</h4>
                        <div class="pid">Plan #${p.plan_id}</div>
                    </div>
                    <div style="display:flex; flex-direction:column; align-items:flex-end; gap:4px;">
                        <span class="pill pill-${p.plan_status}">${p.plan_status.replace('_', ' ')}</span>
                        ${p.pending_payment_count > 0 ? `<span class="pill pill-pending" style="font-size:9px; background:#FEF3C7; color:#B45309; border:1px solid #FCD34D;"><i class="fas fa-clock"></i> Verification Pending</span>` : ''}
                    </div>
                </div>
                
                <div>
                    <div class="progress-meta">
                        <span><i class="fas fa-chart-line"></i> Progress</span>
                        <span>${progress}%</span>
                    </div>
                    <div class="progress-track" style="margin-top:6px;">
                        <div class="progress-fill" style="width:${progress}%"></div>
                    </div>
                </div>
                
                <div class="amounts">
                    <div class="amt">
                        <span class="lbl">Paid</span>
                        <span class="val paid">${this.formatMoney(p.paid_total)}</span>
                    </div>
                    <div class="amt">
                        <span class="lbl">Remaining</span>
                        <span class="val remaining">${this.formatMoney(remaining)}</span>
                    </div>
                </div>
                
                <div class="actions">
                    ${isPaidOff ? `
                        <div class="paid-off-badge"><i class="fas fa-circle-check"></i> Fully Paid</div>
                    ` : (canPay ? `
                        <a href="../payments/make_payment.php?plan_id=${p.plan_id}" class="btn-pay" title="Pay now (you can pay any amount up to the remaining balance)">
                            <i class="fas fa-bolt"></i> Pay Now
                        </a>
                        <button class="btn-mini" onclick="Installments.showSchedule(${p.plan_id})" title="View Schedule">
                            <i class="fas fa-calendar"></i>
                        </button>
                        <button class="btn-mini danger" onclick="Installments.cancel(${p.plan_id})" title="Cancel Plan">
                            <i class="fas fa-xmark"></i>
                        </button>
                    ` : `
                        <button class="btn-mini" onclick="Installments.showSchedule(${p.plan_id})" title="View Schedule" style="flex:1;width:auto;">
                            <i class="fas fa-calendar"></i> View Schedule
                        </button>
                    `)}
                    ${Installments.isAdmin ? `
                        <button class="btn-mini" onclick="Installments.editDetails(${p.plan_id})" title="Edit">
                            <i class="fas fa-pen"></i>
                        </button>
                        <button class="btn-mini danger" onclick="Installments.deletePlan(${p.plan_id})" title="Delete">
                            <i class="fas fa-trash"></i>
                        </button>
                    ` : ''}
                </div>
            </div>
        `;}).join('');
        
        $grid.html(html);
    },
    
    
    esc: function(s) {
        if (!s) return '';
        return String(s).replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[m]);
    },
    
    payEasy: function(id) {
        window.location.href = '../payments/make_payment.php?plan_id=' + id;
    },
    
    payCustom: function(id) {
        window.location.href = '../payments/make_payment.php?plan_id=' + id;
    },
    
    pay: function(id) {
        window.location.href = '../payments/make_payment.php?plan_id=' + id;
    },

    showSchedule: function(id) {
        const p = plans.find(x => x.plan_id == id);
        if(!p) return;
        
        let html = `<div class="schedule-modal">
            <table>
                <thead><tr><th>Milestone</th><th>Amount</th><th>Due</th><th>Status</th></tr></thead>
                <tbody>${p.schedule.map(s => `<tr>
                    <td>${this.esc(s.title)}</td>
                    <td>${this.esc(this.formatMoney(s.amount))}</td>
                    <td>${this.esc(s.due_date)}</td>
                    <td><span class="status-pill status-${this.esc(s.status).toLowerCase()}">${this.esc(s.status)}</span></td>
                </tr>`).join('')}</tbody>
            </table>
        </div>`;
        
        Swal.fire({ title: 'Payment Schedule', html: html, width: '600px' });
    },

    cancel: function(id) {
        const plan = plans.find(x => x.plan_id == id);
        if (!plan) return;
        
        const expectedPenalty = Number(plan.initial_deposit_amount || 0) * 0.15;
        const paid = Number(plan.paid_total || 0);
        const expectedRefund = Math.max(0, paid - expectedPenalty);
        
        Swal.fire({
            title: 'Cancel Installment Plan?',
            html: `
                <div style="text-align:left;font-size:14px;">
                    <p><b>Product:</b> ${this.esc(plan.product_name) || 'N/A'}</p>
                    <p><b>Total Paid:</b> ${this.formatMoney(paid)}</p>
                    <p><b>Penalty (15% of deposit):</b> <span style="color:#d33;">${this.formatMoney(expectedPenalty)}</span></p>
                    <p><b>Expected Refund:</b> <span style="color:#10b981;">${this.formatMoney(expectedRefund)}</span></p>
                    <hr>
                    <label style="font-weight:bold;">Reason for cancellation:</label>
                    <textarea id="cancel-reason" class="swal2-textarea" placeholder="Please provide a reason..." style="margin:0;width:100%;"></textarea>
                </div>
            `,
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#d33',
            confirmButtonText: 'Yes, Cancel Plan',
            cancelButtonText: 'Keep Plan',
            preConfirm: () => {
                const reason = document.getElementById('cancel-reason').value.trim();
                if (!reason || reason.length < 5) {
                    Swal.showValidationMessage('Please provide a reason (min 5 characters)');
                    return false;
                }
                return reason;
            }
        }).then(r => {
            if (!r.isConfirmed) return;
            ERP.ajax({
                url: ERP.baseUrl + 'apis/gateway.php?module=installments&action=cancel',
                data: { plan_id: id, reason: r.value },
                success: (res) => {
                    if (res.success) {
                        Swal.fire({
                            icon: 'success',
                            title: 'Plan Cancelled',
                            html: `
                                <div style="text-align:left;">
                                    <p><b>Penalty:</b> ${this.formatMoney(res.penalty)}</p>
                                    <p><b>Refund:</b> <span style="color:#10b981;">${this.formatMoney(res.refund_amount)}</span></p>
                                </div>
                            `
                        });
                        this.loadPlans();
                    } else {
                        ERP.notify('Error', res.message, 'error');
                    }
                },
                error: () => {
                    ERP.notify('Error', 'Network error. Please check your connection.', 'error');
                }
            });
        });
    },

    adminStatus: function(id) {
        this.editDetails(id);
    },

    editDetails: function(id) {
        const p = plans.find(x => x.plan_id == id);
        if (!p) return;
        
        Swal.fire({
            title: 'Edit Plan Details',
            html: `
                <div style="text-align:left;">
                    <label class="swal2-label" style="font-size:12px;color:#64748b;margin-bottom:4px;">TOTAL AMOUNT</label>
                    <input id="edit-total" type="number" class="swal2-input" value="${p.total_amount}" style="margin-top:0;">
                    
                    <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px; margin-top:16px;">
                        <div>
                            <label class="swal2-label" style="font-size:12px;color:#64748b;margin-bottom:4px;">DEPOSIT</label>
                            <input id="edit-deposit" type="number" class="swal2-input" value="${p.initial_deposit_amount}" style="margin:0;">
                        </div>
                        <div>
                            <label class="swal2-label" style="font-size:12px;color:#64748b;margin-bottom:4px;">MONTHLY</label>
                            <input id="edit-monthly" type="number" class="swal2-input" value="${p.monthly_amount}" style="margin:0;">
                        </div>
                    </div>

                    <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px; margin-top:16px;">
                        <div>
                            <label class="swal2-label" style="font-size:12px;color:#64748b;margin-bottom:4px;">START DATE</label>
                            <input id="edit-start" type="date" class="swal2-input" value="${p.start_date}" style="margin:0;">
                        </div>
                        <div>
                            <label class="swal2-label" style="font-size:12px;color:#64748b;margin-bottom:4px;">END DATE</label>
                            <input id="edit-end" type="date" class="swal2-input" value="${p.end_date}" style="margin:0;">
                        </div>
                    </div>

                    <div style="margin-top:16px;">
                        <label class="swal2-label" style="font-size:12px;color:#64748b;margin-bottom:4px;">STATUS</label>
                        <select id="edit-status" class="swal2-select" style="margin:0; width:100%;">
                            <option value="pending" ${p.plan_status === 'pending' ? 'selected' : ''}>Pending</option>
                            <option value="active" ${p.plan_status === 'active' ? 'selected' : ''}>Active</option>
                            <option value="near_expiry" ${p.plan_status === 'near_expiry' ? 'selected' : ''}>Near Expiry</option>
                            <option value="expired" ${p.plan_status === 'expired' ? 'selected' : ''}>Expired</option>
                            <option value="completed" ${p.plan_status === 'completed' ? 'selected' : ''}>Completed</option>
                            <option value="canceled" ${p.plan_status === 'canceled' ? 'selected' : ''}>Canceled</option>
                        </select>
                    </div>
                </div>
            `,
            showCancelButton: true,
            confirmButtonText: 'Save Changes',
            confirmButtonColor: '#FF7A00',
            width: '500px',
            preConfirm: () => {
                return {
                    plan_id: id,
                    total_amount: $('#edit-total').val(),
                    initial_deposit_amount: $('#edit-deposit').val(),
                    monthly_amount: $('#edit-monthly').val(),
                    start_date: $('#edit-start').val(),
                    end_date: $('#edit-end').val(),
                    plan_status: $('#edit-status').val()
                };
            }
        }).then((r) => {
            if (r.isConfirmed) {
                ERP.ajax({
                    url: ERP.baseUrl + 'apis/gateway.php?module=installments&action=updateDetails',
                    data: r.value,
                    success: (res) => {
                        if (res.success) {
                            ERP.toast('Plan updated');
                            this.loadPlans();
                        } else {
                            ERP.notify('Error', res.message, 'error');
                        }
                    }
                });
            }
        });
    },

    deletePlan: function(id) {
        Swal.fire({
            title: 'Delete Plan?',
            text: 'This will permanently delete Plan #' + id + ' and all associated payments!',
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#d33',
            confirmButtonText: 'Yes, delete it!'
        }).then(r => {
            if (r.isConfirmed) {
                ERP.ajax({
                    url: ERP.baseUrl + 'apis/gateway.php?module=installments&action=delete',
                    data: { plan_id: id },
                    success: (res) => {
                        if (res.success) {
                            ERP.toast('Plan deleted');
                            this.loadPlans();
                        } else {
                            ERP.notify('Error', res.message, 'error');
                        }
                    }
                });
            }
        });
    }
};
