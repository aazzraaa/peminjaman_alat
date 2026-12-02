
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
        } elseif (
            $no_telp !== "" &&
            !preg_match('/^[0-9+\-\s]+$/', $no_telp)
        ) {
            $error = "Format nomor telepon tidak valid.";
        } else {

            $cek = mysqli_prepare(
                $conn,
                "SELECT id_user FROM users WHERE username = ? LIMIT 1"
            );

            if (!$cek) {
                $error = "Terjadi kesalahan pada sistem.";
            } else {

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

                    // Petugas menunggu verifikasi admin.
                    // Peminjam langsung aktif.
                    $status = ($role === 'petugas') ? 'menunggu' : 'aktif';

                    $stmt = mysqli_prepare(
                        $conn,
                        "INSERT INTO users
                        (nama_lengkap, username, password, role, no_telp, status)
                        VALUES (?, ?, ?, ?, ?, ?)"
                    );

                    if (!$stmt) {
                        $error = "Terjadi kesalahan pada sistem.";
                    } else {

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
                }

                mysqli_stmt_close($cek);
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

    <title>Register | Peminjaman Alat</title>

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

        .register-wrapper {
            display: grid;
            grid-template-columns: 56% 44%;
            min-height: 100vh;
            width: 100%;
        }

        /* BAGIAN KIRI */

        .register-left {
            background: #f5f8f2;
            position: relative;
            display: flex;
            flex-direction: column;
            padding: 30px 9%;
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
        }

        .brand-icon svg {
            width: 21px;
            height: 21px;
        }

        .brand span {
            color: #8a674b;
        }

        .form-wrapper {
            width: 100%;
            max-width: 570px;
            margin: auto;
            padding: 35px 0;
        }

        .welcome {
            font-family: 'Playfair Display', serif;
            font-size: clamp(32px, 3vw, 43px);
            color: #302d27;
            margin-bottom: 10px;
            font-weight: 700;
        }

        .subtitle {
            font-size: 13px;
            color: #85877e;
            line-height: 1.8;
            margin-bottom: 27px;
        }

        .form-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 0 17px;
        }

        .form-group {
            margin-bottom: 17px;
        }

        .form-group.full {
            grid-column: 1 / -1;
        }

        .form-group label {
            display: block;
            font-size: 12px;
            font-weight: 700;
            color: #393a32;
            margin-bottom: 8px;
        }

        .input-wrapper {
            height: 47px;
            width: 100%;
            display: flex;
            align-items: center;
            gap: 11px;
            border: 1px solid #d9ded4;
            background: rgba(255,255,255,.65);
            border-radius: 7px;
            padding: 0 13px;
            transition: .25s;
        }

        .input-wrapper:focus-within {
            border-color: #8a674b;
            background: #fff;
            box-shadow: 0 0 0 3px rgba(138,103,75,.10);
        }

        .input-wrapper svg {
            width: 17px;
            height: 17px;
            color: #a3a69b;
            flex-shrink: 0;
        }

        .input-wrapper input,
        .input-wrapper select {
            width: 100%;
            height: 100%;
            border: none;
            outline: none;
            background: transparent;
            color: #37382f;
            font-family: inherit;
            font-size: 13px;
        }

        .input-wrapper input::placeholder {
            color: #b0b2a9;
        }

        .input-wrapper select {
            cursor: pointer;
        }

        .password-toggle {
            border: none;
            background: transparent;
            color: #92958a;
            cursor: pointer;
            display: flex;
            align-items: center;
            padding: 4px;
        }

        .password-toggle svg {
            width: 18px;
            height: 18px;
        }

        .role-info {
            padding: 12px 14px;
            margin: 0 0 19px;
            border-left: 3px solid #8a674b;
            background: #eaeedf;
            border-radius: 5px;
            color: #73776a;
            font-size: 11px;
            line-height: 1.7;
        }

        .role-info strong {
            color: #76513c;
        }

        .register-button {
            width: 100%;
            height: 50px;
            background: #352d26;
            border: none;
            border-radius: 7px;
            color: white;
            font-family: inherit;
            font-size: 13px;
            font-weight: 700;
            cursor: pointer;
            transition: .25s;
        }

        .register-button:hover {
            background: #76513c;
            transform: translateY(-1px);
            box-shadow: 0 7px 18px rgba(53,45,38,.15);
        }

        .login-text {
            margin-top: 22px;
            color: #85877e;
            font-size: 12px;
        }

        .login-text a {
            color: #76513c;
            font-weight: 700;
            text-decoration: underline;
            text-underline-offset: 3px;
        }

        .login-text a:hover {
            color: #352d26;
        }

        .error-message {
            background: #fff0ee;
            border: 1px solid #f2d1cb;
            color: #a13d32;
            padding: 12px 14px;
            border-radius: 7px;
            font-size: 12px;
            margin-bottom: 18px;
            line-height: 1.6;
        }

        .success-message {
            background: #eaf4e6;
            border: 1px solid #cddfc6;
            color: #48633c;
            padding: 17px;
            border-radius: 7px;
            font-size: 13px;
            line-height: 1.7;
        }

        .success-message a {
            display: inline-block;
            margin-top: 12px;
            color: #76513c;
            font-weight: 700;
            text-decoration: underline;
        }

        .footer-text {
            color: #a2a49b;
            font-size: 11px;
            text-align: center;
            padding-top: 12px;
        }

        /* BAGIAN KANAN */

        .register-right {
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

        .caption-line {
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

        @media (max-width: 1100px) {
            .register-left {
                padding-left: 7%;
                padding-right: 7%;
            }

            .form-grid {
                grid-template-columns: 1fr;
            }

            .form-group.full {
                grid-column: auto;
            }
        }

        @media (max-width: 900px) {
            .register-wrapper {
                grid-template-columns: 1fr;
            }

            .register-left {
                min-height: 100vh;
                padding: 25px 8%;
            }

            .form-wrapper {
                max-width: 520px;
            }

            .form-grid {
                grid-template-columns: 1fr 1fr;
            }

            .form-group.full {
                grid-column: 1 / -1;
            }

            .register-right {
                display: none;
            }
        }

        @media (max-width: 520px) {
            .register-left {
                padding: 23px 7%;
            }

            .brand {
                font-size: 17px;
            }

            .welcome {
                font-size: 33px;
            }

            .form-wrapper {
                padding: 35px 0;
            }

            .form-grid {
                grid-template-columns: 1fr;
            }

            .form-group.full {
                grid-column: auto;
            }

            .subtitle {
                margin-bottom: 25px;
            }
        }
    </style>
</head>

<body>

<div class="register-wrapper">

    <!-- SISI KIRI: FORM REGISTER -->

    <section class="register-left">

        <div class="brand">

            <div class="brand-icon">
                <svg viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="1.8"
                     stroke-linecap="round" stroke-linejoin="round">
                    <path d="m3 10 9-7 9 7"/>
                    <path d="M5 9v11h14V9"/>
                    <path d="M9 20v-6h6v6"/>
                </svg>
            </div>

            <div>PEMINJAMAN<span> ALAT.</span></div>

        </div>

        <div class="form-wrapper">

            <h1 class="welcome">Buat Akun Baru!</h1>

            <p class="subtitle">
                Bergabung dan gunakan sistem peminjaman alat laboratorium
                dengan lebih mudah dan terorganisir.
            </p>

            <?php if ($error !== ""): ?>
                <div class="error-message">
                    <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
                </div>
            <?php endif; ?>

            <?php if ($success !== ""): ?>

                <div class="success-message">
                    <?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?>

                    <br>

                    <a href="login.php">Kembali ke halaman login</a>
                </div>

            <?php else: ?>

                <form method="POST" action="">

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>"
                    >

                    <div class="form-grid">

                        <!-- NAMA LENGKAP -->

                        <div class="form-group full">

                            <label for="nama_lengkap">Nama Lengkap</label>

                            <div class="input-wrapper">

                                <svg viewBox="0 0 24 24" fill="none"
                                     stroke="currentColor" stroke-width="1.8"
                                     stroke-linecap="round">
                                    <circle cx="12" cy="8" r="4"/>
                                    <path d="M5 21v-2a7 7 0 0 1 14 0v2"/>
                                </svg>

                                <input
                                    type="text"
                                    id="nama_lengkap"
                                    name="nama_lengkap"
                                    placeholder="Masukkan nama lengkap"
                                    maxlength="100"
                                    value="<?= htmlspecialchars($_POST['nama_lengkap'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                                    autocomplete="name"
                                    required
                                >

                            </div>

                        </div>

                        <!-- USERNAME -->

                        <div class="form-group">

                            <label for="username">Username</label>

                            <div class="input-wrapper">

                                <svg viewBox="0 0 24 24" fill="none"
                                     stroke="currentColor" stroke-width="1.8"
                                     stroke-linecap="round">
                                    <circle cx="12" cy="8" r="4"/>
                                    <path d="M5 21v-2a7 7 0 0 1 14 0v2"/>
                                </svg>

                                <input
                                    type="text"
                                    id="username"
                                    name="username"
                                    placeholder="Buat username"
                                    maxlength="50"
                                    value="<?= htmlspecialchars($_POST['username'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                                    autocomplete="username"
                                    required
                                >

                            </div>

                        </div>

                        <!-- NOMOR TELEPON -->

                        <div class="form-group">

                            <label for="no_telp">Nomor Telepon</label>

                            <div class="input-wrapper">

                                <svg viewBox="0 0 24 24" fill="none"
                                     stroke="currentColor" stroke-width="1.8"
                                     stroke-linecap="round"
                                     stroke-linejoin="round">
                                    <path d="M22 16.9v3a2 2 0 0 1-2.2 2
                                        19.8 19.8 0 0 1-8.6-3.1
                                        19.4 19.4 0 0 1-6-6
                                        19.8 19.8 0 0 1-3.1-8.7
                                        A2 2 0 0 1 4.1 2h3
                                        a2 2 0 0 1 2 1.7
                                        c.1 1.1.4 2.1.7 3.1
                                        a2 2 0 0 1-.5 2.1L8 10.2
                                        a16 16 0 0 0 6 6l1.3-1.3
                                        a2 2 0 0 1 2.1-.5
                                        c1 .3 2 .6 3.1.7
                                        a2 2 0 0 1 1.5 1.8z"/>
                                </svg>

                                <input
                                    type="text"
                                    id="no_telp"
                                    name="no_telp"
                                    placeholder="08xxxxxxxxxx"
                                    maxlength="15"
                                    value="<?= htmlspecialchars($_POST['no_telp'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                                    autocomplete="tel"
                                >

                            </div>

                        </div>

                        <!-- ROLE -->

                        <div class="form-group full">

                            <label for="role">Daftar Sebagai</label>

                            <div class="input-wrapper">

                                <svg viewBox="0 0 24 24" fill="none"
                                     stroke="currentColor" stroke-width="1.8"
                                     stroke-linecap="round"
                                     stroke-linejoin="round">
                                    <path d="M16 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/>
                                    <circle cx="10" cy="7" r="4"/>
                                    <path d="M20 8v6"/>
                                    <path d="M23 11h-6"/>
                                </svg>

                                <select name="role" id="role" required>

                                    <option value="">Pilih role akun</option>

                                    <option value="petugas"
                                        <?= ($_POST['role'] ?? '') === 'petugas' ? 'selected' : '' ?>>
                                        Petugas
                                    </option>

                                    <option value="peminjam"
                                        <?= ($_POST['role'] ?? '') === 'peminjam' ? 'selected' : '' ?>>
                                        Peminjam
                                    </option>

                                </select>

                            </div>

                        </div>

                        <!-- PASSWORD -->

                        <div class="form-group">

                            <label for="password">Password</label>

                            <div class="input-wrapper">

                                <svg viewBox="0 0 24 24" fill="none"
                                     stroke="currentColor" stroke-width="1.8"
                                     stroke-linecap="round"
                                     stroke-linejoin="round">
                                    <rect x="4" y="10" width="16" height="11" rx="2"/>
                                    <path d="M8 10V7a4 4 0 0 1 8 0v3"/>
                                    <path d="M12 14v3"/>
                                </svg>

                                <input
                                    type="password"
                                    id="password"
                                    name="password"
                                    placeholder="Minimal 8 karakter"
                                    autocomplete="new-password"
                                    required
                                >

                                <button
                                    type="button"
                                    class="password-toggle"
                                    data-target="password"
                                    aria-label="Tampilkan password"
                                >
                                    <svg viewBox="0 0 24 24" fill="none"
                                         stroke="currentColor" stroke-width="1.8"
                                         stroke-linecap="round">
                                        <path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/>
                                        <circle cx="12" cy="12" r="3"/>
                                    </svg>
                                </button>

                            </div>

                        </div>

                        <!-- KONFIRMASI PASSWORD -->

                        <div class="form-group">

                            <label for="konfirmasi_password">Konfirmasi Password</label>

                            <div class="input-wrapper">

                                <svg viewBox="0 0 24 24" fill="none"
                                     stroke="currentColor" stroke-width="1.8"
                                     stroke-linecap="round"
                                     stroke-linejoin="round">
                                    <rect x="4" y="10" width="16" height="11" rx="2"/>
                                    <path d="M8 10V7a4 4 0 0 1 8 0v3"/>
                                    <path d="m9 16 2 2 4-4"/>
                                </svg>

                                <input
                                    type="password"
                                    id="konfirmasi_password"
                                    name="konfirmasi_password"
                                    placeholder="Ulangi password"
                                    autocomplete="new-password"
                                    required
                                >

                                <button
                                    type="button"
                                    class="password-toggle"
                                    data-target="konfirmasi_password"
                                    aria-label="Tampilkan konfirmasi password"
                                >
                                    <svg viewBox="0 0 24 24" fill="none"
                                         stroke="currentColor" stroke-width="1.8"
                                         stroke-linecap="round">
                                        <path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/>
                                        <circle cx="12" cy="12" r="3"/>
                                    </svg>
                                </button>

                            </div>

                        </div>

                    </div>

                    <div class="role-info">
                        <strong>Informasi akun:</strong><br>
                        Petugas harus menunggu verifikasi admin sebelum dapat login.
                        Peminjam dapat langsung menggunakan akun setelah registrasi.
                    </div>

                    <button type="submit" class="register-button">
                        Daftar Sekarang
                    </button>

                </form>

                <div class="login-text">
                    Sudah memiliki akun?
                    <a href="login.php">Login di sini</a>
                </div>

            <?php endif; ?>

        </div>

        <div class="footer-text">
            &copy; <?= date('Y') ?> Sistem Peminjaman Alat. All rights reserved.
        </div>

    </section>

    <!-- SISI KANAN: GAMBAR -->

    <section class="register-right">

        <div class="image-overlay"></div>

        <div class="image-caption">

            <div class="caption-line"></div>

            <h2>Start Your Journey.</h2>

            <p>
                Bergabunglah dan nikmati kemudahan pengelolaan
                peminjaman alat laboratorium dalam satu sistem
                yang praktis dan terorganisir.
            </p>

        </div>

    </section>

</div>

<script>
    // Fitur tampil/sembunyikan password
    document.querySelectorAll('.password-toggle').forEach(button => {

        button.addEventListener('click', function () {

            const target = document.getElementById(
                this.dataset.target
            );

            const isPassword = target.type === 'password';

            target.type = isPassword ? 'text' : 'password';

            this.innerHTML = isPassword
                ? `<svg viewBox="0 0 24 24" fill="none"
                    stroke="currentColor" stroke-width="1.8"
                    stroke-linecap="round" stroke-linejoin="round">
                    <path d="M3 3l18 18"/>
                    <path d="M10.6 10.6a2 2 0 0 0 2.8 2.8"/>
                    <path d="M9.9 5.2A10.8 10.8 0 0 1 12 5
                    c6.4 0 10 7 10 7a15.7 15.7 0 0 1-3.2 4.1"/>
                    <path d="M6.2 6.2C3.5 8 2 12 2 12s3.6 7 10 7
                    c1.4 0 2.7-.3 3.8-.8"/>
                   </svg>`
                : `<svg viewBox="0 0 24 24" fill="none"
                    stroke="currentColor" stroke-width="1.8"
                    stroke-linecap="round" stroke-linejoin="round">
                    <path d="M2 12s3.6-7 10-7 10 7 10 7
                    -3.6 7-10 7S2 12 2 12Z"/>
                    <circle cx="12" cy="12" r="3"/>
                   </svg>`;

            this.setAttribute(
                'aria-label',
                isPassword ? 'Sembunyikan password' : 'Tampilkan password'
            );

        });

    });
</script>

</body>
</html>
