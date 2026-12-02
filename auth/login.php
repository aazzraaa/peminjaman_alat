
<?php
session_start();
require_once "../config/koneksi.php";

$error = "";

// Jika sudah login, arahkan sesuai role
if (isset($_SESSION['id_user'])) {
    if ($_SESSION['role'] === 'admin') {
        header("Location: ../admin/dashboard.php");
    } elseif ($_SESSION['role'] === 'petugas') {
        header("Location: ../petugas/dashboard.php");
    } elseif ($_SESSION['role'] === 'peminjam') {
        header("Location: ../peminjam/dashboard.php");
    } else {
        session_unset();
        session_destroy();
        header("Location: login.php");
    }
    exit;
}

// Membuat CSRF token
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Proses login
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

            if (!$stmt) {
                $error = "Terjadi kesalahan pada sistem. Silakan coba lagi.";
            } else {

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

                    // Perbarui CSRF token
                    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

                    mysqli_stmt_close($stmt);

                    if ($user['role'] === 'admin') {
                        header("Location: ../admin/dashboard.php");
                    } elseif ($user['role'] === 'petugas') {
                        header("Location: ../petugas/dashboard.php");
                    } elseif ($user['role'] === 'peminjam') {
                        header("Location: ../peminjam/dashboard.php");
                    } else {
                        session_unset();
                        session_destroy();
                        die("Role akun tidak valid.");
                    }

                    exit;
                }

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

    <title>Login | Peminjaman Alat</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Playfair+Display:wght@600;700;800&display=swap" rel="stylesheet">

    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            min-height: 100vh;
            font-family: 'DM Sans', sans-serif;
            background: #f5f8f2;
            color: #292b25;
        }

        .login-wrapper {
            display: grid;
            grid-template-columns: 56% 44%;
            min-height: 100vh;
            width: 100%;
        }

        /* BAGIAN KIRI */

        .login-left {
            background: #f5f8f2;
            position: relative;
            display: flex;
            flex-direction: column;
            padding: 35px 9%;
        }

        .brand {
            display: flex;
            align-items: center;
            gap: 11px;
            color: #342d25;
            font-size: 19px;
            font-weight: 800;
            letter-spacing: .2px;
        }

        .brand-icon {
            width: 38px;
            height: 38px;
            border-radius: 12px;
            background: #e5eadc;
            color: #66794f;
            display: flex;
            justify-content: center;
            align-items: center;
            font-size: 21px;
        }

        .brand span {
            color: #8a674b;
        }

        .form-wrapper {
            width: 100%;
            max-width: 570px;
            margin: auto;
            padding: 55px 0;
        }

        .welcome {
            font-family: 'Playfair Display', serif;
            font-size: clamp(34px, 3.2vw, 47px);
            color: #302d27;
            margin-bottom: 12px;
            font-weight: 700;
        }

        .subtitle {
            font-size: 14px;
            color: #85877e;
            line-height: 1.8;
            margin-bottom: 42px;
        }

        .form-group {
            margin-bottom: 23px;
        }

        .form-group label {
            display: block;
            font-size: 13px;
            font-weight: 700;
            color: #393a32;
            margin-bottom: 9px;
        }

        .input-wrapper {
            height: 52px;
            width: 100%;
            display: flex;
            align-items: center;
            gap: 12px;
            border: 1px solid #d9ded4;
            background: rgba(255,255,255,.65);
            border-radius: 7px;
            padding: 0 15px;
            transition: .25s;
        }

        .input-wrapper:focus-within {
            border-color: #8a674b;
            background: #fff;
            box-shadow: 0 0 0 3px rgba(138,103,75,.10);
        }

        .input-wrapper svg {
            width: 18px;
            height: 18px;
            color: #a3a69b;
            flex-shrink: 0;
        }

        .input-wrapper input {
            width: 100%;
            height: 100%;
            border: none;
            outline: none;
            background: transparent;
            color: #37382f;
            font-family: inherit;
            font-size: 14px;
        }

        .input-wrapper input::placeholder {
            color: #b0b2a9;
        }

        .password-toggle {
            border: none;
            background: transparent;
            color: #92958a;
            cursor: pointer;
            display: flex;
            align-items: center;
            padding: 5px;
        }

        .password-toggle svg {
            width: 18px;
            height: 18px;
        }

        .form-options {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-top: -5px;
            margin-bottom: 32px;
            font-size: 12px;
            color: #85877e;
        }

        .remember {
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .remember input {
            width: 15px;
            height: 15px;
            accent-color: #76513c;
            cursor: pointer;
        }

        .form-options a {
            color: #85877e;
            text-decoration: none;
        }

        .form-options a:hover {
            color: #76513c;
        }

        .login-button {
            width: 100%;
            height: 53px;
            background: #352d26;
            border: none;
            border-radius: 7px;
            color: white;
            font-family: inherit;
            font-size: 14px;
            font-weight: 700;
            cursor: pointer;
            transition: .25s;
        }

        .login-button:hover {
            background: #76513c;
            transform: translateY(-1px);
            box-shadow: 0 7px 18px rgba(53,45,38,.15);
        }

        .register-text {
            margin-top: 25px;
            color: #85877e;
            font-size: 13px;
        }

        .register-text a {
            color: #76513c;
            font-weight: 700;
            text-decoration: underline;
            text-underline-offset: 3px;
        }

        .register-text a:hover {
            color: #352d26;
        }

        .error-message {
            background: #fff0ee;
            border: 1px solid #f2d1cb;
            color: #a13d32;
            padding: 13px 15px;
            border-radius: 7px;
            font-size: 13px;
            margin-bottom: 22px;
            line-height: 1.6;
        }

        .footer-text {
            color: #a2a49b;
            font-size: 11px;
            text-align: center;
            padding-top: 15px;
        }

        /* BAGIAN KANAN */

        .login-right {
    position: relative;
    min-height: 100vh;
    overflow: hidden;

    background-image:
        linear-gradient(
            90deg,
            rgba(245,248,242,.18),
            rgba(0,0,0,.04)
        ),
        url("https://i.pinimg.com/736x/2f/9e/90/2f9e900f69e0c17f55d6d23678e05bcd.jpg");

    background-size: cover;
    background-position: center;
    background-repeat: no-repeat;
}

        .image-overlay {
            position: absolute;
            inset: 0;
            background: linear-gradient(
                180deg,
                rgba(20,30,20,.02),
                rgba(20,30,20,.22)
            );
        }

        .image-caption {
            position: absolute;
            bottom: 45px;
            left: 40px;
            right: 40px;
            color: white;
            z-index: 2;
            text-shadow: 0 2px 12px rgba(0,0,0,.25);
        }

        .image-caption .caption-line {
            width: 42px;
            height: 3px;
            background: #e5d5b8;
            margin-bottom: 17px;
            border-radius: 5px;
        }

        .image-caption h2 {
            font-family: 'Playfair Display', serif;
            font-size: 27px;
            margin-bottom: 9px;
        }

        .image-caption p {
            font-size: 13px;
            line-height: 1.8;
            color: rgba(255,255,255,.88);
            max-width: 360px;
        }

        /* RESPONSIVE */

        @media (max-width: 900px) {
            .login-wrapper {
                grid-template-columns: 1fr;
            }

            .login-left {
                min-height: 100vh;
                padding: 25px 8%;
            }

            .form-wrapper {
                max-width: 520px;
            }

            .login-right {
                display: none;
            }
        }

        @media (max-width: 480px) {
            .login-left {
                padding: 23px 7%;
            }

            .brand {
                font-size: 17px;
            }

            .welcome {
                font-size: 34px;
            }

            .subtitle {
                margin-bottom: 32px;
            }

            .form-wrapper {
                padding: 40px 0;
            }

            .form-options {
                font-size: 11px;
            }
        }
    </style>
</head>

<body>

<div class="login-wrapper">

    <!-- SISI KIRI: FORM LOGIN -->
    <section class="login-left">

        <div class="brand">
            <div class="brand-icon">⌂</div>
            <div>PEMINJAMAN<span> ALAT.</span></div>
        </div>

        <div class="form-wrapper">

            <h1 class="welcome">Selamat Datang!</h1>

            <p class="subtitle">
                Kelola peminjaman alat laboratorium dengan lebih mudah,
                cepat, dan terorganisir.
            </p>

            <?php if ($error !== ""): ?>
                <div class="error-message">
                    <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
                </div>
            <?php endif; ?>

            <form method="POST" action="">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>"
                >

                <div class="form-group">
                    <label for="username">Username</label>

                    <div class="input-wrapper">
                        <svg viewBox="0 0 24 24" fill="none"
                             stroke="currentColor" stroke-width="1.8">
                            <circle cx="12" cy="8" r="4"/>
                            <path d="M5 21v-2a7 7 0 0 1 14 0v2"/>
                        </svg>

                        <input
                            type="text"
                            id="username"
                            name="username"
                            placeholder="Masukkan username Anda"
                            value="<?= htmlspecialchars($_POST['username'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                            autocomplete="username"
                            required
                            autofocus
                        >
                    </div>
                </div>

                <div class="form-group">
                    <label for="password">Password</label>

                    <div class="input-wrapper">
                        <svg viewBox="0 0 24 24" fill="none"
                             stroke="currentColor" stroke-width="1.8">
                            <rect x="4" y="10" width="16" height="11" rx="2"/>
                            <path d="M8 10V7a4 4 0 0 1 8 0v3"/>
                            <path d="M12 14v3"/>
                        </svg>

                        <input
                            type="password"
                            id="password"
                            name="password"
                            placeholder="Masukkan password Anda"
                            autocomplete="current-password"
                            required
                        >

                        <button
                            type="button"
                            class="password-toggle"
                            id="togglePassword"
                            aria-label="Tampilkan password"
                        >
                            <svg id="eyeIcon" viewBox="0 0 24 24"
                                 fill="none" stroke="currentColor"
                                 stroke-width="1.8">
                                <path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/>
                                <circle cx="12" cy="12" r="3"/>
                            </svg>
                        </button>
                    </div>
                </div>

                <div class="form-options">
                    <label class="remember">
                        <input type="checkbox" name="remember" value="1">
                        <span>Ingat saya</span>
                    </label>

                    <a href="#" onclick="return false;">
                        Butuh bantuan?
                    </a>
                </div>

                <button type="submit" class="login-button">
                    Masuk ke Akun
                </button>

            </form>

            <div class="register-text">
                Belum memiliki akun?
                <a href="register.php">Daftar sekarang</a>
            </div>

        </div>

        <div class="footer-text">
            &copy; <?= date('Y') ?> Sistem Peminjaman Alat. All rights reserved.
        </div>

    </section>

    <!-- SISI KANAN: GAMBAR YANG BISA DIGANTI -->
    <section class="login-right">

        <div class="image-overlay"></div>

        <div class="image-caption">
            <div class="caption-line"></div>

            <h2>Everything in One Place.</h2>

            <p>
                Sistem pengelolaan peminjaman alat laboratorium
                yang praktis, teratur, dan mudah digunakan.
            </p>
        </div>

    </section>

</div>

<script>
    // Fitur tampil/sembunyikan password
    const passwordInput = document.getElementById('password');
    const togglePassword = document.getElementById('togglePassword');
    const eyeIcon = document.getElementById('eyeIcon');

    togglePassword.addEventListener('click', function () {

        const isPassword = passwordInput.type === 'password';

        passwordInput.type = isPassword ? 'text' : 'password';

        eyeIcon.innerHTML = isPassword
            ? '<path d="M3 3l18 18"/><path d="M10.6 10.6a2 2 0 0 0 2.8 2.8"/><path d="M9.9 5.2A10.8 10.8 0 0 1 12 5c6.4 0 10 7 10 7a15.7 15.7 0 0 1-3.2 4.1"/><path d="M6.2 6.2C3.5 8 2 12 2 12s3.6 7 10 7c1.4 0 2.7-.3 3.8-.8"/>'
            : '<path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/>';

        this.setAttribute(
            'aria-label',
            isPassword ? 'Sembunyikan password' : 'Tampilkan password'
        );
    });
</script>

</body>
</html>
