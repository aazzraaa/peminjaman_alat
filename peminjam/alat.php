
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
mysqli_set_charset($conn, "utf8mb4");

// ==========================================
// CEK STATUS AKUN
// ==========================================

$idUser = (int) $_SESSION['id_user'];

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

function rupiahStok($jumlah): string
{
    return number_format((int) $jumlah, 0, ',', '.');
}

// ==========================================
// FILTER PENCARIAN DAN KATEGORI
// ==========================================

$keyword = trim($_GET['keyword'] ?? '');
$idKategori = (int) ($_GET['kategori'] ?? 0);

$kategoriQuery = $conn->query("
    SELECT id_kategori, nama_kategori
    FROM kategori
    ORDER BY nama_kategori ASC
");

$daftarKategori = $kategoriQuery->fetch_all(MYSQLI_ASSOC);

// ==========================================
// QUERY DATA ALAT
// ==========================================

$sql = "
    SELECT
        a.id_alat,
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
    WHERE 1 = 1
";

$types = "";
$params = [];

if ($keyword !== '') {
    $sql .= "
        AND (
            a.nama_alat LIKE ?
            OR a.kode_alat LIKE ?
            OR a.barcode LIKE ?
            OR a.keterangan LIKE ?
            OR k.nama_kategori LIKE ?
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

if ($idKategori > 0) {
    $sql .= " AND a.id_kategori = ?";
    $types .= "i";
    $params[] = $idKategori;
}

$sql .= " ORDER BY a.nama_alat ASC";

$stmt = $conn->prepare($sql);

if (!empty($params)) {
    $stmt->bind_param($types, ...$params);
}

$stmt->execute();
$result = $stmt->get_result();

$dataAlat = $result->fetch_all(MYSQLI_ASSOC);

// ==========================================
// STATISTIK
// ==========================================

$totalAlat = (int) $conn->query("
    SELECT COUNT(*) AS total
    FROM alat
")->fetch_assoc()['total'];

$totalTersedia = (int) $conn->query("
    SELECT COUNT(*) AS total
    FROM alat
    WHERE stok > 0 AND kondisi = 'baik'
")->fetch_assoc()['total'];

$totalStok = (int) $conn->query("
    SELECT COALESCE(SUM(stok), 0) AS total
    FROM alat
")->fetch_assoc()['total'];

?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Data Alat | Peminjaman Alat</title>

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
            color: #35251e;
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
            padding: 9px 14px;
            border-radius: 30px;
            font-size: 11px;
            font-weight: 700;
            white-space: nowrap;
        }

        /* STATISTIK */

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 18px;
            margin-bottom: 28px;
        }

        .stat-card {
            background: #fffdf9;
            border: 1px solid #eee5db;
            border-radius: 16px;
            padding: 22px;
            display: flex;
            align-items: center;
            gap: 16px;
            box-shadow: 0 4px 15px rgba(53, 37, 30, 0.035);
        }

        .stat-icon {
            width: 49px;
            height: 49px;
            border-radius: 14px;
            background: #f0e5d9;
            color: #76513c;
            display: flex;
            justify-content: center;
            align-items: center;
            font-size: 19px;
            flex-shrink: 0;
        }

        .stat-info small {
            display: block;
            color: #a09287;
            font-size: 11px;
            margin-bottom: 5px;
        }

        .stat-info h3 {
            font-size: 23px;
            font-weight: 800;
        }

        /* KONTEN */

        .content-card {
            background: #fffdf9;
            border: 1px solid #eee5db;
            border-radius: 18px;
            padding: 25px;
            box-shadow: 0 4px 15px rgba(53, 37, 30, 0.035);
        }

        .content-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            margin-bottom: 22px;
        }

        .content-heading h2 {
            font-family: 'Playfair Display', serif;
            font-size: 21px;
        }

        .content-heading p {
            font-size: 12px;
            color: #a09287;
            margin-top: 5px;
        }

        .total-badge {
            background: #f0e5d9;
            color: #76513c;
            padding: 8px 13px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 700;
            white-space: nowrap;
        }

        /* FILTER */

        .filter-form {
            display: flex;
            gap: 12px;
            margin-bottom: 22px;
        }

        .search-box {
            position: relative;
            flex: 1;
        }

        .search-box i {
            position: absolute;
            left: 15px;
            top: 50%;
            transform: translateY(-50%);
            color: #a09287;
            font-size: 13px;
        }

        .search-box input {
            width: 100%;
            height: 45px;
            padding: 0 15px 0 42px;
            border: 1px solid #e9dfd4;
            border-radius: 10px;
            outline: none;
            font-family: inherit;
            font-size: 12px;
            background: #fff;
            color: #35251e;
        }

        .search-box input:focus,
        .filter-form select:focus {
            border-color: #94715a;
        }

        .filter-form select {
            height: 45px;
            min-width: 175px;
            padding: 0 13px;
            border: 1px solid #e9dfd4;
            border-radius: 10px;
            outline: none;
            background: #fff;
            color: #655448;
            font-family: inherit;
            font-size: 12px;
        }

        .btn-search {
            height: 45px;
            padding: 0 19px;
            border: none;
            border-radius: 10px;
            background: #76513c;
            color: white;
            font-family: inherit;
            font-size: 12px;
            font-weight: 700;
            cursor: pointer;
        }

        .btn-search:hover {
            background: #5e3e2d;
        }

        .btn-reset {
            height: 45px;
            padding: 0 15px;
            display: flex;
            align-items: center;
            text-decoration: none;
            border: 1px solid #e9dfd4;
            border-radius: 10px;
            color: #76513c;
            font-size: 12px;
            font-weight: 600;
        }

        /* TABEL */

        .table-wrapper {
            width: 100%;
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 760px;
        }

        thead {
            background: #f8f3ed;
        }

        th {
            text-align: left;
            padding: 14px 13px;
            font-size: 10px;
            text-transform: uppercase;
            letter-spacing: .5px;
            color: #927d6d;
            font-weight: 800;
            white-space: nowrap;
        }

        td {
            padding: 16px 13px;
            border-bottom: 1px solid #f0e9e1;
            font-size: 12px;
            color: #655448;
            vertical-align: middle;
        }

        tbody tr:hover {
            background: #fdfaf6;
        }

        .alat-name {
            color: #35251e;
            font-weight: 700;
            font-size: 12px;
        }

        .alat-code {
            display: block;
            color: #a09287;
            font-size: 10px;
            margin-top: 5px;
        }

        .category-badge {
            display: inline-block;
            padding: 6px 10px;
            background: #f2e9df;
            color: #76513c;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 700;
        }

        .stock {
            font-weight: 800;
            color: #35251e;
        }

        .condition {
            display: inline-block;
            padding: 6px 10px;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 700;
            white-space: nowrap;
        }

        .condition.baik {
            background: #e5f1e6;
            color: #397345;
        }

        .condition.rusak-ringan {
            background: #fff0d8;
            color: #a36a18;
        }

        .condition.rusak-berat {
            background: #f9e3e0;
            color: #ad4940;
        }

        .availability {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-size: 10px;
            font-weight: 700;
            white-space: nowrap;
        }

        .availability.available {
            color: #397345;
        }

        .availability.unavailable {
            color: #ad4940;
        }

        .availability i {
            font-size: 7px;
        }

        .empty-state {
            text-align: center;
            padding: 55px 20px;
        }

        .empty-icon {
            width: 65px;
            height: 65px;
            border-radius: 20px;
            margin: 0 auto 15px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #f2e9df;
            color: #94715a;
            font-size: 24px;
        }

        .empty-state h3 {
            font-family: 'Playfair Display', serif;
            font-size: 19px;
            margin-bottom: 7px;
        }

        .empty-state p {
            color: #a09287;
            font-size: 12px;
        }

        .info-note {
            display: flex;
            gap: 12px;
            align-items: flex-start;
            background: #f7f0e7;
            border: 1px solid #eadccc;
            border-radius: 12px;
            padding: 15px 17px;
            margin-top: 20px;
        }

        .info-note i {
            color: #94715a;
            margin-top: 2px;
        }

        .info-note p {
            color: #806b5b;
            font-size: 11px;
            line-height: 1.7;
        }

        @media (max-width: 1000px) {
            .main-content {
                padding: 25px;
            }
        }

        @media (max-width: 768px) {
            .main-content {
                margin-left: 220px;
                padding: 20px;
            }

            .stats-grid {
                grid-template-columns: 1fr;
                gap: 12px;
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

            .filter-form {
                flex-direction: column;
            }

            .filter-form select {
                width: 100%;
            }

            .btn-search,
            .btn-reset {
                justify-content: center;
            }

            .content-card {
                padding: 17px;
            }

            .content-heading {
                align-items: flex-start;
            }
        }
    </style>
</head>

<body>

<?php include __DIR__ . '/sidebar.php'; ?>

<main class="main-content">

    <div class="page-header">
        <div>
            <h1>Data Alat</h1>
            <p>Lihat koleksi dan ketersediaan alat laboratorium sekolah.</p>
        </div>

        <div class="header-label">
            <i class="fa-solid fa-box-open"></i>
            KATALOG ALAT LABORATORIUM
        </div>
    </div>

    <!-- STATISTIK -->

    <div class="stats-grid">

        <div class="stat-card">
            <div class="stat-icon">
                <i class="fa-solid fa-boxes-stacked"></i>
            </div>

            <div class="stat-info">
                <small>Jenis Alat</small>
                <h3><?= rupiahStok($totalAlat) ?></h3>
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-icon">
                <i class="fa-solid fa-circle-check"></i>
            </div>

            <div class="stat-info">
                <small>Jenis Alat Tersedia</small>
                <h3><?= rupiahStok($totalTersedia) ?></h3>
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-icon">
                <i class="fa-solid fa-cubes"></i>
            </div>

            <div class="stat-info">
                <small>Total Stok Alat</small>
                <h3><?= rupiahStok($totalStok) ?></h3>
            </div>
        </div>

    </div>

    <!-- DAFTAR ALAT -->

    <section class="content-card">

        <div class="content-heading">
            <div>
                <h2>Koleksi Alat Laboratorium</h2>
                <p>Daftar alat yang tercatat dalam sistem peminjaman.</p>
            </div>

            <div class="total-badge">
                <?= count($dataAlat) ?> DATA DITEMUKAN
            </div>
        </div>

        <!-- FILTER -->

        <form method="GET" class="filter-form">

            <div class="search-box">
                <i class="fa-solid fa-magnifying-glass"></i>

                <input
                    type="text"
                    name="keyword"
                    placeholder="Cari nama alat, kode, barcode..."
                    value="<?= e($keyword) ?>"
                >
            </div>

            <select name="kategori">
                <option value="0">Semua Kategori</option>

                <?php foreach ($daftarKategori as $kategori): ?>
                    <option
                        value="<?= (int) $kategori['id_kategori'] ?>"
                        <?= $idKategori === (int) $kategori['id_kategori'] ? 'selected' : '' ?>
                    >
                        <?= e($kategori['nama_kategori']) ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <button type="submit" class="btn-search">
                <i class="fa-solid fa-filter"></i>
                Filter
            </button>

            <a href="alat.php" class="btn-reset">
                Reset
            </a>

        </form>

        <!-- TABEL ALAT -->

        <div class="table-wrapper">

            <?php if (count($dataAlat) > 0): ?>

                <table>
                    <thead>
                        <tr>
                            <th>No.</th>
                            <th>Nama Alat</th>
                            <th>Kategori</th>
                            <th>Stok</th>
                            <th>Kondisi</th>
                            <th>Ketersediaan</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php $no = 1; ?>

                    <?php foreach ($dataAlat as $alat): ?>

                        <?php
                            $kondisi = strtolower($alat['kondisi'] ?? '');
                            $classKondisi = str_replace(' ', '-', $kondisi);

                            $tersedia = (
                                (int) $alat['stok'] > 0 &&
                                $kondisi === 'baik'
                            );
                        ?>

                        <tr>

                            <td><?= $no++ ?></td>

                            <td>
                                <div class="alat-name">
                                    <?= e($alat['nama_alat']) ?>
                                </div>

                                <span class="alat-code">
                                    <?= e($alat['kode_alat']) ?>
                                </span>
                            </td>

                            <td>
                                <span class="category-badge">
                                    <?= e($alat['nama_kategori'] ?? 'Tanpa kategori') ?>
                                </span>
                            </td>

                            <td>
                                <span class="stock">
                                    <?= rupiahStok($alat['stok']) ?> unit
                                </span>
                            </td>

                            <td>
                                <span class="condition <?= e($classKondisi) ?>">
                                    <?= e(ucwords($alat['kondisi'])) ?>
                                </span>
                            </td>

                            <td>
                                <?php if ($tersedia): ?>

                                    <span class="availability available">
                                        <i class="fa-solid fa-circle"></i>
                                        Tersedia
                                    </span>

                                <?php else: ?>

                                    <span class="availability unavailable">
                                        <i class="fa-solid fa-circle"></i>
                                        Tidak tersedia
                                    </span>

                                <?php endif; ?>
                            </td>

                        </tr>

                    <?php endforeach; ?>

                    </tbody>
                </table>

            <?php else: ?>

                <div class="empty-state">

                    <div class="empty-icon">
                        <i class="fa-solid fa-box-open"></i>
                    </div>

                    <h3>Alat Tidak Ditemukan</h3>

                    <p>
                        Tidak ada data alat yang sesuai dengan pencarian atau kategori tersebut.
                    </p>

                </div>

            <?php endif; ?>

        </div>

        <div class="info-note">
            <i class="fa-solid fa-circle-info"></i>

            <p>
                <strong>Informasi:</strong>
                Alat dengan kondisi baik dan stok lebih dari 0 dapat diajukan untuk peminjaman.
                Ketersediaan akhir tetap mengikuti persetujuan petugas dan stok saat pengajuan diproses.
            </p>
        </div>

    </section>

</main>

</body>
</html>
