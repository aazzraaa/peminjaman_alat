
<?php
session_start();

require_once __DIR__ . '/../config/koneksi.php';

// Proteksi halaman
if (
    !isset($_SESSION['id_user']) ||
    !in_array($_SESSION['role'], ['admin', 'petugas'], true)
) {
    header("Location: ../auth/login.php");
    exit;
}

function e($value)
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function tanggalIndonesia($tanggal)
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

function rupiah($angka)
{
    return 'Rp ' . number_format((float)$angka, 0, ',', '.');
}

// Query detail transaksi
$sqlDetail = "
    SELECT
        p.id_peminjaman,
        p.jumlah,
        p.tgl_pengajuan,
        p.tgl_pinjam,
        p.tgl_kembali_rencana,
        p.status,
        p.catatan,

        peminjam.nama_lengkap AS nama_peminjam,
        peminjam.username AS username_peminjam,

        a.kode_alat,
        a.barcode,
        a.nama_alat,

        petugas.nama_lengkap AS nama_petugas,

        pg.tgl_kembali,
        pg.kondisi_kembali,
        pg.hari_terlambat,
        pg.denda,
        pg.catatan AS catatan_pengembalian,

        petugas_kembali.nama_lengkap AS nama_petugas_pengembalian

    FROM peminjaman p

    INNER JOIN users peminjam
        ON p.id_user = peminjam.id_user

    INNER JOIN alat a
        ON p.id_alat = a.id_alat

    LEFT JOIN users petugas
        ON p.id_petugas = petugas.id_user

    LEFT JOIN pengembalian pg
        ON p.id_peminjaman = pg.id_peminjaman

    LEFT JOIN users petugas_kembali
        ON pg.id_petugas = petugas_kembali.id_user
";

// Jika ID tersedia, tampilkan satu struk
$idPeminjaman = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
$dataStruk = null;
$error = '';

if ($idPeminjaman) {
    $stmt = mysqli_prepare(
        $conn,
        $sqlDetail . " WHERE p.id_peminjaman = ? LIMIT 1"
    );

    if ($stmt) {
        mysqli_stmt_bind_param($stmt, "i", $idPeminjaman);
        mysqli_stmt_execute($stmt);

        $result = mysqli_stmt_get_result($stmt);
        $dataStruk = mysqli_fetch_assoc($result);

        mysqli_stmt_close($stmt);
    }

    if (!$dataStruk) {
        $error = "Data transaksi peminjaman tidak ditemukan.";
    }
} else {
    // Tampilkan daftar transaksi
    $result = mysqli_query(
        $conn,
        $sqlDetail . " ORDER BY p.id_peminjaman DESC LIMIT 100"
    );

    if ($result) {
        $daftarTransaksi = mysqli_fetch_all($result, MYSQLI_ASSOC);
    } else {
        $daftarTransaksi = [];
        $error = "Gagal mengambil data transaksi.";
    }
}

$namaAdmin = $_SESSION['nama_lengkap'] ?? 'Administrator';
?>

