
<?php
session_start();

require_once __DIR__ . '/../config/koneksi.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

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

$userId = (int) $_SESSION['id_user'];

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

    if (!$timestamp) {
        return '-';
    }

    return date('d', $timestamp) . ' ' .
        $bulan[(int)date('n', $timestamp)] . ' ' .
        date('Y', $timestamp);
}

function waktuIndonesia($tanggal): string
{
    if (empty($tanggal)) {
        return '-';
    }

    $timestamp = strtotime($tanggal);

    if (!$timestamp) {
        return '-';
    }

    return date('H:i', $timestamp);
}

// ==========================================
// FILTER PENCARIAN
// ==========================================
$keyword = trim($_GET['keyword'] ?? '');
$tanggalMulai = trim($_GET['tanggal_mulai'] ?? '');
$tanggalSelesai = trim($_GET['tanggal_selesai'] ?? '');

function validasiTanggal($tanggal): bool
{
    if ($tanggal === '') {
        return true;
    }

    $date = DateTime::createFromFormat('Y-m-d', $tanggal);

    return $date && $date->format('Y-m-d') === $tanggal;
}

if (!validasiTanggal($tanggalMulai)) {
    $tanggalMulai = '';
}

if (!validasiTanggal($tanggalSelesai)) {
    $tanggalSelesai = '';
}

if (
    $tanggalMulai !== '' &&
    $tanggalSelesai !== '' &&
    $tanggalMulai > $tanggalSelesai
) {
    $tanggalMulai = '';
    $tanggalSelesai = '';
}

// ==========================================
// KONDISI QUERY
// ==========================================
$where = " WHERE l.id_user = ? ";

$params = [$userId];

if ($keyword !== '') {
    $where .= " AND (
        l.aktivitas LIKE ?
        OR l.keterangan LIKE ?
    ) ";

    $search = '%' . $keyword . '%';

    $params[] = $search;
    $params[] = $search;
}

if ($tanggalMulai !== '') {
    $where .= " AND DATE(l.waktu) >= ? ";
    $params[] = $tanggalMulai;
}

if ($tanggalSelesai !== '') {
    $where .= " AND DATE(l.waktu) <= ? ";
    $params[] = $tanggalSelesai;
}

