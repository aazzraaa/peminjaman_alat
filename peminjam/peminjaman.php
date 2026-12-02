
<?php
session_start();

require_once __DIR__ . '/../config/koneksi.php';

// ==========================================
// PROTEKSI HALAMAN
// ==========================================

if (
    !isset($_SESSION['id_user']) ||
    ($_SESSION['role'] ?? '') !== 'peminjam'
) {
    header("Location: ../auth/login.php");
    exit;
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
mysqli_set_charset($conn, "utf8mb4");

$idUser = (int) $_SESSION['id_user'];

// ==========================================
// CEK STATUS AKUN
// ==========================================

$stmtUser = $conn->prepare("
    SELECT nama_lengkap, status
    FROM users
    WHERE id_user = ?
    LIMIT 1
");

$stmtUser->bind_param("i", $idUser);
$stmtUser->execute();

$user = $stmtUser->get_result()->fetch_assoc();

if (!$user || $user['status'] !== 'aktif') {
    session_unset();
    session_destroy();
    header("Location: ../auth/login.php");
    exit;
}

// ==========================================
// HELPER
// ==========================================

function e($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

// ==========================================
// CSRF TOKEN
// ==========================================

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['csrf_token'];

// ==========================================
// FLASH MESSAGE
// ==========================================

$success = $_SESSION['flash_success'] ?? '';
$error = $_SESSION['flash_error'] ?? '';

unset($_SESSION['flash_success'], $_SESSION['flash_error']);

$today = date('Y-m-d');

// ==========================================
// HITUNG BATAS PEMINJAMAN
// ==========================================

$stmtLimit = $conn->prepare("
    SELECT COALESCE(
        SUM(dp.jumlah - dp.jumlah_kembali), 0
    ) AS total_dipinjam
    FROM detail_peminjaman dp
    JOIN peminjaman p
        ON p.id_peminjaman = dp.id_peminjaman
    WHERE p.id_user = ?
      AND p.status IN ('menunggu', 'disetujui')
");

$stmtLimit->bind_param("i", $idUser);
$stmtLimit->execute();

$totalDipinjam = (int) $stmtLimit
    ->get_result()
    ->fetch_assoc()['total_dipinjam'];

$batasPeminjaman = 3;
$sisaBatas = max(0, $batasPeminjaman - $totalDipinjam);

// ==========================================
// AMBIL KATEGORI
// ==========================================

$resultKategori = $conn->query("
    SELECT id_kategori, nama_kategori
    FROM kategori
    ORDER BY nama_kategori ASC
");

$kategoriList = $resultKategori->fetch_all(MYSQLI_ASSOC);

// ==========================================
// FILTER ALAT
// ==========================================

$keyword = trim($_GET['keyword'] ?? '');
$idKategori = (int) ($_GET['kategori'] ?? 0);

$sqlAlat = "
    SELECT
        a.id_alat,
        a.kode_alat,
        a.nama_alat,
        a.stok,
        a.kondisi,
        k.nama_kategori
    FROM alat a
    LEFT JOIN kategori k
        ON a.id_kategori = k.id_kategori
    WHERE a.stok > 0
      AND a.kondisi = 'baik'
";

$types = "";
$params = [];

if ($keyword !== '') {
    $sqlAlat .= "
        AND (
            a.nama_alat LIKE ?
            OR a.kode_alat LIKE ?
            OR k.nama_kategori LIKE ?
        )
    ";

    $cari = "%{$keyword}%";

    $types .= "sss";
    $params[] = $cari;
    $params[] = $cari;
    $params[] = $cari;
}

if ($idKategori > 0) {
    $sqlAlat .= " AND a.id_kategori = ?";
    $types .= "i";
    $params[] = $idKategori;
}

$sqlAlat .= " ORDER BY a.nama_alat ASC";

$stmtAlat = $conn->prepare($sqlAlat);

if (!empty($params)) {
    $stmtAlat->bind_param($types, ...$params);
}

$stmtAlat->execute();

$dataAlat = $stmtAlat
    ->get_result()
    ->fetch_all(MYSQLI_ASSOC);

// ==========================================
// PROSES PENGAJUAN PEMINJAMAN
// ==========================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $transactionStarted = false;

    try {

        // Validasi CSRF
        $token = $_POST['csrf_token'] ?? '';

        if (
            !is_string($token) ||
            !hash_equals($_SESSION['csrf_token'], $token)
        ) {
            throw new Exception(
                "Sesi formulir tidak valid. Silakan muat ulang halaman."
            );
        }

        // Ambil tanggal dan catatan
        $tglPinjam = trim($_POST['tgl_pinjam'] ?? '');
        $tglKembali = trim($_POST['tgl_kembali_rencana'] ?? '');
        $catatan = trim($_POST['catatan'] ?? '');

        // Validasi tanggal
        $datePinjam = DateTime::createFromFormat('!Y-m-d', $tglPinjam);
        $dateKembali = DateTime::createFromFormat('!Y-m-d', $tglKembali);

        if (
            !$datePinjam ||
            $datePinjam->format('Y-m-d') !== $tglPinjam ||
            !$dateKembali ||
            $dateKembali->format('Y-m-d') !== $tglKembali
        ) {
            throw new Exception(
                "Tanggal peminjaman atau pengembalian tidak valid."
            );
        }

        if ($tglPinjam < $today) {
            throw new Exception(
                "Tanggal peminjaman tidak boleh sebelum hari ini."
            );
        }

        if ($tglKembali < $tglPinjam) {
            throw new Exception(
                "Tanggal rencana pengembalian harus sama atau setelah tanggal peminjaman."
            );
        }

        if (strlen($catatan) > 255) {
            throw new Exception("Catatan maksimal 255 karakter.");
        }

        // Ambil pilihan alat
        $inputAlat = $_POST['alat'] ?? [];

        if (!is_array($inputAlat) || empty($inputAlat)) {
            throw new Exception(
                "Pilih minimal satu alat yang ingin dipinjam."
            );
        }

        $pilihanAlat = [];
        $totalPengajuan = 0;

        foreach ($inputAlat as $id => $jumlah) {

            $idAlat = filter_var($id, FILTER_VALIDATE_INT);
            $jumlah = filter_var($jumlah, FILTER_VALIDATE_INT);

            if (
                !$idAlat ||
                $jumlah === false ||
                $jumlah < 0
            ) {
                throw new Exception(
                    "Data pilihan alat tidak valid."
                );
            }

            if ($jumlah === 0) {
                continue;
            }

            if (isset($pilihanAlat[$idAlat])) {
                throw new Exception(
                    "Terdapat pilihan alat yang duplikat."
                );
            }

            $pilihanAlat[$idAlat] = $jumlah;
            $totalPengajuan += $jumlah;
        }

        if (empty($pilihanAlat) || $totalPengajuan < 1) {
            throw new Exception(
                "Masukkan jumlah alat yang ingin dipinjam."
            );
        }

        // Hitung ulang batas dari database
        $stmtCekLimit = $conn->prepare("
            SELECT COALESCE(
                SUM(dp.jumlah - dp.jumlah_kembali), 0
            ) AS total
            FROM detail_peminjaman dp
            JOIN peminjaman p
                ON p.id_peminjaman = dp.id_peminjaman
            WHERE p.id_user = ?
              AND p.status IN ('menunggu', 'disetujui')
        ");

        $stmtCekLimit->bind_param("i", $idUser);
        $stmtCekLimit->execute();

        $totalAktif = (int) $stmtCekLimit
            ->get_result()
            ->fetch_assoc()['total'];

        if ($totalAktif + $totalPengajuan > 3) {
            $sisa = max(0, 3 - $totalAktif);

            throw new Exception(
                "Pengajuan melebihi batas maksimal 3 unit. Saat ini kamu masih dapat mengajukan {$sisa} unit."
            );
        }

        // ======================================
        // VALIDASI ALAT DAN STOK TERBARU
        // ======================================

        $alatTervalidasi = [];

        $stmtCekAlat = $conn->prepare("
            SELECT id_alat, nama_alat, stok, kondisi
            FROM alat
            WHERE id_alat = ?
            LIMIT 1
        ");

        foreach ($pilihanAlat as $idAlat => $jumlah) {

            $stmtCekAlat->bind_param("i", $idAlat);
            $stmtCekAlat->execute();

            $alat = $stmtCekAlat
                ->get_result()
                ->fetch_assoc();

            if (!$alat) {
                throw new Exception(
                    "Salah satu alat yang dipilih tidak ditemukan."
                );
            }

            if ($alat['kondisi'] !== 'baik') {
                throw new Exception(
                    "Alat {$alat['nama_alat']} tidak dapat diajukan karena kondisinya bukan baik."
                );
            }

            if ((int) $alat['stok'] < $jumlah) {
                throw new Exception(
                    "Stok alat {$alat['nama_alat']} tidak mencukupi. Stok saat ini: {$alat['stok']} unit."
                );
            }

            $alatTervalidasi[] = [
                'id_alat' => (int) $alat['id_alat'],
                'nama_alat' => $alat['nama_alat'],
                'jumlah' => $jumlah
            ];
        }

        // ======================================
        // SIMPAN TRANSAKSI
        // ======================================

        $conn->begin_transaction();
        $transactionStarted = true;

        // Alat pertama untuk kolom legacy
        $alatPertama = $alatTervalidasi[0];

        $idAlatPertama = $alatPertama['id_alat'];
        $jumlahPertama = $alatPertama['jumlah'];
        $status = 'menunggu';

        $stmtInsert = $conn->prepare("
            INSERT INTO peminjaman (
                id_user,
                id_alat,
                jumlah,
                tgl_pinjam,
                tgl_kembali_rencana,
                status,
                catatan
            ) VALUES (?, ?, ?, ?, ?, ?, ?)
        ");

        $stmtInsert->bind_param(
            "iiissss",
            $idUser,
            $idAlatPertama,
            $jumlahPertama,
            $tglPinjam,
            $tglKembali,
            $status,
            $catatan
        );

        $stmtInsert->execute();

        $idPeminjaman = $conn->insert_id;

        // Simpan semua detail alat
        $stmtDetail = $conn->prepare("
            INSERT INTO detail_peminjaman (
                id_peminjaman,
                id_alat,
                jumlah,
                jumlah_kembali
            ) VALUES (?, ?, ?, 0)
        ");

        foreach ($alatTervalidasi as $item) {

            $idAlatDetail = $item['id_alat'];
            $jumlahDetail = $item['jumlah'];

            $stmtDetail->bind_param(
                "iii",
                $idPeminjaman,
                $idAlatDetail,
                $jumlahDetail
            );

            $stmtDetail->execute();
        }

        // Catat aktivitas
        $aktivitas = "Mengajukan peminjaman";

        $keterangan = "Mengajukan {$totalPengajuan} unit alat dengan ID peminjaman #{$idPeminjaman}.";

        $stmtLog = $conn->prepare("
            INSERT INTO log_aktivitas (
                id_user,
                aktivitas,
                keterangan
            ) VALUES (?, ?, ?)
        ");

        $stmtLog->bind_param(
            "iss",
            $idUser,
            $aktivitas,
            $keterangan
        );

        $stmtLog->execute();

        // Selesaikan transaksi
        $conn->commit();
        $transactionStarted = false;

        $_SESSION['flash_success'] =
            "Pengajuan peminjaman berhasil dikirim. Silakan pantau status pengajuan di menu Peminjaman Saya.";

        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

        header("Location: peminjaman.php");
        exit;

    } catch (Throwable $e) {

        if ($transactionStarted) {
            try {
                $conn->rollback();
            } catch (Throwable $rollbackError) {
                // Abaikan kesalahan rollback
            }
        }

        $_SESSION['flash_error'] =
            $e instanceof mysqli_sql_exception
                ? "Pengajuan gagal disimpan karena terjadi kesalahan database. Silakan coba kembali."
                : $e->getMessage();

        header("Location: peminjaman.php");
        exit;
    }
}

?>

<!DOCTYPE html>
<html lang="id">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Ajukan Peminjaman | Peminjaman Alat</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Playfair+Display:wght@600;700;800&display=swap" rel="stylesheet">

    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">

    <style>

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'DM Sans', sans-serif;
            background: #f5f0e9;
            color: #35251e;
        }

        .main-content {
            margin-left: 260px;
            padding: 35px;
            min-height: 100vh;
        }

        .page-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 20px;
            margin-bottom: 28px;
        }

        .page-header h1 {
            font-family: 'Playfair Display', serif;
            font-size: 30px;
            margin-bottom: 7px;
        }

        .page-header p {
            color: #93857a;
            font-size: 13px;
        }

        .header-label {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            background: #eee3d6;
            color: #76513c;
            padding: 9px 14px;
            border-radius: 30px;
            font-size: 11px;
            font-weight: 700;
            white-space: nowrap;
        }

        .alert {
            padding: 15px 18px;
            border-radius: 12px;
            margin-bottom: 20px;
            display: flex;
            align-items: flex-start;
            gap: 12px;
            font-size: 12px;
            line-height: 1.6;
        }

        .alert.success {
            background: #e8f3e8;
            border: 1px solid #c9e2cb;
            color: #397345;
        }

        .alert.error {
            background: #f9e8e5;
            border: 1px solid #efd0ca;
            color: #a74339;
        }

        /* BATAS PEMINJAMAN */

        .limit-card {
            background: #76513c;
            color: #fff;
            border-radius: 18px;
            padding: 24px 26px;
            margin-bottom: 25px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            box-shadow: 0 8px 20px rgba(91, 58, 39, .12);
        }

        .limit-info h3 {
            font-family: 'Playfair Display', serif;
            font-size: 20px;
            margin-bottom: 7px;
        }

        .limit-info p {
            color: #e6d7ca;
            font-size: 12px;
        }

        .limit-number {
            text-align: right;
            flex-shrink: 0;
        }

        .limit-number strong {
            display: block;
            font-size: 30px;
            line-height: 1.2;
        }

        .limit-number span {
            font-size: 10px;
            color: #e6d7ca;
        }

        .limit-progress {
            height: 7px;
            background: rgba(255,255,255,.2);
            border-radius: 20px;
            margin-top: 17px;
            overflow: hidden;
        }

        .limit-progress div {
            height: 100%;
            background: #e5c9a9;
            border-radius: 20px;
        }

        /* LAYOUT */

        .form-layout {
            display: grid;
            grid-template-columns: minmax(0, 1fr) 310px;
            gap: 22px;
            align-items: start;
        }

        .content-card {
            background: #fffdf9;
            border: 1px solid #eee5db;
            border-radius: 17px;
            padding: 24px;
            box-shadow: 0 4px 15px rgba(53, 37, 30, .035);
            margin-bottom: 20px;
        }

        .section-heading {
            margin-bottom: 20px;
        }

        .section-heading h2 {
            font-family: 'Playfair Display', serif;
            font-size: 20px;
            margin-bottom: 6px;
        }

        .section-heading p {
            color: #a09287;
            font-size: 11px;
            line-height: 1.6;
        }

        /* FILTER */

        .filter-form {
            display: flex;
            gap: 10px;
            margin-bottom: 18px;
        }

        .search-box {
            position: relative;
            flex: 1;
        }

        .search-box i {
            position: absolute;
            top: 50%;
            left: 13px;
            transform: translateY(-50%);
            color: #a09287;
            font-size: 12px;
        }

        .search-box input,
        .filter-form select {
            width: 100%;
            height: 42px;
            border: 1px solid #e9dfd4;
            border-radius: 9px;
            outline: none;
            background: #fff;
            color: #655448;
            font-family: inherit;
            font-size: 11px;
        }

        .search-box input {
            padding: 0 12px 0 36px;
        }

        .filter-form select {
            width: 160px;
            padding: 0 10px;
        }

        .filter-button {
            border: none;
            border-radius: 9px;
            padding: 0 15px;
            background: #76513c;
            color: white;
            font-size: 11px;
            font-weight: 700;
            cursor: pointer;
        }

        .filter-button:hover {
            background: #5e3e2d;
        }

        /* DAFTAR ALAT */

        .alat-list {
            display: flex;
            flex-direction: column;
            gap: 11px;
        }

        .alat-item {
            display: flex;
            align-items: center;
            gap: 13px;
            padding: 15px;
            border: 1px solid #eee5db;
            border-radius: 12px;
            transition: .2s;
        }

        .alat-item:hover {
            border-color: #cdb9a7;
            background: #fffefa;
        }

        .alat-icon {
            width: 43px;
            height: 43px;
            border-radius: 12px;
            background: #f2e9df;
            color: #76513c;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            font-size: 17px;
        }

        .alat-info {
            flex: 1;
            min-width: 0;
        }

        .alat-info h4 {
            font-size: 12px;
            color: #35251e;
            margin-bottom: 5px;
        }

        .alat-info p {
            color: #a09287;
            font-size: 10px;
        }

        .alat-stock {
            display: block;
            color: #397345;
            font-size: 10px;
            font-weight: 700;
            margin-top: 5px;
        }

        .quantity-area {
            display: flex;
            align-items: center;
            gap: 7px;
        }

        .quantity-area label {
            font-size: 10px;
            color: #a09287;
        }

        .quantity-input {
            width: 65px;
            height: 38px;
            border: 1px solid #e6dace;
            border-radius: 8px;
            text-align: center;
            font-family: inherit;
            font-size: 12px;
            font-weight: 700;
            color: #76513c;
            outline: none;
        }

        .quantity-input:focus {
            border-color: #94715a;
        }

        .quantity-input:disabled {
            background: #f4f0eb;
            color: #b8aa9e;
        }

        .page-hidden {
            display: none !important;
        }

        /* PAGINATION */

        .pagination-container {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            flex-wrap: wrap;
            padding-top: 20px;
            margin-top: 20px;
            border-top: 1px solid #eee5db;
        }

        .pagination-info {
            color: #a09287;
            font-size: 11px;
        }

        .pagination-buttons {
            display: flex;
            align-items: center;
            gap: 6px;
        }

        .page-btn {
            min-width: 34px;
            height: 34px;
            padding: 0 10px;
            border: 1px solid #e9dfd4;
            border-radius: 8px;
            background: #fff;
            color: #76513c;
            font-family: inherit;
            font-size: 11px;
            font-weight: 700;
            cursor: pointer;
        }

        .page-btn:hover {
            background: #f2e9df;
        }

        .page-btn.active {
            background: #76513c;
            color: #fff;
            border-color: #76513c;
        }

        .page-btn:disabled {
            opacity: .4;
            cursor: not-allowed;
        }

        /* EMPTY STATE */

        .empty-state {
            text-align: center;
            padding: 45px 15px;
            color: #a09287;
        }

        .empty-state i {
            font-size: 30px;
            margin-bottom: 12px;
        }

        .empty-state h3 {
            font-family: 'Playfair Display', serif;
            font-size: 17px;
            color: #35251e;
            margin-bottom: 7px;
        }

        .empty-state p {
            font-size: 11px;
        }

        /* FORM TANGGAL */

        .form-group {
            margin-bottom: 17px;
        }

        .form-group label {
            display: block;
            color: #655448;
            font-size: 11px;
            font-weight: 700;
            margin-bottom: 8px;
        }

        .form-group label span {
            color: #c05b4c;
        }

        .form-group input,
        .form-group textarea {
            width: 100%;
            border: 1px solid #e9dfd4;
            border-radius: 9px;
            outline: none;
            padding: 12px 13px;
            font-family: inherit;
            font-size: 12px;
            color: #35251e;
            background: white;
        }

        .form-group input {
            height: 43px;
        }

        .form-group textarea {
            min-height: 90px;
            resize: vertical;
        }

        .form-group input:focus,
        .form-group textarea:focus {
            border-color: #94715a;
        }

        .date-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 14px;
        }

        /* RINGKASAN */

        .summary-card {
            position: sticky;
            top: 20px;
        }

        .summary-row {
            display: flex;
            justify-content: space-between;
            gap: 12px;
            padding: 13px 0;
            border-bottom: 1px solid #f0e9e1;
            font-size: 11px;
        }

        .summary-row span {
            color: #a09287;
        }

        .summary-row strong {
            color: #35251e;
            text-align: right;
        }

        .summary-total {
            background: #f7f0e7;
            border-radius: 11px;
            padding: 15px;
            margin-top: 15px;
        }

        .summary-total span {
            display: block;
            color: #927d6d;
            font-size: 10px;
            margin-bottom: 5px;
        }

        .summary-total strong {
            font-size: 25px;
            color: #76513c;
        }

        .summary-note {
            color: #927d6d;
            font-size: 10px;
            line-height: 1.7;
            margin-top: 15px;
        }

        .btn-submit {
            width: 100%;
            height: 47px;
            border: none;
            border-radius: 10px;
            background: #76513c;
            color: white;
            font-family: inherit;
            font-size: 12px;
            font-weight: 800;
            cursor: pointer;
            margin-top: 19px;
            transition: .2s;
        }

        .btn-submit:hover {
            background: #5e3e2d;
        }

        .btn-submit:disabled {
            background: #b8aa9e;
            cursor: not-allowed;
        }

        .back-link {
            display: block;
            text-align: center;
            color: #927d6d;
            font-size: 11px;
            text-decoration: none;
            margin-top: 15px;
        }

        .back-link:hover {
            color: #76513c;
        }

        .warning-note {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            padding: 13px;
            border-radius: 10px;
            background: #fff4df;
            color: #93651f;
            font-size: 10px;
            line-height: 1.7;
            margin-top: 15px;
        }

        /* RESPONSIVE */

        @media (max-width: 1100px) {
            .form-layout {
                grid-template-columns: 1fr;
            }

            .summary-card {
                position: static;
            }
        }

        @media (max-width: 768px) {
            .main-content {
                margin-left: 220px;
                padding: 22px;
            }

            .page-header {
                flex-direction: column;
            }
        }

        @media (max-width: 520px) {
            .main-content {
                margin-left: 0;
                padding: 17px;
            }

            .limit-card {
                align-items: flex-start;
                flex-direction: column;
            }

            .limit-number {
                text-align: left;
            }

            .filter-form {
                flex-direction: column;
            }

            .filter-form select {
                width: 100%;
            }

            .filter-button {
                height: 40px;
            }

            .date-grid {
                grid-template-columns: 1fr;
                gap: 0;
            }

            .content-card {
                padding: 17px;
            }

            .alat-item {
                flex-wrap: wrap;
            }

            .quantity-area {
                width: 100%;
                justify-content: flex-end;
            }

            .pagination-container {
                flex-direction: column;
                align-items: flex-start;
            }

            .pagination-buttons {
                flex-wrap: wrap;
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
            <h1>Ajukan Peminjaman</h1>
            <p>Pilih alat laboratorium yang ingin kamu pinjam.</p>
        </div>

        <div class="header-label">
            <i class="fa-solid fa-file-circle-plus"></i>
            FORM PENGAJUAN
        </div>

    </div>

    <!-- ALERT -->

    <?php if ($success): ?>

        <div class="alert success">
            <i class="fa-solid fa-circle-check"></i>
            <div><?= e($success) ?></div>
        </div>

    <?php endif; ?>

    <?php if ($error): ?>

        <div class="alert error">
            <i class="fa-solid fa-circle-exclamation"></i>
            <div><?= e($error) ?></div>
        </div>

    <?php endif; ?>

    <!-- BATAS PEMINJAMAN -->

    <div class="limit-card">

        <div class="limit-info">

            <h3>Batas Peminjaman</h3>

            <p>
                Maksimal 3 unit alat untuk setiap peminjam.
                Pengajuan menunggu dan peminjaman disetujui ikut dihitung.
            </p>

            <div class="limit-progress">
                <div style="width: <?= min(100, ($totalDipinjam / 3) * 100) ?>%"></div>
            </div>

        </div>

        <div class="limit-number">

            <strong><?= $totalDipinjam ?>/3</strong>

            <span>Unit sedang diajukan / dipinjam</span>

            <br>

            <span><?= $sisaBatas ?> unit masih dapat diajukan</span>

        </div>

    </div>

    <!-- FORM PENGAJUAN -->

    <form method="POST" id="formPeminjaman">

        <input
            type="hidden"
            name="csrf_token"
            value="<?= e($csrfToken) ?>"
        >

        <div class="form-layout">

            <div>

                <!-- PILIH ALAT -->

                <section class="content-card">

                    <div class="section-heading">

                        <h2>Pilih Alat Laboratorium</h2>

                        <p>
                            Masukkan jumlah pada alat yang ingin dipinjam.
                            Isi 0 jika tidak ingin memilih alat tersebut.
                        </p>

                    </div>

                    <!-- FILTER ALAT -->
                    <!-- Bukan form agar tidak bersarang dengan form pengajuan -->

                    <div class="filter-form" id="filterAlat">

                        <div class="search-box">

                            <i class="fa-solid fa-magnifying-glass"></i>

                            <input
                                type="text"
                                id="keywordAlat"
                                placeholder="Cari nama atau kode alat..."
                                value="<?= e($keyword) ?>"
                            >

                        </div>

                        <select id="kategoriAlat">

                            <option value="0">Semua Kategori</option>

                            <?php foreach ($kategoriList as $kategori): ?>

                                <option
                                    value="<?= (int) $kategori['id_kategori'] ?>"
                                    <?= $idKategori === (int) $kategori['id_kategori'] ? 'selected' : '' ?>
                                >
                                    <?= e($kategori['nama_kategori']) ?>
                                </option>

                            <?php endforeach; ?>

                        </select>

                        <button
                            type="button"
                            class="filter-button"
                            id="btnFilter"
                        >
                            <i class="fa-solid fa-magnifying-glass"></i>
                            Cari
                        </button>

                    </div>

                    <?php if (!empty($dataAlat)): ?>

                        <div class="alat-list">

                            <?php foreach ($dataAlat as $alat): ?>

                                <div class="alat-item pagination-item">

                                    <div class="alat-icon">
                                        <i class="fa-solid fa-toolbox"></i>
                                    </div>

                                    <div class="alat-info">

                                        <h4><?= e($alat['nama_alat']) ?></h4>

                                        <p>
                                            <?= e($alat['kode_alat']) ?>
                                            ·
                                            <?= e($alat['nama_kategori'] ?? 'Tanpa kategori') ?>
                                        </p>

                                        <span class="alat-stock">
                                            <i class="fa-solid fa-circle-check"></i>
                                            Stok tersedia:
                                            <?= (int) $alat['stok'] ?> unit
                                        </span>

                                    </div>

                                    <div class="quantity-area">

                                        <label for="alat_<?= (int) $alat['id_alat'] ?>">
                                            Jumlah
                                        </label>

                                        <input
                                            type="number"
                                            class="quantity-input"
                                            id="alat_<?= (int) $alat['id_alat'] ?>"
                                            name="alat[<?= (int) $alat['id_alat'] ?>]"
                                            value="0"
                                            min="0"
                                            max="<?= (int) $alat['stok'] ?>"
                                            data-stok="<?= (int) $alat['stok'] ?>"
                                            <?= $sisaBatas <= 0 ? 'disabled' : '' ?>
                                        >

                                    </div>

                                </div>

                            <?php endforeach; ?>

                        </div>

                        <!-- PAGINATION -->

                        <div
                            class="pagination-container"
                            id="paginationContainer"
                        >

                            <div
                                class="pagination-info"
                                id="paginationInfo"
                            >
                                Menampilkan alat
                            </div>

                            <div
                                class="pagination-buttons"
                                id="paginationButtons"
                            ></div>

                        </div>

                    <?php else: ?>

                        <div class="empty-state">

                            <i class="fa-solid fa-box-open"></i>

                            <h3>Belum Ada Alat Tersedia</h3>

                            <p>
                                Tidak ditemukan alat dengan stok dan kondisi
                                yang memenuhi syarat.
                            </p>

                        </div>

                    <?php endif; ?>

                </section>

                <!-- TANGGAL DAN CATATAN -->

                <section class="content-card">

                    <div class="section-heading">

                        <h2>Informasi Peminjaman</h2>

                        <p>
                            Lengkapi tanggal dan informasi tambahan pengajuan.
                        </p>

                    </div>

                    <div class="date-grid">

                        <div class="form-group">

                            <label>
                                Tanggal Peminjaman <span>*</span>
                            </label>

                            <input
                                type="date"
                                name="tgl_pinjam"
                                id="tgl_pinjam"
                                min="<?= e($today) ?>"
                                value="<?= e($today) ?>"
                                required
                            >

                        </div>

                        <div class="form-group">

                            <label>
                                Rencana Pengembalian <span>*</span>
                            </label>

                            <input
                                type="date"
                                name="tgl_kembali_rencana"
                                id="tgl_kembali_rencana"
                                min="<?= e($today) ?>"
                                required
                            >

                        </div>

                    </div>

                    <div class="form-group">

                        <label>Catatan Tambahan</label>

                        <textarea
                            name="catatan"
                            maxlength="255"
                            placeholder="Tuliskan keperluan peminjaman atau keterangan tambahan (opsional)..."
                        ></textarea>

                    </div>

                </section>

            </div>

            <!-- RINGKASAN -->

            <aside>

                <section class="content-card summary-card">

                    <div class="section-heading">

                        <h2>Ringkasan Pengajuan</h2>

                        <p>
                            Periksa kembali pilihan sebelum dikirim.
                        </p>

                    </div>

                    <div class="summary-row">

                        <span>Nama Peminjam</span>

                        <strong>
                            <?= e($user['nama_lengkap']) ?>
                        </strong>

                    </div>

                    <div class="summary-row">

                        <span>Unit yang dipilih</span>

                        <strong id="totalUnit">0 unit</strong>

                    </div>

                    <div class="summary-row">

                        <span>Sisa batas</span>

                        <strong id="sisaUnit">
                            <?= $sisaBatas ?> unit
                        </strong>

                    </div>

                    <div class="summary-total">

                        <span>Total jenis alat yang diajukan</span>

                        <strong id="totalAlat">0</strong>

                    </div>

                    <div class="warning-note">

                        <i class="fa-solid fa-circle-info"></i>

                        <div>
                            Pengajuan akan dikirim kepada petugas dengan status
                            menunggu. Pengajuan belum berarti peminjaman telah
                            disetujui.
                        </div>

                    </div>

                    <button
                        type="submit"
                        class="btn-submit"
                        id="btnSubmit"
                        <?= ($sisaBatas <= 0 || empty($dataAlat)) ? 'disabled' : '' ?>
                    >

                        <i class="fa-solid fa-paper-plane"></i>
                        Kirim Pengajuan

                    </button>

                    <a href="dashboard.php" class="back-link">
                        Kembali ke Dashboard
                    </a>

                </section>

            </aside>

        </div>

    </form>

</main>

<script>

document.addEventListener('DOMContentLoaded', function () {

    // ======================================
    // PENCARIAN DAN FILTER KATEGORI
    // ======================================

    const btnFilter = document.getElementById('btnFilter');

    if (btnFilter) {

        btnFilter.addEventListener('click', function () {

            const keyword = document
                .getElementById('keywordAlat')
                .value
                .trim();

            const kategori = document
                .getElementById('kategoriAlat')
                .value;

            const params = new URLSearchParams();

            if (keyword !== '') {
                params.set('keyword', keyword);
            }

            if (kategori !== '0') {
                params.set('kategori', kategori);
            }

            const query = params.toString();

            window.location.href = 'peminjaman.php' +
                (query ? '?' + query : '');

        });

    }

    // Tekan Enter untuk mencari
    const keywordInput = document.getElementById('keywordAlat');

    if (keywordInput) {

        keywordInput.addEventListener('keydown', function (event) {

            if (event.key === 'Enter') {
                event.preventDefault();
                btnFilter.click();
            }

        });

    }

    // ======================================
    // PAGINATION
    // ======================================

    const alatItems = Array.from(
        document.querySelectorAll('.pagination-item')
    );

    const paginationContainer = document.getElementById(
        'paginationContainer'
    );

    const paginationInfo = document.getElementById(
        'paginationInfo'
    );

    const paginationButtons = document.getElementById(
        'paginationButtons'
    );

    const perPage = 8;

    let currentPage = 1;

    const totalPages = Math.ceil(
        alatItems.length / perPage
    );

    function renderPagination() {

        if (!paginationContainer) {
            return;
        }

        paginationButtons.innerHTML = '';

        if (totalPages <= 1) {
            paginationContainer.style.display = 'none';
            return;
        }

        paginationContainer.style.display = 'flex';

        // Tombol sebelumnya
        const prevButton = document.createElement('button');

        prevButton.type = 'button';
        prevButton.className = 'page-btn';
        prevButton.innerHTML =
            '<i class="fa-solid fa-chevron-left"></i>';

        prevButton.disabled = currentPage === 1;

        prevButton.addEventListener('click', function () {

            if (currentPage > 1) {
                tampilkanHalaman(currentPage - 1);
            }

        });

        paginationButtons.appendChild(prevButton);

        // Nomor halaman
        for (let i = 1; i <= totalPages; i++) {

            const button = document.createElement('button');

            button.type = 'button';

            button.className = 'page-btn' +
                (i === currentPage ? ' active' : '');

            button.textContent = i;

            button.addEventListener('click', function () {
                tampilkanHalaman(i);
            });

            paginationButtons.appendChild(button);

        }

        // Tombol berikutnya
        const nextButton = document.createElement('button');

        nextButton.type = 'button';
        nextButton.className = 'page-btn';

        nextButton.innerHTML =
            '<i class="fa-solid fa-chevron-right"></i>';

        nextButton.disabled = currentPage === totalPages;

        nextButton.addEventListener('click', function () {

            if (currentPage < totalPages) {
                tampilkanHalaman(currentPage + 1);
            }

        });

        paginationButtons.appendChild(nextButton);

    }

    function tampilkanHalaman(page) {

        currentPage = page;

        const start = (currentPage - 1) * perPage;
        const end = start + perPage;

        alatItems.forEach(function (item, index) {

            if (index >= start && index < end) {
                item.classList.remove('page-hidden');
            } else {
                item.classList.add('page-hidden');
            }

        });

        const nomorAwal = alatItems.length === 0
            ? 0
            : start + 1;

        const nomorAkhir = Math.min(
            end,
            alatItems.length
        );

        if (paginationInfo) {

            paginationInfo.textContent =
                'Menampilkan ' +
                nomorAwal +
                '–' +
                nomorAkhir +
                ' dari ' +
                alatItems.length +
                ' alat';

        }

        renderPagination();

    }

    if (alatItems.length > 0) {
        tampilkanHalaman(1);
    }

    // ======================================
    // RINGKASAN JUMLAH ALAT
    // ======================================

    const form = document.getElementById('formPeminjaman');

    const inputs = document.querySelectorAll('.quantity-input');

    const totalUnit = document.getElementById('totalUnit');
    const sisaUnit = document.getElementById('sisaUnit');
    const totalAlat = document.getElementById('totalAlat');
    const btnSubmit = document.getElementById('btnSubmit');

    const batasTersisa = <?= (int) $sisaBatas ?>;

    function hitungTotal() {

        let total = 0;
        let jumlahJenis = 0;

        inputs.forEach(function (input) {

            let jumlah = parseInt(input.value, 10) || 0;

            const stok = parseInt(
                input.dataset.stok,
                10
            ) || 0;

            if (jumlah < 0) {
                jumlah = 0;
                input.value = 0;
            }

            if (jumlah > stok) {
                jumlah = stok;
                input.value = stok;
            }

            total += jumlah;

            if (jumlah > 0) {
                jumlahJenis++;
            }

        });

        const sisa = Math.max(
            0,
            batasTersisa - total
        );

        totalUnit.textContent = total + ' unit';

        totalAlat.textContent = jumlahJenis;

        sisaUnit.textContent = sisa + ' unit';

        btnSubmit.disabled = (
            total < 1 ||
            total > batasTersisa ||
            batasTersisa <= 0
        );

        return total;

    }

    inputs.forEach(function (input) {

        input.addEventListener('input', hitungTotal);

        input.addEventListener('change', hitungTotal);

    });

    // ======================================
    // VALIDASI TANGGAL
    // ======================================

    const tglPinjam = document.getElementById('tgl_pinjam');

    const tglKembali = document.getElementById(
        'tgl_kembali_rencana'
    );

    tglPinjam.addEventListener('change', function () {

        tglKembali.min = this.value;

        if (
            tglKembali.value &&
            tglKembali.value < this.value
        ) {
            tglKembali.value = this.value;
        }

    });

    // ======================================
    // VALIDASI SEBELUM KIRIM
    // ======================================

    form.addEventListener('submit', function (event) {

        const total = hitungTotal();

        if (total < 1) {

            event.preventDefault();

            alert(
                'Pilih minimal satu alat terlebih dahulu.'
            );

            return;
        }

        if (total > batasTersisa) {

            event.preventDefault();

            alert(
                'Jumlah pengajuan melebihi batas maksimal peminjaman.'
            );

            return;
        }

        if (!tglPinjam.value || !tglKembali.value) {

            event.preventDefault();

            alert(
                'Lengkapi tanggal peminjaman dan pengembalian.'
            );

            return;
        }

        if (tglKembali.value < tglPinjam.value) {

            event.preventDefault();

            alert(
                'Tanggal pengembalian tidak boleh sebelum tanggal peminjaman.'
            );

            return;
        }

        btnSubmit.disabled = true;

        btnSubmit.innerHTML =
            '<i class="fa-solid fa-spinner fa-spin"></i> Mengirim Pengajuan...';

    });

    // Hitung pertama kali
    hitungTotal();

});

</script>

</body>
</html>