<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Cetak Struk Peminjaman | Laboratory</title>

    <script src="https://unpkg.com/lucide@latest"></script>

    <link rel="preconnect" href="https://fonts.googleapis.com">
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
            margin-left: 265px;
            padding: 35px;
            min-height: 100vh;
        }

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

        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 11px 17px;
            border: none;
            border-radius: 9px;
            text-decoration: none;
            font-family: inherit;
            font-size: 12px;
            font-weight: 700;
            cursor: pointer;
            transition: .2s;
        }

        .btn i {
            width: 16px;
            height: 16px;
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

        .btn-print {
            background: #c49a70;
            color: #35251e;
        }

        .btn-print:hover {
            background: #b3865d;
        }

        .content-card {
            background: #fffdf9;
            border: 1px solid #eee3d8;
            border-radius: 15px;
            padding: 23px;
            box-shadow: 0 5px 20px rgba(70, 45, 30, .04);
        }

        .table-wrapper {
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 700px;
        }

        th {
            text-align: left;
            padding: 14px 12px;
            background: #f5eee6;
            color: #76513c;
            font-size: 11px;
            text-transform: uppercase;
            letter-spacing: .5px;
        }

        td {
            padding: 15px 12px;
            border-bottom: 1px solid #f0e8df;
            font-size: 12px;
        }

        .status {
            display: inline-block;
            padding: 6px 10px;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 700;
            text-transform: capitalize;
        }

        .menunggu {
            background: #fff0d4;
            color: #94621e;
        }

        .disetujui {
            background: #e1f2e5;
            color: #347448;
        }

        .ditolak {
            background: #fce4e1;
            color: #a33d35;
        }

        .dikembalikan {
            background: #e5eaf8;
            color: #435c9b;
        }

        .error-message {
            padding: 15px;
            background: #fce4e1;
            color: #a33d35;
            border-radius: 10px;
            font-size: 13px;
            margin-bottom: 20px;
        }

        /* STRUK */

        .receipt {
            max-width: 650px;
            margin: 0 auto;
            background: white;
            padding: 38px;
            border: 1px solid #eadfd4;
            border-radius: 12px;
        }

        .receipt-header {
            text-align: center;
            padding-bottom: 22px;
            border-bottom: 2px dashed #cbb8a6;
        }

        .receipt-logo {
            width: 52px;
            height: 52px;
            background: #76513c;
            color: white;
            border-radius: 15px;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 12px;
        }

        .receipt-logo i {
            width: 27px;
            height: 27px;
        }

        .receipt-header h2 {
            font-family: 'Playfair Display', serif;
            font-size: 23px;
            margin: 0;
            color: #493326;
        }

        .receipt-header p {
            font-size: 10px;
            color: #927b69;
            letter-spacing: 2px;
            margin: 7px 0 0;
        }

        .receipt-title {
            text-align: center;
            margin: 22px 0;
        }

        .receipt-title h3 {
            font-size: 15px;
            letter-spacing: 1px;
            margin: 0 0 6px;
        }

        .receipt-title span {
            font-size: 12px;
            color: #927b69;
        }

        .receipt-info {
            display: flex;
            justify-content: space-between;
            gap: 15px;
            padding: 12px 0;
            border-bottom: 1px solid #f0e8df;
            font-size: 12px;
        }

        .receipt-info span:first-child {
            color: #927b69;
        }

        .receipt-info strong {
            text-align: right;
            max-width: 60%;
        }

        .section-title {
            font-size: 11px;
            font-weight: 800;
            letter-spacing: 1px;
            color: #76513c;
            margin: 24px 0 8px;
            text-transform: uppercase;
        }

        .receipt-note {
            background: #f8f3ed;
            padding: 12px;
            border-radius: 8px;
            margin-top: 15px;
            font-size: 11px;
            color: #76513c;
        }

        .receipt-footer {
            border-top: 2px dashed #cbb8a6;
            text-align: center;
            margin-top: 28px;
            padding-top: 20px;
            font-size: 11px;
            color: #927b69;
            line-height: 1.8;
        }

        .receipt-actions {
            display: flex;
            justify-content: center;
            gap: 10px;
            margin-top: 22px;
            flex-wrap: wrap;
        }

        @media(max-width: 768px) {
            .main-content {
                margin-left: 220px;
                padding: 20px 14px;
            }

            .receipt {
                padding: 22px 16px;
            }
        }

        @media print {
            /* Kertas thermal kecil 58 mm */
            @page {
                size: 58mm auto;
                margin: 2mm;
            }

            html,
            body {
                width: 54mm !important;
                min-width: 54mm !important;
                margin: 0 !important;
                padding: 0 !important;
                background: #fff !important;
                color: #000 !important;
                font-family: Arial, sans-serif !important;
            }

            .admin-sidebar,
            .page-header,
            .receipt-actions,
            .no-print {
                display: none !important;
            }

            .main-content {
                width: 54mm !important;
                max-width: 54mm !important;
                margin: 0 !important;
                padding: 0 !important;
                min-height: 0 !important;
            }

            .content-card {
                width: 54mm !important;
                max-width: 54mm !important;
                margin: 0 !important;
                padding: 0 !important;
                border: 0 !important;
                border-radius: 0 !important;
                box-shadow: none !important;
                background: #fff !important;
            }

            .receipt {
                width: 54mm !important;
                max-width: 54mm !important;
                margin: 0 !important;
                padding: 1mm !important;
                border: 0 !important;
                border-radius: 0 !important;
                box-shadow: none !important;
                background: #fff !important;
                color: #000 !important;
                font-size: 8px !important;
                line-height: 1.3 !important;
                overflow: visible !important;
            }

            .receipt-header {
                padding-bottom: 7px !important;
                border-bottom: 1px dashed #555 !important;
            }

            .receipt-logo {
                width: 25px !important;
                height: 25px !important;
                margin: 0 auto 5px !important;
                border-radius: 5px !important;
                background: #fff !important;
                color: #000 !important;
                border: 1px solid #555 !important;
            }

            .receipt-logo i {
                width: 14px !important;
                height: 14px !important;
            }

            .receipt-header h2 {
                font-family: Arial, sans-serif !important;
                font-size: 13px !important;
                color: #000 !important;
            }

            .receipt-header p {
                margin-top: 3px !important;
                font-size: 6px !important;
                letter-spacing: 1px !important;
                color: #222 !important;
            }

            .receipt-title {
                margin: 9px 0 !important;
            }

            .receipt-title h3 {
                margin-bottom: 3px !important;
                font-size: 9px !important;
                letter-spacing: .3px !important;
                color: #000 !important;
            }

            .receipt-title span {
                font-size: 7px !important;
                color: #222 !important;
                overflow-wrap: anywhere;
            }

            .section-title {
                margin: 11px 0 3px !important;
                padding-top: 4px !important;
                border-top: 1px dashed #999;
                font-size: 7px !important;
                letter-spacing: .3px !important;
                color: #000 !important;
            }

            .receipt-info {
                display: flex !important;
                justify-content: space-between !important;
                align-items: flex-start !important;
                gap: 5px !important;
                padding: 3px 0 !important;
                border-bottom: 1px dotted #ddd !important;
                font-size: 7.5px !important;
                line-height: 1.25 !important;
                color: #000 !important;
                break-inside: avoid;
            }

            .receipt-info span:first-child {
                flex: 0 0 42% !important;
                color: #222 !important;
            }

            .receipt-info strong {
                flex: 1 1 auto !important;
                max-width: 58% !important;
                text-align: right !important;
                overflow-wrap: anywhere !important;
                color: #000 !important;
            }

            .receipt-note {
                margin-top: 6px !important;
                padding: 5px !important;
                border: 1px solid #ddd !important;
                border-radius: 0 !important;
                background: #fff !important;
                color: #000 !important;
                font-size: 7px !important;
                overflow-wrap: anywhere !important;
            }

            .receipt-footer {
                margin-top: 10px !important;
                padding-top: 7px !important;
                border-top: 1px dashed #555 !important;
                font-size: 7px !important;
                line-height: 1.45 !important;
                color: #000 !important;
            }

            * {
                -webkit-print-color-adjust: exact !important;
                print-color-adjust: exact !important;
            }
        }
    </style>
</head>

<body>

<?php include __DIR__ . '/sidebar.php'; ?>

<main class="main-content">

    <?php if ($idPeminjaman && $dataStruk): ?>

        <!-- DETAIL STRUK -->

        <div class="page-header no-print">

            <div>
                <h1>Struk Peminjaman</h1>
                <p>Detail bukti transaksi peminjaman alat laboratorium.</p>
            </div>

            <a href="cetak_struk.php" class="btn btn-light">
                <i data-lucide="arrow-left"></i>
                Kembali
            </a>

        </div>


        <div class="content-card">

            <div class="receipt">

                <div class="receipt-header">

                    <div class="receipt-logo">
                        <i data-lucide="flask-conical"></i>
                    </div>

                    <h2>LABORATORY</h2>

                    <p>EQUIPMENT BORROWING SYSTEM</p>

                </div>


                <div class="receipt-title">

                    <h3>BUKTI PEMINJAMAN ALAT</h3>

                    <span>
                        Nomor Transaksi:
                        #<?= str_pad($dataStruk['id_peminjaman'], 5, '0', STR_PAD_LEFT) ?>
                    </span>

                </div>


                <div class="section-title">
                    Informasi Peminjam
                </div>

                <div class="receipt-info">
                    <span>Nama Peminjam</span>
                    <strong><?= e($dataStruk['nama_peminjam']) ?></strong>
                </div>

                <div class="receipt-info">
                    <span>Username</span>
                    <strong><?= e($dataStruk['username_peminjam']) ?></strong>
                </div>

                <div class="receipt-info">
                    <span>Tanggal Pengajuan</span>
                    <strong><?= tanggalIndonesia($dataStruk['tgl_pengajuan']) ?></strong>
                </div>


                <div class="section-title">
                    Detail Alat
                </div>

                <div class="receipt-info">
                    <span>Kode Alat</span>
                    <strong><?= e($dataStruk['kode_alat']) ?></strong>
                </div>

                <div class="receipt-info">
                    <span>Barcode</span>
                    <strong><?= e($dataStruk['barcode'] ?: $dataStruk['kode_alat']) ?></strong>
                </div>

                <div class="receipt-info">
                    <span>Nama Alat</span>
                    <strong><?= e($dataStruk['nama_alat']) ?></strong>
                </div>

                <div class="receipt-info">
                    <span>Jumlah</span>
                    <strong><?= (int)$dataStruk['jumlah'] ?> unit</strong>
                </div>


                <div class="section-title">
                    Informasi Peminjaman
                </div>

                <div class="receipt-info">
                    <span>Tanggal Pinjam</span>
                    <strong><?= tanggalIndonesia($dataStruk['tgl_pinjam']) ?></strong>
                </div>

                <div class="receipt-info">
                    <span>Rencana Kembali</span>
                    <strong><?= tanggalIndonesia($dataStruk['tgl_kembali_rencana']) ?></strong>
                </div>

                <div class="receipt-info">
                    <span>Status</span>
                    <strong>
                        <?= ucfirst(e($dataStruk['status'])) ?>
                    </strong>
                </div>

                <div class="receipt-info">
                    <span>Petugas</span>
                    <strong><?= e($dataStruk['nama_petugas'] ?: '-') ?></strong>
                </div>


                <?php if (!empty($dataStruk['tgl_kembali'])): ?>

                    <div class="section-title">
                        Informasi Pengembalian
                    </div>

                    <div class="receipt-info">
                        <span>Tanggal Kembali</span>
                        <strong><?= tanggalIndonesia($dataStruk['tgl_kembali']) ?></strong>
                    </div>

                    <div class="receipt-info">
                        <span>Kondisi Alat</span>
                        <strong><?= e($dataStruk['kondisi_kembali']) ?></strong>
                    </div>

                    <div class="receipt-info">
                        <span>Hari Terlambat</span>
                        <strong><?= (int)$dataStruk['hari_terlambat'] ?> hari</strong>
                    </div>

                    <div class="receipt-info">
                        <span>Denda</span>
                        <strong><?= rupiah($dataStruk['denda']) ?></strong>
                    </div>

                    <div class="receipt-info">
                        <span>Petugas Pengembalian</span>
                        <strong><?= e($dataStruk['nama_petugas_pengembalian'] ?: '-') ?></strong>
                    </div>

                    <?php if (!empty($dataStruk['catatan_pengembalian'])): ?>
                        <div class="receipt-note">
                            <strong>Catatan Pengembalian:</strong><br>
                            <?= e($dataStruk['catatan_pengembalian']) ?>
                        </div>
                    <?php endif; ?>

                <?php endif; ?>


                <?php if (!empty($dataStruk['catatan'])): ?>

                    <div class="receipt-note">
                        <strong>Catatan Peminjaman:</strong><br>
                        <?= e($dataStruk['catatan']) ?>
                    </div>

                <?php endif; ?>


                <div class="receipt-footer">

                    <strong>Terima kasih telah menggunakan layanan kami.</strong>
                    <br>

                    Simpan struk ini sebagai bukti transaksi peminjaman alat.
                    <br>

                    Dicetak pada:
                    <?= date('d-m-Y H:i:s') ?>

                </div>

            </div>


            <div class="receipt-actions no-print">

                <button
                    type="button"
                    onclick="window.print()"
                    class="btn btn-print"
                >
                    <i data-lucide="printer"></i>
                    Cetak Struk
                </button>

                <a href="cetak_struk.php" class="btn btn-light">
                    <i data-lucide="list"></i>
                    Daftar Transaksi
                </a>

            </div>

        </div>


    <?php else: ?>

        <!-- DAFTAR TRANSAKSI -->

        <div class="page-header">

            <div>
                <h1>Cetak Struk</h1>
                <p>Kelola dan cetak bukti transaksi peminjaman alat.</p>
            </div>

        </div>


        <?php if ($error): ?>

            <div class="error-message">
                <?= e($error) ?>
            </div>

        <?php endif; ?>


        <div class="content-card">

            <div class="table-wrapper">

                <table>

                    <thead>
                        <tr>
                            <th>No.</th>
                            <th>ID Transaksi</th>
                            <th>Peminjam</th>
                            <th>Nama Alat</th>
                            <th>Jumlah</th>
                            <th>Tanggal Pinjam</th>
                            <th>Status</th>
                            <th>Aksi</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php if (!empty($daftarTransaksi)): ?>

                        <?php $no = 1; ?>

                        <?php foreach ($daftarTransaksi as $transaksi): ?>

                            <tr>

                                <td><?= $no++ ?></td>

                                <td>
                                    <strong>
                                        #<?= str_pad($transaksi['id_peminjaman'], 5, '0', STR_PAD_LEFT) ?>
                                    </strong>
                                </td>

                                <td>
                                    <?= e($transaksi['nama_peminjam']) ?>
                                </td>

                                <td>
                                    <?= e($transaksi['nama_alat']) ?>
                                </td>

                                <td>
                                    <?= (int)$transaksi['jumlah'] ?> unit
                                </td>

                                <td>
                                    <?= tanggalIndonesia($transaksi['tgl_pinjam']) ?>
                                </td>

                                <td>
                                    <span class="status <?= e($transaksi['status']) ?>">
                                        <?= e($transaksi['status']) ?>
                                    </span>
                                </td>

                                <td>
                                    <a
                                        href="cetak_struk.php?id=<?= (int)$transaksi['id_peminjaman'] ?>"
                                        class="btn btn-primary"
                                    >
                                        <i data-lucide="receipt"></i>
                                        Lihat Struk
                                    </a>
                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php else: ?>

                        <tr>
                            <td colspan="8" style="text-align:center;padding:35px;color:#927b69;">
                                <i data-lucide="inbox"></i>
                                <br><br>
                                Belum ada data transaksi peminjaman.
                            </td>
                        </tr>

                    <?php endif; ?>

                    </tbody>

                </table>

            </div>

        </div>

    <?php endif; ?>

</main>

<script>
    if (typeof lucide !== 'undefined') {
        lucide.createIcons();
    }
</script>

</body>
</html>
