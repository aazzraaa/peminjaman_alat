
<?php
session_start();
require_once "../config/koneksi.php";

// Proteksi khusus admin
if (
    !isset($_SESSION['id_user']) ||
    !isset($_SESSION['role']) ||
    $_SESSION['role'] !== 'admin'
) {
    header("Location: ../auth/login.php");
    exit;
}

function e($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function hitungData($conn, $sql) {
    $result = mysqli_query($conn, $sql);

    if (!$result) return 0;

    $data = mysqli_fetch_assoc($result);
    return (int)($data['total'] ?? 0);
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Flash message
$pesan = '';
$jenisPesan = 'success';

if (isset($_SESSION['flash_message'])) {
    $pesan = $_SESSION['flash_message']['pesan'];
    $jenisPesan = $_SESSION['flash_message']['jenis'];
    unset($_SESSION['flash_message']);
}

// Fungsi redirect dengan pesan
function redirectPesan($pesan, $jenis = 'success') {
    $_SESSION['flash_message'] = [
        'pesan' => $pesan,
        'jenis' => $jenis
    ];

    header("Location: alat.php");
    exit;
}

// PROSES FORM
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $token = $_POST['csrf_token'] ?? '';

    if (!hash_equals($_SESSION['csrf_token'], $token)) {
        redirectPesan('Permintaan tidak valid. Silakan coba kembali.', 'error');
    }

    $aksi = $_POST['aksi'] ?? '';

    // TAMBAH ALAT
    if ($aksi === 'tambah' || $aksi === 'edit') {

        $id = (int)($_POST['id_alat'] ?? 0);
        $idKategori = (int)($_POST['id_kategori'] ?? 0);
        $kode = strtoupper(trim($_POST['kode_alat'] ?? ''));
        $barcode = trim($_POST['barcode'] ?? '');
        $nama = trim($_POST['nama_alat'] ?? '');
        $stokInput = $_POST['stok'] ?? '';
        $kondisi = $_POST['kondisi'] ?? '';
        $keterangan = trim($_POST['keterangan'] ?? '');

        // Validasi
        if (
            $idKategori <= 0 ||
            $kode === '' ||
            $nama === '' ||
            $stokInput === '' ||
            !ctype_digit((string)$stokInput)
        ) {
            redirectPesan('Lengkapi data alat dengan benar.', 'error');
        }

        $stok = (int)$stokInput;

        if ($stok < 0) {
            redirectPesan('Stok tidak boleh bernilai negatif.', 'error');
        }

        if (strlen($kode) > 20 || strlen($barcode) > 30 || mb_strlen($nama) > 100 || mb_strlen($keterangan) > 255) {
            redirectPesan('Ada data yang melebihi batas karakter.', 'error');
        }

        $daftarKondisi = ['baik', 'rusak ringan', 'rusak berat'];

        if (!in_array($kondisi, $daftarKondisi, true)) {
            redirectPesan('Kondisi alat tidak valid.', 'error');
        }

        // Pastikan kategori tersedia
        $cekKategori = mysqli_prepare(
            $conn,
            "SELECT id_kategori FROM kategori WHERE id_kategori = ?"
        );

        mysqli_stmt_bind_param($cekKategori, "i", $idKategori);
        mysqli_stmt_execute($cekKategori);
        $hasilKategori = mysqli_stmt_get_result($cekKategori);
        $kategoriAda = mysqli_num_rows($hasilKategori) > 0;
        mysqli_stmt_close($cekKategori);

        if (!$kategoriAda) {
            redirectPesan('Kategori yang dipilih tidak ditemukan.', 'error');
        }

        // Kosongkan barcode menjadi NULL
        $barcode = $barcode === '' ? null : $barcode;
        $keterangan = $keterangan === '' ? null : $keterangan;

        if ($aksi === 'tambah') {

            $stmt = mysqli_prepare(
                $conn,
                "INSERT INTO alat
                (id_kategori, kode_alat, barcode, nama_alat, stok, kondisi, keterangan)
                VALUES (?, ?, ?, ?, ?, ?, ?)"
            );

            mysqli_stmt_bind_param(
                $stmt,
                "isssiss",
                $idKategori,
                $kode,
                $barcode,
                $nama,
                $stok,
                $kondisi,
                $keterangan
            );

            if (mysqli_stmt_execute($stmt)) {
                mysqli_stmt_close($stmt);
                redirectPesan('Data alat berhasil ditambahkan.');
            }

            $error = mysqli_stmt_errno($stmt);
            mysqli_stmt_close($stmt);

            redirectPesan(
                $error == 1062
                    ? 'Kode alat atau barcode sudah digunakan.'
                    : 'Gagal menambahkan data alat.',
                'error'
            );
        }

        // EDIT ALAT
        if ($id <= 0) {
            redirectPesan('ID alat tidak valid.', 'error');
        }

        $stmt = mysqli_prepare(
            $conn,
            "UPDATE alat
             SET id_kategori = ?, kode_alat = ?, barcode = ?,
                 nama_alat = ?, stok = ?, kondisi = ?, keterangan = ?
             WHERE id_alat = ?"
        );

        mysqli_stmt_bind_param(
            $stmt,
            "isssissi",
            $idKategori,
            $kode,
            $barcode,
            $nama,
            $stok,
            $kondisi,
            $keterangan,
            $id
        );

        if (mysqli_stmt_execute($stmt)) {
            mysqli_stmt_close($stmt);
            redirectPesan('Data alat berhasil diperbarui.');
        }

        $error = mysqli_stmt_errno($stmt);
        mysqli_stmt_close($stmt);

        redirectPesan(
            $error == 1062
                ? 'Kode alat atau barcode sudah digunakan.'
                : 'Gagal memperbarui data alat.',
            'error'
        );
    }

    // HAPUS ALAT
    elseif ($aksi === 'hapus') {

        $id = (int)($_POST['id_alat'] ?? 0);

        if ($id <= 0) {
            redirectPesan('ID alat tidak valid.', 'error');
        }

        // Cek apakah alat pernah digunakan dalam transaksi
        $stmtCek = mysqli_prepare(
            $conn,
            "SELECT COUNT(*) AS total
             FROM peminjaman
             WHERE id_alat = ?"
        );

        mysqli_stmt_bind_param($stmtCek, "i", $id);
        mysqli_stmt_execute($stmtCek);
        $hasilCek = mysqli_stmt_get_result($stmtCek);
        $dataCek = mysqli_fetch_assoc($hasilCek);
        mysqli_stmt_close($stmtCek);

        if ((int)$dataCek['total'] > 0) {
            redirectPesan(
                'Alat tidak bisa dihapus karena sudah tercatat dalam transaksi peminjaman.',
                'error'
            );
        }

        $stmt = mysqli_prepare(
            $conn,
            "DELETE FROM alat WHERE id_alat = ?"
        );

        mysqli_stmt_bind_param($stmt, "i", $id);
        mysqli_stmt_execute($stmt);

        $berhasil = mysqli_stmt_affected_rows($stmt) > 0;
        mysqli_stmt_close($stmt);

        redirectPesan(
            $berhasil ? 'Data alat berhasil dihapus.' : 'Data alat tidak ditemukan.',
            $berhasil ? 'success' : 'error'
        );
    }
}

// DATA STATISTIK
$totalAlat = hitungData($conn, "
    SELECT COUNT(*) AS total FROM alat
");

$totalStok = hitungData($conn, "
    SELECT COALESCE(SUM(stok), 0) AS total FROM alat
");

$totalKategori = hitungData($conn, "
    SELECT COUNT(DISTINCT id_kategori) AS total FROM alat
");

$totalRusak = hitungData($conn, "
    SELECT COUNT(*) AS total
    FROM alat
    WHERE kondisi != 'baik'
");

// Ambil kategori untuk dropdown
$resultKategori = mysqli_query(
    $conn,
    "SELECT id_kategori, nama_kategori
     FROM kategori
     ORDER BY nama_kategori ASC"
);

$daftarKategori = [];

while ($kategori = mysqli_fetch_assoc($resultKategori)) {
    $daftarKategori[] = $kategori;
}

// MODE EDIT
$alatEdit = null;

if (isset($_GET['edit'])) {
    $idEdit = (int)$_GET['edit'];

    $stmtEdit = mysqli_prepare(
        $conn,
        "SELECT * FROM alat WHERE id_alat = ?"
    );

    mysqli_stmt_bind_param($stmtEdit, "i", $idEdit);
    mysqli_stmt_execute($stmtEdit);

    $hasilEdit = mysqli_stmt_get_result($stmtEdit);
    $alatEdit = mysqli_fetch_assoc($hasilEdit);

    mysqli_stmt_close($stmtEdit);
}

// PENCARIAN
$keyword = trim($_GET['cari'] ?? '');
$filterKategori = (int)($_GET['kategori'] ?? 0);

$sql = "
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
    LEFT JOIN kategori k ON a.id_kategori = k.id_kategori
    WHERE 1=1
";

$parameter = [];
$tipe = '';

if ($keyword !== '') {
    $sql .= " AND (
        a.nama_alat LIKE ?
        OR a.kode_alat LIKE ?
        OR a.barcode LIKE ?
    )";

    $cari = "%{$keyword}%";

    $parameter[] = $cari;
    $parameter[] = $cari;
    $parameter[] = $cari;

    $tipe .= 'sss';
}

if ($filterKategori > 0) {
    $sql .= " AND a.id_kategori = ?";
    $parameter[] = $filterKategori;
    $tipe .= 'i';
}

$sql .= " ORDER BY a.id_alat DESC";

$stmtAlat = mysqli_prepare($conn, $sql);

if (!empty($parameter)) {
    mysqli_stmt_bind_param($stmtAlat, $tipe, ...$parameter);
}

mysqli_stmt_execute($stmtAlat);
$resultAlat = mysqli_stmt_get_result($stmtAlat);
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Data Alat | Admin Panel</title>

    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Playfair+Display:wght@600;700&display=swap" rel="stylesheet">

    <script src="https://unpkg.com/lucide@latest"></script>

    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            background: #f5f0e9;
            color: #493326;
            font-family: 'DM Sans', sans-serif;
        }

        .main-content {
            margin-left: 260px;
            padding: 35px;
            min-height: 100vh;
        }

        .topbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 27px;
        }

        .breadcrumb {
            font-size: 11px;
            color: #a18b7a;
            margin-bottom: 8px;
        }

        .topbar h1 {
            font-family: 'Playfair Display', serif;
            font-size: 29px;
        }

        .topbar p {
            color: #927e6f;
            font-size: 13px;
            margin-top: 6px;
        }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 16px;
            margin-bottom: 25px;
        }

        .stat-card {
            background: #fffdf9;
            border: 1px solid #eee3d8;
            border-radius: 13px;
            padding: 20px;
        }

        .stat-icon {
            width: 40px;
            height: 40px;
            border-radius: 10px;
            background: #f0e3d7;
            color: #76513c;
            display: flex;
            align-items: center;
            justify-content: center;
            margin-bottom: 14px;
        }

        .stat-number {
            font-size: 27px;
            font-weight: 800;
        }

        .stat-label {
            color: #927e6f;
            font-size: 12px;
            margin-top: 5px;
        }

        .content-grid {
            display: grid;
            grid-template-columns: 340px minmax(0, 1fr);
            gap: 20px;
            align-items: start;
        }

        .panel {
            background: #fffdf9;
            border: 1px solid #eee3d8;
            border-radius: 14px;
            padding: 22px;
            box-shadow: 0 4px 15px rgba(70,45,30,.03);
        }

        .panel h3 {
            font-size: 16px;
            margin-bottom: 7px;
        }

        .panel-desc {
            font-size: 11px;
            color: #a18b7a;
            line-height: 1.6;
            margin-bottom: 22px;
        }

        .form-group {
            margin-bottom: 16px;
        }

        .form-group label {
            display: block;
            font-size: 12px;
            font-weight: 700;
            margin-bottom: 8px;
        }

        .form-group input,
        .form-group select,
        .form-group textarea {
            width: 100%;
            padding: 11px 12px;
            border: 1px solid #e6d9cc;
            background: #fffefa;
            border-radius: 8px;
            color: #493326;
            font-family: inherit;
            font-size: 12px;
            outline: none;
        }

        .form-group input:focus,
        .form-group select:focus,
        .form-group textarea:focus {
            border-color: #a47b5b;
            box-shadow: 0 0 0 3px rgba(164,123,91,.1);
        }

        .form-group textarea {
            resize: vertical;
            min-height: 75px;
        }

        .btn {
            border: none;
            border-radius: 8px;
            padding: 10px 14px;
            font-family: inherit;
            font-size: 11px;
            font-weight: 700;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 7px;
            text-decoration: none;
            transition: .2s;
        }

        .btn-primary {
            background: #76513c;
            color: white;
            width: 100%;
        }

        .btn-primary:hover {
            background: #493326;
        }

        .btn-cancel {
            background: #eee5dc;
            color: #76513c;
            width: 100%;
            margin-top: 9px;
        }

        .btn-search {
            background: #76513c;
            color: white;
        }

        .btn-reset {
            background: #eee5dc;
            color: #76513c;
        }

        .btn-edit {
            background: #f2e7d8;
            color: #956a36;
            padding: 8px;
        }

        .btn-delete {
            background: #f8e6e2;
            color: #b14f43;
            padding: 8px;
        }

        .alert {
            padding: 13px 16px;
            border-radius: 9px;
            font-size: 12px;
            margin-bottom: 20px;
        }

        .alert-success {
            background: #e5f1e5;
            color: #4e8157;
            border: 1px solid #cfe5d0;
        }

        .alert-error {
            background: #fae7e3;
            color: #aa5147;
            border: 1px solid #f1d1ca;
        }

        .table-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 18px;
        }

        .table-heading h3 {
            margin: 0;
        }

        .table-heading span {
            font-size: 11px;
            color: #a18b7a;
        }

        .search-form {
            display: flex;
            gap: 8px;
            margin-bottom: 18px;
            flex-wrap: wrap;
        }

        .search-form input,
        .search-form select {
            flex: 1;
            min-width: 120px;
            padding: 10px;
            border: 1px solid #e6d9cc;
            border-radius: 8px;
            font-family: inherit;
            font-size: 11px;
            background: #fffefa;
            color: #493326;
            outline: none;
        }

        .table-wrapper {
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 730px;
        }

        th {
            background: #faf6f0;
            color: #a18b7a;
            font-size: 10px;
            text-align: left;
            text-transform: uppercase;
            letter-spacing: .5px;
            padding: 13px 10px;
        }

        td {
            padding: 14px 10px;
            border-bottom: 1px solid #f0e9e1;
            font-size: 11px;
            color: #654c3b;
            vertical-align: middle;
        }

        tbody tr:last-child td {
            border-bottom: none;
        }

        .alat-name {
            font-weight: 700;
            color: #493326;
        }

        .alat-code {
            color: #a18b7a;
            font-size: 10px;
            margin-top: 4px;
        }

        .stock-badge {
            display: inline-block;
            padding: 6px 9px;
            border-radius: 20px;
            background: #f0e7de;
            color: #76513c;
            font-weight: 700;
            font-size: 10px;
        }

        .condition {
            display: inline-block;
            padding: 6px 9px;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 700;
        }

        .condition-baik {
            background: #e5f1e5;
            color: #4e8157;
        }

        .condition-ringan {
            background: #fff1d9;
            color: #a66b1d;
        }

        .condition-berat {
            background: #fae7e3;
            color: #aa5147;
        }

        .action-buttons {
            display: flex;
            gap: 6px;
        }

        .empty-state {
            padding: 35px;
            text-align: center;
            color: #a18b7a;
            font-size: 12px;
        }

        .empty-state i {
            display: block;
            margin: 0 auto 10px;
        }

        @media(max-width: 1250px) {
            .content-grid {
                grid-template-columns: 1fr;
            }
        }

        @media(max-width: 1000px) {
            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
            }
        }

        @media(max-width: 850px) {
            .main-content {
                margin-left: 220px;
                padding: 22px 15px;
            }

            .topbar h1 {
                font-size: 24px;
            }
        }

        @media(max-width: 500px) {
            .stats-grid {
                grid-template-columns: 1fr;
            }
        }
    </style>
