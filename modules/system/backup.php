<?php
/**
 * Developed by Renatus Bernard
 * Website: https://wolinet.com
 */

require_once '../../core/config.php';

// Check if user is logged in and is admin
use Core\Middleware\AuthMiddleware;

AuthMiddleware::requireAuth();
AuthMiddleware::requireAdmin();
AuthMiddleware::requirePermission('manage_settings');

$username = $_SESSION['username'];
$user_id = $_SESSION['user_id'];
$full_name = isset($_SESSION['full_name']) ? $_SESSION['full_name'] : $username;
$current_page = 'backup';

// Handle AJAX requests
if (isset($_GET['action'])) {
    header('Content-Type: application/json');

    try {
        $conn = getDBConnection();

        switch ($_GET['action']) {
            case 'getBackupInfo':
                $tables = [];
                $totalSize = 0;

                $result = $conn->query("SHOW TABLE STATUS");
                while ($row = $result->fetch_assoc()) {
                    $size = $row['Data_length'] + $row['Index_length'];
                    $tables[] = [
                        'name' => $row['Name'],
                        'rows' => $row['Rows'],
                        'size' => round($size / 1024, 2)
                    ];
                    $totalSize += $size;
                }

                echo json_encode([
                    'success' => true,
                    'data' => [
                        'database' => DB_NAME,
                        'tables' => $tables,
                        'total_tables' => count($tables),
                        'total_size' => round($totalSize / 1024, 2)
                    ]
                ]);
                exit();

            default:
                echo json_encode(['success' => false, 'message' => 'Invalid action']);
                exit();
        }
    } catch (Exception $e) {
        echo json_encode(\Core\Helpers\ErrorHelper::logAndRespond($e, 'Backup Info'));
        exit();
    }
}

// Handle backup download
if (isset($_POST['action']) && $_POST['action'] === 'downloadBackup') {
    $csrf = $_POST['csrf_token'] ?? '';
    if (!validateCSRFToken($csrf)) {
        header("Location: backup.php?error=csrf_failed");
        exit();
    }

    try {
        $conn = getDBConnection();

        while (ob_get_level()) {
            ob_end_clean();
        }

        // Send as streaming download
        header('Content-Type: application/sql');
        header('Content-Disposition: attachment; filename="backup_' . DB_NAME . '_' . date('Y-m-d_His') . '.sql"');
        header('Cache-Control: no-store, no-cache, must-revalidate');

        echo "-- Database Backup\n";
        echo "-- Database: " . DB_NAME . "\n";
        echo "-- Generated: " . date('Y-m-d H:i:s') . "\n";
        echo "-- By: " . $username . "\n\n";
        echo "SET FOREIGN_KEY_CHECKS=0;\n";
        echo "SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n\n";

        $tables_result = $conn->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'");
        while ($table_row = $tables_result->fetch_row()) {
            $table = $table_row[0];

            // Get CREATE TABLE statement
            $create_result = $conn->query("SHOW CREATE TABLE `$table`");
            $create_row = $create_result->fetch_row();

            echo "-- Table: $table\n";
            echo "DROP TABLE IF EXISTS `$table`;\n";
            echo $create_row[1] . ";\n\n";

            // Get table data
            $data_result = $conn->query("SELECT * FROM `$table`");
            if ($data_result && $data_result->num_rows > 0) {
                $fields = $data_result->fetch_fields();
                $columns = array_map(function($f) { return '`' . $f->name . '`'; }, $fields);
                $column_list = implode(', ', $columns);

                while ($data_row = $data_result->fetch_assoc()) {
                    $values = [];
                    foreach ($data_row as $value) {
                        if ($value === null) {
                            $values[] = 'NULL';
                        } else {
                            $values[] = "'" . $conn->real_escape_string($value) . "'";
                        }
                    }
                    echo "INSERT INTO `$table` ($column_list) VALUES (" . implode(', ', $values) . ");\n";
                }
                echo "\n";
                $data_result->free();
            }
            if (function_exists('flush')) flush();
        }

        echo "SET FOREIGN_KEY_CHECKS=1;\n";

        // Log activity
        logActivity($user_id, $username, 'Backup Downloaded', 'Database backup downloaded');
        exit();

    } catch (Exception $e) {
        error_log("Backup error: " . $e->getMessage());
        if (!headers_sent()) {
            header("Location: backup.php?error=backup_failed");
        }
        exit();
    }
}

