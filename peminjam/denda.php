
<?php
session_start();

require_once __DIR__ . '/../config/koneksi.php';

// ==========================================
// PROTEKSI HALAMAN PEMINJAM
// ==========================================

if (
    !isset($_SESSION['id_user']) ||
    ($_SESSION['role'] ?? '') !== 'peminjam'
) {
    header("Location: ../auth/login.php");
    exit;
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$idUser = (int) $_SESSION['id_user'];

// ==========================================
// CEK STATUS AKUN
// ==========================================

$stmtUser = $conn->prepare("
    SELECT status
    FROM users
    WHERE id_user = ?
    LIMIT 1
");

$stmtUser->bind_param("i", $idUser);
$stmtUser->execute();

$user = $stmtUser->get_result()->fetch_assoc();

if (!$user || $user['status'] !== 'aktif') {
    session_destroy();
    header("Location: ../auth/login.php");
    exit;
}

// ==========================================
// FUNGSI
// ==========================================

function e($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function rupiah($angka)
{
    return 'Rp ' . number_format((float) $angka, 0, ',', '.');
}

function tanggalIndonesia($tanggal)
{
    if (!$tanggal) {
        return '-';
    }

    $bulan = [
        1 => 'Januari',
        2 => 'Februari',
        3 => 'Maret',
        4 => 'April',
        5 => 'Mei',
        6 => 'Juni',
        7 => 'Juli',
        8 => 'Agustus',
        9 => 'September',
        10 => 'Oktober',
        11 => 'November',
        12 => 'Desember'
    ];

    $timestamp = strtotime($tanggal);

    return date('d', $timestamp) . ' ' .
        $bulan[(int) date('n', $timestamp)] . ' ' .
        date('Y', $timestamp);
}

function tanggalWaktuIndonesia($tanggal)
{
    if (!$tanggal) {
        return '-';
    }

    return tanggalIndonesia($tanggal) . ' • ' . date('H:i', strtotime($tanggal));
}

function labelPembayaran($status)
{
    return $status === 'lunas' ? 'Lunas' : 'Belum Dibayar';
}

function classPembayaran($status)
{
    return $status === 'lunas' ? 'paid' : 'unpaid';
}

function labelKategori($kategori)
{
    $labels = [
        'terlambat' => 'Keterlambatan',
        'kerusakan' => 'Kerusakan Alat',
        'kehilangan' => 'Kehilangan Alat'
    ];

    return $labels[$kategori] ?? ucfirst($kategori);
}

function labelSatuan($satuan)
{
    $labels = [
        'per_hari' => 'Per Hari',
        'per_unit' => 'Per Unit',
        'tetap' => 'Tetap'
    ];

    return $labels[$satuan] ?? ucfirst($satuan);
}

// ==========================================
// FILTER
// ==========================================

$keyword = trim($_GET['cari'] ?? '');
$filterStatus = trim($_GET['status'] ?? '');

if (!in_array($filterStatus, ['', 'belum_bayar', 'lunas'], true)) {
    $filterStatus = '';
}

$cariLike = '%' . $keyword . '%';

// ==========================================
// STATISTIK DENDA
// ==========================================

$stmtStat = $conn->prepare("
    SELECT
        COUNT(d.id_denda) AS total_denda,
        COALESCE(SUM(d.subtotal), 0) AS total_nominal,
        COALESCE(
            SUM(
                CASE
                    WHEN d.status_pembayaran = 'belum_bayar'
                    THEN d.subtotal
                    ELSE 0
                END
            ),
            0
        ) AS total_belum_bayar,
        COALESCE(
            SUM(
                CASE
                    WHEN d.status_pembayaran = 'lunas'
                    THEN d.subtotal
                    ELSE 0
                END
            ),
            0
        ) AS total_lunas,
        SUM(d.status_pembayaran = 'belum_bayar') AS jumlah_belum_bayar,
        SUM(d.status_pembayaran = 'lunas') AS jumlah_lunas
    FROM denda d
    INNER JOIN pengembalian pg
        ON pg.id_pengembalian = d.id_pengembalian
    INNER JOIN peminjaman p
        ON p.id_peminjaman = pg.id_peminjaman
    WHERE p.id_user = ?
");

$stmtStat->bind_param("i", $idUser);
$stmtStat->execute();

$statistik = $stmtStat->get_result()->fetch_assoc();

$totalDenda = (int) ($statistik['total_denda'] ?? 0);
$totalNominal = (float) ($statistik['total_nominal'] ?? 0);
$totalBelumBayar = (float) ($statistik['total_belum_bayar'] ?? 0);
$totalLunas = (float) ($statistik['total_lunas'] ?? 0);
$jumlahBelumBayar = (int) ($statistik['jumlah_belum_bayar'] ?? 0);
$jumlahLunas = (int) ($statistik['jumlah_lunas'] ?? 0);

// ==========================================
// PAGINATION
// ==========================================

$perPage = 8;
$page = max(1, (int) ($_GET['page'] ?? 1));

// ==========================================
// QUERY JUMLAH DATA
// ==========================================

$sqlCount = "
    SELECT COUNT(*) AS total
    FROM denda d
    INNER JOIN jenis_denda jd
        ON jd.id_jenis_denda = d.id_jenis_denda
    INNER JOIN pengembalian pg
        ON pg.id_pengembalian = d.id_pengembalian
    INNER JOIN peminjaman p
        ON p.id_peminjaman = pg.id_peminjaman
    WHERE p.id_user = ?
    AND (? = '' OR d.status_pembayaran = ?)
    AND (
        ? = ''
        OR CAST(d.id_denda AS CHAR) LIKE ?
        OR jd.nama_denda LIKE ?
        OR COALESCE(d.keterangan, '') LIKE ?
        OR CAST(p.id_peminjaman AS CHAR) LIKE ?
    )
";

$stmtCount = $conn->prepare($sqlCount);

$stmtCount->bind_param(
    "isssssss",
    $idUser,
    $filterStatus,
    $filterStatus,
    $keyword,
    $cariLike,
    $cariLike,
    $cariLike,
    $cariLike
);

$stmtCount->execute();

$totalData = (int) $stmtCount->get_result()->fetch_assoc()['total'];

$totalHalaman = max(1, (int) ceil($totalData / $perPage));

if ($page > $totalHalaman) {
    $page = $totalHalaman;
}

$offset = ($page - 1) * $perPage;

// ==========================================
// AMBIL DATA DENDA
// ==========================================

$sqlDenda = "
    SELECT
        d.id_denda,
        d.id_pengembalian,
        d.id_jenis_denda,
        d.jumlah,
        d.nominal_satuan,
        d.subtotal,
        d.keterangan,
        d.status_pembayaran,
        d.created_at,

        jd.nama_denda,
        jd.kategori,
        jd.satuan,

        pg.tgl_kembali,

        p.id_peminjaman,
        p.tgl_pinjam,
        p.tgl_kembali_rencana,

        (
            SELECT GROUP_CONCAT(
                CONCAT(a.nama_alat, ' (', dp.jumlah, ' unit)')
                ORDER BY dp.id_detail ASC
                SEPARATOR ', '
            )
            FROM detail_peminjaman dp
            INNER JOIN alat a ON a.id_alat = dp.id_alat
            WHERE dp.id_peminjaman = p.id_peminjaman
        ) AS daftar_alat

    FROM denda d

    INNER JOIN jenis_denda jd
        ON jd.id_jenis_denda = d.id_jenis_denda

    INNER JOIN pengembalian pg
        ON pg.id_pengembalian = d.id_pengembalian

    INNER JOIN peminjaman p
        ON p.id_peminjaman = pg.id_peminjaman

    WHERE p.id_user = ?

    AND (? = '' OR d.status_pembayaran = ?)

    AND (
        ? = ''
        OR CAST(d.id_denda AS CHAR) LIKE ?
        OR jd.nama_denda LIKE ?
        OR COALESCE(d.keterangan, '') LIKE ?
        OR CAST(p.id_peminjaman AS CHAR) LIKE ?
    )

    ORDER BY d.created_at DESC, d.id_denda DESC

    LIMIT ? OFFSET ?
";

$stmtDenda = $conn->prepare($sqlDenda);

$stmtDenda->bind_param(
    "isssssssii",
    $idUser,
    $filterStatus,
    $filterStatus,
    $keyword,
    $cariLike,
    $cariLike,
    $cariLike,
    $cariLike,
    $perPage,
    $offset
);

$stmtDenda->execute();

$resultDenda = $stmtDenda->get_result();

$dendaList = [];

while ($row = $resultDenda->fetch_assoc()) {
    $dendaList[] = $row;
}

// ==========================================
// URL PAGINATION
// ==========================================

function urlHalaman($nomor)
{
    $params = $_GET;
    $params['page'] = $nomor;

    return '?' . http_build_query($params);
}

?>

<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Denda Saya | Peminjaman Alat</title>

    <!-- GOOGLE FONTS -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Playfair+Display:wght@600;700;800&display=swap" rel="stylesheet">

    <!-- LUCIDE ICON -->
    <script src="https://unpkg.com/lucide@latest"></script>

    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'DM Sans', sans-serif;
            background: #f5f0e9;
            color: #35251e;
        }

        .main-content {
            margin-left: 260px;
            padding: 35px;
            min-height: 100vh;
        }

        /* HEADER */

        .page-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 20px;
            margin-bottom: 28px;
        }

        .page-header h1 {
            font-family: 'Playfair Display', serif;
            font-size: 30px;
            margin-bottom: 7px;
        }

        .page-header p {
            color: #8b7b70;
            font-size: 13px;
        }

        .header-icon {
            width: 54px;
            height: 54px;
            border-radius: 16px;
            background: #e9ded1;
            display: flex;
            align-items: center;
            justify-content: center;
            color: #76513c;
        }

        .header-icon i {
            width: 27px;
            height: 27px;
        }

        /* STATISTIK */

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 16px;
            margin-bottom: 25px;
        }

        .stat-card {
            background: #fffdf9;
            border: 1px solid #eee5dc;
            border-radius: 16px;
            padding: 20px;
            box-shadow: 0 5px 18px rgba(53, 37, 30, .035);
        }

        .stat-top {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 15px;
        }

        .stat-icon {
            width: 39px;
            height: 39px;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 12px;
            background: #f1e8df;
            color: #76513c;
        }

        .stat-icon i {
            width: 19px;
            height: 19px;
            stroke-width: 1.8;
        }

        .stat-card h2 {
            font-size: 24px;
            font-weight: 800;
            overflow-wrap: anywhere;
        }

        .stat-card p {
            color: #938277;
            font-size: 12px;
            margin-top: 6px;
        }

        /* KARTU INFORMASI */

        .info-card {
            display: flex;
            align-items: flex-start;
            gap: 13px;
            background: #fff8e9;
            border: 1px solid #f0dfbd;
            border-radius: 14px;
            padding: 17px 19px;
            margin-bottom: 24px;
            color: #765a2c;
        }

        .info-card i {
            width: 20px;
            height: 20px;
            flex-shrink: 0;
            margin-top: 2px;
        }

        .info-card strong {
            display: block;
            font-size: 12px;
            margin-bottom: 5px;
        }

        .info-card p {
            font-size: 11px;
            line-height: 1.7;
        }

        /* SECTION */

        .section-card {
            background: #fffdf9;
            border: 1px solid #eee5dc;
            border-radius: 18px;
            padding: 25px;
            box-shadow: 0 5px 18px rgba(53, 37, 30, .035);
        }

        .section-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 20px;
            gap: 15px;
        }

        .section-heading h2 {
            font-family: 'Playfair Display', serif;
            font-size: 21px;
        }

        .section-heading p {
            font-size: 12px;
            color: #95857a;
            margin-top: 5px;
        }

        /* FILTER */

        .filter-form {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
            margin-bottom: 20px;
        }

        .filter-form input,
        .filter-form select {
            height: 43px;
            padding: 0 13px;
            border: 1px solid #e8ddd2;
            border-radius: 10px;
            background: #fff;
            color: #49372d;
            font-family: inherit;
            font-size: 12px;
            outline: none;
        }

        .filter-form input {
            flex: 1;
            min-width: 190px;
        }

        .filter-form input:focus,
        .filter-form select:focus {
            border-color: #8a6046;
        }

        .btn {
            border: none;
            border-radius: 10px;
            padding: 0 17px;
            height: 43px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 7px;
            text-decoration: none;
            font-family: inherit;
            font-size: 12px;
            font-weight: 700;
            cursor: pointer;
        }

        .btn i {
            width: 15px;
            height: 15px;
        }

        .btn-primary {
            background: #76513c;
            color: white;
        }

        .btn-primary:hover {
            background: #60402e;
        }

        .btn-light {
            background: #f0e8df;
            color: #684a38;
        }

        /* TABEL */

        .table-wrapper {
            width: 100%;
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 950px;
        }

        th {
            text-align: left;
            padding: 13px 12px;
            background: #f7f2ec;
            color: #8c796c;
            font-size: 10px;
            text-transform: uppercase;
            letter-spacing: .7px;
            font-weight: 800;
            white-space: nowrap;
        }

        td {
            padding: 17px 12px;
            border-bottom: 1px solid #f0e9e2;
            font-size: 12px;
            vertical-align: top;
        }

        tbody tr:hover {
            background: #fdfaf6;
        }

        .fine-code {
            font-weight: 800;
            color: #76513c;
            margin-bottom: 5px;
        }

        .fine-date {
            color: #a09084;
            font-size: 10px;
            white-space: nowrap;
        }

        .fine-name {
            color: #49372d;
            font-weight: 800;
            margin-bottom: 6px;
        }

        .fine-category {
            display: inline-flex;
            padding: 5px 8px;
            background: #f1e8df;
            color: #76513c;
            border-radius: 7px;
            font-size: 10px;
            font-weight: 700;
        }

        .fine-description {
            color: #95857a;
            font-size: 10px;
            margin-top: 7px;
            line-height: 1.6;
            max-width: 220px;
        }

        .transaction-info {
            line-height: 1.7;
        }

        .transaction-code {
            font-weight: 800;
            color: #76513c;
        }

        .transaction-items {
            color: #95857a;
            font-size: 10px;
            margin-top: 5px;
            max-width: 190px;
            line-height: 1.6;
        }

        .nominal-info {
            line-height: 1.8;
            white-space: nowrap;
        }

        .nominal-info .main-nominal {
            font-weight: 800;
            color: #49372d;
        }

        .nominal-info small {
            display: block;
            color: #a09084;
            font-size: 10px;
        }

        .subtotal {
            font-weight: 800;
            color: #76513c;
            white-space: nowrap;
        }

        .payment-status {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 7px 10px;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 800;
            white-space: nowrap;
        }

        .payment-status i {
            width: 13px;
            height: 13px;
        }

        .paid {
            background: #e5f2e8;
            color: #37764a;
        }

        .unpaid {
            background: #fff1d9;
            color: #a36a16;
        }

        /* EMPTY STATE */

        .empty-state {
            text-align: center;
            padding: 65px 20px;
        }

        .empty-icon {
            width: 70px;
            height: 70px;
            border-radius: 22px;
            background: #f1e8df;
            color: #76513c;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 17px;
        }

        .empty-icon i {
            width: 32px;
            height: 32px;
        }

        .empty-state h3 {
            font-family: 'Playfair Display', serif;
            font-size: 20px;
            margin-bottom: 8px;
        }

        .empty-state p {
            color: #9a897d;
            font-size: 12px;
            margin-bottom: 20px;
        }

        /* PAGINATION */

        .pagination {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            margin-top: 22px;
            flex-wrap: wrap;
        }

        .pagination-info {
            color: #95857a;
            font-size: 11px;
        }

        .pagination-links {
            display: flex;
            gap: 6px;
            align-items: center;
        }

        .page-link {
            min-width: 34px;
            height: 34px;
            padding: 0 9px;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 8px;
            text-decoration: none;
            background: #f2ebe4;
            color: #76513c;
            font-size: 11px;
            font-weight: 700;
        }

        .page-link i {
            width: 15px;
            height: 15px;
        }

        .page-link.active {
            background: #76513c;
            color: white;
        }

        .page-link.disabled {
            opacity: .4;
            pointer-events: none;
        }

        /* RESPONSIVE */

        @media (max-width: 1100px) {
            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
            }
        }

        @media (max-width: 768px) {
            .main-content {
                margin-left: 220px;
                padding: 22px 17px;
            }

            .page-header h1 {
                font-size: 25px;
            }
        }

        @media (max-width: 520px) {
            .main-content {
                margin-left: 0;
                padding: 20px 14px;
            }

            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
                gap: 10px;
            }

            .stat-card {
                padding: 15px;
            }

            .stat-card h2 {
                font-size: 19px;
            }

            .section-card {
                padding: 17px 13px;
            }

            .section-heading {
                align-items: flex-start;
                flex-direction: column;
            }

            .filter-form {
                flex-direction: column;
            }

            .filter-form input,
            .filter-form select,
            .filter-form button,
            .filter-form a {
                width: 100%;
            }
        }
    </style>
