<?php
/**
 * Developed by Renatus Bernard
 * Website: https://wolinet.com
 */

require_once '../../core/config.php';

// Admin only
use Core\Middleware\AuthMiddleware;

AuthMiddleware::requireAuth();
AuthMiddleware::requirePermission('manage_settings');$username = $_SESSION['username'];
$user_id = $_SESSION['user_id'];
$full_name = isset($_SESSION['full_name']) ? $_SESSION['full_name'] : $username;
$current_page = 'currencies';

// Handle AJAX requests
if (isset($_GET['action'])) {
    header('Content-Type: application/json');

    try {
        $mutatingActions = ['addCurrency', 'updateCurrency', 'toggleCurrencyActive', 'toggleCurrencyDefault', 'deleteCurrency'];
        if (in_array($_GET['action'], $mutatingActions, true)) {
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                echo json_encode(['success' => false, 'message' => 'Invalid request method']);
                exit();
            }
            \Core\Helpers\SecurityHelper::requireValidCSRF();
        }
        switch ($_GET['action']) {

            case 'getCurrencies':
                $conn = getDBConnection();
                $stmt = $conn->prepare("SELECT currency_id, code, name, symbol, exchange_rate, is_default, is_active, created_at FROM currencies ORDER BY is_default DESC, code ASC");
                $stmt->execute();
                $result = $stmt->get_result();

                $currencies = [];
                while ($row = $result->fetch_assoc()) {
                    $currencies[] = [
                        'currency_id'   => (int)$row['currency_id'],
                        'code'          => $row['code'],
                        'name'          => $row['name'],
                        'symbol'        => $row['symbol'],
                        'exchange_rate'  => (float)$row['exchange_rate'],
                        'is_default'    => (int)$row['is_default'],
                        'is_active'     => (int)$row['is_active'],
                        'created_at'    => date('M d, Y', strtotime($row['created_at']))
                    ];
                }

                $stmt->close();
                echo json_encode(['success' => true, 'data' => $currencies]);
                exit();

            case 'addCurrency':
                if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
                    exit();
                }

                $code          = isset($_POST['code']) ? strtoupper(trim($_POST['code'])) : '';
                $name          = isset($_POST['name']) ? trim($_POST['name']) : '';
                $symbol        = isset($_POST['symbol']) ? trim($_POST['symbol']) : '';
                $exchange_rate = isset($_POST['exchange_rate']) ? floatval($_POST['exchange_rate']) : 1;
                $is_default    = isset($_POST['is_default']) ? intval($_POST['is_default']) : 0;

                if (empty($code) || !preg_match('/^[A-Z]{3}$/', $code)) {
                    echo json_encode(['success' => false, 'message' => 'Currency code must be 3 uppercase letters (e.g. TZS, USD)']);
                    exit();
                }
                if (empty($name)) {
                    echo json_encode(['success' => false, 'message' => 'Currency name is required']);
                    exit();
                }
                if ($exchange_rate <= 0) {
                    echo json_encode(['success' => false, 'message' => 'Exchange rate must be greater than 0']);
                    exit();
                }

                $conn = getDBConnection();

                // unset prev default
                if ($is_default) {
                    $conn->query("UPDATE currencies SET is_default = 0");
                }

                $stmt = $conn->prepare("INSERT INTO currencies (code, name, symbol, exchange_rate, is_default, is_active) VALUES (?, ?, ?, ?, ?, 1)");
                $stmt->bind_param("sssdi", $code, $name, $symbol, $exchange_rate, $is_default);

                if ($stmt->execute()) {
                    logActivity($user_id, $username, 'Currency Created', "Created currency: $code ($name)");
                    $stmt->close();
                    echo json_encode(['success' => true, 'message' => 'Currency added successfully']);
                } else {
                    $errno = $conn->errno;
                    $stmt->close();
                    if ($errno === 1062) {
                        echo json_encode(['success' => false, 'message' => 'Currency code already exists']);
                    } else {
                        echo json_encode(['success' => false, 'message' => 'Failed to add currency']);
                    }
                }
                exit();

            case 'updateCurrency':
                if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
                    exit();
                }

                $currency_id   = isset($_POST['currency_id']) ? intval($_POST['currency_id']) : 0;
                $code          = isset($_POST['code']) ? strtoupper(trim($_POST['code'])) : '';
                $name          = isset($_POST['name']) ? trim($_POST['name']) : '';
                $symbol        = isset($_POST['symbol']) ? trim($_POST['symbol']) : '';
                $exchange_rate = isset($_POST['exchange_rate']) ? floatval($_POST['exchange_rate']) : 1;
                $is_default    = isset($_POST['is_default']) ? intval($_POST['is_default']) : 0;

                if ($currency_id <= 0 || empty($code) || !preg_match('/^[A-Z]{3}$/', $code) || empty($name)) {
                    echo json_encode(['success' => false, 'message' => 'Invalid input']);
                    exit();
                }
                if ($exchange_rate <= 0) {
                    echo json_encode(['success' => false, 'message' => 'Exchange rate must be greater than 0']);
                    exit();
                }

                $conn = getDBConnection();

                // unset prev default
                if ($is_default) {
                    $stmt = $conn->prepare("UPDATE currencies SET is_default = 0 WHERE currency_id != ?");
                    $stmt->bind_param("i", $currency_id);
                    $stmt->execute();
                    $stmt->close();
                }

                $stmt = $conn->prepare("UPDATE currencies SET code = ?, name = ?, symbol = ?, exchange_rate = ?, is_default = ? WHERE currency_id = ?");
                $stmt->bind_param("sssdii", $code, $name, $symbol, $exchange_rate, $is_default, $currency_id);

                if ($stmt->execute()) {
                    logActivity($user_id, $username, 'Currency Updated', "Updated currency: $code ($name)");
                    $stmt->close();
                    echo json_encode(['success' => true, 'message' => 'Currency updated successfully']);
                } else {
                    $errno = $conn->errno;
                    $stmt->close();
                    if ($errno === 1062) {
                        echo json_encode(['success' => false, 'message' => 'Currency code already exists']);
                    } else {
                        echo json_encode(['success' => false, 'message' => 'Failed to update currency']);
                    }
                }
                exit();

            case 'toggleCurrencyActive':
                if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
                    exit();
                }

                $currency_id = isset($_POST['id']) ? intval($_POST['id']) : 0;
                $is_active   = isset($_POST['is_active']) ? intval($_POST['is_active']) : 1;

                if ($currency_id <= 0) {
                    echo json_encode(['success' => false, 'message' => 'Invalid currency ID']);
                    exit();
                }

                $conn = getDBConnection();
                $stmt = $conn->prepare("UPDATE currencies SET is_active = ? WHERE currency_id = ?");
                $stmt->bind_param("ii", $is_active, $currency_id);

                if ($stmt->execute()) {
                    $label = $is_active ? 'Currency Activated' : 'Currency Deactivated';
                    logActivity($user_id, $username, $label, "Changed active status for currency_id $currency_id");
                    $stmt->close();
                    echo json_encode(['success' => true, 'message' => $is_active ? 'Currency activated' : 'Currency deactivated']);
                } else {
                    $stmt->close();
                    echo json_encode(['success' => false, 'message' => 'Failed to update status']);
                }
                exit();

            case 'toggleCurrencyDefault':
                if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
                    exit();
                }

                $currency_id = isset($_POST['id']) ? intval($_POST['id']) : 0;
                $is_default  = isset($_POST['is_default']) ? intval($_POST['is_default']) : 0;

                if ($currency_id <= 0) {
                    echo json_encode(['success' => false, 'message' => 'Invalid currency ID']);
                    exit();
                }

                $conn = getDBConnection();

                // unset all defaults first
                if ($is_default) {
                    $conn->query("UPDATE currencies SET is_default = 0");
                }

                $stmt = $conn->prepare("UPDATE currencies SET is_default = ? WHERE currency_id = ?");
                $stmt->bind_param("ii", $is_default, $currency_id);

                if ($stmt->execute()) {
                    $label = $is_default ? 'Set Default Currency' : 'Unset Default Currency';
                    logActivity($user_id, $username, $label, "currency_id $currency_id");
                    $stmt->close();
                    echo json_encode(['success' => true, 'message' => $is_default ? 'Set as default' : 'Default removed']);
                } else {
                    $stmt->close();
                    echo json_encode(['success' => false, 'message' => 'Failed to update default']);
                }
                exit();

            case 'deleteCurrency':
                if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
                    exit();
                }

                $currency_id = isset($_POST['id']) ? intval($_POST['id']) : 0;

                if ($currency_id <= 0) {
                    echo json_encode(['success' => false, 'message' => 'Invalid currency ID']);
                    exit();
                }

                $conn = getDBConnection();

                // check if default — can't delete default
                $stmt = $conn->prepare("SELECT code, is_default FROM currencies WHERE currency_id = ?");
                $stmt->bind_param("i", $currency_id);
                $stmt->execute();
                $result = $stmt->get_result();
                $cur = $result->fetch_assoc();
                $stmt->close();

                if (!$cur) {
                    echo json_encode(['success' => false, 'message' => 'Currency not found']);
                    exit();
                }
                if ($cur['is_default']) {
                    echo json_encode(['success' => false, 'message' => 'Cannot delete the default currency']);
                    exit();
                }

                $stmt = $conn->prepare("DELETE FROM currencies WHERE currency_id = ?");
                $stmt->bind_param("i", $currency_id);

                if ($stmt->execute()) {
                    logActivity($user_id, $username, 'Currency Deleted', "Deleted currency: " . $cur['code']);
                    $stmt->close();
                    echo json_encode(['success' => true, 'message' => 'Currency deleted successfully']);
                } else {
                    $stmt->close();
                    echo json_encode(['success' => false, 'message' => 'Failed to delete currency']);
                }
                exit();

            default:
                echo json_encode(['success' => false, 'message' => 'Invalid action']);
                exit();
        }
    } catch (Exception $e) {
        echo json_encode(\Core\Helpers\ErrorHelper::logAndRespond($e, 'Currencies'));
        exit();
    }
}

