<?php
/**
 * Common Footer Scripts Template - Optimized
 * DataTables loaded conditionally only on pages that need it
 */
?>
<!-- Core JS Assets -->
<script src="<?php echo BASE_URL; ?>assets/vendor/sweetalert2/sweetalert2.all.min.js"></script>
<script src="<?php echo ASSET_URL; ?>js/core.js?v=<?php echo SYSTEM_VERSION; ?>"></script>

<?php // Removed DataTables dependencies ?>

<!-- Page Specific JS -->
<?php if (isset($extra_js)): foreach ($extra_js as $js): ?>
<script src="<?php echo htmlspecialchars((string)$js, ENT_QUOTES, 'UTF-8'); ?>"></script>
<?php endforeach; endif; ?>
<script src="<?php echo ASSET_URL; ?>js/realtime.js?v=<?php echo SYSTEM_VERSION; ?>"></script>

<!-- Inline Page Logic -->
<?php if (isset($inline_js)) echo "<script>{$inline_js}</script>"; ?>

<!-- Register PWA Service Worker -->
<script>
if ('serviceWorker' in navigator) {
    window.addEventListener('load', function() {
        navigator.serviceWorker.register('<?php echo BASE_URL; ?>sw.js')
        .then(function(reg) {
            console.log('Lipa PWA: Service Worker registered');
        })
        .catch(function(err) {
            console.error('Lipa PWA: Service Worker failed:', err);
        });
    });
}
</script>
