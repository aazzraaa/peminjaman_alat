
<?php
session_start();
require_once __DIR__ . '/../config/koneksi.php';

// ==========================================
// PROTEKSI HALAMAN PETUGAS
// ==========================================
if (
    !isset($_SESSION['id_user']) ||
    ($_SESSION['role'] ?? '') !== 'petugas'
) {
    header("Location: ../auth/login.php");
    exit;
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$idPetugas = (int) $_SESSION['id_user'];

function e($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function rupiah($nominal): string
{
    return 'Rp ' . number_format((float) $nominal, 0, ',', '.');
}

// ==========================================
// CSRF TOKEN
// ==========================================
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// ==========================================
// FLASH MESSAGE
// ==========================================
$success = $_SESSION['flash_success'] ?? '';
$error = $_SESSION['flash_error'] ?? '';

unset($_SESSION['flash_success'], $_SESSION['flash_error']);

// ==========================================
// PROSES PEMBAYARAN DENDA
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $token = $_POST['csrf_token'] ?? '';

        if (!hash_equals($_SESSION['csrf_token'], $token)) {
            throw new Exception('Permintaan tidak valid. Silakan muat ulang halaman.');
        }

        $idDenda = filter_input(INPUT_POST, 'id_denda', FILTER_VALIDATE_INT);

        if (!$idDenda || $idDenda <= 0) {
            throw new Exception('Data denda tidak valid.');
        }

        mysqli_begin_transaction($conn);

        // Kunci data denda agar tidak diproses bersamaan
        $stmt = $conn->prepare("
            SELECT id_denda, status_pembayaran, subtotal
            FROM denda
            WHERE id_denda = ?
            FOR UPDATE
        ");
        $stmt->bind_param("i", $idDenda);
        $stmt->execute();

        $dataDenda = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$dataDenda) {
            throw new Exception('Data denda tidak ditemukan.');
        }

        if ($dataDenda['status_pembayaran'] === 'lunas') {
            throw new Exception('Denda ini sudah berstatus lunas.');
        }

        // Ubah status pembayaran
        $stmt = $conn->prepare("
            UPDATE denda
            SET status_pembayaran = 'lunas'
            WHERE id_denda = ?
              AND status_pembayaran = 'belum_bayar'
        ");
        $stmt->bind_param("i", $idDenda);
        $stmt->execute();
        $stmt->close();

        // Catat aktivitas petugas
        $aktivitas = "Memperbarui pembayaran denda";
        $keterangan = "Petugas menandai denda ID #{$idDenda} sebesar "
                    . rupiah($dataDenda['subtotal'])
                    . " sebagai lunas.";

        $stmt = $conn->prepare("
            INSERT INTO log_aktivitas (id_user, aktivitas, keterangan)
            VALUES (?, ?, ?)
        ");
        $stmt->bind_param("iss", $idPetugas, $aktivitas, $keterangan);
        $stmt->execute();
        $stmt->close();

        mysqli_commit($conn);

        $_SESSION['flash_success'] = 'Status pembayaran denda berhasil diperbarui menjadi lunas.';
        header("Location: denda.php");
        exit;

    } catch (Throwable $e) {
        mysqli_rollback($conn);
        $_SESSION['flash_error'] = $e->getMessage();
        header("Location: denda.php");
        exit;
    }
}

// ==========================================
// FILTER DAN PENCARIAN
// ==========================================
$keyword = trim($_GET['q'] ?? '');
$statusFilter = $_GET['status'] ?? '';
$kategoriFilter = $_GET['kategori'] ?? '';

$statusValid = ['', 'belum_bayar', 'lunas'];
$kategoriValid = ['', 'terlambat', 'kerusakan', 'kehilangan'];

if (!in_array($statusFilter, $statusValid, true)) {
    $statusFilter = '';
}

if (!in_array($kategoriFilter, $kategoriValid, true)) {
    $kategoriFilter = '';
}

$where = [];
$params = [];

if ($keyword !== '') {
    $where[] = "(
        u.nama_lengkap LIKE ?
        OR a.nama_alat LIKE ?
        OR jd.nama_denda LIKE ?
        OR CAST(p.id_peminjaman AS CHAR) LIKE ?
    )";

    $search = "%{$keyword}%";

    $params[] = $search;
    $params[] = $search;
    $params[] = $search;
    $params[] = $search;
}

if ($statusFilter !== '') {
    $where[] = "d.status_pembayaran = ?";
    $params[] = $statusFilter;
}

if ($kategoriFilter !== '') {
    $where[] = "jd.kategori = ?";
    $params[] = $kategoriFilter;
}

$whereSQL = count($where) > 0
    ? 'WHERE ' . implode(' AND ', $where)
    : '';

// ==========================================
// STATISTIK DENDA
// ==========================================
$statQuery = $conn->query("
    SELECT
        COUNT(*) AS total_tagihan,
        COALESCE(SUM(subtotal), 0) AS total_nominal,
        COALESCE(SUM(
            CASE WHEN status_pembayaran = 'belum_bayar'
            THEN subtotal ELSE 0 END
        ), 0) AS total_belum_bayar,
        COALESCE(SUM(
            CASE WHEN status_pembayaran = 'lunas'
            THEN subtotal ELSE 0 END
        ), 0) AS total_lunas,
        COALESCE(SUM(
            CASE WHEN status_pembayaran = 'belum_bayar'
            THEN 1 ELSE 0 END
        ), 0) AS jumlah_belum_bayar
    FROM denda
");

$statistik = $statQuery->fetch_assoc();

// ==========================================
// PAGINATION
// ==========================================
$perPage = 10;
$page = max(1, (int) ($_GET['page'] ?? 1));

// Hitung jumlah data sesuai filter
$countSQL = "
    SELECT COUNT(DISTINCT d.id_denda) AS total
    FROM denda d
    JOIN jenis_denda jd ON d.id_jenis_denda = jd.id_jenis_denda
    JOIN pengembalian pg ON d.id_pengembalian = pg.id_pengembalian
    JOIN peminjaman p ON pg.id_peminjaman = p.id_peminjaman
    JOIN users u ON p.id_user = u.id_user
    LEFT JOIN detail_pengembalian dpg
        ON pg.id_pengembalian = dpg.id_pengembalian
    LEFT JOIN detail_peminjaman dp
        ON dpg.id_detail = dp.id_detail
    LEFT JOIN alat a ON dp.id_alat = a.id_alat
    $whereSQL
";

$countStmt = $conn->prepare($countSQL);
if ($params) {
    $countStmt->execute($params);
} else {
    $countStmt->execute();
}

$totalData = (int) $countStmt->get_result()->fetch_assoc()['total'];
$countStmt->close();

$totalPages = max(1, (int) ceil($totalData / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

// ==========================================
// AMBIL DATA DENDA
// ==========================================
$dataSQL = "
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
        pg.hari_terlambat,

        p.id_peminjaman,
        p.tgl_pinjam,
        p.tgl_kembali_rencana,

        u.nama_lengkap,
        u.username,

        (
            SELECT GROUP_CONCAT(
                DISTINCT a2.nama_alat
                ORDER BY a2.nama_alat
                SEPARATOR ', '
            )
            FROM detail_pengembalian dpg2
            JOIN detail_peminjaman dp2
                ON dpg2.id_detail = dp2.id_detail
            JOIN alat a2
                ON dp2.id_alat = a2.id_alat
            WHERE dpg2.id_pengembalian = pg.id_pengembalian
        ) AS daftar_alat

    FROM denda d
    JOIN jenis_denda jd
        ON d.id_jenis_denda = jd.id_jenis_denda
    JOIN pengembalian pg
        ON d.id_pengembalian = pg.id_pengembalian
    JOIN peminjaman p
        ON pg.id_peminjaman = p.id_peminjaman
    JOIN users u
        ON p.id_user = u.id_user

    LEFT JOIN detail_pengembalian dpg
        ON pg.id_pengembalian = dpg.id_pengembalian
    LEFT JOIN detail_peminjaman dp
        ON dpg.id_detail = dp.id_detail
    LEFT JOIN alat a
        ON dp.id_alat = a.id_alat

    $whereSQL

    GROUP BY d.id_denda
    ORDER BY
        CASE
            WHEN d.status_pembayaran = 'belum_bayar' THEN 0
            ELSE 1
        END,
        d.created_at DESC,
        d.id_denda DESC

    LIMIT $perPage OFFSET $offset
";

$dataStmt = $conn->prepare($dataSQL);

if ($params) {
    $dataStmt->execute($params);
} else {
    $dataStmt->execute();
}

$result = $dataStmt->get_result();

// ==========================================
// URL PAGINATION
// ==========================================
function pageUrl($pageNumber): string
{
    $query = $_GET;
    $query['page'] = $pageNumber;

    return '?' . http_build_query($query);
}

function formatTanggal($tanggal): string
{
    if (!$tanggal) {
        return '-';
    }

    return date('d/m/Y', strtotime($tanggal));
}

function labelKategori($kategori): string
{
    $labels = [
        'terlambat' => 'Keterlambatan',
        'kerusakan' => 'Kerusakan',
        'kehilangan' => 'Kehilangan'
    ];

    return $labels[$kategori] ?? ucfirst($kategori);
}
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Data Denda | Petugas</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Playfair+Display:wght@600;700;800&display=swap" rel="stylesheet">

    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">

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
            color: #35251e;
            margin-bottom: 7px;
        }

        .page-header p {
            color: #8c7b70;
            font-size: 13px;
        }

        .header-icon {
            width: 55px;
            height: 55px;
            border-radius: 17px;
            background: #76513c;
            color: white;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 22px;
            box-shadow: 0 8px 20px rgba(70, 43, 27, .15);
        }

        .alert {
            padding: 14px 18px;
            border-radius: 12px;
            margin-bottom: 20px;
            font-size: 13px;
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .alert-success {
            background: #e8f4e9;
            color: #28743a;
            border: 1px solid #cce7d0;
        }

        .alert-error {
            background: #fae9e6;
            color: #a53b2c;
            border: 1px solid #efc9c2;
        }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 17px;
            margin-bottom: 25px;
        }

        .stat-card {
            background: #fffdf9;
            border-radius: 16px;
            padding: 20px;
            border: 1px solid #eee4d9;
            box-shadow: 0 4px 14px rgba(53, 37, 30, .035);
        }

        .stat-top {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 16px;
        }

        .stat-label {
            color: #918075;
            font-size: 12px;
            font-weight: 600;
        }

        .stat-icon {
            width: 38px;
            height: 38px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 15px;
        }

        .icon-brown {
            color: #76513c;
            background: #f1e7dc;
        }

        .icon-orange {
            color: #b76a25;
            background: #fff0dc;
        }

        .icon-green {
            color: #398052;
            background: #e5f2e7;
        }

        .icon-red {
            color: #b64b3d;
            background: #f9e8e5;
        }

        .stat-value {
            font-size: 23px;
            font-weight: 800;
            color: #35251e;
            line-height: 1.3;
        }

        .stat-caption {
            margin-top: 5px;
            font-size: 11px;
            color: #a29387;
        }

        .content-card {
            background: #fffdf9;
            border: 1px solid #eee4d9;
            border-radius: 17px;
            padding: 23px;
            box-shadow: 0 4px 14px rgba(53, 37, 30, .035);
        }

        .card-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            margin-bottom: 20px;
        }

        .card-heading h2 {
            font-family: 'Playfair Display', serif;
            font-size: 20px;
        }

        .card-heading p {
            font-size: 12px;
            color: #96877c;
            margin-top: 5px;
        }

        .filter-form {
            display: grid;
            grid-template-columns: minmax(180px, 1fr) 180px 180px auto;
            gap: 10px;
            margin-bottom: 20px;
        }

        .form-control {
            width: 100%;
            height: 43px;
            border: 1px solid #e8ddd1;
            background: #fff;
            border-radius: 10px;
            padding: 0 13px;
            color: #49372c;
            font-family: inherit;
            font-size: 12px;
            outline: none;
        }

        .form-control:focus {
            border-color: #9b7255;
            box-shadow: 0 0 0 3px rgba(155, 114, 85, .1);
        }

        .btn {
            border: none;
            border-radius: 10px;
            padding: 0 17px;
            height: 43px;
            font-family: inherit;
            font-size: 12px;
            font-weight: 700;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            text-decoration: none;
            transition: .2s;
        }

        .btn-primary {
            background: #76513c;
            color: white;
        }

        .btn-primary:hover {
            background: #5e3e2d;
        }

        .btn-light {
            background: #f1e9e0;
            color: #76513c;
        }

        .btn-light:hover {
            background: #e8dbcd;
        }

        .table-wrapper {
            width: 100%;
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 1050px;
        }

        thead {
            background: #f7f1e9;
        }

        th {
            padding: 14px 13px;
            text-align: left;
            font-size: 10px;
            color: #8b786a;
            text-transform: uppercase;
            letter-spacing: .6px;
            font-weight: 800;
            white-space: nowrap;
        }

        td {
            padding: 15px 13px;
            border-bottom: 1px solid #f0e9e1;
            font-size: 12px;
            vertical-align: middle;
        }

        tbody tr:hover {
            background: #fdfaf6;
        }

        .borrower-name {
            font-weight: 700;
            color: #493329;
            margin-bottom: 4px;
        }

        .small-text {
            color: #a09287;
            font-size: 10px;
        }

        .alat-name {
            max-width: 190px;
            line-height: 1.6;
            color: #5d4b40;
        }

        .amount {
            font-weight: 800;
            color: #76513c;
            white-space: nowrap;
        }

        .category {
            display: inline-flex;
            padding: 6px 10px;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 700;
            white-space: nowrap;
        }

        .category-terlambat {
            color: #a86520;
            background: #fff0d9;
        }

        .category-kerusakan {
            color: #a44336;
            background: #f9e8e5;
        }

        .category-kehilangan {
            color: #754b86;
            background: #f0e8f5;
        }

        .status {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 6px 10px;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 800;
            white-space: nowrap;
        }

        .status-belum {
            color: #a86520;
            background: #fff0d9;
        }

        .status-lunas {
            color: #398052;
            background: #e5f2e7;
        }

        .btn-pay {
            height: 34px;
            padding: 0 12px;
            border: none;
            border-radius: 8px;
            background: #76513c;
            color: white;
            font-family: inherit;
            font-size: 10px;
            font-weight: 700;
            cursor: pointer;
            white-space: nowrap;
        }

        .btn-pay:hover {
            background: #5e3e2d;
        }

        .paid-label {
            color: #398052;
            font-size: 11px;
            font-weight: 700;
            white-space: nowrap;
        }

        .empty-state {
            text-align: center;
            padding: 55px 20px;
            color: #a09287;
        }

        .empty-state i {
            font-size: 35px;
            color: #c6b4a4;
            margin-bottom: 14px;
        }

        .empty-state h3 {
            color: #624b3d;
            font-size: 16px;
            margin-bottom: 7px;
        }

        .empty-state p {
            font-size: 12px;
        }

        .pagination {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            margin-top: 20px;
            flex-wrap: wrap;
        }

        .pagination-info {
            color: #97877b;
            font-size: 11px;
        }

        .pagination-links {
            display: flex;
            gap: 6px;
        }

        .page-link {
            width: 34px;
            height: 34px;
            border-radius: 8px;
            display: flex;
            align-items: center;
            justify-content: center;
            text-decoration: none;
            color: #76513c;
            background: #f4ece3;
            font-size: 11px;
            font-weight: 700;
        }

        .page-link.active {
            background: #76513c;
            color: white;
        }

        .page-link.disabled {
            opacity: .4;
            pointer-events: none;
        }

        .note-box {
            margin-top: 18px;
            padding: 13px 15px;
            border-radius: 11px;
            background: #f7f1e9;
            color: #806c5e;
            font-size: 11px;
            line-height: 1.7;
        }

        .note-box i {
            margin-right: 5px;
            color: #a47751;
        }

        @media (max-width: 1200px) {
            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
            }

            .filter-form {
                grid-template-columns: 1fr 1fr;
            }
        }

        @media (max-width: 768px) {
            .main-content {
                margin-left: 220px;
                padding: 22px 15px;
            }

            .page-header h1 {
                font-size: 24px;
            }

            .stats-grid {
                grid-template-columns: 1fr 1fr;
                gap: 10px;
            }

            .stat-card {
                padding: 15px;
            }

            .stat-value {
                font-size: 18px;
            }

            .filter-form {
                grid-template-columns: 1fr;
            }

            .content-card {
                padding: 16px;
            }
        }

        @media (max-width: 520px) {
            .main-content {
                margin-left: 0;
                padding: 20px 13px;
            }

            .stats-grid {
                grid-template-columns: 1fr 1fr;
            }

            .header-icon {
                width: 45px;
                height: 45px;
            }
        }
    </style>
</head>

<body>

<?php include __DIR__ . '/sidebar.php'; ?>

<main class="main-content">

    <div class="page-header">
        <div>
            <h1>Data Denda</h1>
            <p>Kelola dan pantau pembayaran denda peminjaman alat.</p>
        </div>

        <div class="header-icon">
            <i class="fa-solid fa-money-bill-wave"></i>
        </div>
    </div>

    <?php if ($success): ?>
        <div class="alert alert-success">
            <i class="fa-solid fa-circle-check"></i>
            <?= e($success) ?>
        </div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="alert alert-error">
            <i class="fa-solid fa-circle-exclamation"></i>
            <?= e($error) ?>
        </div>
    <?php endif; ?>

    <!-- STATISTIK -->
    <section class="stats-grid">

        <div class="stat-card">
            <div class="stat-top">
                <span class="stat-label">Total Tagihan Denda</span>
                <div class="stat-icon icon-brown">
                    <i class="fa-solid fa-file-invoice-dollar"></i>
                </div>
            </div>
            <div class="stat-value">
                <?= rupiah($statistik['total_nominal']) ?>
            </div>
            <div class="stat-caption">
                <?= number_format((int) $statistik['total_tagihan']) ?> tagihan tercatat
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-top">
                <span class="stat-label">Belum Dibayar</span>
                <div class="stat-icon icon-orange">
                    <i class="fa-solid fa-clock"></i>
                </div>
            </div>
            <div class="stat-value">
                <?= rupiah($statistik['total_belum_bayar']) ?>
            </div>
            <div class="stat-caption">
                <?= number_format((int) $statistik['jumlah_belum_bayar']) ?> tagihan menunggu pembayaran
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-top">
                <span class="stat-label">Sudah Lunas</span>
                <div class="stat-icon icon-green">
                    <i class="fa-solid fa-circle-check"></i>
                </div>
            </div>
            <div class="stat-value">
                <?= rupiah($statistik['total_lunas']) ?>
            </div>
            <div class="stat-caption">
                Total denda yang sudah dibayar
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-top">
                <span class="stat-label">Jumlah Tagihan</span>
                <div class="stat-icon icon-red">
                    <i class="fa-solid fa-receipt"></i>
                </div>
            </div>
            <div class="stat-value">
                <?= number_format((int) $statistik['total_tagihan']) ?>
            </div>
            <div class="stat-caption">
                Seluruh catatan denda
            </div>
        </div>

    </section>

    <!-- TABEL DENDA -->
    <section class="content-card">

        <div class="card-heading">
            <div>
                <h2>Daftar Tagihan Denda</h2>
                <p>Data denda yang berasal dari proses pengembalian alat.</p>
            </div>
        </div>

        <!-- FILTER -->
        <form method="GET" class="filter-form">

            <input
                type="text"
                name="q"
                class="form-control"
                placeholder="Cari nama peminjam, alat, jenis denda..."
                value="<?= e($keyword) ?>"
            >

            <select name="status" class="form-control">
                <option value="">Semua Status</option>
                <option value="belum_bayar" <?= $statusFilter === 'belum_bayar' ? 'selected' : '' ?>>
                    Belum Bayar
                </option>
                <option value="lunas" <?= $statusFilter === 'lunas' ? 'selected' : '' ?>>
                    Lunas
                </option>
            </select>

            <select name="kategori" class="form-control">
                <option value="">Semua Kategori</option>
                <option value="terlambat" <?= $kategoriFilter === 'terlambat' ? 'selected' : '' ?>>
                    Keterlambatan
                </option>
                <option value="kerusakan" <?= $kategoriFilter === 'kerusakan' ? 'selected' : '' ?>>
                    Kerusakan
                </option>
                <option value="kehilangan" <?= $kategoriFilter === 'kehilangan' ? 'selected' : '' ?>>
                    Kehilangan
                </option>
            </select>

            <button type="submit" class="btn btn-primary">
                <i class="fa-solid fa-filter"></i>
                Filter
            </button>

        </form>

        <div class="table-wrapper">
            <table>
                <thead>
                    <tr>
                        <th>No.</th>
                        <th>Peminjam</th>
                        <th>Alat</th>
                        <th>Jenis Denda</th>
                        <th>Jumlah</th>
                        <th>Nominal</th>
                        <th>Subtotal</th>
                        <th>Tanggal Kembali</th>
                        <th>Status</th>
                        <th>Aksi</th>
                    </tr>
                </thead>

                <tbody>

                <?php if ($result->num_rows > 0): ?>
                    <?php $no = $offset + 1; ?>

                    <?php while ($row = $result->fetch_assoc()): ?>

                        <?php
                            $kategoriClass = 'category-terlambat';

                            if ($row['kategori'] === 'kerusakan') {
                                $kategoriClass = 'category-kerusakan';
                            } elseif ($row['kategori'] === 'kehilangan') {
                                $kategoriClass = 'category-kehilangan';
                            }
                        ?>

                        <tr>
                            <td><?= $no++ ?></td>

                            <td>
                                <div class="borrower-name">
                                    <?= e($row['nama_lengkap']) ?>
                                </div>
                                <div class="small-text">
                                    @<?= e($row['username']) ?>
                                </div>
                                <div class="small-text">
                                    Peminjaman #<?= (int) $row['id_peminjaman'] ?>
                                </div>
                            </td>

                            <td>
                                <div class="alat-name">
                                    <?= e($row['daftar_alat'] ?: 'Data alat tidak tersedia') ?>
                                </div>
                            </td>

                            <td>
                                <span class="category <?= $kategoriClass ?>">
                                    <?= e(labelKategori($row['kategori'])) ?>
                                </span>
                                <div class="small-text" style="margin-top:5px;">
                                    <?= e($row['nama_denda']) ?>
                                </div>
                            </td>

                            <td>
                                <?= number_format((int) $row['jumlah']) ?>
                            </td>

                            <td>
                                <?= rupiah($row['nominal_satuan']) ?>
                            </td>

                            <td>
                                <div class="amount">
                                    <?= rupiah($row['subtotal']) ?>
                                </div>
                            </td>

                            <td>
                                <?= formatTanggal($row['tgl_kembali']) ?>
                                <?php if ((int) $row['hari_terlambat'] > 0): ?>
                                    <div class="small-text" style="color:#b76a25; margin-top:4px;">
                                        <?= (int) $row['hari_terlambat'] ?> hari terlambat
                                    </div>
                                <?php endif; ?>
                            </td>

                            <td>
                                <?php if ($row['status_pembayaran'] === 'lunas'): ?>
                                    <span class="status status-lunas">
                                        <i class="fa-solid fa-check-circle"></i>
                                        Lunas
                                    </span>
                                <?php else: ?>
                                    <span class="status status-belum">
                                        <i class="fa-solid fa-clock"></i>
                                        Belum Bayar
                                    </span>
                                <?php endif; ?>
                            </td>

                            <td>
                                <?php if ($row['status_pembayaran'] === 'belum_bayar'): ?>
                                    <form
                                        method="POST"
                                        onsubmit="return confirm('Tandai denda ini sebagai LUNAS? Pastikan pembayaran sudah diterima.');"
                                    >
                                        <input
                                            type="hidden"
                                            name="csrf_token"
                                            value="<?= e($_SESSION['csrf_token']) ?>"
                                        >

                                        <input
                                            type="hidden"
                                            name="id_denda"
                                            value="<?= (int) $row['id_denda'] ?>"
                                        >

                                        <button type="submit" class="btn-pay">
                                            <i class="fa-solid fa-check"></i>
                                            Tandai Lunas
                                        </button>
                                    </form>
                                <?php else: ?>
                                    <span class="paid-label">
                                        <i class="fa-solid fa-check-circle"></i>
                                        Selesai
                                    </span>
                                <?php endif; ?>
                            </td>
                        </tr>

                    <?php endwhile; ?>

                <?php else: ?>

                    <tr>
                        <td colspan="10">
                            <div class="empty-state">
                                <i class="fa-solid fa-file-circle-xmark"></i>
                                <h3>Data Denda Tidak Ditemukan</h3>
                                <p>
                                    Belum ada tagihan yang sesuai dengan pencarian atau filter.
                                </p>
                            </div>
                        </td>
                    </tr>

                <?php endif; ?>

                </tbody>
            </table>
        </div>

        <!-- PAGINATION -->
        <?php if ($totalData > 0): ?>
            <div class="pagination">

                <div class="pagination-info">
                    Menampilkan
                    <?= $offset + 1 ?>
                    -
                    <?= min($offset + $perPage, $totalData) ?>
                    dari
                    <?= $totalData ?>
                    data
                </div>

                <div class="pagination-links">

                    <a
                        href="<?= e(pageUrl(max(1, $page - 1))) ?>"
                        class="page-link <?= $page <= 1 ? 'disabled' : '' ?>"
                    >
                        <i class="fa-solid fa-chevron-left"></i>
                    </a>

                    <?php
                    $startPage = max(1, $page - 2);
                    $endPage = min($totalPages, $page + 2);
                    ?>

                    <?php for ($i = $startPage; $i <= $endPage; $i++): ?>
                        <a
                            href="<?= e(pageUrl($i)) ?>"
                            class="page-link <?= $i === $page ? 'active' : '' ?>"
                        >
                            <?= $i ?>
                        </a>
                    <?php endfor; ?>

                    <a
                        href="<?= e(pageUrl(min($totalPages, $page + 1))) ?>"
                        class="page-link <?= $page >= $totalPages ? 'disabled' : '' ?>"
                    >
                        <i class="fa-solid fa-chevron-right"></i>
                    </a>

                </div>
            </div>
        <?php endif; ?>

        <div class="note-box">
            <i class="fa-solid fa-circle-info"></i>
            <strong>Informasi:</strong>
            Denda dibuat berdasarkan aturan yang telah ditentukan Admin.
            Gunakan tombol <strong>Tandai Lunas</strong> hanya setelah pembayaran
            benar-benar diterima. Perubahan status pembayaran akan dicatat dalam log aktivitas.
        </div>

    </section>

</main>

</body>
</html>
