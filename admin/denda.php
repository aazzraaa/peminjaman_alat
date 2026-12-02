
<?php
session_start();

require_once __DIR__ . '/../config/koneksi.php';

// ==========================================
// PROTEKSI HALAMAN ADMIN
// ==========================================

$userId = (int) ($_SESSION['user_id'] ?? $_SESSION['id_user'] ?? 0);
$role = $_SESSION['role'] ?? '';

if ($userId <= 0 || $role !== 'admin') {
    header("Location: ../auth/login.php");
    exit;
}

// ==========================================
// CSRF TOKEN DAN FLASH MESSAGE
// ==========================================

if (empty($_SESSION['csrf_denda'])) {
    $_SESSION['csrf_denda'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['csrf_denda'];

function redirectDenda()
{
    header("Location: denda.php");
    exit;
}

function setFlashDenda($type, $message)
{
    $_SESSION['flash_denda'] = [
        'type' => $type,
        'message' => $message
    ];
}

function rupiah($angka)
{
    return 'Rp ' . number_format((float) $angka, 0, ',', '.');
}

function e($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

// ==========================================
// PROSES FORM
// ==========================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    try {

        if (
            !isset($_POST['csrf_token']) ||
            !hash_equals($csrfToken, $_POST['csrf_token'])
        ) {
            throw new Exception('Permintaan tidak valid. Silakan muat ulang halaman.');
        }

        $action = $_POST['action'] ?? '';

        // ==================================
        // TAMBAH JENIS DENDA
        // ==================================

        if ($action === 'tambah') {

            $nama = trim($_POST['nama_denda'] ?? '');
            $kategori = $_POST['kategori'] ?? '';
            $nominal = (float) ($_POST['nominal'] ?? 0);
            $satuan = $_POST['satuan'] ?? '';
            $deskripsi = trim($_POST['deskripsi'] ?? '');

            $kategoriValid = ['terlambat', 'kerusakan', 'kehilangan'];
            $satuanValid = ['per_hari', 'per_unit', 'tetap'];

            if ($nama === '') {
                throw new Exception('Nama denda wajib diisi.');
            }

            if (!in_array($kategori, $kategoriValid, true)) {
                throw new Exception('Kategori denda tidak valid.');
            }

            if (!in_array($satuan, $satuanValid, true)) {
                throw new Exception('Satuan denda tidak valid.');
            }

            if ($nominal <= 0) {
                throw new Exception('Nominal denda harus lebih dari 0.');
            }

            if (strlen($nama) > 100 || strlen($deskripsi) > 255) {
                throw new Exception('Panjang teks melebihi batas yang diizinkan.');
            }

            $stmt = $conn->prepare("
                INSERT INTO jenis_denda
                (nama_denda, kategori, nominal, satuan, deskripsi, status)
                VALUES (?, ?, ?, ?, ?, 'aktif')
            ");

            $stmt->bind_param(
                "ssdss",
                $nama,
                $kategori,
                $nominal,
                $satuan,
                $deskripsi
            );

            $stmt->execute();
            $stmt->close();

            setFlashDenda('success', 'Jenis denda berhasil ditambahkan.');
            redirectDenda();
        }

        // ==================================
        // EDIT JENIS DENDA
        // ==================================

        elseif ($action === 'edit') {

            $id = (int) ($_POST['id_jenis_denda'] ?? 0);
            $nama = trim($_POST['nama_denda'] ?? '');
            $kategori = $_POST['kategori'] ?? '';
            $nominal = (float) ($_POST['nominal'] ?? 0);
            $satuan = $_POST['satuan'] ?? '';
            $deskripsi = trim($_POST['deskripsi'] ?? '');

            $kategoriValid = ['terlambat', 'kerusakan', 'kehilangan'];
            $satuanValid = ['per_hari', 'per_unit', 'tetap'];

            if ($id <= 0 || $nama === '') {
                throw new Exception('Data jenis denda tidak valid.');
            }

            if (!in_array($kategori, $kategoriValid, true)) {
                throw new Exception('Kategori denda tidak valid.');
            }

            if (!in_array($satuan, $satuanValid, true)) {
                throw new Exception('Satuan denda tidak valid.');
            }

            if ($nominal <= 0) {
                throw new Exception('Nominal denda harus lebih dari 0.');
            }

            if (strlen($nama) > 100 || strlen($deskripsi) > 255) {
                throw new Exception('Panjang teks melebihi batas yang diizinkan.');
            }

            $stmt = $conn->prepare("
                UPDATE jenis_denda
                SET
                    nama_denda = ?,
                    kategori = ?,
                    nominal = ?,
                    satuan = ?,
                    deskripsi = ?
                WHERE id_jenis_denda = ?
            ");

            $stmt->bind_param(
                "ssdssi",
                $nama,
                $kategori,
                $nominal,
                $satuan,
                $deskripsi,
                $id
            );

            $stmt->execute();
            $stmt->close();

            setFlashDenda('success', 'Jenis denda berhasil diperbarui.');
            redirectDenda();
        }

        // ==================================
        // AKTIFKAN / NONAKTIFKAN JENIS DENDA
        // ==================================

        elseif ($action === 'toggle') {

            $id = (int) ($_POST['id_jenis_denda'] ?? 0);

            if ($id <= 0) {
                throw new Exception('ID jenis denda tidak valid.');
            }

            $stmt = $conn->prepare("
                UPDATE jenis_denda
                SET status = IF(status = 'aktif', 'nonaktif', 'aktif')
                WHERE id_jenis_denda = ?
            ");

            $stmt->bind_param("i", $id);
            $stmt->execute();

            if ($stmt->affected_rows < 0) {
                throw new Exception('Gagal mengubah status jenis denda.');
            }

            $stmt->close();

            setFlashDenda('success', 'Status jenis denda berhasil diperbarui.');
            redirectDenda();
        }

        // ==================================
        // HAPUS JENIS DENDA
        // ==================================

        elseif ($action === 'hapus') {

            $id = (int) ($_POST['id_jenis_denda'] ?? 0);

            if ($id <= 0) {
                throw new Exception('ID jenis denda tidak valid.');
            }

            // Cek apakah aturan pernah digunakan dalam tagihan
            $stmt = $conn->prepare("
                SELECT COUNT(*) AS total
                FROM denda
                WHERE id_jenis_denda = ?
            ");

            $stmt->bind_param("i", $id);
            $stmt->execute();

            $cek = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if ((int) $cek['total'] > 0) {
                throw new Exception(
                    'Jenis denda tidak dapat dihapus karena sudah digunakan dalam riwayat tagihan. Nonaktifkan saja.'
                );
            }

            $stmt = $conn->prepare("
                DELETE FROM jenis_denda
                WHERE id_jenis_denda = ?
            ");

            $stmt->bind_param("i", $id);
            $stmt->execute();
            $stmt->close();

            setFlashDenda('success', 'Jenis denda berhasil dihapus.');
            redirectDenda();
        }

        // ==================================
        // UPDATE STATUS PEMBAYARAN
        // ==================================

        elseif ($action === 'pembayaran') {

            $id = (int) ($_POST['id_denda'] ?? 0);
            $status = $_POST['status_pembayaran'] ?? '';

            if ($id <= 0 || !in_array($status, ['belum_bayar', 'lunas'], true)) {
                throw new Exception('Data pembayaran tidak valid.');
            }

            $stmt = $conn->prepare("
                UPDATE denda
                SET status_pembayaran = ?
                WHERE id_denda = ?
            ");

            $stmt->bind_param("si", $status, $id);
            $stmt->execute();
            $stmt->close();

            setFlashDenda('success', 'Status pembayaran berhasil diperbarui.');
            redirectDenda();
        }

        else {
            throw new Exception('Aksi tidak dikenali.');
        }

    } catch (Throwable $err) {

        setFlashDenda('error', $err->getMessage());
        redirectDenda();
    }
}

// ==========================================
// FLASH MESSAGE
// ==========================================

$flash = $_SESSION['flash_denda'] ?? null;
unset($_SESSION['flash_denda']);

// ==========================================
// DATA STATISTIK
// ==========================================

$statistik = [
    'total_aturan' => 0,
    'aturan_aktif' => 0,
    'total_tagihan' => 0,
    'belum_bayar' => 0,
    'sudah_bayar' => 0
];

$queryStatistik = $conn->query("
    SELECT
        (SELECT COUNT(*) FROM jenis_denda) AS total_aturan,

        (SELECT COUNT(*)
         FROM jenis_denda
         WHERE status = 'aktif') AS aturan_aktif,

        (SELECT COALESCE(SUM(subtotal), 0)
         FROM denda) AS total_tagihan,

        (SELECT COALESCE(SUM(subtotal), 0)
         FROM denda
         WHERE status_pembayaran = 'belum_bayar') AS belum_bayar,

        (SELECT COALESCE(SUM(subtotal), 0)
         FROM denda
         WHERE status_pembayaran = 'lunas') AS sudah_bayar
");

if ($queryStatistik) {
    $statistik = $queryStatistik->fetch_assoc();
}

// ==========================================
// DATA JENIS DENDA
// ==========================================

$jenisDenda = [];

$queryJenis = $conn->query("
    SELECT *
    FROM jenis_denda
    ORDER BY
        FIELD(kategori, 'terlambat', 'kerusakan', 'kehilangan'),
        id_jenis_denda DESC
");

if ($queryJenis) {
    while ($row = $queryJenis->fetch_assoc()) {
        $jenisDenda[] = $row;
    }
}

// ==========================================
// DATA RIWAYAT TAGIHAN
// ==========================================

$riwayatDenda = [];

$queryRiwayat = $conn->query("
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

        p.id_peminjaman,
        u.nama_lengkap,
        u.username

    FROM denda d

    LEFT JOIN jenis_denda jd
        ON d.id_jenis_denda = jd.id_jenis_denda

    LEFT JOIN pengembalian pg
        ON d.id_pengembalian = pg.id_pengembalian

    LEFT JOIN peminjaman p
        ON pg.id_peminjaman = p.id_peminjaman

    LEFT JOIN users u
        ON p.id_user = u.id_user

    ORDER BY d.id_denda DESC
");

if ($queryRiwayat) {
    while ($row = $queryRiwayat->fetch_assoc()) {
        $riwayatDenda[] = $row;
    }
}

// ==========================================
// LABEL KATEGORI DAN SATUAN
// ==========================================

function labelKategori($kategori)
{
    $labels = [
        'terlambat' => 'Keterlambatan',
        'kerusakan' => 'Kerusakan',
        'kehilangan' => 'Kehilangan'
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

?>

<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Manajemen Denda | Laboratory</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Playfair+Display:wght@600;700&display=swap" rel="stylesheet">

    <script src="https://unpkg.com/lucide@latest"></script>

    <style>
        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        body {
            background: #f5f1eb;
            color: #35251e;
            font-family: 'DM Sans', sans-serif;
        }

        .main-content {
            margin-left: 265px;
            padding: 35px;
            min-height: 100vh;
        }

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
            font-weight: 700;
            color: #35251e;
        }

        .page-subtitle {
            margin-top: 7px;
            font-size: 13px;
            color: #927d6e;
        }

        .header-date {
            background: #fff;
            border: 1px solid #e9dfd4;
            border-radius: 12px;
            padding: 12px 16px;
            color: #80604a;
            font-size: 12px;
            font-weight: 600;
            white-space: nowrap;
        }

        /* ALERT */

        .alert {
            padding: 15px 18px;
            border-radius: 12px;
            margin-bottom: 22px;
            font-size: 13px;
            font-weight: 600;
        }

        .alert-success {
            background: #e6f3e9;
            color: #28633c;
            border: 1px solid #c9e5d0;
        }

        .alert-error {
            background: #fbe9e5;
            color: #9b4132;
            border: 1px solid #efc9c0;
        }

        /* STATISTIC */

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 17px;
            margin-bottom: 28px;
        }

        .stat-card {
            background: #fff;
            border: 1px solid #eee5dc;
            border-radius: 16px;
            padding: 21px;
            box-shadow: 0 5px 18px rgba(64, 43, 29, .035);
        }

        .stat-top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 18px;
        }

        .stat-icon {
            width: 42px;
            height: 42px;
            border-radius: 12px;
            background: #f3e8dc;
            color: #805b40;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .stat-icon i {
            width: 20px;
            height: 20px;
        }

        .stat-label {
            color: #9a8778;
            font-size: 12px;
            font-weight: 600;
        }

        .stat-value {
            font-size: 23px;
            font-weight: 800;
            color: #35251e;
            overflow-wrap: anywhere;
        }

        .stat-description {
            font-size: 11px;
            color: #aa9a8c;
            margin-top: 6px;
        }

        /* SECTION */

        .section-card {
            background: #fff;
            border: 1px solid #eee5dc;
            border-radius: 17px;
            padding: 25px;
            margin-bottom: 25px;
            box-shadow: 0 5px 18px rgba(64, 43, 29, .035);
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

        .primary-button {
            border: none;
            background: #80604a;
            color: #fff;
            border-radius: 10px;
            padding: 12px 17px;
            font-family: inherit;
            font-size: 12px;
            font-weight: 700;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            cursor: pointer;
            transition: .2s;
        }

        .primary-button:hover {
            background: #5c4030;
            transform: translateY(-1px);
        }

        .primary-button i {
            width: 16px;
            height: 16px;
        }

        /* TABLE */

        .table-wrapper {
            width: 100%;
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 720px;
        }

        th {
            background: #f8f4ef;
            color: #8b7564;
            font-size: 10px;
            text-transform: uppercase;
            letter-spacing: 1px;
            text-align: left;
            padding: 14px;
            white-space: nowrap;
        }

        td {
            padding: 15px 14px;
            border-bottom: 1px solid #f0e9e2;
            font-size: 12px;
            color: #59473a;
            vertical-align: middle;
        }

        tbody tr:hover {
            background: #fcfaf7;
        }

        .table-main {
            font-weight: 700;
            color: #443126;
        }

        .table-sub {
            font-size: 11px;
            color: #a18e7e;
            margin-top: 5px;
        }

        .badge {
            display: inline-flex;
            align-items: center;
            padding: 6px 10px;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 700;
            white-space: nowrap;
        }

        .badge-terlambat {
            background: #fff0d9;
            color: #a36a19;
        }

        .badge-kerusakan {
            background: #fce9e5;
            color: #a64f3e;
        }

        .badge-kehilangan {
            background: #eee8f8;
            color: #7253a1;
        }

        .badge-aktif {
            background: #e6f3e9;
            color: #36744b;
        }

        .badge-nonaktif {
            background: #f1ece8;
            color: #88796e;
        }

        .badge-lunas {
            background: #e6f3e9;
            color: #36744b;
        }

        .badge-belum {
            background: #fff0d9;
            color: #a36a19;
        }

        /* ACTION */

        .action-group {
            display: flex;
            gap: 7px;
            align-items: center;
        }

        .icon-button {
            width: 33px;
            height: 33px;
            border: 1px solid #e9dfd4;
            border-radius: 9px;
            background: #fff;
            color: #80604a;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            transition: .2s;
        }

        .icon-button:hover {
            background: #f4ece4;
        }

        .icon-button i {
            width: 15px;
            height: 15px;
        }

        .icon-button.danger {
            color: #b34f42;
        }

        .icon-button.danger:hover {
            background: #fff0ed;
        }

        .payment-select {
            border: 1px solid #e8ddd2;
            border-radius: 8px;
            padding: 7px 9px;
            font-family: inherit;
            font-size: 11px;
            color: #59473a;
            background: #fff;
            cursor: pointer;
        }

        /* EMPTY */

        .empty-state {
            text-align: center;
            padding: 45px 15px;
            color: #a18e7e;
        }

        .empty-state i {
            width: 35px;
            height: 35px;
            margin-bottom: 12px;
            color: #c4a991;
        }

        .empty-state strong {
            display: block;
            color: #6f5a49;
            font-size: 13px;
            margin-bottom: 5px;
        }

        .empty-state p {
            font-size: 11px;
        }

        /* MODAL */

        .modal {
            position: fixed;
            inset: 0;
            background: rgba(35, 24, 18, .55);
            z-index: 999;
            display: none;
            align-items: center;
            justify-content: center;
            padding: 20px;
        }

        .modal.show {
            display: flex;
        }

        .modal-content {
            width: 100%;
            max-width: 520px;
            max-height: 90vh;
            overflow-y: auto;
            background: #fff;
            border-radius: 18px;
            padding: 27px;
            box-shadow: 0 20px 60px rgba(0,0,0,.2);
        }

        .modal-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 23px;
        }

        .modal-title {
            font-family: 'Playfair Display', serif;
            font-size: 22px;
            color: #35251e;
        }

        .close-modal {
            width: 32px;
            height: 32px;
            border: none;
            background: #f4eee8;
            color: #80604a;
            border-radius: 8px;
            cursor: pointer;
            font-size: 20px;
        }

        .form-group {
            margin-bottom: 17px;
        }

        .form-group label {
            display: block;
            font-size: 12px;
            font-weight: 700;
            color: #624b3b;
            margin-bottom: 8px;
        }

        .form-control {
            width: 100%;
            padding: 12px 13px;
            border: 1px solid #e8ddd2;
            border-radius: 9px;
            outline: none;
            background: #fff;
            color: #35251e;
            font-family: inherit;
            font-size: 12px;
        }

        .form-control:focus {
            border-color: #a47b59;
            box-shadow: 0 0 0 3px rgba(164,123,89,.1);
        }

        textarea.form-control {
            min-height: 85px;
            resize: vertical;
        }

        .form-row {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 13px;
        }

        .modal-actions {
            display: flex;
            justify-content: flex-end;
            gap: 9px;
            margin-top: 24px;
        }

        .secondary-button {
            padding: 11px 17px;
            border: 1px solid #e8ddd2;
            background: #fff;
            border-radius: 9px;
            color: #80604a;
            font-family: inherit;
            font-size: 12px;
            font-weight: 700;
            cursor: pointer;
        }

        .delete-form {
            display: inline;
        }

        .info-note {
            background: #f8f3ed;
            border: 1px solid #eee2d5;
            color: #806b59;
            border-radius: 10px;
            padding: 13px 15px;
            font-size: 11px;
            line-height: 1.7;
            margin-bottom: 20px;
        }

        @media(max-width:1100px) {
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

            .section-header {
                align-items: flex-start;
                flex-direction: column;
            }

            .form-row {
                grid-template-columns: 1fr;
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
            <h1 class="page-title">Manajemen Denda</h1>

            <p class="page-subtitle">
                Kelola aturan denda dan pantau pembayaran peminjaman alat.
            </p>
        </div>

        <div class="header-date">
            <i data-lucide="calendar-days" style="width:14px;height:14px;vertical-align:middle;"></i>
            <?= date('d F Y') ?>
        </div>

    </div>

    <!-- FLASH MESSAGE -->

    <?php if ($flash): ?>

        <div class="alert <?= $flash['type'] === 'success' ? 'alert-success' : 'alert-error' ?>">
            <?= e($flash['message']) ?>
        </div>

    <?php endif; ?>

    <!-- STATISTIK -->

    <div class="stats-grid">

        <div class="stat-card">
            <div class="stat-top">
                <span class="stat-label">Total Aturan Denda</span>
                <div class="stat-icon">
                    <i data-lucide="file-text"></i>
                </div>
            </div>

            <div class="stat-value">
                <?= number_format((int) $statistik['total_aturan']) ?>
            </div>

            <div class="stat-description">
                Seluruh aturan denda
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-top">
                <span class="stat-label">Aturan Aktif</span>
                <div class="stat-icon">
                    <i data-lucide="shield-check"></i>
                </div>
            </div>

            <div class="stat-value">
                <?= number_format((int) $statistik['aturan_aktif']) ?>
            </div>

            <div class="stat-description">
                Aturan yang digunakan sistem
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-top">
                <span class="stat-label">Total Tagihan</span>
                <div class="stat-icon">
                    <i data-lucide="wallet"></i>
                </div>
            </div>

            <div class="stat-value" style="font-size:20px;">
                <?= rupiah($statistik['total_tagihan']) ?>
            </div>

            <div class="stat-description">
                Akumulasi seluruh tagihan
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-top">
                <span class="stat-label">Belum Dibayar</span>
                <div class="stat-icon">
                    <i data-lucide="clock"></i>
                </div>
            </div>

            <div class="stat-value" style="font-size:20px;color:#a36a19;">
                <?= rupiah($statistik['belum_bayar']) ?>
            </div>

            <div class="stat-description">
                Total tagihan yang belum lunas
            </div>
        </div>

    </div>

    <!-- JENIS DENDA -->

    <section class="section-card">

        <div class="section-header">

            <div>
                <h2 class="section-title">Aturan Jenis Denda</h2>

                <p class="section-description">
                    Atur nominal denda berdasarkan kategori pelanggaran.
                </p>
            </div>

            <button class="primary-button" onclick="bukaModalTambah()">
                <i data-lucide="plus"></i>
                Tambah Jenis Denda
            </button>

        </div>

        <div class="info-note">
            <strong>Informasi:</strong>
            Aturan denda aktif akan digunakan pada proses pengembalian.
            Aturan yang sudah pernah digunakan dalam tagihan tidak dapat dihapus,
            tetapi dapat dinonaktifkan.
        </div>

        <div class="table-wrapper">

            <table>

                <thead>
                    <tr>
                        <th>No.</th>
                        <th>Nama Denda</th>
                        <th>Kategori</th>
                        <th>Nominal</th>
                        <th>Satuan</th>
                        <th>Status</th>
                        <th>Aksi</th>
                    </tr>
                </thead>

                <tbody>

                    <?php if (count($jenisDenda) > 0): ?>

                        <?php foreach ($jenisDenda as $index => $item): ?>

                            <tr>

                                <td><?= $index + 1 ?></td>

                                <td>
                                    <div class="table-main">
                                        <?= e($item['nama_denda']) ?>
                                    </div>

                                    <div class="table-sub">
                                        <?= e($item['deskripsi'] ?: 'Tidak ada deskripsi') ?>
                                    </div>
                                </td>

                                <td>
                                    <span class="badge badge-<?= e($item['kategori']) ?>">
                                        <?= e(labelKategori($item['kategori'])) ?>
                                    </span>
                                </td>

                                <td>
                                    <strong><?= rupiah($item['nominal']) ?></strong>
                                </td>

                                <td>
                                    <?= e(labelSatuan($item['satuan'])) ?>
                                </td>

                                <td>
                                    <?php if ($item['status'] === 'aktif'): ?>
                                        <span class="badge badge-aktif">Aktif</span>
                                    <?php else: ?>
                                        <span class="badge badge-nonaktif">Nonaktif</span>
                                    <?php endif; ?>
                                </td>

                                <td>

                                    <div class="action-group">

                                        <button
                                            type="button"
                                            class="icon-button"
                                            title="Edit"
                                            onclick='bukaModalEdit(<?= json_encode([
                                                "id" => (int) $item["id_jenis_denda"],
                                                "nama" => $item["nama_denda"],
                                                "kategori" => $item["kategori"],
                                                "nominal" => $item["nominal"],
                                                "satuan" => $item["satuan"],
                                                "deskripsi" => $item["deskripsi"]
                                            ], JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) ?>)'
                                        >
                                            <i data-lucide="pencil"></i>
                                        </button>

                                        <form method="POST" class="delete-form">
                                            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                            <input type="hidden" name="action" value="toggle">
                                            <input type="hidden" name="id_jenis_denda" value="<?= (int) $item['id_jenis_denda'] ?>">

                                            <button
                                                type="submit"
                                                class="icon-button"
                                                title="<?= $item['status'] === 'aktif' ? 'Nonaktifkan' : 'Aktifkan' ?>"
                                                onclick="return confirm('Yakin ingin mengubah status aturan denda ini?')"
                                            >
                                                <i data-lucide="<?= $item['status'] === 'aktif' ? 'power' : 'power-off' ?>"></i>
                                            </button>
                                        </form>

                                        <form method="POST" class="delete-form">
                                            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                            <input type="hidden" name="action" value="hapus">
                                            <input type="hidden" name="id_jenis_denda" value="<?= (int) $item['id_jenis_denda'] ?>">

                                            <button
                                                type="submit"
                                                class="icon-button danger"
                                                title="Hapus"
                                                onclick="return confirm('Yakin ingin menghapus aturan denda ini?')"
                                            >
                                                <i data-lucide="trash-2"></i>
                                            </button>
                                        </form>

                                    </div>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php else: ?>

                        <tr>
                            <td colspan="7">
                                <div class="empty-state">
                                    <i data-lucide="file-text"></i>
                                    <strong>Belum Ada Aturan Denda</strong>
                                    <p>Tambahkan aturan denda untuk mulai mengelola tagihan.</p>
                                </div>
                            </td>
                        </tr>

                    <?php endif; ?>

                </tbody>

            </table>

        </div>

    </section>

    <!-- RIWAYAT DENDA -->

    <section class="section-card">

        <div class="section-header">

            <div>
                <h2 class="section-title">Riwayat Tagihan Denda</h2>

                <p class="section-description">
                    Daftar tagihan yang dihasilkan dari proses pengembalian alat.
                </p>
            </div>

        </div>

        <div class="table-wrapper">

            <table>

                <thead>
                    <tr>
                        <th>No.</th>
                        <th>Peminjam</th>
                        <th>Jenis Denda</th>
                        <th>Jumlah</th>
                        <th>Nominal</th>
                        <th>Total</th>
                        <th>Tanggal</th>
                        <th>Pembayaran</th>
                    </tr>
                </thead>

                <tbody>

                    <?php if (count($riwayatDenda) > 0): ?>

                        <?php foreach ($riwayatDenda as $index => $item): ?>

                            <tr>

                                <td><?= $index + 1 ?></td>

                                <td>
                                    <div class="table-main">
                                        <?= e($item['nama_lengkap'] ?? 'Pengguna tidak ditemukan') ?>
                                    </div>

                                    <div class="table-sub">
                                        <?= e($item['username'] ?? '-') ?>
                                    </div>
                                </td>

                                <td>
                                    <div class="table-main">
                                        <?= e($item['nama_denda'] ?? 'Aturan tidak ditemukan') ?>
                                    </div>

                                    <div class="table-sub">
                                        <?= e(labelKategori($item['kategori'] ?? '-')) ?>
                                    </div>
                                </td>

                                <td>
                                    <?= number_format((int) $item['jumlah']) ?>
                                    <?= e(labelSatuan($item['satuan'] ?? '')) ?>
                                </td>

                                <td>
                                    <?= rupiah($item['nominal_satuan']) ?>
                                </td>

                                <td>
                                    <strong><?= rupiah($item['subtotal']) ?></strong>
                                </td>

                                <td>
                                    <?= $item['created_at'] ? date('d/m/Y', strtotime($item['created_at'])) : '-' ?>
                                </td>

                                <td>

                                    <form method="POST">

                                        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                        <input type="hidden" name="action" value="pembayaran">
                                        <input type="hidden" name="id_denda" value="<?= (int) $item['id_denda'] ?>">

                                        <select
                                            name="status_pembayaran"
                                            class="payment-select"
                                            onchange="if(confirm('Ubah status pembayaran tagihan ini?')) { this.form.submit(); } else { this.value = '<?= e($item['status_pembayaran']) ?>'; }"
                                        >

                                            <option
                                                value="belum_bayar"
                                                <?= $item['status_pembayaran'] === 'belum_bayar' ? 'selected' : '' ?>
                                            >
                                                Belum Bayar
                                            </option>

                                            <option
                                                value="lunas"
                                                <?= $item['status_pembayaran'] === 'lunas' ? 'selected' : '' ?>
                                            >
                                                Lunas
                                            </option>

                                        </select>

                                    </form>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php else: ?>

                        <tr>
                            <td colspan="8">

                                <div class="empty-state">
                                    <i data-lucide="receipt-text"></i>

                                    <strong>Belum Ada Riwayat Tagihan</strong>

                                    <p>
                                        Tagihan akan muncul setelah proses pengembalian menghasilkan denda.
                                    </p>
                                </div>

                            </td>
                        </tr>

                    <?php endif; ?>

                </tbody>

            </table>

        </div>

    </section>

</main>

<!-- ======================================
     MODAL TAMBAH / EDIT JENIS DENDA
====================================== -->

<div class="modal" id="modalDenda">

    <div class="modal-content">

        <div class="modal-header">

            <h2 class="modal-title" id="modalTitle">
                Tambah Jenis Denda
            </h2>

            <button
                type="button"
                class="close-modal"
                onclick="tutupModal()"
            >
                &times;
            </button>

        </div>

        <form method="POST" id="formDenda">

            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="action" id="formAction" value="tambah">
            <input type="hidden" name="id_jenis_denda" id="idJenisDenda">

            <div class="form-group">

                <label>Nama Jenis Denda</label>

                <input
                    type="text"
                    name="nama_denda"
                    id="namaDenda"
                    class="form-control"
                    placeholder="Contoh: Denda Keterlambatan"
                    maxlength="100"
                    required
                >

            </div>

            <div class="form-row">

                <div class="form-group">

                    <label>Kategori Denda</label>

                    <select
                        name="kategori"
                        id="kategoriDenda"
                        class="form-control"
                        required
                    >
                        <option value="">Pilih Kategori</option>
                        <option value="terlambat">Keterlambatan</option>
                        <option value="kerusakan">Kerusakan</option>
                        <option value="kehilangan">Kehilangan</option>
                    </select>

                </div>

                <div class="form-group">

                    <label>Satuan Denda</label>

                    <select
                        name="satuan"
                        id="satuanDenda"
                        class="form-control"
                        required
                    >
                        <option value="">Pilih Satuan</option>
                        <option value="per_hari">Per Hari</option>
                        <option value="per_unit">Per Unit</option>
                        <option value="tetap">Tetap</option>
                    </select>

                </div>

            </div>

            <div class="form-group">

                <label>Nominal Denda (Rp)</label>

                <input
                    type="number"
                    name="nominal"
                    id="nominalDenda"
                    class="form-control"
                    min="1"
                    step="0.01"
                    placeholder="Contoh: 5000"
                    required
                >

            </div>

            <div class="form-group">

                <label>Deskripsi</label>

                <textarea
                    name="deskripsi"
                    id="deskripsiDenda"
                    class="form-control"
                    maxlength="255"
                    placeholder="Keterangan aturan denda..."
                ></textarea>

            </div>

            <div class="modal-actions">

                <button
                    type="button"
                    class="secondary-button"
                    onclick="tutupModal()"
                >
                    Batal
                </button>

                <button type="submit" class="primary-button">
                    <i data-lucide="save"></i>
                    Simpan Data
                </button>

            </div>

        </form>

    </div>

</div>

<script>
    // ======================================
    // MODAL TAMBAH
    // ======================================

    function bukaModalTambah() {

        document.getElementById('modalTitle').textContent = 'Tambah Jenis Denda';

        document.getElementById('formAction').value = 'tambah';

        document.getElementById('formDenda').reset();

        document.getElementById('idJenisDenda').value = '';

        document.getElementById('modalDenda').classList.add('show');
    }

    // ======================================
    // MODAL EDIT
    // ======================================

    function bukaModalEdit(data) {

        document.getElementById('modalTitle').textContent = 'Edit Jenis Denda';

        document.getElementById('formAction').value = 'edit';

        document.getElementById('idJenisDenda').value = data.id;

        document.getElementById('namaDenda').value = data.nama;

        document.getElementById('kategoriDenda').value = data.kategori;

        document.getElementById('nominalDenda').value = data.nominal;

        document.getElementById('satuanDenda').value = data.satuan;

        document.getElementById('deskripsiDenda').value = data.deskripsi || '';

        document.getElementById('modalDenda').classList.add('show');
    }

    // ======================================
    // TUTUP MODAL
    // ======================================

    function tutupModal() {
        document.getElementById('modalDenda').classList.remove('show');
    }

    document.getElementById('modalDenda').addEventListener('click', function(event) {
        if (event.target === this) {
            tutupModal();
        }
    });

    document.addEventListener('keydown', function(event) {
        if (event.key === 'Escape') {
            tutupModal();
        }
    });

    // ======================================
    // ICON
    // ======================================

    if (typeof lucide !== 'undefined') {
        lucide.createIcons();
    }
</script>

</body>
</html>
