<?php
session_start();
require_once __DIR__ . '/../config/koneksi.php';

// Proteksi khusus admin
if (!isset($_SESSION['id_user']) || ($_SESSION['role'] ?? '') !== 'admin') {
    header("Location: ../auth/login.php");
    exit;
}

function e($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

if (empty($_SESSION['csrf_edit_user'])) {
    $_SESSION['csrf_edit_user'] = bin2hex(random_bytes(32));
}

$idUser = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$idUser || $idUser <= 0) {
    header("Location: users.php");
    exit;
}

$tab = $_GET['tab'] ?? $_POST['tab'] ?? 'semua';
if (!in_array($tab, ['semua', 'menunggu', 'petugas', 'peminjam'], true)) $tab = 'semua';

// Ambil pengguna yang akan diedit
$stmt = mysqli_prepare($conn, "SELECT id_user, nama_lengkap, username, role, status FROM users WHERE id_user = ? LIMIT 1");
mysqli_stmt_bind_param($stmt, "i", $idUser);
mysqli_stmt_execute($stmt);
$user = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
mysqli_stmt_close($stmt);

if (!$user) {
    header("Location: users.php?tab=" . urlencode($tab));
    exit;
}

// Mencegah admin mengubah akun yang sedang digunakan
if ((int)$user['id_user'] === (int)$_SESSION['id_user']) {
    $_SESSION['flash_users'] = ['pesan' => 'Akun sendiri tidak dapat diedit melalui menu ini.', 'jenis' => 'error'];
    header("Location: users.php?tab=" . urlencode($tab));
    exit;
}