// Handle restore
if (isset($_POST['action']) && $_POST['action'] === 'restoreBackup') {
    header('Content-Type: application/json');

    // CSRF check
    $csrf = $_POST['csrf_token'] ?? '';
    if (!validateCSRFToken($csrf)) {
        echo json_encode(['success' => false, 'message' => 'Invalid CSRF token']);
        exit();
    }

    if (!isset($_FILES['backup_file']) || $_FILES['backup_file']['error'] !== UPLOAD_ERR_OK) {
        echo json_encode(['success' => false, 'message' => 'No file uploaded or upload error']);
        exit();
    }

    $file = $_FILES['backup_file'];
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));

    if ($ext !== 'sql') {
        echo json_encode(['success' => false, 'message' => 'Only .sql files are allowed']);
        exit();
    }

    if ($file['size'] > 50 * 1024 * 1024) { // 50MB limit
        echo json_encode(['success' => false, 'message' => 'File too large (max 50MB)']);
        exit();
    }

    try {
        $sql_content = file_get_contents($file['tmp_name']);

        if (empty($sql_content)) {
            echo json_encode(['success' => false, 'message' => 'Empty SQL file']);
            exit();
        }

        // Buffer output to prevent PHP warnings from corrupting JSON
        ob_start();

        $conn = getDBConnection();

        // Execute SQL
        if (!$conn->multi_query($sql_content)) {
            ob_end_clean();
            echo json_encode(['success' => false, 'message' => 'SQL Error: ' . $conn->error]);
            exit();
        }

        // Process all results
        $errors = [];
        do {
            if ($result = $conn->store_result()) {
                $result->free();
            }
            if ($conn->error) {
                $errors[] = $conn->error;
            }
        } while ($conn->more_results() && $conn->next_result());

        // Check final error too
        if ($conn->error && !in_array($conn->error, $errors)) {
            $errors[] = $conn->error;
        }

        ob_end_clean();

        if (!empty($errors)) {
            $conn->close();
            getDBConnection(true); // reset singleton
            echo json_encode(['success' => false, 'message' => 'SQL Errors: ' . implode('; ', array_slice($errors, 0, 3))]);
            exit();
        }

        // close old connection, get fresh one for logging
        $conn->close();
        try { $freshConn = getDBConnection(true); logActivity($user_id, $username, 'Backup Restored', 'Database restored from: ' . $file['name']); } catch (Exception $e) {}

        echo json_encode(['success' => true, 'message' => 'Database restored successfully']);
        exit();

    } catch (Exception $e) {
        if (ob_get_level() > 0) ob_end_clean();
        echo json_encode(\Core\Helpers\ErrorHelper::logAndRespond($e, 'Restore Backup'));
        exit();
    }
}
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
    <title>Backup - <?php echo htmlspecialchars(getSiteBranding()['site_name']); ?></title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>assets/css/main.css?v=7.0">
