
<?php
session_start();
require_once __DIR__ . '/../config/koneksi.php';

if (
    !isset($_SESSION['id_user']) ||
    !in_array($_SESSION['role'], ['admin', 'petugas'], true)
) {
    header("Location: ../auth/login.php");
    exit;
}

$alat = null;
$error = '';
$barcode = '';

if (isset($_GET['barcode'])) {
    $barcode = trim($_GET['barcode']);

    if ($barcode !== '') {
        $stmt = mysqli_prepare(
            $conn,
            "SELECT id_alat, kode_alat, barcode, nama_alat, stok, kondisi, keterangan
             FROM alat
             WHERE barcode = ? OR kode_alat = ?
             LIMIT 1"
        );

        mysqli_stmt_bind_param($stmt, "ss", $barcode, $barcode);
        mysqli_stmt_execute($stmt);

        $result = mysqli_stmt_get_result($stmt);
        $alat = mysqli_fetch_assoc($result);

        mysqli_stmt_close($stmt);

        if (!$alat) {
            $error = 'Barcode tidak ditemukan. Periksa kode alat dan coba kembali.';
        }
    }
}
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Scan Barcode | Laboratory System</title>

    <script src="https://unpkg.com/lucide@latest"></script>
    <script src="https://unpkg.com/html5-qrcode"></script>

    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">

    <style>
        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        body {
            font-family: 'DM Sans', sans-serif;
            background: #f5f0e9;
            color: #493326;
        }

        .main {
            margin-left: 265px;
            padding: 35px;
            min-height: 100vh;
        }

        .heading h1 {
            font-size: 27px;
            margin-bottom: 7px;
        }

        .heading p {
            color: #958171;
            font-size: 13px;
            margin-bottom: 28px;
        }

        .scan-card {
            background: #fffdf9;
            padding: 27px;
            border: 1px solid #e9dfd4;
            border-radius: 16px;
            max-width: 850px;
        }

        .scan-title {
            display: flex;
            align-items: center;
            gap: 12px;
            margin-bottom: 20px;
        }

        .scan-icon {
            width: 45px;
            height: 45px;
            border-radius: 12px;
            background: #eee3d6;
            display: flex;
            align-items: center;
            justify-content: center;
            color: #805d43;
        }

        .scan-icon i {
            width: 23px;
        }

        .scan-title h2 {
            font-size: 17px;
        }

        .scan-title p {
            color: #a08c7a;
            font-size: 12px;
            margin-top: 4px;
        }

        #reader {
            width: 100%;
            max-width: 500px;
            margin: 0 auto 20px;
            overflow: hidden;
            border-radius: 12px;
        }

        .scan-buttons {
            display: flex;
            justify-content: center;
            gap: 10px;
            flex-wrap: wrap;
            margin-bottom: 25px;
        }

        button {
            border: none;
            cursor: pointer;
            font-family: inherit;
        }

        .btn {
            padding: 11px 17px;
            border-radius: 9px;
            font-size: 13px;
            font-weight: 700;
            display: inline-flex;
            align-items: center;
            gap: 8px;
        }

        .btn i {
            width: 17px;
        }

        .btn-primary {
            background: #76513c;
            color: white;
        }

        .btn-primary:hover {
            background: #493326;
        }

        .btn-secondary {
            background: #eee3d6;
            color: #60452f;
        }

        .manual-form {
            border-top: 1px solid #eee5db;
            padding-top: 22px;
        }

        .manual-form label {
            display: block;
            font-size: 13px;
            font-weight: 700;
            margin-bottom: 9px;
        }

        .input-group {
            display: flex;
            gap: 10px;
        }

        .input-group input {
            flex: 1;
            min-width: 0;
            padding: 13px;
            border: 1px solid #e1d5c9;
            border-radius: 9px;
            outline: none;
            font-family: inherit;
            font-size: 14px;
        }

        .input-group input:focus {
            border-color: #9b7657;
        }

        .result-card {
            max-width: 850px;
            margin-top: 22px;
            background: #fffdf9;
            border: 1px solid #e9dfd4;
            border-radius: 16px;
            padding: 25px;
        }

        .result-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 20px;
        }

        .result-heading h2 {
            font-size: 17px;
        }

        .status {
            background: #e4efdf;
            color: #477342;
            padding: 7px 12px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 700;
        }

        .detail-grid {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 15px;
        }

        .detail-item {
            background: #f7f2ec;
            padding: 15px;
            border-radius: 10px;
        }

        .detail-item span {
            display: block;
            color: #998675;
            font-size: 11px;
            margin-bottom: 7px;
        }

        .detail-item strong {
            font-size: 14px;
        }

        .error {
            max-width: 850px;
            background: #f8e7e2;
            color: #9a4232;
            padding: 15px;
            margin-top: 20px;
            border-radius: 10px;
            font-size: 13px;
        }

        .label-link {
            display: inline-flex;
            margin-top: 20px;
            padding: 11px 15px;
            border-radius: 9px;
            background: #76513c;
            color: white;
            text-decoration: none;
            font-size: 13px;
            font-weight: 700;
        }

        @media(max-width:768px) {
            .main {
                margin-left: 220px;
                padding: 20px;
            }

            .detail-grid {
                grid-template-columns: 1fr;
            }
        }
    </style>