$pesan = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';

    if (!hash_equals($_SESSION['csrf_edit_user'], $token)) {
        $pesan = 'Permintaan tidak valid. Silakan muat ulang halaman.';
    } else {
        $username = trim($_POST['username'] ?? '');
        $password = $_POST['password'] ?? '';
        $konfirmasi = $_POST['konfirmasi_password'] ?? '';

        if ($username === '') {
            $pesan = 'Username wajib diisi.';
        } elseif (strlen($username) < 4 || strlen($username) > 50) {
            $pesan = 'Username harus terdiri dari 4 sampai 50 karakter.';
        } elseif (!preg_match('/^[a-zA-Z0-9_.-]+$/', $username)) {
            $pesan = 'Username hanya boleh berisi huruf, angka, titik, garis bawah, dan tanda hubung.';
        } elseif ($password !== '' && strlen($password) < 8) {
            $pesan = 'Password baru minimal 8 karakter.';
        } elseif ($password !== '' && $password !== $konfirmasi) {
            $pesan = 'Konfirmasi password tidak cocok.';
        } else {
            // Pastikan username belum digunakan akun lain
            $stmt = mysqli_prepare($conn, "SELECT id_user FROM users WHERE username = ? AND id_user <> ? LIMIT 1");
            mysqli_stmt_bind_param($stmt, "si", $username, $idUser);
            mysqli_stmt_execute($stmt);
            $duplikat = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
            mysqli_stmt_close($stmt);

            if ($duplikat) {
                $pesan = 'Username sudah digunakan pengguna lain.';
            } else {
                if ($password !== '') {
                    $passwordHash = password_hash($password, PASSWORD_DEFAULT);
                    $stmt = mysqli_prepare($conn, "UPDATE users SET username = ?, password = ? WHERE id_user = ?");
                    mysqli_stmt_bind_param($stmt, "ssi", $username, $passwordHash, $idUser);
                } else {
                    // Password kosong: hanya username yang diperbarui
                    $stmt = mysqli_prepare($conn, "UPDATE users SET username = ? WHERE id_user = ?");
                    mysqli_stmt_bind_param($stmt, "si", $username, $idUser);
                }

                if (mysqli_stmt_execute($stmt)) {
                    mysqli_stmt_close($stmt);
                    $_SESSION['flash_users'] = ['pesan' => 'Username dan data akun berhasil diperbarui.', 'jenis' => 'success'];
                    header("Location: users.php?tab=" . urlencode($tab));
                    exit;
                }

                $pesan = 'Gagal memperbarui akun. Periksa kembali struktur database.';
                mysqli_stmt_close($stmt);
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Edit Pengguna | Laboratory</title>
<script src="https://unpkg.com/lucide@latest"></script>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Playfair+Display:wght@600;700&display=swap" rel="stylesheet">
<style>
*{box-sizing:border-box}body{margin:0;background:#f5f0e9;color:#493326;font-family:'DM Sans',sans-serif}.main-content{margin-left:265px;padding:35px;min-height:100vh}.page-header{margin-bottom:25px}.page-header h1{font-family:'Playfair Display',serif;font-size:28px;margin:0 0 7px}.page-header p{color:#927b69;font-size:13px;margin:0}.card{max-width:650px;background:#fffdf9;border:1px solid #eee3d8;border-radius:15px;padding:25px;box-shadow:0 5px 20px rgba(70,45,30,.04)}.user-info{display:flex;align-items:center;gap:13px;padding:15px;background:#f7f1e9;border-radius:10px;margin-bottom:23px}.avatar{width:43px;height:43px;border-radius:12px;background:#76513c;color:white;display:flex;align-items:center;justify-content:center}.avatar i{width:20px;height:20px}.user-info strong{display:block;font-size:13px}.user-info small{display:block;margin-top:4px;color:#927b69;font-size:11px}.form-group{margin-bottom:19px}label{display:block;font-size:12px;font-weight:700;margin-bottom:8px}input{width:100%;padding:12px 13px;border:1px solid #e7dace;background:#fffdf9;border-radius:8px;outline:none;font-family:inherit;font-size:13px;color:#493326}input:focus{border-color:#a77a56;box-shadow:0 0 0 3px rgba(167,122,86,.1)}input:disabled{background:#f5f0e9;color:#927b69}.hint{display:block;color:#a18b78;font-size:10px;margin-top:7px;line-height:1.6}.alert{padding:13px 15px;border-radius:9px;margin-bottom:18px;font-size:12px;background:#fce4e1;color:#a33d35}.form-actions{display:flex;gap:9px;flex-wrap:wrap;margin-top:25px}.btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;padding:11px 16px;border:none;border-radius:8px;text-decoration:none;font-family:inherit;font-size:12px;font-weight:700;cursor:pointer}.btn i{width:15px;height:15px}.btn-primary{background:#76513c;color:white}.btn-primary:hover{background:#543727}.btn-light{background:#e9ded1;color:#62442f}.password-heading{margin:27px 0 15px;padding-top:20px;border-top:1px solid #eee3d8;font-size:14px;font-weight:800}@media(max-width:768px){.main-content{margin-left:220px;padding:20px 14px}}
</style>
</head>
<body>
<?php include __DIR__ . '/sidebar.php'; ?>
<main class="main-content">
    <div class="page-header"><h1>Edit Pengguna</h1><p>Perbarui username dan password akun pengguna.</p></div>
    <div class="card">
        <div class="user-info"><div class="avatar"><i data-lucide="user-round"></i></div><div><strong><?= e($user['nama_lengkap']) ?></strong><small>ID <?= (int)$user['id_user'] ?> · <?= e($user['role']) ?> · <?= e($user['status']) ?></small></div></div>
        <?php if ($pesan !== ''): ?><div class="alert"><?= e($pesan) ?></div><?php endif; ?>
        <form method="POST" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_edit_user']) ?>">
            <input type="hidden" name="tab" value="<?= e($tab) ?>">
            <div class="form-group"><label>Nama Lengkap</label><input type="text" value="<?= e($user['nama_lengkap']) ?>" disabled><span class="hint">Nama lengkap tidak diubah melalui halaman ini.</span></div>
            <div class="form-group"><label>Username Baru</label><input type="text" name="username" value="<?= e($_POST['username'] ?? $user['username']) ?>" minlength="4" maxlength="50" required></div>
            <h3 class="password-heading">Ubah Password</h3>
            <div class="form-group"><label>Password Baru</label><input type="password" name="password" placeholder="Masukkan password baru" minlength="8" autocomplete="new-password"><span class="hint">Kosongkan jika tidak ingin mengubah password. Minimal 8 karakter jika ingin menggantinya.</span></div>
            <div class="form-group"><label>Konfirmasi Password Baru</label><input type="password" name="konfirmasi_password" placeholder="Ulangi password baru" autocomplete="new-password"></div>
            <div class="form-actions"><button type="submit" class="btn btn-primary"><i data-lucide="save"></i>Simpan Perubahan</button><a href="users.php?tab=<?= urlencode($tab) ?>" class="btn btn-light"><i data-lucide="arrow-left"></i>Kembali</a></div>
        </form>
    </div>
</main>
<script>if(typeof lucide!=='undefined')lucide.createIcons();</script>
</body>
</html>
