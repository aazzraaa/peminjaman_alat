
<?php
session_start();
require_once __DIR__ . '/../config/koneksi.php';

// ==========================================
// PROTEKSI LOGIN ADMIN
// ==========================================
if (
    !isset($_SESSION['id_user']) ||
    !isset($_SESSION['role']) ||
    $_SESSION['role'] !== 'admin'
) {
    header("Location: ../auth/login.php");
    exit;
}

// ==========================================
// FUNGSI KEAMANAN
// ==========================================
function e($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

// ==========================================
// AMBIL DATA ALAT
// ==========================================
$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($id > 0) {
    $stmt = mysqli_prepare(
        $conn,
        "SELECT id_alat, kode_alat, barcode, nama_alat
         FROM alat
         WHERE id_alat = ?"
    );

    mysqli_stmt_bind_param($stmt, "i", $id);
    mysqli_stmt_execute($stmt);

    $result = mysqli_stmt_get_result($stmt);
    $alatList = mysqli_fetch_all($result, MYSQLI_ASSOC);

    mysqli_stmt_close($stmt);
} else {
    $result = mysqli_query(
        $conn,
        "SELECT id_alat, kode_alat, barcode, nama_alat
         FROM alat
         ORDER BY id_alat ASC"
    );

    if (!$result) {
        die("Gagal mengambil data alat: " . e(mysqli_error($conn)));
    }

    $alatList = mysqli_fetch_all($result, MYSQLI_ASSOC);
}
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Cetak Label Barcode | Admin Panel</title>

    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Playfair+Display:wght@600;700&display=swap" rel="stylesheet">

    <script src="https://unpkg.com/lucide@latest"></script>
    <script src="https://cdn.jsdelivr.net/npm/jsbarcode@3.11.6/dist/JsBarcode.all.min.js"></script>

    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            background: #f5f0e9;
            font-family: 'DM Sans', sans-serif;
            color: #493326;
        }

        .main-content {
            margin-left: 260px;
            min-height: 100vh;
            padding: 35px;
        }

        /* HEADER */
        .header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 20px;
            margin-bottom: 25px;
        }

        .breadcrumb {
            color: #a18b7a;
            font-size: 11px;
            margin-bottom: 8px;
        }

        .header h1 {
            font-family: 'Playfair Display', serif;
            font-size: 28px;
            margin: 0 0 7px;
        }

        .header p {
            color: #978474;
            font-size: 12px;
            margin: 0;
        }

        /* BUTTON */
        .header-actions {
            display: flex;
            gap: 9px;
            flex-wrap: wrap;
        }

        .btn {
            border: none;
            border-radius: 8px;
            padding: 11px 15px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            font-family: inherit;
            font-size: 12px;
            font-weight: 700;
            cursor: pointer;
            text-decoration: none;
            transition: .2s;
        }

        .btn-primary {
            background: #76513c;
            color: white;
        }

        .btn-primary:hover {
            background: #493326;
        }

        .btn-secondary {
            background: #eee3d8;
            color: #76513c;
        }

        .btn-secondary:hover {
            background: #e3d2c1;
        }

        /* INFORMATION */
        .info-card {
            display: flex;
            align-items: center;
            gap: 13px;
            background: #fffdf9;
            border: 1px solid #eee3d8;
            border-radius: 12px;
            padding: 17px 20px;
            margin-bottom: 25px;
        }

        .info-icon {
            width: 42px;
            height: 42px;
            border-radius: 10px;
            background: #f0e3d7;
            color: #76513c;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }

        .info-card strong {
            font-size: 13px;
            display: block;
            margin-bottom: 4px;
        }

        .info-card p {
            font-size: 11px;
            color: #978474;
            margin: 0;
        }

        /* SECTION TITLE */
        .section-title {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 17px;
        }

        .section-title h3 {
            font-size: 16px;
            margin: 0;
        }

        .section-title span {
            color: #978474;
            font-size: 11px;
        }

        /* LABEL CARDS */
        .labels {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 17px;
        }

        .label {
            background: #fffdf9;
            border: 1px solid #e8dbce;
            border-radius: 13px;
            padding: 20px 15px;
            min-height: 190px;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            text-align: center;
            cursor: pointer;
            transition: .25s;
            position: relative;
        }

        .label:hover {
            transform: translateY(-5px);
            border-color: #a47b5b;
            box-shadow: 0 10px 25px rgba(70,45,30,.10);
        }

        .label:focus-visible {
            outline: 3px solid #a47b5b;
            outline-offset: 3px;
        }

        .label-top {
            width: 100%;
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 15px;
        }

        .label-tag {
            background: #f0e3d7;
            color: #76513c;
            padding: 5px 8px;
            border-radius: 20px;
            font-size: 9px;
            font-weight: 700;
        }

        .label-click {
            color: #a18b7a;
            font-size: 9px;
            display: flex;
            align-items: center;
            gap: 4px;
        }

        .label-brand {
            color: #8b7059;
            font-size: 9px;
            font-weight: 800;
            letter-spacing: 1.5px;
            margin-bottom: 9px;
        }

        .label-name {
            color: #493326;
            font-size: 14px;
            font-weight: 800;
            margin-bottom: 5px;
        }

        .label-code {
            color: #8b7059;
            font-size: 11px;
            margin-bottom: 10px;
        }

        .label svg {
            max-width: 100%;
            height: 48px;
        }

        .empty {
            background: #fffdf9;
            border: 1px solid #eee3d8;
            border-radius: 12px;
            padding: 55px 20px;
            text-align: center;
            color: #978474;
        }

        .empty i {
            display: block;
            margin: 0 auto 13px;
        }

        .empty strong {
            display: block;
            color: #493326;
            margin-bottom: 6px;
        }

        /* MODAL */
        .modal-overlay {
            display: none;
            position: fixed;
            inset: 0;
            z-index: 9999;
            background: rgba(35,25,20,.65);
            justify-content: center;
            align-items: center;
            padding: 20px;
            backdrop-filter: blur(3px);
        }

        .modal-overlay.active {
            display: flex;
        }

        .modal-card {
            background: #fffdf9;
            width: 100%;
            max-width: 460px;
            border-radius: 16px;
            padding: 25px;
            box-shadow: 0 20px 60px rgba(0,0,0,.2);
            animation: modalMasuk .2s ease;
        }

        @keyframes modalMasuk {
            from {
                opacity: 0;
                transform: translateY(15px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        .modal-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 20px;
        }

        .modal-header h2 {
            font-size: 17px;
            margin: 0;
        }

        .close-modal {
            width: 33px;
            height: 33px;
            border: none;
            background: #f0e7de;
            color: #76513c;
            border-radius: 8px;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .modal-preview {
            border: 1px dashed #d8c5b3;
            background: white;
            border-radius: 12px;
            padding: 30px 15px;
            text-align: center;
            margin-bottom: 18px;
        }

        .modal-preview .label-brand {
            font-size: 10px;
        }

        .modal-preview h3 {
            font-size: 19px;
            color: #493326;
            margin: 8px 0;
        }

        .modal-preview .modal-kode {
            font-size: 12px;
            color: #8b7059;
            margin-bottom: 15px;
        }

        .modal-preview svg {
            max-width: 100%;
            height: auto;
        }

        .detail-box {
            background: #f7f1e9;
            border-radius: 9px;
            padding: 12px 14px;
            margin-bottom: 17px;
        }

        .detail-row {
            display: flex;
            justify-content: space-between;
            gap: 10px;
            padding: 6px 0;
            font-size: 11px;
        }

        .detail-row span:first-child {
            color: #978474;
        }

        .detail-row strong {
            color: #493326;
            text-align: right;
            overflow-wrap: anywhere;
        }

        .modal-actions {
            display: flex;
            gap: 10px;
        }

        .modal-actions button {
            flex: 1;
        }

        /* RESPONSIVE */
        @media(max-width: 1150px) {
            .labels {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media(max-width: 850px) {
            .main-content {
                margin-left: 220px;
                padding: 22px 15px;
            }

            .header {
                align-items: flex-start;
                flex-direction: column;
            }
        }

        @media(max-width: 550px) {
            .labels {
                grid-template-columns: 1fr;
            }

            .modal-card {
                padding: 18px;
            }
        }

        /* PRINT SEMUA LABEL */
        @media print {
            @page {
                margin: 8mm;
            }

            body {
                background: white;
                margin: 0;
                padding: 0;
            }

            .admin-sidebar,
            .sidebar,
            aside,
            .no-print,
            .header,
            .info-card,
            .section-title,
            .modal-overlay {
                display: none !important;
            }

            .main-content {
                margin: 0 !important;
                padding: 0 !important;
                width: 100%;
                min-height: auto;
                background: white;
            }

            .labels {
                grid-template-columns: repeat(3, minmax(0, 1fr));
                gap: 8px;
            }

            .label {
                min-height: 135px;
                border: 1px solid #999;
                border-radius: 3px;
                padding: 12px;
                box-shadow: none !important;
                transform: none !important;
                break-inside: avoid;
                cursor: default;
            }

            .label-top {
                display: none;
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
            <div class="breadcrumb">
                ADMIN / INVENTARIS / CETAK LABEL
            </div>

            <h1>Cetak Label Barcode</h1>

            <p>
                Kelola, lihat detail, dan cetak label inventaris alat laboratorium.
            </p>
        </div>

        <div class="header-actions no-print">

            <a href="alat.php" class="btn btn-secondary">
                <i data-lucide="arrow-left" size="15"></i>
                Kembali
            </a>

            <button class="btn btn-primary" onclick="cetakSemuaLabel()">
                <i data-lucide="printer" size="15"></i>
                Cetak Semua Label
            </button>

        </div>

    </header>

    <!-- INFORMASI -->
    <div class="info-card no-print">

        <div class="info-icon">
            <i data-lucide="barcode"></i>
        </div>

        <div>
            <strong><?= count($alatList) ?> Label Alat Tersedia</strong>
            <p>
                Klik salah satu card label untuk melihat detail barcode
                dan mencetak label secara individual.
            </p>
        </div>

    </div>

    <!-- DAFTAR LABEL -->
    <div class="section-title no-print">
        <h3>Daftar Label Inventaris</h3>
        <span><?= count($alatList) ?> jenis alat</span>
    </div>

    <?php if (empty($alatList)): ?>

        <div class="empty">
            <i data-lucide="package-open" size="38"></i>
            <strong>Data alat belum tersedia</strong>
            <p>Tambahkan data alat terlebih dahulu melalui menu Data Alat.</p>
        </div>

    <?php else: ?>

        <section class="labels" id="daftarLabel">

            <?php foreach ($alatList as $alat): ?>

                <?php
                $barcodeValue = $alat['barcode'] ?: $alat['kode_alat'];
                ?>

                <div
                    class="label"
                    role="button"
                    tabindex="0"
                    aria-label="Lihat label <?= e($alat['nama_alat']) ?>"
                    onclick="bukaPopupLabel(
                        <?= (int)$alat['id_alat'] ?>,
                        <?= htmlspecialchars(json_encode($alat['nama_alat']), ENT_QUOTES, 'UTF-8') ?>,
                        <?= htmlspecialchars(json_encode($alat['kode_alat']), ENT_QUOTES, 'UTF-8') ?>,
                        <?= htmlspecialchars(json_encode($barcodeValue), ENT_QUOTES, 'UTF-8') ?>
                    )"
                    onkeydown="if(event.key === 'Enter' || event.key === ' ') { event.preventDefault(); this.click(); }"
                >

                    <div class="label-top">
                        <span class="label-tag">
                            LABEL INVENTARIS
                        </span>

                        <span class="label-click">
                            <i data-lucide="maximize-2" size="11"></i>
                            Klik detail
                        </span>
                    </div>

                    <div class="label-brand">
                        LABORATORY EQUIPMENT
                    </div>

                    <div class="label-name">
                        <?= e($alat['nama_alat']) ?>
                    </div>

                    <div class="label-code">
                        <?= e($alat['kode_alat']) ?>
                    </div>

                    <svg
                        class="barcode"
                        data-value="<?= e($barcodeValue) ?>"
                    ></svg>

                </div>

            <?php endforeach; ?>

        </section>

    <?php endif; ?>

</main>

<!-- =====================================
     POPUP DETAIL LABEL
====================================== -->
<div class="modal-overlay" id="modalLabel" onclick="klikLuarModal(event)">

    <div class="modal-card">

        <div class="modal-header">
            <h2>Detail Label Barcode</h2>

            <button class="close-modal" onclick="tutupPopupLabel()" type="button">
                <i data-lucide="x" size="18"></i>
            </button>
        </div>

        <div class="modal-preview">

            <div class="label-brand">
                LABORATORY EQUIPMENT
            </div>

            <h3 id="modalNama">Nama Alat</h3>

            <div class="modal-kode" id="modalKode">
                Kode Alat
            </div>

            <svg id="modalBarcode"></svg>

        </div>

        <div class="detail-box">

            <div class="detail-row">
                <span>ID Alat</span>
                <strong id="modalId">-</strong>
            </div>

            <div class="detail-row">
                <span>Nama Alat</span>
                <strong id="detailNama">-</strong>
            </div>

            <div class="detail-row">
                <span>Kode Alat</span>
                <strong id="detailKode">-</strong>
            </div>

            <div class="detail-row">
                <span>Nomor Barcode</span>
                <strong id="detailBarcode">-</strong>
            </div>

        </div>

        <div class="modal-actions">

            <button
                class="btn btn-secondary"
                type="button"
                onclick="tutupPopupLabel()"
            >
                Tutup
            </button>

            <button
                class="btn btn-primary"
                type="button"
                onclick="cetakLabelPopup()"
            >
                <i data-lucide="printer" size="15"></i>
                Cetak Label
            </button>

        </div>

    </div>

</div>

<script>
    // =====================================
    // GENERATE BARCODE PADA SEMUA CARD
    // =====================================
    lucide.createIcons();

    document.querySelectorAll('.barcode').forEach(function(element) {

        try {
            JsBarcode(element, element.dataset.value, {
                format: "CODE128",
                width: 1.5,
                height: 42,
                displayValue: true,
                fontSize: 11,
                margin: 2,
                background: "#ffffff",
                lineColor: "#35251e"
            });
        } catch (error) {
            element.outerHTML =
                '<span style="font-size:10px;color:red">Barcode tidak valid</span>';
        }

    });

    // =====================================
    // DATA LABEL YANG SEDANG DIBUKA
    // =====================================
    let labelAktif = null;

    // =====================================
    // BUKA POPUP
    // =====================================
    function bukaPopupLabel(id, nama, kode, barcode) {

        labelAktif = {
            id: id,
            nama: nama,
            kode: kode,
            barcode: barcode
        };

        document.getElementById('modalId').textContent = id;
        document.getElementById('modalNama').textContent = nama;
        document.getElementById('modalKode').textContent = kode;

        document.getElementById('detailNama').textContent = nama;
        document.getElementById('detailKode').textContent = kode;
        document.getElementById('detailBarcode').textContent = barcode;

        try {
            JsBarcode('#modalBarcode', barcode, {
                format: "CODE128",
                width: 2,
                height: 65,
                displayValue: true,
                fontSize: 13,
                margin: 5,
                background: "#ffffff",
                lineColor: "#35251e"
            });
        } catch (error) {
            document.getElementById('modalBarcode').innerHTML = '';
        }

        document.getElementById('modalLabel').classList.add('active');

        document.body.style.overflow = 'hidden';
    }

    // =====================================
    // TUTUP POPUP
    // =====================================
    function tutupPopupLabel() {

        document.getElementById('modalLabel').classList.remove('active');

        document.body.style.overflow = '';

    }

    function klikLuarModal(event) {

        if (event.target.id === 'modalLabel') {
            tutupPopupLabel();
        }

    }

    // Tombol ESC
    document.addEventListener('keydown', function(event) {

        if (event.key === 'Escape') {
            tutupPopupLabel();
        }

    });

    // =====================================
    // CETAK SATU LABEL
    // =====================================
    function cetakLabelPopup() {

        if (!labelAktif) {
            alert('Pilih label terlebih dahulu.');
            return;
        }

        const label = labelAktif;

        const printWindow = window.open(
            '',
            '_blank',
            'width=600,height=500'
        );

        if (!printWindow) {
            alert('Pop-up browser diblokir. Izinkan pop-up untuk mencetak label.');
            return;
        }

        const nama = escapeHtml(label.nama);
        const kode = escapeHtml(label.kode);
        const barcode = JSON.stringify(label.barcode);

        printWindow.document.open();

        printWindow.document.write(`
            <!DOCTYPE html>
            <html lang="id">
            <head>
                <meta charset="UTF-8">
                <title>Cetak Label ${kode}</title>

                <script src="https://cdn.jsdelivr.net/npm/jsbarcode@3.11.6/dist/JsBarcode.all.min.js"><\/script>

                <style>
                    @page {
                        margin: 8mm;
                    }

                    body {
                        font-family: Arial, sans-serif;
                        margin: 0;
                        padding: 10px;
                        text-align: center;
                    }

                    .label {
                        border: 1px solid #999;
                        border-radius: 3px;
                        width: 280px;
                        min-height: 135px;
                        margin: auto;
                        padding: 18px;
                        display: flex;
                        flex-direction: column;
                        align-items: center;
                        justify-content: center;
                    }

                    .brand {
                        font-size: 10px;
                        font-weight: bold;
                        letter-spacing: 1.5px;
                        margin-bottom: 10px;
                    }

                    h3 {
                        font-size: 14px;
                        margin: 0 0 6px;
                    }

                    p {
                        font-size: 10px;
                        margin: 0 0 10px;
                    }

                    svg {
                        max-width: 100%;
                        height: auto;
                    }
                </style>
            </head>

            <body>

                <div class="label">
                    <div class="brand">LABORATORY EQUIPMENT</div>

                    <h3>${nama}</h3>

                    <p>${kode}</p>

                    <svg id="barcode"></svg>
                </div>

                <script>
                    JsBarcode('#barcode', ${barcode}, {
                        format: 'CODE128',
                        width: 2,
                        height: 55,
                        displayValue: true,
                        fontSize: 12,
                        margin: 3
                    });

                    window.onload = function() {
                        setTimeout(function() {
                            window.print();
                        }, 500);
                    };
                <\/script>

            </body>
            </html>
        `);

        printWindow.document.close();

    }

    // =====================================
    // CETAK SEMUA LABEL
    // =====================================
    function cetakSemuaLabel() {

        if (document.querySelectorAll('.label').length === 0) {
            alert('Tidak ada label yang dapat dicetak.');
            return;
        }

        window.print();

    }

    // =====================================
    // ESCAPE HTML UNTUK CETAK
    // =====================================
    function escapeHtml(value) {

        return String(value).replace(/[&<>"']/g, function(char) {

            return {
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#039;'
            }[char];

        });

    }
</script>

</body>
</html>