</head>

<body>

<?php require_once __DIR__ . '/sidebar.php'; ?>

<main class="main">

    <div class="heading">
        <h1>Scan Barcode Alat</h1>
        <p>Pindai barcode untuk menemukan informasi inventaris laboratorium.</p>
    </div>

    <section class="scan-card">

        <div class="scan-title">
            <div class="scan-icon">
                <i data-lucide="scan-barcode"></i>
            </div>

            <div>
                <h2>Pemindai Barcode</h2>
                <p>Gunakan kamera atau masukkan kode secara manual.</p>
            </div>
        </div>

        <div id="reader"></div>

        <div class="scan-buttons">
            <button type="button" class="btn btn-primary" id="startScan">
                <i data-lucide="camera"></i>
                Aktifkan Kamera
            </button>

            <button type="button" class="btn btn-secondary" id="stopScan">
                <i data-lucide="camera-off"></i>
                Matikan Kamera
            </button>
        </div>

        <form method="GET" class="manual-form" id="searchForm">
            <label for="barcode">Masukkan Kode Barcode</label>

            <div class="input-group">
                <input
                    type="text"
                    id="barcode"
                    name="barcode"
                    placeholder="Contoh: ALT-001"
                    value="<?= htmlspecialchars($barcode) ?>"
                    required
                >

                <button type="submit" class="btn btn-primary">
                    <i data-lucide="search"></i>
                    Cari Alat
                </button>
            </div>
        </form>

    </section>

    <?php if ($alat): ?>
        <section class="result-card">

            <div class="result-heading">
                <h2>Informasi Alat Ditemukan</h2>
                <span class="status">Ditemukan</span>
            </div>

            <div class="detail-grid">

                <div class="detail-item">
                    <span>Kode Alat</span>
                    <strong><?= htmlspecialchars($alat['kode_alat']) ?></strong>
                </div>

                <div class="detail-item">
                    <span>Barcode</span>
                    <strong><?= htmlspecialchars($alat['barcode'] ?? '-') ?></strong>
                </div>

                <div class="detail-item">
                    <span>Nama Alat</span>
                    <strong><?= htmlspecialchars($alat['nama_alat']) ?></strong>
                </div>

                <div class="detail-item">
                    <span>Stok Tersedia</span>
                    <strong><?= (int)$alat['stok'] ?> unit</strong>
                </div>

                <div class="detail-item">
                    <span>Kondisi</span>
                    <strong><?= htmlspecialchars(ucwords($alat['kondisi'])) ?></strong>
                </div>

                <div class="detail-item">
                    <span>Keterangan</span>
                    <strong><?= htmlspecialchars($alat['keterangan'] ?? '-') ?></strong>
                </div>

            </div>

            <a
                class="label-link"
                href="cetak_label.php?id=<?= (int)$alat['id_alat'] ?>"
                target="_blank"
            >
                <i data-lucide="printer"></i>
                Cetak Label Alat
            </a>

        </section>
    <?php elseif ($error): ?>
        <div class="error">
            <?= htmlspecialchars($error) ?>
        </div>
    <?php endif; ?>

</main>

<script>
    lucide.createIcons();

    let scanner = null;
    let sudahScan = false;

    document.getElementById('startScan').addEventListener('click', async function () {
        if (scanner) return;

        if (typeof Html5Qrcode === 'undefined') {
            alert('Library scanner belum berhasil dimuat. Periksa koneksi internet.');
            return;
        }

        scanner = new Html5Qrcode("reader");

        try {
            await scanner.start(
                { facingMode: "environment" },
                {
                    fps: 10,
                    qrbox: { width: 280, height: 140 },
                    formatsToSupport: [
                        Html5QrcodeSupportedFormats.CODE_128,
                        Html5QrcodeSupportedFormats.CODE_39,
                        Html5QrcodeSupportedFormats.EAN_13,
                        Html5QrcodeSupportedFormats.EAN_8
                    ]
                },
                async (decodedText) => {
                    if (sudahScan) return;
                    sudahScan = true;

                    document.getElementById('barcode').value = decodedText;

                    try {
                        await scanner.stop();
                    } catch (e) {}

                    scanner = null;
                    document.getElementById('searchForm').submit();
                }
            );
        } catch (error) {
            scanner = null;
            alert('Kamera tidak dapat diaktifkan. Izinkan akses kamera pada browser.');
        }
    });

    document.getElementById('stopScan').addEventListener('click', async function () {
        if (scanner) {
            try {
                await scanner.stop();
                scanner.clear();
            } catch (error) {}

            scanner = null;
        }

        sudahScan = false;
    });
</script>

</body>
</html>
