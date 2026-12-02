
<?php
session_start();

require_once __DIR__ . '/../config/koneksi.php';

// ==========================================
// PROTEKSI PETUGAS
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
// PROSES PENCARIAN BARCODE
// ==========================================

$kodeScan = '';
$alatDitemukan = null;
$pesanError = '';
$pesanSukses = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $kodeScan = trim($_POST['barcode'] ?? '');

    if ($kodeScan === '') {

        $pesanError = 'Silakan scan barcode atau masukkan kode alat terlebih dahulu.';

    } else {

        $stmt = $conn->prepare("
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

            WHERE a.barcode = ?
               OR a.kode_alat = ?

            LIMIT 1
        ");

        $stmt->bind_param('ss', $kodeScan, $kodeScan);
        $stmt->execute();

        $result = $stmt->get_result();

        if ($result->num_rows > 0) {

            $alatDitemukan = $result->fetch_assoc();
            $pesanSukses = 'Barcode berhasil ditemukan.';

        } else {

            $pesanError = 'Barcode belum terdaftar dalam inventaris. Silakan laporkan kepada Admin untuk proses pendaftaran alat.';

        }

        $stmt->close();
    }
}

// ==========================================
// STATUS STOK
// ==========================================

function statusStokScan($stok)
{
    if ((int) $stok <= 0) {
        return ['Stok Habis', 'habis'];
    }

    if ((int) $stok <= 3) {
        return ['Stok Menipis', 'menipis'];
    }

    return ['Tersedia', 'tersedia'];
}

?>

