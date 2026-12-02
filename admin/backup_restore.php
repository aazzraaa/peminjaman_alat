<?php
ob_start();
session_start();
require_once "../config/koneksi.php";

// ==========================================
// PROTEKSI ADMIN
// ==========================================

if (
    !isset($_SESSION['id_user']) ||
    ($_SESSION['role'] ?? '') !== 'admin'
) {
    header("Location: ../auth/login.php");
    exit;
}

mysqli_set_charset($conn, "utf8mb4");

$error = "";
$success = "";

// ==========================================
// CSRF TOKEN
// ==========================================

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// ==========================================
// FUNGSI ESCAPE NAMA TABEL
// ==========================================

function escapeIdentifier($name)
{
    return '`' . str_replace('`', '``', $name) . '`';
}

// ==========================================
// FUNGSI MENCARI PEMBATAS SQL
// ==========================================

function findSqlDelimiter($sql, $delimiter)
{
    $length = strlen($sql);
    $delimiterLength = strlen($delimiter);

    $quote = null;
    $lineComment = false;
    $blockComment = false;

    for ($i = 0; $i < $length; $i++) {

        $char = $sql[$i];
        $next = $sql[$i + 1] ?? '';

        if ($lineComment) {
            if ($char === "\n") {
                $lineComment = false;
            }
            continue;
        }

        if ($blockComment) {
            if ($char === '*' && $next === '/') {
                $blockComment = false;
                $i++;
            }
            continue;
        }

        if ($quote !== null) {

            if ($char === '\\') {
                $i++;
                continue;
            }

            if ($char === $quote) {

                if (($sql[$i + 1] ?? '') === $quote) {
                    $i++;
                    continue;
                }

                $quote = null;
            }

            continue;
        }

        if ($char === "'" || $char === '"' || $char === '`') {
            $quote = $char;
            continue;
        }

        if (
            $char === '-' &&
            $next === '-' &&
            (
                !isset($sql[$i + 2]) ||
                ctype_space($sql[$i + 2])
            )
        ) {
            $lineComment = true;
            $i++;
            continue;
        }

        if ($char === '#') {
            $lineComment = true;
            continue;
        }

        if ($char === '/' && $next === '*') {
            $blockComment = true;
            $i++;
            continue;
        }

        if (
            substr($sql, $i, $delimiterLength) === $delimiter
        ) {
            return $i;
        }
    }

    return false;
}

// ==========================================
// FUNGSI MEMBACA FILE SQL
// ==========================================

function splitSqlStatements($sql)
{
    $delimiter = ';';
    $buffer = '';
    $statements = [];

    $lines = preg_split('/\R/', $sql);

    foreach ($lines as $line) {

        if (
            preg_match(
                '/^\s*DELIMITER\s+(.+?)\s*$/i',
                $line,
                $matches
            )
        ) {
            $delimiter = $matches[1];
            continue;
        }

        $buffer .= $line . "\n";

        while (
            ($position = findSqlDelimiter($buffer, $delimiter)) !== false
        ) {

            $statement = trim(
                substr($buffer, 0, $position)
            );

            $buffer = substr(
                $buffer,
                $position + strlen($delimiter)
            );

            if ($statement !== '') {
                $statements[] = $statement;
            }
        }
    }

    $remaining = trim($buffer);

    if ($remaining !== '') {
        $statements[] = $remaining;
    }

    return $statements;
}

// ==========================================
// PROSES BACKUP DATABASE
// ==========================================

