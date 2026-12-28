<?php
/**
 * Developed by Renatus Bernard
 * Website: https://wolinet.com
 *
 * AI Chat Assistant - Admin & Customer Support
 */

require_once '../../core/config.php';

use Core\Middleware\AuthMiddleware;
use Core\Middleware\OwnershipValidator;
use Core\Helpers\SecurityHelper;

AuthMiddleware::requireAuth();
AuthMiddleware::requirePermission('ai.chat.use');

$username  = $_SESSION['username'];
$user_id   = (int)$_SESSION['user_id'];
$full_name = isset($_SESSION['full_name']) ? $_SESSION['full_name'] : $username;
$current_page = 'ai_chat';

// AJAX handlers
if (isset($_POST['action'])) {
    header('Content-Type: application/json');
    SecurityHelper::requireValidCSRF();
    $conn = getDBConnection();

    switch ($_POST['action']) {

        case 'ask':
            $question = trim((string)($_POST['question'] ?? ''));
            $imageData = $_POST['image_data'] ?? null;
            $sessionId = !empty($_POST['session_id']) ? (int)$_POST['session_id'] : 0;
            
            if (empty($question) && empty($imageData)) {
                echo json_encode(['success' => false, 'message' => 'No input provided']);
                exit();
            }

            // Verify ownership if existing session_id supplied
            if ($sessionId > 0) {
                $chk = $conn->prepare("SELECT id FROM ai_sessions WHERE id = ? AND user_id = ? LIMIT 1");
                $chk->bind_param("ii", $sessionId, $user_id);
                $chk->execute();
                if ($chk->get_result()->num_rows === 0) {
                    $chk->close();
                    http_response_code(403);
                    echo json_encode(['success' => false, 'message' => 'Unauthorized session access']);
                    exit();
                }
                $chk->close();
            } else {
                $stmt = $conn->prepare("INSERT INTO ai_sessions (user_id, title) VALUES (?, ?)");
                $title = substr($question !== '' ? $question : 'Image Query', 0, 50);
                $stmt->bind_param("is", $user_id, $title);
                $stmt->execute();
                $sessionId = $conn->insert_id;
                $stmt->close();
            }

            // Save user message
            saveAiMessage($sessionId, 'user', $question, !empty($imageData));

            $api_key = getSetting('gemini_api_key', '');
            if (empty($api_key)) {
                echo json_encode(['success' => false, 'message' => 'Gemini API key not configured.']);
                exit();
            }

            // Get context and history scoped by user
            $context = gatherDbContext(OwnershipValidator::isElevated(), $user_id);
            
            // Fetch history from DB using prepared statement
            $contents = [];
            $histStmt = $conn->prepare("SELECT role, content FROM ai_messages WHERE session_id = ? ORDER BY id ASC");
            $histStmt->bind_param("i", $sessionId);
            $histStmt->execute();
            $res = $histStmt->get_result();
            while ($row = $res->fetch_assoc()) {
                $contents[] = [
                    'role' => ($row['role'] === 'user') ? 'user' : 'model',
                    'parts' => [['text' => $row['content']]]
                ];
            }
            $histStmt->close();

            // Add current parts if they weren't in DB yet (e.g. image)
            // Actually, best to save and then fetch. But images are large.
            // For now, let's stick to the current logic but ensure model role is mapped.

            $system_instruction = [
                'parts' => [[
                    'text' => "You are 'Studio Genius', an elite Studio Setup & Business Strategy Consultant. You have READ-ONLY access to the current business data.\n\n" .
                              "1. FINANCIAL VISUALIZATIONS (CRITICAL):\n" .
                              "- When the user asks for trends, breakdowns, or comparisons, provide an explanation followed by a JSON block exactly like this:\n" .
                              "```json\n" .
                              "{\n" .
                              "  \"chartData\": {\n" .
                              "    \"type\": \"line|bar|pie\",\n" .
                              "    \"labels\": [\"Jan\", \"Feb\", ...],\n" .
                              "    \"datasets\": [{\n" .
                              "      \"label\": \"Revenue\",\n" .
                              "      \"data\": [100, 200, ...],\n" .
                              "      \"backgroundColor\": \"rgba(255, 122, 0, 0.2)\",\n" .
                              "      \"borderColor\": \"rgba(255, 122, 0, 1)\",\n" .
                              "      \"borderWidth\": 2\n" .
                              "    }]\n" .
                              "  }\n" .
                              "}\n" .
                              "```\n\n" .
                              "2. BILINGUAL SUPPORT:\n" .
                              "- Support both English and Swahili. If the user asks in Swahili, respond primarily in Swahili but provide technical details in English if needed.\n\n" .
                              "3. PROACTIVE BRIEFING:\n" .
                              "- If this is the start of a session, provide a 'Genius Briefing': a 3nd-person summary of urgent items (expiring installments, overdue payments, low stock) before answering the specific question.\n\n" .
                              "4. DATABASE CONTEXT:\n" . $context
                ]]
            ];

            $payload = [
                'system_instruction' => $system_instruction,
                'contents' => $contents,
                'generationConfig' => ['temperature' => 0.5, 'maxOutputTokens' => 4096]
            ];

            $url = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent?key=' . urlencode($api_key);
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode($payload),
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_SSL_VERIFYPEER => !defined('DEBUG_MODE') || !DEBUG_MODE
            ]);

            $response = curl_exec($ch);
            $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $data = json_decode($response, true);
            curl_close($ch);

            if ($http_code === 200 && isset($data['candidates'][0]['content']['parts'][0]['text'])) {
                $answer = $data['candidates'][0]['content']['parts'][0]['text'];
                saveAiMessage($sessionId, 'model', $answer);
                echo json_encode(['success' => true, 'answer' => $answer, 'session_id' => $sessionId]);
                exit();
            }
            
            echo json_encode(['success' => false, 'message' => 'API Error: ' . ($data['error']['message'] ?? 'Unknown error')]);
            exit();

        case 'get_sessions':
            $stmt = $conn->prepare("SELECT id, title, created_at FROM ai_sessions WHERE user_id = ? ORDER BY created_at DESC");
            $stmt->bind_param("i", $user_id);
            $stmt->execute();
            $res = $stmt->get_result();
            $sessions = [];
            while ($row = $res->fetch_assoc()) $sessions[] = $row;
            $stmt->close();
            echo json_encode(['success' => true, 'sessions' => $sessions]);
            exit();

        case 'get_messages':
            $sid = intval($_POST['session_id'] ?? 0);
            $stmt = $conn->prepare("SELECT m.role, m.content, m.has_image, m.created_at FROM ai_messages m JOIN ai_sessions s ON s.id = m.session_id WHERE m.session_id = ? AND s.user_id = ? ORDER BY m.id ASC");
            $stmt->bind_param("ii", $sid, $user_id);
            $stmt->execute();
            $res = $stmt->get_result();
            $messages = [];
            while ($row = $res->fetch_assoc()) $messages[] = $row;
            $stmt->close();
            echo json_encode(['success' => true, 'messages' => $messages]);
            exit();

        case 'delete_session':
            $sid = intval($_POST['session_id'] ?? 0);
            $stmt = $conn->prepare("DELETE FROM ai_sessions WHERE id = ? AND user_id = ?");
            $stmt->bind_param("ii", $sid, $user_id);
            $stmt->execute();
            $stmt->close();
            echo json_encode(['success' => true]);
            exit();

        default:
            echo json_encode(['success' => false, 'message' => 'Invalid action']);
            exit();
    }
}

