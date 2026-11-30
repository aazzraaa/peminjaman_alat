
<?php
session_start();

require_once __DIR__ . '/../config/koneksi.php';

// Proteksi khusus admin
if (
    !isset($_SESSION['id_user']) ||
    $_SESSION['role'] !== 'admin'
) {
    header("Location: ../auth/login.php");
    exit;
}

function e($value)
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

// CSRF
if (empty($_SESSION['csrf_users'])) {
    $_SESSION['csrf_users'] = bin2hex(random_bytes(32));
}

$pesan = '';
$jenisPesan = 'success';

// Proses tindakan
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $token = $_POST['csrf_token'] ?? '';

    if (!hash_equals($_SESSION['csrf_users'], $token)) {
        $pesan = 'Permintaan tidak valid. Silakan muat ulang halaman.';
        $jenisPesan = 'error';

    } else {

        $aksi = $_POST['aksi'] ?? '';
        $idUser = filter_input(INPUT_POST, 'id_user', FILTER_VALIDATE_INT);

        if (!$idUser || $idUser <= 0) {
            $pesan = 'ID pengguna tidak valid.';
            $jenisPesan = 'error';

        } else {

            // Ambil data target
            $stmt = mysqli_prepare(
                $conn,
                "SELECT id_user, nama_lengkap, role, status
                 FROM users WHERE id_user = ? LIMIT 1"
            );

            mysqli_stmt_bind_param($stmt, "i", $idUser);
            mysqli_stmt_execute($stmt);
            $target = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
            mysqli_stmt_close($stmt);

            if (!$target) {
                $pesan = 'Pengguna tidak ditemukan.';
                $jenisPesan = 'error';

            } elseif ((int)$target['id_user'] === (int)$_SESSION['id_user']) {
                $pesan = 'Kamu tidak dapat mengubah akun sendiri melalui menu ini.';
                $jenisPesan = 'error';

            } else {

                // Setujui petugas
                if ($aksi === 'setujui' && $target['role'] === 'petugas') {

                    $stmt = mysqli_prepare(
                        $conn,
                        "UPDATE users SET status = 'aktif'
                         WHERE id_user = ? AND role = 'petugas'
                         AND status = 'menunggu'"
                    );

                    mysqli_stmt_bind_param($stmt, "i", $idUser);
                    mysqli_stmt_execute($stmt);

                    if (mysqli_stmt_affected_rows($stmt) > 0) {
                        $pesan = 'Pendaftaran petugas berhasil disetujui.';
                    } else {
                        $pesan = 'Petugas tidak dalam status menunggu verifikasi.';
                        $jenisPesan = 'error';
                    }

                    mysqli_stmt_close($stmt);

                // Tolak petugas
                } elseif ($aksi === 'tolak' && $target['role'] === 'petugas') {

                    $stmt = mysqli_prepare(
                        $conn,
                        "UPDATE users SET status = 'ditolak'
                         WHERE id_user = ? AND role = 'petugas'
                         AND status = 'menunggu'"
                    );

                    mysqli_stmt_bind_param($stmt, "i", $idUser);
                    mysqli_stmt_execute($stmt);

                    if (mysqli_stmt_affected_rows($stmt) > 0) {
                        $pesan = 'Pendaftaran petugas telah ditolak.';
                    } else {
                        $pesan = 'Petugas tidak dalam status menunggu verifikasi.';
                        $jenisPesan = 'error';
                    }

                    mysqli_stmt_close($stmt);

                // Aktifkan akun nonaktif
                } elseif ($aksi === 'aktifkan') {

                    $stmt = mysqli_prepare(
                        $conn,
                        "UPDATE users SET status = 'aktif'
                         WHERE id_user = ? AND status = 'nonaktif'"
                    );

                    mysqli_stmt_bind_param($stmt, "i", $idUser);
                    mysqli_stmt_execute($stmt);

                    $pesan = mysqli_stmt_affected_rows($stmt) > 0
                        ? 'Akun berhasil diaktifkan.'
                        : 'Akun tidak dapat diaktifkan.';

                    if (mysqli_stmt_affected_rows($stmt) <= 0) {
                        $jenisPesan = 'error';
                    }

                    mysqli_stmt_close($stmt);

                // Nonaktifkan akun aktif
                } elseif ($aksi === 'nonaktifkan') {

                    $stmt = mysqli_prepare(
                        $conn,
                        "UPDATE users SET status = 'nonaktif'
                         WHERE id_user = ? AND status = 'aktif'"
                    );

                    mysqli_stmt_bind_param($stmt, "i", $idUser);
                    mysqli_stmt_execute($stmt);

                    $pesan = mysqli_stmt_affected_rows($stmt) > 0
                        ? 'Akun berhasil dinonaktifkan.'
                        : 'Akun tidak dapat dinonaktifkan.';

                    if (mysqli_stmt_affected_rows($stmt) <= 0) {
                        $jenisPesan = 'error';
                    }

                    mysqli_stmt_close($stmt);

                // Hapus akun
                } elseif ($aksi === 'hapus') {

                    // Akun admin tidak boleh dihapus melalui menu ini.
                    if ($target['role'] === 'admin') {
                        $pesan = 'Akun admin tidak dapat dihapus dari menu ini.';
                        $jenisPesan = 'error';

                    } else {

                        $stmt = mysqli_prepare(
                            $conn,
                            "DELETE FROM users WHERE id_user = ?"
                        );

                        mysqli_stmt_bind_param($stmt, "i", $idUser);
                        mysqli_stmt_execute($stmt);

                        if (mysqli_stmt_affected_rows($stmt) > 0) {
                            $pesan = 'Akun pengguna berhasil dihapus.';
                        } else {
                            $pesan = 'Akun gagal dihapus. Periksa apakah akun masih memiliki transaksi.';
                            $jenisPesan = 'error';
                        }

                        mysqli_stmt_close($stmt);
                    }

                } else {
                    $pesan = 'Tindakan tidak dikenali.';
                    $jenisPesan = 'error';
                }
            }
        }
    }

    // PRG: mencegah pengiriman ulang formulir saat refresh
    $_SESSION['flash_users'] = [
        'pesan' => $pesan,
        'jenis' => $jenisPesan
    ];

    $tabRedirect = $_POST['tab'] ?? 'semua';
    $tabRedirect = in_array(
        $tabRedirect,
        ['semua', 'menunggu', 'petugas', 'peminjam'],
        true
    ) ? $tabRedirect : 'semua';

    header("Location: users.php?tab=" . urlencode($tabRedirect));
    exit;
}

