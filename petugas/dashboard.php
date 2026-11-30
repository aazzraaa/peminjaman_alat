
<?php
session_start();
require_once "../config/koneksi.php";

// Proteksi halaman khusus petugas
if (
    !isset($_SESSION['id_user']) ||
    !isset($_SESSION['role']) ||
    $_SESSION['role'] !== 'petugas'
) {
    header("Location: ../auth/login.php");
    exit;
}

function e($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function hitungData($conn, $sql) {
    $result = mysqli_query($conn, $sql);

    if (!$result) {
        return 0;
    }

    $data = mysqli_fetch_assoc($result);
    return (int)($data['total'] ?? 0);
}

$namaPetugas = $_SESSION['nama_lengkap'] ?? 'Petugas';

// Statistik
$totalAlat = hitungData($conn, "
    SELECT COUNT(*) AS total FROM alat
");

$totalPeminjaman = hitungData($conn, "
    SELECT COUNT(*) AS total FROM peminjaman
");

$peminjamanMenunggu = hitungData($conn, "
    SELECT COUNT(*) AS total
    FROM peminjaman
    WHERE status = 'menunggu'
");

$peminjamanDisetujui = hitungData($conn, "
    SELECT COUNT(*) AS total
    FROM peminjaman
    WHERE status = 'disetujui'
");

$totalPengembalian = hitungData($conn, "
    SELECT COUNT(*) AS total FROM pengembalian
");

// Peminjaman terbaru
$sqlTerbaru = "
    SELECT
        p.id_peminjaman,
        p.jumlah,
        p.tgl_pengajuan,
        p.tgl_pinjam,
        p.tgl_kembali_rencana,
        p.status,
        u.nama_lengkap,
        a.nama_alat,
        a.kode_alat
    FROM peminjaman p
    LEFT JOIN users u ON p.id_user = u.id_user
    LEFT JOIN alat a ON p.id_alat = a.id_alat
    ORDER BY p.id_peminjaman DESC
    LIMIT 8
";

$resultTerbaru = mysqli_query($conn, $sqlTerbaru);

function labelStatus($status) {
    $status = strtolower($status);

    $label = [
        'menunggu' => 'Menunggu',
        'disetujui' => 'Disetujui',
        'ditolak' => 'Ditolak',
        'dikembalikan' => 'Dikembalikan'
    ];

    return $label[$status] ?? ucfirst($status);
}

function formatTanggal($tanggal) {
    if (!$tanggal) {
        return '-';
    }

    return date('d/m/Y', strtotime($tanggal));
}
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard Petugas | Peminjaman Alat</title>

    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Playfair+Display:wght@600;700&display=swap" rel="stylesheet">

    <script src="https://unpkg.com/lucide@latest"></script>

    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            background: #f5f0e9;
            color: #493326;
            font-family: 'DM Sans', sans-serif;
        }

        .main-content {
            margin-left: 260px;
            padding: 35px;
            min-height: 100vh;
        }

        .topbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 20px;
            margin-bottom: 30px;
        }

        .topbar h1 {
            font-family: 'Playfair Display', serif;
            font-size: 29px;
            color: #493326;
        }

        .topbar p {
            color: #907c6d;
            font-size: 13px;
            margin-top: 6px;
        }

        .date-box {
            background: #fffdf9;
            border: 1px solid #e9ded1;
            padding: 12px 17px;
            border-radius: 10px;
            color: #76513c;
            font-size: 12px;
            font-weight: 600;
        }

        .welcome-card {
            background: linear-gradient(115deg, #493326, #76513c);
            color: white;
            border-radius: 17px;
            padding: 29px;
            margin-bottom: 27px;
            position: relative;
            overflow: hidden;
        }

        .welcome-card::after {
            content: '';
            position: absolute;
            width: 180px;
            height: 180px;
            border: 1px solid rgba(255,255,255,.12);
            border-radius: 50%;
            right: -35px;
            top: -65px;
        }

        .welcome-card h2 {
            font-family: 'Playfair Display', serif;
            font-size: 25px;
            margin-bottom: 9px;
        }

        .welcome-card p {
            color: #e8d9cb;
            font-size: 13px;
            line-height: 1.7;
            max-width: 550px;
        }

        .welcome-label {
            display: inline-block;
            background: rgba(255,255,255,.13);
            padding: 6px 11px;
            border-radius: 20px;
            font-size: 10px;
            letter-spacing: 1px;
            margin-bottom: 14px;
        }

        .section-heading {
            font-size: 16px;
            font-weight: 700;
            margin-bottom: 17px;
        }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 17px;
            margin-bottom: 30px;
        }

        .stat-card {
            background: #fffdf9;
            border: 1px solid #eee3d8;
            border-radius: 13px;
            padding: 21px;
            box-shadow: 0 4px 15px rgba(70,45,30,.03);
        }

        .stat-top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 17px;
        }

        .stat-icon {
            width: 42px;
            height: 42px;
            border-radius: 11px;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .icon-brown {
            background: #f0e3d7;
            color: #76513c;
        }

        .icon-orange {
            background: #fff0d9;
            color: #b47a2b;
        }

        .icon-green {
            background: #e4efe4;
            color: #53845b;
        }

        .icon-blue {
            background: #e4ebf3;
            color: #52789d;
        }

        .stat-number {
            font-size: 28px;
            font-weight: 800;
            color: #493326;
        }

        .stat-label {
            color: #927e6f;
            font-size: 12px;
            margin-top: 5px;
        }

        .content-card {
            background: #fffdf9;
            border: 1px solid #eee3d8;
            border-radius: 14px;
            padding: 23px;
            overflow: hidden;
        }

        .table-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 20px;
        }

        .table-header h3 {
            font-size: 15px;
        }

        .table-header span {
            color: #a18b7a;
            font-size: 11px;
        }

        .table-wrapper {
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 700px;
        }

        th {
            text-align: left;
            color: #a18b7a;
            font-size: 10px;
            letter-spacing: .7px;
            padding: 12px;
            background: #faf6f0;
            text-transform: uppercase;
        }

        td {
            padding: 15px 12px;
            border-bottom: 1px solid #f0e9e1;
            font-size: 12px;
            color: #654c3b;
        }

        tbody tr:last-child td {
            border-bottom: none;
        }

        .status {
            display: inline-block;
            padding: 6px 10px;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 700;
        }

        .status-menunggu {
            background: #fff1d9;
            color: #a66b1d;
        }

        .status-disetujui {
            background: #e3f0e4;
            color: #4e8157;
        }

        .status-ditolak {
            background: #f9e4e1;
            color: #ad5147;
        }

        .status-dikembalikan {
            background: #e5ebf4;
            color: #58789e;
        }

        .empty-data {
            text-align: center;
            padding: 35px;
            color: #a18b7a;
        }

        .empty-data i {
            display: block;
            margin: 0 auto 10px;
        }

        @media(max-width: 1100px) {
            .stats-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media(max-width: 768px) {
            .main-content {
                margin-left: 220px;
                padding: 22px 15px;
            }

            .topbar {
                align-items: flex-start;
                flex-direction: column;
            }

            .topbar h1 {
                font-size: 24px;
            }
        }

        @media(max-width: 550px) {
            .stats-grid {
                grid-template-columns: 1fr;
            }
        }
    </style>
</head>

<body>

<?php include "sidebar.php"; ?>

<main class="main-content">

    <div class="topbar">
        <div>
            <h1>Dashboard Petugas</h1>
            <p>Ringkasan aktivitas dan informasi peminjaman alat laboratorium.</p>
        </div>

        <div class="date-box">
            <i data-lucide="calendar-days" style="width:14px;vertical-align:middle;"></i>
            <?= date('d M Y') ?>
        </div>
    </div>

    <section class="welcome-card">
        <span class="welcome-label">PETUGAS PANEL</span>
        <h2>Selamat datang, <?= e($namaPetugas) ?>!</h2>
        <p>
            Pantau aktivitas peminjaman alat laboratorium melalui dashboard ini.
            Pastikan setiap pengajuan dan pengembalian alat tercatat dengan benar.
        </p>
    </section>

    <h3 class="section-heading">Ringkasan Sistem</h3>

    <section class="stats-grid">

        <div class="stat-card">
            <div class="stat-top">
                <div class="stat-icon icon-brown">
                    <i data-lucide="package"></i>
                </div>
            </div>
            <div class="stat-number"><?= $totalAlat ?></div>
            <div class="stat-label">Total Data Alat</div>
        </div>

        <div class="stat-card">
            <div class="stat-top">
                <div class="stat-icon icon-orange">
                    <i data-lucide="clock"></i>
                </div>
            </div>
            <div class="stat-number"><?= $peminjamanMenunggu ?></div>
            <div class="stat-label">Menunggu Persetujuan</div>
        </div>

        <div class="stat-card">
            <div class="stat-top">
                <div class="stat-icon icon-green">
                    <i data-lucide="check-circle"></i>
                </div>
            </div>
            <div class="stat-number"><?= $peminjamanDisetujui ?></div>
            <div class="stat-label">Peminjaman Disetujui</div>
        </div>

        <div class="stat-card">
            <div class="stat-top">
                <div class="stat-icon icon-blue">
                    <i data-lucide="clipboard-check"></i>
                </div>
            </div>
            <div class="stat-number"><?= $totalPengembalian ?></div>
            <div class="stat-label">Total Pengembalian</div>
        </div>

    </section>

    <section class="content-card">
        <div class="table-header">
            <h3>Peminjaman Terbaru</h3>
            <span>Total seluruh peminjaman: <?= $totalPeminjaman ?></span>
        </div>

        <div class="table-wrapper">
            <table>
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Peminjam</th>
                        <th>Nama Alat</th>
                        <th>Jumlah</th>
                        <th>Tanggal Pinjam</th>
                        <th>Rencana Kembali</th>
                        <th>Status</th>
                    </tr>
                </thead>

                <tbody>
                <?php if ($resultTerbaru && mysqli_num_rows($resultTerbaru) > 0): ?>

                    <?php while ($row = mysqli_fetch_assoc($resultTerbaru)): ?>
                        <tr>
                            <td>#<?= e($row['id_peminjaman']) ?></td>
                            <td><?= e($row['nama_lengkap']) ?></td>
                            <td>
                                <strong><?= e($row['nama_alat']) ?></strong><br>
                                <small><?= e($row['kode_alat']) ?></small>
                            </td>
                            <td><?= e($row['jumlah']) ?></td>
                            <td><?= formatTanggal($row['tgl_pinjam']) ?></td>
                            <td><?= formatTanggal($row['tgl_kembali_rencana']) ?></td>
                            <td>
                                <span class="status status-<?= e($row['status']) ?>">
                                    <?= e(labelStatus($row['status'])) ?>
                                </span>
                            </td>
                        </tr>
                    <?php endwhile; ?>

                <?php else: ?>
                    <tr>
                        <td colspan="7">
                            <div class="empty-data">
                                <i data-lucide="inbox"></i>
                                Belum ada data peminjaman.
                            </div>
                        </td>
                    </tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

</main>

<script>
    lucide.createIcons();
</script>

</body>
</html>
