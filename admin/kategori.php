
<?php
session_start();
require_once "../config/koneksi.php";

// Proteksi halaman khusus admin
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

$pesan = '';
$jenisPesan = 'success';

// Mengambil flash message
if (isset($_SESSION['flash_message'])) {
    $pesan = $_SESSION['flash_message']['pesan'];
    $jenisPesan = $_SESSION['flash_message']['jenis'];
    unset($_SESSION['flash_message']);
}

// Proses tambah, edit, dan hapus
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $token = $_POST['csrf_token'] ?? '';

    if (!hash_equals($_SESSION['csrf_token'], $token)) {
        $_SESSION['flash_message'] = [
            'pesan' => 'Permintaan tidak valid. Silakan coba kembali.',
            'jenis' => 'error'
        ];
        header("Location: kategori.php");
        exit;
    }

    $aksi = $_POST['aksi'] ?? '';

    // TAMBAH KATEGORI
    if ($aksi === 'tambah') {
        $nama = trim($_POST['nama_kategori'] ?? '');
        $deskripsi = trim($_POST['deskripsi'] ?? '');

        if ($nama === '') {
            $pesan = 'Nama kategori wajib diisi.';
            $jenisPesan = 'error';
        } elseif (mb_strlen($nama) > 50) {
            $pesan = 'Nama kategori maksimal 50 karakter.';
            $jenisPesan = 'error';
        } elseif (mb_strlen($deskripsi) > 255) {
            $pesan = 'Deskripsi maksimal 255 karakter.';
            $jenisPesan = 'error';
        } else {
            $stmt = mysqli_prepare(
                $conn,
                "INSERT INTO kategori (nama_kategori, deskripsi) VALUES (?, ?)"
            );

            mysqli_stmt_bind_param($stmt, "ss", $nama, $deskripsi);

            if (mysqli_stmt_execute($stmt)) {
                $_SESSION['flash_message'] = [
                    'pesan' => 'Kategori berhasil ditambahkan.',
                    'jenis' => 'success'
                ];
            } else {
                $_SESSION['flash_message'] = [
                    'pesan' => mysqli_stmt_errno($stmt) == 1062
                        ? 'Nama kategori sudah digunakan.'
                        : 'Gagal menambahkan kategori.',
                    'jenis' => 'error'
                ];
            }

            mysqli_stmt_close($stmt);
            header("Location: kategori.php");
            exit;
        }
    }

    // EDIT KATEGORI
    elseif ($aksi === 'edit') {
        $id = (int)($_POST['id_kategori'] ?? 0);
        $nama = trim($_POST['nama_kategori'] ?? '');
        $deskripsi = trim($_POST['deskripsi'] ?? '');

        if ($id <= 0 || $nama === '') {
            $pesan = 'Data kategori tidak valid.';
            $jenisPesan = 'error';
        } elseif (mb_strlen($nama) > 50 || mb_strlen($deskripsi) > 255) {
            $pesan = 'Nama atau deskripsi melebihi batas karakter.';
            $jenisPesan = 'error';
        } else {
            $stmt = mysqli_prepare(
                $conn,
                "UPDATE kategori
                 SET nama_kategori = ?, deskripsi = ?
                 WHERE id_kategori = ?"
            );

            mysqli_stmt_bind_param($stmt, "ssi", $nama, $deskripsi, $id);

            if (mysqli_stmt_execute($stmt)) {
                $_SESSION['flash_message'] = [
                    'pesan' => 'Kategori berhasil diperbarui.',
                    'jenis' => 'success'
                ];
            } else {
                $_SESSION['flash_message'] = [
                    'pesan' => mysqli_stmt_errno($stmt) == 1062
                        ? 'Nama kategori sudah digunakan.'
                        : 'Gagal memperbarui kategori.',
                    'jenis' => 'error'
                ];
            }

            mysqli_stmt_close($stmt);
            header("Location: kategori.php");
            exit;
        }
    }

    // HAPUS KATEGORI
    elseif ($aksi === 'hapus') {
        $id = (int)($_POST['id_kategori'] ?? 0);

        if ($id <= 0) {
            $_SESSION['flash_message'] = [
                'pesan' => 'ID kategori tidak valid.',
                'jenis' => 'error'
            ];
        } else {
            // Cek apakah kategori masih digunakan alat
            $stmtCek = mysqli_prepare(
                $conn,
                "SELECT COUNT(*) AS total FROM alat WHERE id_kategori = ?"
            );

            mysqli_stmt_bind_param($stmtCek, "i", $id);
            mysqli_stmt_execute($stmtCek);
            $hasilCek = mysqli_stmt_get_result($stmtCek);
            $dataCek = mysqli_fetch_assoc($hasilCek);
            mysqli_stmt_close($stmtCek);

            if ((int)$dataCek['total'] > 0) {
                $_SESSION['flash_message'] = [
                    'pesan' => 'Kategori tidak bisa dihapus karena masih digunakan oleh data alat.',
                    'jenis' => 'error'
                ];
            } else {
                $stmt = mysqli_prepare(
                    $conn,
                    "DELETE FROM kategori WHERE id_kategori = ?"
                );

                mysqli_stmt_bind_param($stmt, "i", $id);
                mysqli_stmt_execute($stmt);

                $_SESSION['flash_message'] = [
                    'pesan' => mysqli_stmt_affected_rows($stmt) > 0
                        ? 'Kategori berhasil dihapus.'
                        : 'Kategori tidak ditemukan.',
                    'jenis' => mysqli_stmt_affected_rows($stmt) > 0
                        ? 'success'
                        : 'error'
                ];

                mysqli_stmt_close($stmt);
            }
        }

        header("Location: kategori.php");
        exit;
    }
}

