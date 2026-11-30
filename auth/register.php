
<?php
session_start();
require_once "../config/koneksi.php";

$error = "";
$success = "";

if (isset($_SESSION['id_user'])) {
    header("Location: ../index.php");
    exit;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    if (
        !isset($_POST['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])
    ) {
        $error = "Permintaan tidak valid. Silakan muat ulang halaman.";
    } else {

        $nama = trim($_POST['nama_lengkap'] ?? '');
        $username = trim($_POST['username'] ?? '');
        $no_telp = trim($_POST['no_telp'] ?? '');
        $password = $_POST['password'] ?? '';
        $konfirmasi = $_POST['konfirmasi_password'] ?? '';
        $role = $_POST['role'] ?? '';

        if (
            $nama === "" ||
            $username === "" ||
            $password === "" ||
            $konfirmasi === ""
        ) {
            $error = "Semua kolom wajib diisi kecuali nomor telepon.";
        } elseif (!in_array($role, ['petugas', 'peminjam'], true)) {
            $error = "Role yang dipilih tidak valid.";
        } elseif (strlen($nama) > 100) {
            $error = "Nama maksimal 100 karakter.";
        } elseif (!preg_match('/^[a-zA-Z0-9_]{4,50}$/', $username)) {
            $error = "Username harus 4-50 karakter dan hanya boleh berisi huruf, angka, dan underscore.";
        } elseif (strlen($password) < 8) {
            $error = "Password minimal 8 karakter.";
        } elseif ($password !== $konfirmasi) {
            $error = "Konfirmasi password tidak cocok.";
        } elseif (strlen($no_telp) > 15) {
            $error = "Nomor telepon maksimal 15 karakter.";
        } elseif ($no_telp !== "" && !preg_match('/^[0-9+\-\s]+$/', $no_telp)) {
            $error = "Format nomor telepon tidak valid.";
        } else {

            $cek = mysqli_prepare(
                $conn,
                "SELECT id_user FROM users WHERE username = ? LIMIT 1"
            );

            mysqli_stmt_bind_param($cek, "s", $username);
            mysqli_stmt_execute($cek);
            $hasil = mysqli_stmt_get_result($cek);

            if (mysqli_num_rows($hasil) > 0) {
                $error = "Username sudah digunakan.";
            } else {

                $password_hash = password_hash(
                    $password,
                    PASSWORD_DEFAULT
                );

                // Petugas menunggu verifikasi.
                // Peminjam langsung aktif.
               $status = ($role === 'petugas') ? 'menunggu' : 'aktif';

                $stmt = mysqli_prepare(
                    $conn,
                    "INSERT INTO users
                    (nama_lengkap, username, password, role, no_telp, status)
                    VALUES (?, ?, ?, ?, ?, ?)"
                );

                mysqli_stmt_bind_param(
                    $stmt,
                    "ssssss",
                    $nama,
                    $username,
                    $password_hash,
                    $role,
                    $no_telp,
                    $status
                );

                if (mysqli_stmt_execute($stmt)) {

                    if ($role === 'petugas') {
                        $success = "Registrasi berhasil! Akun Anda sedang menunggu verifikasi admin. Anda belum bisa login.";
                    } else {
                        $success = "Registrasi berhasil! Silakan login menggunakan akun Anda.";
                    }

                    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

                } else {
                    $error = "Registrasi gagal. Silakan coba kembali.";
                }

                mysqli_stmt_close($stmt);
            }

            mysqli_stmt_close($cek);
        }
    }
}
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Register - Peminjaman Alat</title>

    <style>
        * {
            box-sizing: border-box;
            font-family: Arial, sans-serif;
        }

        body {
            margin: 0;
            min-height: 100vh;
            display: flex;
            justify-content: center;
            align-items: center;
            padding: 25px;
            background: #f4f1f2;
        }

        .container {
            width: 100%;
            max-width: 460px;
            background: white;
            padding: 35px;
            border-radius: 15px;
            box-shadow: 0 8px 30px rgba(0,0,0,.08);
        }

        h2 {
            text-align: center;
            color: #701f39;
            margin-bottom: 8px;
        }

        .subtitle {
            text-align: center;
            color: #777;
            font-size: 14px;
            margin-bottom: 25px;
        }

        label {
            display: block;
            margin-bottom: 7px;
            font-size: 14px;
            font-weight: bold;
        }

        input, select {
            width: 100%;
            padding: 12px;
            margin-bottom: 17px;
            border: 1px solid #ddd;
            border-radius: 7px;
            outline: none;
        }

        input:focus, select:focus {
            border-color: #701f39;
        }

        button {
            width: 100%;
            padding: 13px;
            border: none;
            border-radius: 7px;
            background: #701f39;
            color: white;
            font-weight: bold;
            cursor: pointer;
        }

        button:hover {
            background: #501629;
        }

        .message {
            padding: 12px;
            margin-bottom: 17px;
            border-radius: 7px;
            font-size: 13px;
        }

        .error {
            background: #ffe8eb;
            color: #a32232;
        }

        .success {
            background: #e7f8ed;
            color: #176b38;
        }

        .login-link {
            text-align: center;
            margin-top: 20px;
            font-size: 14px;
        }

        a {
            color: #701f39;
            text-decoration: none;
            font-weight: bold;
        }
    </style>
</head>

<body>

<div class="container">

    <h2>BUAT AKUN</h2>
    <p class="subtitle">Daftar akun peminjaman alat sekolah</p>

    <?php if ($error !== ""): ?>
        <div class="message error">
            <?= htmlspecialchars($error) ?>
        </div>
    <?php endif; ?>

    <?php if ($success !== ""): ?>
        <div class="message success">
            <?= htmlspecialchars($success) ?>
            <br><br>
            <a href="login.php">Kembali ke halaman login</a>
        </div>
    <?php endif; ?>

    <form method="POST">

        <input type="hidden" name="csrf_token"
               value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">

        <label>Nama Lengkap</label>
        <input type="text" name="nama_lengkap"
               placeholder="Masukkan nama lengkap"
               maxlength="100"
               value="<?= htmlspecialchars($_POST['nama_lengkap'] ?? '') ?>"
               required>

        <label>Username</label>
        <input type="text" name="username"
               placeholder="Buat username"
               maxlength="50"
               value="<?= htmlspecialchars($_POST['username'] ?? '') ?>"
               required>

        <label>Nomor Telepon</label>
        <input type="text" name="no_telp"
               placeholder="Contoh: 08123456789"
               maxlength="15"
               value="<?= htmlspecialchars($_POST['no_telp'] ?? '') ?>">

        <label>Daftar Sebagai</label>
        <select name="role" required>
            <option value="">Pilih role</option>
            <option value="petugas"
                <?= ($_POST['role'] ?? '') === 'petugas' ? 'selected' : '' ?>>
                Petugas
            </option>
            <option value="peminjam"
                <?= ($_POST['role'] ?? '') === 'peminjam' ? 'selected' : '' ?>>
                Peminjam
            </option>
        </select>

        <label>Password</label>
        <input type="password" name="password"
               placeholder="Minimal 8 karakter"
               required>

        <label>Konfirmasi Password</label>
        <input type="password" name="konfirmasi_password"
               placeholder="Ulangi password"
               required>

        <button type="submit">DAFTAR SEKARANG</button>

    </form>

    <div class="login-link">
        Sudah memiliki akun?
        <a href="login.php">Login di sini</a>
    </div>

</div>

</body>
</html>
