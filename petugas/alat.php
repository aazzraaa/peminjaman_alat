
<?php
session_start();

require_once __DIR__ . '/../config/koneksi.php';

// ==========================================
// PROTEKSI HALAMAN PETUGAS
// ==========================================

$userId = (int) ($_SESSION['user_id'] ?? $_SESSION['id_user'] ?? 0);
$role = $_SESSION['role'] ?? '';

if ($userId <= 0 || $role !== 'petugas') {
    header("Location: ../auth/login.php");
    exit;
}

// ==========================================
// HELPER
// ==========================================

function e($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

// ==========================================
// FILTER DAN PENCARIAN
// ==========================================

$search = trim($_GET['search'] ?? '');
$kategoriFilter = trim($_GET['kategori'] ?? '');
$kondisiFilter = trim($_GET['kondisi'] ?? '');

$halaman = max(1, (int) ($_GET['halaman'] ?? 1));
$batas = 10;
$offset = ($halaman - 1) * $batas;

// ==========================================
// DATA KATEGORI
// ==========================================

$kategoriList = [];

$queryKategori = $conn->query("
    SELECT id_kategori, nama_kategori
    FROM kategori
    ORDER BY nama_kategori ASC
");

if ($queryKategori) {
    while ($row = $queryKategori->fetch_assoc()) {
        $kategoriList[] = $row;
    }
}

// ==========================================
// STATISTIK INVENTARIS
// ==========================================

$statistik = [
    'total_alat' => 0,
    'total_stok' => 0,
    'stok_habis' => 0,
    'alat_rusak' => 0
];

$queryStatistik = $conn->query("
    SELECT
        COUNT(*) AS total_alat,
        COALESCE(SUM(stok), 0) AS total_stok,
        COALESCE(SUM(stok = 0), 0) AS stok_habis,
        COALESCE(SUM(kondisi != 'baik'), 0) AS alat_rusak
    FROM alat
");

if ($queryStatistik) {
    $statistik = $queryStatistik->fetch_assoc();
}

// ==========================================
// KONDISI FILTER SQL
// ==========================================

$where = [];
$params = [];
$types = '';

if ($search !== '') {
    $where[] = "(
        a.kode_alat LIKE ?
        OR a.barcode LIKE ?
        OR a.nama_alat LIKE ?
        OR a.keterangan LIKE ?
        OR k.nama_kategori LIKE ?
    )";

    $keyword = '%' . $search . '%';

    for ($i = 0; $i < 5; $i++) {
        $params[] = $keyword;
        $types .= 's';
    }
}

if ($kategoriFilter !== '' && ctype_digit($kategoriFilter)) {
    $where[] = "a.id_kategori = ?";
    $params[] = (int) $kategoriFilter;
    $types .= 'i';
}

if (in_array($kondisiFilter, ['baik', 'rusak ringan', 'rusak berat'], true)) {
    $where[] = "a.kondisi = ?";
    $params[] = $kondisiFilter;
    $types .= 's';
}

$whereSQL = count($where) > 0
    ? 'WHERE ' . implode(' AND ', $where)
    : '';

// ==========================================
// HITUNG TOTAL DATA
// ==========================================

$sqlCount = "
    SELECT COUNT(*) AS total
    FROM alat a
    LEFT JOIN kategori k ON a.id_kategori = k.id_kategori
    $whereSQL
";

$stmtCount = $conn->prepare($sqlCount);

if ($types !== '') {
    $stmtCount->bind_param($types, ...$params);
}

$stmtCount->execute();

$totalData = (int) $stmtCount->get_result()->fetch_assoc()['total'];

$stmtCount->close();

$totalHalaman = max(1, (int) ceil($totalData / $batas));

if ($halaman > $totalHalaman) {
    $halaman = $totalHalaman;
    $offset = ($halaman - 1) * $batas;
}

// ==========================================
// AMBIL DATA ALAT
// ==========================================

$sqlAlat = "
    SELECT
        a.id_alat,
        a.id_kategori,
        a.kode_alat,
        a.barcode,
        a.nama_alat,
        a.stok,
        a.kondisi,
        a.keterangan,
        k.nama_kategori

    FROM alat a

    LEFT JOIN kategori k
        ON a.id_kategori = k.id_kategori

    $whereSQL

    ORDER BY a.id_alat DESC

    LIMIT ? OFFSET ?
";

$stmtAlat = $conn->prepare($sqlAlat);

$paramsAlat = $params;
$typesAlat = $types . 'ii';

$paramsAlat[] = $batas;
$paramsAlat[] = $offset;

$stmtAlat->bind_param($typesAlat, ...$paramsAlat);

$stmtAlat->execute();

$resultAlat = $stmtAlat->get_result();

$daftarAlat = [];

while ($row = $resultAlat->fetch_assoc()) {
    $daftarAlat[] = $row;
}

$stmtAlat->close();

// ==========================================
// STATUS STOK
// ==========================================

function statusStok($stok)
{
    if ((int) $stok <= 0) {
        return ['Habis', 'habis'];
    }

    if ((int) $stok <= 3) {
        return ['Menipis', 'menipis'];
    }

    return ['Tersedia', 'tersedia'];
}

// ==========================================
// STATUS KONDISI
// ==========================================

function statusKondisi($kondisi)
{
    if ($kondisi === 'baik') {
        return 'baik';
    }

    if ($kondisi === 'rusak ringan') {
        return 'ringan';
    }

    return 'berat';
}

// ==========================================
// URL PAGINATION
// ==========================================

function urlHalamanAlat($nomor)
{
    $query = $_GET;
    $query['halaman'] = $nomor;

    return '?' . http_build_query($query);
}

?>

<!DOCTYPE html>
<html lang="id">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Data Alat | Petugas</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Playfair+Display:wght@600;700&display=swap" rel="stylesheet">

    <script src="https://unpkg.com/lucide@latest"></script>

    <style>

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            background: #f5f1eb;
            color: #35251e;
            font-family: 'DM Sans', sans-serif;
        }

        .main-content {
            margin-left: 260px;
            min-height: 100vh;
            padding: 35px;
        }

        /* HEADER */

        .page-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 20px;
            margin-bottom: 28px;
        }

        .page-title {
            font-family: 'Playfair Display', serif;
            font-size: 30px;
            color: #35251e;
        }

        .page-subtitle {
            color: #927d6e;
            font-size: 13px;
            margin-top: 7px;
        }

        .header-label {
            padding: 11px 15px;
            border: 1px solid #e9dfd4;
            background: white;
            color: #80604a;
            border-radius: 10px;
            font-size: 12px;
            font-weight: 700;
            white-space: nowrap;
        }

        /* STATISTIK */

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 16px;
            margin-bottom: 25px;
        }

        .stat-card {
            background: white;
            border: 1px solid #eee5dc;
            border-radius: 15px;
            padding: 21px;
            box-shadow: 0 5px 18px rgba(64,43,29,.035);
        }

        .stat-top {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 17px;
        }

        .stat-label {
            color: #9a8778;
            font-size: 11px;
            font-weight: 600;
        }

        .stat-icon {
            width: 40px;
            height: 40px;
            border-radius: 11px;
            background: #f3e8dc;
            color: #80604a;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .stat-icon i {
            width: 20px;
            height: 20px;
        }

        .stat-value {
            font-size: 26px;
            font-weight: 800;
            color: #35251e;
        }

        .stat-description {
            margin-top: 6px;
            color: #aa9a8c;
            font-size: 10px;
        }

        /* CARD */

        .section-card {
            background: white;
            border: 1px solid #eee5dc;
            border-radius: 17px;
            padding: 25px;
            box-shadow: 0 5px 18px rgba(64,43,29,.035);
        }

        .section-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            margin-bottom: 22px;
        }

        .section-title {
            font-size: 17px;
            font-weight: 800;
            color: #35251e;
        }

        .section-description {
            font-size: 12px;
            color: #9a8778;
            margin-top: 5px;
        }

        .total-badge {
            padding: 8px 13px;
            border-radius: 20px;
            background: #f3e8dc;
            color: #80604a;
            font-size: 11px;
            font-weight: 700;
            white-space: nowrap;
        }

        /* FILTER */

        .filter-form {
            display: flex;
            align-items: center;
            gap: 10px;
            margin-bottom: 22px;
            flex-wrap: wrap;
        }

        .search-box {
            flex: 1;
            min-width: 210px;
            position: relative;
        }

        .search-box i {
            position: absolute;
            left: 13px;
            top: 50%;
            transform: translateY(-50%);
            color: #a48c77;
            width: 17px;
            height: 17px;
        }

        .search-input {
            width: 100%;
            height: 43px;
            padding: 0 13px 0 39px;
            border: 1px solid #e8ddd2;
            border-radius: 9px;
            outline: none;
            font-family: inherit;
            font-size: 12px;
            color: #493529;
            background: #fff;
        }

        .filter-select {
            height: 43px;
            min-width: 150px;
            padding: 0 12px;
            border: 1px solid #e8ddd2;
            border-radius: 9px;
            background: white;
            color: #624b3b;
            font-family: inherit;
            font-size: 12px;
            outline: none;
        }

        .search-input:focus,
        .filter-select:focus {
            border-color: #a47b59;
        }

        .filter-button {
            height: 43px;
            padding: 0 16px;
            background: #80604a;
            color: white;
            border: none;
            border-radius: 9px;
            font-family: inherit;
            font-size: 12px;
            font-weight: 700;
            cursor: pointer;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .filter-button:hover {
            background: #5c4030;
        }

        .filter-button i {
            width: 15px;
            height: 15px;
        }

        .reset-button {
            height: 43px;
            padding: 0 14px;
            border: 1px solid #e8ddd2;
            background: white;
            border-radius: 9px;
            color: #80604a;
            font-size: 12px;
            font-weight: 700;
            text-decoration: none;
            display: flex;
            align-items: center;
        }

        /* TABLE */

        .table-wrapper {
            width: 100%;
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 850px;
        }

        th {
            background: #f8f4ef;
            color: #8b7564;
            font-size: 10px;
            text-transform: uppercase;
            letter-spacing: 1px;
            text-align: left;
            padding: 15px 13px;
            white-space: nowrap;
        }

        td {
            padding: 15px 13px;
            border-bottom: 1px solid #f0e9e2;
            font-size: 12px;
            color: #59473a;
            vertical-align: middle;
        }

        tbody tr:hover {
            background: #fcfaf7;
        }

        .kode-alat {
            font-weight: 800;
            color: #80604a;
            font-size: 11px;
        }

        .nama-alat {
            color: #493529;
            font-weight: 700;
            font-size: 12px;
        }

        .kategori-text {
            color: #8e7b6d;
            font-size: 11px;
        }

        .barcode-text {
            color: #a18e7e;
            font-size: 10px;
            margin-top: 4px;
        }

        .stok-number {
            font-size: 14px;
            font-weight: 800;
            color: #493529;
        }

        .status-badge {
            display: inline-flex;
            align-items: center;
            padding: 6px 10px;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 700;
            white-space: nowrap;
        }

        .status-badge.tersedia {
            background: #e6f3e9;
            color: #36744b;
        }

        .status-badge.menipis {
            background: #fff0d9;
            color: #a36a19;
        }

        .status-badge.habis {
            background: #fbe9e5;
            color: #a64f3e;
        }

        .kondisi-badge {
            display: inline-flex;
            align-items: center;
            padding: 6px 10px;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 700;
            white-space: nowrap;
            text-transform: capitalize;
        }

        .kondisi-badge.baik {
            background: #e6f3e9;
            color: #36744b;
        }

        .kondisi-badge.ringan {
            background: #fff0d9;
            color: #a36a19;
        }

        .kondisi-badge.berat {
            background: #fbe9e5;
            color: #a64f3e;
        }

        .keterangan {
            max-width: 180px;
            color: #8e7b6d;
            font-size: 11px;
            line-height: 1.5;
            overflow-wrap: anywhere;
        }

        /* EMPTY */

        .empty-state {
            text-align: center;
            padding: 55px 15px;
            color: #a18e7e;
        }

        .empty-state i {
            width: 40px;
            height: 40px;
            color: #c4a991;
            margin-bottom: 13px;
        }

        .empty-state strong {
            display: block;
            color: #6f5a49;
            font-size: 14px;
            margin-bottom: 7px;
        }

        .empty-state p {
            font-size: 11px;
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
            font-size: 11px;
            color: #9a8778;
        }

        .pagination-links {
            display: flex;
            gap: 6px;
            align-items: center;
        }

        .page-link {
            min-width: 34px;
            height: 34px;
            padding: 0 10px;
            display: flex;
            align-items: center;
            justify-content: center;
            border: 1px solid #e8ddd2;
            border-radius: 8px;
            color: #80604a;
            text-decoration: none;
            font-size: 11px;
            font-weight: 700;
            background: white;
        }

        .page-link.active {
            background: #80604a;
            color: white;
            border-color: #80604a;
        }

        .page-link.disabled {
            opacity: .4;
            pointer-events: none;
        }

        /* RESPONSIVE */

        @media(max-width: 1200px) {
            .stats-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media(max-width: 768px) {
            .main-content {
                margin-left: 220px;
                padding: 22px 17px;
            }

            .page-header {
                align-items: flex-start;
                flex-direction: column;
            }

            .section-card {
                padding: 18px;
            }
        }

        @media(max-width: 520px) {
            .main-content {
                margin-left: 0;
            }

            .stats-grid {
                grid-template-columns: 1fr;
            }

            .filter-form {
                align-items: stretch;
                flex-direction: column;
            }

            .search-box,
            .filter-select {
                width: 100%;
            }

            .section-header {
                align-items: flex-start;
                flex-direction: column;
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
            <h1 class="page-title">Data Alat</h1>

            <p class="page-subtitle">
                Lihat informasi inventaris dan ketersediaan alat laboratorium.
            </p>
        </div>

        <div class="header-label">
            <i data-lucide="package" style="width:14px;height:14px;vertical-align:middle;"></i>
            Inventaris Laboratorium
        </div>

    </div>

    <!-- STATISTIK -->

    <div class="stats-grid">

        <div class="stat-card">

            <div class="stat-top">
                <span class="stat-label">Jenis Alat</span>

                <div class="stat-icon">
                    <i data-lucide="package"></i>
                </div>
            </div>

            <div class="stat-value">
                <?= number_format((int) $statistik['total_alat']) ?>
            </div>

            <div class="stat-description">
                Jumlah jenis alat terdaftar
            </div>

        </div>

        <div class="stat-card">

            <div class="stat-top">
                <span class="stat-label">Total Stok</span>

                <div class="stat-icon">
                    <i data-lucide="boxes"></i>
                </div>
            </div>

            <div class="stat-value">
                <?= number_format((int) $statistik['total_stok']) ?>
            </div>

            <div class="stat-description">
                Jumlah seluruh unit alat
            </div>

        </div>

        <div class="stat-card">

            <div class="stat-top">
                <span class="stat-label">Stok Habis</span>

                <div class="stat-icon">
                    <i data-lucide="package-x"></i>
                </div>
            </div>

            <div class="stat-value">
                <?= number_format((int) $statistik['stok_habis']) ?>
            </div>

            <div class="stat-description">
                Jenis alat dengan stok nol
            </div>

        </div>

        <div class="stat-card">

            <div class="stat-top">
                <span class="stat-label">Alat Bermasalah</span>

                <div class="stat-icon">
                    <i data-lucide="alert-triangle"></i>
                </div>
            </div>

            <div class="stat-value">
                <?= number_format((int) $statistik['alat_rusak']) ?>
            </div>

            <div class="stat-description">
                Alat dengan kondisi selain baik
            </div>

        </div>

    </div>

    <!-- DAFTAR ALAT -->

    <section class="section-card">

        <div class="section-header">

            <div>
                <h2 class="section-title">Daftar Inventaris Alat</h2>

                <p class="section-description">
                    Informasi alat yang tersimpan dalam database.
                </p>
            </div>

            <div class="total-badge">
                <?= number_format($totalData) ?> Data Alat
            </div>

        </div>

        <!-- FILTER -->

        <form method="GET" class="filter-form">

            <div class="search-box">

                <i data-lucide="search"></i>

                <input
                    type="text"
                    name="search"
                    class="search-input"
                    placeholder="Cari kode, nama, barcode, kategori..."
                    value="<?= e($search) ?>"
                >

            </div>

            <select name="kategori" class="filter-select">

                <option value="">Semua Kategori</option>

                <?php foreach ($kategoriList as $kategori): ?>

                    <option
                        value="<?= (int) $kategori['id_kategori'] ?>"
                        <?= $kategoriFilter === (string) $kategori['id_kategori'] ? 'selected' : '' ?>
                    >
                        <?= e($kategori['nama_kategori']) ?>
                    </option>

                <?php endforeach; ?>

            </select>

            <select name="kondisi" class="filter-select">

                <option value="">Semua Kondisi</option>

                <option value="baik" <?= $kondisiFilter === 'baik' ? 'selected' : '' ?>>
                    Baik
                </option>

                <option value="rusak ringan" <?= $kondisiFilter === 'rusak ringan' ? 'selected' : '' ?>>
                    Rusak Ringan
                </option>

                <option value="rusak berat" <?= $kondisiFilter === 'rusak berat' ? 'selected' : '' ?>>
                    Rusak Berat
                </option>

            </select>

            <button type="submit" class="filter-button">
                <i data-lucide="filter"></i>
                Filter
            </button>

            <a href="alat.php" class="reset-button">
                Reset
            </a>

        </form>

        <!-- TABEL -->

        <div class="table-wrapper">

            <table>

                <thead>

                    <tr>
                        <th>No.</th>
                        <th>Kode Alat</th>
                        <th>Nama Alat</th>
                        <th>Kategori</th>
                        <th>Barcode</th>
                        <th>Stok</th>
                        <th>Kondisi</th>
                        <th>Keterangan</th>
                    </tr>

                </thead>

                <tbody>

                    <?php if (count($daftarAlat) > 0): ?>

                        <?php foreach ($daftarAlat as $index => $alat): ?>

                            <?php
                                [$labelStok, $classStok] = statusStok($alat['stok']);
                                $classKondisi = statusKondisi($alat['kondisi']);
                            ?>

                            <tr>

                                <td>
                                    <?= $offset + $index + 1 ?>
                                </td>

                                <td>
                                    <div class="kode-alat">
                                        <?= e($alat['kode_alat']) ?>
                                    </div>
                                </td>

                                <td>
                                    <div class="nama-alat">
                                        <?= e($alat['nama_alat']) ?>
                                    </div>
                                </td>

                                <td>
                                    <div class="kategori-text">
                                        <?= e($alat['nama_kategori'] ?? 'Tidak berkategori') ?>
                                    </div>
                                </td>

                                <td>
                                    <div class="barcode-text">
                                        <?= e($alat['barcode'] ?: 'Belum tersedia') ?>
                                    </div>
                                </td>

                                <td>
                                    <div class="stok-number">
                                        <?= number_format((int) $alat['stok']) ?>
                                    </div>

                                    <span class="status-badge <?= e($classStok) ?>">
                                        <?= e($labelStok) ?>
                                    </span>
                                </td>

                                <td>
                                    <span class="kondisi-badge <?= e($classKondisi) ?>">
                                        <?= e($alat['kondisi']) ?>
                                    </span>
                                </td>

                                <td>
                                    <div class="keterangan">
                                        <?= e($alat['keterangan'] ?: '-') ?>
                                    </div>
                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php else: ?>

                        <tr>

                            <td colspan="8">

                                <div class="empty-state">

                                    <i data-lucide="package-search"></i>

                                    <strong>
                                        <?= ($search !== '' || $kategoriFilter !== '' || $kondisiFilter !== '')
                                            ? 'Data Alat Tidak Ditemukan'
                                            : 'Belum Ada Data Alat' ?>
                                    </strong>

                                    <p>
                                        <?= ($search !== '' || $kategoriFilter !== '' || $kondisiFilter !== '')
                                            ? 'Silakan ubah kata kunci atau filter pencarian.'
                                            : 'Data inventaris alat belum tersedia.' ?>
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
                    <?= min($offset + $batas, $totalData) ?>
                    dari
                    <?= number_format($totalData) ?>
                    data alat

                </div>

                <div class="pagination-links">

                    <a
                        href="<?= e(urlHalamanAlat(max(1, $halaman - 1))) ?>"
                        class="page-link <?= $halaman <= 1 ? 'disabled' : '' ?>"
                    >
                        &laquo;
                    </a>

                    <?php

                    $awal = max(1, $halaman - 2);
                    $akhir = min($totalHalaman, $halaman + 2);

                    for ($i = $awal; $i <= $akhir; $i++):
                    ?>

                        <a
                            href="<?= e(urlHalamanAlat($i)) ?>"
                            class="page-link <?= $i === $halaman ? 'active' : '' ?>"
                        >
                            <?= $i ?>
                        </a>

                    <?php endfor; ?>

                    <a
                        href="<?= e(urlHalamanAlat(min($totalHalaman, $halaman + 1))) ?>"
                        class="page-link <?= $halaman >= $totalHalaman ? 'disabled' : '' ?>"
                    >
                        &raquo;
                    </a>

                </div>

            </div>

        <?php endif; ?>

    </section>

</main>

<script>
    if (typeof lucide !== 'undefined') {
        lucide.createIcons();
    }
</script>

</body>
</html>
