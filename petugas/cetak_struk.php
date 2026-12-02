
<?php
session_start();
require_once __DIR__ . '/../config/koneksi.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// ==========================================
// PROTEKSI PETUGAS
// ==========================================
if (
    !isset($_SESSION['id_user']) ||
    ($_SESSION['role'] ?? '') !== 'petugas'
) {
    header("Location: ../auth/login.php");
    exit;
}

// ==========================================
// FUNGSI BANTU
// ==========================================
function e($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function rupiah($nominal): string
{
    return 'Rp ' . number_format((float) $nominal, 0, ',', '.');
}

function tanggalIndonesia($tanggal): string
{
    if (!$tanggal) {
        return '-';
    }

    $bulan = [
        1 => 'Januari', 'Februari', 'Maret', 'April',
        'Mei', 'Juni', 'Juli', 'Agustus',
        'September', 'Oktober', 'November', 'Desember'
    ];

    $timestamp = strtotime($tanggal);

    return date('d', $timestamp) . ' '
        . $bulan[(int) date('n', $timestamp)] . ' '
        . date('Y', $timestamp);
}

function pageUrl($pageNumber): string
{
    $query = $_GET;
    $query['page'] = $pageNumber;

    return '?' . http_build_query($query);
}

// ==========================================
// MODE DETAIL STRUK
// ==========================================
$idPengembalian = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

$detailStruk = null;
$items = [];
$daftarDenda = [];

if ($idPengembalian && $idPengembalian > 0) {

    // ==========================================
    // INFORMASI TRANSAKSI
    // ==========================================
    $stmt = $conn->prepare("
        SELECT
            pg.id_pengembalian,
            pg.id_peminjaman,
            pg.tgl_kembali,
            pg.kondisi_kembali,
            pg.hari_terlambat,
            pg.denda AS total_denda,
            pg.catatan AS catatan_pengembalian,

            p.tgl_pinjam,
            p.tgl_kembali_rencana,

            u.nama_lengkap,
            u.username,
            u.no_telp,

            petugas.nama_lengkap AS nama_petugas

        FROM pengembalian pg

        JOIN peminjaman p
            ON pg.id_peminjaman = p.id_peminjaman

        JOIN users u
            ON p.id_user = u.id_user

        LEFT JOIN users petugas
            ON pg.id_petugas = petugas.id_user

        WHERE pg.id_pengembalian = ?
        LIMIT 1
    ");

    $stmt->bind_param("i", $idPengembalian);
    $stmt->execute();

    $detailStruk = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($detailStruk) {

        // ==========================================
        // DETAIL ALAT
        // ==========================================
        $stmt = $conn->prepare("
            SELECT
                a.kode_alat,
                a.nama_alat,
                dp.jumlah AS jumlah_pinjam,
                dpg.jumlah_kembali,
                dpg.kondisi,
                dpg.catatan

            FROM detail_pengembalian dpg

            JOIN detail_peminjaman dp
                ON dpg.id_detail = dp.id_detail

            JOIN alat a
                ON dp.id_alat = a.id_alat

            WHERE dpg.id_pengembalian = ?

            ORDER BY a.nama_alat ASC
        ");

        $stmt->bind_param("i", $idPengembalian);
        $stmt->execute();

        $resultItems = $stmt->get_result();

        while ($row = $resultItems->fetch_assoc()) {
            $items[] = $row;
        }

        $stmt->close();

        // ==========================================
        // RINCIAN DENDA
        // ==========================================
        $stmt = $conn->prepare("
            SELECT
                jd.nama_denda,
                jd.kategori,
                d.jumlah,
                d.nominal_satuan,
                d.subtotal,
                d.keterangan,
                d.status_pembayaran

            FROM denda d

            JOIN jenis_denda jd
                ON d.id_jenis_denda = jd.id_jenis_denda

            WHERE d.id_pengembalian = ?

            ORDER BY d.id_denda ASC
        ");

        $stmt->bind_param("i", $idPengembalian);
        $stmt->execute();

        $resultDenda = $stmt->get_result();

        while ($row = $resultDenda->fetch_assoc()) {
            $daftarDenda[] = $row;
        }

        $stmt->close();
    }
}

// ==========================================
// PENCARIAN RIWAYAT
// ==========================================
$keyword = trim($_GET['q'] ?? '');

$whereSQL = '';
$params = [];

if ($keyword !== '') {
    $whereSQL = "
        WHERE (
            u.nama_lengkap LIKE ?
            OR u.username LIKE ?
            OR CAST(pg.id_pengembalian AS CHAR) LIKE ?
            OR CAST(p.id_peminjaman AS CHAR) LIKE ?
        )
    ";

    $search = "%{$keyword}%";

    $params = [
        $search,
        $search,
        $search,
        $search
    ];
}

// ==========================================
// PAGINATION
// ==========================================
$perPage = 10;
$page = max(1, (int) ($_GET['page'] ?? 1));

$countSQL = "
    SELECT COUNT(*) AS total

    FROM pengembalian pg

    JOIN peminjaman p
        ON pg.id_peminjaman = p.id_peminjaman

    JOIN users u
        ON p.id_user = u.id_user

    $whereSQL
";

$countStmt = $conn->prepare($countSQL);
$countStmt->execute($params);

$totalData = (int) $countStmt
    ->get_result()
    ->fetch_assoc()['total'];

$countStmt->close();

$totalPages = max(1, (int) ceil($totalData / $perPage));

$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

// ==========================================
// RIWAYAT PENGEMBALIAN
// ==========================================
$riwayatSQL = "
    SELECT
        pg.id_pengembalian,
        pg.id_peminjaman,
        pg.tgl_kembali,
        pg.kondisi_kembali,
        pg.hari_terlambat,
        pg.denda,

        u.nama_lengkap,
        u.username,

        p.tgl_pinjam,
        p.tgl_kembali_rencana,

        (
            SELECT COALESCE(SUM(dpg.jumlah_kembali), 0)
            FROM detail_pengembalian dpg
            WHERE dpg.id_pengembalian = pg.id_pengembalian
        ) AS total_unit

    FROM pengembalian pg

    JOIN peminjaman p
        ON pg.id_peminjaman = p.id_peminjaman

    JOIN users u
        ON p.id_user = u.id_user

    $whereSQL

    ORDER BY pg.tgl_kembali DESC, pg.id_pengembalian DESC

    LIMIT $perPage OFFSET $offset
";

$riwayatStmt = $conn->prepare($riwayatSQL);
$riwayatStmt->execute($params);

$riwayat = $riwayatStmt->get_result();

// ==========================================
// STATISTIK
// ==========================================
$statistik = $conn->query("
    SELECT
        COUNT(*) AS total_struk,
        COALESCE(SUM(denda), 0) AS total_denda,
        COALESCE(SUM(hari_terlambat), 0) AS total_hari_terlambat

    FROM pengembalian
")->fetch_assoc();

?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Cetak Struk | Petugas</title>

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

        /* ==================================
           HALAMAN UTAMA
        ================================== */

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
            margin-bottom: 27px;
        }

        .page-header h1 {
            font-family: 'Playfair Display', serif;
            font-size: 30px;
            margin-bottom: 7px;
        }

        .page-header p {
            font-size: 13px;
            color: #8c7b70;
        }

        .header-icon {
            width: 55px;
            height: 55px;
            background: #76513c;
            color: white;
            display: flex;
            justify-content: center;
            align-items: center;
            border-radius: 17px;
            font-size: 22px;
        }

        /* ==================================
           STATISTIK
        ================================== */

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 17px;
            margin-bottom: 25px;
        }

        .stat-card {
            background: #fffdf9;
            border: 1px solid #eee4d9;
            border-radius: 16px;
            padding: 20px;
        }

        .stat-label {
            font-size: 12px;
            color: #918075;
            font-weight: 600;
        }

        .stat-value {
            margin-top: 13px;
            font-size: 24px;
            font-weight: 800;
        }

        .stat-caption {
            font-size: 11px;
            color: #a29387;
            margin-top: 5px;
        }

        /* ==================================
           KONTEN
        ================================== */

        .content-card {
            background: #fffdf9;
            border: 1px solid #eee4d9;
            border-radius: 17px;
            padding: 23px;
        }

        .card-heading {
            margin-bottom: 20px;
        }

        .card-heading h2 {
            font-family: 'Playfair Display', serif;
            font-size: 20px;
        }

        .card-heading p {
            margin-top: 5px;
            font-size: 12px;
            color: #96877c;
        }

        /* ==================================
           SEARCH
        ================================== */

        .search-form {
            display: flex;
            gap: 10px;
            margin-bottom: 20px;
        }

        .search-input {
            flex: 1;
            height: 43px;
            border: 1px solid #e8ddd1;
            background: white;
            border-radius: 10px;
            padding: 0 14px;
            font-family: inherit;
            font-size: 12px;
            outline: none;
        }

        .search-input:focus {
            border-color: #9b7255;
        }

        .btn {
            height: 42px;
            padding: 0 16px;
            border: none;
            border-radius: 9px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            font-family: inherit;
            font-size: 12px;
            font-weight: 700;
            text-decoration: none;
            cursor: pointer;
            white-space: nowrap;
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

        /* ==================================
           TABEL RIWAYAT
        ================================== */

        .table-wrapper {
            overflow-x: auto;
        }

        table {
            width: 100%;
            min-width: 850px;
            border-collapse: collapse;
        }

        thead {
            background: #f7f1e9;
        }

        th {
            text-align: left;
            padding: 14px;
            font-size: 10px;
            color: #8b786a;
            text-transform: uppercase;
            letter-spacing: .5px;
            white-space: nowrap;
        }

        td {
            padding: 15px 14px;
            border-bottom: 1px solid #f0e9e1;
            font-size: 12px;
        }

        tbody tr:hover {
            background: #fdfaf6;
        }

        .name {
            font-weight: 700;
            color: #493329;
            margin-bottom: 4px;
        }

        .small {
            font-size: 10px;
            color: #a09287;
        }

        .badge {
            display: inline-block;
            padding: 6px 10px;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 700;
        }

        .badge-green {
            background: #e5f2e7;
            color: #398052;
        }

        .badge-orange {
            background: #fff0d9;
            color: #a86520;
        }

        .btn-print {
            height: 34px;
            padding: 0 12px;
            border: none;
            border-radius: 8px;
            background: #76513c;
            color: white;
            font-size: 10px;
            font-weight: 700;
            cursor: pointer;
            font-family: inherit;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }

        .btn-print:hover {
            background: #5e3e2d;
        }

        .empty-state {
            text-align: center;
            padding: 50px 20px;
            color: #a09287;
        }

        .empty-state i {
            font-size: 35px;
            margin-bottom: 14px;
            color: #c6b4a4;
        }

        .empty-state h3 {
            font-size: 16px;
            color: #624b3d;
            margin-bottom: 7px;
        }

        .empty-state p {
            font-size: 12px;
        }

        /* ==================================
           PAGINATION
        ================================== */

        .pagination {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-top: 20px;
            gap: 15px;
            flex-wrap: wrap;
        }

        .pagination-info {
            font-size: 11px;
            color: #97877b;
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
            background: #f4ece3;
            color: #76513c;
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

        /* ==================================
           STRUK THERMAL 80 MM
        ================================== */

        .receipt-overlay {
            position: fixed;
            inset: 0;
            background: rgba(34, 23, 17, .65);
            z-index: 9999;
            display: flex;
            justify-content: center;
            align-items: flex-start;
            padding: 25px;
            overflow-y: auto;
        }

        .receipt {
            width: 80mm;
            max-width: 100%;
            background: white;
            padding: 5mm;
            border-radius: 8px;
            color: #35251e;
            margin: 0 auto;
            box-shadow: 0 5px 25px rgba(0, 0, 0, .12);
        }

        .receipt-header {
            text-align: center;
            padding-bottom: 12px;
            border-bottom: 1px dashed #9b8879;
        }

        .receipt-logo {
            font-size: 20px;
            margin-bottom: 5px;
            color: #76513c;
        }

        .receipt-header h2 {
            font-family: 'Playfair Display', serif;
            font-size: 17px;
            margin-bottom: 4px;
        }

        .receipt-header p {
            font-size: 8px;
            color: #85766b;
            line-height: 1.5;
        }

        .receipt-title {
            text-align: center;
            margin: 13px 0;
        }

        .receipt-title h3 {
            font-size: 13px;
            letter-spacing: .8px;
        }

        .receipt-title span {
            display: block;
            margin-top: 4px;
            font-size: 9px;
            color: #8e7e72;
        }

        /* INFORMASI PEMINJAM */

        .receipt-info {
            margin-bottom: 13px;
            padding-bottom: 11px;
            border-bottom: 1px dashed #c9b8a8;
        }

        .info-row {
            display: flex;
            justify-content: space-between;
            gap: 8px;
            margin-bottom: 6px;
            font-size: 9px;
            line-height: 1.4;
        }

        .info-row span:first-child {
            color: #8b786a;
            flex-shrink: 0;
        }

        .info-row strong {
            text-align: right;
            overflow-wrap: anywhere;
        }

        /* RINCIAN ALAT */

        .receipt-section-title {
            font-size: 10px;
            font-weight: 800;
            margin: 12px 0 7px;
            text-transform: uppercase;
            letter-spacing: .4px;
        }

        .receipt table {
            width: 100%;
            min-width: 0;
            border-collapse: collapse;
            table-layout: fixed;
            margin-bottom: 12px;
        }

        .receipt th {
            background: #f6f0e9;
            padding: 7px 4px;
            color: #76513c;
            font-size: 8px;
            text-transform: uppercase;
            text-align: left;
            letter-spacing: 0;
            white-space: normal;
        }

        .receipt td {
            padding: 7px 4px;
            font-size: 8px;
            border-bottom: 1px solid #eee4d9;
            overflow-wrap: anywhere;
            vertical-align: top;
        }

        .receipt .col-number {
            width: 9%;
        }

        .receipt .col-name {
            width: 43%;
        }

        .receipt .col-qty {
            width: 19%;
            text-align: center;
        }

        .receipt .col-condition {
            width: 29%;
        }

        .item-code {
            font-size: 7px;
            color: #9b8879;
            margin-top: 3px;
        }

        /* DENDA */

        .fine-table .fine-name {
            width: 48%;
        }

        .fine-table .fine-qty {
            width: 15%;
            text-align: center;
        }

        .fine-table .fine-total {
            width: 37%;
            text-align: right;
        }

        /* TOTAL */

        .receipt-total {
            border-top: 1px dashed #9b8879;
            padding-top: 11px;
            margin-top: 10px;
        }

        .total-row {
            display: flex;
            justify-content: space-between;
            gap: 10px;
            font-size: 9px;
            margin-bottom: 7px;
        }

        .total-row strong {
            text-align: right;
        }

        .total-row.grand {
            font-size: 12px;
            font-weight: 800;
            color: #76513c;
            padding-top: 9px;
            margin-top: 9px;
            border-top: 1px dashed #c9b8a8;
        }

        /* CATATAN */

        .receipt-note {
            margin-top: 12px;
            padding: 9px;
            background: #f8f3ed;
            border-radius: 5px;
            font-size: 8px;
            line-height: 1.6;
            overflow-wrap: anywhere;
        }

        .receipt-footer {
            text-align: center;
            margin-top: 15px;
            padding-top: 11px;
            border-top: 1px dashed #9b8879;
            font-size: 8px;
            color: #8e7e72;
            line-height: 1.6;
        }

        .receipt-actions {
            display: flex;
            justify-content: center;
            gap: 8px;
            margin-top: 18px;
        }

        /* ==================================
           RESPONSIVE
        ================================== */

        @media (max-width: 1200px) {
            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
            }
        }

        @media (max-width: 768px) {
            .main-content {
                margin-left: 220px;
                padding: 22px 15px;
            }
        }

        @media (max-width: 520px) {
            .main-content {
                margin-left: 0;
                padding: 20px 13px;
            }

            .stats-grid {
                grid-template-columns: 1fr;
            }

            .search-form {
                flex-direction: column;
            }

            .receipt-overlay {
                padding: 10px;
            }

            .receipt {
                width: 80mm;
                max-width: 100%;
                padding: 4mm;
            }
        }

        /* ==================================
           PENGATURAN CETAK THERMAL
        ================================== */

        @media print {

            @page {
                size: 80mm auto;
                margin: 0;
            }

            html,
            body {
                width: 80mm !important;
                min-width: 80mm !important;
                margin: 0 !important;
                padding: 0 !important;
                background: white !important;
            }

            body * {
                visibility: hidden !important;
            }

            .receipt-overlay,
            .receipt-overlay * {
                visibility: visible !important;
            }

            .receipt-overlay {
                position: absolute !important;
                top: 0 !important;
                left: 0 !important;
                width: 80mm !important;
                min-height: 0 !important;
                padding: 0 !important;
                margin: 0 !important;
                background: white !important;
                display: block !important;
                overflow: visible !important;
            }

            .receipt {
                width: 80mm !important;
                max-width: 80mm !important;
                padding: 4mm !important;
                margin: 0 !important;
                border: none !important;
                border-radius: 0 !important;
                box-shadow: none !important;
                font-size: 10px !important;
                color: #000 !important;
            }

            .receipt-header h2 {
                font-size: 16px !important;
            }

            .receipt-header p {
                font-size: 8px !important;
            }

            .receipt-title h3 {
                font-size: 12px !important;
            }

            .receipt-title span {
                font-size: 9px !important;
            }

            .receipt-info {
                margin-bottom: 10px !important;
            }

            .info-row {
                font-size: 9px !important;
            }

            .receipt table {
                width: 100% !important;
                min-width: 0 !important;
                table-layout: fixed !important;
            }

            .receipt th,
            .receipt td {
                padding: 6px 3px !important;
                font-size: 8px !important;
                overflow-wrap: break-word !important;
            }

            .item-code {
                font-size: 7px !important;
            }

            .receipt-section-title {
                font-size: 9px !important;
            }

            .total-row {
                font-size: 9px !important;
            }

            .total-row.grand {
                font-size: 12px !important;
            }

            .receipt-note {
                font-size: 8px !important;
            }

            .receipt-footer {
                font-size: 8px !important;
            }

            .receipt-actions {
                display: none !important;
            }
        }

    </style>
</head>

<body>

<?php include __DIR__ . '/sidebar.php'; ?>

<main class="main-content">

    <!-- HEADER -->
    <div class="page-header">
        <div>
            <h1>Cetak Struk</h1>
            <p>Cetak bukti transaksi pengembalian alat laboratorium.</p>
        </div>

        <div class="header-icon">
            <i class="fa-solid fa-receipt"></i>
        </div>
    </div>

    <!-- STATISTIK -->
    <section class="stats-grid">

        <div class="stat-card">
            <div class="stat-label">Total Struk Pengembalian</div>

            <div class="stat-value">
                <?= number_format((int) $statistik['total_struk']) ?>
            </div>

            <div class="stat-caption">
                Transaksi pengembalian tersimpan
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-label">Total Denda Tercatat</div>

            <div class="stat-value">
                <?= rupiah($statistik['total_denda']) ?>
            </div>

            <div class="stat-caption">
                Akumulasi denda pengembalian
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-label">Total Hari Terlambat</div>

            <div class="stat-value">
                <?= number_format((int) $statistik['total_hari_terlambat']) ?>
            </div>

            <div class="stat-caption">
                Akumulasi keterlambatan
            </div>
        </div>

    </section>

    <!-- RIWAYAT STRUK -->
    <section class="content-card">

        <div class="card-heading">
            <h2>Riwayat Struk Pengembalian</h2>

            <p>
                Pilih transaksi untuk melihat dan mencetak bukti pengembalian.
            </p>
        </div>

        <!-- SEARCH -->
        <form method="GET" class="search-form">

            <input
                type="text"
                name="q"
                class="search-input"
                placeholder="Cari nama peminjam atau nomor transaksi..."
                value="<?= e($keyword) ?>"
            >

            <button type="submit" class="btn btn-primary">
                <i class="fa-solid fa-magnifying-glass"></i>
                Cari
            </button>

            <a href="cetak_struk.php" class="btn btn-light">
                <i class="fa-solid fa-rotate-left"></i>
                Reset
            </a>

        </form>

        <!-- TABEL -->
        <div class="table-wrapper">

            <table>

                <thead>
                    <tr>
                        <th>No.</th>
                        <th>No. Struk</th>
                        <th>Peminjam</th>
                        <th>Tanggal Kembali</th>
                        <th>Jumlah Alat</th>
                        <th>Keterlambatan</th>
                        <th>Total Denda</th>
                        <th>Aksi</th>
                    </tr>
                </thead>

                <tbody>

                <?php if ($riwayat->num_rows > 0): ?>

                    <?php $no = $offset + 1; ?>

                    <?php while ($row = $riwayat->fetch_assoc()): ?>

                        <tr>

                            <td><?= $no++ ?></td>

                            <td>
                                <div class="name">
                                    STR-<?= str_pad(
                                        (int) $row['id_pengembalian'],
                                        5,
                                        '0',
                                        STR_PAD_LEFT
                                    ) ?>
                                </div>

                                <div class="small">
                                    Peminjaman #<?= (int) $row['id_peminjaman'] ?>
                                </div>
                            </td>

                            <td>
                                <div class="name">
                                    <?= e($row['nama_lengkap']) ?>
                                </div>

                                <div class="small">
                                    @<?= e($row['username']) ?>
                                </div>
                            </td>

                            <td>
                                <?= tanggalIndonesia($row['tgl_kembali']) ?>
                            </td>

                            <td>
                                <?= number_format((int) $row['total_unit']) ?> unit
                            </td>

                            <td>

                                <?php if ((int) $row['hari_terlambat'] > 0): ?>

                                    <span class="badge badge-orange">
                                        <?= (int) $row['hari_terlambat'] ?> hari
                                    </span>

                                <?php else: ?>

                                    <span class="badge badge-green">
                                        Tepat waktu
                                    </span>

                                <?php endif; ?>

                            </td>

                            <td>
                                <strong><?= rupiah($row['denda']) ?></strong>
                            </td>

                            <td>
                                <a
                                    href="cetak_struk.php?id=<?= (int) $row['id_pengembalian'] ?>"
                                    class="btn-print"
                                >
                                    <i class="fa-solid fa-print"></i>
                                    Lihat Struk
                                </a>
                            </td>

                        </tr>

                    <?php endwhile; ?>

                <?php else: ?>

                    <tr>
                        <td colspan="8">

                            <div class="empty-state">
                                <i class="fa-solid fa-receipt"></i>

                                <h3>Belum Ada Riwayat Struk</h3>

                                <p>
                                    Transaksi pengembalian yang berhasil akan muncul di sini.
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
                    transaksi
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

    </section>

</main>

<?php if ($idPengembalian): ?>

    <?php if ($detailStruk): ?>

        <!-- ==================================
             STRUK PENGEMBALIAN
        ================================== -->
        <div class="receipt-overlay">

            <div class="receipt" id="receipt">

                <!-- HEADER STRUK -->
                <div class="receipt-header">

                    <div class="receipt-logo">
                        <i class="fa-solid fa-box-open"></i>
                    </div>

                    <h2>PEMINJAMAN ALAT</h2>

                    <p>
                        SISTEM INFORMASI PEMINJAMAN ALAT LABORATORIUM
                    </p>

                </div>

                <!-- JUDUL -->
                <div class="receipt-title">

                    <h3>STRUK PENGEMBALIAN</h3>

                    <span>
                        STR-<?= str_pad(
                            (int) $detailStruk['id_pengembalian'],
                            5,
                            '0',
                            STR_PAD_LEFT
                        ) ?>
                    </span>

                </div>

                <!-- INFORMASI TRANSAKSI -->
                <div class="receipt-info">

                    <div class="info-row">
                        <span>Nama Peminjam</span>
                        <strong><?= e($detailStruk['nama_lengkap']) ?></strong>
                    </div>

                    <div class="info-row">
                        <span>Username</span>
                        <strong><?= e($detailStruk['username']) ?></strong>
                    </div>

                    <div class="info-row">
                        <span>No. Peminjaman</span>
                        <strong>#<?= (int) $detailStruk['id_peminjaman'] ?></strong>
                    </div>

                    <div class="info-row">
                        <span>Tgl. Peminjaman</span>
                        <strong><?= tanggalIndonesia($detailStruk['tgl_pinjam']) ?></strong>
                    </div>

                    <div class="info-row">
                        <span>Rencana Kembali</span>
                        <strong><?= tanggalIndonesia($detailStruk['tgl_kembali_rencana']) ?></strong>
                    </div>

                    <div class="info-row">
                        <span>Tanggal Kembali</span>
                        <strong><?= tanggalIndonesia($detailStruk['tgl_kembali']) ?></strong>
                    </div>

                    <div class="info-row">
                        <span>Petugas</span>
                        <strong><?= e($detailStruk['nama_petugas'] ?: '-') ?></strong>
                    </div>

                </div>

                <!-- DETAIL ALAT -->
                <div class="receipt-section-title">
                    Rincian Alat
                </div>

                <table>

                    <thead>
                        <tr>
                            <th class="col-number">No.</th>
                            <th class="col-name">Nama Alat</th>
                            <th class="col-qty">Jumlah</th>
                            <th class="col-condition">Kondisi</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php if (count($items) > 0): ?>

                        <?php foreach ($items as $index => $item): ?>

                            <tr>

                                <td><?= $index + 1 ?></td>

                                <td>
                                    <strong><?= e($item['nama_alat']) ?></strong>

                                    <div class="item-code">
                                        <?= e($item['kode_alat']) ?>
                                    </div>
                                </td>

                                <td style="text-align:center;">
                                    <?= (int) $item['jumlah_kembali'] ?>
                                </td>

                                <td>
                                    <?= e(ucwords($item['kondisi'])) ?>
                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php else: ?>

                        <tr>
                            <td colspan="4" style="text-align:center;">
                                Tidak ada detail alat.
                            </td>
                        </tr>

                    <?php endif; ?>

                    </tbody>

                </table>

                <!-- RINCIAN DENDA -->
                <?php if (count($daftarDenda) > 0): ?>

                    <div class="receipt-section-title">
                        Rincian Denda
                    </div>

                    <table class="fine-table">

                        <thead>
                            <tr>
                                <th class="fine-name">Jenis Denda</th>
                                <th class="fine-qty">Jumlah</th>
                                <th class="fine-total">Subtotal</th>
                            </tr>
                        </thead>

                        <tbody>

                        <?php foreach ($daftarDenda as $denda): ?>

                            <tr>

                                <td>
                                    <?= e($denda['nama_denda']) ?>

                                    <div class="item-code">
                                        <?= e(ucfirst($denda['kategori'])) ?>
                                    </div>
                                </td>

                                <td style="text-align:center;">
                                    <?= (int) $denda['jumlah'] ?>
                                </td>

                                <td style="text-align:right;">
                                    <?= rupiah($denda['subtotal']) ?>
                                </td>

                            </tr>

                        <?php endforeach; ?>

                        </tbody>

                    </table>

                <?php endif; ?>

                <!-- TOTAL -->
                <div class="receipt-total">

                    <div class="total-row">
                        <span>Total Alat Dikembalikan</span>

                        <strong>
                            <?= array_sum(array_map(
                                fn($item) => (int) $item['jumlah_kembali'],
                                $items
                            )) ?> unit
                        </strong>
                    </div>

                    <div class="total-row">
                        <span>Keterlambatan</span>

                        <strong>
                            <?= (int) $detailStruk['hari_terlambat'] ?> hari
                        </strong>
                    </div>

                    <div class="total-row">
                        <span>Kondisi Umum</span>

                        <strong>
                            <?= e(ucwords($detailStruk['kondisi_kembali'])) ?>
                        </strong>
                    </div>

                    <div class="total-row grand">
                        <span>TOTAL DENDA</span>

                        <strong>
                            <?= rupiah($detailStruk['total_denda']) ?>
                        </strong>
                    </div>

                </div>

                <!-- CATATAN -->
                <?php if (!empty($detailStruk['catatan_pengembalian'])): ?>

                    <div class="receipt-note">
                        <strong>Catatan:</strong><br>

                        <?= nl2br(e($detailStruk['catatan_pengembalian'])) ?>
                    </div>

                <?php endif; ?>

                <!-- FOOTER -->
                <div class="receipt-footer">

                    Terima kasih telah menggunakan<br>
                    layanan peminjaman alat laboratorium.

                    <br><br>

                    <strong>PEMINJAMAN ALAT</strong>

                    <br>

                    Simpan struk ini sebagai bukti pengembalian.

                </div>

                <!-- TOMBOL -->
                <div class="receipt-actions">

                    <button
                        type="button"
                        class="btn btn-primary"
                        onclick="window.print()"
                    >
                        <i class="fa-solid fa-print"></i>
                        Cetak Struk
                    </button>

                    <a
                        href="cetak_struk.php"
                        class="btn btn-light"
                    >
                        <i class="fa-solid fa-arrow-left"></i>
                        Kembali
                    </a>

                </div>

            </div>

        </div>

    <?php else: ?>

        <script>
            alert('Data pengembalian tidak ditemukan.');
            window.location.href = 'cetak_struk.php';
        </script>

    <?php endif; ?>

<?php endif; ?>

</body>
</html>