</head>
<body class="initially-hidden">
    <?php include '../system/mobile-menu.php'; ?>

    <div class="app-container">
        <?php include '../system/sidebar.php'; ?>

        <div class="main-content">
            <div class="breadcrumb">
                <a href="../dashboard/"><i class="fas fa-home"></i> Dashboard</a>
                <span class="breadcrumb-sep">/</span>
                <span>System</span>
                <span class="breadcrumb-sep">/</span>
                <span>Backup</span>
            </div>

            <div class="header">
                <h1><i class="fas fa-database"></i> Database Backup</h1>
                <?php include '../system/notifications_bell.php'; ?>
            </div>

            <?php if (isset($_GET['error']) && $_GET['error'] === 'backup_failed'): ?>
            <div class="info-banner info-banner-warning mb-24">
                <i class="fas fa-exclamation-triangle"></i> Backup download failed. Please try again.
            </div>
            <?php elseif (isset($_GET['error']) && $_GET['error'] === 'csrf_failed'): ?>
            <div class="info-banner info-banner-warning mb-24">
                <i class="fas fa-exclamation-triangle"></i> Invalid security token. Please refresh and try again.
            </div>
            <?php endif; ?>

            <!-- Loading Skeleton -->
            <div id="loadingSkeleton">
                <div class="skeleton-card skeleton-card-mb">
                    <div class="skeleton skeleton-text-large skeleton-w-50 skeleton-mb-md"></div>
                    <div class="skeleton skeleton-text skeleton-w-70"></div>
                </div>
            </div>

            <!-- Backup Content -->
            <div id="backupContent" class="initially-hidden">

                <!-- 2-Column Grid: Download + Restore -->
                <div class="settings-grid-2x2">

                    <!-- Download Backup Card -->
                    <div class="settings-mega-card">
                        <div class="settings-card-header">
                            <div class="settings-card-icon icon-gradient-navy">
                                <i class="fas fa-download"></i>
                            </div>
                            <div>
                                <h3 class="settings-card-title">Download Backup</h3>
                                <p class="settings-card-subtitle">Export your database as a .sql file</p>
                            </div>
                        </div>
                        <div class="settings-card-body">
                            <div class="stat-item-inline">
                                <div class="stat-item-icon"><i class="fas fa-database"></i></div>
                                <div class="stat-item-content">
                                    <div class="stat-item-label">Database</div>
                                    <div class="stat-item-value" id="dbName">-</div>
                                </div>
                            </div>
                            <div class="stat-item-inline">
                                <div class="stat-item-icon"><i class="fas fa-table"></i></div>
                                <div class="stat-item-content">
                                    <div class="stat-item-label">Tables</div>
                                    <div class="stat-item-value" id="dbTables">-</div>
                                </div>
                            </div>
                            <div class="stat-item-inline">
                                <div class="stat-item-icon"><i class="fas fa-weight-hanging"></i></div>
                                <div class="stat-item-content">
                                    <div class="stat-item-label">Total Size</div>
                                    <div class="stat-item-value" id="dbSize">-</div>
                                </div>
                            </div>

                            <hr class="card-divider">

                            <form method="POST" action="backup.php" id="downloadForm">
                                <input type="hidden" name="action" value="downloadBackup">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(generateCSRFToken(), ENT_QUOTES, 'UTF-8'); ?>">
                                <button type="submit" class="btn btn-primary btn-block" id="downloadBtn">
                                    <i class="fas fa-download"></i> Download .sql Backup
                                </button>
                            </form>
                        </div>
                    </div>

                    <!-- Restore Backup Card -->
                    <div class="settings-mega-card">
                        <div class="settings-card-header">
                            <div class="settings-card-icon icon-gradient-warning">
                                <i class="fas fa-upload"></i>
                            </div>
                            <div>
                                <h3 class="settings-card-title">Restore Backup</h3>
                                <p class="settings-card-subtitle">Import a .sql backup file</p>
                            </div>
                        </div>
                        <div class="settings-card-body">
                            <div class="info-banner info-banner-warning mb-24">
                                <i class="fas fa-exclamation-triangle"></i>
                                <span><strong>Warning:</strong> Restoring a backup will overwrite existing data. Make sure to download a backup first!</span>
                            </div>

                            <div class="form-group">
                                <label><i class="fas fa-file-upload"></i> Select .sql File</label>
                                <input type="file" id="restoreFile" accept=".sql">
                            </div>

                            <button type="button" class="btn btn-danger btn-block" onclick="restoreBackup()" id="restoreBtn">
                                <i class="fas fa-upload"></i> Restore Database
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Table Details Card (Full Width) -->
                <div class="settings-mega-card">
                    <div class="settings-card-header">
                        <div class="settings-card-icon icon-gradient-navy">
                            <i class="fas fa-list"></i>
                        </div>
                        <div>
                            <h3 class="settings-card-title">Database Tables</h3>
                            <p class="settings-card-subtitle">Overview of all tables in your database</p>
                        </div>
                    </div>
                    <div class="settings-card-body card-body-flush-scroll">
                        <table class="setup-guide-table" id="tableListTable">
                            <thead>
                                <tr>
                                    <th>#</th>
                                    <th>Table Name</th>
                                    <th>Rows</th>
                                    <th>Size</th>
                                </tr>
                            </thead>
                            <tbody id="tableListBody">
                                <tr>
                                    <td colspan="4">Loading...</td>
                                </tr>
                            </tbody>
                        </table>
                        <div class="info-banner info-banner-inset">
                            <i class="fas fa-info-circle"></i>
                            <span><strong>Tip:</strong> Download a backup regularly to keep your data safe. The .sql file can be restored anytime from this page or via phpMyAdmin.</span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="<?php echo BASE_URL; ?>assets/vendor/sweetalert2/sweetalert2.all.min.js"></script>
    <script>
    function loadBackupInfo() {
        $('#loadingSkeleton').show();
        $('#backupContent').hide();

        $.ajax({
            url: 'backup.php?action=getBackupInfo',
            method: 'GET',
            dataType: 'json',
            success: function(response) {
                setTimeout(function() {
                    $('#loadingSkeleton').hide();
                    $('#backupContent').fadeIn(300);
                }, 400);

                if (response.success) {
                    var data = response.data;
                    $('#dbName').text(data.database);
                    $('#dbTables').text(data.total_tables);
                    $('#dbSize').text(data.total_size + ' KB');

                    // Build table list using setup-guide-table pattern
                    var html = '';
                    data.tables.forEach(function(t, i) {
                        var safeName = $('<span>').text(t.name).html();
                        html += '<tr>';
                        html += '<td class="step-num">' + (i + 1) + '</td>';
                        html += '<td class="step-name"><i class="fas fa-table"></i> ' + safeName + '</td>';
                        html += '<td>' + parseInt(t.rows || 0, 10) + '</td>';
                        html += '<td>' + parseFloat(t.size || 0).toFixed(2) + ' KB</td>';
                        html += '</tr>';
                    });
                    html += '<tr class="step-final">';
                    html += '<td class="step-num"><i class="fas fa-sigma"></i></td>';
                    html += '<td class="step-name">Total</td>';
                    html += '<td><strong>' + data.total_tables + ' tables</strong></td>';
                    html += '<td><strong>' + data.total_size + ' KB</strong></td>';
                    html += '</tr>';
                    $('#tableListBody').html(html);
                }
            },
            error: function() {
                $('#loadingSkeleton').hide();
                $('#backupContent').show();
            }
        });
    }

    function restoreBackup() {
        var fileInput = document.getElementById('restoreFile');
        if (!fileInput.files.length) {
            Swal.fire('No File', 'Please select a .sql file first.', 'warning');
            return;
        }

        Swal.fire({
            title: 'Restore Database?',
            html: '<strong class="text-danger">This will overwrite all existing data!</strong><br><br>Are you absolutely sure?',
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#CC6200',
            confirmButtonText: 'Yes, Restore!',
            cancelButtonText: 'Cancel'
        }).then(function(result) {
            if (result.isConfirmed) {
                var formData = new FormData();
                formData.append('action', 'restoreBackup');
                formData.append('backup_file', fileInput.files[0]);
                formData.append('csrf_token', '<?php echo generateCSRFToken(); ?>');

                Swal.fire({ title: 'Restoring...', text: 'Please wait while the database is being restored.', allowOutsideClick: false, didOpen: function() { Swal.showLoading(); } });

                $.ajax({
                    url: 'backup.php',
                    method: 'POST',
                    data: formData,
                    processData: false,
                    contentType: false,
                    dataType: 'json',
                    success: function(response) {
                        if (response.success) {
                            Swal.fire('Restored!', response.message, 'success').then(function() {
                                loadBackupInfo();
                            });
                        } else {
                            Swal.fire('Error', response.message, 'error');
                        }
                    },
                    error: function(xhr) {
                        var msg = 'Restore request failed';
                        try {
                            var resp = JSON.parse(xhr.responseText);
                            if (resp.message) msg = resp.message;
                        } catch(e) {
                            if (xhr.responseText) msg = 'Server error: ' + xhr.responseText.substring(0, 200);
                        }
                        Swal.fire('Error', msg, 'error');
                    }
                });
            }
        });
    }

    $(document).ready(function() {
        document.body.classList.remove('initially-hidden');
        loadBackupInfo();
    });
    </script>
</body>
</html>