// Pesan setelah redirect
if (isset($_SESSION['flash_users'])) {
    $pesan = $_SESSION['flash_users']['pesan'];
    $jenisPesan = $_SESSION['flash_users']['jenis'];
    unset($_SESSION['flash_users']);
}

// Filter
$tab = $_GET['tab'] ?? 'semua';

$tabValid = ['semua', 'menunggu', 'petugas', 'peminjam'];

if (!in_array($tab, $tabValid, true)) {
    $tab = 'semua';
}

$cari = trim($_GET['cari'] ?? '');

// Statistik
$statistik = [
    'semua' => 0,
    'admin' => 0,
    'petugas' => 0,
    'peminjam' => 0,
    'menunggu' => 0,
];

$queryStat = mysqli_query(
    $conn,
    "SELECT
        COUNT(*) AS semua,
        SUM(role = 'admin') AS admin,
        SUM(role = 'petugas') AS petugas,
        SUM(role = 'peminjam') AS peminjam,
        SUM(role = 'petugas' AND status = 'menunggu') AS menunggu
     FROM users"
);

if ($queryStat) {
    $statistik = array_merge(
        $statistik,
        mysqli_fetch_assoc($queryStat)
    );
}

// Query pengguna
$sql = "SELECT id_user, nama_lengkap, username, role, no_telp, status, created_at
        FROM users";

$conditions = [];
$params = [];
$types = '';

if ($tab === 'menunggu') {
    $conditions[] = "role = 'petugas' AND status = 'menunggu'";

} elseif ($tab === 'petugas') {
    $conditions[] = "role = 'petugas'";

} elseif ($tab === 'peminjam') {
    $conditions[] = "role = 'peminjam'";
}

if ($cari !== '') {
    $conditions[] = "(nama_lengkap LIKE ? OR username LIKE ?)";
    $keyword = '%' . $cari . '%';
    $params[] = $keyword;
    $params[] = $keyword;
    $types .= 'ss';
}

if (!empty($conditions)) {
    $sql .= " WHERE " . implode(" AND ", $conditions);
}

$sql .= " ORDER BY
          CASE
            WHEN status = 'menunggu' THEN 0
            WHEN status = 'aktif' THEN 1
            ELSE 2
          END,
          id_user DESC";

$stmt = mysqli_prepare($conn, $sql);

if (!empty($params)) {
    mysqli_stmt_bind_param($stmt, $types, ...$params);
}

mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);