// DB context builder - gathers live data scoped by permission and user
function gatherDbContext(bool $isAdmin = false, int $userId = 0) {
    $conn = getDBConnection();
    $currency = getCurrency();
    $ctx = "User Context: " . ($isAdmin ? "Elevated Staff/Admin" : "Customer") . "\n";
    $ctx .= "Currency: $currency\n\n";

    // Live installment plan summary
    $planWhere = $isAdmin ? "" : " WHERE ip.user_id = ?";
    $sumSql = "SELECT COUNT(*) AS total,
        SUM(CASE WHEN ip.plan_status = 'active' THEN 1 ELSE 0 END) AS active,
        SUM(CASE WHEN ip.plan_status = 'pending' THEN 1 ELSE 0 END) AS pending,
        SUM(CASE WHEN ip.plan_status = 'near_expiry' THEN 1 ELSE 0 END) AS near_expiry,
        SUM(CASE WHEN ip.plan_status = 'expired' THEN 1 ELSE 0 END) AS expired,
        SUM(CASE WHEN ip.plan_status = 'completed' THEN 1 ELSE 0 END) AS completed,
        COALESCE(SUM(CASE WHEN ip.plan_status != 'canceled' THEN ip.total_amount ELSE 0 END), 0) AS total_plan_value
        FROM installment_plans ip" . $planWhere;
    $stmt = $conn->prepare($sumSql);
    if (!$isAdmin) $stmt->bind_param("i", $userId);
    $stmt->execute();
    $stats = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $ctx .= "INSTALLMENT PLANS OVERVIEW:\n";
    $ctx .= "Total: " . ($stats['total'] ?? 0) . ", Active: " . ($stats['active'] ?? 0) . ", Pending: " . ($stats['pending'] ?? 0)
         . ", Near Expiry: " . ($stats['near_expiry'] ?? 0) . ", Expired: " . ($stats['expired'] ?? 0) . ", Completed: " . ($stats['completed'] ?? 0) . "\n";
    $ctx .= "Total Active/Completed Plan Value: {$currency} " . round((float)($stats['total_plan_value'] ?? 0), 2) . "\n\n";

    // Latest installment plans
    $listSql = "SELECT ip.plan_id, ip.product_name, ip.total_amount, ip.initial_deposit_amount,
                       ip.start_date, ip.end_date, ip.plan_status, u.full_name AS member_name,
                       COALESCE((SELECT SUM(ipp.amount - COALESCE(ipp.refunded_amount, 0))
                                 FROM installment_plan_payments ipp
                                 WHERE ipp.plan_id = ip.plan_id AND ipp.payment_status = 'paid'), 0) AS paid_amount
                FROM installment_plans ip
                JOIN users u ON u.user_id = ip.user_id" . $planWhere . "
                ORDER BY ip.plan_id DESC LIMIT 100";
    $stmt = $conn->prepare($listSql);
    if (!$isAdmin) $stmt->bind_param("i", $userId);
    $stmt->execute();
    $res = $stmt->get_result();
    $ctx .= "INSTALLMENT PLANS (LATEST 100):\nPlanID | Member | Product | Start | End | Total | Paid | Status\n";
    while ($row = $res->fetch_assoc()) {
        $ctx .= "#{$row['plan_id']} | " . ($isAdmin ? $row['member_name'] : 'Self') . " | {$row['product_name']} | {$row['start_date']} | {$row['end_date']} | {$row['total_amount']} | {$row['paid_amount']} | {$row['plan_status']}\n";
    }
    $stmt->close();

    // Recent payments
    $payWhere = $isAdmin ? "" : " WHERE ip.user_id = ?";
    $paySql = "SELECT ipp.payment_id, ipp.plan_id, ipp.amount, ipp.payment_method, ipp.payment_status, ipp.paid_at, ipp.created_at,
                      ip.product_name, u.full_name AS member_name
               FROM installment_plan_payments ipp
               JOIN installment_plans ip ON ip.plan_id = ipp.plan_id
               JOIN users u ON u.user_id = ip.user_id" . $payWhere . "
               ORDER BY ipp.payment_id DESC LIMIT 100";
    $stmt = $conn->prepare($paySql);
    if (!$isAdmin) $stmt->bind_param("i", $userId);
    $stmt->execute();
    $res = $stmt->get_result();
    $ctx .= "\nPAYMENTS (LATEST 100):\n";
    while ($row = $res->fetch_assoc()) {
        $dt = $row['paid_at'] ?? $row['created_at'];
        $ctx .= "#{$row['payment_id']} Plan#{$row['plan_id']} (" . ($isAdmin ? $row['member_name'] : 'Self') . ") | {$row['product_name']} | {$currency} {$row['amount']} | {$row['payment_method']} | {$row['payment_status']} | {$dt}\n";
    }
    $stmt->close();

    // Active catalog products (safe summary for all chat users)
    $r = $conn->query("SELECT product_id, product_name, category, selling_price, is_in_stock FROM products WHERE is_active = 1 ORDER BY display_order, product_name LIMIT 100");
    $ctx .= "\nACTIVE PRODUCT CATALOG:\n";
    while ($r && $row = $r->fetch_assoc()) {
        $ctx .= "#{$row['product_id']} {$row['product_name']} ({$row['category']}) | Price: {$currency} " . round((float)$row['selling_price'], 2) . " | In Stock: " . ($row['is_in_stock'] ? 'Yes' : 'No') . "\n";
    }

    if ($isAdmin) {
        $r = $conn->query("SELECT DATE_FORMAT(COALESCE(paid_at, created_at), '%Y-%m') AS month, COUNT(*) AS tx_count, COALESCE(SUM(amount - COALESCE(refunded_amount, 0)), 0) AS revenue
                           FROM installment_plan_payments
                           WHERE payment_status = 'paid' AND COALESCE(paid_at, created_at) >= DATE_SUB(CURDATE(), INTERVAL 12 MONTH)
                           GROUP BY month ORDER BY month ASC");
        $ctx .= "\nMONTHLY PAID REVENUE (LAST 12 MONTHS):\n";
        while ($r && $row = $r->fetch_assoc()) {
            $ctx .= "{$row['month']} | Tx: {$row['tx_count']} | Revenue: {$currency} " . round((float)$row['revenue'], 2) . "\n";
        }

        $r = $conn->query("SELECT username, action, details, timestamp FROM activity_logs ORDER BY id DESC LIMIT 30");
        $ctx .= "\nRECENT ACTIVITY (last 30):\n";
        while ($r && $row = $r->fetch_assoc()) {
            $ctx .= "[{$row['timestamp']}] {$row['username']}: {$row['action']} - " . substr($row['details'] ?? '', 0, 120) . "\n";
        }
    }

    return $ctx;
}

// Helper to save messages
function saveAiMessage($sid, $role, $content, $hasImage = false) {
    $conn = getDBConnection();
    $stmt = $conn->prepare("INSERT INTO ai_messages (session_id, role, content, has_image) VALUES (?, ?, ?, ?)");
    $stmt->bind_param("issi", $sid, $role, $content, $hasImage);
    $stmt->execute();
    $stmt->close();
}

$branding = getSiteBranding();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?php echo htmlspecialchars(generateCSRFToken(), ENT_QUOTES, 'UTF-8'); ?>">
    <title>AI Chat - Studio Expert</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>assets/css/main.css?v=7.0">
    <script src="<?php echo BASE_URL; ?>assets/vendor/sweetalert2/sweetalert2.all.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/marked/12.0.2/marked.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.1/chart.umd.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js"></script>
    <style>
        :root {
            --brand-primary: #FF7A00;
            --brand-dark: #111111;
            --bg-main: #ffffff;
            --user-bubble: #f1f5f9;
            --text-main: #111827;
            --text-muted: #6b7280;
            --border-light: #e5e7eb;
        }

        body {
            background-color: var(--bg-main);
            color: var(--text-main);
            font-family: 'Segoe UI', 'Open Sans', sans-serif;
            margin: 0;
            padding: 0;
        }

        .app-container { display: flex; height: 100vh; overflow: hidden; background: #f8f9fa; }
        
        /* AI Sidebar Styles */
        .ai-sidebar {
            width: 260px;
            background: #fdfdfd;
            border-right: 1px solid var(--border-light);
            display: flex;
            flex-direction: column;
            transition: all 0.3s ease;
            z-index: 100;
        }
        
        .ai-sidebar.collapsed { width: 0; overflow: hidden; border-right: none; }
        
        .sidebar-header {
            padding: 20px;
            border-bottom: 1px solid var(--border-light);
        }
        
        .new-chat-btn {
            width: 100%;
            padding: 10px;
            background: var(--brand-dark);
            color: white;
            border: none;
            border-radius: 8px;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
            font-weight: 600;
            transition: 0.2s;
        }
        
        .new-chat-btn:hover { background: #333; transform: translateY(-1px); }
        
        .session-list {
            flex: 1;
            overflow-y: auto;
            padding: 10px;
        }
        
        .session-item {
            padding: 12px;
            border-radius: 8px;
            cursor: pointer;
            margin-bottom: 5px;
            display: flex;
            align-items: center;
            gap: 10px;
            color: var(--text-main);
            font-size: 0.9rem;
            transition: 0.2s;
            position: relative;
        }
        
        .session-item:hover { background: #f1f5f9; }
        .session-item.active { background: #e2e8f0; font-weight: 600; }
        
        .session-item i { color: var(--text-muted); font-size: 0.8rem; }
        
        .session-delete {
            position: absolute;
            right: 10px;
            display: none;
            color: #ef4444;
            cursor: pointer;
        }
        
        .session-item:hover .session-delete { display: block; }

        .main-content { 
            flex: 1; 
            display: flex; 
            flex-direction: column; 
            background: #ffffff;
            position: relative;
            box-shadow: -5px 0 15px rgba(0,0,0,0.02);
        }
        
        .chat-header {
            padding: 16px 24px;
            border-bottom: 1px solid var(--border-light);
            display: flex;
            justify-content: space-between;
            align-items: center;
            background: #ffffff;
            z-index: 10;
        }

        .chat-header h1 {
            font-size: 1.1rem;
            font-weight: 600;
            margin: 0;
            display: flex;
            align-items: center;
            gap: 10px;
            color: var(--brand-dark);
        }

        .chat-container {
            flex: 1;
            overflow-y: auto;
            padding: 20px 0 120px 0; /* Extra bottom padding for fixed input */
            display: flex;
            flex-direction: column;
            width: 100%;
            max-width: 800px;
            margin: 0 auto;
        }

        .chat-messages {
            display: flex;
            flex-direction: column;
            gap: 24px;
            padding: 0 20px;
        }

        /* Message Bubbles */
        .chat-msg {
            max-width: 85%;
            display: flex;
            flex-direction: column;
            animation: fadeIn 0.4s ease-out;
        }

        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(10px); }
            to { opacity: 1; transform: translateY(0); }
        }

        .chat-msg.user {
            align-self: flex-end;
            align-items: flex-end;
        }

        .chat-msg.user .msg-inner {
            background: var(--user-bubble);
            padding: 12px 18px;
            border-radius: 20px;
            border-bottom-right-radius: 4px;
            color: var(--text-main);
            font-size: 1rem;
            box-shadow: 0 1px 2px rgba(0,0,0,0.05);
        }

        .chat-msg.ai {
            align-self: flex-start;
            align-items: flex-start;
            width: 100%;
            max-width: 100%;
        }

        .chat-msg.ai .msg-inner {
            background: transparent;
            padding: 0;
            color: var(--text-main);
            font-size: 1rem;
            line-height: 1.6;
        }

        .msg-content p { margin: 0 0 12px 0; }
        .msg-content p:last-child { margin-bottom: 0; }

        /* Assistant Actions */
        .ai-actions {
            display: flex;
            gap: 12px;
            margin-top: 12px;
            color: var(--text-muted);
        }

        .ai-action-btn {
            background: none;
            border: none;
            color: var(--text-muted);
            cursor: pointer;
            font-size: 0.9rem;
            padding: 4px;
            transition: color 0.2s;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .ai-action-btn:hover { color: var(--brand-primary); }

        /* Input Area (ChatGPT Style) */
        .fixed-input-container {
            position: absolute;
            bottom: 0;
            left: 0;
            right: 0;
            padding: 20px;
            background: linear-gradient(to top, #ffffff 70%, rgba(255,255,255,0));
            z-index: 20;
        }

        .input-wrapper {
            max-width: 800px;
            margin: 0 auto;
            background: #ffffff;
            border: 1px solid var(--border-light);
            border-radius: 28px;
            display: flex;
            align-items: center;
            padding: 6px 6px 6px 16px;
            box-shadow: 0 4px 12px rgba(0,0,0,0.05);
            transition: border-color 0.2s, box-shadow 0.2s;
        }

        .input-wrapper:focus-within {
            border-color: var(--brand-primary);
            box-shadow: 0 4px 15px rgba(0,0,0,0.08);
        }

        .input-wrapper input {
            flex: 1;
            border: none;
            outline: none;
            padding: 10px 0;
            font-size: 1rem;
            color: var(--text-main);
            background: transparent;
        }

        .input-actions {
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .input-btn {
            background: #f3f4f6;
            border: none;
            color: var(--text-muted);
            width: 36px;
            height: 36px;
            border-radius: 50%;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            transition: 0.2s;
        }

        .input-btn:hover { background: #e5e7eb; color: var(--brand-dark); }
        
        .send-btn-circle {
            background: var(--brand-dark);
            color: #ffffff;
            width: 40px;
            height: 40px;
            border-radius: 50%;
            border: none;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            transition: 0.2s;
        }

        .send-btn-circle:hover { transform: scale(1.05); background: #000; }
        .send-btn-circle i { font-size: 1rem; }

        /* Scrollbar */
        #chatScrollContainer::-webkit-scrollbar { width: 5px; }
        #chatScrollContainer::-webkit-scrollbar-track { background: transparent; }
        #chatScrollContainer::-webkit-scrollbar-thumb { background: #d1d5db; border-radius: 10px; }
        
        /* Markdown Overrides */
        .msg-content table { width: 100%; border-collapse: collapse; margin: 16px 0; border: 1px solid var(--border-light); }
        .msg-content th, .msg-content td { padding: 12px; border: 1px solid var(--border-light); text-align: left; }
        .msg-content th { background: #f9fafb; font-weight: 600; }
        .msg-content pre { background: #1e293b; color: #f8fafc; padding: 16px; border-radius: 12px; overflow-x: auto; margin: 16px 0; }
        .msg-content code { font-family: 'Consolas', monospace; font-size: 0.9em; }

        /* Suggestion Chips */
        .suggestions-container {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            justify-content: center;
            margin-top: 30px;
        }
        .suggest-chip {
            background: #ffffff;
            border: 1px solid var(--border-light);
            color: var(--text-main);
            padding: 8px 16px;
            border-radius: 20px;
            font-size: 0.85rem;
            cursor: pointer;
            transition: 0.2s;
        }
        .suggest-chip:hover { border-color: var(--brand-primary); background: #fffcf9; }

        .image-preview-float {
            position: absolute;
            bottom: 85px;
            left: 20px;
            display: none;
            background: white;
            padding: 4px;
            border-radius: 12px;
            box-shadow: 0 4px 12px rgba(0,0,0,0.1);
            border: 1px solid var(--border-light);
            z-index: 30;
        }
        .image-preview-float img { height: 80px; border-radius: 8px; }
        .remove-img-btn {
            position: absolute;
            top: -8px;
            right: -8px;
            background: #ef4444;
            color: white;
            border: none;
            width: 20px;
            height: 20px;
            border-radius: 50%;
            font-size: 10px;
            cursor: pointer;
        }
        
        @media (max-width: 640px) {
            .chat-msg { max-width: 90%; }
            .fixed-input-container { padding: 12px; }
        }
    </style>
</head>
<body>
    <?php include '../system/mobile-menu.php'; ?>
    <div class="app-container">
        <?php include '../system/sidebar.php'; ?>
        
        <!-- AI Sidebar -->
        <div class="ai-sidebar" id="aiSidebar">
            <div class="sidebar-header">
                <button class="new-chat-btn" onclick="startNewChat()">
                    <i class="fas fa-plus"></i> New Chat
                </button>
            </div>
            <div class="session-list" id="sessionList">
                <!-- Sessions will be loaded here -->
            </div>
        </div>
        
        <div class="main-content">
            <div class="chat-header">
                <div style="display:flex; align-items:center; gap:15px;">
                    <button id="sidebarToggle" class="ai-action-btn" title="Toggle Sidebar">
                        <i class="fas fa-bars"></i>
                    </button>
                    <h1><i class="fas fa-robot" style="color: var(--brand-primary);"></i> Studio Genius</h1>
                </div>
                <div style="display:flex; gap:20px; align-items:center;">
                    <label style="display:flex; gap:8px; align-items:center; cursor:pointer; font-size:0.85rem; color:var(--text-muted);">
                        <input type="checkbox" id="ttsToggle">
                        <i class="fas fa-volume-up"></i> Voice
                    </label>
                    <?php include '../system/notifications_bell.php'; ?>
                </div>
            </div>

            <div class="chat-container" id="chatScrollContainer">
                <div class="chat-messages" id="chatMessages">
                    <div id="welcomeMsg" style="text-align:center; padding:60px 20px; max-width:600px; margin:0 auto;">
                        <i class="fas fa-comment-dots" style="font-size:3.5rem; color:#e2e8f0; margin-bottom:20px;"></i>
                        <h2 style="font-weight:700; color:var(--brand-dark);">Hey there! 👋</h2>
                        <p style="color:var(--text-muted); font-size:1.1rem;">I'm here to help with your studio business—what do you need help with today?</p>
                        
                        <div class="suggestions-container">
                            <button class="suggest-chip" onclick="setPrompt('How are my recent installments doing?')">Recent Installments</button>
                            <button class="suggest-chip" onclick="setPrompt('Summarize my top products.')">Top Products</button>
                            <button class="suggest-chip" onclick="setPrompt('Help me plan a budget setup.')">Budget Plan</button>
                            <button class="suggest-chip" onclick="setPrompt('Any expirations today?')">Daily Expirations</button>
                        </div>
                    </div>
                </div>
            </div>

            <div class="fixed-input-container">
                <div class="image-preview-float" id="imagePreviewContainer">
                    <img id="imagePreview" src="">
                    <button class="remove-img-btn" onclick="clearImage()"><i class="fas fa-times"></i></button>
                </div>

                <div class="input-wrapper">
                    <button class="ai-action-btn" onclick="document.getElementById('imageInput').click()" title="Attach">
                         <i class="fas fa-plus"></i>
                    </button>
                    <input type="file" id="imageInput" hidden accept="image/*" onchange="handleImage(this)">
                    
                    <input type="text" id="chatInput" placeholder="Ask anything..." 
                           autocomplete="off" onkeydown="if(event.key==='Enter' && !event.shiftKey){sendMessage();}">
                    
                    <div class="input-actions">
                        <button class="input-btn" id="micBtn" onclick="toggleSpeech()" title="Voice Input">
                            <i class="fas fa-microphone"></i>
                        </button>
                        <button class="send-btn-circle" id="sendBtn" onclick="sendMessage()">
                            <i class="fas fa-arrow-up"></i>
                        </button>
                    </div>
                </div>
                <p style="text-align:center; font-size:0.75rem; color:var(--text-muted); margin-top:8px;">
                    Studio Genius can make mistakes. Verify important business data.
                </p>
            </div>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script>
    $.ajaxSetup({
        headers: {
            'X-CSRF-Token': $('meta[name="csrf-token"]').attr('content') || ''
        }
    });
    var chatHistory = [];
    var currentImageData = null;
    var recognition = null;
    var isRecording = false;
    var currentSessionId = null;

    $(document).ready(function() {
        loadSessions();
        
        $('#sidebarToggle').on('click', function() {
            $('#aiSidebar').toggleClass('collapsed');
        });
    });

    function loadSessions() {
        $.post('?', { action: 'get_sessions' }, function(r) {
            if (r.success) {
                var html = '';
                r.sessions.forEach(function(s) {
                    html += '<div class="session-item" data-id="' + s.id + '" onclick="loadSession(' + s.id + ')">';
                    html += '<i class="fas fa-comment-alt"></i>';
                    html += '<span>' + esc(s.title) + '</span>';
                    html += '<i class="fas fa-trash session-delete" onclick="deleteSession(event, ' + s.id + ')"></i>';
                    html += '</div>';
                });
                $('#sessionList').html(html);
            }
        }, 'json');
    }

    function loadSession(sid) {
        currentSessionId = sid;
        $('.session-item').removeClass('active');
        $('.session-item[data-id="' + sid + '"]').addClass('active');
        $('#chatMessages').html('');
        $('#welcomeMsg').hide();
        
        $.post('?', { action: 'get_messages', session_id: sid }, function(r) {
            if (r.success) {
                r.messages.forEach(function(m) {
                    addBubble(m.content, m.role === 'user' ? 'user' : 'ai', null, !!Number(m.has_image));
                });
                scrollToBottom();
            }
        }, 'json');
    }

    function startNewChat() {
        currentSessionId = null;
        $('.session-item').removeClass('active');
        $('#chatMessages').html('');
        $('#welcomeMsg').show();
        chatHistory = [];
    }

    function deleteSession(e, sid) {
        e.stopPropagation();
        Swal.fire({
            title: 'Delete this chat?',
            text: 'This conversation cannot be recovered.',
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#ef4444',
            confirmButtonText: 'Delete'
        }).then(function(res) {
            if (!res.isConfirmed) return;
            $.post('?', { action: 'delete_session', session_id: sid }, function(r) {
                if (r.success) {
                    if (currentSessionId === sid) startNewChat();
                    loadSessions();
                }
            }, 'json');
        });
    }

    // --- Voice Support ---
    if ('webkitSpeechRecognition' in window || 'SpeechRecognition' in window) {
        var SpeechRecognition = window.SpeechRecognition || window.webkitSpeechRecognition;
        recognition = new SpeechRecognition();
        recognition.continuous = false;
        recognition.lang = 'en-US';

        recognition.onstart = () => {
            isRecording = true;
            document.getElementById('micBtn').classList.add('active');
        };
        recognition.onresult = (e) => {
            document.getElementById('chatInput').value = e.results[0][0].transcript;
        };
        recognition.onend = () => {
            isRecording = false;
            document.getElementById('micBtn').classList.remove('active');
        };
    }

    function toggleSpeech() {
        if (!recognition) return;
        isRecording ? recognition.stop() : recognition.start();
    }

    function speak(text) {
        if (!document.getElementById('ttsToggle').checked) return;
        if (!window.speechSynthesis) return;
        window.speechSynthesis.cancel();
        var utterance = new SpeechSynthesisUtterance(text.replace(/<[^>]*>/g, '').replace(/[#*|`]/g, ''));
        window.speechSynthesis.speak(utterance);
    }

    // --- Images ---
    function handleImage(input) {
        if (input.files && input.files[0]) {
            var reader = new FileReader();
            reader.onload = (e) => {
                currentImageData = e.target.result;
                document.getElementById('imagePreview').src = currentImageData;
                document.getElementById('imagePreviewContainer').style.display = 'block';
            };
            reader.readAsDataURL(input.files[0]);
        }
    }
    function clearImage() {
        currentImageData = null;
        document.getElementById('imageInput').value = '';
        document.getElementById('imagePreviewContainer').style.display = 'none';
    }

    // --- Messaging ---
    function sendMessage() {
        var input = document.getElementById('chatInput');
        var question = input.value.trim();
        var img = currentImageData;
        if (!question && !img) return;

        $('#welcomeMsg').hide();
        addBubble(question, 'user', img);
        input.value = '';
        clearImage();

        var historySnapshot = JSON.stringify(chatHistory.slice(-10));
        chatHistory.push({ role: 'user', text: question });

        var messages = document.getElementById('chatMessages');
        var typing = $('<div class="chat-msg ai"><em>Thinking...</em></div>');
        $('#chatMessages').append(typing);
        scrollToBottom();

        $.post('?', { 
            action: 'ask', 
            question: question, 
            session_id: currentSessionId,
            image_data: img 
        }, function(r) {
            typing.remove();
            if (r.success) {
                if (!currentSessionId) {
                    currentSessionId = r.session_id;
                    loadSessions();
                }
                addBubble(r.answer, 'ai');
                chatHistory.push({ role: 'model', text: r.answer });
                speak(r.answer);
            } else {
                addBubble(r.message || 'Error', 'error');
            }
            scrollToBottom();
        }, 'json').fail(function() {
            typing.remove();
            addBubble('Connection lost.', 'error');
        });
    }

    function addBubble(text, type, img = null, hadImageAttachment = false) {
        var html = '<div class="chat-msg ' + type + '">';
        html += '<div class="msg-inner">';
        if (img && type === 'user') html += '<img src="' + esc(img) + '" class="message-image" style="max-width:200px; border-radius:10px; margin-bottom:8px;">';
        else if (hadImageAttachment && type === 'user') html += '<div style="font-size:0.75rem; color:var(--text-muted); margin-bottom:4px;"><i class="fas fa-image"></i> [Image attached]</div>';
        
        if (type === 'ai') {
            html += '<div class="msg-content">' + formatText(text) + '</div>';
            // Assistant Actions (ChatGPT Style)
            html += '<div class="ai-actions">';
            html += '<button class="ai-action-btn" onclick="copyMsg(this)" title="Copy"><i class="far fa-copy"></i></button>';
            html += '<button class="ai-action-btn" onclick="exportMsg(this)" title="Export PDF"><i class="far fa-file-pdf"></i></button>';
            html += '<button class="ai-action-btn" title="Like"><i class="far fa-thumbs-up"></i></button>';
            html += '<button class="ai-action-btn" title="Dislike"><i class="far fa-thumbs-down"></i></button>';
            html += '<button class="ai-action-btn" onclick="regenerateLast()" title="Regenerate"><i class="fas fa-redo"></i></button>';
            html += '<button class="ai-action-btn" title="More"><i class="fas fa-ellipsis-h"></i></button>';
            html += '</div>';
        } else {
            html += '<div class="msg-content">' + esc(text) + '</div>';
        }
        html += '</div></div>';
        
        $('#chatMessages').append(html);
        scrollToBottom();
    }

    function regenerateLast() {
        if (chatHistory.length > 0) {
            let lastUserMsg = chatHistory.filter(m => m.role === 'user').pop();
            if (lastUserMsg) {
                document.getElementById('chatInput').value = lastUserMsg.text;
                sendMessage();
            }
        }
    }

    function formatText(t) {
        if (!window.marked) return esc(t).replace(/\n/g, '<br>');
        
        // Detect Chart Data JSON
        const chartRegex = /```json\n([\s\S]*?"chartData"[\s\S]*?)\n```/g;
        let match;
        let processedText = t;
        
        while ((match = chartRegex.exec(t)) !== null) {
            try {
                const data = JSON.parse(match[1]);
                if (data.chartData) {
                    const canvasId = 'chart-' + Math.random().toString(36).substr(2, 9);
                    const chartHtml = '<div style="margin:20px 0; background:#f9fafb; padding:15px; border-radius:12px; border:1px solid var(--border-light);">' +
                                    '<canvas id="' + canvasId + '" style="max-height:300px;"></canvas>' +
                                    '</div>';
                    processedText = processedText.replace(match[0], chartHtml);
                    
                    // Render chart after DOM update
                    setTimeout(() => {
                        const ctx = document.getElementById(canvasId).getContext('2d');
                        new Chart(ctx, {
                            type: data.chartData.type || 'bar',
                            data: {
                                labels: data.chartData.labels,
                                datasets: data.chartData.datasets
                            },
                            options: {
                                responsive: true,
                                maintainAspectRatio: false,
                                plugins: { legend: { position: 'bottom' } }
                            }
                        });
                    }, 100);
                }
            } catch (e) { console.error('Chart parsing error:', e); }
        }
        
        return sanitizeMarkdownHtml(marked.parse(processedText));
    }

    function sanitizeMarkdownHtml(dirty) {
        const tpl = document.createElement('template');
        tpl.innerHTML = String(dirty || '');
        tpl.content.querySelectorAll('script,iframe,object,embed,style,link,meta').forEach(el => el.remove());
        tpl.content.querySelectorAll('*').forEach(el => {
            [...el.attributes].forEach(attr => {
                if (/^on/i.test(attr.name) || /javascript:/i.test(attr.value)) {
                    el.removeAttribute(attr.name);
                }
            });
        });
        return tpl.innerHTML;
    }

    function esc(s) {
        return String(s ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#39;');
    }

    function copyMsg(btn) {
        var content = $(btn).closest('.chat-msg').find('.msg-content').text();
        navigator.clipboard.writeText(content).then(function() {
            var oldHtml = $(btn).html();
            $(btn).html('<i class="fas fa-check"></i> Copied');
            setTimeout(() => $(btn).html(oldHtml), 2000);
        });
    }

    function shareMsg(btn) {
        var content = $(btn).closest('.chat-msg').find('.msg-content').text();
        if (navigator.share) {
            navigator.share({
                title: 'AI Studio Assistant Insight',
                text: content
            }).catch(console.error);
        } else {
            copyMsg(btn);
            Swal.fire({ icon: 'info', title: 'Copied', text: 'Sharing not supported on this browser. Content copied to clipboard!' });
        }
    }

    function exportMsg(btn) {
        var content = $(btn).closest('.chat-msg').find('.msg-content')[0];
        var opt = {
            margin: 1,
            filename: 'StudioGenius_Report_' + new Date().getTime() + '.pdf',
            image: { type: 'jpeg', quality: 0.98 },
            html2canvas: { scale: 2 },
            jsPDF: { unit: 'in', format: 'letter', orientation: 'portrait' }
        };
        html2pdf().from(content).set(opt).save();
    }

    function scrollToBottom() {
        var el = document.getElementById('chatScrollContainer');
        if (el) el.scrollTo({ top: el.scrollHeight, behavior: 'smooth' });
    }

    function scrollToTop() {
        var el = document.getElementById('chatScrollContainer');
        if (el) el.scrollTo({ top: 0, behavior: 'smooth' });
    }

    function setPrompt(txt) {
        document.getElementById('chatInput').value = txt;
        document.getElementById('chatInput').focus();
    }
    </script>
</body>
</html>