if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    ($_POST['action'] ?? '') === 'backup'
) {

    if (
        !isset($_POST['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])
    ) {
        die("Permintaan tidak valid.");
    }

    try {

        $databaseResult = mysqli_query(
            $conn,
            "SELECT DATABASE() AS db_name"
        );

        $databaseData = mysqli_fetch_assoc($databaseResult);
        $databaseName = $databaseData['db_name'];

        if (!$databaseName) {
            throw new Exception("Database tidak ditemukan.");
        }

        $sql = "";

        $sql .= "-- BACKUP PEMINJAMAN ALAT SEKOLAH\n";
        $sql .= "-- Database: " . $databaseName . "\n";
        $sql .= "-- Tanggal: " . date('Y-m-d H:i:s') . "\n\n";

        $sql .= "SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\n";
        $sql .= "SET FOREIGN_KEY_CHECKS = 0;\n\n";

        // Ambil seluruh tabel
        $tablesResult = mysqli_query(
            $conn,
            "SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'"
        );

        $tables = [];

        while ($row = mysqli_fetch_row($tablesResult)) {
            $tables[] = $row[0];
        }

        // Hapus tabel lama saat proses restore
        foreach ($tables as $table) {

            $sql .= "DROP TABLE IF EXISTS "
                . escapeIdentifier($table)
                . ";\n";
        }

        $sql .= "\n";

        // ==================================
        // BACKUP STRUKTUR DAN DATA TABEL
        // ==================================

        foreach ($tables as $table) {

            $escapedTable = escapeIdentifier($table);

            $createResult = mysqli_query(
                $conn,
                "SHOW CREATE TABLE " . $escapedTable
            );

            $createData = mysqli_fetch_assoc($createResult);

            $createSql = $createData['Create Table'];

            $sql .= "-- Struktur tabel: " . $table . "\n";
            $sql .= $createSql . ";\n\n";

            // Ambil seluruh data tabel
            $dataResult = mysqli_query(
                $conn,
                "SELECT * FROM " . $escapedTable
            );

            $fields = mysqli_fetch_fields($dataResult);

            $columns = [];

            foreach ($fields as $field) {
                $columns[] = escapeIdentifier($field->name);
            }

            $columnSql = implode(', ', $columns);

            while ($data = mysqli_fetch_assoc($dataResult)) {

                $values = [];

                foreach ($data as $value) {

                    if ($value === null) {
                        $values[] = "NULL";
                    } else {
                        $values[] = "'" .
                            mysqli_real_escape_string($conn, $value) .
                            "'";
                    }
                }

                $sql .= "INSERT INTO "
                    . $escapedTable
                    . " ("
                    . $columnSql
                    . ") VALUES ("
                    . implode(', ', $values)
                    . ");\n";
            }

            $sql .= "\n";
        }

        // ==================================
        // BACKUP TRIGGER
        // ==================================

        $triggerResult = mysqli_query(
            $conn,
            "SHOW TRIGGERS"
        );

        while ($trigger = mysqli_fetch_assoc($triggerResult)) {

            $triggerName = $trigger['Trigger'];

            $triggerQuery = mysqli_query(
                $conn,
                "SHOW CREATE TRIGGER "
                . escapeIdentifier($triggerName)
            );

            $triggerData = mysqli_fetch_assoc($triggerQuery);

            $triggerSql = $triggerData['SQL Original Statement']
                ?? '';

            if ($triggerSql !== '') {

                // Hilangkan DEFINER agar lebih mudah
                // dipulihkan pada server yang berbeda.
                $triggerSql = preg_replace(
                    '/DEFINER\s*=\s*`?[^`@\s]+`?@`?[^`\s]+`?/i',
                    '',
                    $triggerSql
                );

                $sql .= "-- Trigger: " . $triggerName . "\n";
                $sql .= "DELIMITER ;;\n";
                $sql .= $triggerSql . ";;\n";
                $sql .= "DELIMITER ;\n\n";
            }
        }

        $sql .= "SET FOREIGN_KEY_CHECKS = 1;\n";

        $fileName = 'backup_peminjaman_alat_'
            . date('Y-m-d_H-i-s')
            . '.sql';

        // Bersihkan output tidak sengaja agar file SQL tidak diawali
        // whitespace dari file PHP/include lain.
        if (ob_get_level() > 0) {
            ob_clean();
        }

        header('Content-Type: application/sql; charset=utf-8');

        header(
            'Content-Disposition: attachment; filename="' .
            $fileName . '"'
        );

        header('Content-Length: ' . strlen($sql));

        echo $sql;
        exit;

    } catch (Throwable $e) {

        die(
            "Backup gagal: " .
            htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8')
        );
    }
}

// ==========================================
// PROSES RESTORE DATABASE
// ==========================================

if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    ($_POST['action'] ?? '') === 'restore'
) {

    if (
        !isset($_POST['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])
    ) {
        $error = "Permintaan tidak valid.";
    } elseif (
        ($_POST['konfirmasi_restore'] ?? '') !== 'RESTORE'
    ) {
        $error = "Ketik RESTORE untuk mengonfirmasi pemulihan database.";
    } elseif (
        !isset($_FILES['file_backup']) ||
        $_FILES['file_backup']['error'] !== UPLOAD_ERR_OK
    ) {
        $error = "Silakan pilih file backup yang valid.";
    } else {

        $file = $_FILES['file_backup'];

        if ($file['size'] > 20 * 1024 * 1024) {

            $error = "Ukuran file maksimal 20 MB.";

        } elseif (
            strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)) !== 'sql'
        ) {

            $error = "File harus berformat .sql.";

        } else {

            $content = file_get_contents($file['tmp_name']);

            if ($content === false) {

                $error = "File backup tidak dapat dibaca.";

            } else {

                // Hilangkan BOM UTF-8 dan whitespace di awal file.
                // File backup lama mungkin memiliki baris kosong sebelum header.
                $content = preg_replace('/^\\xEF\\xBB\\xBF/', '', $content);
                $content = ltrim($content);

                if (
                    strpos($content, '-- BACKUP PEMINJAMAN ALAT SEKOLAH') !== 0
                ) {

                    $error = "File bukan backup yang dibuat oleh sistem ini.";

                } else {

                try {

                    $statements = splitSqlStatements($content);

                    if (count($statements) < 2) {
                        throw new Exception("Isi file backup tidak valid.");
                    }

                    mysqli_query($conn, "SET FOREIGN_KEY_CHECKS = 0");

                    foreach ($statements as $statement) {

                        mysqli_query($conn, $statement);
                    }

                    mysqli_query($conn, "SET FOREIGN_KEY_CHECKS = 1");

                    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

                    $success = "Database berhasil dipulihkan dari file backup.";

                } catch (Throwable $e) {

                    mysqli_query($conn, "SET FOREIGN_KEY_CHECKS = 1");

                    $error = "Restore gagal: " . $e->getMessage();
                }
                }
            }
        }
    }
}

// ==========================================
// INFORMASI DATABASE
// ==========================================

$databaseInfo = mysqli_query(
    $conn,
    "SELECT DATABASE() AS db_name"
);

$database = mysqli_fetch_assoc($databaseInfo);

$tableInfo = mysqli_query(
    $conn,
    "SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'"
);

$totalTabel = mysqli_num_rows($tableInfo);

$totalTrigger = mysqli_num_rows(
    mysqli_query($conn, "SHOW TRIGGERS")
);

?>

<!DOCTYPE html>
<html lang="id">
<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Backup & Restore | Admin</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">

    <script src="https://unpkg.com/lucide@latest"></script>

    <style>

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            background: #f7f5f2;
            font-family: 'DM Sans', sans-serif;
            color: #35251e;
        }

        .main-content {
            margin-left: 265px;
            padding: 35px;
            min-height: 100vh;
        }

        .page-header {
            margin-bottom: 28px;
        }

        .page-header h1 {
            font-size: 26px;
            font-weight: 800;
            color: #35251e;
            margin-bottom: 8px;
        }

        .page-header p {
            color: #938174;
            font-size: 13px;
            line-height: 1.7;
        }

        .breadcrumb {
            font-size: 12px;
            color: #a28d7d;
            margin-bottom: 12px;
        }

        .breadcrumb span {
            color: #35251e;
            font-weight: 700;
        }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 18px;
            margin-bottom: 25px;
        }

        .stat-card {
            background: white;
            padding: 21px;
            border-radius: 13px;
            border: 1px solid #eee7e1;
            display: flex;
            align-items: center;
            gap: 15px;
        }

        .stat-icon {
            width: 46px;
            height: 46px;
            border-radius: 12px;
            background: #f2e9e0;
            color: #8a674b;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }

        .stat-icon svg {
            width: 22px;
            height: 22px;
        }

        .stat-info span {
            display: block;
            font-size: 12px;
            color: #a08d80;
            margin-bottom: 5px;
        }

        .stat-info strong {
            font-size: 20px;
            color: #35251e;
        }

        .content-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 20px;
        }

        .panel {
            background: white;
            border: 1px solid #eee7e1;
            border-radius: 14px;
            padding: 25px;
            box-shadow: 0 4px 15px rgba(53,37,30,.025);
        }

        .panel-header {
            display: flex;
            align-items: center;
            gap: 13px;
            margin-bottom: 20px;
        }

        .panel-icon {
            width: 45px;
            height: 45px;
            background: #f2e9e0;
            color: #8a674b;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .panel-icon svg {
            width: 22px;
            height: 22px;
        }

        .panel-header h2 {
            font-size: 16px;
            margin-bottom: 5px;
        }

        .panel-header p {
            font-size: 11px;
            color: #a08d80;
        }

        .panel-description {
            font-size: 13px;
            color: #8b817a;
            line-height: 1.8;
            margin-bottom: 22px;
        }

        .feature-list {
            list-style: none;
            margin-bottom: 25px;
        }

        .feature-list li {
            display: flex;
            align-items: center;
            gap: 10px;
            margin-bottom: 13px;
            font-size: 12px;
            color: #6e625a;
        }

        .feature-list svg {
            width: 16px;
            height: 16px;
            color: #78916b;
            flex-shrink: 0;
        }

        .primary-button {
            width: 100%;
            min-height: 46px;
            border: none;
            border-radius: 8px;
            background: #35251e;
            color: white;
            font-family: inherit;
            font-size: 13px;
            font-weight: 700;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 9px;
            transition: .2s;
        }

        .primary-button:hover {
            background: #76513c;
            transform: translateY(-1px);
        }

        .primary-button svg {
            width: 18px;
            height: 18px;
        }

        .restore-panel {
            border-color: #e8ddd3;
        }

        .warning-box {
            background: #fff7ed;
            border: 1px solid #f2dfc6;
            color: #986d3f;
            padding: 13px;
            border-radius: 8px;
            font-size: 11px;
            line-height: 1.7;
            margin-bottom: 20px;
        }

        .warning-box strong {
            display: block;
            margin-bottom: 3px;
        }

        .form-group {
            margin-bottom: 17px;
        }

        .form-group label {
            display: block;
            font-size: 12px;
            font-weight: 700;
            margin-bottom: 9px;
            color: #51433a;
        }

        .file-input {
            width: 100%;
            padding: 12px;
            border: 1px dashed #cdb9a8;
            background: #fcfaf8;
            border-radius: 8px;
            font-family: inherit;
            font-size: 12px;
            color: #806b5b;
        }

        .text-input {
            width: 100%;
            height: 43px;
            padding: 0 13px;
            border: 1px solid #e2d9d2;
            border-radius: 7px;
            outline: none;
            font-family: inherit;
            font-size: 12px;
        }

        .text-input:focus,
        .file-input:focus {
            border-color: #8a674b;
        }

        .message {
            padding: 14px 16px;
            border-radius: 9px;
            margin-bottom: 20px;
            font-size: 13px;
            line-height: 1.6;
        }

        .message.success {
            background: #eaf4e6;
            border: 1px solid #cddfc6;
            color: #48633c;
        }

        .message.error {
            background: #fff0ee;
            border: 1px solid #f2d1cb;
            color: #a13d32;
        }

        .info-panel {
            margin-top: 22px;
            background: #f1eee9;
            border-radius: 11px;
            padding: 19px 21px;
        }

        .info-panel h3 {
            font-size: 13px;
            margin-bottom: 9px;
        }

        .info-panel p {
            font-size: 12px;
            color: #82756c;
            line-height: 1.8;
        }

        @media(max-width: 1100px) {
            .content-grid {
                grid-template-columns: 1fr;
            }
        }

        @media(max-width: 768px) {
            .main-content {
                margin-left: 220px;
                padding: 22px;
            }

            .stats-grid {
                grid-template-columns: 1fr;
            }
        }

        @media(max-width: 520px) {
            .main-content {
                margin-left: 0;
                padding: 20px 15px;
            }

            .page-header h1 {
                font-size: 22px;
            }
        }

    </style>

