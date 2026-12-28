<?php
/**
 * Developed by Renatus Bernard
 * Website: https://wolinet.com
 *
 * Unified Business Calendar - Installments & Payments
 */

require_once '../../core/config.php';

use Core\Middleware\AuthMiddleware;
use Core\Middleware\OwnershipValidator;

AuthMiddleware::requireAuth();

$username  = $_SESSION['username'];
$user_id   = intval($_SESSION['user_id']);
$full_name = isset($_SESSION['full_name']) ? $_SESSION['full_name'] : $username;
$current_page = 'calendar';
$isElevated = OwnershipValidator::isElevated() || hasPermission('view_reports');

// AJAX: Fetch Unified Events
if (isset($_GET['action']) && $_GET['action'] === 'getCalendarEvents') {
    header('Content-Type: application/json');
    $conn = getDBConnection();
    $currency = getCurrency();
    $events = [];
    
    // Aggregate counts
    $counts = [
        'plans'     => 0,
        'payments'  => 0
    ];

    try {
        // 1. Installment Plans (Start Dates) - Blue
        $sql1 = "SELECT p.plan_id, p.product_name, p.start_date, p.total_amount, u.full_name as member 
                 FROM installment_plans p 
                 JOIN users u ON p.user_id = u.user_id
                 WHERE p.plan_status != 'canceled'";
        if (!$isElevated) $sql1 .= " AND p.user_id = ?";
        
        $stmt1 = $conn->prepare($sql1);
        if (!$isElevated) $stmt1->bind_param("i", $user_id);
        $stmt1->execute();
        $res1 = $stmt1->get_result();
        while ($row = $res1->fetch_assoc()) {
            $counts['plans']++;
            $events[] = [
                'id'    => 'plan_start_' . $row['plan_id'],
                'title' => "Start: " . $row['product_name'],
                'start' => $row['start_date'],
                'color' => '#3b82f6',
                'icon'  => 'fa-file-circle-check',
                'extendedProps' => [
                    'type'     => 'Plan Commitment',
                    'member'   => $row['member'],
                    'amount'   => (float)$row['total_amount'],
                    'currency' => $currency,
                    'link'     => "../installments/list.php?plan_id=" . (int)$row['plan_id']
                ]
            ];
        }
        $stmt1->close();

        // 2. Installment Plans (End Dates) - Indigo
        $sql2 = "SELECT p.plan_id, p.product_name, p.end_date, p.total_amount, u.full_name as member 
                 FROM installment_plans p 
                 JOIN users u ON p.user_id = u.user_id
                 WHERE p.plan_status != 'canceled'";
        if (!$isElevated) $sql2 .= " AND p.user_id = ?";
        
        $stmt2 = $conn->prepare($sql2);
        if (!$isElevated) $stmt2->bind_param("i", $user_id);
        $stmt2->execute();
        $res2 = $stmt2->get_result();
        while ($row = $res2->fetch_assoc()) {
            $events[] = [
                'id'    => 'plan_end_' . $row['plan_id'],
                'title' => "End: " . $row['product_name'],
                'start' => $row['end_date'],
                'color' => '#6366f1',
                'icon'  => 'fa-flag-checkered',
                'extendedProps' => [
                    'type'     => 'Plan Maturity',
                    'member'   => $row['member'],
                    'amount'   => (float)$row['total_amount'],
                    'currency' => $currency,
                    'link'     => "../installments/list.php?plan_id=" . (int)$row['plan_id']
                ]
            ];
        }
        $stmt2->close();

        // 3. Payments (Completed) - Green
        $sql3 = "SELECT pay.payment_id, pay.amount, COALESCE(pay.paid_at, pay.created_at) AS paid_date, p.product_name, u.full_name as member 
                 FROM installment_plan_payments pay
                 JOIN installment_plans p ON pay.plan_id = p.plan_id
                 JOIN users u ON p.user_id = u.user_id
                 WHERE pay.payment_status = 'paid' AND p.plan_status != 'canceled'";
        if (!$isElevated) $sql3 .= " AND p.user_id = ?";
        
        $stmt3 = $conn->prepare($sql3);
        if (!$isElevated) $stmt3->bind_param("i", $user_id);
        $stmt3->execute();
        $res3 = $stmt3->get_result();
        while ($row = $res3->fetch_assoc()) {
            $counts['payments']++;
            $events[] = [
                'id'    => 'pay_' . $row['payment_id'],
                'title' => "Pay: " . $row['product_name'],
                'start' => $row['paid_date'],
                'color' => '#10b981',
                'icon'  => 'fa-hand-holding-dollar',
                'extendedProps' => [
                    'type'     => 'Installment Paid',
                    'member'   => $row['member'],
                    'amount'   => (float)$row['amount'],
                    'currency' => $currency,
                    'link'     => "../payments/list.php"
                ]
            ];
        }
        $stmt3->close();

        echo json_encode(['success' => true, 'events' => $events, 'counts' => $counts]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    $conn->close();
    exit();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Business Calendar | <?php echo htmlspecialchars((string)getSiteBranding()['site_name'], ENT_QUOTES, 'UTF-8'); ?></title>

    <!-- CDN Dependencies -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>assets/css/main.css?v=7.0">
    <script src="<?php echo BASE_URL; ?>assets/vendor/sweetalert2/sweetalert2.all.min.js"></script>
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/fullcalendar/6.1.15/index.global.min.js"></script>

    <style>
        body { background: var(--bg-light); color: var(--text-main); }
        .calendar-container { 
            background: rgba(255,255,255,0.5); 
            backdrop-filter: blur(20px);
            border: 1px solid rgba(255,255,255,0.7);
            border-radius: 30px; padding: 30px;
            box-shadow: 0 12px 40px rgba(0,0,0,0.05);
            margin-bottom: 40px;
            animation: fadeIn 0.8s ease-out;
        }
        @keyframes fadeIn { from {opacity:0; transform: translateY(10px);} to {opacity:1; transform: translateY(0);} }

        /* Stats Row */
        .cal-summary { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 20px; margin-bottom: 30px; }
        .sum-card { 
            background: #fff; padding: 20px; border-radius: 20px; border: 1px solid rgba(0,0,0,0.02); 
            display: flex; align-items: center; gap: 16px; transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
            box-shadow: 0 4px 15px rgba(0,0,0,0.02);
        }
        .sum-card:hover { transform: translateY(-6px); box-shadow: 0 15px 30px rgba(0,0,0,0.08); border-color: var(--brand-orange); }
        .sum-icon { width: 52px; height: 52px; border-radius: 16px; display: flex; align-items: center; justify-content: center; color: #fff; font-size: 1.4rem; }

        /* FC Overrides */
        .fc { --fc-border-color: rgba(0,0,0,0.04); font-family: inherit; }
        .fc .fc-toolbar-title { font-weight: 900; color: var(--brand-navy); font-size: 1.6rem; letter-spacing: -0.5px; }
        .fc .fc-button { 
            background: #fff; border: 1px solid rgba(0,0,0,0.08); color: var(--text-main); 
            font-weight: 700; border-radius: 12px; padding: 10px 20px; transition: 0.3s;
            text-transform: capitalize;
        }
        .fc .fc-button:hover { background: var(--bg-light); color: var(--brand-orange); border-color: var(--brand-orange); }
        .fc .fc-button-active { background: var(--brand-orange) !important; color: #fff !important; border-color: var(--brand-orange) !important; box-shadow: 0 8px 16px rgba(255,122,0,0.2) !important; }
        
        .fc .fc-col-header-cell { background: rgba(0,0,0,0.015); padding: 15px 0; border: none; }
        .fc .fc-col-header-cell-cushion { color: var(--text-muted); font-size: 11px; text-transform: uppercase; letter-spacing: 1.5px; text-decoration: none; font-weight: 800; }
        
        .fc .fc-daygrid-day-number { font-weight: 700; color: var(--text-muted); font-size: 13px; padding: 10px 12px; text-decoration: none; }
        .fc .fc-day-today { background: rgba(255,122,0,0.04) !important; }
        .fc .fc-day-today .fc-daygrid-day-number { color: var(--brand-orange); font-size: 15px; }

        .fc .fc-scrollgrid { border-radius: 20px; overflow: hidden; border: 1px solid rgba(0,0,0,0.05); }

        .fc-event { border: none !important; border-radius: 10px !important; padding: 6px 10px !important; font-size: 11px !important; font-weight: 800 !important; cursor: pointer; transition: 0.3s; box-shadow: 0 4px 10px rgba(0,0,0,0.06); }
        .fc-event:hover { transform: scale(1.03) translateY(-2px); filter: brightness(1.1); box-shadow: 0 8px 15px rgba(0,0,0,0.12); }
        .fc-event-main { display: flex; align-items: center; gap: 6px; }

        .legend { display: flex; gap: 24px; flex-wrap: wrap; margin-top: 30px; padding-top: 25px; border-top: 1px solid rgba(0,0,0,0.05); }
        .legend-item { display: flex; align-items: center; gap: 10px; font-size: 12px; font-weight: 750; color: var(--text-muted); }
        .l-dot { width: 14px; height: 14px; border-radius: 5px; }
        
        /* Filter Pills */
        .cal-filters { display: flex; gap: 10px; margin-bottom: 20px; flex-wrap: wrap; }
        .filter-pill { 
            padding: 8px 16px; border-radius: 20px; border: 1px solid rgba(0,0,0,0.08); 
            background: #fff; color: var(--text-muted); font-size: 12px; font-weight: 700; 
            cursor: pointer; transition: 0.3s; white-space: nowrap;
        }
        .filter-pill.active { background: var(--brand-navy); color: #fff; border-color: var(--brand-navy); }
    </style>
</head>
<body>
    <?php include '../system/mobile-menu.php'; ?>
    <div class="app-container">
        <?php include '../system/sidebar.php'; ?>
        <div class="main-content">
            <div class="breadcrumb">
                <a href="../dashboard/"><i class="fas fa-home"></i> Dashboard</a>
                <span class="breadcrumb-sep">/</span>
                <span>Business Insights</span>
                <span class="breadcrumb-sep">/</span>
                <span>Unified Calendar</span>
            </div>
            <div class="header">
                <h1><i class="fas fa-calendar-check"></i> Unified Business Calendar</h1>
                <?php include '../system/notifications_bell.php'; ?>
            </div>

            <!-- Enhanced Summary Row -->
            <div class="cal-summary">
                <div class="sum-card">
                    <div class="sum-icon" style="background:linear-gradient(135deg, #3b82f6, #2563eb)"><i class="fas fa-file-invoice-dollar"></i></div>
                    <div><div style="font-size:11px;color:#94a3b8;font-weight:700;text-transform:uppercase;letter-spacing:1px">Installment Plans</div><div id="countPlans" style="font-weight:900;font-size:24px;color:var(--brand-navy)">0</div></div>
                </div>
                <div class="sum-card">
                    <div class="sum-icon" style="background:linear-gradient(135deg, #10b981, #059669)"><i class="fas fa-vault"></i></div>
                    <div><div style="font-size:11px;color:#94a3b8;font-weight:700;text-transform:uppercase;letter-spacing:1px">Payments Logged</div><div id="countPays" style="font-weight:900;font-size:24px;color:var(--brand-navy)">0</div></div>
                </div>
            </div>

            <div class="calendar-container">
                <!-- Advanced Filters -->
                <div class="cal-filters" id="calFilters">
                    <div class="filter-pill active" data-type="all">All Events</div>
                    <div class="filter-pill" data-type="Plan Commitment">Commitments</div>
                    <div class="filter-pill" data-type="Plan Maturity">Maturities</div>
                    <div class="filter-pill" data-type="Installment Paid">Payments</div>
                </div>

                <div id="calendar"></div>

                <div class="legend">
                    <div class="legend-item"><span class="l-dot" style="background:#3b82f6"></span> Commitment (Start)</div>
                    <div class="legend-item"><span class="l-dot" style="background:#6366f1"></span> Maturity (End)</div>
                    <div class="legend-item"><span class="l-dot" style="background:#10b981"></span> Cash Payment</div>
                </div>
            </div>
        </div>
    </div>

    <script>
        function escHtml(v) {
            return String(v ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#39;');
        }
        document.addEventListener('DOMContentLoaded', function() {
            var calendarEl = document.getElementById('calendar');
            var fullEvents = [];
            var activeType = 'all';

            var calendar = new FullCalendar.Calendar(calendarEl, {
                initialView: 'dayGridMonth',
                headerToolbar: {
                    left: 'prev,next today',
                    center: 'title',
                    right: 'dayGridMonth,dayGridWeek,listMonth'
                },
                events: function(info, successCallback, failureCallback) {
                    $.ajax({
                        url: '?action=getCalendarEvents',
                        method: 'GET',
                        dataType: 'json',
                        success: function(r) {
                            if (r.success) {
                                fullEvents = r.events;
                                $('#countPlans').text(r.counts.plans);
                                $('#countPays').text(r.counts.payments);
                                applyFilter(successCallback);
                            } else { failureCallback(); }
                        },
                        error: function() { failureCallback(); }
                    });
                },
                eventContent: function(arg) {
                    let icon = escHtml(arg.event.extendedProps.icon || 'fa-calendar-day');
                    let html = `<div class="fc-event-main"><i class="fas ${icon}"></i> <span>${escHtml(arg.event.title)}</span></div>`;
                    return { html: html };
                },
                eventClick: function(info) {
                    const props = info.event.extendedProps;
                    const amountFormatted = new Intl.NumberFormat('en-US').format(props.amount || 0) + ' ' + escHtml(props.currency || '');
                    
                    Swal.fire({
                        title: escHtml(info.event.title),
                        html: `
                            <div style="text-align:left; font-size:14px; padding:20px; background:#f8fafc; border-radius:20px; border:1px solid #e2e8f0; box-shadow: inset 0 2px 10px rgba(0,0,0,0.02);">
                                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:15px;">
                                    <span style="background:${escHtml(info.event.backgroundColor)};color:#fff;padding:4px 12px;border-radius:20px;font-size:10px;font-weight:900;text-transform:uppercase;">${escHtml(props.type)}</span>
                                    <span style="color:#94a3b8; font-size:12px;">ID: #${escHtml(info.event.id.split('_').pop())}</span>
                                </div>
                                <p style="margin-bottom:12px; display:flex; align-items:center; gap:8px;"><i class="fas fa-user-tie" style="color:var(--brand-navy)"></i> <strong>Reference:</strong> ${escHtml(props.member)}</p>
                                <p style="margin-bottom:12px; display:flex; align-items:center; gap:8px;"><i class="fas fa-coins" style="color:var(--brand-orange)"></i> <strong>Financials:</strong> <span style="color:var(--brand-orange); font-weight:900; font-size:16px;">${amountFormatted}</span></p>
                                <p style="margin-bottom:0; display:flex; align-items:center; gap:8px;"><i class="far fa-calendar-alt" style="color:#64748b"></i> <strong>Locked Date:</strong> ${info.event.start ? escHtml(info.event.start.toLocaleDateString('en-US', {month:'long', day:'numeric', year:'numeric'})) : '—'}</p>
                            </div>
                        `,
                        showCancelButton: true,
                        confirmButtonText: 'Open Full Insight',
                        confirmButtonColor: '#2563eb',
                        cancelButtonText: 'Dismiss',
                        showCloseButton: true,
                        background: '#fff',
                        backdrop: `rgba(15,23,42,0.1) blur(8px)`
                    }).then((result) => {
                        if (result.isConfirmed) {
                            window.location.href = props.link;
                        }
                    });
                },
                dayMaxEvents: 4
            });

            calendar.render();

            function applyFilter(callback) {
                if (activeType === 'all') {
                    callback(fullEvents);
                } else {
                    callback(fullEvents.filter(e => e.extendedProps.type === activeType));
                }
            }

            $('.filter-pill').on('click', function() {
                $('.filter-pill').removeClass('active');
                $(this).addClass('active');
                activeType = $(this).data('type');
                calendar.refetchEvents();
            });
        });
    </script>
</body>
</html>