// Statistik
$totalKategori = hitungData($conn, "
    SELECT COUNT(*) AS total FROM kategori
");

$totalAlat = hitungData($conn, "
    SELECT COUNT(*) AS total FROM alat
");

$totalKategoriTerpakai = hitungData($conn, "
    SELECT COUNT(DISTINCT id_kategori) AS total
    FROM alat
");

// Pencarian dan pagination
$keyword = trim($_GET['cari'] ?? '');

$batas = 8;
$halamanAktif = max(1, (int)($_GET['halaman'] ?? 1));

// Hitung total kategori sesuai pencarian
if ($keyword !== '') {
    $pencarian = "%{$keyword}%";

    $stmtCount = mysqli_prepare(
        $conn,
        "SELECT COUNT(*) AS total
         FROM kategori
         WHERE nama_kategori LIKE ?"
    );
    mysqli_stmt_bind_param($stmtCount, "s", $pencarian);
} else {
    $stmtCount = mysqli_prepare(
        $conn,
        "SELECT COUNT(*) AS total FROM kategori"
    );
}

mysqli_stmt_execute($stmtCount);
$hasilCount = mysqli_stmt_get_result($stmtCount);
$dataCount = mysqli_fetch_assoc($hasilCount);
$totalKategoriTampil = (int)($dataCount['total'] ?? 0);
mysqli_stmt_close($stmtCount);

$totalHalaman = max(1, (int)ceil($totalKategoriTampil / $batas));
$halamanAktif = min($halamanAktif, $totalHalaman);
$offset = ($halamanAktif - 1) * $batas;

// Ambil data kategori sesuai halaman
if ($keyword !== '') {
    $stmt = mysqli_prepare(
        $conn,
        "SELECT k.id_kategori, k.nama_kategori, k.deskripsi,
                COUNT(a.id_alat) AS jumlah_alat
         FROM kategori k
         LEFT JOIN alat a ON k.id_kategori = a.id_kategori
         WHERE k.nama_kategori LIKE ?
         GROUP BY k.id_kategori, k.nama_kategori, k.deskripsi
         ORDER BY k.id_kategori DESC
         LIMIT ? OFFSET ?"
    );

    mysqli_stmt_bind_param($stmt, "sii", $pencarian, $batas, $offset);
} else {
    $stmt = mysqli_prepare(
        $conn,
        "SELECT k.id_kategori, k.nama_kategori, k.deskripsi,
                COUNT(a.id_alat) AS jumlah_alat
         FROM kategori k
         LEFT JOIN alat a ON k.id_kategori = a.id_kategori
         GROUP BY k.id_kategori, k.nama_kategori, k.deskripsi
         ORDER BY k.id_kategori DESC
         LIMIT ? OFFSET ?"
    );

    mysqli_stmt_bind_param($stmt, "ii", $batas, $offset);
}

mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);

$kategoriEdit = null;

if (isset($_GET['edit'])) {
    $idEdit = (int)$_GET['edit'];

    $stmtEdit = mysqli_prepare(
        $conn,
        "SELECT * FROM kategori WHERE id_kategori = ?"
    );

    mysqli_stmt_bind_param($stmtEdit, "i", $idEdit);
    mysqli_stmt_execute($stmtEdit);
    $hasilEdit = mysqli_stmt_get_result($stmtEdit);

    $kategoriEdit = mysqli_fetch_assoc($hasilEdit);
    mysqli_stmt_close($stmtEdit);
}
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Kategori Alat | Admin Panel</title>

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
            gap: 15px;
            margin-bottom: 28px;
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

        .breadcrumb {
            font-size: 11px;
            color: #a18b7a;
            margin-bottom: 8px;
        }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 17px;
            margin-bottom: 25px;
        }

        .stat-card {
            background: #fffdf9;
            border: 1px solid #eee3d8;
            border-radius: 13px;
            padding: 21px;
        }

        .stat-icon {
            width: 42px;
            height: 42px;
            border-radius: 11px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #f0e3d7;
            color: #76513c;
            margin-bottom: 15px;
        }

        .stat-number {
            font-size: 27px;
            font-weight: 800;
        }

        .stat-label {
            font-size: 12px;
            color: #927e6f;
            margin-top: 4px;
        }

        .content-grid {
            display: grid;
            grid-template-columns: minmax(280px, .85fr) minmax(0, 1.8fr);
            gap: 20px;
            align-items: start;
        }

        .panel {
            background: #fffdf9;
            border: 1px solid #eee3d8;
            border-radius: 14px;
            padding: 23px;
            box-shadow: 0 4px 15px rgba(70,45,30,.03);
        }

        .panel h3 {
            font-size: 16px;
            margin-bottom: 7px;
        }

        .panel-description {
            color: #a18b7a;
            font-size: 11px;
            line-height: 1.6;
            margin-bottom: 22px;
        }

        .form-group {
            margin-bottom: 17px;
        }

        .form-group label {
            display: block;
            font-size: 12px;
            font-weight: 700;
            margin-bottom: 8px;
        }

        .form-group input,
        .form-group textarea {
            width: 100%;
            border: 1px solid #e6d9cc;
            border-radius: 8px;
            padding: 12px;
            background: #fffefa;
            font-family: inherit;
            font-size: 12px;
            color: #493326;
            outline: none;
            transition: .2s;
        }

        .form-group input:focus,
        .form-group textarea:focus {
            border-color: #a47b5b;
            box-shadow: 0 0 0 3px rgba(164,123,91,.1);
        }

        .form-group textarea {
            resize: vertical;
            min-height: 110px;
        }

        .btn {
            border: none;
            border-radius: 8px;
            padding: 11px 16px;
            font-family: inherit;
            font-size: 12px;
            font-weight: 700;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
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
            gap: 15px;
            margin-bottom: 20px;
        }

        .table-heading h3 {
            margin: 0;
        }

        .table-heading span {
            color: #a18b7a;
            font-size: 11px;
        }

        .search-form {
            display: flex;
            gap: 8px;
            margin-bottom: 18px;
        }

        .search-form input {
            flex: 1;
            min-width: 0;
            border: 1px solid #e6d9cc;
            background: #fffefa;
            padding: 11px 13px;
            border-radius: 8px;
            font-family: inherit;
            font-size: 12px;
            outline: none;
        }

        .table-wrapper {
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 540px;
        }

        th {
            background: #faf6f0;
            color: #a18b7a;
            font-size: 10px;
            letter-spacing: .6px;
            text-transform: uppercase;
            text-align: left;
            padding: 13px;
        }

        td {
            border-bottom: 1px solid #f0e9e1;
            padding: 15px 13px;
            font-size: 12px;
            color: #654c3b;
            vertical-align: middle;
        }

        tbody tr:last-child td {
            border-bottom: none;
        }

        .category-icon {
            width: 36px;
            height: 36px;
            background: #f0e3d7;
            color: #76513c;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 9px;
        }

        .category-name {
            font-weight: 700;
            color: #493326;
        }

        .category-description {
            color: #9b8878;
            font-size: 11px;
            margin-top: 4px;
            max-width: 220px;
        }

        .count-badge {
            display: inline-block;
            background: #f0e7de;
            color: #76513c;
            padding: 6px 10px;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 700;
        }

        .action-buttons {
            display: flex;
            gap: 7px;
        }

        .empty-state {
            text-align: center;
            padding: 40px 15px;
            color: #a18b7a;
            font-size: 12px;
        }

        .empty-state i {
            display: block;
            margin: 0 auto 12px;
        }

        .pagination {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            flex-wrap: wrap;
            margin-top: 20px;
            padding-top: 17px;
            border-top: 1px solid #f0e9e1;
        }

        .pagination-info {
            color: #9b8878;
            font-size: 11px;
        }

        .pagination-links {
            display: flex;
            align-items: center;
            gap: 6px;
            flex-wrap: wrap;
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
            font-family: inherit;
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
            color: #a18b7a;
            padding: 0 3px;
            font-size: 12px;
        }

        @media(max-width: 1150px) {
            .content-grid {
                grid-template-columns: 1fr;
            }
        }

        @media(max-width: 850px) {
            .main-content {
                margin-left: 220px;
                padding: 22px 15px;
            }

            .stats-grid {
                grid-template-columns: 1fr;
            }

            .topbar h1 {
                font-size: 24px;
            }
        }
    </style>
</head>

<body>

<?php include "sidebar.php"; ?>

<main class="main-content">

    <div class="topbar">
        <div>
            <div class="breadcrumb">ADMIN / DATA MASTER / KATEGORI</div>
            <h1>Kategori Alat</h1>
            <p>Kelola pengelompokan alat laboratorium.</p>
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
                <i data-lucide="layers"></i>
            </div>
            <div class="stat-number"><?= $totalKategori ?></div>
            <div class="stat-label">Total Kategori</div>
        </div>

        <div class="stat-card">
            <div class="stat-icon">
                <i data-lucide="package"></i>
            </div>
            <div class="stat-number"><?= $totalAlat ?></div>
            <div class="stat-label">Total Data Alat</div>
        </div>

        <div class="stat-card">
            <div class="stat-icon">
                <i data-lucide="folder-check"></i>
            </div>
            <div class="stat-number"><?= $totalKategoriTerpakai ?></div>
            <div class="stat-label">Kategori Digunakan</div>
        </div>

    </section>

    <section class="content-grid">

        <!-- FORM KATEGORI -->
        <div class="panel">

            <h3>
                <?= $kategoriEdit ? 'Edit Kategori' : 'Tambah Kategori Baru' ?>
            </h3>

            <p class="panel-description">
                <?= $kategoriEdit
                    ? 'Perbarui informasi kategori yang dipilih.'
                    : 'Masukkan informasi untuk membuat kategori alat baru.' ?>
            </p>

            <form method="POST" action="kategori.php">

                <input type="hidden" name="csrf_token"
                       value="<?= e($_SESSION['csrf_token']) ?>">

                <input type="hidden" name="aksi"
                       value="<?= $kategoriEdit ? 'edit' : 'tambah' ?>">

                <?php if ($kategoriEdit): ?>
                    <input type="hidden" name="id_kategori"
                           value="<?= e($kategoriEdit['id_kategori']) ?>">
                <?php endif; ?>

                <div class="form-group">
                    <label>Nama Kategori *</label>
                    <input
                        type="text"
                        name="nama_kategori"
                        maxlength="50"
                        placeholder="Contoh: Alat Ukur"
                        value="<?= e($kategoriEdit['nama_kategori'] ?? '') ?>"
                        required
                    >
                </div>

                <div class="form-group">
                    <label>Deskripsi Kategori</label>
                    <textarea
                        name="deskripsi"
                        maxlength="255"
                        placeholder="Tuliskan deskripsi kategori alat..."
                    ><?= e($kategoriEdit['deskripsi'] ?? '') ?></textarea>
                </div>

                <button type="submit" class="btn btn-primary">
                    <i data-lucide="<?= $kategoriEdit ? 'save' : 'plus-circle' ?>"></i>
                    <?= $kategoriEdit ? 'Simpan Perubahan' : 'Tambah Kategori' ?>
                </button>

                <?php if ($kategoriEdit): ?>
                    <a href="kategori.php" class="btn btn-cancel">
                        Batal Edit
                    </a>
                <?php endif; ?>

            </form>
        </div>

        <!-- TABEL KATEGORI -->
        <div class="panel">

            <div class="table-heading">
                <h3>Daftar Kategori</h3>
                <span><?= $totalKategoriTampil ?> data ditemukan</span>
            </div>

            <form method="GET" class="search-form">
                <input
                    type="text"
                    name="cari"
                    placeholder="Cari nama kategori..."
                    value="<?= e($keyword) ?>"
                >

                <button type="submit" class="btn btn-search">
                    <i data-lucide="search"></i>
                    Cari
                </button>

                <?php if ($keyword !== ''): ?>
                    <a href="kategori.php" class="btn btn-reset">
                        Reset
                    </a>
                <?php endif; ?>
            </form>

            <div class="table-wrapper">
                <table>
                    <thead>
                        <tr>
                            <th>Kategori</th>
                            <th>Jumlah Alat</th>
                            <th>Aksi</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php if (mysqli_num_rows($result) > 0): ?>

                        <?php while ($row = mysqli_fetch_assoc($result)): ?>

                            <tr>
                                <td>
                                    <div style="display:flex;align-items:center;gap:11px;">
                                        <div class="category-icon">
                                            <i data-lucide="folder"></i>
                                        </div>

                                        <div>
                                            <div class="category-name">
                                                <?= e($row['nama_kategori']) ?>
                                            </div>

                                            <div class="category-description">
                                                <?= e($row['deskripsi'] ?: 'Tidak ada deskripsi') ?>
                                            </div>
                                        </div>
                                    </div>
                                </td>

                                <td>
                                    <span class="count-badge">
                                        <?= (int)$row['jumlah_alat'] ?> Alat
                                    </span>
                                </td>

                                <td>
                                    <div class="action-buttons">

                                        <a
                                            href="kategori.php?edit=<?= (int)$row['id_kategori'] ?>"
                                            class="btn btn-edit"
                                            title="Edit kategori"
                                        >
                                            <i data-lucide="pencil"></i>
                                        </a>

                                        <form method="POST" action="kategori.php"
                                              onsubmit="return confirm('Yakin ingin menghapus kategori ini?')">

                                            <input type="hidden" name="csrf_token"
                                                   value="<?= e($_SESSION['csrf_token']) ?>">

                                            <input type="hidden" name="aksi" value="hapus">

                                            <input type="hidden" name="id_kategori"
                                                   value="<?= (int)$row['id_kategori'] ?>">

                                            <button type="submit" class="btn btn-delete"
                                                    title="Hapus kategori">
                                                <i data-lucide="trash-2"></i>
                                            </button>
                                        </form>

                                    </div>
                                </td>
                            </tr>

                        <?php endwhile; ?>

                    <?php else: ?>

                        <tr>
                            <td colspan="3">
                                <div class="empty-state">
                                    <i data-lucide="folder-open"></i>
                                    <strong>Belum ada kategori</strong>
                                    <p>Tambahkan kategori alat melalui formulir di sebelah kiri.</p>
                                </div>
                            </td>
                        </tr>

                    <?php endif; ?>

                    </tbody>
                </table>
            </div>

            <?php if ($totalHalaman > 1): ?>
                <?php
                    $queryPagination = [];
                    if ($keyword !== '') {
                        $queryPagination['cari'] = $keyword;
                    }
                ?>
                <div class="pagination">
                    <div class="pagination-info">
                        Menampilkan
                        <?= $totalKategoriTampil > 0 ? $offset + 1 : 0 ?>
                        -
                        <?= min($offset + $batas, $totalKategoriTampil) ?>
                        dari <?= $totalKategoriTampil ?> kategori
                    </div>

                    <div class="pagination-links">
                        <?php
                            $queryPagination['halaman'] = max(1, $halamanAktif - 1);
                            $urlSebelumnya = 'kategori.php?' . http_build_query($queryPagination);
                        ?>
                        <a href="<?= e($urlSebelumnya) ?>"
                           class="page-link <?= $halamanAktif <= 1 ? 'disabled' : '' ?>"
                           aria-label="Halaman sebelumnya">
                            <i data-lucide="chevron-left"></i>
                        </a>

                        <?php
                            $mulai = max(1, $halamanAktif - 2);
                            $akhir = min($totalHalaman, $halamanAktif + 2);

                            if ($mulai > 1):
                        ?>
                            <?php
                                $queryPagination['halaman'] = 1;
                            ?>
                            <a class="page-link" href="kategori.php?<?= e(http_build_query($queryPagination)) ?>">1</a>
                            <?php if ($mulai > 2): ?>
                                <span class="page-ellipsis">...</span>
                            <?php endif; ?>
                        <?php endif; ?>

                        <?php for ($i = $mulai; $i <= $akhir; $i++): ?>
                            <?php $queryPagination['halaman'] = $i; ?>
                            <a
                                href="kategori.php?<?= e(http_build_query($queryPagination)) ?>"
                                class="page-link <?= $i === $halamanAktif ? 'active' : '' ?>"
                                <?= $i === $halamanAktif ? 'aria-current="page"' : '' ?>
                            >
                                <?= $i ?>
                            </a>
                        <?php endfor; ?>

                        <?php if ($akhir < $totalHalaman): ?>
                            <?php if ($akhir < $totalHalaman - 1): ?>
                                <span class="page-ellipsis">...</span>
                            <?php endif; ?>
                            <?php $queryPagination['halaman'] = $totalHalaman; ?>
                            <a class="page-link" href="kategori.php?<?= e(http_build_query($queryPagination)) ?>">
                                <?= $totalHalaman ?>
                            </a>
                        <?php endif; ?>

                        <?php
                            $queryPagination['halaman'] = min($totalHalaman, $halamanAktif + 1);
                            $urlBerikutnya = 'kategori.php?' . http_build_query($queryPagination);
                        ?>
                        <a href="<?= e($urlBerikutnya) ?>"
                           class="page-link <?= $halamanAktif >= $totalHalaman ? 'disabled' : '' ?>"
                           aria-label="Halaman berikutnya">
                            <i data-lucide="chevron-right"></i>
                        </a>
                    </div>
                </div>
            <?php endif; ?>

        </div>

    </section>

</main>

<script>
    lucide.createIcons();
</script>

</body>
</html>

<?php
mysqli_stmt_close($stmt);
?>