</head>

<body>

<?php require_once __DIR__ . '/sidebar.php'; ?>

<main class="main-content">

    <!-- HEADER -->
    <div class="page-header">
        <div>
            <h1>Denda Saya</h1>
            <p>
                Lihat rincian denda yang tercatat dari transaksi peminjaman kamu.
            </p>
        </div>

        <div class="header-icon">
            <i data-lucide="wallet"></i>
        </div>
    </div>

    <!-- STATISTIK -->
    <div class="stats-grid">

        <div class="stat-card">
            <div class="stat-top">
                <div class="stat-icon">
                    <i data-lucide="receipt-text"></i>
                </div>
            </div>

            <h2><?= number_format($totalDenda) ?></h2>
            <p>Total Catatan Denda</p>
        </div>

        <div class="stat-card">
            <div class="stat-top">
                <div class="stat-icon">
                    <i data-lucide="wallet"></i>
                </div>
            </div>

            <h2><?= rupiah($totalNominal) ?></h2>
            <p>Total Seluruh Denda</p>
        </div>

        <div class="stat-card">
            <div class="stat-top">
                <div class="stat-icon">
                    <i data-lucide="alert-circle"></i>
                </div>
            </div>

            <h2><?= rupiah($totalBelumBayar) ?></h2>
            <p><?= number_format($jumlahBelumBayar) ?> Denda Belum Dibayar</p>
        </div>

        <div class="stat-card">
            <div class="stat-top">
                <div class="stat-icon">
                    <i data-lucide="check-circle-2"></i>
                </div>
            </div>

            <h2><?= rupiah($totalLunas) ?></h2>
            <p><?= number_format($jumlahLunas) ?> Denda Sudah Lunas</p>
        </div>

    </div>

    <!-- INFORMASI -->
    <div class="info-card">
        <i data-lucide="info"></i>

        <div>
            <strong>Informasi Pembayaran Denda</strong>

            <p>
                Halaman ini digunakan untuk melihat rincian denda peminjaman.
                Status pembayaran diperbarui oleh petugas atau admin setelah
                pembayaran dikonfirmasi. Jika terdapat ketidaksesuaian nominal,
                silakan hubungi petugas laboratorium.
            </p>
        </div>
    </div>

    <!-- DAFTAR DENDA -->
    <section class="section-card">

        <div class="section-heading">
            <div>
                <h2>Rincian Denda</h2>
                <p>Daftar seluruh denda yang tercatat pada transaksi kamu.</p>
            </div>
        </div>

        <!-- FILTER -->
        <form method="GET" class="filter-form">

            <input
                type="text"
                name="cari"
                placeholder="Cari nomor denda, transaksi, atau jenis denda..."
                value="<?= e($keyword) ?>"
            >

            <select name="status">
                <option value="">Semua Status</option>

                <option
                    value="belum_bayar"
                    <?= $filterStatus === 'belum_bayar' ? 'selected' : '' ?>
                >
                    Belum Dibayar
                </option>

                <option
                    value="lunas"
                    <?= $filterStatus === 'lunas' ? 'selected' : '' ?>
                >
                    Lunas
                </option>
            </select>

            <button type="submit" class="btn btn-primary">
                <i data-lucide="search"></i>
                Cari Denda
            </button>

            <a href="denda.php" class="btn btn-light">
                <i data-lucide="rotate-ccw"></i>
                Reset
            </a>

        </form>

        <?php if (empty($dendaList)): ?>

            <div class="empty-state">

                <div class="empty-icon">
                    <i data-lucide="wallet"></i>
                </div>

                <h3>Belum Ada Catatan Denda</h3>

                <p>
                    <?php if ($keyword !== '' || $filterStatus !== ''): ?>
                        Tidak ditemukan denda yang sesuai dengan pencarian atau filter.
                    <?php else: ?>
                        Saat ini belum ada denda yang tercatat pada akun kamu.
                    <?php endif; ?>
                </p>

                <?php if ($keyword !== '' || $filterStatus !== ''): ?>
                    <a href="denda.php" class="btn btn-light">
                        <i data-lucide="rotate-ccw"></i>
                        Reset Filter
                    </a>
                <?php else: ?>
                    <a href="riwayat.php" class="btn btn-primary">
                        <i data-lucide="history"></i>
                        Lihat Riwayat Peminjaman
                    </a>
                <?php endif; ?>

            </div>

        <?php else: ?>

            <div class="table-wrapper">

                <table>

                    <thead>
                        <tr>
                            <th>Nomor Denda</th>
                            <th>Jenis Denda</th>
                            <th>Transaksi</th>
                            <th>Perhitungan</th>
                            <th>Total Denda</th>
                            <th>Status Pembayaran</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php foreach ($dendaList as $item): ?>

                        <tr>

                            <!-- NOMOR DENDA -->
                            <td>
                                <div class="fine-code">
                                    #DND-<?= str_pad(
                                        (int) $item['id_denda'],
                                        5,
                                        '0',
                                        STR_PAD_LEFT
                                    ) ?>
                                </div>

                                <div class="fine-date">
                                    <?= tanggalWaktuIndonesia($item['created_at']) ?>
                                </div>
                            </td>

                            <!-- JENIS DENDA -->
                            <td>
                                <div class="fine-name">
                                    <?= e($item['nama_denda']) ?>
                                </div>

                                <span class="fine-category">
                                    <?= e(labelKategori($item['kategori'])) ?>
                                </span>

                                <?php if (!empty($item['keterangan'])): ?>
                                    <div class="fine-description">
                                        <?= e($item['keterangan']) ?>
                                    </div>
                                <?php endif; ?>
                            </td>

                            <!-- TRANSAKSI -->
                            <td>
                                <div class="transaction-info">

                                    <div class="transaction-code">
                                        #PJM-<?= str_pad(
                                            (int) $item['id_peminjaman'],
                                            5,
                                            '0',
                                            STR_PAD_LEFT
                                        ) ?>
                                    </div>

                                    <div class="transaction-items">
                                        <?= e($item['daftar_alat'] ?: 'Detail alat tidak tersedia') ?>
                                    </div>

                                    <div class="fine-date" style="margin-top:7px;">
                                        Kembali:
                                        <?= tanggalIndonesia($item['tgl_kembali']) ?>
                                    </div>

                                </div>
                            </td>

                            <!-- PERHITUNGAN -->
                            <td>
                                <div class="nominal-info">

                                    <span class="main-nominal">
                                        <?= number_format((int) $item['jumlah']) ?>
                                        <?= $item['satuan'] === 'per_hari' ? 'hari' : 'unit' ?>
                                    </span>

                                    <small>
                                        <?= rupiah($item['nominal_satuan']) ?>
                                        / <?= e(labelSatuan($item['satuan'])) ?>
                                    </small>

                                </div>
                            </td>

                            <!-- TOTAL -->
                            <td>
                                <div class="subtotal">
                                    <?= rupiah($item['subtotal']) ?>
                                </div>
                            </td>

                            <!-- STATUS -->
                            <td>
                                <span class="payment-status <?= e(classPembayaran($item['status_pembayaran'])) ?>">

                                    <?php if ($item['status_pembayaran'] === 'lunas'): ?>
                                        <i data-lucide="check-circle-2"></i>
                                    <?php else: ?>
                                        <i data-lucide="clock-3"></i>
                                    <?php endif; ?>

                                    <?= e(labelPembayaran($item['status_pembayaran'])) ?>

                                </span>
                            </td>

                        </tr>

                    <?php endforeach; ?>

                    </tbody>

                </table>

            </div>

            <!-- PAGINATION -->
            <div class="pagination">

                <div class="pagination-info">
                    Menampilkan
                    <?= count($dendaList) ?>
                    dari
                    <?= number_format($totalData) ?>
                    catatan denda
                </div>

                <div class="pagination-links">

                    <a
                        href="<?= e(urlHalaman(max(1, $page - 1))) ?>"
                        class="page-link <?= $page <= 1 ? 'disabled' : '' ?>"
                        aria-label="Halaman sebelumnya"
                    >
                        <i data-lucide="chevron-left"></i>
                    </a>

                    <?php
                    $awal = max(1, $page - 2);
                    $akhir = min($totalHalaman, $page + 2);
                    ?>

                    <?php if ($awal > 1): ?>

                        <a href="<?= e(urlHalaman(1)) ?>" class="page-link">
                            1
                        </a>

                        <?php if ($awal > 2): ?>
                            <span>...</span>
                        <?php endif; ?>

                    <?php endif; ?>

                    <?php for ($i = $awal; $i <= $akhir; $i++): ?>

                        <a
                            href="<?= e(urlHalaman($i)) ?>"
                            class="page-link <?= $page === $i ? 'active' : '' ?>"
                        >
                            <?= $i ?>
                        </a>

                    <?php endfor; ?>

                    <?php if ($akhir < $totalHalaman): ?>

                        <?php if ($akhir < $totalHalaman - 1): ?>
                            <span>...</span>
                        <?php endif; ?>

                        <a
                            href="<?= e(urlHalaman($totalHalaman)) ?>"
                            class="page-link"
                        >
                            <?= $totalHalaman ?>
                        </a>

                    <?php endif; ?>

                    <a
                        href="<?= e(urlHalaman(min($totalHalaman, $page + 1))) ?>"
                        class="page-link <?= $page >= $totalHalaman ? 'disabled' : '' ?>"
                        aria-label="Halaman berikutnya"
                    >
                        <i data-lucide="chevron-right"></i>
                    </a>

                </div>

            </div>

        <?php endif; ?>

    </section>

</main>

<!-- RENDER LUCIDE -->
<script>
    lucide.createIcons();
</script>

</body>
</html>
