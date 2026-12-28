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
$current_page = 'tax_rates';

// Handle AJAX requests
if (isset($_GET['action'])) {
    header('Content-Type: application/json');

    try {
        $mutatingActions = ['addTaxRate', 'updateTaxRate', 'toggleTaxActive', 'toggleTaxDefault', 'deleteTaxRate'];
        if (in_array($_GET['action'], $mutatingActions, true)) {
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                echo json_encode(['success' => false, 'message' => 'Invalid request method']);
                exit();
            }
            \Core\Helpers\SecurityHelper::requireValidCSRF();
        }
        switch ($_GET['action']) {

            case 'getTaxRates':
                $conn = getDBConnection();
                $stmt = $conn->prepare("SELECT tax_id, name, rate, is_default, is_active, created_at FROM tax_rates ORDER BY name ASC");
                $stmt->execute();
                $result = $stmt->get_result();

                $rates = [];
                while ($row = $result->fetch_assoc()) {
                    $rates[] = [
                        'tax_id'     => (int)$row['tax_id'],
                        'name'       => $row['name'],
                        'rate'       => (float)$row['rate'],
                        'is_default' => (int)$row['is_default'],
                        'is_active'  => (int)$row['is_active'],
                        'created_at' => date('M d, Y', strtotime($row['created_at']))
                    ];
                }

                $stmt->close();
                echo json_encode(['success' => true, 'data' => $rates]);
                exit();

            case 'addTaxRate':
                if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
                    exit();
                }

                $name = isset($_POST['name']) ? trim($_POST['name']) : '';
                $rate = isset($_POST['rate']) ? floatval($_POST['rate']) : 0;
                $is_default = isset($_POST['is_default']) ? intval($_POST['is_default']) : 0;

                if (empty($name)) {
                    echo json_encode(['success' => false, 'message' => 'Tax name is required']);
                    exit();
                }
                if ($rate < 0 || $rate > 100) {
                    echo json_encode(['success' => false, 'message' => 'Tax rate must be between 0% and 100%']);
                    exit();
                }

                $conn = getDBConnection();

                // unset prev default
                if ($is_default) {
                    $conn->query("UPDATE tax_rates SET is_default = 0");
                }

                $stmt = $conn->prepare("INSERT INTO tax_rates (name, rate, is_default, is_active) VALUES (?, ?, ?, 1)");
                $stmt->bind_param("sdi", $name, $rate, $is_default);

                if ($stmt->execute()) {
                    logActivity($user_id, $username, 'Tax Rate Created', "Created tax rate: $name ($rate%)");
                    $stmt->close();
                    echo json_encode(['success' => true, 'message' => 'Tax rate added successfully']);
                } else {
                    $errno = $conn->errno;
                    $stmt->close();
                    if ($errno === 1062) {
                        echo json_encode(['success' => false, 'message' => 'Tax rate name already exists']);
                    } else {
                        echo json_encode(['success' => false, 'message' => 'Failed to add tax rate']);
                    }
                }
                exit();

            case 'updateTaxRate':
                if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
                    exit();
                }

                $tax_id     = isset($_POST['tax_id']) ? intval($_POST['tax_id']) : 0;
                $name       = isset($_POST['name']) ? trim($_POST['name']) : '';
                $rate       = isset($_POST['rate']) ? floatval($_POST['rate']) : 0;
                $is_default = isset($_POST['is_default']) ? intval($_POST['is_default']) : 0;

                if ($tax_id <= 0 || empty($name)) {
                    echo json_encode(['success' => false, 'message' => 'Invalid input']);
                    exit();
                }
                if ($rate < 0 || $rate > 100) {
                    echo json_encode(['success' => false, 'message' => 'Tax rate must be between 0% and 100%']);
                    exit();
                }

                $conn = getDBConnection();

                // unset prev default
                if ($is_default) {
                    $stmt = $conn->prepare("UPDATE tax_rates SET is_default = 0 WHERE tax_id != ?");
                    $stmt->bind_param("i", $tax_id);
                    $stmt->execute();
                    $stmt->close();
                }

                $stmt = $conn->prepare("UPDATE tax_rates SET name = ?, rate = ?, is_default = ? WHERE tax_id = ?");
                $stmt->bind_param("sdii", $name, $rate, $is_default, $tax_id);

                if ($stmt->execute()) {
                    logActivity($user_id, $username, 'Tax Rate Updated', "Updated tax rate: $name ($rate%)");
                    $stmt->close();
                    echo json_encode(['success' => true, 'message' => 'Tax rate updated successfully']);
                } else {
                    $errno = $conn->errno;
                    $stmt->close();
                    if ($errno === 1062) {
                        echo json_encode(['success' => false, 'message' => 'Tax rate name already exists']);
                    } else {
                        echo json_encode(['success' => false, 'message' => 'Failed to update tax rate']);
                    }
                }
                exit();

            case 'toggleTaxActive':
                if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
                    exit();
                }

                $tax_id    = isset($_POST['id']) ? intval($_POST['id']) : 0;
                $is_active = isset($_POST['is_active']) ? intval($_POST['is_active']) : 1;

                if ($tax_id <= 0) {
                    echo json_encode(['success' => false, 'message' => 'Invalid tax rate ID']);
                    exit();
                }

                $conn = getDBConnection();
                $stmt = $conn->prepare("UPDATE tax_rates SET is_active = ? WHERE tax_id = ?");
                $stmt->bind_param("ii", $is_active, $tax_id);

                if ($stmt->execute()) {
                    $label = $is_active ? 'Tax Rate Activated' : 'Tax Rate Deactivated';
                    logActivity($user_id, $username, $label, "Changed active status for tax_id $tax_id");
                    $stmt->close();
                    echo json_encode(['success' => true, 'message' => $is_active ? 'Tax rate activated' : 'Tax rate deactivated']);
                } else {
                    $stmt->close();
                    echo json_encode(['success' => false, 'message' => 'Failed to update status']);
                }
                exit();

            case 'toggleTaxDefault':
                if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
                    exit();
                }

                $tax_id    = isset($_POST['id']) ? intval($_POST['id']) : 0;
                $is_default = isset($_POST['is_default']) ? intval($_POST['is_default']) : 0;

                if ($tax_id <= 0) {
                    echo json_encode(['success' => false, 'message' => 'Invalid tax rate ID']);
                    exit();
                }

                $conn = getDBConnection();

                // unset all defaults first
                if ($is_default) {
                    $conn->query("UPDATE tax_rates SET is_default = 0");
                }

                $stmt = $conn->prepare("UPDATE tax_rates SET is_default = ? WHERE tax_id = ?");
                $stmt->bind_param("ii", $is_default, $tax_id);

                if ($stmt->execute()) {
                    $label = $is_default ? 'Set Default Tax' : 'Unset Default Tax';
                    logActivity($user_id, $username, $label, "tax_id $tax_id");
                    $stmt->close();
                    echo json_encode(['success' => true, 'message' => $is_default ? 'Set as default' : 'Default removed']);
                } else {
                    $stmt->close();
                    echo json_encode(['success' => false, 'message' => 'Failed to update default']);
                }
                exit();

            case 'deleteTaxRate':
                if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
                    exit();
                }

                $tax_id = isset($_POST['id']) ? intval($_POST['id']) : 0;

                if ($tax_id <= 0) {
                    echo json_encode(['success' => false, 'message' => 'Invalid tax rate ID']);
                    exit();
                }

                $conn = getDBConnection();

                // fetch name & default status before delete
                $stmt = $conn->prepare("SELECT name, is_default FROM tax_rates WHERE tax_id = ?");
                $stmt->bind_param("i", $tax_id);
                $stmt->execute();
                $result = $stmt->get_result();
                $taxRow = $result->fetch_assoc();
                $stmt->close();

                if (!$taxRow) {
                    echo json_encode(['success' => false, 'message' => 'Tax rate not found']);
                    exit();
                }
                if (!empty($taxRow['is_default'])) {
                    echo json_encode(['success' => false, 'message' => 'Cannot delete the default tax rate']);
                    exit();
                }
                $deletedName = $taxRow['name'];

                $stmt = $conn->prepare("DELETE FROM tax_rates WHERE tax_id = ?");
                $stmt->bind_param("i", $tax_id);

                if ($stmt->execute()) {
                    logActivity($user_id, $username, 'Tax Rate Deleted', "Deleted tax rate: $deletedName");
                    $stmt->close();
                    echo json_encode(['success' => true, 'message' => 'Tax rate deleted successfully']);
                } else {
                    $stmt->close();
                    echo json_encode(['success' => false, 'message' => 'Failed to delete tax rate']);
                }
                exit();

            default:
                echo json_encode(['success' => false, 'message' => 'Invalid action']);
                exit();
        }
    } catch (Exception $e) {
        echo json_encode(\Core\Helpers\ErrorHelper::logAndRespond($e, 'Tax Rates'));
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
    <meta name="csrf-token" content="<?php echo htmlspecialchars(generateCSRFToken(), ENT_QUOTES, 'UTF-8'); ?>">
    <title>Tax Rates - Dashboard System</title>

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
                <span>Tax Rates</span>
            </div>
            <div class="header">
                <h1><i class="fas fa-percentage"></i> Tax Rates</h1>
                <?php include '../system/notifications_bell.php'; ?>
            </div>

            <div class="data-section">
                <div class="section-header">
                    <h2><i class="fas fa-table"></i> Tax Rates</h2>
                    <div class="btn-group-inline">
                        <button class="btn btn-primary" onclick="loadTaxRates()">
                            <i class="fas fa-sync"></i> Refresh
                        </button>
                        <button class="btn btn-success" onclick="openAddModal()">
                            <i class="fas fa-plus"></i> Add Tax Rate
                        </button>
                    </div>
                </div>

                <div class="table-scroll-hint">
                    <i class="fas fa-arrows-alt-h"></i> Swipe left/right to see all columns
                </div>
                <div class="table-responsive">
                    <table id="taxRatesTable" class="display table-full-width"></table>
                </div>
            </div>
        </div>
    </div>

    <!-- Tax Rate Modal -->
    <div class="modal-overlay" id="taxModal">
        <div class="modal" onclick="event.stopPropagation()">
            <div class="modal-header">
                <h3 id="modalTitle"><i class="fas fa-percentage"></i> Add Tax Rate</h3>
                <button class="close-btn" onclick="closeModal()">
                    <i class="fas fa-times"></i>
                </button>
            </div>
            <div class="modal-body">
                <form id="taxForm">
                    <input type="hidden" id="taxId" name="tax_id">

                    <div class="form-grid">
                        <div class="form-group">
                            <label><i class="fas fa-tag"></i> Tax Name *</label>
                            <input type="text" id="formName" name="name" required placeholder="e.g. GST 18%">
                        </div>
                        <div class="form-group">
                            <label><i class="fas fa-percent"></i> Rate (%) *</label>
                            <input type="number" id="formRate" name="rate" step="0.01" min="0" max="100" value="0" required>
                        </div>
                        <div class="form-group">
                            <label><i class="fas fa-star"></i> Set as Default</label>
                            <div class="checkbox-group">
                                <input type="checkbox" id="formIsDefault">
                                <label for="formIsDefault">Make this the default tax rate</label>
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
        let taxTable;
        let isEditMode = false;
        let taxData = [];

        $(document).ready(function() {
            loadTaxRates();
        });

        function loadTaxRates() {
            $.ajax({
                url: '?action=getTaxRates',
                method: 'GET',
                dataType: 'json',
                success: function(response) {
                    if (response.success) {
                        taxData = response.data;
                        initializeDataTable(response.data);
                    } else {
                        Swal.fire({ icon: 'error', title: 'Error', text: response.message || 'Failed to load tax rates' });
                    }
                },
                error: function(xhr, status, error) {
                    Swal.fire({ icon: 'error', title: 'Connection Error', text: 'Could not connect to server.' });
                }
            });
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

        function renderTable(data) {
            var table = $('#taxRatesTable');
            table.empty();

            var html = '<thead><tr>' +
                '<th>ID</th>' +
                '<th>Name</th>' +
                '<th>Rate (%)</th>' +
                '<th>Default</th>' +
                '<th>Active</th>' +
                '<th>Created</th>' +
                '<th>Actions</th>' +
                '</tr></thead><tbody>';

            window._taxById = {};
            if (!data || data.length === 0) {
                html += '<tr><td colspan="7" style="text-align:center;">No tax rates found</td></tr>';
            } else {
                data.forEach(function(row) {
                    window._taxById[row.tax_id] = row;
                    var rateStr = parseFloat(row.rate).toFixed(2) + '%';
                    
                    var checkedDef = row.is_default ? ' checked="checked"' : '';
                    var defaultHtml = '<input type="checkbox"' + checkedDef + ' class="toggle" onchange="toggleDefault(' + parseInt(row.tax_id, 10) + ', this.checked ? 1 : 0)">';

                    var checkedAct = row.is_active ? ' checked="checked"' : '';
                    var activeHtml = '<input type="checkbox"' + checkedAct + ' class="toggle" onchange="toggleActive(' + parseInt(row.tax_id, 10) + ', this.checked ? 1 : 0)">';

                    var actionsHtml = '<button class="action-icon edit-icon js-edit-tax" data-id="' + parseInt(row.tax_id, 10) + '"><i class="fas fa-edit"></i></button>' +
                                      '<button class="action-icon delete-icon" onclick="deleteTax(' + parseInt(row.tax_id, 10) + ')"><i class="fas fa-trash"></i></button>';

                    html += '<tr>' +
                        '<td>' + parseInt(row.tax_id, 10) + '</td>' +
                        '<td>' + escapeHtml(row.name) + '</td>' +
                        '<td>' + escapeHtml(rateStr) + '</td>' +
                        '<td>' + defaultHtml + '</td>' +
                        '<td>' + activeHtml + '</td>' +
                        '<td>' + escapeHtml(row.created_at) + '</td>' +
                        '<td>' + actionsHtml + '</td>' +
                        '</tr>';
                });
            }
            html += '</tbody>';
            table.html(html);
        }

        function initializeDataTable(data) {
            renderTable(data);
        }

        $.ajaxSetup({
            headers: { 'X-CSRF-Token': $('meta[name="csrf-token"]').attr('content') }
        });
        $(document).on('click', '.js-edit-tax', function() {
            var id = parseInt($(this).data('id'), 10);
            if (window._taxById && window._taxById[id]) {
                editTax(window._taxById[id]);
            }
        });

        // modal helpers
        function openAddModal() {
            isEditMode = false;
            document.getElementById('modalTitle').innerHTML = '<i class="fas fa-percentage"></i> Add Tax Rate';
            document.getElementById('taxForm').reset();
            document.getElementById('taxId').value = '';
            document.getElementById('formRate').value = '0';
            document.getElementById('formIsDefault').checked = false;
            document.getElementById('taxModal').classList.add('active');
        }

        function editTax(row) {
            isEditMode = true;
            document.getElementById('modalTitle').innerHTML = '<i class="fas fa-edit"></i> Edit Tax Rate';
            document.getElementById('taxId').value = row.tax_id;
            document.getElementById('formName').value = row.name;
            document.getElementById('formRate').value = row.rate;
            document.getElementById('formIsDefault').checked = !!row.is_default;
            document.getElementById('taxModal').classList.add('active');
        }

        function closeModal() {
            document.getElementById('taxModal').classList.remove('active');
            document.getElementById('taxForm').reset();
        }

        document.getElementById('taxModal').addEventListener('click', function(e) {
            if (e.target === this) closeModal();
        });

        // form submit
        document.getElementById('taxForm').addEventListener('submit', function(e) {
            e.preventDefault();

            var formData = new FormData(this);
            formData.set('is_default', document.getElementById('formIsDefault').checked ? 1 : 0);

            var action = isEditMode ? 'updateTaxRate' : 'addTaxRate';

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
                        setTimeout(function() { loadTaxRates(); }, 100);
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
        function toggleActive(taxId, isActive) {
            var fd = new FormData();
            fd.append('id', taxId);
            fd.append('is_active', isActive);

            $.ajax({
                url: '?action=toggleTaxActive',
                method: 'POST',
                data: fd,
                processData: false,
                contentType: false,
                dataType: 'json',
                success: function(response) {
                    if (response.success) {
                        Swal.fire({ icon: 'success', text: response.message, timer: 1500, showConfirmButton: false });
                        setTimeout(function() { loadTaxRates(); }, 100);
                    } else {
                        Swal.fire({ icon: 'error', title: 'Error', text: response.message });
                        setTimeout(function() { loadTaxRates(); }, 100);
                    }
                },
                error: function(xhr, status, error) {
                    Swal.fire({ icon: 'error', title: 'Error', text: 'Connection error: ' + error });
                }
            });
        }

        // toggle default
        function toggleDefault(taxId, isDefault) {
            var fd = new FormData();
            fd.append('id', taxId);
            fd.append('is_default', isDefault);

            $.ajax({
                url: '?action=toggleTaxDefault',
                method: 'POST',
                data: fd,
                processData: false,
                contentType: false,
                dataType: 'json',
                success: function(response) {
                    if (response.success) {
                        Swal.fire({ icon: 'success', text: response.message, timer: 1500, showConfirmButton: false });
                        setTimeout(function() { loadTaxRates(); }, 100);
                    } else {
                        Swal.fire({ icon: 'error', title: 'Error', text: response.message });
                        setTimeout(function() { loadTaxRates(); }, 100);
                    }
                },
                error: function(xhr, status, error) {
                    Swal.fire({ icon: 'error', title: 'Error', text: 'Connection error: ' + error });
                }
            });
        }

        // delete
        function deleteTax(taxId) {
            Swal.fire({
                icon: 'warning',
                title: 'Delete Tax Rate?',
                text: 'This action cannot be undone',
                showCancelButton: true,
                confirmButtonColor: '#CC6200',
                confirmButtonText: 'Delete',
                cancelButtonText: 'Cancel'
            }).then(function(result) {
                if (result.isConfirmed) {
                    var fd = new FormData();
                    fd.append('id', taxId);

                    $.ajax({
                        url: '?action=deleteTaxRate',
                        method: 'POST',
                        data: fd,
                        processData: false,
                        contentType: false,
                        dataType: 'json',
                        success: function(response) {
                            if (response.success) {
                                Swal.fire({ icon: 'success', text: response.message, timer: 2000, showConfirmButton: false });
                                setTimeout(function() { loadTaxRates(); }, 100);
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
