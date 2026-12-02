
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

function labelStatus($status)
{
    $labels = [
        'menunggu' => 'Menunggu Persetujuan',
        'disetujui' => 'Disetujui',
        'ditolak' => 'Ditolak',
        'dikembalikan' => 'Dikembalikan'
    ];

    return $labels[$status] ?? ucfirst($status);
}

function classStatus($status)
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

$keyword = trim($_GET['cari'] ?? '');
$filterStatus = trim($_GET['status'] ?? '');

$statusValid = [
    '',
    'menunggu',
    'disetujui',
    'ditolak',
    'dikembalikan'
];

if (!in_array($filterStatus, $statusValid, true)) {
    $filterStatus = '';
}

$cariLike = '%' . $keyword . '%';

// ==========================================
// PAGINATION
// ==========================================

$perPage = 8;
$page = max(1, (int) ($_GET['page'] ?? 1));

// ==========================================
// STATISTIK RIWAYAT
// ==========================================

$stmtStat = $conn->prepare("
    SELECT
        COUNT(*) AS total,
        SUM(status = 'dikembalikan') AS dikembalikan,
        SUM(status = 'ditolak') AS ditolak,
        SUM(status = 'menunggu') AS menunggu,
        SUM(status = 'disetujui') AS disetujui
    FROM peminjaman
    WHERE id_user = ?
");

$stmtStat->bind_param("i", $idUser);
$stmtStat->execute();

$statistik = $stmtStat->get_result()->fetch_assoc();

$totalRiwayat = (int) ($statistik['total'] ?? 0);
$totalDikembalikan = (int) ($statistik['dikembalikan'] ?? 0);
$totalDitolak = (int) ($statistik['ditolak'] ?? 0);
$totalMenunggu = (int) ($statistik['menunggu'] ?? 0);
$totalDisetujui = (int) ($statistik['disetujui'] ?? 0);

// ==========================================
// QUERY TOTAL DATA SESUAI FILTER
// ==========================================

$sqlCount = "
    SELECT COUNT(*) AS total
    FROM peminjaman p
    WHERE p.id_user = ?
    AND (? = '' OR p.status = ?)
    AND (
        ? = ''
        OR CAST(p.id_peminjaman AS CHAR) LIKE ?
        OR COALESCE(p.catatan, '') LIKE ?
        OR EXISTS (
            SELECT 1
            FROM detail_peminjaman dp
            JOIN alat a ON a.id_alat = dp.id_alat
            WHERE dp.id_peminjaman = p.id_peminjaman
            AND a.nama_alat LIKE ?
        )
        OR EXISTS (
            SELECT 1
            FROM alat a
            WHERE a.id_alat = p.id_alat
            AND a.nama_alat LIKE ?
        )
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
// AMBIL DATA PEMINJAMAN
// ==========================================

$sqlRiwayat = "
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
    WHERE p.id_user = ?
    AND (? = '' OR p.status = ?)
    AND (
        ? = ''
        OR CAST(p.id_peminjaman AS CHAR) LIKE ?
        OR COALESCE(p.catatan, '') LIKE ?
        OR EXISTS (
            SELECT 1
            FROM detail_peminjaman dp
            JOIN alat a ON a.id_alat = dp.id_alat
            WHERE dp.id_peminjaman = p.id_peminjaman
            AND a.nama_alat LIKE ?
        )
        OR EXISTS (
            SELECT 1
            FROM alat a
            WHERE a.id_alat = p.id_alat
            AND a.nama_alat LIKE ?
        )
    )
    ORDER BY p.tgl_pengajuan DESC, p.id_peminjaman DESC
    LIMIT ? OFFSET ?
";

$stmtRiwayat = $conn->prepare($sqlRiwayat);

$stmtRiwayat->bind_param(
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

$stmtRiwayat->execute();

$resultRiwayat = $stmtRiwayat->get_result();

$riwayat = [];

while ($row = $resultRiwayat->fetch_assoc()) {

    $idPeminjaman = (int) $row['id_peminjaman'];

    // Ambil semua alat dalam satu transaksi
    $stmtDetail = $conn->prepare("
        SELECT
            dp.id_detail,
            dp.id_alat,
            dp.jumlah,
            dp.jumlah_kembali,
            a.kode_alat,
            a.nama_alat
        FROM detail_peminjaman dp
        LEFT JOIN alat a ON a.id_alat = dp.id_alat
        WHERE dp.id_peminjaman = ?
        ORDER BY dp.id_detail ASC
    ");

    $stmtDetail->bind_param("i", $idPeminjaman);
    $stmtDetail->execute();

    $resultDetail = $stmtDetail->get_result();

    $row['detail'] = [];

    while ($detail = $resultDetail->fetch_assoc()) {
        $row['detail'][] = $detail;
    }

    // Fallback untuk transaksi lama yang belum memiliki detail
    if (empty($row['detail']) && !empty($row['id_alat'])) {

        $stmtLegacy = $conn->prepare("
            SELECT
                id_alat,
                kode_alat,
                nama_alat
            FROM alat
            WHERE id_alat = ?
            LIMIT 1
        ");

        $stmtLegacy->bind_param("i", $row['id_alat']);
        $stmtLegacy->execute();

        $alatLama = $stmtLegacy->get_result()->fetch_assoc();

        if ($alatLama) {
            $row['detail'][] = [
                'id_detail' => null,
                'id_alat' => $alatLama['id_alat'],
                'jumlah' => $row['jumlah'],
                'jumlah_kembali' => 0,
                'kode_alat' => $alatLama['kode_alat'],
                'nama_alat' => $alatLama['nama_alat']
            ];
        }
    }

    $riwayat[] = $row;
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
    <title>Riwayat Peminjaman | Peminjaman Alat</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Playfair+Display:wght@600;700;800&display=swap" rel="stylesheet">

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
            font-size: 25px;
        }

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
            font-size: 19px;
        }

        .stat-card h2 {
            font-size: 27px;
            font-weight: 800;
        }

        .stat-card p {
            color: #938277;
            font-size: 12px;
            margin-top: 4px;
        }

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
            padding: 0 18px;
            height: 43px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            text-decoration: none;
            font-family: inherit;
            font-size: 12px;
            font-weight: 700;
            cursor: pointer;
        }

        .btn-primary {
            background: #76513c;
            color: white;
        }

        .btn-light {
            background: #f0e8df;
            color: #684a38;
        }

        .table-wrapper {
            width: 100%;
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 800px;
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

        .transaction-code {
            font-weight: 800;
            color: #76513c;
            margin-bottom: 5px;
        }

        .transaction-date {
            font-size: 10px;
            color: #a09084;
        }

        .item-list {
            display: flex;
            flex-direction: column;
            gap: 9px;
            min-width: 180px;
        }

        .item-row {
            display: flex;
            gap: 9px;
            align-items: flex-start;
        }

        .item-icon {
            width: 29px;
            height: 29px;
            flex-shrink: 0;
            border-radius: 8px;
            background: #f0e8df;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 13px;
        }

        .item-name {
            font-weight: 700;
            color: #49372d;
            line-height: 1.5;
        }

        .item-code {
            font-size: 10px;
            color: #a09084;
            margin-top: 2px;
        }

        .item-qty {
            font-size: 10px;
            color: #8c796c;
            margin-top: 3px;
        }

        .status {
            display: inline-flex;
            align-items: center;
            padding: 6px 10px;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 800;
            white-space: nowrap;
        }

        .waiting {
            background: #fff1d9;
            color: #a36a16;
        }

        .approved {
            background: #e5f2e8;
            color: #37764a;
        }

        .rejected {
            background: #fbe7e5;
            color: #b94b43;
        }

        .returned {
            background: #e8e9f5;
            color: #555b91;
        }

        .date-info {
            line-height: 1.8;
            white-space: nowrap;
        }

        .date-info span {
            color: #a09084;
            font-size: 10px;
            display: block;
        }

        .note-text {
            max-width: 150px;
            color: #8b7b70;
            line-height: 1.6;
            overflow-wrap: anywhere;
        }

        .empty-state {
            text-align: center;
            padding: 65px 20px;
        }

        .empty-icon {
            width: 70px;
            height: 70px;
            border-radius: 22px;
            background: #f1e8df;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 17px;
            font-size: 30px;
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

        .page-link.active {
            background: #76513c;
            color: white;
        }

        .page-link.disabled {
            opacity: .4;
            pointer-events: none;
        }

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
                font-size: 23px;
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
            <h1>Riwayat Peminjaman</h1>
            <p>Lihat seluruh catatan transaksi peminjaman alat yang pernah kamu ajukan.</p>
        </div>

        <div class="header-icon">📋</div>
    </div>

    <!-- STATISTIK -->
    <div class="stats-grid">

        <div class="stat-card">
            <div class="stat-top">
                <div class="stat-icon">📚</div>
            </div>
            <h2><?= number_format($totalRiwayat) ?></h2>
            <p>Total Transaksi</p>
        </div>

        <div class="stat-card">
            <div class="stat-top">
                <div class="stat-icon">✅</div>
            </div>
            <h2><?= number_format($totalDikembalikan) ?></h2>
            <p>Sudah Dikembalikan</p>
        </div>

        <div class="stat-card">
            <div class="stat-top">
                <div class="stat-icon">❌</div>
            </div>
            <h2><?= number_format($totalDitolak) ?></h2>
            <p>Pengajuan Ditolak</p>
        </div>

        <div class="stat-card">
            <div class="stat-top">
                <div class="stat-icon">⏳</div>
            </div>
            <h2><?= number_format($totalMenunggu) ?></h2>
            <p>Menunggu Persetujuan</p>
        </div>

    </div>

    <!-- TABEL RIWAYAT -->
    <section class="section-card">

        <div class="section-heading">
            <div>
                <h2>Daftar Riwayat</h2>
                <p>Seluruh transaksi peminjaman berdasarkan akun kamu.</p>
            </div>
        </div>

        <!-- FILTER -->
        <form method="GET" class="filter-form">

            <input
                type="text"
                name="cari"
                placeholder="Cari kode transaksi, nama alat, atau catatan..."
                value="<?= e($keyword) ?>"
            >

            <select name="status">
                <option value="">Semua Status</option>
                <option value="menunggu" <?= $filterStatus === 'menunggu' ? 'selected' : '' ?>>
                    Menunggu
                </option>
                <option value="disetujui" <?= $filterStatus === 'disetujui' ? 'selected' : '' ?>>
                    Disetujui
                </option>
                <option value="ditolak" <?= $filterStatus === 'ditolak' ? 'selected' : '' ?>>
                    Ditolak
                </option>
                <option value="dikembalikan" <?= $filterStatus === 'dikembalikan' ? 'selected' : '' ?>>
                    Dikembalikan
                </option>
            </select>

            <button type="submit" class="btn btn-primary">
                Cari Riwayat
            </button>

            <a href="riwayat.php" class="btn btn-light">
                Reset
            </a>

        </form>

        <?php if (empty($riwayat)): ?>

            <div class="empty-state">
                <div class="empty-icon">📭</div>

                <h3>Riwayat Tidak Ditemukan</h3>

                <p>
                    Belum ada transaksi yang sesuai dengan pencarian atau filter kamu.
                </p>

                <a href="peminjaman.php" class="btn btn-primary">
                    Ajukan Peminjaman
                </a>
            </div>

        <?php else: ?>

            <div class="table-wrapper">
                <table>

                    <thead>
                        <tr>
                            <th>Transaksi</th>
                            <th>Daftar Alat</th>
                            <th>Tanggal Peminjaman</th>
                            <th>Status</th>
                            <th>Catatan</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php foreach ($riwayat as $item): ?>

                        <tr>

                            <td>
                                <div class="transaction-code">
                                    #PJM-<?= str_pad((int) $item['id_peminjaman'], 5, '0', STR_PAD_LEFT) ?>
                                </div>

                                <div class="transaction-date">
                                    Diajukan:
                                    <?= tanggalIndonesia($item['tgl_pengajuan']) ?>
                                </div>
                            </td>

                            <td>
                                <div class="item-list">

                                    <?php foreach ($item['detail'] as $alat): ?>

                                        <div class="item-row">

                                            <div class="item-icon">🔧</div>

                                            <div>
                                                <div class="item-name">
                                                    <?= e($alat['nama_alat'] ?? 'Alat tidak tersedia') ?>
                                                </div>

                                                <div class="item-code">
                                                    <?= e($alat['kode_alat'] ?? '-') ?>
                                                </div>

                                                <div class="item-qty">
                                                    Jumlah: <?= number_format((int) $alat['jumlah']) ?> unit
                                                </div>
                                            </div>

                                        </div>

                                    <?php endforeach; ?>

                                </div>
                            </td>

                            <td>
                                <div class="date-info">
                                    <span>Tanggal Pinjam</span>
                                    <?= tanggalIndonesia($item['tgl_pinjam']) ?>

                                    <span style="margin-top:7px;">Rencana Kembali</span>
                                    <?= tanggalIndonesia($item['tgl_kembali_rencana']) ?>
                                </div>
                            </td>

                            <td>
                                <span class="status <?= e(classStatus($item['status'])) ?>">
                                    <?= e(labelStatus($item['status'])) ?>
                                </span>
                            </td>

                            <td>
                                <div class="note-text">
                                    <?= !empty($item['catatan']) ? e($item['catatan']) : 'Tidak ada catatan' ?>
                                </div>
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
                    <?= count($riwayat) ?>
                    dari
                    <?= number_format($totalData) ?>
                    transaksi
                </div>

                <div class="pagination-links">

                    <a
                        href="<?= e(urlHalaman(max(1, $page - 1))) ?>"
                        class="page-link <?= $page <= 1 ? 'disabled' : '' ?>"
                    >
                        ‹
                    </a>

                    <?php
                    $awal = max(1, $page - 2);
                    $akhir = min($totalHalaman, $page + 2);
                    ?>

                    <?php if ($awal > 1): ?>
                        <a href="<?= e(urlHalaman(1)) ?>" class="page-link">1</a>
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

                        <a href="<?= e(urlHalaman($totalHalaman)) ?>" class="page-link">
                            <?= $totalHalaman ?>
                        </a>
                    <?php endif; ?>

                    <a
                        href="<?= e(urlHalaman(min($totalHalaman, $page + 1))) ?>"
                        class="page-link <?= $page >= $totalHalaman ? 'disabled' : '' ?>"
                    >
                        ›
                    </a>

                </div>

            </div>

        <?php endif; ?>

    </section>

</main>

</body>
</html>
