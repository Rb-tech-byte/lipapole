<?php
/**
 * Product Detail Page - StudioPay
 * Developed by Renatus Bernard (wolinet.com)
 */
require_once '../../core/config.php';
require_once ROOT_PATH . 'core/Ak23ApiService.php';

use Core\Middleware\AuthMiddleware;

AuthMiddleware::requireAuth();


$username   = $_SESSION['username'];
$role       = $_SESSION['role'];
$user_id    = $_SESSION['user_id'];
$full_name  = $_SESSION['full_name'] ?? $username;
$current_page = 'products';

$productId = intval($_GET['id'] ?? 0);
if (!$productId) { header("Location: catalog.php"); exit(); }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?php echo htmlspecialchars(generateCSRFToken(), ENT_QUOTES, 'UTF-8'); ?>">
    <title>Product Detail - StudioPay</title>
    <link rel="stylesheet" href="<?php echo ASSET_URL; ?>css/main.css?v=8.1">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=Outfit:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    
    <!-- Core Dependencies -->
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="<?php echo BASE_URL; ?>assets/vendor/sweetalert2/sweetalert2.all.min.js"></script>
    <script>
        if (window.jQuery) {
            $.ajaxSetup({
                headers: {
                    'X-CSRF-Token': $('meta[name="csrf-token"]').attr('content') || ''
                }
            });
        }
    </script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        /* ══ Dark theme base ══ */
        *, *::before, *::after { box-sizing: border-box; }
        body, .main-content, .app-container {
            background: #0d0d1a !important;
            color: #e0e0e0 !important;
        }
        :root {
            --orange:      #FC5B00;
            --orange-dim:  rgba(252,91,0,0.12);
            --card-bg:     #161628;
            --card-border: rgba(255,255,255,0.08);
            --text-bright: #f0f0f5;
            --text-mid:    #9898b8;
            --text-dim:    #5c5c7a;
        }

        /* ── Breadcrumb ── */
        .breadcrumb { display:flex; align-items:center; gap:8px; font-size:12px; color:var(--text-dim); margin-bottom:28px; }
        .breadcrumb a { color:var(--text-mid); text-decoration:none; transition:color .2s; }
        .breadcrumb a:hover { color:var(--orange); }
        .breadcrumb span { color:var(--text-dim); }

        /* ── Category Badge ── */
        .category-badge {
            display:inline-flex; align-items:center; gap:6px;
            background:var(--orange-dim); border:1px solid rgba(252,91,0,0.3);
            color:var(--orange); padding:5px 14px; border-radius:20px;
            font-size:11px; font-weight:800; letter-spacing:1.5px; text-transform:uppercase;
            margin-bottom:14px;
        }

        /* ── Layout ── */
        .detail-wrapper {
            display:grid;
            grid-template-columns: 1fr 420px;
            gap:40px;
            align-items:start;
        }

        /* ── Gallery ── */
        .gallery-main {
            width:100%; aspect-ratio:4/3; border-radius:20px; overflow:hidden;
            background:#1a1a2e; border:1px solid rgba(255,255,255,0.08);
            position:relative;
        }
        .gallery-main img { width:100%; height:100%; object-fit:cover; transition:opacity .4s ease; }
        .gallery-thumbs { display:flex; gap:10px; margin-top:14px; flex-wrap:wrap; }
        .gallery-thumb {
            width:68px; height:68px; border-radius:10px; overflow:hidden; cursor:pointer;
            border:2px solid transparent; transition:border-color .2s;
            background:#1a1a2e;
        }
        .gallery-thumb.active, .gallery-thumb:hover { border-color:var(--orange); }
        .gallery-thumb img { width:100%; height:100%; object-fit:cover; }

        /* ── Info Panel ── */
        .info-panel { position:sticky; top:20px; }

        .product-title { font-size:22px; font-weight:800; color:var(--text-bright); line-height:1.3; margin-bottom:10px; }
        .product-desc  { color:var(--text-mid); font-size:14px; line-height:1.7; margin-bottom:20px; }
        .price-block   { margin-bottom:24px; }
        .price-main    { font-size:34px; font-weight:900; color:var(--text-bright); letter-spacing:-1px; }
        .price-currency{ font-size:16px; color:var(--text-mid); margin-left:4px; }

        /* ── Installment widget ── highlight / glow ── */
        .installment-widget {
            background: linear-gradient(135deg, #1a1428 0%, #161628 100%);
            border: 1px solid rgba(252,91,0,0.35);
            border-top: 3px solid var(--orange);
            border-radius: 16px; padding: 18px; margin-bottom: 12px;
            box-shadow: 0 4px 24px rgba(252,91,0,0.12);
        }
        .widget-header {
            display: flex; align-items: center;
            justify-content: space-between; margin-bottom: 14px;
            flex-wrap: wrap; gap: 8px;
        }
        .widget-title {
            font-weight: 800; color: var(--text-bright);
            font-size: 15px; display: flex; align-items: center; gap: 7px;
        }
        .widget-title i { color: var(--orange); font-size: 16px; }
        .interest-badge { background:rgba(255,122,0,0.15); color:#FF7A00; border:1px solid rgba(255,122,0,0.3); padding:3px 10px; border-radius:20px; font-size:10px; font-weight:800; }
        .widget-grid   { display:grid; grid-template-columns:1fr 1fr; gap:14px; margin-bottom:16px; }
        .widget-stat   { background:rgba(255,255,255,0.05); border-radius:10px; padding:14px; }
        .widget-stat-label { font-size:10px; color:var(--text-dim); font-weight:700; letter-spacing:1px; text-transform:uppercase; margin-bottom:5px; }
        .widget-stat-value { font-size:20px; font-weight:800; color:var(--text-bright); }
        .widget-stat-value.orange { color:var(--orange); }
        .widget-progress { height:4px; background:rgba(255,255,255,0.08); border-radius:4px; margin-bottom:12px; }
        .widget-progress-bar { height:100%; width:8%; background:var(--orange); border-radius:4px; }
        .widget-note   { font-size:11px; color:var(--text-dim); text-align:center; line-height:1.5; margin-bottom:18px; }

        /* ── CTA Buttons ── */
        .btn-installment {
            width: 100%; padding: 15px 20px; border-radius: 12px;
            background: linear-gradient(135deg, #FC5B00, #e04a00);
            color: white; border: none; cursor: pointer;
            font-weight: 800; font-size: 15px;
            display: flex; align-items: center; justify-content: center;
            gap: 9px; transition: .25s; margin-bottom: 10px;
            box-shadow: 0 4px 18px rgba(252,91,0,0.4);
            letter-spacing: .3px;
        }
        .btn-installment:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 28px rgba(252,91,0,0.5);
        }
        .btn-full {
            width:100%; padding:14px; border-radius:12px;
            background:rgba(255,255,255,0.06); color:var(--text-bright);
            border:1px solid rgba(255,255,255,0.12);
            cursor:pointer; font-weight:700; font-size:14px; transition:0.3s;
        }
        .btn-full:hover { background:rgba(255,255,255,0.12); }

        /* ── Trust Badges ── */
        .trust-row { display:flex; justify-content:space-around; margin-top:18px; }
        .trust-item { text-align:center; font-size:10px; color:var(--text-dim); letter-spacing:.5px; }
        .trust-item i { display:block; font-size:18px; color:var(--text-mid); margin-bottom:6px; }

        /* ── Section Labels ── */
        .section-label { font-size:12px; font-weight:800; color:var(--text-dim); text-transform:uppercase; letter-spacing:2px; margin-bottom:18px; }

        /* ── Specs Grid ── */
        .specs-section { margin-top:40px; }
        .specs-grid    { display:grid; grid-template-columns:repeat(auto-fill,minmax(220px,1fr)); gap:14px; }
        .spec-card {
            background:#1a1a2e; border:1px solid rgba(255,255,255,0.08);
            border-radius:14px; padding:18px; transition:border-color .2s;
        }
        .spec-card:hover { border-color:rgba(252,91,0,0.4); }
        .spec-icon { font-size:18px; color:var(--orange); margin-bottom:10px; }
        .spec-key  { font-size:12px; color:var(--text-dim); font-weight:600; margin-bottom:5px; }
        .spec-val  { font-size:15px; color:var(--text-bright); font-weight:700; }

        /* ── Technical Deep Dive ── */
        .tech-section { margin-top:48px; }
        .tech-grid    { display:grid; grid-template-columns:repeat(auto-fill,minmax(260px,1fr)); gap:16px; }
        .tech-card {
            background:#1a1a2e; border:1px solid rgba(255,255,255,0.08);
            border-radius:16px; padding:22px;
        }
        .tech-card h4 { color:var(--orange); font-size:15px; font-weight:700; margin-bottom:10px; }
        .tech-card p  { color:var(--text-mid); font-size:13px; line-height:1.7; }

        /* ── Read More ── */
        .desc-clamp {
            display: -webkit-box;
            -webkit-line-clamp: 4;
            -webkit-box-orient: vertical;
            overflow: hidden;
            position: relative;
        }
        .desc-clamp.expanded {
            -webkit-line-clamp: unset;
            display: block;
        }
        .read-more-btn {
            background: none; border: none; padding: 4px 0; cursor: pointer;
            color: var(--orange); font-size: 12px; font-weight: 700;
            display: flex; align-items: center; gap: 5px; margin-top: 6px;
            transition: opacity .2s;
        }
        .read-more-btn:hover { opacity: .75; }

        /* ── Full Description HTML ── */
        .full-description    { margin-top:40px; }
        .full-description h3 { font-size:18px; font-weight:800; color:var(--text-bright); margin-bottom:16px; }
        .desc-content        { color:var(--text-mid); font-size:14px; line-height:1.8; }
        .desc-content ul     { padding-left:20px; }
        .desc-content li     { margin-bottom:6px; }
        .desc-content img    { max-width:100%; border-radius:12px; margin:16px 0; }

        /* ── Animations ── */
        @keyframes fadeUp { from{opacity:0;transform:translateY(20px)} to{opacity:1;transform:none} }
        .detail-wrapper { animation:fadeUp 0.4s ease; }

        @media(max-width:900px) {
            .detail-wrapper { display: flex; flex-direction: column; }
            .info-panel { order: -1; position: static; }
        }
    </style>
</head>
<body>
    <?php include '../system/mobile-menu.php'; ?>

    <div class="app-container">
        <?php include '../system/sidebar.php'; ?>

        <div class="main-content" style="padding:30px;">
            <!-- Breadcrumb -->
            <div class="breadcrumb">
                                <a href="catalog.php"><i class="fas fa-store"></i> Catalog</a>
                <span><i class="fas fa-chevron-right" style="font-size:9px;"></i></span>
                <span id="bcCategory">Equipment</span>
                <span><i class="fas fa-chevron-right" style="font-size:9px;"></i></span>
                <span id="bcName" style="color:white; font-weight:600;">Loading...</span>
            </div>

            <!-- Loading -->
            <div id="loadingState" style="text-align:center; padding:80px; color:#555;">
                <i class="fas fa-spinner fa-spin" style="font-size:28px; color:var(--orange); margin-bottom:14px; display:block;"></i>
                Fetching product details from mother domain...
            </div>

            <!-- Detail Content -->
            <div id="detailContent" style="display:none;">

                <!-- Top badge -->
                <div id="categoryBadge"></div>

                <div class="detail-wrapper" id="detailWrapper">

                    <!-- LEFT: Gallery + Specs -->
                    <div>
                        <!-- Gallery -->
                        <div class="gallery-main">
                            <img id="mainImage" src="" alt="Product" onerror="this.onerror=null;this.src='<?php echo ASSET_URL; ?>img/placeholder.svg'">
                        </div>
                        <div class="gallery-thumbs" id="galleryThumbs"></div>

                        <!-- Specs -->
                        <div class="specs-section" id="specsSection" style="display:none;">
                            <div class="section-label">Specifications</div>
                            <div class="specs-grid" id="specsGrid"></div>
                        </div>

                        <!-- Technical Deep Dive -->
                        <div class="tech-section" id="techSection" style="display:none;">
                            <div class="section-label">Technical Deep Dive</div>
                            <div class="tech-grid" id="techGrid"></div>
                        </div>

                        <!-- Full Description -->
                        <div class="full-description" id="fullDescSection" style="display:none;">
                            <h3>Product Overview</h3>
                            <div class="desc-content" id="fullDescContent"></div>
                        </div>
                    </div>

                    <!-- RIGHT: Info + Installment Widget -->
                    <div class="info-panel">
                        <!-- Category badge -->
                        <div class="category-badge" id="topBadge">
                            <i class="fas fa-microphone-alt"></i>
                            <span id="badgeText">EQUIPMENT</span>
                        </div>

                        <h1 class="product-title" id="productTitle">Loading...</h1>

                        <!-- Price -->
                        <div class="price-block">
                            <div class="price-main">
                                <span id="priceValue">0</span>
                                <span class="price-currency" id="priceCurrency">TSH</span>
                            </div>
                        </div>

                        <!-- Installment Widget (prominent, first) -->
                        <div class="installment-widget" id="installmentWidget">
                            <div class="widget-header">
                                <div class="widget-title">
                                    <i class="fas fa-wallet"></i>
                                    Buy on Installments
                                </div>
                                <span class="interest-badge">0% INTEREST</span>
                            </div>
                            <div class="widget-grid">
                                <div class="widget-stat">
                                    <div class="widget-stat-label">Initial Deposit</div>
                                    <div class="widget-stat-value orange" id="depositAmount">—</div>
                                    <div style="font-size:10px;color:var(--text-dim);">(30%)</div>
                                </div>
                                <div class="widget-stat">
                                    <div class="widget-stat-label">Balance Duration</div>
                                    <div class="widget-stat-value" id="balanceDuration">3 Months</div>
                                </div>
                            </div>
                            <div class="widget-progress"><div class="widget-progress-bar"></div></div>
                            <p class="widget-note">30% deposit today. Remaining balance cleared within 3 months.</p>

                            <button class="btn-installment" id="btnInstallment">
                                <i class="fas fa-shopping-cart"></i>
                                Confirm Installment Plan
                            </button>
                            <button class="btn-full" id="btnFullPay">
                                Pay in Full (<span id="fullPrice">—</span>)
                            </button>
                        </div>

                        <!-- Description (shown below widget) -->
                        <div style="margin-bottom:16px;">
                            <p class="product-desc desc-clamp" id="productDesc"></p>
                            <button class="read-more-btn" id="readMoreBtn" style="display:none;" onclick="toggleReadMore()">
                                <i class="fas fa-chevron-down" id="readMoreIcon"></i>
                                <span id="readMoreLabel">Read More</span>
                            </button>
                        </div>

                        <!-- Trust Badges -->
                        <div class="trust-row">
                            <div class="trust-item"><i class="fas fa-shield-alt"></i>Genuine</div>
                            <div class="trust-item"><i class="fas fa-truck"></i>Free Ship</div>
                            <div class="trust-item"><i class="fas fa-award"></i>2Yr Warranty</div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Dependencies moved to head -->
    <script>
        const API_BASE = '<?php echo BASE_URL; ?>apis/gateway.php';
        const PRODUCT_ID  = <?= $productId ?>;
        const escHtml = (v) => String(v ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
        function sanitizeHtml(dirty) {
            const tpl = document.createElement('template');
            tpl.innerHTML = String(dirty || '');
            tpl.content.querySelectorAll('script,iframe,object,embed,style').forEach(el => el.remove());
            tpl.content.querySelectorAll('*').forEach(el => {
                [...el.attributes].forEach(attr => {
                    if (/^on/i.test(attr.name) || /javascript:/i.test(attr.value)) {
                        el.removeAttribute(attr.name);
                    }
                });
            });
            return tpl.innerHTML;
        }
        const SPEC_ICONS  = {
            'Pattern': 'fas fa-bullseye', 'Directional': 'fas fa-bullseye',
            'Frequency': 'fas fa-wave-square', 'Frequency Range': 'fas fa-wave-square',
            'SPL': 'fas fa-volume-up', 'Noise': 'fas fa-bell-slash',
            'Impedance': 'fas fa-bolt', 'Sensitivity': 'fas fa-broadcast-tower',
            'Weight': 'fas fa-weight', 'Connector': 'fas fa-plug',
            'Power': 'fas fa-power-off', 'Bit Depth': 'fas fa-microchip',
            'Sample Rate': 'fas fa-tachometer-alt', 'Inputs': 'fas fa-arrow-down',
            'Outputs': 'fas fa-arrow-up', 'default': 'fas fa-sliders-h'
        };

        function getSpecIcon(key) {
            for (const [k,v] of Object.entries(SPEC_ICONS)) {
                if (key.toLowerCase().includes(k.toLowerCase())) return v;
            }
            return SPEC_ICONS.default;
        }

        $(document).ready(function() {
            $.getJSON(API_BASE + '?module=products&action=detail&id=' + PRODUCT_ID, function(res) {
                document.getElementById('loadingState').style.display = 'none';
                if (!res.success) {
                    document.getElementById('detailContent').innerHTML = `<div style="text-align:center;padding:80px;color:#555;">${escHtml(res.message || 'Product unavailable')}</div>`;
                    document.getElementById('detailContent').style.display = 'block';
                    return;
                }

                const p = res.data;
                const curr = res.currency || 'TSH';
                const depositVal = Math.round(p.selling_price * 0.30);
                const deposit = depositVal.toLocaleString();
                const balance = Math.round(p.selling_price - depositVal).toLocaleString();
                const isBundle = p.type === 'bundle';

                // Breadcrumb
                document.getElementById('bcCategory').textContent = p.category || 'Equipment';
                document.getElementById('bcName').textContent = p.product_name;

                // Badge
                document.getElementById('badgeText').textContent = (isBundle ? 'STUDIO BUNDLE' : (p.category || 'Equipment')).toUpperCase();
                document.getElementById('topBadge').querySelector('i').className = isBundle ? 'fas fa-box-open' : 'fas fa-microphone-alt';

                // Info
                document.getElementById('productTitle').textContent = `${p.brand ? p.brand + ' ' : ''}${p.product_name}`;
                // Description — populate then check if it overflows for Read More
                const descEl = document.getElementById('productDesc');
                const descText = p.description || 'Professional studio equipment from the Ak23 catalog.';
                descEl.textContent = descText;
                // Show Read More if description is long (overflows 4 lines)
                setTimeout(function() {
                    if (descEl.scrollHeight > descEl.clientHeight + 4) {
                        document.getElementById('readMoreBtn').style.display = 'flex';
                    }
                }, 50);

                // Price
                document.getElementById('priceValue').textContent = p.selling_price.toLocaleString();
                document.getElementById('priceCurrency').textContent = curr;
                document.getElementById('depositAmount').textContent = deposit;
                document.getElementById('fullPrice').textContent = `${p.selling_price.toLocaleString()} ${curr}`;

                // Gallery
                const placeholderImg = '<?php echo ASSET_URL; ?>img/placeholder.svg';
                const mainImg = document.getElementById('mainImage');
                mainImg.onerror = function() {
                    this.onerror = null;
                    this.src = placeholderImg;
                };
                mainImg.src = p.image_url || placeholderImg;
                const thumbs = document.getElementById('galleryThumbs');
                const allImages = [p.image_url, ...(p.gallery || [])].filter(Boolean);
                if (allImages.length > 1) {
                    thumbs.innerHTML = allImages.map((img, i) => `
                        <div class="gallery-thumb ${i===0?'active':''}" onclick="switchImage('${escHtml(img)}', this)">
                            <img src="${escHtml(img)}" onerror="this.parentElement.style.display='none'">
                        </div>`).join('');
                }

                // Specs
                const specs = p.specs || {};
                const specKeys = Object.keys(specs);
                if (specKeys.length > 0) {
                    const specsSection = document.getElementById('specsSection');
                    const specsGrid   = document.getElementById('specsGrid');
                    specsGrid.innerHTML = specKeys.map(k => `
                        <div class="spec-card">
                            <div class="spec-icon"><i class="${getSpecIcon(k)}"></i></div>
                            <div class="spec-key">${escHtml(k)}</div>
                            <div class="spec-val">${escHtml(specs[k])}</div>
                        </div>`).join('');
                    specsSection.style.display = 'block';
                } else {
                    // Fallback: show generic specs from description
                    const descText = p.description || '';
                    const lines = descText.split('\n').filter(l => l.includes(':') || l.startsWith('-'));
                    if (lines.length > 0) {
                        const specsSection = document.getElementById('specsSection');
                        const specsGrid   = document.getElementById('specsGrid');
                        const fallback = [
                            { k: 'Brand', v: p.brand || 'AK23' },
                            { k: 'Category', v: p.category || 'Equipment' },
                            { k: 'Type', v: p.type === 'bundle' ? 'Studio Bundle' : 'Individual Unit' },
                            { k: 'Installment', v: `30% Deposit (${deposit} ${curr}) + 3-Mo Balance` },
                        ];
                        specsGrid.innerHTML = fallback.map(({k, v}) => `
                            <div class="spec-card">
                                <div class="spec-icon"><i class="${getSpecIcon(k)}"></i></div>
                                <div class="spec-key">${escHtml(k)}</div>
                                <div class="spec-val">${escHtml(v)}</div>
                            </div>`).join('');
                        specsSection.style.display = 'block';
                    }
                }

                // Features → Tech Deep Dive
                const features = p.features || [];
                if (features.length > 0) {
                    const techSection = document.getElementById('techSection');
                    const techGrid    = document.getElementById('techGrid');
                    techGrid.innerHTML = features.map(f => `
                        <div class="tech-card">
                            <h4>${escHtml(f.title || f.name || 'Feature')}</h4>
                            <p>${escHtml(f.description || f.body || '')}</p>
                        </div>`).join('');
                    techSection.style.display = 'block';
                } else {
                    // Fallback tech cards
                    const fallbackFeatures = [
                        { title: 'Professional Grade', desc: 'Industry-standard equipment trusted by professional studios worldwide.' },
                        { title: 'Flexible Financing', desc: 'Get this equipment today with a 30% deposit and clear the rest within 3 months through StudioPay.' },
                        { title: 'Genuine Product', desc: 'Sourced directly from authorized distributors with full manufacturer warranty.' },
                    ];
                    const techSection = document.getElementById('techSection');
                    const techGrid    = document.getElementById('techGrid');
                    techGrid.innerHTML = fallbackFeatures.map(f => `
                        <div class="tech-card">
                            <h4>${escHtml(f.title)}</h4>
                            <p>${escHtml(f.desc)}</p>
                        </div>`).join('');
                    techSection.style.display = 'block';
                }

                // Full description HTML — sanitize and strip broken external CDN images
                if (p.full_description) {
                    document.getElementById('fullDescContent').innerHTML = sanitizeHtml(p.full_description);
                    document.getElementById('fullDescSection').style.display = 'block';
                    // Hide any image that fails to load (e.g. third-party CDN)
                    document.querySelectorAll('#fullDescContent img').forEach(img => {
                        img.onerror = function() { this.style.display = 'none'; };
                        // Also wrap in try to catch already-broken cached images
                        if (img.complete && img.naturalWidth === 0) img.style.display = 'none';
                    });
                }

                // Installment CTA
                document.getElementById('btnInstallment').onclick = function() {
                    Swal.fire({
                        title: 'Apply for Financing?',
                        html: `<p style="color:#aaa">Start an installment plan for <strong style="color:#FC5B00">${escHtml(p.product_name)}</strong></p>
                               <p style="color:#aaa;margin-top:10px">Deposit: <strong style="color:white">${escHtml(deposit)} ${escHtml(curr)} (30%)</strong></p>
                               <p style="color:#aaa;margin-top:5px">Balance: <strong style="color:white">${escHtml(balance)} ${escHtml(curr)}</strong> (Clear within 3 months)</p>`,
                        icon: 'info', showCancelButton: true,
                        confirmButtonColor: '#FC5B00', confirmButtonText: 'Start Application',
                        background: '#1a1a2e',
                    }).then(r => { if (r.isConfirmed) window.location.href = `../installments/add.php?product_id=${PRODUCT_ID}`; });
                };
                document.getElementById('btnFullPay').onclick = function() {
                    Swal.fire({
                        title: 'Choose Payment Method',
                        html: `<div style="text-align:left; margin-top:15px;">
                                <div style="margin-bottom:12px;">
                                    <input type="radio" name="pay_method" value="Selcom" id="m_selcom" checked>
                                    <label for="m_selcom" style="color:white; margin-left:8px;"><strong>Mobile Pay (Selcom)</strong><br><small style="color:#888;margin-left:24px;">Automatic activation via M-Pesa, Airtel, Tigo</small></label>
                                </div>
                                <div>
                                    <input type="radio" name="pay_method" value="Offline Cash" id="m_offline">
                                    <label for="m_offline" style="color:white; margin-left:8px;"><strong>Offline Cash / Bank</strong><br><small style="color:#888;margin-left:24px;">Requires manual verification by Admin</small></label>
                                </div>
                                <div id="phone_field" style="margin-top:15px;">
                                    <label style="color:#888; font-size:12px; display:block; margin-bottom:5px;">Mobile Number</label>
                                    <input type="text" id="pay_phone" class="swal2-input" style="margin:0; width:100%;" placeholder="07XXXXXXXX">
                                </div>
                               </div>`,
                        icon: 'info',
                        showCancelButton: true,
                        confirmButtonColor: '#FC5B00',
                        confirmButtonText: 'Proceed to Pay',
                        background: '#1a1a2e',
                        didOpen: () => {
                            $('input[name="pay_method"]').on('change', function() {
                                if (this.value === 'Selcom') $('#phone_field').show();
                                else $('#phone_field').hide();
                            });
                        },
                        preConfirm: () => {
                            const method = $('input[name="pay_method"]:checked').val();
                            const phone = $('#pay_phone').val();
                            if (method === 'Selcom' && !phone) {
                                Swal.showValidationMessage('Phone number is required for Mobile Pay');
                                return false;
                            }
                            return { method, phone };
                        }
                    }).then(r => {
                        if (r.isConfirmed) {
                            const postData = {
                                product_id: PRODUCT_ID,
                                method: r.value.method,
                                phone: r.value.phone
                            };
                            $.post(API_BASE + '?module=payments&action=processFull', postData, function(res) {
                                if (res.success) {
                                    Swal.fire('Success', res.message, 'success').then(() => {
                                        window.location.href = '../payments/index.php';
                                    });
                                } else {
                                    Swal.fire('Error', res.message, 'error');
                                }
                            }, 'json');
                        }
                    });
                };

                document.getElementById('detailContent').style.display = 'block';
            });
        });

        function switchImage(src, el) {
            document.getElementById('mainImage').style.opacity = '0';
            setTimeout(() => {
                document.getElementById('mainImage').src = src;
                document.getElementById('mainImage').style.opacity = '1';
            }, 200);
            document.querySelectorAll('.gallery-thumb').forEach(t => t.classList.remove('active'));
            el.classList.add('active');
        }

        function toggleReadMore() {
            const desc  = document.getElementById('productDesc');
            const icon  = document.getElementById('readMoreIcon');
            const label = document.getElementById('readMoreLabel');
            const expanded = desc.classList.toggle('expanded');
            icon.className  = expanded ? 'fas fa-chevron-up' : 'fas fa-chevron-down';
            label.textContent = expanded ? 'Read Less' : 'Read More';
        }
    </script>
</body>
</html>