// ==========================================
// STATISTIK AKTIVITAS PETUGAS
// ==========================================
$stmtStatistik = $conn->prepare("
    SELECT
        COUNT(*) AS total_aktivitas,

        SUM(
            CASE
                WHEN DATE(waktu) = CURDATE()
                THEN 1
                ELSE 0
            END
        ) AS aktivitas_hari_ini,

        SUM(
            CASE
                WHEN YEARWEEK(waktu, 1) = YEARWEEK(CURDATE(), 1)
                THEN 1
                ELSE 0
            END
        ) AS aktivitas_minggu_ini

    FROM log_aktivitas

    WHERE id_user = ?
");

$stmtStatistik->bind_param("i", $userId);
$stmtStatistik->execute();

$statistik = $stmtStatistik->get_result()->fetch_assoc();

$stmtStatistik->close();

$totalAktivitas = (int)($statistik['total_aktivitas'] ?? 0);
$aktivitasHariIni = (int)($statistik['aktivitas_hari_ini'] ?? 0);
$aktivitasMingguIni = (int)($statistik['aktivitas_minggu_ini'] ?? 0);

// ==========================================
// PAGINATION
// ==========================================
$perHalaman = 10;

$halaman = filter_input(INPUT_GET, 'halaman', FILTER_VALIDATE_INT);

if (!$halaman || $halaman < 1) {
    $halaman = 1;
}

// Hitung total data sesuai filter
$sqlCount = "
    SELECT COUNT(*) AS total
    FROM log_aktivitas l
    $where
";

$stmtCount = $conn->prepare($sqlCount);
$stmtCount->execute($params);

$totalData = (int)$stmtCount->get_result()->fetch_assoc()['total'];

$stmtCount->close();

$totalHalaman = max(1, (int)ceil($totalData / $perHalaman));

if ($halaman > $totalHalaman) {
    $halaman = $totalHalaman;
}

$offset = ($halaman - 1) * $perHalaman;

// ==========================================
// AMBIL DATA LOG AKTIVITAS
// ==========================================
$sqlLog = "
    SELECT
        l.id_log,
        l.id_user,
        l.aktivitas,
        l.keterangan,
        l.waktu,

        u.nama_lengkap,
        u.username,
        u.role

    FROM log_aktivitas l

    LEFT JOIN users u
        ON l.id_user = u.id_user

    $where

    ORDER BY l.waktu DESC, l.id_log DESC

    LIMIT $perHalaman OFFSET $offset
";

$stmtLog = $conn->prepare($sqlLog);
$stmtLog->execute($params);

$resultLog = $stmtLog->get_result();

$daftarLog = [];

while ($row = $resultLog->fetch_assoc()) {
    $daftarLog[] = $row;
}

$stmtLog->close();

// ==========================================
// URL PAGINATION
// ==========================================
function urlHalaman($nomor)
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

    <title>Log Aktivitas | Petugas</title>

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

        /* HEADER */

        .page-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            flex-wrap: wrap;
            margin-bottom: 28px;
        }

        .page-header h1 {
            font-family: 'Playfair Display', serif;
            font-size: 27px;
            margin: 0 0 7px;
        }

        .page-header p {
            color: #927b69;
            font-size: 13px;
            margin: 0;
        }

        /* STATISTIK */

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 17px;
            margin-bottom: 24px;
        }

        .stat-card {
            background: #fffdf9;
            border: 1px solid #eee3d8;
            border-radius: 14px;
            padding: 20px;
            display: flex;
            align-items: center;
            gap: 15px;
            box-shadow: 0 5px 20px rgba(70, 45, 30, .03);
        }

        .stat-icon {
            width: 45px;
            height: 45px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }

        .stat-icon i {
            width: 21px;
            height: 21px;
        }

        .icon-brown {
            background: #f1e5d9;
            color: #76513c;
        }

        .icon-green {
            background: #e3f1e5;
            color: #438052;
        }

        .icon-blue {
            background: #e6eaf5;
            color: #526a9d;
        }

        .stat-info span {
            color: #927b69;
            font-size: 11px;
            display: block;
            margin-bottom: 5px;
        }

        .stat-info strong {
            font-size: 23px;
            font-weight: 800;
            color: #493326;
        }

        /* CONTENT */

        .content-card {
            background: #fffdf9;
            border: 1px solid #eee3d8;
            border-radius: 15px;
            padding: 23px;
            box-shadow: 0 5px 20px rgba(70, 45, 30, .04);
        }

        .card-heading {
            margin-bottom: 20px;
        }

        .card-heading h2 {
            font-family: 'Playfair Display', serif;
            font-size: 20px;
            margin: 0 0 6px;
        }

        .card-heading p {
            color: #927b69;
            font-size: 12px;
            margin: 0;
        }

        /* FILTER */

        .filter-form {
            display: grid;
            grid-template-columns: 1.5fr 1fr 1fr auto auto;
            gap: 10px;
            align-items: end;
            margin-bottom: 22px;
        }

        .form-group label {
            display: block;
            font-size: 11px;
            font-weight: 700;
            color: #76513c;
            margin-bottom: 7px;
        }

        .form-control {
            width: 100%;
            height: 41px;
            border: 1px solid #e7dbce;
            border-radius: 8px;
            padding: 0 12px;
            background: #fffdf9;
            color: #493326;
            font-family: inherit;
            font-size: 11px;
            outline: none;
        }

        .form-control:focus {
            border-color: #a77c5b;
            box-shadow: 0 0 0 3px rgba(167, 124, 91, .1);
        }

        .btn {
            height: 41px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 7px;
            padding: 0 15px;
            border: none;
            border-radius: 8px;
            text-decoration: none;
            font-family: inherit;
            font-size: 11px;
            font-weight: 700;
            cursor: pointer;
            transition: .2s;
            white-space: nowrap;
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
            background: #543727;
        }

        .btn-light {
            background: #e9ded1;
            color: #62442f;
        }

        .btn-light:hover {
            background: #ddcbb9;
        }

        /* TABLE */

        .table-wrapper {
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 750px;
        }

        th {
            text-align: left;
            padding: 14px 12px;
            background: #f5eee6;
            color: #76513c;
            font-size: 10px;
            text-transform: uppercase;
            letter-spacing: .5px;
        }

        td {
            padding: 15px 12px;
            border-bottom: 1px solid #f0e8df;
            font-size: 11px;
            vertical-align: top;
        }

        tbody tr:hover {
            background: #fdfaf6;
        }

        .activity-name {
            font-weight: 800;
            color: #62442f;
            margin-bottom: 5px;
        }

        .activity-description {
            color: #927b69;
            font-size: 10px;
            line-height: 1.6;
            max-width: 350px;
            overflow-wrap: anywhere;
        }

        .date-text {
            font-weight: 700;
            color: #62442f;
            white-space: nowrap;
        }

        .time-text {
            color: #927b69;
            font-size: 10px;
            margin-top: 4px;
        }

        .log-id {
            color: #927b69;
            font-weight: 700;
        }

        /* EMPTY STATE */

        .empty-state {
            text-align: center;
            padding: 45px 20px;
            color: #927b69;
        }

        .empty-state i {
            width: 38px;
            height: 38px;
            margin-bottom: 12px;
            color: #b69b83;
        }

        .empty-state strong {
            display: block;
            color: #62442f;
            font-size: 13px;
            margin-bottom: 6px;
        }

        .empty-state p {
            font-size: 11px;
            margin: 0;
        }

        /* PAGINATION */

        .table-footer {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            flex-wrap: wrap;
            margin-top: 20px;
        }

        .pagination-info {
            color: #927b69;
            font-size: 11px;
        }

        .pagination {
            display: flex;
            align-items: center;
            gap: 5px;
        }

        .page-link {
            min-width: 32px;
            height: 32px;
            padding: 0 9px;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 7px;
            background: #f5eee6;
            color: #76513c;
            text-decoration: none;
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

        .page-link i {
            width: 14px;
            height: 14px;
        }

        /* INFO */

        .info-box {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            padding: 13px 15px;
            margin-top: 18px;
            border-radius: 9px;
            background: #f4eee6;
            color: #76513c;
            font-size: 11px;
            line-height: 1.6;
        }

        .info-box i {
            width: 17px;
            height: 17px;
            flex-shrink: 0;
        }

        /* RESPONSIVE */

        @media(max-width: 1100px) {
            .filter-form {
                grid-template-columns: 1fr 1fr;
            }
        }

        @media(max-width: 900px) {
            .stats-grid {
                grid-template-columns: 1fr;
            }
        }

        @media(max-width: 768px) {
            .main-content {
                margin-left: 220px;
                padding: 20px 14px;
            }
        }

        @media(max-width: 520px) {
            .main-content {
                margin-left: 0;
                padding: 20px 13px;
            }

            .filter-form {
                grid-template-columns: 1fr;
            }

            .content-card {
                padding: 16px;
            }

            .table-footer {
                align-items: flex-start;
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
            <h1>Log Aktivitas</h1>

            <p>
                Riwayat aktivitas yang telah kamu lakukan di sistem peminjaman alat.
            </p>
        </div>

    </div>

    <!-- STATISTIK -->
    <div class="stats-grid">

        <div class="stat-card">

            <div class="stat-icon icon-brown">
                <i data-lucide="activity"></i>
            </div>

            <div class="stat-info">
                <span>Total Aktivitas</span>
                <strong><?= number_format($totalAktivitas) ?></strong>
            </div>

        </div>

        <div class="stat-card">

            <div class="stat-icon icon-green">
                <i data-lucide="calendar-check"></i>
            </div>

            <div class="stat-info">
                <span>Aktivitas Hari Ini</span>
                <strong><?= number_format($aktivitasHariIni) ?></strong>
            </div>

        </div>

        <div class="stat-card">

            <div class="stat-icon icon-blue">
                <i data-lucide="calendar-days"></i>
            </div>

            <div class="stat-info">
                <span>Aktivitas Minggu Ini</span>
                <strong><?= number_format($aktivitasMingguIni) ?></strong>
            </div>

        </div>

    </div>

    <!-- TABEL LOG -->
    <div class="content-card">

        <div class="card-heading">

            <h2>Riwayat Aktivitas Saya</h2>

            <p>
                Daftar tindakan yang tercatat selama menggunakan sistem.
            </p>

        </div>

        <!-- FILTER -->
        <form method="GET" class="filter-form">

            <div class="form-group">

                <label for="keyword">Cari Aktivitas</label>

                <input
                    type="text"
                    name="keyword"
                    id="keyword"
                    class="form-control"
                    placeholder="Cari nama aktivitas atau keterangan..."
                    value="<?= e($keyword) ?>"
                >

            </div>

            <div class="form-group">

                <label for="tanggal_mulai">Dari Tanggal</label>

                <input
                    type="date"
                    name="tanggal_mulai"
                    id="tanggal_mulai"
                    class="form-control"
                    value="<?= e($tanggalMulai) ?>"
                >

            </div>

            <div class="form-group">

                <label for="tanggal_selesai">Sampai Tanggal</label>

                <input
                    type="date"
                    name="tanggal_selesai"
                    id="tanggal_selesai"
                    class="form-control"
                    value="<?= e($tanggalSelesai) ?>"
                >

            </div>

            <button type="submit" class="btn btn-primary">
                <i data-lucide="search"></i>
                Cari
            </button>

            <a href="log_aktivitas.php" class="btn btn-light">
                <i data-lucide="rotate-ccw"></i>
                Reset
            </a>

        </form>

        <!-- TABEL -->
        <div class="table-wrapper">

            <table>

                <thead>
                    <tr>
                        <th>No.</th>
                        <th>ID Log</th>
                        <th>Aktivitas</th>
                        <th>Keterangan</th>
                        <th>Waktu</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (!empty($daftarLog)): ?>

                    <?php foreach ($daftarLog as $index => $log): ?>

                        <tr>

                            <td>
                                <?= $offset + $index + 1 ?>
                            </td>

                            <td>
                                <span class="log-id">
                                    #<?= (int)$log['id_log'] ?>
                                </span>
                            </td>

                            <td>
                                <div class="activity-name">
                                    <?= e($log['aktivitas']) ?>
                                </div>
                            </td>

                            <td>
                                <div class="activity-description">
                                    <?= e($log['keterangan'] ?: '-') ?>
                                </div>
                            </td>

                            <td>

                                <div class="date-text">
                                    <?= tanggalIndonesia($log['waktu']) ?>
                                </div>

                                <div class="time-text">
                                    <?= waktuIndonesia($log['waktu']) ?> WIB
                                </div>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php else: ?>

                    <tr>
                        <td colspan="5">

                            <div class="empty-state">

                                <i data-lucide="clipboard-list"></i>

                                <strong>
                                    Tidak Ada Aktivitas
                                </strong>

                                <p>
                                    Belum ada catatan aktivitas yang sesuai dengan pencarian.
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

            <div class="table-footer">

                <div class="pagination-info">

                    Menampilkan
                    <?= $offset + 1 ?>
                    -
                    <?= min($offset + $perHalaman, $totalData) ?>

                    dari
                    <?= number_format($totalData) ?>
                    aktivitas

                </div>

                <div class="pagination">

                    <a
                        href="<?= e(urlHalaman(max(1, $halaman - 1))) ?>"
                        class="page-link <?= $halaman <= 1 ? 'disabled' : '' ?>"
                    >
                        <i data-lucide="chevron-left"></i>
                    </a>

                    <?php
                    $mulai = max(1, $halaman - 2);
                    $akhir = min($totalHalaman, $halaman + 2);
                    ?>

                    <?php for ($i = $mulai; $i <= $akhir; $i++): ?>

                        <a
                            href="<?= e(urlHalaman($i)) ?>"
                            class="page-link <?= $i === $halaman ? 'active' : '' ?>"
                        >
                            <?= $i ?>
                        </a>

                    <?php endfor; ?>

                    <a
                        href="<?= e(urlHalaman(min($totalHalaman, $halaman + 1))) ?>"
                        class="page-link <?= $halaman >= $totalHalaman ? 'disabled' : '' ?>"
                    >
                        <i data-lucide="chevron-right"></i>
                    </a>

                </div>

            </div>

        <?php endif; ?>

        <!-- INFORMASI -->
        <div class="info-box">

            <i data-lucide="info"></i>

            <div>
                Halaman ini hanya menampilkan aktivitas yang tercatat atas akun petugas yang sedang login.
                Setiap aktivitas baru akan muncul setelah proses terkait berhasil menyimpan log ke database.
            </div>

        </div>

    </div>

</main>

<script>
    if (typeof lucide !== 'undefined') {
        lucide.createIcons();
    }
</script>

</body>
</html>
