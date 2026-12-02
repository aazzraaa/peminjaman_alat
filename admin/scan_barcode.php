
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
// FUNGSI
// ==========================================

function e($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function kondisiLabel($kondisi)
{
    $labels = [
        'baik' => 'Baik',
        'rusak ringan' => 'Rusak Ringan',
        'rusak berat' => 'Rusak Berat'
    ];

    return $labels[$kondisi] ?? ucfirst($kondisi);
}

function redirectScan($url)
{
    header("Location: " . $url);
    exit;
}

// ==========================================
// CSRF
// ==========================================

if (empty($_SESSION['csrf_scan'])) {
    $_SESSION['csrf_scan'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['csrf_scan'];

// ==========================================
// VARIABEL
// ==========================================

$kodeScan = '';
$barcodeBaru = '';
$alatDitemukan = null;
$tampilkanFormDaftar = false;
$error = '';
$pesanSukses = '';

// ==========================================
// AMBIL DATA KATEGORI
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
// AMBIL ALAT BERDASARKAN ID (SETELAH DAFTAR)
// ==========================================

if (isset($_GET['id']) && (int) $_GET['id'] > 0) {

    $idAlat = (int) $_GET['id'];

    $stmt = $conn->prepare("
        SELECT
            a.*,
            k.nama_kategori
        FROM alat a
        LEFT JOIN kategori k ON a.id_kategori = k.id_kategori
        WHERE a.id_alat = ?
        LIMIT 1
    ");

    $stmt->bind_param("i", $idAlat);
    $stmt->execute();

    $alatDitemukan = $stmt->get_result()->fetch_assoc();

    $stmt->close();

    if (isset($_GET['registered']) && $_GET['registered'] == '1') {
        $pesanSukses = 'Alat baru berhasil didaftarkan ke inventaris.';
    }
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
        // AKSI SCAN BARCODE
        // ==================================

        if ($action === 'scan') {

            $kodeScan = trim($_POST['kode_scan'] ?? '');

            if ($kodeScan === '') {
                throw new Exception('Silakan scan barcode terlebih dahulu.');
            }

            if (strlen($kodeScan) > 30) {
                throw new Exception('Barcode melebihi batas 30 karakter.');
            }

            $stmt = $conn->prepare("
                SELECT
                    a.*,
                    k.nama_kategori
                FROM alat a
                LEFT JOIN kategori k ON a.id_kategori = k.id_kategori
                WHERE a.barcode = ?
                   OR a.kode_alat = ?
                LIMIT 1
            ");

            $stmt->bind_param("ss", $kodeScan, $kodeScan);
            $stmt->execute();

            $result = $stmt->get_result();

            if ($result->num_rows > 0) {

                $alatDitemukan = $result->fetch_assoc();

            } else {

                // Barcode belum terdaftar
                $barcodeBaru = $kodeScan;
                $tampilkanFormDaftar = true;

            }

            $stmt->close();
        }

        // ==================================
        // AKSI DAFTARKAN ALAT BARU
        // ==================================

        elseif ($action === 'daftar') {

            $barcode = trim($_POST['barcode'] ?? '');
            $namaAlat = trim($_POST['nama_alat'] ?? '');
            $idKategori = (int) ($_POST['id_kategori'] ?? 0);
            $stok = (int) ($_POST['stok'] ?? 0);
            $kondisi = $_POST['kondisi'] ?? 'baik';
            $keterangan = trim($_POST['keterangan'] ?? '');

            $kondisiValid = ['baik', 'rusak ringan', 'rusak berat'];

            if ($barcode === '' || strlen($barcode) > 30) {
                throw new Exception('Barcode tidak valid.');
            }

            if ($namaAlat === '') {
                throw new Exception('Nama alat wajib diisi.');
            }

            if (strlen($namaAlat) > 100) {
                throw new Exception('Nama alat maksimal 100 karakter.');
            }

            if ($idKategori <= 0) {
                throw new Exception('Silakan pilih kategori alat.');
            }

            if ($stok < 0) {
                throw new Exception('Stok tidak boleh kurang dari 0.');
            }

            if (!in_array($kondisi, $kondisiValid, true)) {
                throw new Exception('Kondisi alat tidak valid.');
            }

            if (strlen($keterangan) > 255) {
                throw new Exception('Keterangan maksimal 255 karakter.');
            }

            // Cek kategori
            $stmt = $conn->prepare("
                SELECT id_kategori
                FROM kategori
                WHERE id_kategori = ?
                LIMIT 1
            ");

            $stmt->bind_param("i", $idKategori);
            $stmt->execute();

            $kategoriValidDb = $stmt->get_result()->num_rows > 0;
            $stmt->close();

            if (!$kategoriValidDb) {
                throw new Exception('Kategori tidak ditemukan.');
            }

            // Cek barcode agar tidak duplikat
            $stmt = $conn->prepare("
                SELECT id_alat, nama_alat
                FROM alat
                WHERE barcode = ?
                LIMIT 1
            ");

            $stmt->bind_param("s", $barcode);
            $stmt->execute();

            $duplikat = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if ($duplikat) {
                throw new Exception(
                    'Barcode ini sudah digunakan oleh alat: ' . $duplikat['nama_alat']
                );
            }

            // Buat kode alat internal otomatis
            $kodeAlat = '';

            for ($i = 0; $i < 10; $i++) {

                $kandidat = 'ALT-' . date('ymd') . '-' . random_int(1000, 9999);

                $stmt = $conn->prepare("
                    SELECT id_alat
                    FROM alat
                    WHERE kode_alat = ?
                    LIMIT 1
                ");

                $stmt->bind_param("s", $kandidat);
                $stmt->execute();

                $sudahAda = $stmt->get_result()->num_rows > 0;
                $stmt->close();

                if (!$sudahAda) {
                    $kodeAlat = $kandidat;
                    break;
                }
            }

            if ($kodeAlat === '') {
                throw new Exception('Gagal membuat kode alat. Silakan coba lagi.');
            }

            // Simpan alat baru
            $stmt = $conn->prepare("
                INSERT INTO alat
                (
                    id_kategori,
                    kode_alat,
                    barcode,
                    nama_alat,
                    stok,
                    kondisi,
                    keterangan
                )
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ");

            $stmt->bind_param(
                "isssiss",
                $idKategori,
                $kodeAlat,
                $barcode,
                $namaAlat,
                $stok,
                $kondisi,
                $keterangan
            );

            $stmt->execute();

            $idBaru = $conn->insert_id;

            $stmt->close();

            // Kembali ke halaman dengan data alat yang baru disimpan
            redirectScan(
                'scan_barcode.php?id=' . $idBaru . '&registered=1'
            );

        } else {

            throw new Exception('Aksi tidak dikenali.');

        }

    } catch (mysqli_sql_exception $e) {

        if ((int) $e->getCode() === 1062) {
            $error = 'Barcode atau kode alat sudah digunakan. Periksa data inventaris.';
        } else {
            $error = 'Terjadi kesalahan database: ' . $e->getMessage();
        }

        if ($action === 'scan') {
            $kodeScan = trim($_POST['kode_scan'] ?? '');
        }

        if ($action === 'daftar') {
            $barcodeBaru = trim($_POST['barcode'] ?? '');
            $tampilkanFormDaftar = true;
        }

    } catch (Throwable $e) {

        $error = $e->getMessage();

        if ($action === 'scan') {
            $kodeScan = trim($_POST['kode_scan'] ?? '');
        }

        if ($action === 'daftar') {
            $barcodeBaru = trim($_POST['barcode'] ?? '');
            $tampilkanFormDaftar = true;
        }
    }
}

?>

<!DOCTYPE html>
<html lang="id">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Scan Barcode | Laboratory</title>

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

        .page-header {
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

        .scan-panel,
        .result-panel,
        .register-panel,
        .empty-panel {
            background: #fff;
            border: 1px solid #eee5dc;
            border-radius: 18px;
            padding: 30px;
            margin-bottom: 25px;
            box-shadow: 0 5px 18px rgba(64, 43, 29, .035);
        }

        .scan-panel {
            text-align: center;
        }

        .scan-icon {
            width: 70px;
            height: 70px;
            margin: 0 auto 17px;
            border-radius: 20px;
            background: #f3e8dc;
            color: #80604a;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .scan-icon i {
            width: 34px;
            height: 34px;
        }

        .scan-title {
            font-family: 'Playfair Display', serif;
            font-size: 23px;
            margin-bottom: 9px;
        }

        .scan-description {
            color: #9a8778;
            font-size: 12px;
            line-height: 1.7;
            margin-bottom: 23px;
        }

        .scan-form {
            max-width: 650px;
            margin: auto;
        }

        .scan-input-wrapper {
            display: flex;
            align-items: center;
            border: 2px solid #d9c5b1;
            border-radius: 12px;
            background: #fff;
            padding: 5px 7px 5px 15px;
            transition: .2s;
        }

        .scan-input-wrapper:focus-within {
            border-color: #a47b59;
            box-shadow: 0 0 0 4px rgba(164,123,89,.1);
        }

        .scan-input-wrapper > i {
            width: 21px;
            height: 21px;
            color: #a48c77;
        }

        .scan-input {
            flex: 1;
            min-width: 0;
            border: none;
            outline: none;
            padding: 14px;
            font-family: inherit;
            font-size: 14px;
            color: #35251e;
        }

        .scan-input::placeholder {
            color: #b6a89b;
        }

        .primary-button {
            border: none;
            background: #80604a;
            color: #fff;
            border-radius: 9px;
            padding: 13px 19px;
            font-family: inherit;
            font-size: 12px;
            font-weight: 700;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            cursor: pointer;
            transition: .2s;
        }

        .primary-button:hover {
            background: #5c4030;
        }

        .primary-button i {
            width: 16px;
            height: 16px;
        }

        .scan-hint {
            margin-top: 13px;
            font-size: 11px;
            color: #a18e7e;
        }

        .alert {
            padding: 13px 15px;
            border-radius: 10px;
            margin-bottom: 20px;
            font-size: 12px;
            font-weight: 600;
            line-height: 1.6;
        }

        .alert-error {
            background: #fbe9e5;
            color: #9b4132;
            border: 1px solid #efc9c0;
        }

        .alert-success {
            background: #e6f3e9;
            color: #28633c;
            border: 1px solid #c9e5d0;
        }

        .alert-warning {
            background: #fff4df;
            color: #94651d;
            border: 1px solid #f0dfb9;
        }

        /* FORM DAFTAR */

        .register-header {
            display: flex;
            align-items: center;
            gap: 13px;
            margin-bottom: 23px;
        }

        .register-icon {
            width: 45px;
            height: 45px;
            border-radius: 12px;
            background: #fff0d9;
            color: #a36a19;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }

        .register-icon i {
            width: 22px;
            height: 22px;
        }

        .register-header h2 {
            font-size: 17px;
            font-weight: 800;
        }

        .register-header p {
            font-size: 11px;
            color: #9a8778;
            margin-top: 5px;
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 17px;
        }

        .form-group {
            margin-bottom: 17px;
        }

        .form-group.full {
            grid-column: 1 / -1;
        }

        .form-group label {
            display: block;
            color: #624b3b;
            font-size: 12px;
            font-weight: 700;
            margin-bottom: 8px;
        }

        .form-control {
            width: 100%;
            border: 1px solid #e8ddd2;
            border-radius: 9px;
            padding: 12px 13px;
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

        .form-help {
            display: block;
            color: #a18e7e;
            font-size: 10px;
            margin-top: 6px;
        }

        .barcode-readonly {
            background: #f8f4ef;
            color: #80604a;
            font-weight: 700;
        }

        .form-actions {
            display: flex;
            justify-content: flex-end;
            gap: 10px;
            margin-top: 8px;
        }

        .secondary-button {
            border: 1px solid #e8ddd2;
            background: #fff;
            color: #80604a;
            border-radius: 9px;
            padding: 12px 18px;
            font-family: inherit;
            font-size: 12px;
            font-weight: 700;
            cursor: pointer;
        }

        /* HASIL ALAT */

        .result-header {
            display: flex;
            align-items: center;
            gap: 12px;
            margin-bottom: 22px;
        }

        .result-header-icon {
            width: 43px;
            height: 43px;
            border-radius: 12px;
            background: #e6f3e9;
            color: #36744b;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .result-header h2 {
            font-size: 16px;
        }

        .result-header p {
            font-size: 11px;
            color: #9a8778;
            margin-top: 4px;
        }

        .result-content {
            display: grid;
            grid-template-columns: 1.4fr 1fr;
            gap: 22px;
        }

        .tool-information {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 13px;
        }

        .information-item {
            background: #faf7f3;
            border: 1px solid #f0e8df;
            padding: 15px;
            border-radius: 11px;
        }

        .information-label {
            font-size: 10px;
            color: #9a8778;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: .7px;
            margin-bottom: 7px;
        }

        .information-value {
            color: #493529;
            font-size: 13px;
            font-weight: 700;
            overflow-wrap: anywhere;
        }

        .barcode-preview {
            border: 1px dashed #d9c5b1;
            border-radius: 13px;
            padding: 22px;
            display: flex;
            flex-direction: column;
            justify-content: center;
            align-items: center;
            text-align: center;
            min-height: 190px;
        }

        .barcode-preview strong {
            font-size: 10px;
            letter-spacing: 2px;
            color: #80604a;
            margin-bottom: 12px;
        }

        .barcode-preview img {
            max-width: 100%;
            height: 65px;
            object-fit: contain;
        }

        .barcode-code {
            font-size: 11px;
            font-weight: 700;
            color: #493529;
            margin-top: 8px;
        }

        .barcode-note {
            font-size: 10px;
            color: #a18e7e;
            margin-top: 6px;
        }

        .result-actions {
            display: flex;
            justify-content: flex-end;
            margin-top: 22px;
        }

        .empty-panel {
            text-align: center;
            padding: 40px 20px;
        }

        .empty-panel i {
            width: 38px;
            height: 38px;
            color: #c4a991;
            margin-bottom: 13px;
        }

        .empty-panel h3 {
            font-size: 14px;
            color: #6f5a49;
            margin-bottom: 7px;
        }

        .empty-panel p {
            font-size: 11px;
            color: #a18e7e;
            line-height: 1.7;
        }

        @media(max-width:1000px) {
            .result-content {
                grid-template-columns: 1fr;
            }
        }

        @media(max-width:768px) {
            .main-content {
                margin-left: 220px;
                padding: 22px 17px;
            }
        }

        @media(max-width:520px) {
            .main-content {
                margin-left: 0;
            }

            .scan-input-wrapper {
                flex-wrap: wrap;
            }

            .scan-input {
                width: 100%;
            }

            .scan-input-wrapper .primary-button {
                width: 100%;
            }

            .form-grid,
            .tool-information {
                grid-template-columns: 1fr;
            }

            .scan-panel,
            .result-panel,
            .register-panel {
                padding: 20px;
            }
        }

    </style>

</head>

<body>

<?php require_once __DIR__ . '/sidebar.php'; ?>

<main class="main-content">

    <div class="page-header">

        <h1 class="page-title">Scan Barcode</h1>

        <p class="page-subtitle">
            Pindai barcode produk untuk mencari atau mendaftarkan alat laboratorium.
        </p>

    </div>

    <?php if ($pesanSukses): ?>

        <div class="alert alert-success">
            <i data-lucide="check-circle" style="width:15px;height:15px;vertical-align:middle;"></i>
            <?= e($pesanSukses) ?>
        </div>

    <?php endif; ?>

    <?php if ($error): ?>

        <div class="alert alert-error">
            <i data-lucide="alert-circle" style="width:15px;height:15px;vertical-align:middle;"></i>
            <?= e($error) ?>
        </div>

    <?php endif; ?>

    <!-- PANEL SCAN -->

    <section class="scan-panel">

        <div class="scan-icon">
            <i data-lucide="scan-barcode"></i>
        </div>

        <h2 class="scan-title">Pindai Barcode Produk</h2>

        <p class="scan-description">
            Scan barcode pada kemasan produk menggunakan scanner.
            Sistem akan memeriksa apakah produk sudah terdaftar dalam inventaris.
        </p>

        <form method="POST" class="scan-form" autocomplete="off">

            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="action" value="scan">

            <div class="scan-input-wrapper">

                <i data-lucide="barcode"></i>

                <input
                    type="text"
                    name="kode_scan"
                    id="kodeScan"
                    class="scan-input"
                    placeholder="Scan barcode atau ketik kode..."
                    value="<?= e($kodeScan) ?>"
                    maxlength="30"
                    autocomplete="off"
                    autofocus
                    required
                >

                <button type="submit" class="primary-button">
                    <i data-lucide="search"></i>
                    Cari Alat
                </button>

            </div>

            <p class="scan-hint">
                Scanner USB biasanya akan mengirim kode dan menekan Enter secara otomatis.
            </p>

        </form>

    </section>

    <!-- FORM DAFTAR ALAT BARU -->

    <?php if ($tampilkanFormDaftar): ?>

        <section class="register-panel">

            <div class="register-header">

                <div class="register-icon">
                    <i data-lucide="package-plus"></i>
                </div>

                <div>
                    <h2>Daftarkan Alat Baru</h2>
                    <p>Barcode belum ditemukan. Lengkapi informasi berikut untuk menyimpan alat.</p>
                </div>

            </div>

            <div class="alert alert-warning">
                Barcode berhasil dibaca, tetapi belum terdaftar di inventaris.
                Kode barcode akan disimpan sebagai identitas produk.
                Sistem akan membuat kode inventaris internal secara otomatis.
            </div>

            <?php if (count($kategoriList) === 0): ?>

                <div class="alert alert-error">
                    Belum ada kategori alat. Tambahkan kategori terlebih dahulu melalui menu Kategori Alat.
                </div>

            <?php else: ?>

                <form method="POST">

                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                    <input type="hidden" name="action" value="daftar">

                    <div class="form-grid">

                        <div class="form-group">

                            <label>Barcode Produk</label>

                            <input
                                type="text"
                                name="barcode"
                                class="form-control barcode-readonly"
                                value="<?= e($barcodeBaru) ?>"
                                readonly
                                required
                            >

                            <span class="form-help">
                                Diambil otomatis dari hasil scan.
                            </span>

                        </div>

                        <div class="form-group">

                            <label>Nama Alat</label>

                            <input
                                type="text"
                                name="nama_alat"
                                class="form-control"
                                placeholder="Contoh: Mouse USB"
                                maxlength="100"
                                required
                            >

                        </div>

                        <div class="form-group">

                            <label>Kategori Alat</label>

                            <select
                                name="id_kategori"
                                class="form-control"
                                required
                            >

                                <option value="">Pilih kategori</option>

                                <?php foreach ($kategoriList as $kategori): ?>

                                    <option value="<?= (int) $kategori['id_kategori'] ?>">
                                        <?= e($kategori['nama_kategori']) ?>
                                    </option>

                                <?php endforeach; ?>

                            </select>

                        </div>

                        <div class="form-group">

                            <label>Stok Awal</label>

                            <input
                                type="number"
                                name="stok"
                                class="form-control"
                                min="0"
                                value="1"
                                required
                            >

                        </div>

                        <div class="form-group">

                            <label>Kondisi Alat</label>

                            <select
                                name="kondisi"
                                class="form-control"
                                required
                            >
                                <option value="baik">Baik</option>
                                <option value="rusak ringan">Rusak Ringan</option>
                                <option value="rusak berat">Rusak Berat</option>
                            </select>

                        </div>

                        <div class="form-group full">

                            <label>Keterangan</label>

                            <textarea
                                name="keterangan"
                                class="form-control"
                                maxlength="255"
                                placeholder="Tambahkan keterangan alat jika diperlukan..."
                            ></textarea>

                        </div>

                    </div>

                    <div class="form-actions">

                        <button
                            type="button"
                            class="secondary-button"
                            onclick="window.location.href='scan_barcode.php'"
                        >
                            Batal
                        </button>

                        <button type="submit" class="primary-button">
                            <i data-lucide="save"></i>
                            Simpan Alat ke Inventaris
                        </button>

                    </div>

                </form>

            <?php endif; ?>

        </section>

    <?php endif; ?>

    <!-- HASIL ALAT TERDAFTAR -->

    <?php if ($alatDitemukan): ?>

        <section class="result-panel">

            <div class="result-header">

                <div class="result-header-icon">
                    <i data-lucide="check-circle-2"></i>
                </div>

                <div>
                    <h2>Alat Berhasil Ditemukan</h2>
                    <p>Alat sudah terdaftar dalam database inventaris.</p>
                </div>

            </div>

            <div class="result-content">

                <div class="tool-information">

                    <div class="information-item">
                        <div class="information-label">Nama Alat</div>
                        <div class="information-value">
                            <?= e($alatDitemukan['nama_alat']) ?>
                        </div>
                    </div>

                    <div class="information-item">
                        <div class="information-label">Kode Inventaris</div>
                        <div class="information-value">
                            <?= e($alatDitemukan['kode_alat']) ?>
                        </div>
                    </div>

                    <div class="information-item">
                        <div class="information-label">Barcode Produk</div>
                        <div class="information-value">
                            <?= e($alatDitemukan['barcode'] ?: '-') ?>
                        </div>
                    </div>

                    <div class="information-item">
                        <div class="information-label">Kategori</div>
                        <div class="information-value">
                            <?= e($alatDitemukan['nama_kategori'] ?? '-') ?>
                        </div>
                    </div>

                    <div class="information-item">
                        <div class="information-label">Stok</div>
                        <div class="information-value">
                            <?= number_format((int) $alatDitemukan['stok']) ?> unit
                        </div>
                    </div>

                    <div class="information-item">
                        <div class="information-label">Kondisi</div>
                        <div class="information-value">
                            <?= e(kondisiLabel($alatDitemukan['kondisi'])) ?>
                        </div>
                    </div>

                    <div class="information-item" style="grid-column:1/-1;">
                        <div class="information-label">Keterangan</div>
                        <div class="information-value">
                            <?= e($alatDitemukan['keterangan'] ?: 'Tidak ada keterangan.') ?>
                        </div>
                    </div>

                </div>

                <div class="barcode-preview">

                    <strong>LABORATORY EQUIPMENT</strong>

                    <?php if (!empty($alatDitemukan['barcode'])): ?>

                        <img
                            src="https://bwipjs-api.metafloor.com/?bcid=code128&text=<?= rawurlencode($alatDitemukan['barcode']) ?>&scale=3&height=15&includetext=false"
                            alt="Barcode produk"
                        >

                        <div class="barcode-code">
                            <?= e($alatDitemukan['barcode']) ?>
                        </div>

                    <?php else: ?>

                        <div class="barcode-code">
                            <?= e($alatDitemukan['kode_alat']) ?>
                        </div>

                    <?php endif; ?>

                    <div class="barcode-note">
                        <?= e($alatDitemukan['nama_alat']) ?>
                    </div>

                </div>

            </div>

            <div class="result-actions">

                <button
                    type="button"
                    class="secondary-button"
                    onclick="window.location.href='scan_barcode.php'"
                >
                    Scan Alat Lain
                </button>

            </div>

        </section>

    <?php elseif (!$tampilkanFormDaftar): ?>

        <?php if (!$error && !$pesanSukses): ?>

            <section class="empty-panel">

                <i data-lucide="scan-line"></i>

                <h3>Belum Ada Hasil Scan</h3>

                <p>
                    Hasil scan akan ditampilkan di sini.
                    Jika barcode belum terdaftar, kamu bisa langsung mendaftarkan alat baru.
                </p>

            </section>

        <?php endif; ?>

    <?php endif; ?>

</main>

<script>

    window.addEventListener('load', function() {

        const input = document.getElementById('kodeScan');

        if (input) {
            input.focus();
            input.select();
        }

        if (typeof lucide !== 'undefined') {
            lucide.createIcons();
        }

    });

</script>

</body>
</html>
