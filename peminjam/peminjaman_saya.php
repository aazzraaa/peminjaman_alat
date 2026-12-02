
<?php
session_start();

require_once __DIR__ . '/../config/koneksi.php';

// ==========================================
// PROTEKSI HALAMAN
// ==========================================

if (
    !isset($_SESSION['id_user']) ||
    ($_SESSION['role'] ?? '') !== 'peminjam'
) {
    header("Location: ../auth/login.php");
    exit;
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
mysqli_set_charset($conn, "utf8mb4");

$idUser = (int) $_SESSION['id_user'];

// ==========================================
// CEK STATUS AKUN
// ==========================================

$stmtUser = $conn->prepare("
    SELECT nama_lengkap, status
    FROM users
    WHERE id_user = ?
    LIMIT 1
");

$stmtUser->bind_param("i", $idUser);
$stmtUser->execute();

$user = $stmtUser->get_result()->fetch_assoc();

if (!$user || $user['status'] !== 'aktif') {
    session_unset();
    session_destroy();
    header("Location: ../auth/login.php");
    exit;
}

// ==========================================
// HELPER
// ==========================================

function e($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function tanggalIndonesia($tanggal): string
{
    if (!$tanggal) {
        return '-';
    }

    $bulan = [
        1 => 'Januari',
        'Februari',
        'Maret',
        'April',
        'Mei',
        'Juni',
        'Juli',
        'Agustus',
        'September',
        'Oktober',
        'November',
        'Desember'
    ];

    $timestamp = strtotime($tanggal);

    if (!$timestamp) {
        return '-';
    }

    return date('d', $timestamp) . ' ' .
        $bulan[(int) date('n', $timestamp)] . ' ' .
        date('Y', $timestamp);
}

function labelStatus($status): string
{
    $labels = [
        'menunggu' => 'Menunggu',
        'disetujui' => 'Disetujui',
        'ditolak' => 'Ditolak',
        'dikembalikan' => 'Dikembalikan'
    ];

    return $labels[$status] ?? ucfirst((string) $status);
}

function classStatus($status): string
{
    $classes = [
        'menunggu' => 'waiting',
        'disetujui' => 'approved',
        'ditolak' => 'rejected',
        'dikembalikan' => 'returned'
    ];

    return $classes[$status] ?? 'waiting';
}

// ==========================================
// FILTER DAN PENCARIAN
// ==========================================

$keyword = trim($_GET['keyword'] ?? '');
$statusFilter = trim($_GET['status'] ?? '');

$statusValid = [
    '',
    'menunggu',
    'disetujui',
    'ditolak',
    'dikembalikan'
];

if (!in_array($statusFilter, $statusValid, true)) {
    $statusFilter = '';
}

// ==========================================
// PAGINATION
// ==========================================

$perPage = 5;
$page = max(1, (int) ($_GET['page'] ?? 1));

// ==========================================
// QUERY FILTER
// ==========================================

$where = " WHERE p.id_user = ? ";
$types = "i";
$params = [$idUser];

if ($statusFilter !== '') {
    $where .= " AND p.status = ? ";
    $types .= "s";
    $params[] = $statusFilter;
}

if ($keyword !== '') {
    $where .= "
        AND (
            CAST(p.id_peminjaman AS CHAR) LIKE ?
            OR EXISTS (
                SELECT 1
                FROM detail_peminjaman dp2
                JOIN alat a2 ON a2.id_alat = dp2.id_alat
                WHERE dp2.id_peminjaman = p.id_peminjaman
                  AND (
                      a2.nama_alat LIKE ?
                      OR a2.kode_alat LIKE ?
                  )
            )
            OR (
                p.id_alat IS NOT NULL
                AND EXISTS (
                    SELECT 1
                    FROM alat a3
                    WHERE a3.id_alat = p.id_alat
                      AND (
                          a3.nama_alat LIKE ?
                          OR a3.kode_alat LIKE ?
                      )
                )
            )
        )
    ";

    $cari = "%{$keyword}%";

    $types .= "sssss";
    $params[] = $cari;
    $params[] = $cari;
    $params[] = $cari;
    $params[] = $cari;
    $params[] = $cari;
}

// ==========================================
// HITUNG TOTAL DATA
// ==========================================

$sqlCount = "
    SELECT COUNT(*) AS total
    FROM peminjaman p
    {$where}
";

$stmtCount = $conn->prepare($sqlCount);
$stmtCount->bind_param($types, ...$params);
$stmtCount->execute();

$totalData = (int) $stmtCount->get_result()->fetch_assoc()['total'];

$totalPages = max(1, (int) ceil($totalData / $perPage));

if ($page > $totalPages) {
    $page = $totalPages;
}

$offset = ($page - 1) * $perPage;

// ==========================================
// AMBIL DATA PEMINJAMAN
// ==========================================

$sqlPeminjaman = "
    SELECT
        p.id_peminjaman,
        p.id_alat,
        p.jumlah,
        p.tgl_pengajuan,
        p.tgl_pinjam,
        p.tgl_kembali_rencana,
        p.status,
        p.catatan
    FROM peminjaman p
    {$where}
    ORDER BY p.id_peminjaman DESC
    LIMIT ? OFFSET ?
";

$typesData = $types . "ii";
$paramsData = $params;
$paramsData[] = $perPage;
$paramsData[] = $offset;

$stmtPeminjaman = $conn->prepare($sqlPeminjaman);
$stmtPeminjaman->bind_param($typesData, ...$paramsData);
$stmtPeminjaman->execute();

$dataPeminjaman = $stmtPeminjaman->get_result()->fetch_all(MYSQLI_ASSOC);

// ==========================================
// AMBIL DETAIL ALAT UNTUK SETIAP TRANSAKSI
// ==========================================

$detailAlat = [];

if (!empty($dataPeminjaman)) {
    $idPeminjamanList = array_map(
        'intval',
        array_column($dataPeminjaman, 'id_peminjaman')
    );

    $placeholders = implode(',', array_fill(0, count($idPeminjamanList), '?'));
    $detailTypes = str_repeat('i', count($idPeminjamanList));

    $sqlDetail = "
        SELECT
            dp.id_peminjaman,
            dp.id_alat,
            dp.jumlah,
            dp.jumlah_kembali,
            a.kode_alat,
            a.nama_alat
        FROM detail_peminjaman dp
        LEFT JOIN alat a ON a.id_alat = dp.id_alat
        WHERE dp.id_peminjaman IN ({$placeholders})
        ORDER BY dp.id_peminjaman DESC, dp.id_detail ASC
    ";

    $stmtDetail = $conn->prepare($sqlDetail);
    $stmtDetail->bind_param($detailTypes, ...$idPeminjamanList);
    $stmtDetail->execute();

    $hasilDetail = $stmtDetail->get_result()->fetch_all(MYSQLI_ASSOC);

    foreach ($hasilDetail as $detail) {
        $detailAlat[(int) $detail['id_peminjaman']][] = $detail;
    }
}

// ==========================================
// FALLBACK UNTUK TRANSAKSI LAMA
// YANG BELUM MEMILIKI DETAIL PEMINJAMAN
// ==========================================

$stmtFallback = $conn->prepare("
    SELECT id_alat, nama_alat, kode_alat
    FROM alat
    WHERE id_alat = ?
    LIMIT 1
");

foreach ($dataPeminjaman as $peminjaman) {
    $id = (int) $peminjaman['id_peminjaman'];

    if (empty($detailAlat[$id]) && !empty($peminjaman['id_alat'])) {
        $idAlat = (int) $peminjaman['id_alat'];

        $stmtFallback->bind_param("i", $idAlat);
        $stmtFallback->execute();

        $alatLama = $stmtFallback->get_result()->fetch_assoc();

        if ($alatLama) {
            $detailAlat[$id][] = [
                'id_alat' => $idAlat,
                'jumlah' => (int) $peminjaman['jumlah'],
                'jumlah_kembali' => 0,
                'nama_alat' => $alatLama['nama_alat'],
                'kode_alat' => $alatLama['kode_alat']
            ];
        }
    }
}

// ==========================================
// STATISTIK
// ==========================================

$stmtStatistik = $conn->prepare("
    SELECT
        COUNT(*) AS total,
        SUM(status = 'menunggu') AS menunggu,
        SUM(status = 'disetujui') AS disetujui,
        SUM(status = 'ditolak') AS ditolak,
        SUM(status = 'dikembalikan') AS dikembalikan
    FROM peminjaman
    WHERE id_user = ?
");

$stmtStatistik->bind_param("i", $idUser);
$stmtStatistik->execute();

$statistik = $stmtStatistik->get_result()->fetch_assoc();

$totalMenunggu = (int) ($statistik['menunggu'] ?? 0);
$totalDisetujui = (int) ($statistik['disetujui'] ?? 0);
$totalDitolak = (int) ($statistik['ditolak'] ?? 0);
$totalDikembalikan = (int) ($statistik['dikembalikan'] ?? 0);
$totalSemua = (int) ($statistik['total'] ?? 0);

// ==========================================
// LINK PAGINATION
// ==========================================

function linkHalaman($halaman, $keyword, $statusFilter): string
{
    $query = [
        'page' => $halaman,
        'keyword' => $keyword,
        'status' => $statusFilter
    ];

    return '?' . http_build_query($query);
}

?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Peminjaman Saya | Peminjaman Alat</title>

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
            align-items: flex-start;
            gap: 20px;
            margin-bottom: 28px;
        }

        .page-header h1 {
            font-family: 'Playfair Display', serif;
            font-size: 30px;
            margin-bottom: 7px;
        }

        .page-header p {
            color: #93857a;
            font-size: 13px;
        }

        .header-label {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            background: #eee3d6;
            color: #76513c;
            padding: 10px 15px;
            border-radius: 30px;
            font-size: 11px;
            font-weight: 700;
            white-space: nowrap;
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
            border: 1px solid #eee5db;
            border-radius: 15px;
            padding: 19px;
            display: flex;
            align-items: center;
            gap: 14px;
            box-shadow: 0 4px 15px rgba(53, 37, 30, .025);
        }

        .stat-icon {
            width: 45px;
            height: 45px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 17px;
            flex-shrink: 0;
        }

        .stat-icon.brown {
            background: #f0e5d9;
            color: #76513c;
        }

        .stat-icon.orange {
            background: #fff0dc;
            color: #bd8135;
        }

        .stat-icon.green {
            background: #e6f1e5;
            color: #54815a;
        }

        .stat-icon.red {
            background: #f8e8e5;
            color: #bd6256;
        }

        .stat-info span {
            display: block;
            color: #a09287;
            font-size: 10px;
            margin-bottom: 5px;
        }

        .stat-info strong {
            display: block;
            font-size: 23px;
            color: #35251e;
        }

        /* PANEL */

        .content-card {
            background: #fffdf9;
            border: 1px solid #eee5db;
            border-radius: 17px;
            padding: 24px;
            box-shadow: 0 4px 15px rgba(53, 37, 30, .035);
        }

        .section-heading {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 15px;
            margin-bottom: 22px;
        }

        .section-heading h2 {
            font-family: 'Playfair Display', serif;
            font-size: 21px;
            margin-bottom: 6px;
        }

        .section-heading p {
            color: #a09287;
            font-size: 11px;
        }

        .btn-ajukan {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 11px 16px;
            background: #76513c;
            color: white;
            border-radius: 9px;
            text-decoration: none;
            font-size: 11px;
            font-weight: 700;
            white-space: nowrap;
            transition: .2s;
        }

        .btn-ajukan:hover {
            background: #5e3e2d;
        }

        /* FILTER */

        .filter-form {
            display: flex;
            gap: 10px;
            margin-bottom: 22px;
        }

        .search-box {
            flex: 1;
            position: relative;
        }

        .search-box i {
            position: absolute;
            top: 50%;
            left: 14px;
            transform: translateY(-50%);
            color: #a09287;
            font-size: 12px;
        }

        .search-box input,
        .filter-form select {
            height: 42px;
            width: 100%;
            border: 1px solid #e9dfd4;
            border-radius: 9px;
            background: #fff;
            outline: none;
            color: #655448;
            font-family: inherit;
            font-size: 11px;
        }

        .search-box input {
            padding: 0 13px 0 38px;
        }

        .filter-form select {
            width: 170px;
            padding: 0 11px;
        }

        .search-box input:focus,
        .filter-form select:focus {
            border-color: #94715a;
        }

        .btn-filter {
            border: none;
            border-radius: 9px;
            padding: 0 18px;
            background: #76513c;
            color: white;
            font-family: inherit;
            font-size: 11px;
            font-weight: 700;
            cursor: pointer;
        }

        .btn-reset {
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 0 13px;
            border: 1px solid #e9dfd4;
            border-radius: 9px;
            color: #806b5b;
            text-decoration: none;
            font-size: 11px;
        }

        /* TRANSAKSI */

        .transaction-list {
            display: flex;
            flex-direction: column;
            gap: 15px;
        }

        .transaction-card {
            border: 1px solid #eee5db;
            border-radius: 13px;
            padding: 19px;
            transition: .2s;
        }

        .transaction-card:hover {
            border-color: #d9c5b1;
            box-shadow: 0 5px 15px rgba(53, 37, 30, .035);
        }

        .transaction-top {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            padding-bottom: 15px;
            border-bottom: 1px solid #f0e9e1;
            margin-bottom: 15px;
        }

        .transaction-id {
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .transaction-id i {
            width: 37px;
            height: 37px;
            border-radius: 10px;
            background: #f2e9df;
            color: #76513c;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 14px;
        }

        .transaction-id strong {
            display: block;
            font-size: 12px;
            margin-bottom: 4px;
        }

        .transaction-id span {
            color: #a09287;
            font-size: 10px;
        }

        .status {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            border-radius: 30px;
            padding: 7px 11px;
            font-size: 10px;
            font-weight: 700;
            white-space: nowrap;
        }

        .status.waiting {
            color: #a36c22;
            background: #fff1d9;
        }

        .status.approved {
            color: #397345;
            background: #e7f2e7;
        }

        .status.rejected {
            color: #ad4e43;
            background: #f9e8e5;
        }

        .status.returned {
            color: #6d5b8c;
            background: #eee9f7;
        }

        /* DETAIL ALAT */

        .detail-heading {
            color: #93857a;
            font-size: 10px;
            font-weight: 700;
            margin-bottom: 10px;
            text-transform: uppercase;
            letter-spacing: .4px;
        }

        .item-list {
            display: flex;
            flex-direction: column;
            gap: 8px;
        }

        .item-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            background: #faf7f2;
            border-radius: 9px;
            padding: 11px 13px;
        }

        .item-name {
            display: flex;
            align-items: center;
            gap: 10px;
            min-width: 0;
        }

        .item-name i {
            color: #94715a;
            font-size: 13px;
        }

        .item-name strong {
            display: block;
            font-size: 11px;
            margin-bottom: 3px;
        }

        .item-name span {
            display: block;
            color: #a09287;
            font-size: 9px;
        }

        .item-quantity {
            text-align: right;
            flex-shrink: 0;
        }

        .item-quantity strong {
            display: block;
            font-size: 11px;
            color: #76513c;
        }

        .item-quantity span {
            color: #a09287;
            font-size: 9px;
        }

        /* INFORMASI TANGGAL */

        .transaction-meta {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 12px;
            margin-top: 16px;
            padding-top: 15px;
            border-top: 1px solid #f0e9e1;
        }

        .meta-item span {
            display: block;
            color: #a09287;
            font-size: 9px;
            margin-bottom: 5px;
        }

        .meta-item strong {
            font-size: 10px;
            color: #655448;
        }

        .transaction-note {
            margin-top: 13px;
            padding: 11px 13px;
            background: #f7f0e7;
            border-radius: 9px;
            color: #806b5b;
            font-size: 10px;
            line-height: 1.6;
        }

        .transaction-note i {
            margin-right: 6px;
        }

        /* EMPTY */

        .empty-state {
            text-align: center;
            padding: 55px 15px;
            color: #a09287;
        }

        .empty-state i {
            font-size: 38px;
            color: #c5b5a6;
            margin-bottom: 15px;
        }

        .empty-state h3 {
            font-family: 'Playfair Display', serif;
            font-size: 19px;
            color: #35251e;
            margin-bottom: 7px;
        }

        .empty-state p {
            font-size: 11px;
            line-height: 1.7;
            margin-bottom: 17px;
        }

        /* PAGINATION */

        .pagination-wrapper {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            margin-top: 25px;
            padding-top: 20px;
            border-top: 1px solid #f0e9e1;
        }

        .pagination-info {
            color: #a09287;
            font-size: 10px;
        }

        .pagination {
            display: flex;
            align-items: center;
            gap: 6px;
        }

        .pagination a,
        .pagination span {
            min-width: 33px;
            height: 33px;
            padding: 0 9px;
            border: 1px solid #e9dfd4;
            border-radius: 8px;
            display: flex;
            align-items: center;
            justify-content: center;
            color: #76513c;
            text-decoration: none;
            font-size: 10px;
            font-weight: 700;
        }

        .pagination a:hover,
        .pagination .active {
            background: #76513c;
            border-color: #76513c;
            color: white;
        }

        .pagination .disabled {
            opacity: .4;
            pointer-events: none;
        }

        @media (max-width: 1150px) {
            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
            }
        }

        @media (max-width: 768px) {
            .main-content {
                margin-left: 220px;
                padding: 22px;
            }

            .page-header {
                flex-direction: column;
            }
        }

        @media (max-width: 520px) {
            .main-content {
                margin-left: 0;
                padding: 17px;
            }

            .stats-grid {
                grid-template-columns: 1fr 1fr;
                gap: 9px;
            }

            .stat-card {
                padding: 13px;
                gap: 9px;
            }

            .stat-icon {
                width: 36px;
                height: 36px;
                font-size: 13px;
            }

            .stat-info strong {
                font-size: 19px;
            }

            .content-card {
                padding: 16px;
            }

            .section-heading {
                flex-direction: column;
            }

            .filter-form {
                flex-direction: column;
            }

            .filter-form select {
                width: 100%;
            }

            .btn-filter,
            .btn-reset {
                height: 40px;
            }

            .transaction-top {
                align-items: flex-start;
                flex-direction: column;
            }

            .transaction-meta {
                grid-template-columns: 1fr 1fr;
            }

            .pagination-wrapper {
                align-items: flex-start;
                flex-direction: column;
            }

            .pagination {
                flex-wrap: wrap;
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
            <h1>Peminjaman Saya</h1>
            <p>Pantau pengajuan dan riwayat peminjaman alat laboratorium.</p>
        </div>

        <div class="header-label">
            <i class="fa-solid fa-clipboard-list"></i>
            DATA PEMINJAMAN
        </div>
    </div>

    <!-- STATISTIK -->

    <div class="stats-grid">

        <div class="stat-card">
            <div class="stat-icon brown">
                <i class="fa-solid fa-file-lines"></i>
            </div>

            <div class="stat-info">
                <span>Total Pengajuan</span>
                <strong><?= $totalSemua ?></strong>
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-icon orange">
                <i class="fa-solid fa-clock"></i>
            </div>

            <div class="stat-info">
                <span>Menunggu</span>
                <strong><?= $totalMenunggu ?></strong>
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-icon green">
                <i class="fa-solid fa-circle-check"></i>
            </div>

            <div class="stat-info">
                <span>Disetujui</span>
                <strong><?= $totalDisetujui ?></strong>
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-icon red">
                <i class="fa-solid fa-rotate-left"></i>
            </div>

            <div class="stat-info">
                <span>Dikembalikan</span>
                <strong><?= $totalDikembalikan ?></strong>
            </div>
        </div>

    </div>

    <!-- DATA PEMINJAMAN -->

    <section class="content-card">

        <div class="section-heading">
            <div>
                <h2>Daftar Peminjaman</h2>
                <p>Seluruh transaksi pengajuan peminjaman milikmu.</p>
            </div>

            <a href="peminjaman.php" class="btn-ajukan">
                <i class="fa-solid fa-plus"></i>
                Ajukan Peminjaman
            </a>
        </div>

        <!-- FILTER -->

        <form method="GET" class="filter-form">

            <div class="search-box">
                <i class="fa-solid fa-magnifying-glass"></i>

                <input
                    type="text"
                    name="keyword"
                    placeholder="Cari ID, nama alat, atau kode alat..."
                    value="<?= e($keyword) ?>"
                >
            </div>

            <select name="status">
                <option value="">Semua Status</option>

                <option value="menunggu" <?= $statusFilter === 'menunggu' ? 'selected' : '' ?>>
                    Menunggu
                </option>

                <option value="disetujui" <?= $statusFilter === 'disetujui' ? 'selected' : '' ?>>
                    Disetujui
                </option>

                <option value="ditolak" <?= $statusFilter === 'ditolak' ? 'selected' : '' ?>>
                    Ditolak
                </option>

                <option value="dikembalikan" <?= $statusFilter === 'dikembalikan' ? 'selected' : '' ?>>
                    Dikembalikan
                </option>
            </select>

            <button type="submit" class="btn-filter">
                <i class="fa-solid fa-filter"></i>
                Filter
            </button>

            <a href="peminjaman_saya.php" class="btn-reset" title="Reset filter">
                <i class="fa-solid fa-rotate"></i>
            </a>

        </form>

        <?php if (!empty($dataPeminjaman)): ?>

            <div class="transaction-list">

                <?php foreach ($dataPeminjaman as $peminjaman): ?>

                    <?php
                        $id = (int) $peminjaman['id_peminjaman'];
                        $daftarAlat = $detailAlat[$id] ?? [];

                        $jumlahJenis = count($daftarAlat);
                        $totalUnitTransaksi = 0;

                        foreach ($daftarAlat as $item) {
                            $totalUnitTransaksi += (int) $item['jumlah'];
                        }
                    ?>

                    <article class="transaction-card">

                        <div class="transaction-top">

                            <div class="transaction-id">
                                <i class="fa-solid fa-box"></i>

                                <div>
                                    <strong>
                                        Peminjaman #<?= $id ?>
                                    </strong>

                                    <span>
                                        Diajukan pada
                                        <?= tanggalIndonesia($peminjaman['tgl_pengajuan']) ?>
                                    </span>
                                </div>
                            </div>

                            <span class="status <?= e(classStatus($peminjaman['status'])) ?>">
                                <?php if ($peminjaman['status'] === 'menunggu'): ?>
                                    <i class="fa-solid fa-clock"></i>
                                <?php elseif ($peminjaman['status'] === 'disetujui'): ?>
                                    <i class="fa-solid fa-circle-check"></i>
                                <?php elseif ($peminjaman['status'] === 'ditolak'): ?>
                                    <i class="fa-solid fa-circle-xmark"></i>
                                <?php else: ?>
                                    <i class="fa-solid fa-rotate-left"></i>
                                <?php endif; ?>

                                <?= e(labelStatus($peminjaman['status'])) ?>
                            </span>

                        </div>

                        <div class="detail-heading">
                            Daftar Alat yang Diajukan
                        </div>

                        <div class="item-list">

                            <?php if (!empty($daftarAlat)): ?>

                                <?php foreach ($daftarAlat as $item): ?>

                                    <div class="item-row">

                                        <div class="item-name">
                                            <i class="fa-solid fa-toolbox"></i>

                                            <div>
                                                <strong>
                                                    <?= e($item['nama_alat'] ?? 'Alat tidak ditemukan') ?>
                                                </strong>

                                                <span>
                                                    <?= e($item['kode_alat'] ?? '-') ?>
                                                </span>
                                            </div>
                                        </div>

                                        <div class="item-quantity">
                                            <strong>
                                                <?= (int) $item['jumlah'] ?> unit
                                            </strong>

                                            <?php if ($peminjaman['status'] === 'dikembalikan'): ?>
                                                <span>
                                                    Dikembalikan:
                                                    <?= (int) $item['jumlah_kembali'] ?>
                                                </span>
                                            <?php endif; ?>
                                        </div>

                                    </div>

                                <?php endforeach; ?>

                            <?php else: ?>

                                <div class="item-row">
                                    <span>Detail alat tidak tersedia.</span>
                                </div>

                            <?php endif; ?>

                        </div>

                        <div class="transaction-meta">

                            <div class="meta-item">
                                <span>Jumlah Jenis Alat</span>
                                <strong><?= $jumlahJenis ?> jenis</strong>
                            </div>

                            <div class="meta-item">
                                <span>Total Unit</span>
                                <strong><?= $totalUnitTransaksi ?> unit</strong>
                            </div>

                            <div class="meta-item">
                                <span>Tanggal Peminjaman</span>
                                <strong>
                                    <?= tanggalIndonesia($peminjaman['tgl_pinjam']) ?>
                                </strong>
                            </div>

                            <div class="meta-item">
                                <span>Rencana Pengembalian</span>
                                <strong>
                                    <?= tanggalIndonesia($peminjaman['tgl_kembali_rencana']) ?>
                                </strong>
                            </div>

                            <div class="meta-item">
                                <span>Status Pengajuan</span>
                                <strong><?= e(labelStatus($peminjaman['status'])) ?></strong>
                            </div>

                            <div class="meta-item">
                                <span>ID Transaksi</span>
                                <strong>#<?= $id ?></strong>
                            </div>

                        </div>

                        <?php if (!empty($peminjaman['catatan'])): ?>

                            <div class="transaction-note">
                                <i class="fa-solid fa-note-sticky"></i>
                                <strong>Catatan:</strong>
                                <?= e($peminjaman['catatan']) ?>
                            </div>

                        <?php endif; ?>

                    </article>

                <?php endforeach; ?>

            </div>

            <!-- PAGINATION -->

            <?php if ($totalPages > 1): ?>

                <div class="pagination-wrapper">

                    <div class="pagination-info">
                        Menampilkan
                        <?= $offset + 1 ?>
                        -
                        <?= min($offset + $perPage, $totalData) ?>
                        dari
                        <?= $totalData ?> transaksi
                    </div>

                    <div class="pagination">

                        <a
                            href="<?= e(linkHalaman(max(1, $page - 1), $keyword, $statusFilter)) ?>"
                            class="<?= $page <= 1 ? 'disabled' : '' ?>"
                            aria-label="Halaman sebelumnya"
                        >
                            <i class="fa-solid fa-chevron-left"></i>
                        </a>

                        <?php
                            $startPage = max(1, $page - 2);
                            $endPage = min($totalPages, $page + 2);
                        ?>

                        <?php if ($startPage > 1): ?>
                            <a href="<?= e(linkHalaman(1, $keyword, $statusFilter)) ?>">1</a>

                            <?php if ($startPage > 2): ?>
                                <span>...</span>
                            <?php endif; ?>
                        <?php endif; ?>

                        <?php for ($i = $startPage; $i <= $endPage; $i++): ?>

                            <?php if ($i === $page): ?>
                                <span class="active"><?= $i ?></span>
                            <?php else: ?>
                                <a href="<?= e(linkHalaman($i, $keyword, $statusFilter)) ?>">
                                    <?= $i ?>
                                </a>
                            <?php endif; ?>

                        <?php endfor; ?>

                        <?php if ($endPage < $totalPages): ?>

                            <?php if ($endPage < $totalPages - 1): ?>
                                <span>...</span>
                            <?php endif; ?>

                            <a href="<?= e(linkHalaman($totalPages, $keyword, $statusFilter)) ?>">
                                <?= $totalPages ?>
                            </a>

                        <?php endif; ?>

                        <a
                            href="<?= e(linkHalaman(min($totalPages, $page + 1), $keyword, $statusFilter)) ?>"
                            class="<?= $page >= $totalPages ? 'disabled' : '' ?>"
                            aria-label="Halaman berikutnya"
                        >
                            <i class="fa-solid fa-chevron-right"></i>
                        </a>

                    </div>

                </div>

            <?php else: ?>

                <div class="pagination-wrapper">
                    <div class="pagination-info">
                        Total <?= $totalData ?> transaksi peminjaman
                    </div>
                </div>

            <?php endif; ?>

        <?php else: ?>

            <div class="empty-state">
                <i class="fa-solid fa-box-open"></i>

                <h3>Belum Ada Peminjaman</h3>

                <p>
                    <?php if ($keyword !== '' || $statusFilter !== ''): ?>
                        Tidak ditemukan transaksi yang sesuai dengan pencarian atau filter.
                    <?php else: ?>
                        Kamu belum memiliki transaksi peminjaman.
                        Silakan ajukan peminjaman alat terlebih dahulu.
                    <?php endif; ?>
                </p>

                <?php if ($keyword !== '' || $statusFilter !== ''): ?>

                    <a href="peminjaman_saya.php" class="btn-ajukan">
                        <i class="fa-solid fa-rotate"></i>
                        Reset Pencarian
                    </a>

                <?php else: ?>

                    <a href="peminjaman.php" class="btn-ajukan">
                        <i class="fa-solid fa-plus"></i>
                        Ajukan Peminjaman
                    </a>

                <?php endif; ?>

            </div>

        <?php endif; ?>

    </section>

</main>

</body>
</html>
