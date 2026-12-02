
<?php
session_start();

require_once __DIR__ . '/../config/koneksi.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// ==========================================
// PROTEKSI ROLE PEMINJAM
// ==========================================
if (
    !isset($_SESSION['id_user']) ||
    ($_SESSION['role'] ?? '') !== 'peminjam'
) {
    header("Location: ../auth/login.php");
    exit;
}

$userId = (int) $_SESSION['id_user'];
$nama = $_SESSION['nama_lengkap'] ?? 'Peminjam';
$username = $_SESSION['username'] ?? '';

function e($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function tanggalIndonesia($tanggal): string
{
    if (empty($tanggal)) {
        return '-';
    }

    $bulan = [
        1 => 'Januari', 2 => 'Februari', 3 => 'Maret',
        4 => 'April', 5 => 'Mei', 6 => 'Juni',
        7 => 'Juli', 8 => 'Agustus', 9 => 'September',
        10 => 'Oktober', 11 => 'November', 12 => 'Desember'
    ];

    $timestamp = strtotime($tanggal);

    if (!$timestamp) {
        return '-';
    }

    return date('d', $timestamp) . ' ' .
        $bulan[(int)date('n', $timestamp)] . ' ' .
        date('Y', $timestamp);
}

// ==========================================
// CEK STATUS AKUN
// ==========================================
$stmtUser = $conn->prepare("
    SELECT nama_lengkap, username, status
    FROM users
    WHERE id_user = ?
    LIMIT 1
");

$stmtUser->bind_param("i", $userId);
$stmtUser->execute();

$dataUser = $stmtUser->get_result()->fetch_assoc();
$stmtUser->close();

if (!$dataUser || $dataUser['status'] !== 'aktif') {
    session_destroy();
    header("Location: ../auth/login.php");
    exit;
}

$nama = $dataUser['nama_lengkap'];
$username = $dataUser['username'];

// ==========================================
// STATISTIK ALAT
// ==========================================
$resultAlat = $conn->query("
    SELECT
        COUNT(*) AS total_jenis,
        COALESCE(SUM(stok), 0) AS total_stok
    FROM alat
");

$statAlat = $resultAlat->fetch_assoc();

$totalJenisAlat = (int)($statAlat['total_jenis'] ?? 0);
$totalStokAlat = (int)($statAlat['total_stok'] ?? 0);

// ==========================================
// STATISTIK PEMINJAM
// ==========================================
$stmtStat = $conn->prepare("
    SELECT
        COUNT(*) AS total_pengajuan,

        SUM(
            CASE WHEN status = 'menunggu'
            THEN 1 ELSE 0 END
        ) AS menunggu,

        SUM(
            CASE WHEN status = 'disetujui'
            THEN 1 ELSE 0 END
        ) AS disetujui,

        SUM(
            CASE WHEN status = 'ditolak'
            THEN 1 ELSE 0 END
        ) AS ditolak,

        SUM(
            CASE WHEN status = 'dikembalikan'
            THEN 1 ELSE 0 END
        ) AS dikembalikan,

        SUM(
            CASE
                WHEN status = 'disetujui'
                AND tgl_kembali_rencana < CURDATE()
                THEN 1 ELSE 0
            END
        ) AS terlambat

    FROM peminjaman
    WHERE id_user = ?
");

$stmtStat->bind_param("i", $userId);
$stmtStat->execute();

$statPeminjaman = $stmtStat->get_result()->fetch_assoc();
$stmtStat->close();

$totalPengajuan = (int)($statPeminjaman['total_pengajuan'] ?? 0);
$totalMenunggu = (int)($statPeminjaman['menunggu'] ?? 0);
$totalDisetujui = (int)($statPeminjaman['disetujui'] ?? 0);
$totalDitolak = (int)($statPeminjaman['ditolak'] ?? 0);
$totalDikembalikan = (int)($statPeminjaman['dikembalikan'] ?? 0);
$totalTerlambat = (int)($statPeminjaman['terlambat'] ?? 0);

// ==========================================
// HITUNG UNIT YANG BELUM DIKEMBALIKAN
// ==========================================
$stmtUnit = $conn->prepare("
    SELECT COALESCE(
        SUM(dp.jumlah - dp.jumlah_kembali),
        0
    ) AS total_unit
    FROM detail_peminjaman dp
    INNER JOIN peminjaman p
        ON p.id_peminjaman = dp.id_peminjaman
    WHERE p.id_user = ?
      AND p.status = 'disetujui'
");

$stmtUnit->bind_param("i", $userId);
$stmtUnit->execute();

$totalUnitDipinjam = (int)(
    $stmtUnit->get_result()->fetch_assoc()['total_unit'] ?? 0
);

$stmtUnit->close();

// ==========================================
// HITUNG SISA BATAS PEMINJAMAN
// Maksimal 3 unit pada status menunggu/disetujui
// ==========================================
$stmtBatas = $conn->prepare("
    SELECT COALESCE(
        SUM(dp.jumlah - dp.jumlah_kembali),
        0
    ) AS total_unit
    FROM detail_peminjaman dp
    INNER JOIN peminjaman p
        ON p.id_peminjaman = dp.id_peminjaman
    WHERE p.id_user = ?
      AND p.status IN ('menunggu', 'disetujui')
");

$stmtBatas->bind_param("i", $userId);
$stmtBatas->execute();

$totalUnitDalamProses = (int)(
    $stmtBatas->get_result()->fetch_assoc()['total_unit'] ?? 0
);

$stmtBatas->close();

$sisaBatas = max(0, 3 - $totalUnitDalamProses);

// ==========================================
// TOTAL DENDA PEMINJAM
// ==========================================
$stmtDenda = $conn->prepare("
    SELECT
        COALESCE(SUM(d.subtotal), 0) AS total_denda,
        COALESCE(
            SUM(
                CASE
                    WHEN d.status_pembayaran = 'belum_bayar'
                    THEN d.subtotal
                    ELSE 0
                END
            ),
            0
        ) AS belum_bayar
    FROM denda d
    INNER JOIN pengembalian pg
        ON pg.id_pengembalian = d.id_pengembalian
    INNER JOIN peminjaman p
        ON p.id_peminjaman = pg.id_peminjaman
    WHERE p.id_user = ?
");

$stmtDenda->bind_param("i", $userId);
$stmtDenda->execute();

$statDenda = $stmtDenda->get_result()->fetch_assoc();
$stmtDenda->close();

$totalDenda = (float)($statDenda['total_denda'] ?? 0);
$dendaBelumBayar = (float)($statDenda['belum_bayar'] ?? 0);

// ==========================================
// TRANSAKSI TERBARU
// ==========================================
$stmtTerbaru = $conn->prepare("
    SELECT
        p.id_peminjaman,
        p.tgl_pengajuan,
        p.tgl_pinjam,
        p.tgl_kembali_rencana,
        p.status,
        COUNT(dp.id_detail) AS jumlah_jenis,
        COALESCE(SUM(dp.jumlah), 0) AS total_unit
    FROM peminjaman p
    LEFT JOIN detail_peminjaman dp
        ON dp.id_peminjaman = p.id_peminjaman
    WHERE p.id_user = ?
    GROUP BY
        p.id_peminjaman,
        p.tgl_pengajuan,
        p.tgl_pinjam,
        p.tgl_kembali_rencana,
        p.status
    ORDER BY p.id_peminjaman DESC
    LIMIT 5
");

$stmtTerbaru->bind_param("i", $userId);
$stmtTerbaru->execute();

$resultTerbaru = $stmtTerbaru->get_result();
$transaksiTerbaru = [];

while ($row = $resultTerbaru->fetch_assoc()) {
    $transaksiTerbaru[] = $row;
}

$stmtTerbaru->close();

// ==========================================
// STATUS LABEL
// ==========================================
function labelStatus($status): string
{
    $labels = [
        'menunggu' => 'Menunggu',
        'disetujui' => 'Disetujui',
        'ditolak' => 'Ditolak',
        'dikembalikan' => 'Dikembalikan'
    ];

    return $labels[$status] ?? ucfirst($status);
}
?>

<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Dashboard Peminjam | Peminjaman Alat</title>

    <script src="https://unpkg.com/lucide@latest"></script>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Playfair+Display:wght@600;700&display=swap" rel="stylesheet">

    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            background: #f5f0e9;
            color: #493326;
            font-family: 'DM Sans', sans-serif;
        }

        .main-content {
            margin-left: 260px;
            padding: 35px;
            min-height: 100vh;
        }

        .page-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            flex-wrap: wrap;
            margin-bottom: 25px;
        }

        .page-header h1 {
            font-family: 'Playfair Display', serif;
            font-size: 28px;
            margin: 0 0 7px;
        }

        .page-header p {
            color: #927b69;
            font-size: 12px;
            margin: 0;
        }

        .today-label {
            color: #76513c;
            background: #eadfd3;
            padding: 10px 14px;
            border-radius: 9px;
            font-size: 11px;
            font-weight: 700;
        }

        .welcome-card {
            background: linear-gradient(115deg, #493326, #76513c);
            color: white;
            padding: 27px 30px;
            border-radius: 16px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 20px;
            margin-bottom: 23px;
            overflow: hidden;
            position: relative;
        }

        .welcome-card::after {
            content: '';
            width: 190px;
            height: 190px;
            border: 1px solid rgba(255,255,255,.12);
            border-radius: 50%;
            position: absolute;
            right: 45px;
            top: -85px;
        }

        .welcome-text {
            position: relative;
            z-index: 1;
        }

        .welcome-text span {
            color: #dfc4aa;
            font-size: 10px;
            letter-spacing: 1.5px;
            font-weight: 700;
        }

        .welcome-text h2 {
            font-family: 'Playfair Display', serif;
            font-size: 25px;
            margin: 8px 0;
        }

        .welcome-text p {
            color: #e5d6c8;
            font-size: 11px;
            margin: 0;
            line-height: 1.7;
        }

        .welcome-action {
            position: relative;
            z-index: 1;
            flex-shrink: 0;
        }

        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 11px 16px;
            border-radius: 8px;
            text-decoration: none;
            font-family: inherit;
            font-size: 11px;
            font-weight: 800;
            transition: .2s;
        }

        .btn i {
            width: 15px;
            height: 15px;
        }

        .btn-gold {
            background: #d8b58f;
            color: #35251e;
        }

        .btn-gold:hover {
            background: #c49a70;
        }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 15px;
            margin-bottom: 23px;
        }

        .stat-card {
            background: #fffdf9;
            border: 1px solid #eee3d8;
            border-radius: 13px;
            padding: 19px;
            box-shadow: 0 4px 15px rgba(70,45,30,.03);
        }

        .stat-top {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 8px;
            margin-bottom: 14px;
        }

        .stat-top span {
            color: #927b69;
            font-size: 10px;
            font-weight: 600;
        }

        .stat-icon {
            width: 35px;
            height: 35px;
            border-radius: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .stat-icon i {
            width: 17px;
            height: 17px;
        }

        .brown { background: #f1e5d9; color: #76513c; }
        .green { background: #e3f1e5; color: #438052; }
        .orange { background: #fff0d9; color: #a66d25; }
        .blue { background: #e6eaf5; color: #526a9d; }

        .stat-card strong {
            display: block;
            font-size: 25px;
            font-weight: 800;
            color: #493326;
        }

        .stat-card small {
            display: block;
            color: #a28c7b;
            font-size: 10px;
            margin-top: 5px;
        }

        .dashboard-grid {
            display: grid;
            grid-template-columns: minmax(0, 1.6fr) minmax(250px, .9fr);
            gap: 18px;
            align-items: start;
        }

        .content-card {
            background: #fffdf9;
            border: 1px solid #eee3d8;
            border-radius: 14px;
            padding: 22px;
            box-shadow: 0 4px 15px rgba(70,45,30,.03);
            min-width: 0;
        }

        .card-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
            margin-bottom: 19px;
        }

        .card-heading h3 {
            font-family: 'Playfair Display', serif;
            font-size: 18px;
            margin: 0 0 5px;
        }

        .card-heading p {
            font-size: 10px;
            color: #927b69;
            margin: 0;
        }

        .text-link {
            color: #76513c;
            font-size: 10px;
            font-weight: 800;
            text-decoration: none;
            white-space: nowrap;
        }

        .table-wrapper {
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 510px;
        }

        th {
            text-align: left;
            padding: 12px 10px;
            background: #f5eee6;
            color: #76513c;
            font-size: 9px;
            text-transform: uppercase;
            letter-spacing: .4px;
        }

        td {
            padding: 13px 10px;
            border-bottom: 1px solid #f0e8df;
            font-size: 10px;
            vertical-align: middle;
        }

        .transaction-id {
            font-weight: 800;
            color: #62442f;
        }

        .muted {
            color: #927b69;
        }

        .status {
            display: inline-block;
            padding: 6px 9px;
            border-radius: 20px;
            font-size: 9px;
            font-weight: 800;
            white-space: nowrap;
        }

        .status-menunggu {
            background: #fff0d4;
            color: #94621e;
        }

        .status-disetujui {
            background: #e1f2e5;
            color: #347448;
        }

        .status-ditolak {
            background: #fce4e1;
            color: #a33d35;
        }

        .status-dikembalikan {
            background: #e5eaf8;
            color: #435c9b;
        }

        .empty-state {
            text-align: center;
            padding: 30px 15px;
            color: #927b69;
        }

        .empty-state i {
            width: 32px;
            height: 32px;
            margin-bottom: 10px;
            color: #b69b83;
        }

        .empty-state strong {
            display: block;
            font-size: 12px;
            color: #62442f;
            margin-bottom: 5px;
        }

        .empty-state p {
            font-size: 10px;
            margin: 0;
        }

        .side-info {
            display: flex;
            flex-direction: column;
            gap: 15px;
        }

        .limit-card {
            background: #fffdf9;
            border: 1px solid #eee3d8;
            border-radius: 14px;
            padding: 21px;
        }

        .limit-card h3 {
            font-family: 'Playfair Display', serif;
            font-size: 17px;
            margin: 0 0 7px;
        }

        .limit-card p {
            color: #927b69;
            font-size: 10px;
            line-height: 1.6;
            margin: 0 0 16px;
        }

        .limit-number {
            display: flex;
            align-items: baseline;
            gap: 5px;
            margin-bottom: 12px;
        }

        .limit-number strong {
            font-size: 29px;
            color: #76513c;
        }

        .limit-number span {
            color: #927b69;
            font-size: 11px;
        }

        .progress-track {
            height: 8px;
            background: #eee4da;
            border-radius: 20px;
            overflow: hidden;
        }

        .progress-bar {
            height: 100%;
            background: #a77c5b;
            border-radius: 20px;
        }

        .limit-caption {
            display: flex;
            justify-content: space-between;
            color: #927b69;
            font-size: 9px;
            margin-top: 8px;
        }

        .fine-card {
            background: #fffdf9;
            border: 1px solid #eee3d8;
            border-radius: 14px;
            padding: 21px;
        }

        .fine-card h3 {
            font-family: 'Playfair Display', serif;
            font-size: 17px;
            margin: 0 0 15px;
        }

        .fine-row {
            display: flex;
            justify-content: space-between;
            gap: 10px;
            padding: 10px 0;
            border-bottom: 1px solid #f0e8df;
            font-size: 10px;
        }

        .fine-row span {
            color: #927b69;
        }

        .fine-row strong {
            color: #62442f;
        }

        .fine-row:last-child {
            border-bottom: none;
        }

        .fine-warning {
            color: #a33d35 !important;
        }

        .quick-links {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 9px;
        }

        .quick-link {
            display: flex;
            align-items: center;
            gap: 8px;
            padding: 12px;
            border-radius: 9px;
            background: #f5eee6;
            color: #76513c;
            text-decoration: none;
            font-size: 10px;
            font-weight: 700;
        }

        .quick-link:hover {
            background: #eadfd3;
        }

        .quick-link i {
            width: 16px;
            height: 16px;
        }

        @media(max-width: 1150px) {
            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
            }

            .dashboard-grid {
                grid-template-columns: 1fr;
            }

            .side-info {
                display: grid;
                grid-template-columns: 1fr 1fr;
            }
        }

        @media(max-width: 768px) {
            .main-content {
                margin-left: 220px;
                padding: 22px 15px;
            }

            .welcome-card {
                align-items: flex-start;
                flex-direction: column;
            }
        }

        @media(max-width: 520px) {
            .main-content {
                margin-left: 0;
                padding: 18px 13px;
            }

            .stats-grid {
                grid-template-columns: 1fr 1fr;
                gap: 9px;
            }

            .stat-card {
                padding: 14px;
            }

            .stat-card strong {
                font-size: 21px;
            }

            .side-info {
                grid-template-columns: 1fr;
            }

            .content-card {
                padding: 15px;
            }

            .page-header h1 {
                font-size: 24px;
            }
        }
    </style>
</head>

<body>

<?php include __DIR__ . '/sidebar.php'; ?>

<main class="main-content">

    <div class="page-header">
        <div>
            <h1>Dashboard</h1>
            <p>Ringkasan aktivitas peminjaman alat laboratorium.</p>
        </div>

        <div class="today-label">
            <i data-lucide="calendar-days" style="width:13px;height:13px;vertical-align:middle;"></i>
            <?= tanggalIndonesia(date('Y-m-d')) ?>
        </div>
    </div>

    <section class="welcome-card">
        <div class="welcome-text">
            <span>SELAMAT DATANG DI SISTEM PEMINJAMAN ALAT</span>
            <h2>Halo, <?= e($nama) ?>!</h2>
            <p>
                Pantau pengajuan, cek ketersediaan alat, dan kelola transaksi
                peminjamanmu melalui halaman ini.
            </p>
        </div>

        <div class="welcome-action">
            <a href="peminjaman.php" class="btn btn-gold">
                <i data-lucide="plus-circle"></i>
                Ajukan Peminjaman
            </a>
        </div>
    </section>

    <section class="stats-grid">

        <div class="stat-card">
            <div class="stat-top">
                <span>Total Pengajuan</span>
                <div class="stat-icon brown">
                    <i data-lucide="clipboard-list"></i>
                </div>
            </div>
            <strong><?= number_format($totalPengajuan) ?></strong>
            <small>Seluruh transaksi peminjaman</small>
        </div>

        <div class="stat-card">
            <div class="stat-top">
                <span>Sedang Dipinjam</span>
                <div class="stat-icon green">
                    <i data-lucide="package-check"></i>
                </div>
            </div>
            <strong><?= number_format($totalUnitDipinjam) ?></strong>
            <small>Unit yang belum dikembalikan</small>
        </div>

        <div class="stat-card">
            <div class="stat-top">
                <span>Menunggu Persetujuan</span>
                <div class="stat-icon orange">
                    <i data-lucide="clock"></i>
                </div>
            </div>
            <strong><?= number_format($totalMenunggu) ?></strong>
            <small>Pengajuan menunggu petugas</small>
        </div>

        <div class="stat-card">
            <div class="stat-top">
                <span>Terlambat</span>
                <div class="stat-icon blue">
                    <i data-lucide="calendar-clock"></i>
                </div>
            </div>
            <strong><?= number_format($totalTerlambat) ?></strong>
            <small>Transaksi melewati tanggal kembali</small>
        </div>

    </section>

    <section class="dashboard-grid">

        <div class="content-card">

            <div class="card-heading">
                <div>
                    <h3>Peminjaman Terbaru</h3>
                    <p>Lima transaksi terakhir dari akunmu.</p>
                </div>

                <a href="peminjaman_saya.php" class="text-link">
                    Lihat Semua
                </a>
            </div>

            <div class="table-wrapper">
                <table>
                    <thead>
                        <tr>
                            <th>ID Transaksi</th>
                            <th>Tanggal Pinjam</th>
                            <th>Jumlah Unit</th>
                            <th>Status</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php if (!empty($transaksiTerbaru)): ?>

                        <?php foreach ($transaksiTerbaru as $transaksi): ?>

                            <tr>
                                <td>
                                    <span class="transaction-id">
                                        #<?= str_pad((string)$transaksi['id_peminjaman'], 5, '0', STR_PAD_LEFT) ?>
                                    </span>
                                </td>

                                <td>
                                    <?= tanggalIndonesia($transaksi['tgl_pinjam']) ?>
                                </td>

                                <td>
                                    <?= (int)$transaksi['total_unit'] ?> unit
                                </td>

                                <td>
                                    <span class="status status-<?= e($transaksi['status']) ?>">
                                        <?= e(labelStatus($transaksi['status'])) ?>
                                    </span>
                                </td>
                            </tr>

                        <?php endforeach; ?>

                    <?php else: ?>

                        <tr>
                            <td colspan="4">
                                <div class="empty-state">
                                    <i data-lucide="inbox"></i>
                                    <strong>Belum Ada Peminjaman</strong>
                                    <p>Kamu belum pernah mengajukan peminjaman alat.</p>
                                </div>
                            </td>
                        </tr>

                    <?php endif; ?>

                    </tbody>
                </table>
            </div>

        </div>

        <div class="side-info">

            <div class="limit-card">
                <h3>Batas Peminjaman</h3>

                <p>
                    Maksimal 3 unit alat dalam pengajuan menunggu atau peminjaman aktif.
                </p>

                <div class="limit-number">
                    <strong><?= $totalUnitDalamProses ?></strong>
                    <span>/ 3 unit digunakan</span>
                </div>

                <div class="progress-track">
                    <div
                        class="progress-bar"
                        style="width: <?= min(100, ($totalUnitDalamProses / 3) * 100) ?>%;"
                    ></div>
                </div>

                <div class="limit-caption">
                    <span>Terpakai</span>
                    <span>Sisa <?= $sisaBatas ?> unit</span>
                </div>
            </div>

            <div class="fine-card">
                <h3>Informasi Denda</h3>

                <div class="fine-row">
                    <span>Total Denda</span>
                    <strong>Rp <?= number_format($totalDenda, 0, ',', '.') ?></strong>
                </div>

                <div class="fine-row">
                    <span>Belum Dibayar</span>
                    <strong class="fine-warning">
                        Rp <?= number_format($dendaBelumBayar, 0, ',', '.') ?>
                    </strong>
                </div>

                <div style="margin-top:13px;">
                    <a href="denda.php" class="text-link">
                        Lihat Rincian Denda →
                    </a>
                </div>
            </div>

            <div class="quick-links">
                <a href="alat.php" class="quick-link">
                    <i data-lucide="package"></i>
                    Lihat Alat
                </a>

                <a href="riwayat.php" class="quick-link">
                    <i data-lucide="history"></i>
                    Riwayat
                </a>
            </div>

        </div>

    </section>

</main>

<script>
    if (typeof lucide !== 'undefined') {
        lucide.createIcons();
    }
</script>

</body>
</html>
