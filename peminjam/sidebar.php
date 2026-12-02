
<?php
$currentPage = basename($_SERVER['PHP_SELF']);

$menuItems = [
    [
        'title' => 'Dashboard',
        'url' => 'dashboard.php',
        'icon' => 'layout-dashboard'
    ],
    [
        'title' => 'Data Alat',
        'url' => 'alat.php',
        'icon' => 'package'
    ],
    [
        'title' => 'Ajukan Peminjaman',
        'url' => 'peminjaman.php',
        'icon' => 'clipboard-plus'
    ],
    [
        'title' => 'Peminjaman Saya',
        'url' => 'peminjaman_saya.php',
        'icon' => 'clipboard-list'
    ],
    [
        'title' => 'Riwayat Peminjaman',
        'url' => 'riwayat.php',
        'icon' => 'history'
    ],
    [
        'title' => 'Denda Saya',
        'url' => 'denda.php',
        'icon' => 'wallet'
    ],
    [
        'title' => 'Profil Saya',
        'url' => 'profil.php',
        'icon' => 'user-round'
    ]
];

$nama = $_SESSION['nama_lengkap'] ?? 'Peminjam';
$username = $_SESSION['username'] ?? '';
?>

<style>
    .borrower-sidebar {
        width: 260px;
        height: 100vh;
        position: fixed;
        top: 0;
        left: 0;
        z-index: 1000;
        background: #35251e;
        color: #fffaf5;
        display: flex;
        flex-direction: column;
        font-family: 'DM Sans', sans-serif;
        overflow-y: auto;
    }

    .borrower-brand {
        padding: 27px 23px;
        border-bottom: 1px solid rgba(255,255,255,.09);
    }

    .borrower-brand-top {
        display: flex;
        align-items: center;
        gap: 12px;
    }

    .borrower-brand-icon {
        width: 42px;
        height: 42px;
        border-radius: 12px;
        background: #76513c;
        display: flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
    }

    .borrower-brand-icon i {
        width: 22px;
        height: 22px;
    }

    .borrower-brand h2 {
        font-family: 'Playfair Display', serif;
        font-size: 17px;
        margin: 0 0 4px;
    }

    .borrower-brand span {
        color: #c6a990;
        font-size: 9px;
        letter-spacing: 2px;
        font-weight: 700;
    }

    .borrower-nav {
        padding: 22px 13px;
        flex: 1;
    }

    .borrower-nav-label {
        color: #a88c77;
        font-size: 9px;
        font-weight: 800;
        letter-spacing: 1.5px;
        padding: 0 12px;
        margin: 0 0 12px;
    }

    .borrower-nav a {
        display: flex;
        align-items: center;
        gap: 12px;
        color: #d7c7ba;
        text-decoration: none;
        padding: 12px 13px;
        border-radius: 9px;
        margin-bottom: 5px;
        font-size: 12px;
        font-weight: 600;
        transition: .2s;
    }

    .borrower-nav a i {
        width: 17px;
        height: 17px;
        flex-shrink: 0;
    }

    .borrower-nav a:hover {
        background: rgba(255,255,255,.08);
        color: white;
    }

    .borrower-nav a.active {
        background: #76513c;
        color: white;
        box-shadow: 0 4px 12px rgba(0,0,0,.12);
    }

    .borrower-profile {
        padding: 17px;
        border-top: 1px solid rgba(255,255,255,.09);
    }

    .borrower-profile-info {
        display: flex;
        align-items: center;
        gap: 11px;
        margin-bottom: 14px;
    }

    .borrower-avatar {
        width: 38px;
        height: 38px;
        border-radius: 50%;
        background: #c49a70;
        color: #35251e;
        display: flex;
        align-items: center;
        justify-content: center;
        font-weight: 800;
        font-size: 14px;
        flex-shrink: 0;
    }

    .borrower-profile-text {
        min-width: 0;
    }

    .borrower-profile-text strong {
        display: block;
        color: white;
        font-size: 11px;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    .borrower-profile-text span {
        display: block;
        color: #bda794;
        font-size: 10px;
        margin-top: 3px;
    }

    .borrower-logout {
        display: flex;
        align-items: center;
        gap: 9px;
        color: #e5b4a9;
        text-decoration: none;
        padding: 10px 12px;
        border-radius: 8px;
        background: rgba(255,255,255,.05);
        font-size: 11px;
        font-weight: 700;
    }

    .borrower-logout:hover {
        background: rgba(255,255,255,.1);
    }

    .borrower-logout i {
        width: 16px;
        height: 16px;
    }

    @media(max-width: 768px) {
        .borrower-sidebar {
            width: 220px;
        }
    }

    @media(max-width: 520px) {
        .borrower-sidebar {
            position: relative;
            width: 100%;
            height: auto;
        }

        .borrower-nav {
            padding: 12px;
        }

        .borrower-nav a {
            padding: 10px;
        }
    }
</style>

<aside class="borrower-sidebar">

    <div class="borrower-brand">
        <div class="borrower-brand-top">
            <div class="borrower-brand-icon">
                <i data-lucide="flask-conical"></i>
            </div>

            <div>
                <h2>Peminjaman Alat</h2>
                <span>PEMINJAM PANEL</span>
            </div>
        </div>
    </div>

    <nav class="borrower-nav">
        <div class="borrower-nav-label">MENU UTAMA</div>

        <?php foreach ($menuItems as $item): ?>
            <a
                href="<?= e($item['url']) ?>"
                class="<?= $currentPage === $item['url'] ? 'active' : '' ?>"
            >
                <i data-lucide="<?= e($item['icon']) ?>"></i>
                <span><?= e($item['title']) ?></span>
            </a>
        <?php endforeach; ?>
    </nav>

    <div class="borrower-profile">

        <div class="borrower-profile-info">
            <div class="borrower-avatar">
                <?= e(strtoupper(substr($nama, 0, 1))) ?>
            </div>

            <div class="borrower-profile-text">
                <strong><?= e($nama) ?></strong>
                <span>@<?= e($username) ?></span>
            </div>
        </div>

        <a href="../auth/logout.php" class="borrower-logout">
            <i data-lucide="log-out"></i>
            Keluar dari Akun
        </a>

    </div>

</aside>