// Render HTML
?>
<!--
  Developed by Renatus Bernard
  Website: https://wolinet.com
-->
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <title>Currencies - Dashboard System</title>

    <!-- CDN Dependencies -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">

    <link rel="stylesheet" href="<?php echo BASE_URL; ?>assets/css/main.css?v=7.0">
    <style>
        .toggle { appearance: none; width: 44px; height: 24px; border-radius: 24px; background: #ccc; position: relative; cursor: pointer; transition: background .3s; border: none; outline: none; vertical-align: middle; }
        .toggle:checked { background: #FF7A00; }
        .toggle::before { content: ""; position: absolute; top: 2px; left: 2px; width: 20px; height: 20px; border-radius: 50%; background: #fff; transition: transform .3s; box-shadow: 0 1px 3px rgba(0,0,0,.2); }
        .toggle:checked::before { transform: translateX(20px); }
    </style>
</head>
<body>
    <?php include '../system/mobile-menu.php'; ?>

    <div class="app-container">
        <?php include '../system/sidebar.php'; ?>

        <!-- Main Content -->
        <div class="main-content">
            <div class="breadcrumb">
                <a href="../dashboard/"><i class="fas fa-home"></i> Dashboard</a>
                <span class="breadcrumb-sep">/</span>
                <span>Currencies</span>
            </div>
            <div class="header">
                <h1><i class="fas fa-coins"></i> Currencies</h1>
                <?php include '../system/notifications_bell.php'; ?>
            </div>

            <div class="data-section">
                <div class="section-header">
                    <h2><i class="fas fa-table"></i> Currencies</h2>
                    <div class="btn-group-inline">
                        <button class="btn btn-primary" onclick="loadCurrencies()">
                            <i class="fas fa-sync"></i> Refresh
                        </button>
                        <button class="btn btn-success" onclick="openAddModal()">
                            <i class="fas fa-plus"></i> Add Currency
                        </button>
                    </div>
                </div>

                <div class="table-scroll-hint">
                    <i class="fas fa-arrows-alt-h"></i> Swipe left/right to see all columns
                </div>
                <div class="table-responsive">
                    <table id="currenciesTable" class="display table-full-width"></table>
                </div>
            </div>
        </div>
    </div>

    <!-- Currency Modal -->
    <div class="modal-overlay" id="currencyModal">
        <div class="modal" onclick="event.stopPropagation()">
            <div class="modal-header">
                <h3 id="modalTitle"><i class="fas fa-coins"></i> Add Currency</h3>
                <button class="close-btn" onclick="closeModal()">
                    <i class="fas fa-times"></i>
                </button>
            </div>
            <div class="modal-body">
                <form id="currencyForm">
                    <input type="hidden" id="currencyId" name="currency_id">

                    <div class="form-grid">
                        <div class="form-group">
                            <label><i class="fas fa-code"></i> Currency Code *</label>
                            <input type="text" id="formCode" name="code" required maxlength="3" placeholder="e.g. USD" style="text-transform:uppercase;">
                        </div>
                        <div class="form-group">
                            <label><i class="fas fa-tag"></i> Currency Name *</label>
                            <input type="text" id="formName" name="name" required placeholder="e.g. US Dollar">
                        </div>
                        <div class="form-group">
                            <label><i class="fas fa-dollar-sign"></i> Symbol</label>
                            <input type="text" id="formSymbol" name="symbol" maxlength="10" placeholder="e.g. $">
                        </div>
                        <div class="form-group">
                            <label><i class="fas fa-exchange-alt"></i> Exchange Rate (to base) *</label>
                            <input type="number" id="formExchangeRate" name="exchange_rate" step="0.000001" min="0.000001" value="1" required>
                        </div>
                        <div class="form-group">
                            <label><i class="fas fa-star"></i> Set as Default</label>
                            <div class="checkbox-group">
                                <input type="checkbox" id="formIsDefault">
                                <label for="formIsDefault">Make this the default currency</label>
                            </div>
                        </div>
                    </div>

                    <div class="form-actions">
                        <button type="submit" class="btn btn-primary">
                            <i class="fas fa-save"></i> Save
                        </button>
                        <button type="button" class="btn btn-secondary" onclick="closeModal()">
                            <i class="fas fa-times"></i> Cancel
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="<?php echo BASE_URL; ?>assets/vendor/sweetalert2/sweetalert2.all.min.js"></script>


    <script>
        let currencyTable;
        let isEditMode = false;
        let currencyData = [];

        $(document).ready(function() {
            loadCurrencies();
        });

        function loadCurrencies() {
            $.ajax({
                url: '?action=getCurrencies',
                method: 'GET',
                dataType: 'json',
                success: function(response) {
                    if (response.success) {
                        currencyData = response.data;
                        initializeDataTable(response.data);
                    } else {
                        Swal.fire({ icon: 'error', title: 'Error', text: response.message || 'Failed to load currencies' });
                    }
                },
                error: function(xhr, status, error) {
                    Swal.fire({ icon: 'error', title: 'Connection Error', text: 'Could not connect to server.' });
                }
            });
        }

        function initializeDataTable(data) {
            var table = $('#currenciesTable');
            table.empty();
            
            var html = '<thead><tr>' +
                '<th>ID</th>' +
                '<th>Code</th>' +
                '<th>Name</th>' +
                '<th>Symbol</th>' +
                '<th>Exchange Rate</th>' +
                '<th>Default</th>' +
                '<th>Active</th>' +
                '<th>Created</th>' +
                '<th class="text-end">Actions</th>' +
                '</tr></thead><tbody>';

            window._currencyById = {};
            if (!data || data.length === 0) {
                html += '<tr><td colspan="9" style="text-align:center;">No currencies found</td></tr>';
            } else {
                data.forEach(function(row) {
                    window._currencyById[row.currency_id] = row;
                    var exchangeRate = parseFloat(row.exchange_rate).toFixed(6).replace(/\.?0+$/, '');
                    var checkedDefault = row.is_default ? ' checked="checked"' : '';
                    var toggleDefaultHtml = '<input type="checkbox"' + checkedDefault + ' class="toggle" onchange="toggleDefault(' + parseInt(row.currency_id, 10) + ', this.checked ? 1 : 0)">';
                    
                    var checkedActive = row.is_active ? ' checked="checked"' : '';
                    var toggleActiveHtml = '<input type="checkbox"' + checkedActive + ' class="toggle" onchange="toggleActive(' + parseInt(row.currency_id, 10) + ', this.checked ? 1 : 0)">';
                    
                    var actionsHtml = '<button class="action-icon edit-icon js-edit-currency" data-id="' + parseInt(row.currency_id, 10) + '"><i class="fas fa-edit"></i></button>' +
                                      '<button class="action-icon delete-icon" onclick="deleteCurrency(' + parseInt(row.currency_id, 10) + ')"><i class="fas fa-trash"></i></button>';

                    html += '<tr>' +
                        '<td>' + parseInt(row.currency_id, 10) + '</td>' +
                        '<td>' + escapeHtml(row.code) + '</td>' +
                        '<td>' + escapeHtml(row.name) + '</td>' +
                        '<td>' + escapeHtml(row.symbol || '-') + '</td>' +
                        '<td>' + exchangeRate + '</td>' +
                        '<td>' + toggleDefaultHtml + '</td>' +
                        '<td>' + toggleActiveHtml + '</td>' +
                        '<td>' + escapeHtml(row.created_at) + '</td>' +
                        '<td class="text-end">' + actionsHtml + '</td>' +
                        '</tr>';
                });
            }
            html += '</tbody>';
            table.html(html);
        }

        function escapeHtml(str) {
            if (!str) return '';
            return String(str)
                .replace(/&/g, "&amp;")
                .replace(/</g, "&lt;")
                .replace(/>/g, "&gt;")
                .replace(/"/g, "&quot;")
                .replace(/'/g, "&#039;");
        }

        $.ajaxSetup({
            headers: { 'X-CSRF-Token': <?php echo json_encode(generateCSRFToken()); ?> }
        });
        $(document).on('click', '.js-edit-currency', function() {
            var id = parseInt($(this).data('id'), 10);
            if (window._currencyById && window._currencyById[id]) {
                editCurrency(window._currencyById[id]);
            }
        });

        // modal helpers
        function openAddModal() {
            isEditMode = false;
            document.getElementById('modalTitle').innerHTML = '<i class="fas fa-coins"></i> Add Currency';
            document.getElementById('currencyForm').reset();
            document.getElementById('currencyId').value = '';
            document.getElementById('formExchangeRate').value = '1';
            document.getElementById('formIsDefault').checked = false;
            document.getElementById('currencyModal').classList.add('active');
        }

        function editCurrency(row) {
            isEditMode = true;
            document.getElementById('modalTitle').innerHTML = '<i class="fas fa-edit"></i> Edit Currency';
            document.getElementById('currencyId').value = row.currency_id;
            document.getElementById('formCode').value = row.code;
            document.getElementById('formName').value = row.name;
            document.getElementById('formSymbol').value = row.symbol || '';
            document.getElementById('formExchangeRate').value = row.exchange_rate;
            document.getElementById('formIsDefault').checked = !!row.is_default;
            document.getElementById('currencyModal').classList.add('active');
        }

        function closeModal() {
            document.getElementById('currencyModal').classList.remove('active');
            document.getElementById('currencyForm').reset();
        }

        document.getElementById('currencyModal').addEventListener('click', function(e) {
            if (e.target === this) closeModal();
        });

        // form submit
        document.getElementById('currencyForm').addEventListener('submit', function(e) {
            e.preventDefault();

            // force uppercase code
            var codeEl = document.getElementById('formCode');
            codeEl.value = codeEl.value.toUpperCase().trim();

            if (codeEl.value.length !== 3) {
                Swal.fire({ icon: 'warning', text: 'Currency code must be exactly 3 characters' });
                return;
            }

            var formData = new FormData(this);
            formData.set('is_default', document.getElementById('formIsDefault').checked ? 1 : 0);

            var action = isEditMode ? 'updateCurrency' : 'addCurrency';

            Swal.fire({ title: 'Processing...', allowOutsideClick: false, didOpen: function() { Swal.showLoading(); } });

            $.ajax({
                url: '?action=' + action,
                method: 'POST',
                data: formData,
                processData: false,
                contentType: false,
                dataType: 'json',
                success: function(response) {
                    if (response.success) {
                        Swal.fire({ icon: 'success', title: 'Success!', text: response.message, timer: 2000, showConfirmButton: false });
                        closeModal();
                        setTimeout(function() { loadCurrencies(); }, 100);
                    } else {
                        Swal.fire({ icon: 'error', title: 'Error', text: response.message });
                    }
                },
                error: function(xhr, status, error) {
                    Swal.fire({ icon: 'error', title: 'Error', text: 'Connection error: ' + error });
                }
            });
        });

        // toggle active
        function toggleActive(currencyId, isActive) {
            var fd = new FormData();
            fd.append('id', currencyId);
            fd.append('is_active', isActive);

            $.ajax({
                url: '?action=toggleCurrencyActive',
                method: 'POST',
                data: fd,
                processData: false,
                contentType: false,
                dataType: 'json',
                success: function(response) {
                    if (response.success) {
                        Swal.fire({ icon: 'success', text: response.message, timer: 1500, showConfirmButton: false });
                        setTimeout(function() { loadCurrencies(); }, 100);
                    } else {
                        Swal.fire({ icon: 'error', title: 'Error', text: response.message });
                        setTimeout(function() { loadCurrencies(); }, 100);
                    }
                },
                error: function(xhr, status, error) {
                    Swal.fire({ icon: 'error', title: 'Error', text: 'Connection error: ' + error });
                }
            });
        }

        // toggle default
        function toggleDefault(currencyId, isDefault) {
            var fd = new FormData();
            fd.append('id', currencyId);
            fd.append('is_default', isDefault);

            $.ajax({
                url: '?action=toggleCurrencyDefault',
                method: 'POST',
                data: fd,
                processData: false,
                contentType: false,
                dataType: 'json',
                success: function(response) {
                    if (response.success) {
                        Swal.fire({ icon: 'success', text: response.message, timer: 1500, showConfirmButton: false });
                        setTimeout(function() { loadCurrencies(); }, 100);
                    } else {
                        Swal.fire({ icon: 'error', title: 'Error', text: response.message });
                        setTimeout(function() { loadCurrencies(); }, 100);
                    }
                },
                error: function(xhr, status, error) {
                    Swal.fire({ icon: 'error', title: 'Error', text: 'Connection error: ' + error });
                }
            });
        }

        // delete
        function deleteCurrency(currencyId) {
            Swal.fire({
                icon: 'warning',
                title: 'Delete Currency?',
                text: 'This action cannot be undone',
                showCancelButton: true,
                confirmButtonColor: '#CC6200',
                confirmButtonText: 'Delete',
                cancelButtonText: 'Cancel'
            }).then(function(result) {
                if (result.isConfirmed) {
                    var fd = new FormData();
                    fd.append('id', currencyId);

                    $.ajax({
                        url: '?action=deleteCurrency',
                        method: 'POST',
                        data: fd,
                        processData: false,
                        contentType: false,
                        dataType: 'json',
                        success: function(response) {
                            if (response.success) {
                                Swal.fire({ icon: 'success', text: response.message, timer: 2000, showConfirmButton: false });
                                setTimeout(function() { loadCurrencies(); }, 100);
                            } else {
                                Swal.fire({ icon: 'error', title: 'Error', text: response.message });
                            }
                        },
                        error: function(xhr, status, error) {
                            Swal.fire({ icon: 'error', title: 'Error', text: 'Connection error: ' + error });
                        }
                    });
                }
            });
        }
    </script>
</body>
</html>
