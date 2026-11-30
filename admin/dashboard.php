
<?php
session_start();

require_once __DIR__ . '/../config/koneksi.php';

if (!isset($_SESSION['id_user']) || $_SESSION['role'] !== 'admin') {
    header("Location: ../auth/login.php");
    exit;
}

function hitungData($conn, $query)
{
    $result = mysqli_query($conn, $query);

    if (!$result) {
        return 0;
    }

    $data = mysqli_fetch_assoc($result);
    return (int) ($data['total'] ?? 0);
}

$totalPengguna = hitungData($conn, "SELECT COUNT(*) AS total FROM users");
$totalPetugas = hitungData($conn, "SELECT COUNT(*) AS total FROM users WHERE role='petugas'");
$totalPeminjam = hitungData($conn, "SELECT COUNT(*) AS total FROM users WHERE role='peminjam'");
$totalAlat = hitungData($conn, "SELECT COUNT(*) AS total FROM alat");
$totalKategori = hitungData($conn, "SELECT COUNT(*) AS total FROM kategori");
$totalPeminjaman = hitungData($conn, "SELECT COUNT(*) AS total FROM peminjaman");

$petugasMenunggu = hitungData(
    $conn,
    "SELECT COUNT(*) AS total FROM users WHERE role='petugas' AND status='nonaktif'"
);