<!DOCTYPE html>
<html lang="id">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Scan Barcode | Petugas</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Playfair+Display:wght@600;700&display=swap" rel="stylesheet">

    <script src="https://unpkg.com/lucide@latest"></script>

    <script src="https://unpkg.com/html5-qrcode"></script>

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

        /* INTRO */

        .intro-card {
            background: #35251e;
            border-radius: 17px;
            padding: 25px 28px;
            color: white;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            margin-bottom: 24px;
        }

        .intro-text h2 {
            font-size: 18px;
            margin-bottom: 8px;
        }

        .intro-text p {
            color: #d3c2b4;
            font-size: 12px;
            line-height: 1.7;
            max-width: 550px;
        }

        .intro-icon {
            width: 60px;
            height: 60px;
            border-radius: 15px;
            background: #c49a70;
            color: #35251e;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }

        .intro-icon i {
            width: 30px;
            height: 30px;
        }

        /* GRID */

        .scan-grid {
            display: grid;
            grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
            gap: 22px;
            align-items: start;
        }

        .section-card {
            background: white;
            border: 1px solid #eee5dc;
            border-radius: 17px;
            padding: 25px;
            box-shadow: 0 5px 18px rgba(64,43,29,.035);
        }

        .section-title {
            font-size: 16px;
            font-weight: 800;
            color: #35251e;
        }

        .section-description {
            font-size: 12px;
            color: #9a8778;
            margin-top: 6px;
            line-height: 1.6;
        }

        /* CAMERA */

        .camera-box {
            width: 100%;
            margin-top: 22px;
            background: #211914;
            border-radius: 13px;
            overflow: hidden;
            min-height: 260px;
            position: relative;
        }

        #reader {
            width: 100%;
            border: none !important;
        }

        #reader video {
            border-radius: 12px;
            object-fit: cover;
        }

        #reader img {
            display: none !important;
        }

        #reader__dashboard {
            padding: 12px;
            color: white;
        }

        #reader__dashboard button {
            border: none;
            background: #c49a70;
            color: #35251e;
            padding: 9px 13px;
            border-radius: 7px;
            font-weight: 700;
            cursor: pointer;
            font-family: inherit;
        }

        #reader__dashboard select {
            max-width: 100%;
            padding: 8px;
            border-radius: 7px;
        }

        #reader__status_span {
            color: #fff !important;
        }

        .camera-placeholder {
            min-height: 260px;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            color: #c9b7a7;
            text-align: center;
            padding: 20px;
        }

        .camera-placeholder i {
            width: 42px;
            height: 42px;
            margin-bottom: 13px;
            color: #c49a70;
        }

        .camera-placeholder strong {
            font-size: 13px;
            margin-bottom: 7px;
        }

        .camera-placeholder span {
            font-size: 11px;
            color: #a99587;
        }

        .camera-status {
            margin-top: 14px;
            font-size: 11px;
            color: #9a8778;
            line-height: 1.6;
        }

        .camera-actions {
            display: flex;
            gap: 9px;
            margin-top: 15px;
        }

        .btn-camera {
            flex: 1;
            padding: 12px;
            border: none;
            border-radius: 9px;
            background: #80604a;
            color: white;
            font-family: inherit;
            font-size: 12px;
            font-weight: 700;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
        }

        .btn-camera:hover {
            background: #5c4030;
        }

        .btn-camera.stop {
            background: #f4e8e5;
            color: #a64f3e;
        }

        .btn-camera.stop:hover {
            background: #f0d8d2;
        }

        .btn-camera:disabled {
            opacity: .5;
            cursor: not-allowed;
        }

        .btn-camera i {
            width: 16px;
            height: 16px;
        }

        /* MANUAL INPUT */

        .manual-divider {
            display: flex;
            align-items: center;
            gap: 12px;
            margin: 22px 0;
            color: #ad9a8b;
            font-size: 10px;
            font-weight: 700;
            letter-spacing: 1px;
        }

        .manual-divider::before,
        .manual-divider::after {
            content: "";
            height: 1px;
            background: #eee5dc;
            flex: 1;
        }

        .form-label {
            display: block;
            color: #6f5a49;
            font-size: 12px;
            font-weight: 700;
            margin-bottom: 9px;
        }

        .input-group {
            display: flex;
            gap: 9px;
        }

        .barcode-input {
            flex: 1;
            width: 100%;
            height: 45px;
            padding: 0 13px;
            border: 1px solid #e8ddd2;
            border-radius: 9px;
            outline: none;
            font-family: inherit;
            font-size: 13px;
            color: #493529;
        }

        .barcode-input:focus {
            border-color: #a47b59;
        }

        .btn-search {
            padding: 0 17px;
            border: none;
            border-radius: 9px;
            background: #80604a;
            color: white;
            font-family: inherit;
            font-size: 12px;
            font-weight: 700;
            cursor: pointer;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .btn-search:hover {
            background: #5c4030;
        }

        .btn-search i {
            width: 16px;
            height: 16px;
        }

        /* ALERT */

        .alert {
            padding: 14px 16px;
            border-radius: 11px;
            display: flex;
            gap: 11px;
            align-items: flex-start;
            margin-bottom: 20px;
            font-size: 12px;
            line-height: 1.6;
        }

        .alert i {
            width: 19px;
            height: 19px;
            flex-shrink: 0;
        }

        .alert.success {
            background: #e8f4eb;
            color: #36744b;
            border: 1px solid #d3e9d9;
        }

        .alert.error {
            background: #fbece8;
            color: #a64f3e;
            border: 1px solid #f0d7d0;
        }

        /* RESULT */

        .result-card {
            background: white;
            border: 1px solid #eee5dc;
            border-radius: 17px;
            padding: 25px;
            box-shadow: 0 5px 18px rgba(64,43,29,.035);
        }

        .result-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
            margin-bottom: 20px;
        }

        .result-heading h2 {
            font-size: 16px;
            font-weight: 800;
        }

        .result-tag {
            padding: 7px 10px;
            background: #e6f3e9;
            color: #36744b;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 700;
        }

        .result-empty {
            min-height: 270px;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            text-align: center;
            color: #a18e7e;
            padding: 20px;
        }

        .result-empty i {
            width: 45px;
            height: 45px;
            color: #c4a991;
            margin-bottom: 15px;
        }

        .result-empty strong {
            color: #6f5a49;
            font-size: 14px;
            margin-bottom: 7px;
        }

        .result-empty p {
            font-size: 11px;
            line-height: 1.7;
            max-width: 270px;
        }

        .product-icon {
            width: 65px;
            height: 65px;
            border-radius: 16px;
            background: #f3e8dc;
            color: #80604a;
            display: flex;
            align-items: center;
            justify-content: center;
            margin-bottom: 17px;
        }

        .product-icon i {
            width: 31px;
            height: 31px;
        }

        .product-name {
            font-family: 'Playfair Display', serif;
            font-size: 22px;
            color: #35251e;
            margin-bottom: 8px;
        }

        .product-code {
            font-size: 11px;
            color: #9a8778;
            margin-bottom: 20px;
        }

        .product-status {
            display: inline-flex;
            padding: 7px 12px;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 700;
            margin-bottom: 20px;
        }

        .product-status.tersedia {
            background: #e6f3e9;
            color: #36744b;
        }

        .product-status.menipis {
            background: #fff0d9;
            color: #a36a19;
        }

        .product-status.habis {
            background: #fbe9e5;
            color: #a64f3e;
        }

        .detail-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 12px;
        }

        .detail-item {
            background: #faf7f3;
            border: 1px solid #f0e9e2;
            border-radius: 10px;
            padding: 13px;
            min-width: 0;
        }

        .detail-label {
            color: #a18e7e;
            font-size: 10px;
            margin-bottom: 7px;
        }

        .detail-value {
            color: #493529;
            font-size: 12px;
            font-weight: 700;
            overflow-wrap: anywhere;
        }

        .product-description {
            margin-top: 13px;
            padding: 14px;
            background: #faf7f3;
            border-radius: 10px;
        }

        .product-description p {
            color: #806f61;
            font-size: 11px;
            line-height: 1.7;
            margin-top: 6px;
            overflow-wrap: anywhere;
        }

        .result-note {
            margin-top: 18px;
            padding: 13px;
            background: #f3e8dc;
            border-radius: 10px;
            color: #80604a;
            font-size: 11px;
            line-height: 1.7;
        }

        .unknown-note {
            margin-top: 18px;
            padding: 15px;
            background: #fff4e5;
            border: 1px solid #f3dfbf;
            border-radius: 10px;
            color: #92611f;
            font-size: 11px;
            line-height: 1.7;
        }

        .unknown-note strong {
            display: block;
            margin-bottom: 5px;
        }

        /* RESPONSIVE */

        @media(max-width: 1100px) {
            .scan-grid {
                grid-template-columns: 1fr;
            }
        }

        @media(max-width: 768px) {
            .main-content {
                margin-left: 220px;
                padding: 22px 17px;
            }

            .intro-card {
                align-items: flex-start;
            }

            .section-card,
            .result-card {
                padding: 19px;
            }
        }

        @media(max-width: 520px) {
            .main-content {
                margin-left: 0;
            }

            .intro-card {
                padding: 20px;
            }

            .intro-icon {
                width: 45px;
                height: 45px;
            }

            .input-group {
                flex-direction: column;
            }

            .btn-search {
                height: 43px;
                justify-content: center;
            }

            .detail-grid {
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

        <h1 class="page-title">Scan Barcode</h1>

        <p class="page-subtitle">
            Identifikasi alat laboratorium melalui pemindaian barcode.
        </p>

    </div>

    <!-- INTRO -->

    <div class="intro-card">

        <div class="intro-text">

            <h2>Barcode Scanner Inventaris</h2>

            <p>
                Arahkan kamera ke barcode pada label alat atau masukkan
                kode secara manual. Sistem akan mencari data alat yang
                sesuai dengan kode tersebut.
            </p>

        </div>

        <div class="intro-icon">
            <i data-lucide="scan-barcode"></i>
        </div>

    </div>

    <?php if ($pesanSukses !== ''): ?>

        <div class="alert success">
            <i data-lucide="check-circle"></i>
            <div><?= e($pesanSukses) ?></div>
        </div>

    <?php endif; ?>

    <?php if ($pesanError !== ''): ?>

        <div class="alert error">
            <i data-lucide="alert-circle"></i>
            <div><?= e($pesanError) ?></div>
        </div>

    <?php endif; ?>

    <div class="scan-grid">

        <!-- AREA SCANNER -->

        <section class="section-card">

            <h2 class="section-title">Pemindai Kamera</h2>

            <p class="section-description">
                Gunakan kamera perangkat untuk membaca barcode secara langsung.
            </p>

            <div class="camera-box">

                <div id="reader">

                    <div class="camera-placeholder" id="cameraPlaceholder">

                        <i data-lucide="camera"></i>

                        <strong>Kamera Belum Diaktifkan</strong>

                        <span>
                            Tekan tombol mulai scan untuk membuka kamera.
                        </span>

                    </div>

                </div>

            </div>

            <div class="camera-status" id="cameraStatus">
                Kamera belum digunakan.
            </div>

            <div class="camera-actions">

                <button
                    type="button"
                    class="btn-camera"
                    id="startCamera"
                >
                    <i data-lucide="camera"></i>
                    Mulai Scan
                </button>

                <button
                    type="button"
                    class="btn-camera stop"
                    id="stopCamera"
                    disabled
                >
                    <i data-lucide="square"></i>
                    Hentikan
                </button>

            </div>

            <div class="manual-divider">
                ATAU MASUKKAN KODE MANUAL
            </div>

            <form method="POST" id="barcodeForm">

                <label class="form-label" for="barcodeInput">
                    Kode Barcode / Kode Alat
                </label>

                <div class="input-group">

                    <input
                        type="text"
                        name="barcode"
                        id="barcodeInput"
                        class="barcode-input"
                        placeholder="Contoh: ALT-001"
                        value="<?= e($kodeScan) ?>"
                        autocomplete="off"
                        required
                    >

                    <button type="submit" class="btn-search">
                        <i data-lucide="search"></i>
                        Cari Alat
                    </button>

                </div>

            </form>

        </section>

        <!-- HASIL SCAN -->

        <section class="result-card">

            <div class="result-heading">

                <h2>Hasil Pemindaian</h2>

                <?php if ($alatDitemukan): ?>
                    <span class="result-tag">Ditemukan</span>
                <?php endif; ?>

            </div>

            <?php if ($alatDitemukan): ?>

                <?php
                    [$labelStok, $classStok] = statusStokScan($alatDitemukan['stok']);
                ?>

                <div class="product-icon">
                    <i data-lucide="package-check"></i>
                </div>

                <h3 class="product-name">
                    <?= e($alatDitemukan['nama_alat']) ?>
                </h3>

                <div class="product-code">
                    Kode Alat: <?= e($alatDitemukan['kode_alat']) ?>
                </div>

                <div class="product-status <?= e($classStok) ?>">
                    <?= e($labelStok) ?>
                </div>

                <div class="detail-grid">

                    <div class="detail-item">

                        <div class="detail-label">
                            Kode Barcode
                        </div>

                        <div class="detail-value">
                            <?= e($alatDitemukan['barcode'] ?: '-') ?>
                        </div>

                    </div>

                    <div class="detail-item">

                        <div class="detail-label">
                            Kategori
                        </div>

                        <div class="detail-value">
                            <?= e($alatDitemukan['nama_kategori'] ?? 'Tidak berkategori') ?>
                        </div>

                    </div>

                    <div class="detail-item">

                        <div class="detail-label">
                            Jumlah Stok
                        </div>

                        <div class="detail-value">
                            <?= number_format((int) $alatDitemukan['stok']) ?> Unit
                        </div>

                    </div>

                    <div class="detail-item">

                        <div class="detail-label">
                            Kondisi Alat
                        </div>

                        <div class="detail-value">
                            <?= e(ucwords($alatDitemukan['kondisi'])) ?>
                        </div>

                    </div>

                </div>

                <div class="product-description">

                    <div class="detail-label">
                        Keterangan Alat
                    </div>

                    <p>
                        <?= e($alatDitemukan['keterangan'] ?: 'Tidak ada keterangan tambahan.') ?>
                    </p>

                </div>

                <div class="result-note">
                    <strong>Informasi:</strong>
                    Data alat berhasil ditemukan dalam database inventaris.
                    Petugas dapat menggunakan informasi ini untuk membantu
                    proses pelayanan peminjaman.
                </div>

            <?php elseif ($pesanError !== ''): ?>

                <div class="result-empty">

                    <i data-lucide="package-x"></i>

                    <strong>Alat Tidak Ditemukan</strong>

                    <p>
                        Kode <b><?= e($kodeScan) ?></b> belum cocok dengan
                        barcode atau kode alat yang terdaftar.
                    </p>

                </div>

                <div class="unknown-note">

                    <strong>Barcode Belum Terdaftar</strong>

                    Alat ini belum ditemukan dalam database inventaris.
                    Silakan sampaikan kepada Admin agar alat diperiksa
                    dan didaftarkan melalui menu Data Alat.

                </div>

            <?php else: ?>

                <div class="result-empty">

                    <i data-lucide="scan-line"></i>

                    <strong>Belum Ada Hasil Pemindaian</strong>

                    <p>
                        Hasil informasi alat akan muncul di sini setelah
                        barcode berhasil dibaca dan dicocokkan dengan database.
                    </p>

                </div>

            <?php endif; ?>

        </section>

    </div>

</main>

<script>

    if (typeof lucide !== 'undefined') {
        lucide.createIcons();
    }

    const startButton = document.getElementById('startCamera');
    const stopButton = document.getElementById('stopCamera');
    const cameraStatus = document.getElementById('cameraStatus');
    const barcodeInput = document.getElementById('barcodeInput');
    const barcodeForm = document.getElementById('barcodeForm');

    let scanner = null;
    let scannerAktif = false;
    let sedangMemproses = false;

    function tampilkanStatus(pesan) {
        cameraStatus.textContent = pesan;
    }

    async function hentikanScanner() {

        if (!scanner || !scannerAktif) {
            return;
        }

        try {

            await scanner.stop();
            scanner.clear();

            scannerAktif = false;

            startButton.disabled = false;
            stopButton.disabled = true;

            tampilkanStatus('Kamera berhasil dihentikan.');

        } catch (error) {

            tampilkanStatus('Kamera tidak dapat dihentikan: ' + error);

        }
    }

    async function mulaiScanner() {

        if (typeof Html5Qrcode === 'undefined') {

            tampilkanStatus(
                'Library scanner gagal dimuat. Periksa koneksi internet.'
            );

            return;
        }

        startButton.disabled = true;

        tampilkanStatus('Meminta izin kamera perangkat...');

        try {

            if (!scanner) {

                scanner = new Html5Qrcode('reader');

            }

            await scanner.start(

                { facingMode: 'environment' },

                {
                    fps: 10,
                    qrbox: {
                        width: 250,
                        height: 160
                    },
                    aspectRatio: 1.5
                },

                async function(decodedText) {

                    if (sedangMemproses) {
                        return;
                    }

                    sedangMemproses = true;

                    barcodeInput.value = decodedText;

                    tampilkanStatus(
                        'Barcode terbaca. Sedang mencari data alat...'
                    );

                    await hentikanScanner();

                    barcodeForm.submit();

                },

                function(errorMessage) {
                    // Kesalahan pembacaan frame diabaikan.
                }

            );

            scannerAktif = true;

            startButton.disabled = true;
            stopButton.disabled = false;

            tampilkanStatus(
                'Kamera aktif. Arahkan barcode ke area pemindaian.'
            );

        } catch (error) {

            startButton.disabled = false;

            tampilkanStatus(
                'Tidak dapat membuka kamera. Pastikan izin kamera diberikan dan halaman dibuka melalui localhost atau HTTPS.'
            );

            console.error(error);

        }
    }

    startButton.addEventListener('click', mulaiScanner);

    stopButton.addEventListener('click', hentikanScanner);

    window.addEventListener('beforeunload', function() {

        if (scanner && scannerAktif) {
            scanner.stop().catch(function() {});
        }

    });

</script>

</body>
</html>