</head>

<body>

<?php include "sidebar.php"; ?>

<main class="main-content">

    <div class="topbar">
        <div>
            <div class="breadcrumb">ADMIN / DATA MASTER / ALAT</div>
            <h1>Data Alat</h1>
            <p>Kelola inventaris dan kondisi alat laboratorium.</p>
        </div>
    </div>

    <?php if ($pesan !== ''): ?>
        <div class="alert <?= $jenisPesan === 'success' ? 'alert-success' : 'alert-error' ?>">
            <?= e($pesan) ?>
        </div>
    <?php endif; ?>

    <section class="stats-grid">

        <div class="stat-card">
            <div class="stat-icon">
                <i data-lucide="package"></i>
            </div>
            <div class="stat-number"><?= $totalAlat ?></div>
            <div class="stat-label">Jenis Alat</div>
        </div>

        <div class="stat-card">
            <div class="stat-icon">
                <i data-lucide="boxes"></i>
            </div>
            <div class="stat-number"><?= $totalStok ?></div>
            <div class="stat-label">Total Stok Alat</div>
        </div>

        <div class="stat-card">
            <div class="stat-icon">
                <i data-lucide="layers"></i>
            </div>
            <div class="stat-number"><?= $totalKategori ?></div>
            <div class="stat-label">Kategori Terpakai</div>
        </div>

        <div class="stat-card">
            <div class="stat-icon">
                <i data-lucide="alert-triangle"></i>
            </div>
            <div class="stat-number"><?= $totalRusak ?></div>
            <div class="stat-label">Jenis Alat Bermasalah</div>
        </div>

    </section>

    <section class="content-grid">

        <!-- FORM TAMBAH / EDIT -->
        <div class="panel">

            <h3>
                <?= $alatEdit ? 'Edit Data Alat' : 'Tambah Alat Baru' ?>
            </h3>

            <p class="panel-desc">
                <?= $alatEdit
                    ? 'Perbarui informasi alat yang dipilih.'
                    : 'Masukkan informasi alat laboratorium ke dalam inventaris.' ?>
            </p>

            <?php if (count($daftarKategori) === 0): ?>

                <div class="alert alert-error">
                    Belum ada kategori alat. Tambahkan kategori terlebih dahulu.
                </div>

            <?php else: ?>

                <form method="POST" action="alat.php">

                    <input type="hidden" name="csrf_token"
                           value="<?= e($_SESSION['csrf_token']) ?>">

                    <input type="hidden" name="aksi"
                           value="<?= $alatEdit ? 'edit' : 'tambah' ?>">

                    <?php if ($alatEdit): ?>
                        <input type="hidden" name="id_alat"
                               value="<?= (int)$alatEdit['id_alat'] ?>">
                    <?php endif; ?>

                    <div class="form-group">
                        <label>Kategori Alat *</label>
                        <select name="id_kategori" required>
                            <option value="">-- Pilih Kategori --</option>

                            <?php foreach ($daftarKategori as $kategori): ?>
                                <option
                                    value="<?= (int)$kategori['id_kategori'] ?>"
                                    <?= isset($alatEdit['id_kategori']) &&
                                        (int)$alatEdit['id_kategori'] === (int)$kategori['id_kategori']
                                        ? 'selected' : '' ?>
                                >
                                    <?= e($kategori['nama_kategori']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-group">
                        <label>Kode Alat *</label>
                        <input
                            type="text"
                            name="kode_alat"
                            maxlength="20"
                            placeholder="Contoh: ALT-001"
                            value="<?= e($alatEdit['kode_alat'] ?? '') ?>"
                            required
                        >
                    </div>

                    <div class="form-group">
                        <label>Barcode</label>
                        <input
                            type="text"
                            name="barcode"
                            maxlength="30"
                            placeholder="Masukkan nomor barcode (opsional)"
                            value="<?= e($alatEdit['barcode'] ?? '') ?>"
                        >
                    </div>

                    <div class="form-group">
                        <label>Nama Alat *</label>
                        <input
                            type="text"
                            name="nama_alat"
                            maxlength="100"
                            placeholder="Contoh: Mikroskop"
                            value="<?= e($alatEdit['nama_alat'] ?? '') ?>"
                            required
                        >
                    </div>

                    <div class="form-group">
                        <label>Jumlah Stok *</label>
                        <input
                            type="number"
                            name="stok"
                            min="0"
                            placeholder="Masukkan jumlah stok"
                            value="<?= e($alatEdit['stok'] ?? '0') ?>"
                            required
                        >
                    </div>

                    <div class="form-group">
                        <label>Kondisi Alat *</label>
                        <select name="kondisi" required>
                            <option value="baik"
                                <?= ($alatEdit['kondisi'] ?? 'baik') === 'baik' ? 'selected' : '' ?>>
                                Baik
                            </option>

                            <option value="rusak ringan"
                                <?= ($alatEdit['kondisi'] ?? '') === 'rusak ringan' ? 'selected' : '' ?>>
                                Rusak Ringan
                            </option>

                            <option value="rusak berat"
                                <?= ($alatEdit['kondisi'] ?? '') === 'rusak berat' ? 'selected' : '' ?>>
                                Rusak Berat
                            </option>
                        </select>
                    </div>

                    <div class="form-group">
                        <label>Keterangan</label>
                        <textarea
                            name="keterangan"
                            maxlength="255"
                            placeholder="Keterangan tambahan tentang alat..."
                        ><?= e($alatEdit['keterangan'] ?? '') ?></textarea>
                    </div>

                    <button type="submit" class="btn btn-primary">
                        <i data-lucide="<?= $alatEdit ? 'save' : 'plus-circle' ?>"></i>
                        <?= $alatEdit ? 'Simpan Perubahan' : 'Tambah Alat' ?>
                    </button>

                    <?php if ($alatEdit): ?>
                        <a href="alat.php" class="btn btn-cancel">
                            Batal Edit
                        </a>
                    <?php endif; ?>

                </form>

            <?php endif; ?>

        </div>

        <!-- TABEL DATA ALAT -->
        <div class="panel">

            <div class="table-heading">
                <h3>Daftar Inventaris Alat</h3>
                <span><?= mysqli_num_rows($resultAlat) ?> data ditemukan</span>
            </div>

            <form method="GET" class="search-form">

                <input
                    type="text"
                    name="cari"
                    placeholder="Cari nama, kode, barcode..."
                    value="<?= e($keyword) ?>"
                >

                <select name="kategori">
                    <option value="0">Semua Kategori</option>

                    <?php foreach ($daftarKategori as $kategori): ?>
                        <option
                            value="<?= (int)$kategori['id_kategori'] ?>"
                            <?= $filterKategori === (int)$kategori['id_kategori'] ? 'selected' : '' ?>
                        >
                            <?= e($kategori['nama_kategori']) ?>
                        </option>
                    <?php endforeach; ?>

                </select>

                <button type="submit" class="btn btn-search">
                    <i data-lucide="search"></i>
                    Cari
                </button>

                <?php if ($keyword !== '' || $filterKategori > 0): ?>
                    <a href="alat.php" class="btn btn-reset">Reset</a>
                <?php endif; ?>

            </form>

            <div class="table-wrapper">
                <table>

                    <thead>
                        <tr>
                            <th>Informasi Alat</th>
                            <th>Kategori</th>
                            <th>Barcode</th>
                            <th>Stok</th>
                            <th>Kondisi</th>
                            <th>Aksi</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php if (mysqli_num_rows($resultAlat) > 0): ?>

                        <?php while ($row = mysqli_fetch_assoc($resultAlat)): ?>

                            <?php
                            $classKondisi = 'condition-baik';

                            if ($row['kondisi'] === 'rusak ringan') {
                                $classKondisi = 'condition-ringan';
                            } elseif ($row['kondisi'] === 'rusak berat') {
                                $classKondisi = 'condition-berat';
                            }
                            ?>

                            <tr>

                                <td>
                                    <div class="alat-name">
                                        <?= e($row['nama_alat']) ?>
                                    </div>

                                    <div class="alat-code">
                                        <?= e($row['kode_alat']) ?>
                                    </div>
                                </td>

                                <td><?= e($row['nama_kategori']) ?></td>

                                <td><?= e($row['barcode'] ?: '-') ?></td>

                                <td>
                                    <span class="stock-badge">
                                        <?= (int)$row['stok'] ?> Unit
                                    </span>
                                </td>

                                <td>
                                    <span class="condition <?= $classKondisi ?>">
                                        <?= e(ucwords($row['kondisi'])) ?>
                                    </span>
                                </td>

                                <td>
                                    <div class="action-buttons">

                                        <a
                                            href="alat.php?edit=<?= (int)$row['id_alat'] ?>"
                                            class="btn btn-edit"
                                            title="Edit alat"
                                        >
                                            <i data-lucide="pencil"></i>
                                        </a>

                                        <form method="POST" action="alat.php"
                                              onsubmit="return confirm('Yakin ingin menghapus alat ini?')">

                                            <input type="hidden" name="csrf_token"
                                                   value="<?= e($_SESSION['csrf_token']) ?>">

                                            <input type="hidden" name="aksi" value="hapus">

                                            <input type="hidden" name="id_alat"
                                                   value="<?= (int)$row['id_alat'] ?>">

                                            <button type="submit"
                                                    class="btn btn-delete"
                                                    title="Hapus alat">
                                                <i data-lucide="trash-2"></i>
                                            </button>

                                        </form>

                                    </div>
                                </td>

                            </tr>

                        <?php endwhile; ?>

                    <?php else: ?>

                        <tr>
                            <td colspan="6">
                                <div class="empty-state">
                                    <i data-lucide="package-open"></i>
                                    <strong>Data alat belum tersedia</strong>
                                    <p>Tambahkan alat melalui formulir di sebelah kiri.</p>
                                </div>
                            </td>
                        </tr>

                    <?php endif; ?>

                    </tbody>

                </table>
            </div>

        </div>

    </section>

</main>

<script>
    lucide.createIcons();
</script>

</body>
</html>

<?php
mysqli_stmt_close($stmtAlat);
?>