$users = mysqli_fetch_all($result, MYSQLI_ASSOC);
mysqli_stmt_close($stmt);

?>

<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Data Pengguna | Laboratory</title>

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
            margin-bottom: 27px;
            flex-wrap: wrap;
            gap: 15px;
        }

        .page-header h1 {
            font-family: 'Playfair Display', serif;
            font-size: 28px;
            margin: 0 0 7px;
        }

        .page-header p {
            color: #927b69;
            font-size: 13px;
            margin: 0;
        }

        .stats {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 15px;
            margin-bottom: 23px;
        }

        .stat-card {
            background: #fffdf9;
            border: 1px solid #eee3d8;
            border-radius: 13px;
            padding: 19px;
        }

        .stat-top {
            display: flex;
            justify-content: space-between;
            align-items: center;
            color: #927b69;
            font-size: 11px;
            font-weight: 700;
        }

        .stat-icon {
            width: 36px;
            height: 36px;
            border-radius: 10px;
            background: #f0e5d9;
            color: #76513c;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .stat-icon i {
            width: 18px;
            height: 18px;
        }

        .stat-number {
            font-size: 26px;
            font-weight: 800;
            margin-top: 13px;
        }

        .content-card {
            background: #fffdf9;
            border: 1px solid #eee3d8;
            border-radius: 15px;
            padding: 22px;
            box-shadow: 0 5px 20px rgba(70, 45, 30, .04);
        }

        .tabs {
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
            margin-bottom: 20px;
        }

        .tab {
            padding: 10px 15px;
            text-decoration: none;
            border-radius: 8px;
            background: #f5eee6;
            color: #76513c;
            font-size: 12px;
            font-weight: 700;
        }

        .tab.active {
            background: #76513c;
            color: white;
        }

        .tab .count {
            margin-left: 5px;
            opacity: .8;
        }

        .toolbar {
            display: flex;
            justify-content: space-between;
            gap: 12px;
            margin-bottom: 18px;
            flex-wrap: wrap;
        }

        .search-form {
            display: flex;
            gap: 8px;
            flex: 1;
            max-width: 440px;
        }

        .search-form input {
            flex: 1;
            min-width: 120px;
            padding: 11px 13px;
            border: 1px solid #e7dace;
            background: #fffdf9;
            border-radius: 8px;
            outline: none;
            font-family: inherit;
            font-size: 12px;
        }

        .search-form input:focus {
            border-color: #a77a56;
        }

        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 7px;
            border: none;
            border-radius: 8px;
            padding: 10px 13px;
            text-decoration: none;
            cursor: pointer;
            font-family: inherit;
            font-size: 11px;
            font-weight: 700;
            transition: .2s;
            white-space: nowrap;
        }

        .btn i {
            width: 15px;
            height: 15px;
        }

        .btn-primary {
            background: #76513c;
            color: white;
        }

        .btn-primary:hover {
            background: #543727;
        }

        .btn-success {
            background: #e1f2e5;
            color: #347448;
        }

        .btn-danger {
            background: #fce4e1;
            color: #a33d35;
        }

        .btn-warning {
            background: #fff0d4;
            color: #94621e;
        }

        .table-wrapper {
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 850px;
        }

        th {
            padding: 14px 12px;
            text-align: left;
            background: #f5eee6;
            color: #76513c;
            font-size: 10px;
            letter-spacing: .6px;
            text-transform: uppercase;
        }

        td {
            padding: 14px 12px;
            border-bottom: 1px solid #f0e8df;
            font-size: 12px;
            vertical-align: middle;
        }

        .user-name {
            font-weight: 700;
            color: #493326;
        }

        .user-sub {
            font-size: 10px;
            color: #a18b78;
            margin-top: 4px;
        }

        .badge {
            display: inline-block;
            padding: 6px 10px;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 700;
            text-transform: capitalize;
        }

        .badge-admin {
            background: #eee4fa;
            color: #7952a0;
        }

        .badge-petugas {
            background: #e5eaf8;
            color: #435c9b;
        }

        .badge-peminjam {
            background: #f0e5d9;
            color: #76513c;
        }

        .badge-aktif {
            background: #e1f2e5;
            color: #347448;
        }

        .badge-menunggu {
            background: #fff0d4;
            color: #94621e;
        }

        .badge-nonaktif,
        .badge-ditolak {
            background: #fce4e1;
            color: #a33d35;
        }

        .action-group {
            display: flex;
            gap: 6px;
            flex-wrap: wrap;
        }

        .alert {
            padding: 13px 16px;
            border-radius: 9px;
            margin-bottom: 18px;
            font-size: 12px;
            font-weight: 600;
        }

        .alert.success {
            background: #e1f2e5;
            color: #347448;
        }

        .alert.error {
            background: #fce4e1;
            color: #a33d35;
        }

        .empty {
            padding: 40px 15px;
            text-align: center;
            color: #927b69;
            font-size: 13px;
        }

        .empty i {
            width: 30px;
            height: 30px;
            margin-bottom: 10px;
        }

        .section-heading {
            font-size: 14px;
            font-weight: 800;
            margin: 0 0 5px;
        }

        .section-description {
            font-size: 11px;
            color: #927b69;
            margin: 0 0 20px;
        }

        @media(max-width: 1100px) {
            .stats {
                grid-template-columns: repeat(2, 1fr);
            }
        }

        @media(max-width: 768px) {
            .main-content {
                margin-left: 220px;
                padding: 20px 14px;
            }

            .stats {
                grid-template-columns: 1fr 1fr;
            }
        }
    </style>
