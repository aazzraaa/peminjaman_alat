
<?php
session_start();

require_once __DIR__ . '/../config/koneksi.php';

// ==========================================
// PROTEKSI ADMIN
// ==========================================

$userId = (int) ($_SESSION['user_id'] ?? $_SESSION['id_user'] ?? 0);
$role = $_SESSION['role'] ?? '';

if ($userId <= 0 || $role !== 'admin') {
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
$filterAktivitas = trim($_GET['aktivitas'] ?? '');

$halaman = max(1, (int) ($_GET['halaman'] ?? 1));
$batas = 10;
$offset = ($halaman - 1) * $batas;

// ==========================================
// STATISTIK
// ==========================================

$statistik = [
    'total' => 0,
    'hari_ini' => 0,
    'pengguna' => 0
];

$queryStatistik = $conn->query("
    SELECT
        COUNT(*) AS total,
        SUM(DATE(waktu) = CURDATE()) AS hari_ini,
        COUNT(DISTINCT id_user) AS pengguna
    FROM log_aktivitas
");

if ($queryStatistik) {
    $statistik = $queryStatistik->fetch_assoc();
}

// ==========================================
// DAFTAR JENIS AKTIVITAS
// ==========================================

$daftarAktivitas = [];

$queryAktivitas = $conn->query("
    SELECT DISTINCT aktivitas
    FROM log_aktivitas
    WHERE aktivitas IS NOT NULL
      AND aktivitas != ''
    ORDER BY aktivitas ASC
");

if ($queryAktivitas) {
    while ($row = $queryAktivitas->fetch_assoc()) {
        $daftarAktivitas[] = $row['aktivitas'];
    }
}

// ==========================================
// KONDISI FILTER
// ==========================================

$where = [];
$params = [];
$types = '';

if ($search !== '') {
    $where[] = "(
        u.nama_lengkap LIKE ?
        OR u.username LIKE ?
        OR l.aktivitas LIKE ?
        OR l.keterangan LIKE ?
    )";

    $keyword = '%' . $search . '%';

    $params[] = $keyword;
    $params[] = $keyword;
    $params[] = $keyword;
    $params[] = $keyword;

    $types .= 'ssss';
}

if ($filterAktivitas !== '') {
    $where[] = "l.aktivitas = ?";
    $params[] = $filterAktivitas;
    $types .= 's';
}

$whereSQL = count($where) > 0
    ? 'WHERE ' . implode(' AND ', $where)
    : '';

// ==========================================
// TOTAL DATA SESUAI FILTER
// ==========================================

$sqlCount = "
    SELECT COUNT(*) AS total
    FROM log_aktivitas l
    LEFT JOIN users u ON l.id_user = u.id_user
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

    $whereSQL

    ORDER BY l.waktu DESC, l.id_log DESC

    LIMIT ? OFFSET ?
";

$stmtLog = $conn->prepare($sqlLog);

$paramsLog = $params;
$typesLog = $types . 'ii';

$paramsLog[] = $batas;
$paramsLog[] = $offset;

$stmtLog->bind_param($typesLog, ...$paramsLog);

$stmtLog->execute();

$resultLog = $stmtLog->get_result();

$logs = [];

while ($row = $resultLog->fetch_assoc()) {
    $logs[] = $row;
}

$stmtLog->close();

// ==========================================
// LABEL DAN IKON AKTIVITAS
// ==========================================

function aktivitasIcon($aktivitas)
{
    $text = strtolower($aktivitas);

    if (strpos($text, 'login') !== false) {
        return 'log-in';
    }

    if (strpos($text, 'logout') !== false) {
        return 'log-out';
    }

    if (strpos($text, 'tambah') !== false || strpos($text, 'buat') !== false) {
        return 'plus-circle';
    }

    if (strpos($text, 'edit') !== false || strpos($text, 'ubah') !== false || strpos($text, 'update') !== false) {
        return 'pencil';
    }

    if (strpos($text, 'hapus') !== false || strpos($text, 'delete') !== false) {
        return 'trash-2';
    }

    if (strpos($text, 'pinjam') !== false) {
        return 'clipboard-list';
    }

    if (strpos($text, 'kembali') !== false) {
        return 'package-check';
    }

    if (strpos($text, 'scan') !== false) {
        return 'scan-barcode';
    }

    if (strpos($text, 'denda') !== false || strpos($text, 'bayar') !== false) {
        return 'wallet';
    }

    if (strpos($text, 'cetak') !== false) {
        return 'printer';
    }

    return 'activity';
}

function aktivitasWarna($aktivitas)
{
    $text = strtolower($aktivitas);

    if (strpos($text, 'hapus') !== false || strpos($text, 'tolak') !== false) {
        return 'red';
    }

    if (strpos($text, 'tambah') !== false || strpos($text, 'setujui') !== false) {
        return 'green';
    }

    if (strpos($text, 'login') !== false || strpos($text, 'scan') !== false) {
        return 'blue';
    }

    if (strpos($text, 'denda') !== false || strpos($text, 'bayar') !== false) {
        return 'orange';
    }

    return 'brown';
}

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

    <title>Log Aktivitas | Laboratory</title>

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
            margin-left: 265px;
            min-height: 100vh;
            padding: 35px;
        }

        /* HEADER */

        .page-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 20px;
            margin-bottom: 30px;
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

        .date-label {
            padding: 12px 16px;
            border: 1px solid #e9dfd4;
            background: white;
            color: #80604a;
            border-radius: 11px;
            font-size: 12px;
            font-weight: 700;
            white-space: nowrap;
        }

        /* STATISTIK */

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 18px;
            margin-bottom: 27px;
        }

        .stat-card {
            background: white;
            border: 1px solid #eee5dc;
            border-radius: 16px;
            padding: 22px;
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
            font-size: 12px;
            font-weight: 600;
        }

        .stat-icon {
            width: 43px;
            height: 43px;
            border-radius: 12px;
            background: #f3e8dc;
            color: #80604a;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .stat-icon i {
            width: 21px;
            height: 21px;
        }

        .stat-value {
            font-size: 27px;
            font-weight: 800;
            color: #35251e;
        }

        .stat-description {
            margin-top: 6px;
            color: #aa9a8c;
            font-size: 11px;
        }

        /* SECTION */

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
            gap: 11px;
            margin-bottom: 22px;
            flex-wrap: wrap;
        }

        .search-box {
            flex: 1;
            min-width: 220px;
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

        .search-input:focus,
        .filter-select:focus {
            border-color: #a47b59;
        }

        .filter-select {
            height: 43px;
            min-width: 175px;
            padding: 0 12px;
            border: 1px solid #e8ddd2;
            border-radius: 9px;
            background: white;
            color: #624b3b;
            font-family: inherit;
            font-size: 12px;
            outline: none;
        }

        .filter-button {
            height: 43px;
            padding: 0 17px;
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
            min-width: 780px;
        }

        th {
            background: #f8f4ef;
            color: #8b7564;
            font-size: 10px;
            text-transform: uppercase;
            letter-spacing: 1px;
            text-align: left;
            padding: 15px 14px;
            white-space: nowrap;
        }

        td {
            padding: 16px 14px;
            border-bottom: 1px solid #f0e9e2;
            font-size: 12px;
            color: #59473a;
            vertical-align: middle;
        }

        tbody tr:hover {
            background: #fcfaf7;
        }

        .activity-user {
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .user-avatar {
            width: 36px;
            height: 36px;
            flex-shrink: 0;
            border-radius: 11px;
            background: #f3e8dc;
            color: #80604a;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 12px;
            font-weight: 800;
        }

        .user-avatar i {
            width: 17px;
            height: 17px;
        }

        .user-name {
            font-size: 12px;
            font-weight: 700;
            color: #493529;
        }

        .user-role {
            color: #a18e7e;
            font-size: 10px;
            margin-top: 4px;
            text-transform: capitalize;
        }

        .activity-info {
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .activity-icon {
            width: 34px;
            height: 34px;
            flex-shrink: 0;
            border-radius: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .activity-icon i {
            width: 16px;
            height: 16px;
        }

        .activity-icon.green {
            background: #e6f3e9;
            color: #36744b;
        }

        .activity-icon.red {
            background: #fbe9e5;
            color: #a64f3e;
        }

        .activity-icon.blue {
            background: #e8effa;
            color: #5275a5;
        }

        .activity-icon.orange {
            background: #fff0d9;
            color: #a36a19;
        }

        .activity-icon.brown {
            background: #f3e8dc;
            color: #80604a;
        }

        .activity-name {
            font-weight: 700;
            color: #493529;
            font-size: 12px;
        }

        .description-text {
            color: #806f61;
            font-size: 11px;
            line-height: 1.6;
            max-width: 300px;
            overflow-wrap: anywhere;
        }

        .time-main {
            color: #59473a;
            font-size: 11px;
            font-weight: 700;
            white-space: nowrap;
        }

        .time-sub {
            color: #a18e7e;
            font-size: 10px;
            margin-top: 5px;
            white-space: nowrap;
        }

        .id-label {
            color: #a18e7e;
            font-size: 11px;
            font-weight: 700;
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

        @media(max-width:1050px) {
            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
            }
        }

        @media(max-width:768px) {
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

        @media(max-width:520px) {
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
            <h1 class="page-title">Log Aktivitas</h1>

            <p class="page-subtitle">
                Pantau dan telusuri seluruh aktivitas pengguna dalam sistem.
            </p>
        </div>

        <div class="date-label">
            <i data-lucide="calendar-days" style="width:14px;height:14px;vertical-align:middle;"></i>
            <?= date('d/m/Y') ?>
        </div>

    </div>

    <!-- STATISTIK -->

    <div class="stats-grid">

        <div class="stat-card">

            <div class="stat-top">
                <span class="stat-label">Total Aktivitas</span>

                <div class="stat-icon">
                    <i data-lucide="activity"></i>
                </div>
            </div>

            <div class="stat-value">
                <?= number_format((int) $statistik['total']) ?>
            </div>

            <div class="stat-description">
                Seluruh aktivitas yang tercatat
            </div>

        </div>

        <div class="stat-card">

            <div class="stat-top">
                <span class="stat-label">Aktivitas Hari Ini</span>

                <div class="stat-icon">
                    <i data-lucide="calendar-check"></i>
                </div>
            </div>

            <div class="stat-value">
                <?= number_format((int) $statistik['hari_ini']) ?>
            </div>

            <div class="stat-description">
                Aktivitas pada tanggal hari ini
            </div>

        </div>

        <div class="stat-card">

            <div class="stat-top">
                <span class="stat-label">Pengguna Tercatat</span>

                <div class="stat-icon">
                    <i data-lucide="users"></i>
                </div>
            </div>

            <div class="stat-value">
                <?= number_format((int) $statistik['pengguna']) ?>
            </div>

            <div class="stat-description">
                Pengguna yang pernah melakukan aktivitas
            </div>

        </div>

    </div>

    <!-- RIWAYAT AKTIVITAS -->

    <section class="section-card">

        <div class="section-header">

            <div>
                <h2 class="section-title">Riwayat Aktivitas Sistem</h2>

                <p class="section-description">
                    Aktivitas terbaru ditampilkan terlebih dahulu.
                </p>
            </div>

            <div class="total-badge">
                <?= number_format($totalData) ?> Aktivitas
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
                    placeholder="Cari nama pengguna, aktivitas, keterangan..."
                    value="<?= e($search) ?>"
                >

            </div>

            <select name="aktivitas" class="filter-select">

                <option value="">Semua Aktivitas</option>

                <?php foreach ($daftarAktivitas as $aktivitas): ?>

                    <option
                        value="<?= e($aktivitas) ?>"
                        <?= $filterAktivitas === $aktivitas ? 'selected' : '' ?>
                    >
                        <?= e($aktivitas) ?>
                    </option>

                <?php endforeach; ?>

            </select>

            <button type="submit" class="filter-button">
                <i data-lucide="filter"></i>
                Filter
            </button>

            <a href="log_aktivitas.php" class="reset-button">
                Reset
            </a>

        </form>

        <!-- TABLE -->

        <div class="table-wrapper">

            <table>

                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Pengguna</th>
                        <th>Aktivitas</th>
                        <th>Keterangan</th>
                        <th>Waktu</th>
                    </tr>
                </thead>

                <tbody>

                    <?php if (count($logs) > 0): ?>

                        <?php foreach ($logs as $log): ?>

                            <?php
                                $warna = aktivitasWarna($log['aktivitas']);
                                $ikon = aktivitasIcon($log['aktivitas']);
                            ?>

                            <tr>

                                <td>
                                    <span class="id-label">
                                        #<?= (int) $log['id_log'] ?>
                                    </span>
                                </td>

                                <td>

                                    <div class="activity-user">

                                        <div class="user-avatar">

                                            <?php if (!empty($log['nama_lengkap'])): ?>
                                                <?= e(strtoupper(substr($log['nama_lengkap'], 0, 1))) ?>
                                            <?php else: ?>
                                                <i data-lucide="monitor"></i>
                                            <?php endif; ?>

                                        </div>

                                        <div>

                                            <div class="user-name">
                                                <?= e($log['nama_lengkap'] ?? 'Sistem') ?>
                                            </div>

                                            <div class="user-role">
                                                <?php if (!empty($log['role'])): ?>
                                                    <?= e($log['role']) ?>
                                                <?php elseif (!empty($log['username'])): ?>
                                                    <?= e($log['username']) ?>
                                                <?php else: ?>
                                                    Otomatis
                                                <?php endif; ?>
                                            </div>

                                        </div>

                                    </div>

                                </td>

                                <td>

                                    <div class="activity-info">

                                        <div class="activity-icon <?= e($warna) ?>">
                                            <i data-lucide="<?= e($ikon) ?>"></i>
                                        </div>

                                        <div class="activity-name">
                                            <?= e($log['aktivitas']) ?>
                                        </div>

                                    </div>

                                </td>

                                <td>
                                    <div class="description-text">
                                        <?= e($log['keterangan'] ?: 'Tidak ada keterangan.') ?>
                                    </div>
                                </td>

                                <td>

                                    <div class="time-main">
                                        <?= date('d/m/Y', strtotime($log['waktu'])) ?>
                                    </div>

                                    <div class="time-sub">
                                        <?= date('H:i:s', strtotime($log['waktu'])) ?> WIB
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
                                        <?= ($search !== '' || $filterAktivitas !== '')
                                            ? 'Aktivitas Tidak Ditemukan'
                                            : 'Belum Ada Aktivitas' ?>
                                    </strong>

                                    <p>
                                        <?= ($search !== '' || $filterAktivitas !== '')
                                            ? 'Coba ubah kata kunci atau filter pencarian.'
                                            : 'Aktivitas pengguna akan muncul di halaman ini setelah dicatat oleh sistem.' ?>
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
                    aktivitas

                </div>

                <div class="pagination-links">

                    <a
                        href="<?= e(urlHalaman(max(1, $halaman - 1))) ?>"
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
