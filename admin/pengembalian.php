
<?php
session_start();
date_default_timezone_set('Asia/Jakarta');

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

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// ==========================================
// FUNGSI BANTU
// ==========================================

function e($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function rupiah($angka)
{
    return 'Rp ' . number_format((float) $angka, 0, ',', '.');
}

function redirectPengembalian()
{
    header("Location: pengembalian.php");
    exit;
}

function hitungHariTerlambat($tanggalRencana, $tanggalKembali)
{
    $rencana = new DateTime($tanggalRencana);
    $kembali = new DateTime($tanggalKembali);

    if ($kembali <= $rencana) {
        return 0;
    }

    return (int) $rencana->diff($kembali)->days;
}

// ==========================================
// CSRF TOKEN
// ==========================================

if (empty($_SESSION['csrf_pengembalian'])) {
    $_SESSION['csrf_pengembalian'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['csrf_pengembalian'];

// ==========================================
// FLASH MESSAGE
// ==========================================

$pesan = $_SESSION['flash_pengembalian'] ?? '';
unset($_SESSION['flash_pengembalian']);

$error = '';

// ==========================================
// PROSES PENGEMBALIAN
// ==========================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    try {
        if (
            !isset($_POST['csrf_token']) ||
            !hash_equals($csrfToken, $_POST['csrf_token'])
        ) {
            throw new Exception("Token keamanan tidak valid. Silakan muat ulang halaman.");
        }

        $idPeminjaman = (int) ($_POST['id_peminjaman'] ?? 0);
        $tanggalKembali = $_POST['tgl_kembali'] ?? date('Y-m-d');
        $catatanUmum = trim($_POST['catatan_umum'] ?? '');
        $itemsPost = $_POST['items'] ?? [];

        if ($idPeminjaman <= 0) {
            throw new Exception("Transaksi peminjaman tidak valid.");
        }

        $tanggalObj = DateTime::createFromFormat('Y-m-d', $tanggalKembali);

        if (!$tanggalObj || $tanggalObj->format('Y-m-d') !== $tanggalKembali) {
            throw new Exception("Tanggal pengembalian tidak valid.");
        }

        if (!is_array($itemsPost)) {
            throw new Exception("Data kondisi alat tidak valid.");
        }

        $conn->begin_transaction();

        // --------------------------------------
        // KUNCI TRANSAKSI PEMINJAMAN
        // --------------------------------------

        $stmt = $conn->prepare("
            SELECT
                p.id_peminjaman,
                p.tgl_pinjam,
                p.tgl_kembali_rencana,
                p.status,
                u.nama_lengkap
            FROM peminjaman p
            JOIN users u ON u.id_user = p.id_user
            WHERE p.id_peminjaman = ?
            FOR UPDATE
        ");

        $stmt->bind_param("i", $idPeminjaman);
        $stmt->execute();

        $transaksi = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$transaksi) {
            throw new Exception("Data peminjaman tidak ditemukan.");
        }

        if ($transaksi['status'] !== 'disetujui') {
            throw new Exception("Hanya peminjaman yang sudah disetujui yang dapat dikembalikan.");
        }

        if ($tanggalKembali < $transaksi['tgl_pinjam']) {
            throw new Exception("Tanggal pengembalian tidak boleh sebelum tanggal peminjaman.");
        }

        // --------------------------------------
        // CEK APAKAH SUDAH PERNAH DIKEMBALIKAN
        // --------------------------------------

        $stmt = $conn->prepare("
            SELECT id_pengembalian
            FROM pengembalian
            WHERE id_peminjaman = ?
            LIMIT 1
        ");

        $stmt->bind_param("i", $idPeminjaman);
        $stmt->execute();

        $sudahKembali = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($sudahKembali) {
            throw new Exception("Transaksi ini sudah memiliki data pengembalian.");
        }

        // --------------------------------------
        // AMBIL SELURUH DETAIL ALAT
        // --------------------------------------

        $stmt = $conn->prepare("
            SELECT
                dp.id_detail,
                dp.id_alat,
                dp.jumlah,
                dp.jumlah_kembali,
                (dp.jumlah - dp.jumlah_kembali) AS sisa,
                a.nama_alat
            FROM detail_peminjaman dp
            JOIN alat a ON a.id_alat = dp.id_alat
            WHERE dp.id_peminjaman = ?
              AND dp.jumlah > dp.jumlah_kembali
            FOR UPDATE
        ");

        $stmt->bind_param("i", $idPeminjaman);
        $stmt->execute();

        $resultDetail = $stmt->get_result();

        $detailAlat = [];

        while ($row = $resultDetail->fetch_assoc()) {
            $detailAlat[] = $row;
        }

        $stmt->close();

        if (empty($detailAlat)) {
            throw new Exception("Tidak ada alat yang perlu dikembalikan pada transaksi ini.");
        }

        // --------------------------------------
        // HITUNG KETERLAMBATAN
        // --------------------------------------

        $hariTerlambat = hitungHariTerlambat(
            $transaksi['tgl_kembali_rencana'],
            $tanggalKembali
        );

        // --------------------------------------
        // AMBIL ATURAN DENDA KETERLAMBATAN
        // --------------------------------------

        $aturanTerlambat = null;

        if ($hariTerlambat > 0) {
            $resultAturan = $conn->query("
                SELECT *
                FROM jenis_denda
                WHERE kategori = 'terlambat'
                  AND satuan = 'per_hari'
                  AND status = 'aktif'
                ORDER BY id_jenis_denda DESC
                LIMIT 1
            ");

            $aturanTerlambat = $resultAturan->fetch_assoc();
        }

        // --------------------------------------
        // VALIDASI KONDISI DAN DENDA SETIAP ALAT
        // --------------------------------------

        $dataPengembalian = [];
        $totalDenda = 0;
        $kondisiUmum = 'baik';

        foreach ($detailAlat as $detail) {

            $idDetail = (int) $detail['id_detail'];
            $sisa = (int) $detail['sisa'];

            if (!isset($itemsPost[$idDetail]) || !is_array($itemsPost[$idDetail])) {
                throw new Exception("Kondisi alat belum diisi secara lengkap.");
            }

            $input = $itemsPost[$idDetail];

            $kondisi = $input['kondisi'] ?? '';
            $idJenisDenda = (int) ($input['id_jenis_denda'] ?? 0);
            $catatan = trim($input['catatan'] ?? '');

            $kondisiValid = [
                'baik',
                'rusak ringan',
                'rusak berat',
                'hilang'
            ];

            if (!in_array($kondisi, $kondisiValid, true)) {
                throw new Exception("Kondisi alat tidak valid.");
            }

            $aturanDenda = null;
            $subtotalDenda = 0;
            $jumlahDenda = 0;

            // ----------------------------------
            // DENDA KERUSAKAN / KEHILANGAN
            // ----------------------------------

            if ($kondisi === 'rusak ringan' || $kondisi === 'rusak berat') {

                if ($idJenisDenda <= 0) {
                    throw new Exception(
                        "Pilih aturan denda kerusakan untuk alat " . $detail['nama_alat']
                    );
                }

                $stmt = $conn->prepare("
                    SELECT *
                    FROM jenis_denda
                    WHERE id_jenis_denda = ?
                      AND kategori = 'kerusakan'
                      AND status = 'aktif'
                    LIMIT 1
                ");

                $stmt->bind_param("i", $idJenisDenda);
                $stmt->execute();

                $aturanDenda = $stmt->get_result()->fetch_assoc();
                $stmt->close();

                if (!$aturanDenda) {
                    throw new Exception("Aturan denda kerusakan tidak ditemukan atau tidak aktif.");
                }

            } elseif ($kondisi === 'hilang') {

                if ($idJenisDenda <= 0) {
                    throw new Exception(
                        "Pilih aturan denda kehilangan untuk alat " . $detail['nama_alat']
                    );
                }

                $stmt = $conn->prepare("
                    SELECT *
                    FROM jenis_denda
                    WHERE id_jenis_denda = ?
                      AND kategori = 'kehilangan'
                      AND status = 'aktif'
                    LIMIT 1
                ");

                $stmt->bind_param("i", $idJenisDenda);
                $stmt->execute();

                $aturanDenda = $stmt->get_result()->fetch_assoc();
                $stmt->close();

                if (!$aturanDenda) {
                    throw new Exception("Aturan denda kehilangan tidak ditemukan atau tidak aktif.");
                }
            }

            // ----------------------------------
            // HITUNG NOMINAL DENDA
            // ----------------------------------

            if ($aturanDenda) {

                $nominal = (float) $aturanDenda['nominal'];

                if ($aturanDenda['satuan'] === 'per_unit') {
                    $jumlahDenda = $sisa;
                    $subtotalDenda = $nominal * $sisa;

                } elseif ($aturanDenda['satuan'] === 'tetap') {
                    $jumlahDenda = 1;
                    $subtotalDenda = $nominal;

                } else {
                    throw new Exception(
                        "Aturan denda kerusakan atau kehilangan tidak boleh menggunakan satuan per hari."
                    );
                }

                $totalDenda += $subtotalDenda;
            }

            // ----------------------------------
            // KONDISI AGREGAT UNTUK TABEL LAMA
            // ----------------------------------

            if ($kondisi === 'rusak berat' || $kondisi === 'hilang') {
                $kondisiUmum = 'rusak berat';

            } elseif ($kondisi === 'rusak ringan' && $kondisiUmum === 'baik') {
                $kondisiUmum = 'rusak ringan';
            }

            $dataPengembalian[] = [
                'id_detail' => $idDetail,
                'id_alat' => (int) $detail['id_alat'],
                'jumlah' => $sisa,
                'kondisi' => $kondisi,
                'catatan' => $catatan,
                'aturan_denda' => $aturanDenda,
                'jumlah_denda' => $jumlahDenda,
                'subtotal_denda' => $subtotalDenda
            ];
        }

        // --------------------------------------
        // HITUNG DENDA KETERLAMBATAN
        // --------------------------------------

        if ($hariTerlambat > 0 && $aturanTerlambat) {

            $nominalTerlambat = (float) $aturanTerlambat['nominal'];

            $dendaTerlambat = $nominalTerlambat * $hariTerlambat;

            $totalDenda += $dendaTerlambat;

        } else {
            $dendaTerlambat = 0;
        }

        // --------------------------------------
        // SIMPAN DATA PENGEMBALIAN
        // --------------------------------------

        $stmt = $conn->prepare("
            INSERT INTO pengembalian (
                id_peminjaman,
                id_petugas,
                tgl_kembali,
                kondisi_kembali,
                hari_terlambat,
                denda,
                catatan
            ) VALUES (?, ?, ?, ?, ?, ?, ?)
        ");

        $stmt->bind_param(
            "iissids",
            $idPeminjaman,
            $userId,
            $tanggalKembali,
            $kondisiUmum,
            $hariTerlambat,
            $totalDenda,
            $catatanUmum
        );

        $stmt->execute();

        $idPengembalian = $conn->insert_id;
        $stmt->close();

        // --------------------------------------
        // SIMPAN DETAIL PENGEMBALIAN
        // --------------------------------------

        $stmtDetail = $conn->prepare("
            INSERT INTO detail_pengembalian (
                id_pengembalian,
                id_detail,
                jumlah_kembali,
                kondisi,
                catatan
            ) VALUES (?, ?, ?, ?, ?)
        ");

        $stmtUpdateDetail = $conn->prepare("
            UPDATE detail_peminjaman
            SET jumlah_kembali = jumlah_kembali + ?
            WHERE id_detail = ?
        ");

        $stmtTambahStok = $conn->prepare("
            UPDATE alat
            SET stok = stok + ?
            WHERE id_alat = ?
        ");

        $stmtDenda = $conn->prepare("
            INSERT INTO denda (
                id_pengembalian,
                id_jenis_denda,
                jumlah,
                nominal_satuan,
                subtotal,
                keterangan
            ) VALUES (?, ?, ?, ?, ?, ?)
        ");

        foreach ($dataPengembalian as $item) {

            $idDetail = $item['id_detail'];
            $jumlah = $item['jumlah'];
            $kondisi = $item['kondisi'];
            $catatan = $item['catatan'];

            // Simpan detail pengembalian
            $stmtDetail->bind_param(
                "iiiss",
                $idPengembalian,
                $idDetail,
                $jumlah,
                $kondisi,
                $catatan
            );

            $stmtDetail->execute();

            // Perbarui jumlah yang sudah dikembalikan
            $stmtUpdateDetail->bind_param(
                "ii",
                $jumlah,
                $idDetail
            );

            $stmtUpdateDetail->execute();

            // Stok hanya kembali jika alat dalam kondisi baik.
            // Alat rusak dan hilang tidak ditambahkan ke stok tersedia.
            if ($kondisi === 'baik') {

                $idAlat = $item['id_alat'];

                $stmtTambahStok->bind_param(
                    "ii",
                    $jumlah,
                    $idAlat
                );

                $stmtTambahStok->execute();
            }

            // Simpan denda kerusakan atau kehilangan
            if ($item['aturan_denda']) {

                $aturan = $item['aturan_denda'];

                $idJenis = (int) $aturan['id_jenis_denda'];
                $jumlahDendaItem = (int) $item['jumlah_denda'];
                $nominalSatuan = (float) $aturan['nominal'];
                $subtotal = (float) $item['subtotal_denda'];

                $keterangan = "Denda " . $kondisi . " alat";

                $stmtDenda->bind_param(
                    "iiidds",
                    $idPengembalian,
                    $idJenis,
                    $jumlahDendaItem,
                    $nominalSatuan,
                    $subtotal,
                    $keterangan
                );

                $stmtDenda->execute();
            }
        }

        $stmtDetail->close();
        $stmtUpdateDetail->close();
        $stmtTambahStok->close();
        $stmtDenda->close();

        // --------------------------------------
        // SIMPAN DENDA KETERLAMBATAN
        // --------------------------------------

        if ($hariTerlambat > 0 && $aturanTerlambat && $dendaTerlambat > 0) {

            $idJenis = (int) $aturanTerlambat['id_jenis_denda'];
            $jumlahDenda = $hariTerlambat;
            $nominalSatuan = (float) $aturanTerlambat['nominal'];
            $subtotal = (float) $dendaTerlambat;

            $keterangan = "Denda keterlambatan pengembalian selama " .
                $hariTerlambat . " hari";

            $stmt = $conn->prepare("
                INSERT INTO denda (
                    id_pengembalian,
                    id_jenis_denda,
                    jumlah,
                    nominal_satuan,
                    subtotal,
                    keterangan
                ) VALUES (?, ?, ?, ?, ?, ?)
            ");

            $stmt->bind_param(
                "iiidds",
                $idPengembalian,
                $idJenis,
                $jumlahDenda,
                $nominalSatuan,
                $subtotal,
                $keterangan
            );

            $stmt->execute();
            $stmt->close();
        }

        // --------------------------------------
        // UPDATE STATUS PEMINJAMAN
        // --------------------------------------

        $stmt = $conn->prepare("
            UPDATE peminjaman
            SET status = 'dikembalikan'
            WHERE id_peminjaman = ?
        ");

        $stmt->bind_param("i", $idPeminjaman);
        $stmt->execute();
        $stmt->close();

        // --------------------------------------
        // SELESAI
        // --------------------------------------

        $conn->commit();

        $_SESSION['flash_pengembalian'] =
            "Pengembalian berhasil disimpan. Total denda: " . rupiah($totalDenda);

        redirectPengembalian();

    } catch (Throwable $e) {

        if ($conn->errno === 0) {
            // Tidak melakukan rollback jika transaksi sudah tidak aktif.
        }

        try {
            $conn->rollback();
        } catch (Throwable $rollbackError) {
            // Abaikan error rollback.
        }

        $_SESSION['flash_pengembalian'] = '';
        $error = $e->getMessage();
    }
}

// ==========================================
// AMBIL ATURAN DENDA AKTIF
// ==========================================

$jenisDenda = [];

$resultDenda = $conn->query("
    SELECT *
    FROM jenis_denda
    WHERE status = 'aktif'
      AND kategori IN ('kerusakan', 'kehilangan')
    ORDER BY kategori ASC, nama_denda ASC
");

while ($row = $resultDenda->fetch_assoc()) {
    $jenisDenda[] = $row;
}

// ==========================================
// PENCARIAN DAN PAGINATION
// ==========================================

$search = trim($_GET['q'] ?? '');
$searchLike = '%' . $search . '%';
$searchParam = urlencode($search);
$perPageTransaksi = 5;
$pageTransaksi = max(1, (int) ($_GET['pending_page'] ?? 1));

// ==========================================
// AMBIL TRANSAKSI YANG BELUM DIKEMBALIKAN
// ==========================================

$wherePending = "
    p.status = 'disetujui'
    AND NOT EXISTS (
        SELECT 1 FROM pengembalian pg
        WHERE pg.id_peminjaman = p.id_peminjaman
    )
    AND EXISTS (
        SELECT 1 FROM detail_peminjaman dp
        WHERE dp.id_peminjaman = p.id_peminjaman
          AND dp.jumlah > dp.jumlah_kembali
    )
    AND (u.nama_lengkap LIKE ? OR u.username LIKE ?)
";

$stmtTotalPending = $conn->prepare("
    SELECT COUNT(*) AS total
    FROM peminjaman p
    JOIN users u ON u.id_user = p.id_user
    WHERE $wherePending
");
$stmtTotalPending->bind_param("ss", $searchLike, $searchLike);
$stmtTotalPending->execute();
$totalPending = (int) ($stmtTotalPending->get_result()->fetch_assoc()['total'] ?? 0);
$stmtTotalPending->close();

$totalPagesPending = max(1, (int) ceil($totalPending / $perPageTransaksi));
$pageTransaksi = min($pageTransaksi, $totalPagesPending);
$offsetPending = ($pageTransaksi - 1) * $perPageTransaksi;

$transaksiList = [];

$stmtTransaksi = $conn->prepare("
    SELECT
        p.id_peminjaman,
        p.tgl_pinjam,
        p.tgl_kembali_rencana,
        p.tgl_pengajuan,
        p.status,
        u.nama_lengkap,
        u.username,
        (
            SELECT COUNT(*)
            FROM detail_peminjaman dp
            WHERE dp.id_peminjaman = p.id_peminjaman
              AND dp.jumlah > dp.jumlah_kembali
        ) AS total_jenis_alat,
        (
            SELECT SUM(dp.jumlah - dp.jumlah_kembali)
            FROM detail_peminjaman dp
            WHERE dp.id_peminjaman = p.id_peminjaman
        ) AS total_alat
    FROM peminjaman p
    JOIN users u ON u.id_user = p.id_user
    WHERE $wherePending
    ORDER BY p.tgl_kembali_rencana ASC, p.id_peminjaman DESC
    LIMIT ? OFFSET ?
");
$stmtTransaksi->bind_param("ssii", $searchLike, $searchLike, $perPageTransaksi, $offsetPending);
$stmtTransaksi->execute();
$resultTransaksi = $stmtTransaksi->get_result();

while ($row = $resultTransaksi->fetch_assoc()) {
    $idPeminjaman = (int) $row['id_peminjaman'];

    $stmt = $conn->prepare("
        SELECT
            dp.id_detail,
            dp.id_alat,
            dp.jumlah,
            dp.jumlah_kembali,
            (dp.jumlah - dp.jumlah_kembali) AS sisa,
            a.kode_alat,
            a.nama_alat,
            a.kondisi
        FROM detail_peminjaman dp
        JOIN alat a ON a.id_alat = dp.id_alat
        WHERE dp.id_peminjaman = ?
          AND dp.jumlah > dp.jumlah_kembali
        ORDER BY a.nama_alat ASC
    ");

    $stmt->bind_param("i", $idPeminjaman);
    $stmt->execute();
    $row['detail_alat'] = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $transaksiList[] = $row;
}
$stmtTransaksi->close();

// ==========================================
// RIWAYAT PENGEMBALIAN + PAGINATION
// ==========================================

$perPage = 8;
$page = max(1, (int) ($_GET['page'] ?? 1));

// Hitung riwayat sesuai kata pencarian nama peminjam.
$stmtTotalRiwayat = $conn->prepare("
    SELECT COUNT(*) AS total
    FROM pengembalian pg
    JOIN peminjaman p ON p.id_peminjaman = pg.id_peminjaman
    JOIN users u ON u.id_user = p.id_user
    WHERE u.nama_lengkap LIKE ? OR u.username LIKE ?
");
$stmtTotalRiwayat->bind_param("ss", $searchLike, $searchLike);
$stmtTotalRiwayat->execute();
$totalRiwayat = (int) ($stmtTotalRiwayat->get_result()->fetch_assoc()['total'] ?? 0);
$stmtTotalRiwayat->close();

$totalPages = max(1, (int) ceil($totalRiwayat / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$nomorMulai = $totalRiwayat > 0 ? $offset + 1 : 0;
$nomorSelesai = min($offset + $perPage, $totalRiwayat);

$stmtRiwayat = $conn->prepare("
    SELECT
        pg.id_pengembalian,
        pg.id_peminjaman,
        pg.tgl_kembali,
        pg.kondisi_kembali,
        pg.hari_terlambat,
        pg.denda,
        pg.catatan,
        u.nama_lengkap,
        p.tgl_pinjam,
        p.tgl_kembali_rencana,
        (
            SELECT COUNT(*)
            FROM detail_pengembalian dpg
            WHERE dpg.id_pengembalian = pg.id_pengembalian
        ) AS total_jenis_alat
    FROM pengembalian pg
    JOIN peminjaman p ON p.id_peminjaman = pg.id_peminjaman
    JOIN users u ON u.id_user = p.id_user
    WHERE u.nama_lengkap LIKE ? OR u.username LIKE ?
    ORDER BY pg.id_pengembalian DESC
    LIMIT ? OFFSET ?
");
$stmtRiwayat->bind_param("ssii", $searchLike, $searchLike, $perPage, $offset);
$stmtRiwayat->execute();
$riwayat = $stmtRiwayat->get_result();
$stmtRiwayat->close();

?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pengembalian Alat | Laboratory Equipment</title>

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
            font-family: 'DM Sans', sans-serif;
            background: #f5f1eb;
            color: #382920;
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
            margin-bottom: 28px;
            gap: 20px;
        }

        .page-header h1 {
            font-family: 'Playfair Display', serif;
            font-size: 30px;
            color: #35251e;
            margin-bottom: 7px;
        }

        .page-header p {
            color: #8c7c70;
            font-size: 13px;
        }

        .header-label {
            background: #e9dfd2;
            color: #6e4c38;
            padding: 10px 16px;
            border-radius: 10px;
            font-size: 12px;
            font-weight: 700;
        }

        .alert {
            padding: 15px 18px;
            border-radius: 12px;
            margin-bottom: 22px;
            font-size: 13px;
            line-height: 1.6;
        }

        .alert-success {
            background: #e7f3e9;
            color: #28663c;
            border: 1px solid #c7e5ce;
        }

        .alert-error {
            background: #fae9e6;
            color: #a33e32;
            border: 1px solid #edc9c2;
        }

        .section-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 17px;
        }

        .section-heading h2 {
            font-family: 'Playfair Display', serif;
            font-size: 21px;
            color: #382920;
        }

        .section-heading span {
            color: #968477;
            font-size: 12px;
        }

        .transaction-card {
            background: #fffdf9;
            border: 1px solid #e8dfd4;
            border-radius: 17px;
            padding: 23px;
            margin-bottom: 22px;
            box-shadow: 0 4px 15px rgba(64, 43, 30, .035);
        }

        .transaction-top {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 15px;
            padding-bottom: 18px;
            border-bottom: 1px solid #eee6dc;
            margin-bottom: 18px;
        }

        .transaction-code {
            font-size: 11px;
            font-weight: 800;
            color: #a17b5e;
            letter-spacing: 1px;
            margin-bottom: 7px;
        }

        .transaction-top h3 {
            font-size: 17px;
            color: #392a21;
            margin-bottom: 5px;
        }

        .transaction-top p {
            font-size: 12px;
            color: #928174;
        }

        .status {
            display: inline-block;
            padding: 7px 11px;
            background: #e9f2e8;
            color: #477449;
            font-size: 11px;
            font-weight: 700;
            border-radius: 20px;
            white-space: nowrap;
        }

        .transaction-info {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 12px;
            margin-bottom: 20px;
        }

        .info-box {
            background: #f8f4ee;
            padding: 13px 15px;
            border-radius: 10px;
        }

        .info-box small {
            display: block;
            color: #9b897a;
            font-size: 10px;
            margin-bottom: 6px;
        }

        .info-box strong {
            font-size: 13px;
            color: #4b372a;
        }

        .table-wrap {
            width: 100%;
            overflow-x: auto;
            margin-bottom: 20px;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 650px;
        }

        th {
            text-align: left;
            background: #f5efe7;
            padding: 13px 12px;
            color: #816b5a;
            font-size: 10px;
            text-transform: uppercase;
            letter-spacing: .6px;
        }

        td {
            padding: 14px 12px;
            border-bottom: 1px solid #f0e9e0;
            font-size: 12px;
            color: #57483c;
            vertical-align: middle;
        }

        td strong {
            color: #3e2e24;
        }

        .quantity {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 32px;
            height: 30px;
            padding: 0 9px;
            border-radius: 8px;
            background: #eee4d8;
            color: #75543b;
            font-weight: 800;
        }

        .form-section {
            background: #faf7f2;
            border: 1px solid #eee5d9;
            border-radius: 12px;
            padding: 18px;
        }

        .form-section h4 {
            font-size: 13px;
            color: #49362a;
            margin-bottom: 15px;
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 15px;
        }

        .form-group {
            margin-bottom: 14px;
        }

        .form-group label {
            display: block;
            font-size: 11px;
            font-weight: 700;
            color: #705b4b;
            margin-bottom: 7px;
        }

        .form-group input,
        .form-group select,
        .form-group textarea {
            width: 100%;
            border: 1px solid #e4d9cb;
            background: #fff;
            border-radius: 9px;
            padding: 11px 12px;
            font-family: inherit;
            font-size: 12px;
            color: #49362a;
            outline: none;
            transition: .2s;
        }

        .form-group input:focus,
        .form-group select:focus,
        .form-group textarea:focus {
            border-color: #9b7353;
            box-shadow: 0 0 0 3px rgba(155, 115, 83, .1);
        }

        .form-group textarea {
            resize: vertical;
            min-height: 75px;
        }

        .fine-select {
            margin-top: 9px;
        }

        .fine-select small {
            display: block;
            color: #a18d7c;
            font-size: 10px;
            margin-bottom: 5px;
        }

        .fine-select select:disabled {
            background: #f1eee9;
            color: #a79b8f;
        }

        .condition-note {
            font-size: 10px;
            color: #9b897a;
            margin-top: 6px;
            line-height: 1.5;
        }

        .form-footer {
            display: flex;
            justify-content: flex-end;
            align-items: center;
            gap: 12px;
            margin-top: 18px;
            flex-wrap: wrap;
        }

        .btn-submit {
            border: none;
            background: #493328;
            color: white;
            padding: 13px 22px;
            border-radius: 9px;
            font-family: inherit;
            font-size: 12px;
            font-weight: 700;
            cursor: pointer;
            transition: .2s;
        }

        .btn-submit:hover {
            background: #684a37;
            transform: translateY(-1px);
        }

        .btn-submit:disabled {
            opacity: .6;
            cursor: not-allowed;
        }

        /* POPUP FORM PENGEMBALIAN */
        .return-modal {
            position: fixed;
            inset: 0;
            z-index: 9999;
            display: none;
            align-items: center;
            justify-content: center;
            padding: 22px;
            background: rgba(35, 25, 19, .58);
            backdrop-filter: blur(4px);
        }

        .return-modal.is-open { display: flex; }

        .return-modal-dialog {
            width: min(920px, 100%);
            max-height: 90vh;
            overflow-y: auto;
            background: #fffdf9;
            border: 1px solid #e8dfd4;
            border-radius: 17px;
            box-shadow: 0 24px 70px rgba(0,0,0,.25);
            padding: 22px;
        }

        .return-modal-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 15px;
            padding-bottom: 15px;
            margin-bottom: 17px;
            border-bottom: 1px solid #eee6dc;
        }

        .return-modal-header h3 { color: #392a21; font-size: 17px; }
        .return-modal-header p { color: #928174; font-size: 11px; margin-top: 4px; }

        .modal-close {
            width: 35px;
            height: 35px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            border: 1px solid #e8dfd4;
            border-radius: 9px;
            background: #fff;
            color: #604b3c;
            cursor: pointer;
            flex: 0 0 auto;
        }

        .btn-open-return {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 7px;
            padding: 9px 12px;
            border: 0;
            border-radius: 8px;
            background: #493328;
            color: #fff;
            font-family: inherit;
            font-size: 11px;
            font-weight: 700;
            cursor: pointer;
            white-space: nowrap;
        }
        .btn-open-return:hover { background: #684a37; }
        body.modal-open { overflow: hidden; }

        @media (max-width: 640px) {
            .return-modal { padding: 10px; }
            .return-modal-dialog { padding: 15px; max-height: 94vh; }
        }

        .empty-state {
            background: #fffdf9;
            border: 1px dashed #d9cbbb;
            border-radius: 15px;
            text-align: center;
            padding: 45px 20px;
            margin-bottom: 35px;
        }

        .empty-icon {
            width: 55px;
            height: 55px;
            margin: 0 auto 15px;
            border-radius: 50%;
            background: #f0e8dd;
            color: #98765a;
            display: flex;
            justify-content: center;
            align-items: center;
        }

        .empty-state h3 {
            font-size: 15px;
            margin-bottom: 7px;
        }

        .empty-state p {
            font-size: 12px;
            color: #998879;
        }

        .history-section {
            margin-top: 40px;
        }

        .history-card {
            background: #fffdf9;
            border: 1px solid #e8dfd4;
            border-radius: 15px;
            padding: 20px;
        }

        .badge-good {
            color: #3c784d;
            background: #e5f2e7;
        }

        .badge-warning {
            color: #9a6a28;
            background: #f8edda;
        }

        .badge-danger {
            color: #a04439;
            background: #f8e5e1;
        }

        .condition-badge {
            display: inline-block;
            padding: 6px 9px;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 700;
            white-space: nowrap;
        }

        .fine-value {
            font-weight: 800;
            color: #8b5939;
        }

        .note-box {
            padding: 13px 15px;
            border-radius: 10px;
            background: #f5eee4;
            color: #80694f;
            font-size: 11px;
            line-height: 1.7;
            margin-top: 14px;
        }

        .pagination-info {
            color: #968477;
            font-size: 11px;
            margin-top: 16px;
        }

        .pagination {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
            margin-top: 18px;
            padding-top: 16px;
            border-top: 1px solid #eee6dc;
        }

        .pagination-controls {
            display: flex;
            align-items: center;
            gap: 6px;
            flex-wrap: wrap;
        }

        .pagination a,
        .pagination span.page-current,
        .pagination span.page-disabled {
            min-width: 34px;
            height: 34px;
            padding: 0 10px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            border: 1px solid #e5d9cb;
            border-radius: 8px;
            color: #735640;
            background: #fffdf9;
            text-decoration: none;
            font-size: 11px;
            font-weight: 700;
        }

        .pagination a:hover {
            background: #f1e8dc;
            border-color: #cdb9a4;
        }

        .pagination span.page-current {
            color: #fff;
            background: #493328;
            border-color: #493328;
        }

        .pagination span.page-disabled {
            color: #c0b4a8;
            background: #f7f3ee;
            cursor: not-allowed;
        }

        .pagination a i,
        .pagination span i {
            width: 14px;
            height: 14px;
        }

        .search-panel {
            display: flex;
            align-items: center;
            gap: 10px;
            background: #fffdf9;
            border: 1px solid #e8dfd4;
            border-radius: 13px;
            padding: 13px;
            margin: 0 0 22px;
        }

        .search-input-wrap {
            display: flex;
            align-items: center;
            gap: 9px;
            flex: 1;
            min-width: 180px;
            padding: 0 12px;
            border: 1px solid #e4d9cb;
            border-radius: 9px;
            background: #fff;
            color: #9b897a;
        }

        .search-input-wrap input {
            width: 100%;
            border: 0;
            outline: 0;
            padding: 11px 0;
            font: inherit;
            font-size: 12px;
            color: #49362a;
            background: transparent;
        }

        .search-button, .reset-search {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 7px;
            min-height: 39px;
            padding: 0 14px;
            border-radius: 9px;
            font: inherit;
            font-size: 11px;
            font-weight: 700;
            text-decoration: none;
            cursor: pointer;
        }

        .search-button {
            border: 0;
            color: #fff;
            background: #493328;
        }

        .reset-search {
            border: 1px solid #e5d9cb;
            color: #735640;
            background: #fff;
        }

        .pagination a {
            cursor: pointer;
        }

        @media (max-width: 600px) {
            .search-panel { flex-wrap: wrap; }
            .search-input-wrap { flex-basis: 100%; }
            .search-button, .reset-search { flex: 1; }
        }

        @media (max-width: 1000px) {
            .main-content {
                margin-left: 0;
                padding: 25px 18px;
            }
        }

        @media (max-width: 650px) {
            .page-header {
                align-items: flex-start;
                flex-direction: column;
            }

            .transaction-info,
            .form-grid {
                grid-template-columns: 1fr;
            }

            .transaction-card {
                padding: 16px;
            }

            .transaction-top {
                flex-direction: column;
            }

            .form-footer {
                justify-content: stretch;
            }

            .btn-submit {
                width: 100%;
            }
        }
    </style>
</head>

<body>

<?php include __DIR__ . '/sidebar.php'; ?>

<main class="main-content">

    <div class="page-header">
        <div>
            <h1>Pengembalian Alat</h1>
            <p>Kelola pengembalian alat laboratorium dan perhitungan denda.</p>
        </div>

        <div class="header-label">
            <i data-lucide="clipboard-check" style="width:14px;height:14px;vertical-align:middle;"></i>
            MANAJEMEN PENGEMBALIAN
        </div>
    </div>

    <?php if ($pesan): ?>
        <div class="alert alert-success">
            <i data-lucide="check-circle" style="width:15px;height:15px;vertical-align:middle;"></i>
            <?= e($pesan) ?>
        </div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="alert alert-error">
            <i data-lucide="alert-circle" style="width:15px;height:15px;vertical-align:middle;"></i>
            <?= e($error) ?>
        </div>
    <?php endif; ?>

    <!-- ================================== -->
    <!-- DAFTAR TRANSAKSI MENUNGGU KEMBALI -->
    <!-- ================================== -->

    <form method="GET" class="search-panel">
        <div class="search-input-wrap">
            <i data-lucide="search" style="width:17px;height:17px;"></i>
            <input
                type="search"
                name="q"
                value="<?= e($search) ?>"
                placeholder="Cari nama peminjam atau username..."
                aria-label="Cari nama peminjam"
            >
        </div>
        <button type="submit" class="search-button">
            <i data-lucide="search" style="width:14px;height:14px;"></i>
            Cari
        </button>
        <?php if ($search !== ''): ?>
            <a href="pengembalian.php" class="reset-search">
                <i data-lucide="x" style="width:14px;height:14px;"></i>
                Reset
            </a>
        <?php endif; ?>
    </form>

    <div class="section-heading">
        <h2>Daftar Pengembalian</h2>
        <span><?= number_format($totalPending, 0, ',', '.') ?> transaksi perlu diproses</span>
    </div>

    <?php if (empty($transaksiList)): ?>

        <div class="empty-state">
            <div class="empty-icon">
                <i data-lucide="package-check" style="width:25px;height:25px;"></i>
            </div>
            <h3>Tidak Ada Pengembalian</h3>
            <p><?= $search !== '' ? 'Tidak ditemukan peminjam dengan nama atau username tersebut.' : 'Belum ada transaksi yang perlu diproses pengembaliannya.' ?></p>
        </div>

    <?php else: ?>

        <?php foreach ($transaksiList as $transaksi): ?>

            <?php
                $idPeminjaman = (int) $transaksi['id_peminjaman'];

                $terlambat = hitungHariTerlambat(
                    $transaksi['tgl_kembali_rencana'],
                    date('Y-m-d')
                );
            ?>

            <div class="transaction-card">

                <div class="transaction-top">
                    <div>
                        <div class="transaction-code">
                            TRANSAKSI #<?= str_pad($idPeminjaman, 5, '0', STR_PAD_LEFT) ?>
                        </div>

                        <h3><?= e($transaksi['nama_lengkap']) ?></h3>

                        <p>
                            @<?= e($transaksi['username']) ?>
                            &nbsp; • &nbsp;
                            <?= count($transaksi['detail_alat']) ?> jenis alat
                        </p>
                    </div>

                    <span class="status">Sudah Disetujui</span>
                </div>

                <div class="transaction-info">

                    <div class="info-box">
                        <small>TANGGAL PINJAM</small>
                        <strong><?= date('d/m/Y', strtotime($transaksi['tgl_pinjam'])) ?></strong>
                    </div>

                    <div class="info-box">
                        <small>RENCANA KEMBALI</small>
                        <strong><?= date('d/m/Y', strtotime($transaksi['tgl_kembali_rencana'])) ?></strong>
                    </div>

                    <div class="info-box">
                        <small>STATUS WAKTU</small>

                        <?php if ($terlambat > 0): ?>
                            <strong style="color:#b34b3e;">
                                Terlambat <?= $terlambat ?> hari
                            </strong>
                        <?php else: ?>
                            <strong style="color:#477449;">Belum terlambat</strong>
                        <?php endif; ?>
                    </div>

                </div>

                <!-- DAFTAR ALAT -->

                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>No.</th>
                                <th>Kode Alat</th>
                                <th>Nama Alat</th>
                                <th>Jumlah Dipinjam</th>
                                <th>Belum Kembali</th>
                                <th>Aksi</th>
                            </tr>
                        </thead>

                        <tbody>
                            <?php foreach ($transaksi['detail_alat'] as $index => $alat): ?>
                                <tr>
                                    <td><?= $index + 1 ?></td>

                                    <td>
                                        <strong><?= e($alat['kode_alat']) ?></strong>
                                    </td>

                                    <td><?= e($alat['nama_alat']) ?></td>

                                    <td>
                                        <span class="quantity">
                                            <?= (int) $alat['jumlah'] ?>
                                        </span>
                                    </td>

                                    <td>
                                        <span class="quantity">
                                            <?= (int) $alat['sisa'] ?>
                                        </span>
                                    </td>

                                    <?php if ($index === 0): ?>
                                        <td rowspan="<?= count($transaksi['detail_alat']) ?>" style="vertical-align:middle;">
                                            <button type="button" class="btn-open-return" data-modal-target="return-modal-<?= $idPeminjaman ?>">
                                                <i data-lucide="clipboard-check" style="width:14px;height:14px;"></i>
                                                Proses
                                            </button>
                                        </td>
                                    <?php endif; ?>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <!-- POPUP FORM PENGEMBALIAN -->
                <div class="return-modal" id="return-modal-<?= $idPeminjaman ?>" aria-hidden="true">
                    <div class="return-modal-dialog" role="dialog" aria-modal="true" aria-labelledby="return-modal-title-<?= $idPeminjaman ?>">
                        <div class="return-modal-header">
                            <div>
                                <h3 id="return-modal-title-<?= $idPeminjaman ?>">Pemeriksaan Pengembalian</h3>
                                <p>Transaksi #<?= str_pad($idPeminjaman, 5, '0', STR_PAD_LEFT) ?> · <?= e($transaksi['nama_lengkap']) ?></p>
                            </div>
                            <button type="button" class="modal-close" data-modal-close aria-label="Tutup pop-up">
                                <i data-lucide="x" style="width:17px;height:17px;"></i>
                            </button>
                        </div>

                <form method="POST" class="return-form">

                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">

                    <input
                        type="hidden"
                        name="id_peminjaman"
                        value="<?= $idPeminjaman ?>"
                    >

                    <div class="form-section">

                        <h4>
                            <i data-lucide="clipboard-list" style="width:15px;height:15px;vertical-align:middle;"></i>
                            Pemeriksaan Kondisi Alat
                        </h4>

                        <?php foreach ($transaksi['detail_alat'] as $index => $alat): ?>

                            <div style="padding:15px;background:#fff;border:1px solid #eee5d9;border-radius:10px;margin-bottom:13px;">

                                <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:13px;">

                                    <div>
                                        <strong style="font-size:13px;">
                                            <?= e($alat['nama_alat']) ?>
                                        </strong>

                                        <div style="font-size:10px;color:#a18d7c;margin-top:4px;">
                                            <?= e($alat['kode_alat']) ?>
                                            &nbsp; • &nbsp;
                                            <?= (int) $alat['sisa'] ?> unit akan diproses
                                        </div>
                                    </div>

                                    <span class="quantity">
                                        <?= (int) $alat['sisa'] ?> unit
                                    </span>

                                </div>

                                <div class="form-grid">

                                    <div class="form-group">
                                        <label>Kondisi Alat</label>

                                        <select
                                            name="items[<?= (int) $alat['id_detail'] ?>][kondisi]"
                                            class="condition-input"
                                            required
                                        >
                                            <option value="baik">Baik</option>
                                            <option value="rusak ringan">Rusak Ringan</option>
                                            <option value="rusak berat">Rusak Berat</option>
                                            <option value="hilang">Hilang</option>
                                        </select>

                                        <div class="condition-note">
                                            Kondisi menentukan apakah alat dapat ditambahkan kembali ke stok tersedia.
                                        </div>
                                    </div>

                                    <div class="form-group fine-select">
                                        <label>Aturan Denda</label>

                                        <select
                                            name="items[<?= (int) $alat['id_detail'] ?>][id_jenis_denda]"
                                            class="fine-input"
                                            disabled
                                        >
                                            <option value="">Tidak ada denda</option>

                                            <?php foreach ($jenisDenda as $jenis): ?>
                                                <option
                                                    value="<?= (int) $jenis['id_jenis_denda'] ?>"
                                                    data-kategori="<?= e($jenis['kategori']) ?>"
                                                >
                                                    <?= e($jenis['nama_denda']) ?>
                                                    — <?= rupiah($jenis['nominal']) ?>
                                                    /
                                                    <?= e($jenis['satuan']) ?>
                                                </option>
                                            <?php endforeach; ?>

                                        </select>

                                        <div class="condition-note">
                                            Pilih aturan denda sesuai kondisi alat jika rusak atau hilang.
                                        </div>
                                    </div>

                                </div>

                                <div class="form-group" style="margin-bottom:0;">
                                    <label>Catatan Kondisi Alat</label>

                                    <input
                                        type="text"
                                        name="items[<?= (int) $alat['id_detail'] ?>][catatan]"
                                        placeholder="Contoh: Terdapat goresan pada bagian luar..."
                                        maxlength="255"
                                    >
                                </div>

                            </div>

                        <?php endforeach; ?>

                        <div class="form-grid">

                            <div class="form-group">
                                <label>Tanggal Pengembalian</label>

                                <input
                                    type="date"
                                    name="tgl_kembali"
                                    value="<?= date('Y-m-d') ?>"
                                    min="<?= e($transaksi['tgl_pinjam']) ?>"
                                    required
                                >
                            </div>

                            <div class="form-group">
                                <label>Petugas Penerima</label>

                                <input
                                    type="text"
                                    value="<?= e($_SESSION['nama_lengkap'] ?? 'Administrator') ?>"
                                    readonly
                                    style="background:#f1eee9;"
                                >
                            </div>

                        </div>

                        <div class="form-group">
                            <label>Catatan Pengembalian</label>

                            <textarea
                                name="catatan_umum"
                                placeholder="Catatan tambahan mengenai proses pengembalian..."
                                maxlength="255"
                            ></textarea>
                        </div>

                        <div class="note-box">
                            <strong>Informasi perhitungan:</strong><br>
                            • Denda keterlambatan dihitung otomatis berdasarkan aturan denda aktif dengan satuan per hari.<br>
                            • Denda kerusakan dan kehilangan mengikuti aturan yang dipilih untuk setiap alat.<br>
                            • Alat berkondisi baik akan ditambahkan kembali ke stok. Alat rusak atau hilang tidak ditambahkan ke stok tersedia.
                        </div>

                        <div class="form-footer">
                            <button type="submit" class="btn-submit">
                                <i data-lucide="check-circle" style="width:15px;height:15px;vertical-align:middle;"></i>
                                Simpan Pengembalian
                            </button>
                        </div>

                    </div>

                </form>
                    </div>
                </div>

            </div>

        <?php endforeach; ?>

    <?php endif; ?>

    <?php if ($totalPagesPending > 1): ?>
        <nav class="pagination" aria-label="Navigasi daftar pengembalian">
            <div class="pagination-info" style="margin-top:0;">
                Halaman <?= $pageTransaksi ?> dari <?= $totalPagesPending ?>
                · <?= number_format($totalPending, 0, ',', '.') ?> transaksi
            </div>
            <div class="pagination-controls">
                <?php if ($pageTransaksi > 1): ?>
                    <a href="?q=<?= $searchParam ?>&pending_page=<?= $pageTransaksi - 1 ?>&page=<?= $page ?>" aria-label="Sebelumnya">
                        <i data-lucide="chevron-left"></i>
                    </a>
                <?php else: ?>
                    <span class="page-disabled"><i data-lucide="chevron-left"></i></span>
                <?php endif; ?>

                <?php for ($i = 1; $i <= $totalPagesPending; $i++): ?>
                    <?php if ($i === $pageTransaksi): ?>
                        <span class="page-current" aria-current="page"><?= $i ?></span>
                    <?php else: ?>
                        <a href="?q=<?= $searchParam ?>&pending_page=<?= $i ?>&page=<?= $page ?>"><?= $i ?></a>
                    <?php endif; ?>
                <?php endfor; ?>

                <?php if ($pageTransaksi < $totalPagesPending): ?>
                    <a href="?q=<?= $searchParam ?>&pending_page=<?= $pageTransaksi + 1 ?>&page=<?= $page ?>" aria-label="Berikutnya">
                        <i data-lucide="chevron-right"></i>
                    </a>
                <?php else: ?>
                    <span class="page-disabled"><i data-lucide="chevron-right"></i></span>
                <?php endif; ?>
            </div>
        </nav>
    <?php endif; ?>


    <!-- ================================== -->
    <!-- RIWAYAT PENGEMBALIAN -->
    <!-- ================================== -->

    <div class="history-section">

        <div class="section-heading">
            <h2>Riwayat Pengembalian</h2>
            <span><?= number_format($totalRiwayat, 0, ',', '.') ?> total transaksi</span>
        </div>

        <div class="history-card">

            <div class="table-wrap">

                <table>
                    <thead>
                        <tr>
                            <th>ID Pengembalian</th>
                            <th>Peminjam</th>
                            <th>Tanggal Kembali</th>
                            <th>Kondisi</th>
                            <th>Keterlambatan</th>
                            <th>Total Denda</th>
                        </tr>
                    </thead>

                    <tbody>

                        <?php if ($riwayat->num_rows > 0): ?>

                            <?php while ($row = $riwayat->fetch_assoc()): ?>

                                <?php
                                    $badgeClass = 'badge-good';

                                    if ($row['kondisi_kembali'] === 'rusak ringan') {
                                        $badgeClass = 'badge-warning';
                                    } elseif ($row['kondisi_kembali'] === 'rusak berat') {
                                        $badgeClass = 'badge-danger';
                                    }
                                ?>

                                <tr>

                                    <td>
                                        <strong>
                                            #<?= str_pad($row['id_pengembalian'], 5, '0', STR_PAD_LEFT) ?>
                                        </strong>
                                    </td>

                                    <td>
                                        <strong><?= e($row['nama_lengkap']) ?></strong>
                                    </td>

                                    <td>
                                        <?= date('d/m/Y', strtotime($row['tgl_kembali'])) ?>
                                    </td>

                                    <td>
                                        <span class="condition-badge <?= $badgeClass ?>">
                                            <?= e(ucwords($row['kondisi_kembali'])) ?>
                                        </span>
                                    </td>

                                    <td>
                                        <?php if ((int) $row['hari_terlambat'] > 0): ?>
                                            <span style="color:#b34b3e;font-weight:700;">
                                                <?= (int) $row['hari_terlambat'] ?> hari
                                            </span>
                                        <?php else: ?>
                                            <span style="color:#477449;">Tepat waktu</span>
                                        <?php endif; ?>
                                    </td>

                                    <td>
                                        <span class="fine-value">
                                            <?= rupiah($row['denda']) ?>
                                        </span>
                                    </td>

                                </tr>

                            <?php endwhile; ?>

                        <?php else: ?>

                            <tr>
                                <td colspan="6" style="text-align:center;padding:30px;color:#a18d7c;">
                                    Belum ada riwayat pengembalian.
                                </td>
                            </tr>

                        <?php endif; ?>

                    </tbody>
                </table>

            </div>

            <?php if ($totalRiwayat > 0): ?>
                <div class="pagination-info">
                    Menampilkan <?= number_format($nomorMulai, 0, ',', '.') ?>
                   –<?= number_format($nomorSelesai, 0, ',', '.') ?>
                    dari <?= number_format($totalRiwayat, 0, ',', '.') ?> riwayat pengembalian
                </div>
            <?php endif; ?>

            <?php if ($totalPages > 1): ?>
                <nav class="pagination" aria-label="Navigasi halaman riwayat pengembalian">
                    <div class="pagination-info" style="margin-top:0;">
                        Halaman <?= $page ?> dari <?= $totalPages ?>
                    </div>

                    <div class="pagination-controls">
                        <?php if ($page > 1): ?>
                            <a href="?q=<?= $searchParam ?>&page=<?= $page - 1 ?>&pending_page=<?= $pageTransaksi ?>" aria-label="Halaman sebelumnya">
                                <i data-lucide="chevron-left"></i>
                            </a>
                        <?php else: ?>
                            <span class="page-disabled" aria-disabled="true">
                                <i data-lucide="chevron-left"></i>
                            </span>
                        <?php endif; ?>

                        <?php
                            $startPage = max(1, $page - 2);
                            $endPage = min($totalPages, $page + 2);

                            if ($startPage > 1) {
                                echo '<a href="?q=' . $searchParam . '&page=1&pending_page=' . $pageTransaksi . '">1</a>';
                                if ($startPage > 2) {
                                    echo '<span class="page-disabled">…</span>';
                                }
                            }

                            for ($i = $startPage; $i <= $endPage; $i++):
                        ?>
                            <?php if ($i === $page): ?>
                                <span class="page-current" aria-current="page"><?= $i ?></span>
                            <?php else: ?>
                                <a href="?q=<?= $searchParam ?>&page=<?= $i ?>&pending_page=<?= $pageTransaksi ?>"><?= $i ?></a>
                            <?php endif; ?>
                        <?php endfor; ?>

                        <?php
                            if ($endPage < $totalPages) {
                                if ($endPage < $totalPages - 1) {
                                    echo '<span class="page-disabled">…</span>';
                                }
                                echo '<a href="?q=' . $searchParam . '&page=' . $totalPages . '&pending_page=' . $pageTransaksi . '">' . $totalPages . '</a>';
                            }
                        ?>

                        <?php if ($page < $totalPages): ?>
                            <a href="?q=<?= $searchParam ?>&page=<?= $page + 1 ?>&pending_page=<?= $pageTransaksi ?>" aria-label="Halaman berikutnya">
                                <i data-lucide="chevron-right"></i>
                            </a>
                        <?php else: ?>
                            <span class="page-disabled" aria-disabled="true">
                                <i data-lucide="chevron-right"></i>
                            </span>
                        <?php endif; ?>
                    </div>
                </nav>
            <?php endif; ?>

        </div>

    </div>

</main>

<script>
    // Buka dan tutup popup pemeriksaan pengembalian
    document.querySelectorAll('[data-modal-target]').forEach(button => {
        button.addEventListener('click', () => {
            const modal = document.getElementById(button.dataset.modalTarget);
            if (!modal) return;
            modal.classList.add('is-open');
            modal.setAttribute('aria-hidden', 'false');
            document.body.classList.add('modal-open');
            lucide.createIcons();
        });
    });

    function closeReturnModal(modal) {
        if (!modal) return;
        modal.classList.remove('is-open');
        modal.setAttribute('aria-hidden', 'true');
        if (!document.querySelector('.return-modal.is-open')) {
            document.body.classList.remove('modal-open');
        }
    }

    document.querySelectorAll('.return-modal').forEach(modal => {
        modal.querySelectorAll('[data-modal-close]').forEach(button => {
            button.addEventListener('click', () => closeReturnModal(modal));
        });
        modal.addEventListener('click', event => {
            if (event.target === modal) closeReturnModal(modal);
        });
    });

    document.addEventListener('keydown', event => {
        if (event.key === 'Escape') {
            document.querySelectorAll('.return-modal.is-open').forEach(closeReturnModal);
        }
    });

    lucide.createIcons();

    // ======================================
    // PILIH ATURAN DENDA BERDASARKAN KONDISI
    // ======================================

    document.querySelectorAll('.return-form').forEach(form => {

        form.querySelectorAll('.condition-input').forEach(conditionSelect => {

            const card = conditionSelect.closest('div[style*="background:#fff"]');
            const fineSelect = card.querySelector('.fine-input');

            function updateFineOptions() {

                const kondisi = conditionSelect.value;

                let kategori = '';

                if (kondisi === 'rusak ringan' || kondisi === 'rusak berat') {
                    kategori = 'kerusakan';
                } else if (kondisi === 'hilang') {
                    kategori = 'kehilangan';
                }

                fineSelect.value = '';

                if (kategori === '') {
                    fineSelect.disabled = true;
                    fineSelect.options[0].text = 'Tidak ada denda';
                    return;
                }

                fineSelect.disabled = false;
                fineSelect.options[0].text = 'Pilih aturan denda';

                let tersedia = false;

                Array.from(fineSelect.options).forEach((option, index) => {

                    if (index === 0) {
                        option.hidden = false;
                        return;
                    }

                    const cocok = option.dataset.kategori === kategori;

                    option.hidden = !cocok;

                    if (cocok) {
                        tersedia = true;
                    }
                });

                if (!tersedia) {
                    fineSelect.value = '';
                }
            }

            conditionSelect.addEventListener('change', updateFineOptions);

            updateFineOptions();
        });

        // Konfirmasi sebelum menyimpan
        form.addEventListener('submit', function(event) {

            const konfirmasi = confirm(
                'Apakah kamu yakin ingin menyimpan pengembalian ini?\n\n' +
                'Pastikan kondisi seluruh alat sudah diperiksa dengan benar.'
            );

            if (!konfirmasi) {
                event.preventDefault();
            }
        });
    });
</script>

</body>
</html>