</head>

<body>

<?php include __DIR__ . '/sidebar.php'; ?>

<main class="main-content">

    <div class="page-header">
        <div>
            <h1>Data Pengguna</h1>
            <p>Kelola akun admin, petugas, dan peminjam laboratorium.</p>
        </div>
    </div>

    <?php if ($pesan !== ''): ?>
        <div class="alert <?= e($jenisPesan) ?>">
            <?= e($pesan) ?>
        </div>
    <?php endif; ?>


    <!-- STATISTIK -->

    <div class="stats">

        <div class="stat-card">
            <div class="stat-top">
                TOTAL PENGGUNA
                <div class="stat-icon"><i data-lucide="users"></i></div>
            </div>
            <div class="stat-number"><?= (int)$statistik['semua'] ?></div>
        </div>

        <div class="stat-card">
            <div class="stat-top">
                TOTAL PETUGAS
                <div class="stat-icon"><i data-lucide="user-check"></i></div>
            </div>
            <div class="stat-number"><?= (int)$statistik['petugas'] ?></div>
        </div>

        <div class="stat-card">
            <div class="stat-top">
                TOTAL PEMINJAM
                <div class="stat-icon"><i data-lucide="graduation-cap"></i></div>
            </div>
            <div class="stat-number"><?= (int)$statistik['peminjam'] ?></div>
        </div>

        <div class="stat-card">
            <div class="stat-top">
                MENUNGGU VERIFIKASI
                <div class="stat-icon"><i data-lucide="clock"></i></div>
            </div>
            <div class="stat-number"><?= (int)$statistik['menunggu'] ?></div>
        </div>

    </div>


    <!-- DAFTAR PENGGUNA -->

    <div class="content-card">

        <h3 class="section-heading">Daftar Pengguna</h3>

        <p class="section-description">
            Periksa akun pengguna dan kelola status pendaftaran petugas.
        </p>


        <!-- TAB -->

        <div class="tabs">

            <a href="users.php?tab=semua"
               class="tab <?= $tab === 'semua' ? 'active' : '' ?>">
                Semua Pengguna
                <span class="count"><?= (int)$statistik['semua'] ?></span>
            </a>

            <a href="users.php?tab=menunggu"
               class="tab <?= $tab === 'menunggu' ? 'active' : '' ?>">
                Menunggu Verifikasi
                <span class="count"><?= (int)$statistik['menunggu'] ?></span>
            </a>

            <a href="users.php?tab=petugas"
               class="tab <?= $tab === 'petugas' ? 'active' : '' ?>">
                Petugas
            </a>

            <a href="users.php?tab=peminjam"
               class="tab <?= $tab === 'peminjam' ? 'active' : '' ?>">
                Peminjam
            </a>

        </div>


        <!-- PENCARIAN -->

        <div class="toolbar">

            <form method="GET" class="search-form">

                <input type="hidden" name="tab" value="<?= e($tab) ?>">

                <input
                    type="text"
                    name="cari"
                    placeholder="Cari nama atau username..."
                    value="<?= e($cari) ?>"
                >

                <button type="submit" class="btn btn-primary">
                    <i data-lucide="search"></i>
                    Cari
                </button>

            </form>

        </div>


        <!-- TABEL -->

        <div class="table-wrapper">

            <table>

                <thead>
                    <tr>
                        <th>No.</th>
                        <th>Pengguna</th>
                        <th>Username</th>
                        <th>No. Telepon</th>
                        <th>Role</th>
                        <th>Status</th>
                        <th>Tanggal Daftar</th>
                        <th>Aksi</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (!empty($users)): ?>

                    <?php $no = 1; ?>

                    <?php foreach ($users as $user): ?>

                        <tr>

                            <td><?= $no++ ?></td>

                            <td>
                                <div class="user-name">
                                    <?= e($user['nama_lengkap']) ?>
                                </div>

                                <div class="user-sub">
                                    ID: <?= (int)$user['id_user'] ?>
                                </div>
                            </td>

                            <td><?= e($user['username']) ?></td>

                            <td><?= e($user['no_telp'] ?: '-') ?></td>

                            <td>
                                <span class="badge badge-<?= e($user['role']) ?>">
                                    <?= e($user['role']) ?>
                                </span>
                            </td>

                            <td>
                                <span class="badge badge-<?= e($user['status']) ?>">
                                    <?= e($user['status']) ?>
                                </span>
                            </td>

                            <td>
                                <?= e(date('d-m-Y', strtotime($user['created_at']))) ?>
                            </td>

                            <td>

                                <div class="action-group">

                                    <?php if (
                                        $user['role'] === 'petugas' &&
                                        $user['status'] === 'menunggu'
                                    ): ?>

                                        <form method="POST"
                                              onsubmit="return confirm('Setujui pendaftaran petugas ini?')">

                                            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_users']) ?>">
                                            <input type="hidden" name="id_user" value="<?= (int)$user['id_user'] ?>">
                                            <input type="hidden" name="aksi" value="setujui">
                                            <input type="hidden" name="tab" value="<?= e($tab) ?>">

                                            <button type="submit" class="btn btn-success">
                                                <i data-lucide="check"></i>
                                                Setujui
                                            </button>

                                        </form>


                                        <form method="POST"
                                              onsubmit="return confirm('Tolak pendaftaran petugas ini?')">

                                            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_users']) ?>">
                                            <input type="hidden" name="id_user" value="<?= (int)$user['id_user'] ?>">
                                            <input type="hidden" name="aksi" value="tolak">
                                            <input type="hidden" name="tab" value="<?= e($tab) ?>">

                                            <button type="submit" class="btn btn-danger">
                                                <i data-lucide="x"></i>
                                                Tolak
                                            </button>

                                        </form>

                                    <?php elseif ($user['status'] === 'aktif'): ?>

                                        <form method="POST"
                                              onsubmit="return confirm('Nonaktifkan akun ini?')">

                                            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_users']) ?>">
                                            <input type="hidden" name="id_user" value="<?= (int)$user['id_user'] ?>">
                                            <input type="hidden" name="aksi" value="nonaktifkan">
                                            <input type="hidden" name="tab" value="<?= e($tab) ?>">

                                            <button type="submit" class="btn btn-warning">
                                                <i data-lucide="ban"></i>
                                                Nonaktifkan
                                            </button>

                                        </form>

                                    <?php elseif ($user['status'] === 'nonaktif'): ?>

                                        <form method="POST"
                                              onsubmit="return confirm('Aktifkan kembali akun ini?')">

                                            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_users']) ?>">
                                            <input type="hidden" name="id_user" value="<?= (int)$user['id_user'] ?>">
                                            <input type="hidden" name="aksi" value="aktifkan">
                                            <input type="hidden" name="tab" value="<?= e($tab) ?>">

                                            <button type="submit" class="btn btn-success">
                                                <i data-lucide="check-circle"></i>
                                                Aktifkan
                                            </button>

                                        </form>

                                    <?php endif; ?>


                                    <?php if ($user['role'] !== 'admin'): ?>

                                        <form method="POST"
                                              onsubmit="return confirm('PERINGATAN: Hapus akun ini secara permanen?')">

                                            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_users']) ?>">
                                            <input type="hidden" name="id_user" value="<?= (int)$user['id_user'] ?>">
                                            <input type="hidden" name="aksi" value="hapus">
                                            <input type="hidden" name="tab" value="<?= e($tab) ?>">

                                            <button type="submit" class="btn btn-danger">
                                                <i data-lucide="trash-2"></i>
                                                Hapus
                                            </button>

                                        </form>

                                    <?php endif; ?>

                                </div>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php else: ?>

                    <tr>
                        <td colspan="8">
                            <div class="empty">
                                <i data-lucide="users"></i>
                                <br>
                                Tidak ada pengguna yang ditemukan.
                            </div>
                        </td>
                    </tr>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

    </div>

</main>

<script>
    if (typeof lucide !== 'undefined') {
        lucide.createIcons();
    }
</script>

</body>
</html>
