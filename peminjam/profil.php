
<?php
session_start();

require_once __DIR__ . '/../config/koneksi.php';

// ==========================================
// PROTEKSI HALAMAN PEMINJAM
// ==========================================

if (
    !isset($_SESSION['id_user']) ||
    ($_SESSION['role'] ?? '') !== 'peminjam'
) {
    header("Location: ../auth/login.php");
    exit;
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$idUser = (int) $_SESSION['id_user'];

function e($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function tanggalIndonesia($tanggal): string
{
    if (!$tanggal) {
        return '-';
    }

    $bulan = [
        1 => 'Januari',
        'Februari',
        'Maret',
        'April',
        'Mei',
        'Juni',
        'Juli',
        'Agustus',
        'September',
        'Oktober',
        'November',
        'Desember'
    ];

    $timestamp = strtotime($tanggal);

    return date('d', $timestamp) . ' ' .
        $bulan[(int) date('n', $timestamp)] . ' ' .
        date('Y', $timestamp);
}

// ==========================================
// CSRF TOKEN
// ==========================================

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// ==========================================
// FLASH MESSAGE
// ==========================================

$pesan = $_SESSION['flash_pesan'] ?? '';
$tipePesan = $_SESSION['flash_tipe'] ?? '';

unset($_SESSION['flash_pesan'], $_SESSION['flash_tipe']);

$error = '';

// ==========================================
// AMBIL DATA USER
// ==========================================

try {
    $stmt = $conn->prepare("
        SELECT
            id_user,
            nama_lengkap,
            username,
            role,
            no_telp,
            status,
            created_at
        FROM users
        WHERE id_user = ?
        LIMIT 1
    ");

    $stmt->bind_param("i", $idUser);
    $stmt->execute();

    $result = $stmt->get_result();
    $user = $result->fetch_assoc();

    $stmt->close();

    if (!$user || $user['status'] !== 'aktif') {
        session_unset();
        session_destroy();

        header("Location: ../auth/login.php");
        exit;
    }
} catch (Throwable $e) {
    die("Terjadi kesalahan saat mengambil data profil.");
}

// ==========================================
// PROSES UPDATE PROFIL
// ==========================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $token = $_POST['csrf_token'] ?? '';

        if (
            !is_string($token) ||
            !hash_equals($_SESSION['csrf_token'], $token)
        ) {
            throw new Exception("Permintaan tidak valid. Silakan muat ulang halaman.");
        }

        $namaLengkap = trim($_POST['nama_lengkap'] ?? '');
        $noTelp = trim($_POST['no_telp'] ?? '');

        $passwordLama = $_POST['password_lama'] ?? '';
        $passwordBaru = $_POST['password_baru'] ?? '';
        $konfirmasiPassword = $_POST['konfirmasi_password'] ?? '';

        // Validasi nama
        if ($namaLengkap === '') {
            throw new Exception("Nama lengkap wajib diisi.");
        }

        $panjangNama = function_exists('mb_strlen')
            ? mb_strlen($namaLengkap, 'UTF-8')
            : strlen($namaLengkap);

        if ($panjangNama > 100) {
            throw new Exception("Nama lengkap maksimal 100 karakter.");
        }

        // Validasi nomor telepon
        if ($noTelp !== '') {
            if (!preg_match('/^[0-9+\-\s]+$/', $noTelp)) {
                throw new Exception("Nomor telepon hanya boleh berisi angka, tanda +, dan tanda hubung.");
            }

            $nomorBersih = preg_replace('/[^0-9]/', '', $noTelp);

            if (strlen($nomorBersih) > 15 || strlen($nomorBersih) < 8) {
                throw new Exception("Nomor telepon harus memiliki 8 sampai 15 digit.");
            }

            if (strlen($noTelp) > 15) {
                throw new Exception("Nomor telepon maksimal 15 karakter.");
            }
        }

        // Cek apakah user ingin mengganti password
        $ubahPassword = (
            $passwordLama !== '' ||
            $passwordBaru !== '' ||
            $konfirmasiPassword !== ''
        );

        $passwordHash = null;

        if ($ubahPassword) {
            if ($passwordLama === '') {
                throw new Exception("Masukkan password lama untuk mengganti password.");
            }

            if (!password_verify($passwordLama, $user['password'] ?? '')) {
                // Password diambil ulang secara khusus di bawah.
                $stmtPassword = $conn->prepare("
                    SELECT password
                    FROM users
                    WHERE id_user = ?
                    LIMIT 1
                ");

                $stmtPassword->bind_param("i", $idUser);
                $stmtPassword->execute();

                $dataPassword = $stmtPassword->get_result()->fetch_assoc();
                $stmtPassword->close();

                if (
                    !$dataPassword ||
                    !password_verify($passwordLama, $dataPassword['password'])
                ) {
                    throw new Exception("Password lama yang kamu masukkan salah.");
                }
            }

            if (strlen($passwordBaru) < 8) {
                throw new Exception("Password baru minimal 8 karakter.");
            }

            if ($passwordBaru !== $konfirmasiPassword) {
                throw new Exception("Konfirmasi password baru tidak cocok.");
            }

            $passwordHash = password_hash($passwordBaru, PASSWORD_DEFAULT);
        }

        // ==========================================
        // SIMPAN PERUBAHAN
        // ==========================================

        $conn->begin_transaction();

        if ($ubahPassword) {
            $stmtUpdate = $conn->prepare("
                UPDATE users
                SET
                    nama_lengkap = ?,
                    no_telp = ?,
                    password = ?
                WHERE id_user = ?
            ");

            $stmtUpdate->bind_param(
                "sssi",
                $namaLengkap,
                $noTelp,
                $passwordHash,
                $idUser
            );
        } else {
            $stmtUpdate = $conn->prepare("
                UPDATE users
                SET
                    nama_lengkap = ?,
                    no_telp = ?
                WHERE id_user = ?
            ");

            $stmtUpdate->bind_param(
                "ssi",
                $namaLengkap,
                $noTelp,
                $idUser
            );
        }

        $stmtUpdate->execute();
        $stmtUpdate->close();

        // Catat aktivitas
        $aktivitas = "Memperbarui profil";
        $keterangan = $ubahPassword
            ? "Peminjam memperbarui informasi profil dan mengganti password."
            : "Peminjam memperbarui nama lengkap dan nomor telepon.";

        $stmtLog = $conn->prepare("
            INSERT INTO log_aktivitas
                (id_user, aktivitas, keterangan)
            VALUES (?, ?, ?)
        ");

        $stmtLog->bind_param(
            "iss",
            $idUser,
            $aktivitas,
            $keterangan
        );

        $stmtLog->execute();
        $stmtLog->close();

        $conn->commit();

        // Perbarui session
        $_SESSION['nama_lengkap'] = $namaLengkap;

        // Buat ulang token setelah berhasil
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

        $_SESSION['flash_pesan'] = $ubahPassword
            ? "Profil dan password berhasil diperbarui."
            : "Informasi profil berhasil diperbarui.";

        $_SESSION['flash_tipe'] = "success";

        header("Location: profil.php");
        exit;

    } catch (Throwable $e) {
        if ($conn->errno || $conn->error) {
            try {
                $conn->rollback();
            } catch (Throwable $rollbackError) {
                // Tidak perlu menampilkan detail error database.
            }
        }

        $error = $e instanceof Exception
            ? $e->getMessage()
            : "Terjadi kesalahan saat memperbarui profil.";

        // Ambil ulang data user setelah proses gagal
        $stmt = $conn->prepare("
            SELECT
                id_user,
                nama_lengkap,
                username,
                role,
                no_telp,
                status,
                created_at,
                password
            FROM users
            WHERE id_user = ?
            LIMIT 1
        ");

        $stmt->bind_param("i", $idUser);
        $stmt->execute();

        $user = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    }
}

// ==========================================
// DATA TAMPILAN
// ==========================================

$namaTampilan = $_POST['nama_lengkap'] ?? $user['nama_lengkap'];
$teleponTampilan = $_POST['no_telp'] ?? ($user['no_telp'] ?? '');

$inisial = strtoupper(substr(trim($user['nama_lengkap']), 0, 1));
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Profil Saya | Peminjaman Alat</title>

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
            background: #f5f0e9;
            color: #35251e;
        }

        .main-content {
            margin-left: 260px;
            min-height: 100vh;
            padding: 38px 42px;
        }

        .page-header {
            margin-bottom: 28px;
        }

        .page-header h1 {
            font-family: 'Playfair Display', serif;
            font-size: 30px;
            margin-bottom: 7px;
        }

        .page-header p {
            color: #927f71;
            font-size: 13px;
        }

        .alert {
            padding: 14px 17px;
            border-radius: 12px;
            margin-bottom: 22px;
            display: flex;
            align-items: center;
            gap: 10px;
            font-size: 13px;
            font-weight: 600;
        }

        .alert.success {
            color: #276443;
            background: #e7f4eb;
            border: 1px solid #c8e7d1;
        }

        .alert.error {
            color: #a33d35;
            background: #fff0ed;
            border: 1px solid #f2d0ca;
        }

        .profile-layout {
            display: grid;
            grid-template-columns: 300px minmax(0, 1fr);
            gap: 24px;
            align-items: start;
        }

        .profile-card,
        .form-card,
        .info-card {
            background: #fffdf9;
            border: 1px solid #e9dfd4;
            border-radius: 18px;
            box-shadow: 0 5px 18px rgba(53, 37, 30, 0.035);
        }

        .profile-card {
            padding: 30px 24px;
            text-align: center;
        }

        .avatar {
            width: 92px;
            height: 92px;
            margin: 0 auto 17px;
            border-radius: 50%;
            background: #76513c;
            color: #fff8f0;
            display: flex;
            align-items: center;
            justify-content: center;
            font-family: 'Playfair Display', serif;
            font-size: 36px;
            font-weight: 700;
            border: 5px solid #f0e5d9;
        }

        .profile-card h2 {
            font-size: 19px;
            margin-bottom: 5px;
            overflow-wrap: anywhere;
        }

        .username {
            font-size: 13px;
            color: #a18d7d;
            margin-bottom: 16px;
        }

        .role-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 7px 13px;
            border-radius: 20px;
            background: #f2e9df;
            color: #76513c;
            font-size: 11px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: .5px;
        }

        .profile-divider {
            height: 1px;
            background: #eee5dc;
            margin: 24px 0;
        }

        .profile-detail {
            display: flex;
            justify-content: space-between;
            gap: 12px;
            text-align: left;
            margin-bottom: 16px;
            font-size: 12px;
        }

        .profile-detail:last-child {
            margin-bottom: 0;
        }

        .profile-detail span:first-child {
            color: #a18d7d;
        }

        .profile-detail span:last-child {
            font-weight: 700;
            text-align: right;
            overflow-wrap: anywhere;
        }

        .status-active {
            color: #318154;
        }

        .right-column {
            display: flex;
            flex-direction: column;
            gap: 22px;
        }

        .form-card {
            padding: 27px;
        }

        .card-heading {
            display: flex;
            align-items: center;
            gap: 12px;
            margin-bottom: 24px;
        }

        .heading-icon {
            width: 42px;
            height: 42px;
            border-radius: 12px;
            background: #f1e7dc;
            color: #76513c;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .card-heading h3 {
            font-size: 16px;
            margin-bottom: 4px;
        }

        .card-heading p {
            color: #a18d7d;
            font-size: 11px;
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 18px;
        }

        .form-group {
            display: flex;
            flex-direction: column;
            gap: 8px;
        }

        .form-group.full {
            grid-column: 1 / -1;
        }

        .form-group label {
            font-size: 12px;
            font-weight: 700;
            color: #594438;
        }

        .form-group input {
            width: 100%;
            height: 46px;
            border: 1px solid #e6dacf;
            border-radius: 10px;
            background: #fff;
            padding: 0 13px;
            outline: none;
            font-family: inherit;
            font-size: 13px;
            color: #35251e;
            transition: .2s;
        }

        .form-group input:focus {
            border-color: #987052;
            box-shadow: 0 0 0 3px rgba(152, 112, 82, .10);
        }

        .form-group input[readonly] {
            background: #f5f0e9;
            color: #a18d7d;
            cursor: not-allowed;
        }

        .input-note {
            font-size: 10px;
            color: #a18d7d;
            line-height: 1.5;
        }

        .password-section {
            margin-top: 26px;
            padding-top: 24px;
            border-top: 1px solid #eee5dc;
        }

        .password-title {
            font-size: 13px;
            font-weight: 800;
            margin-bottom: 6px;
        }

        .password-description {
            font-size: 11px;
            color: #a18d7d;
            margin-bottom: 18px;
        }

        .password-wrapper {
            position: relative;
        }

        .password-wrapper input {
            padding-right: 43px;
        }

        .toggle-password {
            position: absolute;
            right: 12px;
            top: 50%;
            transform: translateY(-50%);
            border: none;
            background: transparent;
            color: #927f71;
            cursor: pointer;
            display: flex;
            align-items: center;
        }

        .form-actions {
            display: flex;
            justify-content: flex-end;
            margin-top: 25px;
        }

        .btn-save {
            border: none;
            background: #76513c;
            color: white;
            padding: 13px 22px;
            border-radius: 10px;
            font-family: inherit;
            font-size: 12px;
            font-weight: 700;
            display: inline-flex;
            align-items: center;
            gap: 9px;
            cursor: pointer;
            transition: .2s;
        }

        .btn-save:hover {
            background: #54392b;
            transform: translateY(-1px);
        }

        .info-card {
            padding: 18px 20px;
            display: flex;
            align-items: flex-start;
            gap: 12px;
            background: #f1e9df;
            border-color: #e5d8c9;
        }

        .info-card i {
            color: #76513c;
            flex-shrink: 0;
        }

        .info-card h4 {
            font-size: 12px;
            margin-bottom: 5px;
        }

        .info-card p {
            font-size: 11px;
            color: #927f71;
            line-height: 1.7;
        }

        @media (max-width: 1100px) {
            .profile-layout {
                grid-template-columns: 250px minmax(0, 1fr);
            }

            .main-content {
                padding: 30px 25px;
            }
        }

        @media (max-width: 850px) {
            .main-content {
                margin-left: 220px;
            }

            .profile-layout {
                grid-template-columns: 1fr;
            }

            .profile-card {
                display: grid;
                grid-template-columns: auto 1fr;
                align-items: center;
                text-align: left;
                gap: 0 20px;
            }

            .avatar {
                grid-row: span 2;
                margin: 0;
            }

            .profile-card h2 {
                align-self: end;
            }

            .profile-card .username {
                margin-bottom: 0;
            }

            .profile-card .role-badge,
            .profile-divider,
            .profile-detail {
                display: none;
            }
        }

        @media (max-width: 600px) {
            .main-content {
                margin-left: 0;
                padding: 25px 16px;
            }

            .page-header h1 {
                font-size: 25px;
            }

            .form-card {
                padding: 20px 16px;
            }

            .form-grid {
                grid-template-columns: 1fr;
            }

            .form-group.full {
                grid-column: auto;
            }

            .profile-card {
                padding: 20px;
            }

            .avatar {
                width: 70px;
                height: 70px;
                font-size: 28px;
            }

            .form-actions {
                justify-content: stretch;
            }

            .btn-save {
                width: 100%;
                justify-content: center;
            }
        }
    </style>
</head>

<body>

<?php require_once __DIR__ . '/sidebar.php'; ?>

<main class="main-content">

    <div class="page-header">
        <h1>Profil Saya</h1>
        <p>Kelola informasi akun dan keamanan password kamu.</p>
    </div>

    <?php if ($pesan): ?>
        <div class="alert success">
            <i data-lucide="check-circle" size="18"></i>
            <?= e($pesan) ?>
        </div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="alert error">
            <i data-lucide="alert-circle" size="18"></i>
            <?= e($error) ?>
        </div>
    <?php endif; ?>

    <div class="profile-layout">

        <!-- ==================================
             KARTU IDENTITAS
        =================================== -->

        <section class="profile-card">

            <div class="avatar">
                <?= e($inisial) ?>
            </div>

            <div>
                <h2><?= e($user['nama_lengkap']) ?></h2>
                <p class="username">@<?= e($user['username']) ?></p>

                <span class="role-badge">
                    <i data-lucide="user-round" size="13"></i>
                    Peminjam
                </span>
            </div>

            <div class="profile-divider"></div>

            <div class="profile-detail">
                <span>Status Akun</span>
                <span class="status-active">
                    <i data-lucide="check-circle" size="12"></i>
                    Aktif
                </span>
            </div>

            <div class="profile-detail">
                <span>Bergabung</span>
                <span>
                    <?= e(tanggalIndonesia($user['created_at'])) ?>
                </span>
            </div>

            <div class="profile-detail">
                <span>ID Pengguna</span>
                <span>#<?= e($user['id_user']) ?></span>
            </div>

        </section>

        <!-- ==================================
             FORM PROFIL DAN PASSWORD
        =================================== -->

        <div class="right-column">

            <form action="profil.php" method="POST" autocomplete="off">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= e($_SESSION['csrf_token']) ?>"
                >

                <section class="form-card">

                    <div class="card-heading">
                        <div class="heading-icon">
                            <i data-lucide="user-round-pen" size="20"></i>
                        </div>

                        <div>
                            <h3>Informasi Pribadi</h3>
                            <p>Perbarui informasi dasar akun kamu.</p>
                        </div>
                    </div>

                    <div class="form-grid">

                        <div class="form-group">
                            <label>Nama Lengkap</label>
                            <input
                                type="text"
                                name="nama_lengkap"
                                value="<?= e($namaTampilan) ?>"
                                placeholder="Masukkan nama lengkap"
                                maxlength="100"
                                required
                            >
                        </div>

                        <div class="form-group">
                            <label>Username</label>
                            <input
                                type="text"
                                value="<?= e($user['username']) ?>"
                                readonly
                            >
                            <span class="input-note">
                                Username tidak dapat diubah.
                            </span>
                        </div>

                        <div class="form-group">
                            <label>Nomor Telepon</label>
                            <input
                                type="text"
                                name="no_telp"
                                value="<?= e($teleponTampilan) ?>"
                                placeholder="Contoh: 081234567890"
                                maxlength="15"
                            >
                        </div>

                        <div class="form-group">
                            <label>Role Akun</label>
                            <input
                                type="text"
                                value="Peminjam"
                                readonly
                            >
                        </div>

                    </div>

                    <div class="password-section">

                        <div class="password-title">
                            Ganti Password
                        </div>

                        <p class="password-description">
                            Kosongkan seluruh kolom password jika tidak ingin menggantinya.
                        </p>

                        <div class="form-grid">

                            <div class="form-group full">
                                <label>Password Lama</label>

                                <div class="password-wrapper">
                                    <input
                                        type="password"
                                        name="password_lama"
                                        id="passwordLama"
                                        placeholder="Masukkan password saat ini"
                                        autocomplete="current-password"
                                    >

                                    <button
                                        type="button"
                                        class="toggle-password"
                                        onclick="togglePassword('passwordLama', this)"
                                        aria-label="Tampilkan password"
                                    >
                                        <i data-lucide="eye" size="17"></i>
                                    </button>
                                </div>
                            </div>

                            <div class="form-group">
                                <label>Password Baru</label>

                                <div class="password-wrapper">
                                    <input
                                        type="password"
                                        name="password_baru"
                                        id="passwordBaru"
                                        placeholder="Minimal 8 karakter"
                                        autocomplete="new-password"
                                    >

                                    <button
                                        type="button"
                                        class="toggle-password"
                                        onclick="togglePassword('passwordBaru', this)"
                                        aria-label="Tampilkan password"
                                    >
                                        <i data-lucide="eye" size="17"></i>
                                    </button>
                                </div>
                            </div>

                            <div class="form-group">
                                <label>Konfirmasi Password Baru</label>

                                <div class="password-wrapper">
                                    <input
                                        type="password"
                                        name="konfirmasi_password"
                                        id="konfirmasiPassword"
                                        placeholder="Ulangi password baru"
                                        autocomplete="new-password"
                                    >

                                    <button
                                        type="button"
                                        class="toggle-password"
                                        onclick="togglePassword('konfirmasiPassword', this)"
                                        aria-label="Tampilkan password"
                                    >
                                        <i data-lucide="eye" size="17"></i>
                                    </button>
                                </div>
                            </div>

                        </div>

                    </div>

                    <div class="form-actions">
                        <button type="submit" class="btn-save">
                            <i data-lucide="save" size="17"></i>
                            Simpan Perubahan
                        </button>
                    </div>

                </section>

            </form>

            <div class="info-card">
                <i data-lucide="shield-check" size="20"></i>

                <div>
                    <h4>Keamanan Akun</h4>
                    <p>
                        Jangan membagikan password kepada orang lain.
                        Role dan status akun hanya dapat dikelola oleh Admin.
                        Gunakan password minimal 8 karakter agar akun lebih aman.
                    </p>
                </div>
            </div>

        </div>

    </div>

</main>

<script>
    lucide.createIcons();

    function togglePassword(inputId, button) {
        const input = document.getElementById(inputId);
        const icon = button.querySelector('i');

        if (input.type === 'password') {
            input.type = 'text';
            icon.setAttribute('data-lucide', 'eye-off');
        } else {
            input.type = 'password';
            icon.setAttribute('data-lucide', 'eye');
        }

        lucide.createIcons();
    }
</script>

</body>
</html>