</head>

<body>

<?php include "sidebar.php"; ?>

<main class="main-content">

    <div class="page-header">

        <div class="breadcrumb">
            Dashboard / <span>Backup & Restore</span>
        </div>

        <h1>Backup & Restore</h1>

        <p>
            Kelola pencadangan dan pemulihan database sistem peminjaman alat.
        </p>

    </div>

    <?php if ($success !== ""): ?>
        <div class="message success">
            <i data-lucide="check-circle" style="width:17px;vertical-align:middle;margin-right:6px;"></i>
            <?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <?php if ($error !== ""): ?>
        <div class="message error">
            <i data-lucide="alert-circle" style="width:17px;vertical-align:middle;margin-right:6px;"></i>
            <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <!-- INFORMASI DATABASE -->

    <div class="stats-grid">

        <div class="stat-card">

            <div class="stat-icon">
                <i data-lucide="database"></i>
            </div>

            <div class="stat-info">
                <span>Nama Database</span>
                <strong style="font-size:15px;">
                    <?= htmlspecialchars($database['db_name'] ?? '-') ?>
                </strong>
            </div>

        </div>

        <div class="stat-card">

            <div class="stat-icon">
                <i data-lucide="table"></i>
            </div>

            <div class="stat-info">
                <span>Total Tabel</span>
                <strong><?= $totalTabel ?></strong>
            </div>

        </div>

        <div class="stat-card">

            <div class="stat-icon">
                <i data-lucide="workflow"></i>
            </div>

            <div class="stat-info">
                <span>Total Trigger</span>
                <strong><?= $totalTrigger ?></strong>
            </div>

        </div>

    </div>

    <div class="content-grid">

        <!-- PANEL BACKUP -->

        <section class="panel">

            <div class="panel-header">

                <div class="panel-icon">
                    <i data-lucide="database-backup"></i>
                </div>

                <div>
                    <h2>Backup Database</h2>
                    <p>Cadangkan seluruh data sistem</p>
                </div>

            </div>

            <p class="panel-description">
                Buat salinan database untuk menjaga keamanan data
                peminjaman alat. File backup dapat disimpan di komputer
                dan digunakan kembali ketika dibutuhkan.
            </p>

            <ul class="feature-list">

                <li>
                    <i data-lucide="check-circle-2"></i>
                    Struktur seluruh tabel database
                </li>

                <li>
                    <i data-lucide="check-circle-2"></i>
                    Seluruh data yang tersimpan
                </li>

                <li>
                    <i data-lucide="check-circle-2"></i>
                    Struktur dan definisi trigger
                </li>

                <li>
                    <i data-lucide="check-circle-2"></i>
                    Format file SQL
                </li>

            </ul>

            <form method="POST">

                <input type="hidden" name="action" value="backup">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>"
                >

                <button type="submit" class="primary-button">

                    <i data-lucide="download"></i>
                    Download Backup Database

                </button>

            </form>

        </section>

        <!-- PANEL RESTORE -->

        <section class="panel restore-panel">

            <div class="panel-header">

                <div class="panel-icon">
                    <i data-lucide="database-restore"></i>
                </div>

                <div>
                    <h2>Restore Database</h2>
                    <p>Pulihkan database dari file backup</p>
                </div>

            </div>

            <p class="panel-description">
                Gunakan file backup SQL yang sebelumnya dibuat
                oleh sistem untuk mengembalikan database.
            </p>

            <div class="warning-box">

                <strong>Perhatian!</strong>

                Proses restore akan menghapus tabel lama dan menggantinya
                dengan data dari file backup. Pastikan file yang dipilih
                benar sebelum melanjutkan.

            </div>

            <form
                method="POST"
                enctype="multipart/form-data"
                id="restoreForm"
            >

                <input type="hidden" name="action" value="restore">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>"
                >

                <div class="form-group">

                    <label for="file_backup">
                        Pilih File Backup (.sql)
                    </label>

                    <input
                        type="file"
                        name="file_backup"
                        id="file_backup"
                        class="file-input"
                        accept=".sql"
                        required
                    >

                </div>

                <div class="form-group">

                    <label for="konfirmasi_restore">
                        Ketik RESTORE untuk konfirmasi
                    </label>

                    <input
                        type="text"
                        name="konfirmasi_restore"
                        id="konfirmasi_restore"
                        class="text-input"
                        placeholder="Ketik RESTORE"
                        autocomplete="off"
                        required
                    >

                </div>

                <button
                    type="submit"
                    class="primary-button"
                    onclick="return confirmRestore()"
                >

                    <i data-lucide="upload"></i>
                    Pulihkan Database

                </button>

            </form>

        </section>

    </div>

    <div class="info-panel">

        <h3>
            <i data-lucide="info" style="width:16px;vertical-align:middle;margin-right:5px;"></i>
            Informasi Backup & Restore
        </h3>

        <p>
            File backup disimpan melalui proses download ke komputer admin.
            Simpan file tersebut di tempat yang aman dan jangan membagikannya
            kepada pihak yang tidak berwenang. File backup dapat berisi
            username, data pengguna, dan informasi transaksi.
        </p>

        <p style="margin-top:8px;">
            Batas ukuran file restore saat ini adalah 20 MB.
            Proses restore sebaiknya dilakukan setelah membuat backup
            terbaru dari database yang sedang digunakan.
        </p>

    </div>

</main>

<script>

    lucide.createIcons();

    function confirmRestore() {

        const file = document.getElementById('file_backup');
        const confirmation = document.getElementById('konfirmasi_restore');

        if (!file.files.length) {
            alert('Silakan pilih file backup terlebih dahulu.');
            return false;
        }

        if (confirmation.value.trim() !== 'RESTORE') {
            alert('Ketik RESTORE dengan benar untuk melanjutkan.');
            return false;
        }

        return confirm(
            'PERINGATAN!\n\n' +
            'Database yang sedang digunakan akan diganti dengan isi file backup.\n\n' +
            'Pastikan Anda sudah membuat backup terbaru.\n\n' +
            'Apakah Anda yakin ingin melanjutkan?'
        );
    }

</script>

</body>
</html>
