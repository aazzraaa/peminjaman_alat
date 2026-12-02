
<?php
session_start();
require_once __DIR__ . '/../config/koneksi.php';

// ==========================================
// PROTEKSI LOGIN PETUGAS
// ==========================================
if (
    !isset($_SESSION['id_user']) ||
    !isset($_SESSION['role']) ||
    $_SESSION['role'] !== 'petugas'
) {
    header("Location: ../auth/login.php");
    exit;
}

$idPetugas = (int) $_SESSION['id_user'];

// ==========================================
// FUNGSI
// ==========================================
function e($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function rupiah($angka) {
    return 'Rp ' . number_format((float)$angka, 0, ',', '.');
}

function statusClass($status) {
    return match ($status) {
        'menunggu' => 'waiting',
        'disetujui' => 'approved',
        'ditolak' => 'rejected',
        'dikembalikan' => 'returned',
        default => 'waiting'
    };
}

// ==========================================
// CSRF TOKEN
// ==========================================
if (empty($_SESSION['csrf_peminjaman_petugas'])) {
    $_SESSION['csrf_peminjaman_petugas'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['csrf_peminjaman_petugas'];

// ==========================================
// FLASH MESSAGE
// ==========================================
$pesan = $_SESSION['flash_peminjaman_petugas'] ?? '';
$tipePesan = $_SESSION['flash_tipe_peminjaman_petugas'] ?? 'success';

unset(
    $_SESSION['flash_peminjaman_petugas'],
    $_SESSION['flash_tipe_peminjaman_petugas']
);

function redirectPeminjaman($pesan, $tipe = 'success') {
    $_SESSION['flash_peminjaman_petugas'] = $pesan;
    $_SESSION['flash_tipe_peminjaman_petugas'] = $tipe;

    header("Location: peminjaman.php");
    exit;
}

// ==========================================
// PROSES SETUJUI / TOLAK
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $token = $_POST['csrf_token'] ?? '';
    $aksi = $_POST['aksi'] ?? '';
    $idPeminjaman = (int) ($_POST['id_peminjaman'] ?? 0);

    if (!hash_equals($csrfToken, $token)) {
        redirectPeminjaman('Sesi keamanan tidak valid. Silakan coba kembali.', 'error');
    }

    if ($idPeminjaman <= 0 || !in_array($aksi, ['setujui', 'tolak'], true)) {
        redirectPeminjaman('Permintaan tidak valid.', 'error');
    }

    mysqli_begin_transaction($conn);

    try {

        // Kunci transaksi agar tidak diproses bersamaan
        $stmt = mysqli_prepare(
            $conn,
            "SELECT id_peminjaman, status
             FROM peminjaman
             WHERE id_peminjaman = ?
             FOR UPDATE"
        );

        mysqli_stmt_bind_param($stmt, "i", $idPeminjaman);
        mysqli_stmt_execute($stmt);

        $result = mysqli_stmt_get_result($stmt);
        $peminjaman = mysqli_fetch_assoc($result);

        mysqli_stmt_close($stmt);

        if (!$peminjaman) {
            throw new Exception('Data peminjaman tidak ditemukan.');
        }

        if ($peminjaman['status'] !== 'menunggu') {
            throw new Exception('Pengajuan ini sudah diproses sebelumnya.');
        }

        // ==================================
        // PROSES PENOLAKAN
        // ==================================
        if ($aksi === 'tolak') {

            $stmt = mysqli_prepare(
                $conn,
                "UPDATE peminjaman
                 SET status = 'ditolak',
                     id_petugas = ?
                 WHERE id_peminjaman = ?
                   AND status = 'menunggu'"
            );

            mysqli_stmt_bind_param(
                $stmt,
                "ii",
                $idPetugas,
                $idPeminjaman
            );

            mysqli_stmt_execute($stmt);

            if (mysqli_stmt_affected_rows($stmt) !== 1) {
                mysqli_stmt_close($stmt);
                throw new Exception('Pengajuan gagal ditolak.');
            }

            mysqli_stmt_close($stmt);

            $aktivitas = 'Menolak Peminjaman';
            $keterangan = 'Petugas menolak pengajuan peminjaman #' . $idPeminjaman;

        } else {

            // ==================================
            // AMBIL DETAIL ALAT
            // ==================================
            $stmt = mysqli_prepare(
                $conn,
                "SELECT id_alat, jumlah
                 FROM detail_peminjaman
                 WHERE id_peminjaman = ?
                 ORDER BY id_detail ASC
                 FOR UPDATE"
            );

            mysqli_stmt_bind_param($stmt, "i", $idPeminjaman);
            mysqli_stmt_execute($stmt);

            $result = mysqli_stmt_get_result($stmt);
            $detailAlat = mysqli_fetch_all($result, MYSQLI_ASSOC);

            mysqli_stmt_close($stmt);

            // Kompatibilitas untuk transaksi lama
            // yang belum mempunyai detail_peminjaman.
            if (empty($detailAlat)) {

                $stmt = mysqli_prepare(
                    $conn,
                    "SELECT id_alat, jumlah
                     FROM peminjaman
                     WHERE id_peminjaman = ?
                     FOR UPDATE"
                );

                mysqli_stmt_bind_param($stmt, "i", $idPeminjaman);
                mysqli_stmt_execute($stmt);

                $result = mysqli_stmt_get_result($stmt);
                $detailLama = mysqli_fetch_assoc($result);

                mysqli_stmt_close($stmt);

                if (!$detailLama) {
                    throw new Exception('Detail alat tidak ditemukan.');
                }

                $detailAlat[] = $detailLama;
            }

            // ==================================
            // PERIKSA DAN KURANGI STOK
            // ==================================
            foreach ($detailAlat as $detail) {

                $idAlat = (int) $detail['id_alat'];
                $jumlah = (int) $detail['jumlah'];

                if ($idAlat <= 0 || $jumlah <= 0) {
                    throw new Exception('Data jumlah alat tidak valid.');
                }

                $stmt = mysqli_prepare(
                    $conn,
                    "SELECT nama_alat, stok
                     FROM alat
                     WHERE id_alat = ?
                     FOR UPDATE"
                );

                mysqli_stmt_bind_param($stmt, "i", $idAlat);
                mysqli_stmt_execute($stmt);

                $result = mysqli_stmt_get_result($stmt);
                $alat = mysqli_fetch_assoc($result);

                mysqli_stmt_close($stmt);

                if (!$alat) {
                    throw new Exception('Salah satu alat tidak ditemukan.');
                }

                if ((int)$alat['stok'] < $jumlah) {
                    throw new Exception(
                        'Stok alat "' . $alat['nama_alat'] .
                        '" tidak mencukupi. Stok tersedia: ' .
                        $alat['stok'] . ', jumlah diminta: ' . $jumlah . '.'
                    );
                }

                $stmt = mysqli_prepare(
                    $conn,
                    "UPDATE alat
                     SET stok = stok - ?
                     WHERE id_alat = ?
                       AND stok >= ?"
                );

                mysqli_stmt_bind_param(
                    $stmt,
                    "iii",
                    $jumlah,
                    $idAlat,
                    $jumlah
                );

                mysqli_stmt_execute($stmt);

                if (mysqli_stmt_affected_rows($stmt) !== 1) {
                    mysqli_stmt_close($stmt);
                    throw new Exception('Gagal memperbarui stok alat.');
                }

                mysqli_stmt_close($stmt);
            }

            // ==================================
            // UPDATE STATUS PEMINJAMAN
            // ==================================
            $stmt = mysqli_prepare(
                $conn,
                "UPDATE peminjaman
                 SET status = 'disetujui',
                     id_petugas = ?
                 WHERE id_peminjaman = ?
                   AND status = 'menunggu'"
            );

            mysqli_stmt_bind_param(
                $stmt,
                "ii",
                $idPetugas,
                $idPeminjaman
            );

            mysqli_stmt_execute($stmt);

            if (mysqli_stmt_affected_rows($stmt) !== 1) {
                mysqli_stmt_close($stmt);
                throw new Exception('Gagal menyetujui peminjaman.');
            }

            mysqli_stmt_close($stmt);

            $aktivitas = 'Menyetujui Peminjaman';
            $keterangan = 'Petugas menyetujui pengajuan peminjaman #' . $idPeminjaman;
        }

        // ==================================
        // CATAT LOG AKTIVITAS
        // ==================================
        $stmt = mysqli_prepare(
            $conn,
            "INSERT INTO log_aktivitas
             (id_user, aktivitas, keterangan)
             VALUES (?, ?, ?)"
        );

        mysqli_stmt_bind_param(
            $stmt,
            "iss",
            $idPetugas,
            $aktivitas,
            $keterangan
        );

        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        mysqli_commit($conn);

        if ($aksi === 'setujui') {
            redirectPeminjaman(
                'Pengajuan berhasil disetujui. Stok alat sudah diperbarui.'
            );
        }

        redirectPeminjaman('Pengajuan berhasil ditolak.');

    } catch (Throwable $e) {

        mysqli_rollback($conn);

        redirectPeminjaman(
            $e->getMessage(),
            'error'
        );
    }
}

// ==========================================
// FILTER DAN PENCARIAN
// ==========================================
$keyword = trim($_GET['cari'] ?? '');
$filterStatus = $_GET['status'] ?? '';

$statusValid = ['menunggu', 'disetujui', 'ditolak', 'dikembalikan'];

if (!in_array($filterStatus, $statusValid, true)) {
    $filterStatus = '';
}

// ==========================================
// STATISTIK
// ==========================================
$statistik = [
    'total' => 0,
    'menunggu' => 0,
    'disetujui' => 0,
    'ditolak' => 0
];

$resultStatistik = mysqli_query(
    $conn,
    "SELECT
        COUNT(*) AS total,
        SUM(status = 'menunggu') AS menunggu,
        SUM(status = 'disetujui') AS disetujui,
        SUM(status = 'ditolak') AS ditolak
     FROM peminjaman"
);

if ($resultStatistik) {
    $statistik = mysqli_fetch_assoc($resultStatistik);
}

// ==========================================
// QUERY DATA PEMINJAMAN
// ==========================================
$sql = "
    SELECT
        p.id_peminjaman,
        p.id_user,
        p.tgl_pengajuan,
        p.tgl_pinjam,
        p.tgl_kembali_rencana,
        p.status,
        p.catatan,
        u.nama_lengkap,
        u.username,
        u.no_telp,
        (
            SELECT COUNT(*)
            FROM detail_peminjaman dp
            WHERE dp.id_peminjaman = p.id_peminjaman
        ) AS total_jenis,
        (
            SELECT COALESCE(SUM(dp.jumlah), 0)
            FROM detail_peminjaman dp
            WHERE dp.id_peminjaman = p.id_peminjaman
        ) AS total_jumlah,
        (
            SELECT GROUP_CONCAT(
                CONCAT(a.nama_alat, ' (', dp.jumlah, ' unit)')
                ORDER BY dp.id_detail ASC
                SEPARATOR '||'
            )
            FROM detail_peminjaman dp
            JOIN alat a ON a.id_alat = dp.id_alat
            WHERE dp.id_peminjaman = p.id_peminjaman
        ) AS daftar_alat
    FROM peminjaman p
    JOIN users u ON u.id_user = p.id_user
    WHERE 1 = 1
";

$types = '';
$params = [];

if ($filterStatus !== '') {
    $sql .= " AND p.status = ?";
    $types .= 's';
    $params[] = $filterStatus;
}

if ($keyword !== '') {
    $sql .= " AND (
        u.nama_lengkap LIKE ?
        OR u.username LIKE ?
        OR CAST(p.id_peminjaman AS CHAR) LIKE ?
        OR EXISTS (
            SELECT 1
            FROM detail_peminjaman dp2
            JOIN alat a2 ON a2.id_alat = dp2.id_alat
            WHERE dp2.id_peminjaman = p.id_peminjaman
              AND (
                a2.nama_alat LIKE ?
                OR a2.kode_alat LIKE ?
                OR a2.barcode LIKE ?
              )
        )
    )";

    $like = '%' . $keyword . '%';

    $types .= 'ssssss';
    array_push(
        $params,
        $like,
        $like,
        $like,
        $like,
        $like,
        $like
    );
}

$sql .= " ORDER BY
    CASE p.status
        WHEN 'menunggu' THEN 1
        WHEN 'disetujui' THEN 2
        WHEN 'ditolak' THEN 3
        ELSE 4
    END,
    p.id_peminjaman DESC
";

$stmt = mysqli_prepare($conn, $sql);

if (!$stmt) {
    die('Query peminjaman gagal: ' . e(mysqli_error($conn)));
}

if ($types !== '') {
    mysqli_stmt_bind_param($stmt, $types, ...$params);
}

mysqli_stmt_execute($stmt);

$result = mysqli_stmt_get_result($stmt);
$peminjamanList = mysqli_fetch_all($result, MYSQLI_ASSOC);

mysqli_stmt_close($stmt);

?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Data Peminjaman | Petugas</title>

    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Playfair+Display:wght@600;700&display=swap" rel="stylesheet">

    <script src="https://unpkg.com/lucide@latest"></script>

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
            min-height: 100vh;
            padding: 35px;
        }

        .header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 27px;
            gap: 20px;
        }

        .breadcrumb {
            color: #a18b7a;
            font-size: 11px;
            margin-bottom: 8px;
        }

        .header h1 {
            font-family: 'Playfair Display', serif;
            font-size: 29px;
            margin: 0 0 7px;
        }

        .header p {
            color: #978474;
            font-size: 12px;
            margin: 0;
        }

        .header-icon {
            width: 55px;
            height: 55px;
            border-radius: 15px;
            background: #76513c;
            color: white;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }

        /* STATISTIK */
        .stats {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 15px;
            margin-bottom: 25px;
        }

        .stat-card {
            background: #fffdf9;
            border: 1px solid #eee3d8;
            border-radius: 12px;
            padding: 19px;
            display: flex;
            align-items: center;
            gap: 13px;
        }

        .stat-icon {
            width: 43px;
            height: 43px;
            border-radius: 11px;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }

        .stat-icon.total {
            background: #eee4dc;
            color: #76513c;
        }

        .stat-icon.waiting {
            background: #fff0d7;
            color: #b47a25;
        }

        .stat-icon.approved {
            background: #e2f0e4;
            color: #4c8959;
        }

        .stat-icon.rejected {
            background: #f8e3df;
            color: #b45c4e;
        }

        .stat-info small {
            color: #978474;
            font-size: 10px;
            display: block;
            margin-bottom: 5px;
        }

        .stat-info strong {
            font-size: 22px;
            font-weight: 800;
        }

        /* ALERT */
        .alert {
            padding: 13px 16px;
            border-radius: 9px;
            font-size: 12px;
            margin-bottom: 20px;
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .alert.success {
            background: #e6f2e7;
            border: 1px solid #c9e2cc;
            color: #397448;
        }

        .alert.error {
            background: #f9e7e3;
            border: 1px solid #edc9c1;
            color: #a94438;
        }

        /* FILTER */
        .filter-card {
            background: #fffdf9;
            border: 1px solid #eee3d8;
            border-radius: 12px;
            padding: 18px;
            margin-bottom: 20px;
        }

        .filter-form {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
        }

        .search-box {
            position: relative;
            flex: 1;
            min-width: 220px;
        }

        .search-box i {
            position: absolute;
            left: 13px;
            top: 50%;
            transform: translateY(-50%);
            color: #a18b7a;
            width: 16px;
        }

        .form-control {
            width: 100%;
            height: 42px;
            border: 1px solid #e8dbce;
            background: #fff;
            border-radius: 8px;
            padding: 0 13px;
            color: #493326;
            font-family: inherit;
            font-size: 12px;
            outline: none;
        }

        .search-box .form-control {
            padding-left: 38px;
        }

        .form-control:focus {
            border-color: #a47b5b;
            box-shadow: 0 0 0 3px rgba(164,123,91,.1);
        }

        select.form-control {
            width: 175px;
            cursor: pointer;
        }

        .btn {
            height: 42px;
            border: none;
            border-radius: 8px;
            padding: 0 16px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            font-family: inherit;
            font-size: 11px;
            font-weight: 700;
            cursor: pointer;
            text-decoration: none;
            transition: .2s;
        }

        .btn-primary {
            background: #76513c;
            color: #fff;
        }

        .btn-primary:hover {
            background: #493326;
        }

        .btn-light {
            background: #eee3d8;
            color: #76513c;
        }

        .btn-light:hover {
            background: #e3d2c1;
        }

        /* TABLE */
        .table-card {
            background: #fffdf9;
            border: 1px solid #eee3d8;
            border-radius: 12px;
            overflow: hidden;
        }

        .table-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
            padding: 19px 21px;
            border-bottom: 1px solid #eee3d8;
        }

        .table-header h3 {
            font-size: 15px;
            margin: 0;
        }

        .table-header span {
            color: #978474;
            font-size: 11px;
        }

        .table-responsive {
            width: 100%;
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 950px;
        }

        th {
            background: #f8f3ed;
            color: #8b7564;
            text-align: left;
            padding: 14px 16px;
            font-size: 10px;
            font-weight: 800;
            letter-spacing: .5px;
            white-space: nowrap;
        }

        td {
            padding: 15px 16px;
            border-bottom: 1px solid #f0e8df;
            font-size: 11px;
            vertical-align: middle;
        }

        tr:last-child td {
            border-bottom: none;
        }

        tbody tr:hover {
            background: #fdfaf6;
        }

        .id-badge {
            background: #f0e3d7;
            color: #76513c;
            padding: 6px 9px;
            border-radius: 6px;
            font-weight: 800;
            font-size: 10px;
        }

        .user-info strong {
            display: block;
            color: #493326;
            font-size: 12px;
            margin-bottom: 4px;
        }

        .user-info small {
            color: #a18b7a;
            font-size: 10px;
        }

        .alat-info {
            max-width: 220px;
            line-height: 1.7;
            color: #76513c;
            font-size: 11px;
        }

        .jumlah-badge {
            display: inline-block;
            background: #f0e9e2;
            color: #76513c;
            border-radius: 20px;
            padding: 5px 9px;
            font-weight: 700;
            white-space: nowrap;
        }

        .tanggal {
            white-space: nowrap;
            color: #76513c;
            font-size: 10px;
            line-height: 1.8;
        }

        .status {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 6px 10px;
            border-radius: 20px;
            font-size: 9px;
            font-weight: 800;
            white-space: nowrap;
        }

        .status.waiting {
            background: #fff0d7;
            color: #a46b18;
        }

        .status.approved {
            background: #e2f0e4;
            color: #43804f;
        }

        .status.rejected {
            background: #f8e3df;
            color: #ae5145;
        }

        .status.returned {
            background: #e8e7f3;
            color: #69618f;
        }

        .action-buttons {
            display: flex;
            gap: 6px;
            align-items: center;
        }

        .btn-action {
            width: 32px;
            height: 32px;
            border: none;
            border-radius: 7px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            transition: .2s;
        }

        .btn-detail {
            background: #eee3d8;
            color: #76513c;
        }

        .btn-detail:hover {
            background: #e1cdbb;
        }

        .btn-approve {
            background: #e2f0e4;
            color: #43804f;
        }

        .btn-approve:hover {
            background: #cce5d0;
        }

        .btn-reject {
            background: #f8e3df;
            color: #ae5145;
        }

        .btn-reject:hover {
            background: #f0d0c9;
        }

        .empty {
            text-align: center;
            padding: 55px 20px;
            color: #978474;
        }

        .empty i {
            display: block;
            margin: 0 auto 12px;
        }

        .empty strong {
            display: block;
            color: #493326;
            margin-bottom: 6px;
            font-size: 14px;
        }

        .empty p {
            font-size: 11px;
            margin: 0;
        }

        /* MODAL DETAIL */
        .modal-overlay {
            display: none;
            position: fixed;
            inset: 0;
            z-index: 9999;
            background: rgba(35,25,20,.65);
            align-items: center;
            justify-content: center;
            padding: 20px;
            backdrop-filter: blur(3px);
        }

        .modal-overlay.active {
            display: flex;
        }

        .modal-card {
            background: #fffdf9;
            width: 100%;
            max-width: 520px;
            max-height: 90vh;
            overflow-y: auto;
            border-radius: 15px;
            padding: 24px;
            box-shadow: 0 20px 60px rgba(0,0,0,.2);
        }

        .modal-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 20px;
        }

        .modal-header h2 {
            font-family: 'Playfair Display', serif;
            font-size: 20px;
            margin: 0;
        }

        .close-modal {
            width: 33px;
            height: 33px;
            border: none;
            border-radius: 8px;
            background: #f0e7de;
            color: #76513c;
            cursor: pointer;
        }

        .detail-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 12px;
            margin-bottom: 18px;
        }

        .detail-item {
            background: #f7f1e9;
            padding: 13px;
            border-radius: 9px;
        }

        .detail-item small {
            display: block;
            color: #978474;
            font-size: 10px;
            margin-bottom: 6px;
        }

        .detail-item strong {
            color: #493326;
            font-size: 12px;
            overflow-wrap: anywhere;
        }

        .detail-list-title {
            font-size: 12px;
            font-weight: 800;
            margin: 18px 0 10px;
        }

        .detail-alat-list {
            background: #f7f1e9;
            border-radius: 9px;
            padding: 13px;
            font-size: 11px;
            line-height: 1.9;
            color: #76513c;
        }

        .modal-note {
            margin-top: 13px;
            font-size: 11px;
            color: #978474;
            line-height: 1.7;
        }

        .modal-footer {
            display: flex;
            justify-content: flex-end;
            gap: 9px;
            margin-top: 20px;
        }

        @media(max-width: 1100px) {
            .stats {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media(max-width: 850px) {
            .main-content {
                margin-left: 220px;
                padding: 22px 15px;
            }
        }

        @media(max-width: 550px) {
            .stats {
                grid-template-columns: 1fr 1fr;
                gap: 9px;
            }

            .stat-card {
                padding: 12px;
                gap: 8px;
            }

            .stat-icon {
                width: 35px;
                height: 35px;
            }

            .stat-info strong {
                font-size: 18px;
            }

            .detail-grid {
                grid-template-columns: 1fr;
            }

            .filter-form {
                flex-direction: column;
            }

            .search-box,
            select.form-control {
                width: 100%;
            }
        }
    </style>
</head>

<body>

<?php include __DIR__ . '/sidebar.php'; ?>

<main class="main-content">

    <!-- HEADER -->
    <header class="header">
        <div>
            <div class="breadcrumb">PETUGAS / TRANSAKSI / PEMINJAMAN</div>

            <h1>Data Peminjaman</h1>

            <p>
                Kelola pengajuan, periksa permintaan, dan proses peminjaman alat laboratorium.
            </p>
        </div>

        <div class="header-icon">
            <i data-lucide="clipboard-list" size="25"></i>
        </div>
    </header>

    <!-- FLASH MESSAGE -->
    <?php if ($pesan !== ''): ?>
        <div class="alert <?= $tipePesan === 'error' ? 'error' : 'success' ?>">
            <i data-lucide="<?= $tipePesan === 'error' ? 'alert-circle' : 'check-circle' ?>" size="17"></i>
            <?= e($pesan) ?>
        </div>
    <?php endif; ?>

    <!-- STATISTIK -->
    <section class="stats">

        <div class="stat-card">
            <div class="stat-icon total">
                <i data-lucide="layers" size="20"></i>
            </div>

            <div class="stat-info">
                <small>Total Pengajuan</small>
                <strong><?= (int)$statistik['total'] ?></strong>
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-icon waiting">
                <i data-lucide="clock" size="20"></i>
            </div>

            <div class="stat-info">
                <small>Menunggu</small>
                <strong><?= (int)$statistik['menunggu'] ?></strong>
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-icon approved">
                <i data-lucide="check-circle" size="20"></i>
            </div>

            <div class="stat-info">
                <small>Disetujui</small>
                <strong><?= (int)$statistik['disetujui'] ?></strong>
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-icon rejected">
                <i data-lucide="x-circle" size="20"></i>
            </div>

            <div class="stat-info">
                <small>Ditolak</small>
                <strong><?= (int)$statistik['ditolak'] ?></strong>
            </div>
        </div>

    </section>

    <!-- FILTER -->
    <section class="filter-card">

        <form method="GET" class="filter-form">

            <div class="search-box">
                <i data-lucide="search"></i>

                <input
                    type="text"
                    name="cari"
                    class="form-control"
                    placeholder="Cari peminjam, nama alat, kode, atau ID..."
                    value="<?= e($keyword) ?>"
                >
            </div>

            <select name="status" class="form-control">
                <option value="">Semua Status</option>
                <option value="menunggu" <?= $filterStatus === 'menunggu' ? 'selected' : '' ?>>Menunggu</option>
                <option value="disetujui" <?= $filterStatus === 'disetujui' ? 'selected' : '' ?>>Disetujui</option>
                <option value="ditolak" <?= $filterStatus === 'ditolak' ? 'selected' : '' ?>>Ditolak</option>
                <option value="dikembalikan" <?= $filterStatus === 'dikembalikan' ? 'selected' : '' ?>>Dikembalikan</option>
            </select>

            <button type="submit" class="btn btn-primary">
                <i data-lucide="filter" size="15"></i>
                Terapkan
            </button>

            <a href="peminjaman.php" class="btn btn-light">
                <i data-lucide="rotate-ccw" size="15"></i>
                Reset
            </a>

        </form>

    </section>

    <!-- TABEL PEMINJAMAN -->
    <section class="table-card">

        <div class="table-header">
            <h3>Daftar Pengajuan Peminjaman</h3>

            <span><?= count($peminjamanList) ?> data ditemukan</span>
        </div>

        <?php if (empty($peminjamanList)): ?>

            <div class="empty">
                <i data-lucide="inbox" size="40"></i>
                <strong>Belum ada data peminjaman</strong>
                <p>Pengajuan peminjaman akan muncul di halaman ini.</p>
            </div>

        <?php else: ?>

            <div class="table-responsive">

                <table>
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>PEMINJAM</th>
                            <th>ALAT YANG DIPINJAM</th>
                            <th>JUMLAH</th>
                            <th>TANGGAL</th>
                            <th>STATUS</th>
                            <th>AKSI</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php foreach ($peminjamanList as $p): ?>

                        <?php
                        $daftarAlat = [];

                        if (!empty($p['daftar_alat'])) {
                            $daftarAlat = explode('||', $p['daftar_alat']);
                        } else {
                            $daftarAlat[] = 'Detail alat belum tersedia';
                        }

                        $detailJson = json_encode([
                            'id' => $p['id_peminjaman'],
                            'nama' => $p['nama_lengkap'],
                            'username' => $p['username'],
                            'telepon' => $p['no_telp'],
                            'tanggal_pengajuan' => $p['tgl_pengajuan'],
                            'tanggal_pinjam' => $p['tgl_pinjam'],
                            'tanggal_kembali' => $p['tgl_kembali_rencana'],
                            'jumlah' => $p['total_jumlah'],
                            'alat' => $daftarAlat,
                            'catatan' => $p['catatan'],
                            'status' => $p['status']
                        ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
                        ?>

                        <tr>

                            <td>
                                <span class="id-badge">
                                    #<?= (int)$p['id_peminjaman'] ?>
                                </span>
                            </td>

                            <td>
                                <div class="user-info">
                                    <strong><?= e($p['nama_lengkap']) ?></strong>
                                    <small>@<?= e($p['username']) ?></small>
                                </div>
                            </td>

                            <td>
                                <div class="alat-info">
                                    <?php foreach (array_slice($daftarAlat, 0, 2) as $namaAlat): ?>
                                        <?= e($namaAlat) ?><br>
                                    <?php endforeach; ?>

                                    <?php if (count($daftarAlat) > 2): ?>
                                        <small>+<?= count($daftarAlat) - 2 ?> alat lainnya</small>
                                    <?php endif; ?>
                                </div>
                            </td>

                            <td>
                                <span class="jumlah-badge">
                                    <?= (int)$p['total_jumlah'] ?> unit
                                </span>
                            </td>

                            <td>
                                <div class="tanggal">
                                    Pinjam: <?= e(date('d/m/Y', strtotime($p['tgl_pinjam']))) ?><br>
                                    Kembali: <?= e(date('d/m/Y', strtotime($p['tgl_kembali_rencana']))) ?>
                                </div>
                            </td>

                            <td>
                                <span class="status <?= statusClass($p['status']) ?>">
                                    <?= ucfirst(e($p['status'])) ?>
                                </span>
                            </td>

                            <td>
                                <div class="action-buttons">

                                    <button
                                        type="button"
                                        class="btn-action btn-detail"
                                        title="Lihat detail"
                                        onclick='bukaDetail(<?= $detailJson ?>)'
                                    >
                                        <i data-lucide="eye" size="15"></i>
                                    </button>

                                    <?php if ($p['status'] === 'menunggu'): ?>

                                        <form method="POST"
                                              onsubmit="return confirm('Yakin ingin menyetujui pengajuan ini? Stok alat akan berkurang.')">

                                            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                            <input type="hidden" name="id_peminjaman" value="<?= (int)$p['id_peminjaman'] ?>">
                                            <input type="hidden" name="aksi" value="setujui">

                                            <button type="submit" class="btn-action btn-approve" title="Setujui">
                                                <i data-lucide="check" size="15"></i>
                                            </button>

                                        </form>

                                        <form method="POST"
                                              onsubmit="return confirm('Yakin ingin menolak pengajuan ini?')">

                                            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                            <input type="hidden" name="id_peminjaman" value="<?= (int)$p['id_peminjaman'] ?>">
                                            <input type="hidden" name="aksi" value="tolak">

                                            <button type="submit" class="btn-action btn-reject" title="Tolak">
                                                <i data-lucide="x" size="15"></i>
                                            </button>

                                        </form>

                                    <?php endif; ?>

                                </div>
                            </td>

                        </tr>

                    <?php endforeach; ?>

                    </tbody>
                </table>

            </div>

        <?php endif; ?>

    </section>

</main>

<!-- =====================================
     MODAL DETAIL PEMINJAMAN
====================================== -->
<div class="modal-overlay" id="modalDetail" onclick="klikLuarModal(event)">

    <div class="modal-card">

        <div class="modal-header">
            <h2>Detail Peminjaman</h2>

            <button class="close-modal" type="button" onclick="tutupDetail()">
                <i data-lucide="x" size="17"></i>
            </button>
        </div>

        <div class="detail-grid">

            <div class="detail-item">
                <small>ID Peminjaman</small>
                <strong id="detailId">-</strong>
            </div>

            <div class="detail-item">
                <small>Status</small>
                <strong id="detailStatus">-</strong>
            </div>

            <div class="detail-item">
                <small>Nama Peminjam</small>
                <strong id="detailPeminjam">-</strong>
            </div>

            <div class="detail-item">
                <small>Username</small>
                <strong id="detailUsername">-</strong>
            </div>

            <div class="detail-item">
                <small>Nomor Telepon</small>
                <strong id="detailTelepon">-</strong>
            </div>

            <div class="detail-item">
                <small>Jumlah Alat</small>
                <strong id="detailJumlah">-</strong>
            </div>

            <div class="detail-item">
                <small>Tanggal Pengajuan</small>
                <strong id="detailPengajuan">-</strong>
            </div>

            <div class="detail-item">
                <small>Tanggal Pinjam</small>
                <strong id="detailPinjam">-</strong>
            </div>

            <div class="detail-item">
                <small>Rencana Kembali</small>
                <strong id="detailKembali">-</strong>
            </div>

        </div>

        <div class="detail-list-title">Daftar Alat yang Diminta</div>

        <div class="detail-alat-list" id="detailAlat">
            -
        </div>

        <div class="detail-list-title">Catatan Peminjam</div>

        <div class="detail-alat-list" id="detailCatatan">
            Tidak ada catatan.
        </div>

        <p class="modal-note">
            Pastikan jumlah dan ketersediaan alat sudah sesuai sebelum menyetujui pengajuan.
        </p>

        <div class="modal-footer">
            <button class="btn btn-light" type="button" onclick="tutupDetail()">
                Tutup
            </button>
        </div>

    </div>

</div>

<script>
lucide.createIcons();

// ==========================================
// MODAL DETAIL
// ==========================================
function bukaDetail(data) {

    document.getElementById('detailId').textContent = '#' + data.id;
    document.getElementById('detailStatus').textContent = data.status;
    document.getElementById('detailPeminjam').textContent = data.nama;
    document.getElementById('detailUsername').textContent = '@' + data.username;
    document.getElementById('detailTelepon').textContent = data.telepon || '-';
    document.getElementById('detailJumlah').textContent = data.jumlah + ' unit';
    document.getElementById('detailPengajuan').textContent = data.tanggal_pengajuan;
    document.getElementById('detailPinjam').textContent = data.tanggal_pinjam;
    document.getElementById('detailKembali').textContent = data.tanggal_kembali;

    const daftar = document.getElementById('detailAlat');
    daftar.replaceChildren();

    data.alat.forEach(function(item) {
        const baris = document.createElement('div');
        baris.textContent = '• ' + item;
        daftar.appendChild(baris);
    });

    document.getElementById('detailCatatan').textContent =
        data.catatan || 'Tidak ada catatan.';

    document.getElementById('modalDetail').classList.add('active');
    document.body.style.overflow = 'hidden';
}

function tutupDetail() {
    document.getElementById('modalDetail').classList.remove('active');
    document.body.style.overflow = '';
}

function klikLuarModal(event) {
    if (event.target.id === 'modalDetail') {
        tutupDetail();
    }
}

document.addEventListener('keydown', function(event) {
    if (event.key === 'Escape') {
        tutupDetail();
    }
});
</script>

</body>
</html>
