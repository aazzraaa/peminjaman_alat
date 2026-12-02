
<?php

$halamanAktif = basename($_SERVER['PHP_SELF']);

$namaPetugas = $_SESSION['nama_lengkap'] ?? 'Petugas';
$usernamePetugas = $_SESSION['username'] ?? 'petugas';

?>

<style>
    .petugas-sidebar {
        width: 260px;
        height: 100vh;
        background: #35251e;
        color: #fff;
        position: fixed;
        top: 0;
        left: 0;
        display: flex;
        flex-direction: column;
        z-index: 1000;
        font-family: 'DM Sans', sans-serif;
        overflow: hidden;
    }

    .petugas-brand {
        padding: 26px 24px;
        border-bottom: 1px solid rgba(255,255,255,.1);
        flex-shrink: 0;
    }

    .petugas-brand-icon {
        width: 43px;
        height: 43px;
        background: #c49a70;
        color: #35251e;
        border-radius: 12px;
        display: flex;
        align-items: center;
        justify-content: center;
        margin-bottom: 13px;
    }

    .petugas-brand h2 {
        font-size: 19px;
        margin: 0;
        font-weight: 700;
        color: #fff;
    }

    .petugas-brand p {
        margin: 5px 0 0;
        font-size: 11px;
        letter-spacing: 2px;
        color: #c49a70;
    }

    .petugas-menu-title {
        color: #a99587;
        font-size: 10px;
        letter-spacing: 1.5px;
        font-weight: 700;
        padding: 22px 25px 10px;
    }

    .petugas-nav {
        padding: 0 14px 20px;
        flex: 1;
        overflow-y: auto;
    }

    .petugas-nav::-webkit-scrollbar {
        width: 4px;
    }

    .petugas-nav::-webkit-scrollbar-thumb {
        background: #76513c;
        border-radius: 10px;
    }

    .petugas-nav a {
        display: flex;
        align-items: center;
        gap: 13px;
        padding: 12px 15px;
        margin-bottom: 5px;
        border-radius: 9px;
        color: #d7c8bd;
        text-decoration: none;
        font-size: 13px;
        transition: .2s;
    }

    .petugas-nav a:hover {
        background: rgba(255,255,255,.08);
        color: #fff;
    }

    .petugas-nav a.active {
        background: #76513c;
        color: #fff;
        font-weight: 600;
    }

    .petugas-nav a i {
        width: 18px;
        height: 18px;
        flex-shrink: 0;
    }

    .petugas-profile {
        padding: 18px;
        border-top: 1px solid rgba(255,255,255,.1);
        flex-shrink: 0;
        background: #35251e;
    }

    .petugas-profile-info {
        display: flex;
        align-items: center;
        gap: 11px;
        margin-bottom: 16px;
    }

    .petugas-avatar {
        width: 39px;
        height: 39px;
        flex-shrink: 0;
        border-radius: 50%;
        background: #c49a70;
        color: #35251e;
        display: flex;
        align-items: center;
        justify-content: center;
        font-weight: 700;
    }

    .petugas-profile-info strong {
        display: block;
        font-size: 12px;
        color: #fff;
    }

    .petugas-profile-info small {
        color: #bba99b;
        font-size: 11px;
    }

    .petugas-logout {
        display: flex;
        align-items: center;
        justify-content: center;
        gap: 9px;
        padding: 11px;
        border-radius: 8px;
        background: rgba(220,80,70,.13);
        color: #f2a49d;
        text-decoration: none;
        font-size: 12px;
        font-weight: 600;
        transition: .2s;
    }

    .petugas-logout:hover {
        background: #a94438;
        color: #fff;
    }

    .petugas-logout i {
        width: 16px;
        height: 16px;
    }

    @media(max-width: 768px) {
        .petugas-sidebar {
            width: 220px;
        }
    }
</style>

<aside class="petugas-sidebar">

    <!-- BRAND -->

    <div class="petugas-brand">

        <div class="petugas-brand-icon">
            <i data-lucide="package"></i>
        </div>

        <h2>Peminjaman Alat</h2>
        <p>PETUGAS PANEL</p>

    </div>

    <!-- NAVIGASI -->

    <nav class="petugas-nav">

        <div class="petugas-menu-title">MENU UTAMA</div>

        <a href="dashboard.php"
           class="<?= $halamanAktif === 'dashboard.php' ? 'active' : '' ?>">
            <i data-lucide="layout-dashboard"></i>
            <span>Dashboard</span>
        </a>

        <div class="petugas-menu-title">INVENTARIS</div>

        <a href="alat.php"
           class="<?= $halamanAktif === 'alat.php' ? 'active' : '' ?>">
            <i data-lucide="package"></i>
            <span>Data Alat</span>
        </a>

        <a href="scan_barcode.php"
           class="<?= $halamanAktif === 'scan_barcode.php' ? 'active' : '' ?>">
            <i data-lucide="scan-barcode"></i>
            <span>Scan Barcode</span>
        </a>

        <a href="cetak_label.php"
   class="<?= $halamanAktif === 'cetak_label.php' ? 'active' : '' ?>">
    <i data-lucide="printer"></i>
    <span>Cetak Label Barcode</span>
</a>

        <div class="petugas-menu-title">TRANSAKSI</div>

        <a href="peminjaman.php"
           class="<?= $halamanAktif === 'peminjaman.php' ? 'active' : '' ?>">
            <i data-lucide="clipboard-list"></i>
            <span>Peminjaman</span>
        </a>

        <a href="pengembalian.php"
           class="<?= $halamanAktif === 'pengembalian.php' ? 'active' : '' ?>">
            <i data-lucide="package-check"></i>
            <span>Pengembalian</span>
        </a>


        <a href="denda.php"
           class="<?= $halamanAktif === 'denda.php' ? 'active' : '' ?>">
            <i data-lucide="wallet"></i>
            <span>Denda</span>
        </a>

        <a href="cetak_struk.php"
           class="<?= $halamanAktif === 'cetak_struk.php' ? 'active' : '' ?>">
            <i data-lucide="printer"></i>
            <span>Cetak Struk</span>
        </a>

        <div class="petugas-menu-title">LAINNYA</div>

        <a href="log_aktivitas.php"
           class="<?= $halamanAktif === 'log_aktivitas.php' ? 'active' : '' ?>">
            <i data-lucide="history"></i>
            <span>Log Aktivitas</span>
        </a>

    </nav>

    <!-- PROFIL -->

    <div class="petugas-profile">

        <div class="petugas-profile-info">

            <div class="petugas-avatar">
                <?= e(strtoupper(substr($namaPetugas, 0, 1))) ?>
            </div>

            <div>
                <strong><?= e($namaPetugas) ?></strong>
                <small>@<?= e($usernamePetugas) ?> · Petugas</small>
            </div>

        </div>

        <a href="../auth/logout.php"
           class="petugas-logout"
           onclick="return confirm('Yakin ingin keluar dari akun petugas?')">

            <i data-lucide="log-out"></i>
            Keluar dari Akun

        </a>

    </div>

</aside>
