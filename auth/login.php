
<?php
session_start();
require_once "../config/koneksi.php";

$error = "";

if (isset($_SESSION['id_user'])) {
    if ($_SESSION['role'] === 'admin') {
        header("Location: ../admin/dashboard.php");
    } elseif ($_SESSION['role'] === 'petugas') {
        header("Location: ../petugas/dashboard.php");
    } else {
        header("Location: ../peminjam/dashboard.php");
    }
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

        $username = trim($_POST['username'] ?? '');
        $password = $_POST['password'] ?? '';

        if ($username === "" || $password === "") {
            $error = "Username dan password wajib diisi.";
        } else {

            $stmt = mysqli_prepare(
                $conn,
                "SELECT id_user, nama_lengkap, username,
                        password, role, status
                 FROM users
                 WHERE username = ?
                 LIMIT 1"
            );

            mysqli_stmt_bind_param($stmt, "s", $username);
            mysqli_stmt_execute($stmt);

            $result = mysqli_stmt_get_result($stmt);
            $user = mysqli_fetch_assoc($result);

            if (!$user || !password_verify($password, $user['password'])) {

                $error = "Username atau password salah.";

            } elseif ($user['status'] !== 'aktif') {

                $error = "Akun Anda belum aktif. Silakan menunggu verifikasi admin.";

            } else {

                session_regenerate_id(true);

                $_SESSION['id_user'] = $user['id_user'];
                $_SESSION['nama_lengkap'] = $user['nama_lengkap'];
                $_SESSION['username'] = $user['username'];
                $_SESSION['role'] = $user['role'];

                if ($user['role'] === 'admin') {
                    header("Location: ../admin/dashboard.php");
                } elseif ($user['role'] === 'petugas') {
                    header("Location: ../petugas/dashboard.php");
                } elseif ($user['role'] === 'peminjam') {
                    header("Location: ../peminjam/dashboard.php");
                } else {
                    session_destroy();
                    die("Role akun tidak valid.");
                }

                mysqli_stmt_close($stmt);
                exit;
            }

            mysqli_stmt_close($stmt);
        }
    }
}
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login - Peminjaman Alat</title>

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
            background: #f4f1f2;
            padding: 20px;
        }

        .container {
            width: 100%;
            max-width: 420px;
            padding: 35px;
            background: white;
            border-radius: 15px;
            box-shadow: 0 8px 30px rgba(0,0,0,.08);
        }

        h2 {
            color: #701f39;
            text-align: center;
            margin-bottom: 8px;
        }

        .subtitle {
            color: #777;
            text-align: center;
            margin-bottom: 28px;
            font-size: 14px;
        }

        label {
            display: block;
            margin-bottom: 7px;
            font-weight: bold;
            font-size: 14px;
        }

        input {
            width: 100%;
            padding: 12px;
            margin-bottom: 18px;
            border: 1px solid #ddd;
            border-radius: 7px;
            outline: none;
        }

        input:focus {
            border-color: #701f39;
        }

        button {
            width: 100%;
            padding: 13px;
            background: #701f39;
            color: white;
            border: none;
            border-radius: 7px;
            font-weight: bold;
            cursor: pointer;
        }

        button:hover {
            background: #501629;
        }

        .error {
            background: #ffe8eb;
            color: #a32232;
            padding: 12px;
            border-radius: 7px;
            margin-bottom: 18px;
            font-size: 13px;
        }

        .register-link {
            text-align: center;
            margin-top: 20px;
            font-size: 14px;
            color: #666;
        }

        a {
            color: #701f39;
            font-weight: bold;
            text-decoration: none;
        }
    </style>
</head>

<body>

<div class="container">

    <h2>PEMINJAMAN ALAT</h2>
    <p class="subtitle">Silakan login ke akun Anda</p>

    <?php if ($error !== ""): ?>
        <div class="error">
            <?= htmlspecialchars($error) ?>
        </div>
    <?php endif; ?>

    <form method="POST">

        <input type="hidden" name="csrf_token"
               value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">

        <label>Username</label>
        <input type="text" name="username"
               placeholder="Masukkan username"
               value="<?= htmlspecialchars($_POST['username'] ?? '') ?>"
               required>

        <label>Password</label>
        <input type="password" name="password"
               placeholder="Masukkan password"
               required>

        <button type="submit">LOGIN</button>

    </form>

    <div class="register-link">
        Belum memiliki akun?
        <a href="register.php">Daftar sekarang</a>
    </div>

</div>

</body>
</html>
