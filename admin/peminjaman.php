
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

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

function e($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

if (empty($_SESSION['csrf_peminjaman'])) {
    $_SESSION['csrf_peminjaman'] = bin2hex(random_bytes(32));
}

$pesan = '';
$error = '';

// ==========================================
// FLASH MESSAGE
// ==========================================

if (isset($_SESSION['flash_peminjaman'])) {
    $pesan = $_SESSION['flash_peminjaman'];
    unset($_SESSION['flash_peminjaman']);
}

// ==========================================
// PROSES FORM
// ==========================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    try {

        if (
            !isset($_POST['csrf_token']) ||
            !hash_equals(
                $_SESSION['csrf_peminjaman'],
                $_POST['csrf_token']
            )
        ) {
            throw new Exception("Permintaan tidak valid. Silakan muat ulang halaman.");
        }

        $aksi = $_POST['aksi'] ?? '';

        // ==================================
        // SIMPAN PENGAJUAN PEMINJAMAN
        // ==================================

        if ($aksi === 'tambah') {

            $idUser = (int) ($_POST['id_user'] ?? 0);
            $tglPinjam = $_POST['tgl_pinjam'] ?? '';
            $tglKembali = $_POST['tgl_kembali_rencana'] ?? '';
            $catatan = trim($_POST['catatan'] ?? '');

            $items = $_POST['items'] ?? [];

            if ($idUser <= 0) {
                throw new Exception("Pilih peminjam terlebih dahulu.");
            }

            if (!$tglPinjam || !$tglKembali) {
                throw new Exception("Tanggal peminjaman dan pengembalian wajib diisi.");
            }

            $datePinjam = DateTime::createFromFormat('Y-m-d', $tglPinjam);
            $dateKembali = DateTime::createFromFormat('Y-m-d', $tglKembali);

            if (
                !$datePinjam ||
                !$dateKembali ||
                $datePinjam->format('Y-m-d') !== $tglPinjam ||
                $dateKembali->format('Y-m-d') !== $tglKembali
            ) {
                throw new Exception("Format tanggal tidak valid.");
            }

            if ($tglKembali < $tglPinjam) {
                throw new Exception("Tanggal pengembalian tidak boleh sebelum tanggal peminjaman.");
            }

            if (empty($items) || !is_array($items)) {
                throw new Exception("Tambahkan minimal satu alat ke keranjang.");
            }

            // Validasi akun peminjam
            $stmt = $conn->prepare("
                SELECT id_user
                FROM users
                WHERE id_user = ?
                AND role = 'peminjam'
                AND status = 'aktif'
                LIMIT 1
            ");

            $stmt->bind_param("i", $idUser);
            $stmt->execute();

            $peminjam = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$peminjam) {
                throw new Exception("Akun peminjam tidak ditemukan atau tidak aktif.");
            }

            // Validasi alat dan jumlah
            $daftarItem = [];

            foreach ($items as $idAlat => $jumlah) {

                $idAlat = (int) $idAlat;
                $jumlah = filter_var($jumlah, FILTER_VALIDATE_INT);

                if ($idAlat <= 0 || $jumlah === false || $jumlah <= 0) {
                    throw new Exception("Data alat atau jumlah tidak valid.");
                }

                $stmt = $conn->prepare("
                    SELECT id_alat, nama_alat, stok
                    FROM alat
                    WHERE id_alat = ?
                    LIMIT 1
                ");

                $stmt->bind_param("i", $idAlat);
                $stmt->execute();

                $alat = $stmt->get_result()->fetch_assoc();
                $stmt->close();

                if (!$alat) {
                    throw new Exception("Salah satu alat tidak ditemukan.");
                }

                if ($jumlah > (int) $alat['stok']) {
                    throw new Exception(
                        "Stok " . $alat['nama_alat'] .
                        " tidak mencukupi. Stok tersedia: " . $alat['stok']
                    );
                }

                $daftarItem[] = [
                    'id_alat' => $idAlat,
                    'jumlah' => $jumlah
                ];
            }

            // Transaksi database
            $conn->begin_transaction();

            try {

                // Data pertama untuk kompatibilitas tabel peminjaman lama
                $alatPertama = $daftarItem[0];

                $stmt = $conn->prepare("
                    INSERT INTO peminjaman
                    (
                        id_user,
                        id_alat,
                        jumlah,
                        tgl_pinjam,
                        tgl_kembali_rencana,
                        status,
                        catatan
                    )
                    VALUES (?, ?, ?, ?, ?, 'menunggu', ?)
                ");

                $stmt->bind_param(
                    "iiisss",
                    $idUser,
                    $alatPertama['id_alat'],
                    $alatPertama['jumlah'],
                    $tglPinjam,
                    $tglKembali,
                    $catatan
                );

                $stmt->execute();

                $idPeminjaman = $conn->insert_id;
                $stmt->close();

                // Masukkan seluruh alat ke tabel detail
                $stmtDetail = $conn->prepare("
                    INSERT INTO detail_peminjaman
                    (id_peminjaman, id_alat, jumlah)
                    VALUES (?, ?, ?)
                ");

                foreach ($daftarItem as $item) {

                    $stmtDetail->bind_param(
                        "iii",
                        $idPeminjaman,
                        $item['id_alat'],
                        $item['jumlah']
                    );

                    $stmtDetail->execute();
                }

                $stmtDetail->close();

                $conn->commit();

                $_SESSION['flash_peminjaman'] =
                    "Pengajuan peminjaman berhasil disimpan dengan nomor transaksi #"
                    . $idPeminjaman . ".";

                header("Location: peminjaman.php");
                exit;

            } catch (Throwable $ex) {
                $conn->rollback();
                throw $ex;
            }
        }

        // ==================================
        // SETUJUI PEMINJAMAN
        // ==================================

        elseif ($aksi === 'setujui') {

            $idPeminjaman = (int) ($_POST['id_peminjaman'] ?? 0);

            if ($idPeminjaman <= 0) {
                throw new Exception("ID peminjaman tidak valid.");
            }

            $conn->begin_transaction();

            try {

                // Kunci transaksi supaya tidak disetujui dua kali
                $stmt = $conn->prepare("
                    SELECT id_peminjaman, status
                    FROM peminjaman
                    WHERE id_peminjaman = ?
                    FOR UPDATE
                ");

                $stmt->bind_param("i", $idPeminjaman);
                $stmt->execute();

                $transaksi = $stmt->get_result()->fetch_assoc();
                $stmt->close();

                if (!$transaksi || $transaksi['status'] !== 'menunggu') {
                    throw new Exception("Pengajuan tidak ditemukan atau sudah diproses.");
                }

                // Ambil semua detail alat
                $stmt = $conn->prepare("
                    SELECT
                        dp.id_alat,
                        dp.jumlah,
                        a.nama_alat,
                        a.stok
                    FROM detail_peminjaman dp
                    JOIN alat a ON a.id_alat = dp.id_alat
                    WHERE dp.id_peminjaman = ?
                    ORDER BY dp.id_alat
                    FOR UPDATE
                ");

                $stmt->bind_param("i", $idPeminjaman);
                $stmt->execute();

                $result = $stmt->get_result();

                $detailAlat = [];

                while ($row = $result->fetch_assoc()) {
                    $detailAlat[] = $row;
                }

                $stmt->close();

                if (empty($detailAlat)) {
                    throw new Exception("Detail barang dalam transaksi tidak ditemukan.");
                }

                // Pastikan semua stok cukup sebelum dikurangi
                foreach ($detailAlat as $item) {

                    if ((int) $item['stok'] < (int) $item['jumlah']) {
                        throw new Exception(
                            "Stok " . $item['nama_alat'] .
                            " tidak mencukupi untuk menyetujui transaksi."
                        );
                    }
                }

                // Kurangi stok semua barang
                $stmtUpdate = $conn->prepare("
                    UPDATE alat
                    SET stok = stok - ?
                    WHERE id_alat = ?
                    AND stok >= ?
                ");

                foreach ($detailAlat as $item) {

                    $jumlah = (int) $item['jumlah'];
                    $idAlat = (int) $item['id_alat'];

                    $stmtUpdate->bind_param(
                        "iii",
                        $jumlah,
                        $idAlat,
                        $jumlah
                    );

                    $stmtUpdate->execute();

                    if ($stmtUpdate->affected_rows !== 1) {
                        throw new Exception(
                            "Gagal memperbarui stok " . $item['nama_alat'] . "."
                        );
                    }
                }

                $stmtUpdate->close();

                // Ubah status transaksi
                $stmt = $conn->prepare("
                    UPDATE peminjaman
                    SET status = 'disetujui',
                        id_petugas = ?
                    WHERE id_peminjaman = ?
                    AND status = 'menunggu'
                ");

                $stmt->bind_param("ii", $userId, $idPeminjaman);
                $stmt->execute();

                if ($stmt->affected_rows !== 1) {
                    throw new Exception("Gagal memperbarui status peminjaman.");
                }

                $stmt->close();

                $conn->commit();

                $_SESSION['flash_peminjaman'] =
                    "Peminjaman #" . $idPeminjaman .
                    " berhasil disetujui dan stok telah diperbarui.";

                header("Location: peminjaman.php");
                exit;

            } catch (Throwable $ex) {
                $conn->rollback();
                throw $ex;
            }
        }

        // ==================================
        // TOLAK PEMINJAMAN
        // ==================================

        elseif ($aksi === 'tolak') {

            $idPeminjaman = (int) ($_POST['id_peminjaman'] ?? 0);

            $stmt = $conn->prepare("
                UPDATE peminjaman
                SET status = 'ditolak',
                    id_petugas = ?
                WHERE id_peminjaman = ?
                AND status = 'menunggu'
            ");

            $stmt->bind_param("ii", $userId, $idPeminjaman);
            $stmt->execute();

            if ($stmt->affected_rows !== 1) {
                $stmt->close();
                throw new Exception("Pengajuan tidak ditemukan atau sudah diproses.");
            }

            $stmt->close();

            $_SESSION['flash_peminjaman'] =
                "Pengajuan peminjaman #" . $idPeminjaman . " berhasil ditolak.";

            header("Location: peminjaman.php");
            exit;
        }

        else {
            throw new Exception("Aksi tidak dikenali.");
        }

    } catch (Throwable $ex) {
        $error = $ex->getMessage();
    }
}

// ==========================================
// DATA PEMINJAM
// ==========================================

$peminjamList = [];

$result = $conn->query("
    SELECT id_user, nama_lengkap, username
    FROM users
    WHERE role = 'peminjam'
    AND status = 'aktif'
    ORDER BY nama_lengkap ASC
");

while ($row = $result->fetch_assoc()) {
    $peminjamList[] = $row;
}

// ==========================================
// DATA ALAT
// ==========================================

// Semua alat tetap dimuat untuk pilihan pada form keranjang.
// Dropdown tidak ikut dipaginasi agar semua alat tetap bisa dipilih.
$alatPickerList = [];

$result = $conn->query("
    SELECT id_alat, nama_alat, stok
    FROM alat
    ORDER BY nama_alat ASC
");

while ($row = $result->fetch_assoc()) {
    $alatPickerList[] = $row;
}

// Pagination khusus tabel Inventaris Tersedia.
$batasAlat = 8;
$totalAlat = (int) ($conn->query("SELECT COUNT(*) AS total FROM alat")
    ->fetch_assoc()['total'] ?? 0);
$totalHalamanAlat = max(1, (int) ceil($totalAlat / $batasAlat));
$halamanAlat = max(1, (int) ($_GET['halaman_alat'] ?? 1));
$halamanAlat = min($halamanAlat, $totalHalamanAlat);
$offsetAlat = ($halamanAlat - 1) * $batasAlat;

$alatList = [];
$stmtAlat = $conn->prepare("
    SELECT
        a.id_alat,
        a.kode_alat,
        a.barcode,
        a.nama_alat,
        a.stok,
        a.kondisi,
        k.nama_kategori
    FROM alat a
    LEFT JOIN kategori k ON k.id_kategori = a.id_kategori
    ORDER BY a.nama_alat ASC
    LIMIT ? OFFSET ?
");
$stmtAlat->bind_param("ii", $batasAlat, $offsetAlat);
$stmtAlat->execute();
$resultAlat = $stmtAlat->get_result();
while ($row = $resultAlat->fetch_assoc()) {
    $alatList[] = $row;
}
$stmtAlat->close();

// ==========================================
// DATA RINGKASAN
// ==========================================

$statistik = [
    'total' => 0,
    'menunggu' => 0,
    'disetujui' => 0,
    'ditolak' => 0
];

$result = $conn->query("
    SELECT
        COUNT(*) AS total,
        SUM(status = 'menunggu') AS menunggu,
        SUM(status = 'disetujui') AS disetujui,
        SUM(status = 'ditolak') AS ditolak
    FROM peminjaman
");

if ($row = $result->fetch_assoc()) {
    $statistik = [
        'total' => (int) $row['total'],
        'menunggu' => (int) $row['menunggu'],
        'disetujui' => (int) $row['disetujui'],
        'ditolak' => (int) $row['ditolak']
    ];
}

// ==========================================
// FILTER STATUS
// ==========================================

$filterStatus = $_GET['status'] ?? '';

if (!in_array($filterStatus, ['', 'menunggu', 'disetujui', 'ditolak', 'dikembalikan'], true)) {
    $filterStatus = '';
}

// ==========================================
// DATA RIWAYAT PEMINJAMAN
// ==========================================

$sql = "
    SELECT
        p.id_peminjaman,
        p.tgl_pengajuan,
        p.tgl_pinjam,
        p.tgl_kembali_rencana,
        p.status,
        p.catatan,
        u.nama_lengkap,
        u.username,
        pet.nama_lengkap AS nama_petugas,
        GROUP_CONCAT(
            CONCAT(a.nama_alat, ' (', dp.jumlah, ')')
            ORDER BY a.nama_alat
            SEPARATOR ', '
        ) AS daftar_alat,
        COALESCE(SUM(dp.jumlah), 0) AS total_barang
    FROM peminjaman p
    JOIN users u ON u.id_user = p.id_user
    LEFT JOIN users pet ON pet.id_user = p.id_petugas
    LEFT JOIN detail_peminjaman dp
        ON dp.id_peminjaman = p.id_peminjaman
    LEFT JOIN alat a
        ON a.id_alat = dp.id_alat
";

if ($filterStatus !== '') {
    $sql .= " WHERE p.status = ? ";
}

// Hitung total transaksi berdasarkan filter status
if ($filterStatus !== '') {
    $stmtCount = $conn->prepare("SELECT COUNT(*) AS total FROM peminjaman WHERE status = ?");
    $stmtCount->bind_param("s", $filterStatus);
} else {
    $stmtCount = $conn->prepare("SELECT COUNT(*) AS total FROM peminjaman");
}
$stmtCount->execute();
$totalRiwayat = (int) ($stmtCount->get_result()->fetch_assoc()['total'] ?? 0);
$stmtCount->close();

// Pengaturan pagination
$batas = 8;
$totalHalaman = max(1, (int) ceil($totalRiwayat / $batas));
$halamanAktif = max(1, (int) ($_GET['halaman'] ?? 1));
$halamanAktif = min($halamanAktif, $totalHalaman);
$offset = ($halamanAktif - 1) * $batas;

$sql .= "
    GROUP BY
        p.id_peminjaman,
        p.tgl_pengajuan,
        p.tgl_pinjam,
        p.tgl_kembali_rencana,
        p.status,
        p.catatan,
        u.nama_lengkap,
        u.username,
        pet.nama_lengkap
    ORDER BY p.id_peminjaman DESC
    LIMIT ? OFFSET ?
";

$stmt = $conn->prepare($sql);

if ($filterStatus !== '') {
    $stmt->bind_param("sii", $filterStatus, $batas, $offset);
} else {
    $stmt->bind_param("ii", $batas, $offset);
}

$stmt->execute();
$riwayat = $stmt->get_result();

?>

<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Manajemen Peminjaman | Laboratory</title>

    <script src="https://unpkg.com/lucide@latest"></script>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Playfair+Display:wght@600;700&display=swap" rel="stylesheet">

    <style>
        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        body {
            font-family: 'DM Sans', sans-serif;
            background: #f7f4ef;
            color: #35251e;
        }

        .main-content {
            margin-left: 265px;
            padding: 34px 38px 50px;
            min-height: 100vh;
        }

        .page-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 20px;
            margin-bottom: 28px;
        }

        .page-header h1 {
            font-family: 'Playfair Display', serif;
            font-size: 30px;
            color: #35251e;
        }

        .page-header p {
            font-size: 13px;
            color: #927d6d;
            margin-top: 7px;
        }

        .header-icon {
            width: 52px;
            height: 52px;
            background: #ead9c7;
            color: #79543d;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 15px;
        }

        .header-icon i {
            width: 25px;
            height: 25px;
        }

        .alert {
            padding: 15px 18px;
            border-radius: 12px;
            margin-bottom: 22px;
            font-size: 13px;
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .alert.success {
            background: #e7f4e9;
            color: #27653b;
            border: 1px solid #c9e5cf;
        }

        .alert.error {
            background: #fff0ed;
            color: #a43c31;
            border: 1px solid #f0c9c1;
        }

        .stats {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 17px;
            margin-bottom: 28px;
        }

        .stat-card {
            background: white;
            padding: 21px;
            border-radius: 15px;
            border: 1px solid #eee5db;
            display: flex;
            align-items: center;
            gap: 15px;
        }

        .stat-icon {
            width: 46px;
            height: 46px;
            border-radius: 13px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #f1e6db;
            color: #815b42;
            flex-shrink: 0;
        }

        .stat-icon i {
            width: 21px;
            height: 21px;
        }

        .stat-card:nth-child(2) .stat-icon {
            background: #fff2d8;
            color: #a66c15;
        }

        .stat-card:nth-child(3) .stat-icon {
            background: #e4f2e6;
            color: #39754a;
        }

        .stat-card:nth-child(4) .stat-icon {
            background: #fbe8e5;
            color: #a94b40;
        }

        .stat-card span {
            display: block;
            color: #927d6d;
            font-size: 11px;
            margin-bottom: 5px;
        }

        .stat-card strong {
            font-size: 23px;
            color: #35251e;
        }

        .content-grid {
            display: grid;
            grid-template-columns: minmax(0, 1fr) 1.1fr;
            gap: 22px;
            align-items: start;
            margin-bottom: 27px;
        }

        .panel {
            background: white;
            border: 1px solid #eee5db;
            border-radius: 16px;
            padding: 24px;
            min-width: 0;
        }

        .panel-heading {
            display: flex;
            align-items: center;
            gap: 11px;
            margin-bottom: 22px;
        }

        .panel-heading-icon {
            width: 38px;
            height: 38px;
            border-radius: 11px;
            background: #f1e6db;
            color: #805a41;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .panel-heading-icon i {
            width: 19px;
            height: 19px;
        }

        .panel-heading h2 {
            font-size: 16px;
            font-weight: 800;
        }

        .panel-heading p {
            color: #9a8778;
            font-size: 11px;
            margin-top: 4px;
        }

        .form-group {
            margin-bottom: 17px;
        }

        .form-group label {
            display: block;
            font-size: 12px;
            font-weight: 700;
            margin-bottom: 8px;
            color: #574235;
        }

        .form-control {
            width: 100%;
            height: 43px;
            padding: 0 13px;
            border: 1px solid #e8ded3;
            border-radius: 9px;
            outline: none;
            background: #fffdfa;
            color: #35251e;
            font-family: inherit;
            font-size: 12px;
            transition: .2s;
        }

        textarea.form-control {
            height: 75px;
            padding: 12px;
            resize: vertical;
        }

        .form-control:focus {
            border-color: #b58b67;
            box-shadow: 0 0 0 3px rgba(181,139,103,.12);
        }

        .date-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 12px;
        }

        .item-picker {
            display: flex;
            gap: 9px;
        }

        .item-picker select {
            flex: 1;
            min-width: 0;
        }

        .btn {
            border: none;
            border-radius: 9px;
            padding: 11px 15px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            font-family: inherit;
            font-weight: 700;
            font-size: 12px;
            cursor: pointer;
            text-decoration: none;
            transition: .2s;
        }

        .btn i {
            width: 15px;
            height: 15px;
        }

        .btn-primary {
            background: #805a41;
            color: white;
        }

        .btn-primary:hover {
            background: #60412f;
        }

        .btn-light {
            background: #f2e9e0;
            color: #684a37;
        }

        .btn-light:hover {
            background: #e7d7c8;
        }

        .btn-success {
            background: #e2f2e5;
            color: #327046;
        }

        .btn-danger {
            background: #fae9e6;
            color: #a4453b;
        }

        .btn-success:hover,
        .btn-danger:hover {
            filter: brightness(.96);
        }

        .cart-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 17px;
        }

        .cart-table th {
            background: #f8f3ee;
            color: #806957;
            font-size: 10px;
            text-align: left;
            padding: 11px 8px;
        }

        .cart-table td {
            border-bottom: 1px solid #f0e9e2;
            padding: 12px 8px;
            font-size: 11px;
            vertical-align: middle;
        }

        .cart-table input {
            width: 65px;
            height: 34px;
            border: 1px solid #e6d9cc;
            border-radius: 7px;
            padding: 5px;
            text-align: center;
            font-family: inherit;
        }

        .remove-item {
            background: #fff0ed;
            color: #a94c40;
            border: none;
            width: 29px;
            height: 29px;
            border-radius: 7px;
            cursor: pointer;
        }

        .cart-empty {
            padding: 25px 10px;
            text-align: center;
            color: #a08c7b;
            font-size: 12px;
        }

        .cart-empty i {
            width: 30px;
            height: 30px;
            display: block;
            margin: 0 auto 10px;
        }

        .cart-total {
            background: #f8f3ee;
            border-radius: 9px;
            padding: 12px 14px;
            margin-top: 12px;
            display: flex;
            justify-content: space-between;
            font-size: 12px;
            font-weight: 800;
        }

        .submit-btn {
            width: 100%;
            margin-top: 19px;
            height: 45px;
        }

        .stock-note {
            font-size: 11px;
            color: #967f6e;
            margin-top: 8px;
        }

        .history-panel {
            background: white;
            border: 1px solid #eee5db;
            border-radius: 16px;
            padding: 24px;
        }

        .history-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
            margin-bottom: 20px;
        }

        .history-header h2 {
            font-size: 17px;
        }

        .filter-select {
            width: 180px;
        }

        .pagination {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
            margin-top: 20px;
            padding-top: 17px;
            border-top: 1px solid #eee5db;
        }

        .pagination-info {
            color: #9a8778;
            font-size: 11px;
        }

        .pagination-links {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 6px;
        }

        .page-link {
            min-width: 34px;
            height: 34px;
            padding: 0 10px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            border: 1px solid #e8ddd2;
            border-radius: 8px;
            background: #fffefa;
            color: #76513c;
            font-size: 11px;
            font-weight: 700;
            text-decoration: none;
            transition: .2s;
        }

        .page-link:hover {
            background: #f0e3d7;
            border-color: #d8c4b2;
        }

        .page-link.active {
            background: #76513c;
            border-color: #76513c;
            color: #fff;
        }

        .page-link.disabled {
            opacity: .4;
            pointer-events: none;
        }

        .page-ellipsis {
            color: #a18d7c;
            padding: 0 3px;
            font-size: 12px;
        }

        .table-wrap {
            overflow-x: auto;
        }

        .history-table {
            width: 100%;
            border-collapse: collapse;
            min-width: 900px;
        }

        .history-table th {
            background: #f8f3ee;
            padding: 13px 12px;
            color: #806957;
            text-align: left;
            font-size: 10px;
            letter-spacing: .4px;
        }

        .history-table td {
            border-bottom: 1px solid #f0e9e2;
            padding: 14px 12px;
            font-size: 11px;
            color: #5d4a3c;
            vertical-align: middle;
        }

        .transaction-id {
            font-weight: 800;
            color: #805a41;
        }

        .borrower-name {
            font-weight: 700;
            color: #453126;
        }

        .borrower-username {
            color: #a18d7c;
            margin-top: 4px;
            font-size: 10px;
        }

        .alat-list {
            max-width: 250px;
            line-height: 1.7;
        }

        .status {
            display: inline-block;
            padding: 6px 10px;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 800;
            text-transform: capitalize;
        }

        .status-menunggu {
            background: #fff2d9;
            color: #986619;
        }

        .status-disetujui {
            background: #e4f2e6;
            color: #39734a;
        }

        .status-ditolak {
            background: #fbe8e5;
            color: #a5483e;
        }

        .status-dikembalikan {
            background: #e9e9f7;
            color: #5e5d9b;
        }

        .action-group {
            display: flex;
            gap: 6px;
            flex-wrap: wrap;
        }

        .action-group .btn {
            padding: 8px 10px;
            font-size: 10px;
        }

        .empty-state {
            padding: 45px 15px;
            text-align: center;
            color: #a18e7e;
        }

        .empty-state i {
            width: 36px;
            height: 36px;
            margin-bottom: 12px;
        }

        .empty-state p {
            font-size: 12px;
        }

        @media(max-width:1200px) {
            .content-grid {
                grid-template-columns: 1fr;
            }

            .stats {
                grid-template-columns: repeat(2, 1fr);
            }
        }

        @media(max-width:768px) {
            .main-content {
                margin-left: 220px;
                padding: 24px 16px;
            }

            .page-header h1 {
                font-size: 24px;
            }

            .stats {
                gap: 10px;
            }

            .stat-card {
                padding: 14px;
            }

            .stat-card strong {
                font-size: 19px;
            }

            .panel,
            .history-panel {
                padding: 17px;
            }
        }

        @media(max-width:550px) {
            .main-content {
                margin-left: 0;
                padding: 20px 12px;
            }

            .stats {
                grid-template-columns: 1fr 1fr;
            }

            .date-grid {
                grid-template-columns: 1fr;
                gap: 0;
            }
        }
    </style>
</head>

<body>

<?php include __DIR__ . '/sidebar.php'; ?>

<main class="main-content">

    <!-- HEADER -->
    <div class="page-header">

        <div>
            <h1>Manajemen Peminjaman</h1>
            <p>Kelola pengajuan peminjaman dan transaksi alat laboratorium.</p>
        </div>

        <div class="header-icon">
            <i data-lucide="clipboard-list"></i>
        </div>

    </div>

    <!-- ALERT -->
    <?php if ($pesan): ?>
        <div class="alert success">
            <i data-lucide="check-circle"></i>
            <?= e($pesan) ?>
        </div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="alert error">
            <i data-lucide="alert-circle"></i>
            <?= e($error) ?>
        </div>
    <?php endif; ?>

    <!-- STATISTIK -->
    <div class="stats">

        <div class="stat-card">
            <div class="stat-icon">
                <i data-lucide="clipboard-list"></i>
            </div>
            <div>
                <span>Total Peminjaman</span>
                <strong><?= number_format($statistik['total']) ?></strong>
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-icon">
                <i data-lucide="clock"></i>
            </div>
            <div>
                <span>Menunggu Persetujuan</span>
                <strong><?= number_format($statistik['menunggu']) ?></strong>
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-icon">
                <i data-lucide="check-circle"></i>
            </div>
            <div>
                <span>Disetujui</span>
                <strong><?= number_format($statistik['disetujui']) ?></strong>
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-icon">
                <i data-lucide="x-circle"></i>
            </div>
            <div>
                <span>Ditolak</span>
                <strong><?= number_format($statistik['ditolak']) ?></strong>
            </div>
        </div>

    </div>

    <!-- FORM DAN KERANJANG -->
    <div class="content-grid">

        <section class="panel">

            <div class="panel-heading">
                <div class="panel-heading-icon">
                    <i data-lucide="user-round-plus"></i>
                </div>

                <div>
                    <h2>Data Peminjaman</h2>
                    <p>Buat pengajuan peminjaman baru.</p>
                </div>
            </div>

            <form method="POST" id="formPeminjaman">

                <input type="hidden" name="csrf_token"
                    value="<?= e($_SESSION['csrf_peminjaman']) ?>">

                <input type="hidden" name="aksi" value="tambah">

                <div class="form-group">
                    <label>Nama Peminjam</label>

                    <select name="id_user" class="form-control" required>
                        <option value="">-- Pilih Peminjam --</option>

                        <?php foreach ($peminjamList as $p): ?>
                            <option value="<?= (int) $p['id_user'] ?>">
                                <?= e($p['nama_lengkap']) ?>
                                (<?= e($p['username']) ?>)
                            </option>
                        <?php endforeach; ?>

                    </select>

                    <?php if (empty($peminjamList)): ?>
                        <div class="stock-note">
                            Belum ada akun peminjam aktif.
                        </div>
                    <?php endif; ?>
                </div>

                <div class="date-grid">

                    <div class="form-group">
                        <label>Tanggal Peminjaman</label>
                        <input
                            type="date"
                            name="tgl_pinjam"
                            class="form-control"
                            value="<?= date('Y-m-d') ?>"
                            required
                        >
                    </div>

                    <div class="form-group">
                        <label>Rencana Pengembalian</label>
                        <input
                            type="date"
                            name="tgl_kembali_rencana"
                            class="form-control"
                            min="<?= date('Y-m-d') ?>"
                            required
                        >
                    </div>

                </div>

                <div class="form-group">
                    <label>Catatan Peminjaman</label>
                    <textarea
                        name="catatan"
                        class="form-control"
                        placeholder="Catatan tambahan (opsional)"
                    ></textarea>
                </div>

                <div class="form-group">
                    <label>Pilih Alat</label>

                    <div class="item-picker">

                        <select id="pilihAlat" class="form-control">
                            <option value="">-- Pilih Alat --</option>

                            <?php foreach ($alatPickerList as $alat): ?>
                                <option
                                    value="<?= (int) $alat['id_alat'] ?>"
                                    data-nama="<?= e($alat['nama_alat']) ?>"
                                    data-stok="<?= (int) $alat['stok'] ?>"
                                    <?= (int) $alat['stok'] <= 0 ? 'disabled' : '' ?>
                                >
                                    <?= e($alat['nama_alat']) ?>
                                    - Stok: <?= (int) $alat['stok'] ?>
                                    <?= (int) $alat['stok'] <= 0 ? '(Habis)' : '' ?>
                                </option>
                            <?php endforeach; ?>

                        </select>

                        <button type="button" class="btn btn-primary" id="tambahAlat">
                            <i data-lucide="plus"></i>
                            Tambah
                        </button>

                    </div>

                    <div class="stock-note">
                        Pilih beberapa jenis alat untuk dimasukkan ke dalam satu transaksi.
                    </div>
                </div>

                <div class="form-group">

                    <label>Keranjang Peminjaman</label>

                    <div id="cartContainer">

                        <div class="cart-empty" id="cartEmpty">
                            <i data-lucide="shopping-basket"></i>
                            Belum ada alat yang ditambahkan.
                        </div>

                        <table class="cart-table" id="cartTable" style="display:none;">

                            <thead>
                                <tr>
                                    <th>Nama Alat</th>
                                    <th>Stok</th>
                                    <th>Jumlah</th>
                                    <th></th>
                                </tr>
                            </thead>

                            <tbody id="cartBody"></tbody>

                        </table>

                    </div>

                    <div class="cart-total">
                        <span>Total Jenis Barang</span>
                        <span id="totalJenis">0 jenis</span>
                    </div>

                    <div class="cart-total">
                        <span>Total Seluruh Barang</span>
                        <span id="totalBarang">0 unit</span>
                    </div>

                </div>

                <button
                    type="submit"
                    class="btn btn-primary submit-btn"
                    id="submitPeminjaman"
                    disabled
                >
                    <i data-lucide="save"></i>
                    Simpan Pengajuan Peminjaman
                </button>

            </form>

        </section>

        <!-- INFORMASI STOK -->
        <section class="panel">

            <div class="panel-heading">
                <div class="panel-heading-icon">
                    <i data-lucide="package"></i>
                </div>

                <div>
                    <h2>Inventaris Tersedia</h2>
                    <p>Daftar alat dan stok yang dapat dipinjam.</p>
                </div>
            </div>

            <div class="table-wrap">

                <table class="history-table" style="min-width:480px;">

                    <thead>
                        <tr>
                            <th>Alat</th>
                            <th>Kategori</th>
                            <th>Kode</th>
                            <th>Stok</th>
                        </tr>
                    </thead>

                    <tbody>

                        <?php if (empty($alatList)): ?>

                            <tr>
                                <td colspan="4" class="empty-state">
                                    Belum ada data alat.
                                </td>
                            </tr>

                        <?php else: ?>

                            <?php foreach ($alatList as $alat): ?>

                                <tr>
                                    <td>
                                        <strong><?= e($alat['nama_alat']) ?></strong>
                                    </td>

                                    <td>
                                        <?= e($alat['nama_kategori'] ?? '-') ?>
                                    </td>

                                    <td>
                                        <?= e($alat['kode_alat']) ?>
                                    </td>

                                    <td>
                                        <strong><?= (int) $alat['stok'] ?></strong>
                                    </td>
                                </tr>

                            <?php endforeach; ?>

                        <?php endif; ?>

                    </tbody>

                </table>

            </div>

            <?php if ($totalHalamanAlat > 1): ?>
                <div class="pagination">
                    <div class="pagination-info">
                        Menampilkan <?= $totalAlat > 0 ? $offsetAlat + 1 : 0 ?>
                        - <?= min($offsetAlat + $batasAlat, $totalAlat) ?>
                        dari <?= $totalAlat ?> alat
                    </div>

                    <div class="pagination-links">
                        <?php
                            // Pertahankan filter status dan halaman riwayat.
                            $queryAlatPagination = [];
                            if ($filterStatus !== '') {
                                $queryAlatPagination['status'] = $filterStatus;
                            }
                            if (isset($_GET['halaman'])) {
                                $queryAlatPagination['halaman'] = max(1, (int) $_GET['halaman']);
                            }
                            $queryAlatPagination['halaman_alat'] = max(1, $halamanAlat - 1);
                        ?>
                        <a href="peminjaman.php?<?= e(http_build_query($queryAlatPagination)) ?>"
                           class="page-link <?= $halamanAlat <= 1 ? 'disabled' : '' ?>"
                           aria-label="Inventaris sebelumnya">
                            <i data-lucide="chevron-left"></i>
                        </a>

                        <?php for ($i = 1; $i <= $totalHalamanAlat; $i++): ?>
                            <?php if ($i === 1 || $i === $totalHalamanAlat || abs($i - $halamanAlat) <= 1): ?>
                                <?php $queryAlatPagination['halaman_alat'] = $i; ?>
                                <a href="peminjaman.php?<?= e(http_build_query($queryAlatPagination)) ?>"
                                   class="page-link <?= $i === $halamanAlat ? 'active' : '' ?>">
                                    <?= $i ?>
                                </a>
                            <?php elseif (abs($i - $halamanAlat) === 2): ?>
                                <span class="page-ellipsis">...</span>
                            <?php endif; ?>
                        <?php endfor; ?>

                        <?php $queryAlatPagination['halaman_alat'] = min($totalHalamanAlat, $halamanAlat + 1); ?>
                        <a href="peminjaman.php?<?= e(http_build_query($queryAlatPagination)) ?>"
                           class="page-link <?= $halamanAlat >= $totalHalamanAlat ? 'disabled' : '' ?>"
                           aria-label="Inventaris berikutnya">
                            <i data-lucide="chevron-right"></i>
                        </a>
                    </div>
                </div>
            <?php endif; ?>

            <div style="
                margin-top:20px;
                background:#f8f3ee;
                padding:17px;
                border-radius:11px;
                font-size:12px;
                color:#806957;
                line-height:1.8;
            ">
                <strong style="display:block;margin-bottom:5px;color:#493326;">
                    Informasi Persetujuan
                </strong>

                Stok barang tidak langsung dikurangi saat pengajuan dibuat.
                Stok baru berkurang setelah admin menyetujui pengajuan.
            </div>

        </section>

    </div>

    <!-- RIWAYAT PEMINJAMAN -->
    <section class="history-panel">

        <div class="history-header">

            <div>
                <h2>Riwayat Peminjaman</h2>
                <p style="font-size:11px;color:#9a8778;margin-top:5px;">
                    Daftar transaksi peminjaman seluruh pengguna.
                </p>
            </div>

            <form method="GET">

                <select
                    name="status"
                    class="form-control filter-select"
                    onchange="this.form.submit()"
                >
                    <option value="">Semua Status</option>
                    <option value="menunggu" <?= $filterStatus === 'menunggu' ? 'selected' : '' ?>>
                        Menunggu
                    </option>
                    <option value="disetujui" <?= $filterStatus === 'disetujui' ? 'selected' : '' ?>>
                        Disetujui
                    </option>
                    <option value="ditolak" <?= $filterStatus === 'ditolak' ? 'selected' : '' ?>>
                        Ditolak
                    </option>
                    <option value="dikembalikan" <?= $filterStatus === 'dikembalikan' ? 'selected' : '' ?>>
                        Dikembalikan
                    </option>
                </select>

            </form>

        </div>

        <div class="table-wrap">

            <table class="history-table">

                <thead>
                    <tr>
                        <th>ID TRANSAKSI</th>
                        <th>PEMINJAM</th>
                        <th>DAFTAR ALAT</th>
                        <th>TANGGAL PINJAM</th>
                        <th>RENCANA KEMBALI</th>
                        <th>STATUS</th>
                        <th>AKSI</th>
                    </tr>
                </thead>

                <tbody>

                    <?php if ($riwayat->num_rows === 0): ?>

                        <tr>
                            <td colspan="7">
                                <div class="empty-state">
                                    <i data-lucide="inbox"></i>
                                    <p>Belum ada transaksi peminjaman.</p>
                                </div>
                            </td>
                        </tr>

                    <?php else: ?>

                        <?php while ($row = $riwayat->fetch_assoc()): ?>

                            <tr>

                                <td>
                                    <span class="transaction-id">
                                        #<?= (int) $row['id_peminjaman'] ?>
                                    </span>
                                </td>

                                <td>
                                    <div class="borrower-name">
                                        <?= e($row['nama_lengkap']) ?>
                                    </div>

                                    <div class="borrower-username">
                                        @<?= e($row['username']) ?>
                                    </div>
                                </td>

                                <td>
                                    <div class="alat-list">
                                        <?= e($row['daftar_alat'] ?: 'Detail alat tidak tersedia') ?>
                                    </div>

                                    <div style="font-size:10px;color:#a18d7c;margin-top:4px;">
                                        <?= (int) $row['total_barang'] ?> unit
                                    </div>
                                </td>

                                <td><?= date('d/m/Y', strtotime($row['tgl_pinjam'])) ?></td>

                                <td><?= date('d/m/Y', strtotime($row['tgl_kembali_rencana'])) ?></td>

                                <td>
                                    <span class="status status-<?= e($row['status']) ?>">
                                        <?= e($row['status']) ?>
                                    </span>
                                </td>

                                <td>

                                    <?php if ($row['status'] === 'menunggu'): ?>

                                        <div class="action-group">

                                            <form method="POST"
                                                onsubmit="return confirm('Setujui peminjaman ini? Stok seluruh barang akan dikurangi.');">

                                                <input type="hidden" name="csrf_token"
                                                    value="<?= e($_SESSION['csrf_peminjaman']) ?>">

                                                <input type="hidden" name="aksi" value="setujui">

                                                <input type="hidden" name="id_peminjaman"
                                                    value="<?= (int) $row['id_peminjaman'] ?>">

                                                <button type="submit" class="btn btn-success">
                                                    <i data-lucide="check"></i>
                                                    Setujui
                                                </button>

                                            </form>

                                            <form method="POST"
                                                onsubmit="return confirm('Yakin menolak pengajuan ini?');">

                                                <input type="hidden" name="csrf_token"
                                                    value="<?= e($_SESSION['csrf_peminjaman']) ?>">

                                                <input type="hidden" name="aksi" value="tolak">

                                                <input type="hidden" name="id_peminjaman"
                                                    value="<?= (int) $row['id_peminjaman'] ?>">

                                                <button type="submit" class="btn btn-danger">
                                                    <i data-lucide="x"></i>
                                                    Tolak
                                                </button>

                                            </form>

                                        </div>

                                    <?php else: ?>

                                        <span style="font-size:10px;color:#9a8778;">
                                            <?= e($row['nama_petugas'] ?? '-') ?>
                                        </span>

                                    <?php endif; ?>

                                </td>

                            </tr>

                        <?php endwhile; ?>

                    <?php endif; ?>

                </tbody>

            </table>

        </div>

        <?php if ($totalHalaman > 1): ?>
            <div class="pagination">
                <div class="pagination-info">
                    Menampilkan <?= $totalRiwayat > 0 ? $offset + 1 : 0 ?>
                    - <?= min($offset + $batas, $totalRiwayat) ?>
                    dari <?= $totalRiwayat ?> transaksi
                </div>

                <div class="pagination-links">
                    <?php
                        $queryPagination = [];
                        if ($filterStatus !== '') {
                            $queryPagination['status'] = $filterStatus;
                        }
                        $queryPagination['halaman'] = max(1, $halamanAktif - 1);
                    ?>
                    <a href="peminjaman.php?<?= e(http_build_query($queryPagination)) ?>"
                       class="page-link <?= $halamanAktif <= 1 ? 'disabled' : '' ?>"
                       aria-label="Halaman sebelumnya">
                        <i data-lucide="chevron-left"></i>
                    </a>

                    <?php
                        $mulai = max(1, $halamanAktif - 2);
                        $akhir = min($totalHalaman, $halamanAktif + 2);
                    ?>

                    <?php if ($mulai > 1): ?>
                        <?php $queryPagination['halaman'] = 1; ?>
                        <a class="page-link" href="peminjaman.php?<?= e(http_build_query($queryPagination)) ?>">1</a>
                        <?php if ($mulai > 2): ?><span class="page-ellipsis">...</span><?php endif; ?>
                    <?php endif; ?>

                    <?php for ($i = $mulai; $i <= $akhir; $i++): ?>
                        <?php $queryPagination['halaman'] = $i; ?>
                        <a href="peminjaman.php?<?= e(http_build_query($queryPagination)) ?>"
                           class="page-link <?= $i === $halamanAktif ? 'active' : '' ?>"
                           <?= $i === $halamanAktif ? 'aria-current="page"' : '' ?>>
                            <?= $i ?>
                        </a>
                    <?php endfor; ?>

                    <?php if ($akhir < $totalHalaman): ?>
                        <?php if ($akhir < $totalHalaman - 1): ?><span class="page-ellipsis">...</span><?php endif; ?>
                        <?php $queryPagination['halaman'] = $totalHalaman; ?>
                        <a class="page-link" href="peminjaman.php?<?= e(http_build_query($queryPagination)) ?>"><?= $totalHalaman ?></a>
                    <?php endif; ?>

                    <?php $queryPagination['halaman'] = min($totalHalaman, $halamanAktif + 1); ?>
                    <a href="peminjaman.php?<?= e(http_build_query($queryPagination)) ?>"
                       class="page-link <?= $halamanAktif >= $totalHalaman ? 'disabled' : '' ?>"
                       aria-label="Halaman berikutnya">
                        <i data-lucide="chevron-right"></i>
                    </a>
                </div>
            </div>
        <?php endif; ?>

    </section>

</main>

<script>
    const pilihAlat = document.getElementById('pilihAlat');
    const tombolTambah = document.getElementById('tambahAlat');

    const cartBody = document.getElementById('cartBody');
    const cartTable = document.getElementById('cartTable');
    const cartEmpty = document.getElementById('cartEmpty');

    const totalJenis = document.getElementById('totalJenis');
    const totalBarang = document.getElementById('totalBarang');
    const submitButton = document.getElementById('submitPeminjaman');

    const keranjang = {};

    function renderKeranjang() {

        cartBody.innerHTML = '';

        const daftar = Object.values(keranjang);

        let jumlahTotal = 0;

        daftar.forEach(item => {

            jumlahTotal += item.jumlah;

            const tr = document.createElement('tr');

            const tdNama = document.createElement('td');
            tdNama.textContent = item.nama;

            const tdStok = document.createElement('td');
            tdStok.textContent = item.stok;

            const tdJumlah = document.createElement('td');

            const inputJumlah = document.createElement('input');
            inputJumlah.type = 'number';
            inputJumlah.min = '1';
            inputJumlah.max = String(item.stok);
            inputJumlah.value = String(item.jumlah);

            inputJumlah.addEventListener('change', function () {

                let nilai = parseInt(this.value, 10);

                if (!Number.isFinite(nilai) || nilai < 1) {
                    nilai = 1;
                }

                if (nilai > item.stok) {
                    nilai = item.stok;
                    alert('Jumlah melebihi stok yang tersedia.');
                }

                item.jumlah = nilai;

                renderKeranjang();
            });

            tdJumlah.appendChild(inputJumlah);

            const tdAksi = document.createElement('td');

            const tombolHapus = document.createElement('button');
            tombolHapus.type = 'button';
            tombolHapus.className = 'remove-item';
            tombolHapus.innerHTML = '<i data-lucide="trash-2"></i>';

            tombolHapus.addEventListener('click', function () {
                delete keranjang[item.id];
                renderKeranjang();
            });

            tdAksi.appendChild(tombolHapus);

            // Hidden input untuk dikirim ke PHP
            const hidden = document.createElement('input');
            hidden.type = 'hidden';
            hidden.name = 'items[' + item.id + ']';
            hidden.value = String(item.jumlah);

            tr.appendChild(tdNama);
            tr.appendChild(tdStok);
            tr.appendChild(tdJumlah);
            tr.appendChild(tdAksi);
            tr.appendChild(hidden);

            cartBody.appendChild(tr);
        });

        const kosong = daftar.length === 0;

        cartEmpty.style.display = kosong ? 'block' : 'none';
        cartTable.style.display = kosong ? 'none' : 'table';

        totalJenis.textContent = daftar.length + ' jenis';
        totalBarang.textContent = jumlahTotal + ' unit';

        submitButton.disabled = kosong;

        if (typeof lucide !== 'undefined') {
            lucide.createIcons();
        }
    }

    tombolTambah.addEventListener('click', function () {

        const option = pilihAlat.options[pilihAlat.selectedIndex];

        if (!pilihAlat.value) {
            alert('Pilih alat terlebih dahulu.');
            return;
        }

        const id = pilihAlat.value;
        const nama = option.dataset.nama;
        const stok = parseInt(option.dataset.stok, 10);

        if (stok <= 0) {
            alert('Stok alat sedang kosong.');
            return;
        }

        if (keranjang[id]) {

            if (keranjang[id].jumlah >= stok) {
                alert('Jumlah sudah mencapai stok maksimum.');
                return;
            }

            keranjang[id].jumlah++;

        } else {

            keranjang[id] = {
                id: id,
                nama: nama,
                stok: stok,
                jumlah: 1
            };

        }

        pilihAlat.value = '';

        renderKeranjang();
    });

    document.getElementById('formPeminjaman').addEventListener('submit', function (event) {

        if (Object.keys(keranjang).length === 0) {
            event.preventDefault();
            alert('Tambahkan minimal satu alat.');
            return;
        }

        if (!confirm('Simpan pengajuan peminjaman dengan seluruh barang di keranjang?')) {
            event.preventDefault();
        }
    });

    renderKeranjang();

    if (typeof lucide !== 'undefined') {
        lucide.createIcons();
    }
</script>

</body>
</html>