$namaAdmin = $_SESSION['nama_lengkap'] ?? 'Administrator';
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Dashboard Admin | Laboratory System</title>

    <script src="https://unpkg.com/lucide@latest"></script>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Playfair+Display:wght@600;700&display=swap" rel="stylesheet">

    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'DM Sans', sans-serif;
            background: #f5f0e9;
            color: #403127;
        }

        .main-content {
            margin-left: 265px;
            padding: 35px 38px;
            min-height: 100vh;
        }

        .topbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 30px;
            gap: 15px;
        }

        .page-heading h1 {
            font-family: 'Playfair Display', serif;
            color: #493326;
            font-size: 30px;
        }

        .page-heading p {
            font-size: 13px;
            color: #978474;
            margin-top: 7px;
        }

        .admin-label {
            display: flex;
            align-items: center;
            gap: 9px;
            background: #e9ded1;
            padding: 11px 16px;
            border-radius: 30px;
            color: #70513b;
            font-size: 12px;
            font-weight: 700;
        }

        .admin-label i {
            width: 16px;
        }

        .welcome-card {
            position: relative;
            overflow: hidden;
            background: linear-gradient(115deg, #493326, #76513c);
            color: white;
            padding: 35px;
            border-radius: 18px;
            margin-bottom: 32px;
            box-shadow: 0 10px 25px rgba(73,51,38,.13);
        }

        .welcome-card::after {
            content: "";
            position: absolute;
            width: 230px;
            height: 230px;
            right: -65px;
            top: -90px;
            border: 1px solid rgba(255,255,255,.15);
            border-radius: 50%;
            box-shadow: 0 0 0 25px rgba(255,255,255,.04),
                        0 0 0 55px rgba(255,255,255,.03);
        }

        .welcome-eyebrow {
            color: #d7b99c;
            font-size: 11px;
            letter-spacing: 2px;
            font-weight: 700;
            margin-bottom: 13px;
        }

        .welcome-card h2 {
            font-family: 'Playfair Display', serif;
            font-size: 27px;
            margin-bottom: 12px;
        }

        .welcome-card p {
            color: #e8d9cb;
            font-size: 13px;
            line-height: 1.8;
            max-width: 570px;
        }

        .section-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 18px;
        }

        .section-heading h2 {
            font-size: 17px;
            color: #493326;
        }

        .section-heading span {
            font-size: 11px;
            color: #9a8776;
        }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 17px;
            margin-bottom: 33px;
        }

        .stat-card {
            background: #fffdf9;
            padding: 23px;
            border-radius: 14px;
            border: 1px solid #e9dfd4;
            box-shadow: 0 4px 12px rgba(70,48,34,.03);
            transition: .2s;
        }

        .stat-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 8px 20px rgba(70,48,34,.08);
        }

        .stat-top {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 20px;
        }

        .stat-icon {
            width: 43px;
            height: 43px;
            background: #eee3d6;
            color: #805d43;
            border-radius: 12px;
            display: flex;
            justify-content: center;
            align-items: center;
        }

        .stat-icon i {
            width: 21px;
            height: 21px;
        }

        .stat-number {
            font-size: 29px;
            font-weight: 800;
            color: #493326;
        }

        .stat-label {
            font-size: 13px;
            font-weight: 700;
            color: #705846;
            margin-top: 5px;
        }

        .stat-description {
            font-size: 11px;
            color: #a18f80;
            margin-top: 6px;
        }

        .notice-card {
            background: #fffdf9;
            border: 1px solid #e9dfd4;
            border-radius: 14px;
            padding: 22px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
        }

        .notice-content {
            display: flex;
            align-items: center;
            gap: 15px;
        }

        .notice-icon {
            width: 45px;
            height: 45px;
            background: #f3e7d5;
            color: #966d3d;
            display: flex;
            justify-content: center;
            align-items: center;
            border-radius: 12px;
        }

        .notice-icon i {
            width: 21px;
        }

        .notice-content h3 {
            font-size: 14px;
            color: #493326;
            margin-bottom: 6px;
        }

        .notice-content p {
            font-size: 12px;
            color: #998676;
        }

        .notice-count {
            min-width: 43px;
            height: 43px;
            background: #eee0cf;
            color: #795537;
            font-size: 19px;
            font-weight: 800;
            display: flex;
            justify-content: center;
            align-items: center;
            border-radius: 11px;
        }

        .footer {
            text-align: center;
            margin-top: 35px;
            font-size: 11px;
            color: #aa998b;
        }

        @media(max-width:1050px) {
            .stats-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media(max-width:768px) {
            .main-content {
                margin-left: 220px;
                padding: 22px;
            }

            .stats-grid {
                grid-template-columns: 1fr;
            }

            .topbar {
                align-items: flex-start;
                flex-direction: column;
            }
        }
    </style>
</head>

<body>

<?php require_once __DIR__ . '/sidebar.php'; ?>

<main class="main-content">

    <header class="topbar">
        <div class="page-heading">
            <h1>Dashboard</h1>
            <p>Kelola seluruh aktivitas laboratorium dalam satu tempat.</p>
        </div>

        <div class="admin-label">
            <i data-lucide="shield-check"></i>
            ADMINISTRATOR
        </div>
    </header>

    <section class="welcome-card">
        <div class="welcome-eyebrow">ADMIN CONTROL CENTER</div>

        <h2>Selamat Datang, <?= htmlspecialchars($namaAdmin) ?>!</h2>

        <p>
            Setiap inventaris memiliki nilai dan setiap proses membutuhkan
            ketelitian. Pantau data alat, kelola pengguna, serta kendalikan
            aktivitas peminjaman laboratorium melalui dashboard ini.
        </p>
    </section>

    <div class="section-heading">
        <h2>Ringkasan Sistem</h2>
        <span>Statistik keseluruhan</span>
    </div>

    <section class="stats-grid">

        <div class="stat-card">
            <div class="stat-top">
                <div class="stat-icon"><i data-lucide="users"></i></div>
            </div>
            <div class="stat-number"><?= $totalPengguna ?></div>
            <div class="stat-label">Total Pengguna</div>
            <div class="stat-description">Seluruh akun terdaftar</div>
        </div>

        <div class="stat-card">
            <div class="stat-top">
                <div class="stat-icon"><i data-lucide="user-check"></i></div>
            </div>
            <div class="stat-number"><?= $totalPetugas ?></div>
            <div class="stat-label">Total Petugas</div>
            <div class="stat-description">Petugas laboratorium</div>
        </div>

        <div class="stat-card">
            <div class="stat-top">
                <div class="stat-icon"><i data-lucide="graduation-cap"></i></div>
            </div>
            <div class="stat-number"><?= $totalPeminjam ?></div>
            <div class="stat-label">Total Peminjam</div>
            <div class="stat-description">Akun peminjam terdaftar</div>
        </div>

        <div class="stat-card">
            <div class="stat-top">
                <div class="stat-icon"><i data-lucide="package"></i></div>
            </div>
            <div class="stat-number"><?= $totalAlat ?></div>
            <div class="stat-label">Data Alat</div>
            <div class="stat-description">Jenis inventaris alat</div>
        </div>

        <div class="stat-card">
            <div class="stat-top">
                <div class="stat-icon"><i data-lucide="layers"></i></div>
            </div>
            <div class="stat-number"><?= $totalKategori ?></div>
            <div class="stat-label">Kategori Alat</div>
            <div class="stat-description">Pengelompokan inventaris</div>
        </div>

        <div class="stat-card">
            <div class="stat-top">
                <div class="stat-icon"><i data-lucide="clipboard-list"></i></div>
            </div>
            <div class="stat-number"><?= $totalPeminjaman ?></div>
            <div class="stat-label">Total Peminjaman</div>
            <div class="stat-description">Seluruh transaksi tercatat</div>
        </div>

    </section>

    <div class="section-heading">
        <h2>Perlu Perhatian</h2>
        <span>Informasi administrasi</span>
    </div>

    <section class="notice-card">
        <div class="notice-content">
            <div class="notice-icon">
                <i data-lucide="user-round-check"></i>
            </div>

            <div>
                <h3>Verifikasi Akun Petugas</h3>
                <p>
                    <?= $petugasMenunggu ?> akun petugas menunggu persetujuan administrator.
                </p>
            </div>
        </div>

        <div class="notice-count">
            <?= $petugasMenunggu ?>
        </div>
    </section>

    <footer class="footer">
        © <?= date('Y') ?> Laboratory Equipment Management System
        <br>
        Manage Resources. Maintain Excellence.
    </footer>

</main>

<script>
    lucide.createIcons();
</script>

</body>
</html>
