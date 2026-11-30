
<?php

$currentPage = basename($_SERVER['PHP_SELF']);

$menuItems = [
    [
        'title' => 'Dashboard',
        'url' => 'dashboard.php',
        'icon' => 'layout-dashboard',
        'group' => 'OVERVIEW'
    ],

    [
        'title' => 'Data Pengguna',
        'url' => 'users.php',
        'icon' => 'users',
        'group' => 'MANAJEMEN DATA'
    ],
    [
        'title' => 'Kategori Alat',
        'url' => 'kategori.php',
        'icon' => 'layers'
    ],
    [
        'title' => 'Data Alat',
        'url' => 'alat.php',
        'icon' => 'package'
    ],

    [
        'title' => 'Scan Barcode',
        'url' => 'scan_barcode.php',
        'icon' => 'scan-barcode',
        'group' => 'INVENTARIS'
    ],
    [
        'title' => 'Cetak Label',
        'url' => 'cetak_label.php',
        'icon' => 'barcode'
    ],

    [
        'title' => 'Peminjaman',
        'url' => 'peminjaman.php',
        'icon' => 'clipboard-list',
        'group' => 'TRANSAKSI'
    ],
    [
        'title' => 'Pengembalian',
        'url' => 'pengembalian.php',
        'icon' => 'package-check'
    ],
    [
        'title' => 'Cetak Struk',
        'url' => 'cetak_struk.php',
        'icon' => 'receipt'
    ],

    [
        'title' => 'Log Aktivitas',
        'url' => 'log_aktivitas.php',
        'icon' => 'history',
        'group' => 'LAINNYA'
    ],
];

?>

<style>
    * {
        box-sizing: border-box;
    }

    .admin-sidebar {
        width: 265px;
        height: 100vh;
        position: fixed;
        top: 0;
        left: 0;
        bottom: 0;
        background: #35251e;
        color: #f8f0e7;
        padding: 27px 19px 20px;
        display: flex;
        flex-direction: column;
        z-index: 100;
        overflow-y: auto;
        font-family: 'DM Sans', 'Segoe UI', sans-serif;
    }

    /* BRAND */

    .sidebar-brand {
        display: flex;
        align-items: center;
        gap: 13px;
        padding: 5px 8px 27px;
        border-bottom: 1px solid rgba(255,255,255,.12);
        margin-bottom: 25px;
    }

    .brand-logo {
        width: 46px;
        height: 46px;
        flex-shrink: 0;
        background: #c49a70;
        color: #35251e;
        border-radius: 14px;
        display: flex;
        align-items: center;
        justify-content: center;
    }

    .brand-logo i {
        width: 25px;
        height: 25px;
    }

    .brand-name {
        font-size: 16px;
        font-weight: 800;
        letter-spacing: .5px;
        color: #fff8ef;
    }

    .brand-subtitle {
        font-size: 10px;
        letter-spacing: 2px;
        color: #c4a991;
        margin-top: 5px;
    }

    /* LABEL MENU */

    .sidebar-label {
        font-size: 10px;
        font-weight: 700;
        letter-spacing: 1.8px;
        color: #a9907e;
        padding: 0 12px;
        margin: 0 0 12px;
    }

    /* MENU */

    .sidebar-menu {
        display: flex;
        flex-direction: column;
        gap: 6px;
    }

    .sidebar-menu a {
        display: flex;
        align-items: center;
        gap: 13px;
        padding: 12px 14px;
        border-radius: 10px;
        text-decoration: none;
        color: #d5c4b5;
        font-size: 13px;
        font-weight: 500;
        transition: all .2s ease;
    }

    .sidebar-menu a i {
        width: 19px;
        height: 19px;
        flex-shrink: 0;
    }

    .sidebar-menu a:hover {
        background: rgba(255,255,255,.08);
        color: white;
        transform: translateX(2px);
    }

    .sidebar-menu a.active {
        background: #c49a70;
        color: #35251e;
        font-weight: 700;
        box-shadow: 0 5px 15px rgba(0,0,0,.12);
    }

    /* USER */

    .sidebar-bottom {
        margin-top: auto;
        padding-top: 18px;
        border-top: 1px solid rgba(255,255,255,.12);
    }

    .sidebar-user {
        display: flex;
        align-items: center;
        gap: 11px;
        padding: 10px;
        margin-bottom: 10px;
    }

    .user-avatar {
        width: 37px;
        height: 37px;
        flex-shrink: 0;
        border-radius: 50%;
        background: #80604a;
        color: white;
        display: flex;
        align-items: center;
        justify-content: center;
    }

    .user-avatar i {
        width: 19px;
        height: 19px;
    }

    .user-info strong {
        display: block;
        font-size: 12px;
        color: white;
    }

    .user-info span {
        display: block;
        color: #bda997;
        font-size: 11px;
        margin-top: 4px;
    }

    /* LOGOUT */

    .sidebar-logout {
        display: flex;
        align-items: center;
        gap: 12px;
        padding: 12px 14px;
        border-radius: 9px;
        color: #e8c3b5;
        background: rgba(255,255,255,.06);
        text-decoration: none;
        font-size: 13px;
        transition: .2s;
    }

    .sidebar-logout:hover {
        background: #8b5141;
        color: white;
    }

    .sidebar-logout i {
        width: 18px;
        height: 18px;
    }

    /* SCROLLBAR */

    .admin-sidebar::-webkit-scrollbar {
        width: 5px;
    }

    .admin-sidebar::-webkit-scrollbar-thumb {
        background: #76513c;
        border-radius: 10px;
    }

    /* RESPONSIVE */

    @media(max-width:768px) {
        .admin-sidebar {
            width: 220px;
        }
    }
</style>


<aside class="admin-sidebar">

    <!-- BRAND -->
    <div class="sidebar-brand">

        <div class="brand-logo">
            <i data-lucide="flask-conical"></i>
        </div>

        <div>
            <div class="brand-name">
                LABORATORY
            </div>

            <div class="brand-subtitle">
                EQUIPMENT SYSTEM
            </div>
        </div>

    </div>


    <!-- MENU -->
    <nav class="sidebar-menu">

        <?php foreach ($menuItems as $menu): ?>

            <?php if (isset($menu['group'])): ?>

                <div
                    class="sidebar-label"
                    style="margin-top: 20px;"
                >
                    <?= htmlspecialchars($menu['group']) ?>
                </div>

            <?php endif; ?>


            <a
                href="<?= htmlspecialchars($menu['url']) ?>"
                class="<?= $currentPage === $menu['url'] ? 'active' : '' ?>"
            >

                <i data-lucide="<?= htmlspecialchars($menu['icon']) ?>"></i>

                <span>
                    <?= htmlspecialchars($menu['title']) ?>
                </span>

            </a>

        <?php endforeach; ?>

    </nav>


    <!-- USER PROFILE -->
    <div class="sidebar-bottom">

        <div class="sidebar-user">

            <div class="user-avatar">
                <i data-lucide="user-round"></i>
            </div>

            <div class="user-info">

                <strong>
                    <?= htmlspecialchars(
                        $_SESSION['nama_lengkap'] ?? 'Administrator'
                    ) ?>
                </strong>

                <span>
                    Administrator
                </span>

            </div>

        </div>


        <!-- LOGOUT -->
        <a
            href="../auth/logout.php"
            class="sidebar-logout"
        >

            <i data-lucide="log-out"></i>

            <span>
                Keluar dari Sistem
            </span>

        </a>

    </div>

</aside>


<script>
    if (typeof lucide !== 'undefined') {
        lucide.createIcons();
    }
</script>
