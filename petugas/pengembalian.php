
<?php
session_start();
require_once __DIR__ . '/../config/koneksi.php';

// =====================================================
// PROTEKSI PETUGAS
// =====================================================
if (
    !isset($_SESSION['id_user']) ||
    ($_SESSION['role'] ?? '') !== 'petugas'
) {
    header('Location: ../auth/login.php');
    exit;
}

$idPetugas = (int) $_SESSION['id_user'];

// =====================================================
// FUNGSI BANTU
// =====================================================
function e($value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function rupiah($angka): string {
    return 'Rp ' . number_format((float)$angka, 0, ',', '.');
}

function tanggal($value): string {
    return $value ? date('d/m/Y', strtotime($value)) : '-';
}

function redirectPengembalian(string $pesan, string $tipe = 'success'): void {
    $_SESSION['flash_pengembalian'] = $pesan;
    $_SESSION['flash_tipe_pengembalian'] = $tipe;
    header('Location: pengembalian.php');
    exit;
}

function ambilJenisDenda(mysqli $conn): array {
    $result = mysqli_query(
        $conn,
        "SELECT id_jenis_denda, nama_denda, kategori, nominal, satuan
         FROM jenis_denda
         WHERE status = 'aktif'
         ORDER BY kategori, nama_denda"
    );

    return $result ? mysqli_fetch_all($result, MYSQLI_ASSOC) : [];
}

// =====================================================
// CSRF
// =====================================================
if (empty($_SESSION['csrf_pengembalian'])) {
    $_SESSION['csrf_pengembalian'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['csrf_pengembalian'];

// =====================================================
// FLASH MESSAGE
// =====================================================
$pesan = $_SESSION['flash_pengembalian'] ?? '';
$tipePesan = $_SESSION['flash_tipe_pengembalian'] ?? 'success';

unset(
    $_SESSION['flash_pengembalian'],
    $_SESSION['flash_tipe_pengembalian']
);

$jenisDenda = ambilJenisDenda($conn);

// =====================================================
// PROSES PENGEMBALIAN
// =====================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';

    if (!hash_equals($csrfToken, $token)) {
        redirectPengembalian('Sesi keamanan tidak valid. Silakan muat ulang halaman.', 'error');
    }

    $idPeminjaman = (int)($_POST['id_peminjaman'] ?? 0);
    $catatan = trim($_POST['catatan'] ?? '');
    $kondisiInput = $_POST['kondisi'] ?? [];
    $jenisDendaInput = $_POST['jenis_denda'] ?? [];

    // Tanggal ditentukan server, bukan dari input browser.
    $tanggalKembali = date('Y-m-d');

    if ($idPeminjaman <= 0) {
        redirectPengembalian('Data peminjaman tidak valid.', 'error');
    }

    if (!is_array($kondisiInput) || !is_array($jenisDendaInput)) {
        redirectPengembalian('Data kondisi alat tidak valid.', 'error');
    }

    if (strlen($catatan) > 255) {
        redirectPengembalian('Catatan maksimal 255 karakter.', 'error');
    }

    mysqli_begin_transaction($conn);

    try {
        // -------------------------------------------------
        // KUNCI TRANSAKSI PEMINJAMAN
        // -------------------------------------------------
        $stmt = mysqli_prepare(
            $conn,
            "SELECT id_peminjaman, status, tgl_kembali_rencana
             FROM peminjaman
             WHERE id_peminjaman = ?
             FOR UPDATE"
        );

        mysqli_stmt_bind_param($stmt, 'i', $idPeminjaman);
        mysqli_stmt_execute($stmt);
        $peminjaman = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);

        if (!$peminjaman) {
            throw new Exception('Data peminjaman tidak ditemukan.');
        }

        if ($peminjaman['status'] !== 'disetujui') {
            throw new Exception('Peminjaman ini tidak sedang menunggu pengembalian.');
        }

        // -------------------------------------------------
        // CEK APAKAH SUDAH PERNAH DIKEMBALIKAN
        // -------------------------------------------------
        $stmt = mysqli_prepare(
            $conn,
            "SELECT id_pengembalian
             FROM pengembalian
             WHERE id_peminjaman = ?
             FOR UPDATE"
        );

        mysqli_stmt_bind_param($stmt, 'i', $idPeminjaman);
        mysqli_stmt_execute($stmt);
        $sudahKembali = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);

        if ($sudahKembali) {
            throw new Exception('Pengembalian untuk peminjaman ini sudah tercatat.');
        }

        // -------------------------------------------------
        // AMBIL DETAIL ALAT
        // -------------------------------------------------
        $stmt = mysqli_prepare(
            $conn,
            "SELECT
                dp.id_detail,
                dp.id_alat,
                dp.jumlah,
                dp.jumlah_kembali,
                a.nama_alat,
                a.kode_alat
             FROM detail_peminjaman dp
             JOIN alat a ON a.id_alat = dp.id_alat
             WHERE dp.id_peminjaman = ?
             ORDER BY dp.id_detail
             FOR UPDATE"
        );

        mysqli_stmt_bind_param($stmt, 'i', $idPeminjaman);
        mysqli_stmt_execute($stmt);
        $detailList = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
        mysqli_stmt_close($stmt);

        if (!$detailList) {
            throw new Exception('Detail alat pada peminjaman ini tidak ditemukan.');
        }

        // -------------------------------------------------
        // HITUNG KETERLAMBATAN
        // -------------------------------------------------
        $tglRencana = new DateTime($peminjaman['tgl_kembali_rencana']);
        $tglAktual = new DateTime($tanggalKembali);

        $hariTerlambat = $tglAktual > $tglRencana
            ? (int)$tglRencana->diff($tglAktual)->days
            : 0;

        // -------------------------------------------------
        // AMBIL ATURAN DENDA TERLAMBAT
        // -------------------------------------------------
        $aturanTerlambat = null;

        if ($hariTerlambat > 0) {
            $stmt = mysqli_prepare(
                $conn,
                "SELECT id_jenis_denda, nama_denda, nominal, satuan
                 FROM jenis_denda
                 WHERE kategori = 'terlambat'
                   AND status = 'aktif'
                   AND satuan = 'per_hari'
                 ORDER BY nominal DESC
                 LIMIT 1"
            );

            mysqli_stmt_execute($stmt);
            $aturanTerlambat = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
            mysqli_stmt_close($stmt);
        }

        // -------------------------------------------------
        // VALIDASI KONDISI SETIAP ALAT
        // -------------------------------------------------
        $detailDiproses = [];

        $prioritasKondisi = [
            'baik' => 1,
            'rusak ringan' => 2,
            'rusak berat' => 3,
            'hilang' => 4
        ];

        $kondisiTerburuk = 'baik';

        foreach ($detailList as $detail) {
            $idDetail = (int)$detail['id_detail'];
            $idAlat = (int)$detail['id_alat'];

            $sisa = (int)$detail['jumlah'] - (int)$detail['jumlah_kembali'];

            if ($sisa <= 0) {
                continue;
            }

            $kondisi = $kondisiInput[$idDetail] ?? '';

            if (!isset($prioritasKondisi[$kondisi])) {
                throw new Exception(
                    'Pilih kondisi untuk alat "' . $detail['nama_alat'] . '".'
                );
            }

            if ($prioritasKondisi[$kondisi] > $prioritasKondisi[$kondisiTerburuk]) {
                $kondisiTerburuk = $kondisi;
            }

            $aturan = null;
            $idJenisDenda = (int)($jenisDendaInput[$idDetail] ?? 0);

            if (in_array($kondisi, ['rusak ringan', 'rusak berat', 'hilang'], true)) {
                if ($idJenisDenda <= 0) {
                    throw new Exception(
                        'Pilih aturan denda untuk alat "' . $detail['nama_alat'] . '".'
                    );
                }

                $kategoriDiperlukan = $kondisi === 'hilang'
                    ? 'kehilangan'
                    : 'kerusakan';

                $stmt = mysqli_prepare(
                    $conn,
                    "SELECT id_jenis_denda, nama_denda, kategori, nominal, satuan
                     FROM jenis_denda
                     WHERE id_jenis_denda = ?
                       AND status = 'aktif'
                     LIMIT 1"
                );

                mysqli_stmt_bind_param($stmt, 'i', $idJenisDenda);
                mysqli_stmt_execute($stmt);
                $aturan = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
                mysqli_stmt_close($stmt);

                if (!$aturan || $aturan['kategori'] !== $kategoriDiperlukan) {
                    throw new Exception(
                        'Aturan denda untuk "' . $detail['nama_alat'] .
                        '" tidak sesuai dengan kondisi alat.'
                    );
                }

                if (!in_array($aturan['satuan'], ['per_unit', 'tetap'], true)) {
                    throw new Exception(
                        'Aturan denda kerusakan atau kehilangan harus menggunakan satuan per unit atau tetap.'
                    );
                }
            }

            $detailDiproses[] = [
                'id_detail' => $idDetail,
                'id_alat' => $idAlat,
                'nama_alat' => $detail['nama_alat'],
                'jumlah' => $sisa,
                'kondisi' => $kondisi,
                'aturan' => $aturan
            ];
        }

        if (!$detailDiproses) {
            throw new Exception('Tidak ada alat yang perlu dikembalikan.');
        }

        // -------------------------------------------------
        // SIMPAN HEADER PENGEMBALIAN
        // -------------------------------------------------
        // Kolom kondisi_kembali tidak memiliki nilai "hilang".
        // Karena itu, jika ada alat hilang, header memakai "rusak berat".
        $kondisiHeader = $kondisiTerburuk === 'hilang'
            ? 'rusak berat'
            : $kondisiTerburuk;

        $stmt = mysqli_prepare(
            $conn,
            "INSERT INTO pengembalian
                (id_peminjaman, id_petugas, tgl_kembali,
                 kondisi_kembali, hari_terlambat, denda, catatan)
             VALUES (?, ?, ?, ?, ?, 0, ?)"
        );

        mysqli_stmt_bind_param(
            $stmt,
            'iissis',
            $idPeminjaman,
            $idPetugas,
            $tanggalKembali,
            $kondisiHeader,
            $hariTerlambat,
            $catatan
        );

        mysqli_stmt_execute($stmt);
        $idPengembalian = mysqli_insert_id($conn);
        mysqli_stmt_close($stmt);

        $totalDenda = 0;

        // -------------------------------------------------
        // SIMPAN DETAIL, UPDATE STOK, DAN DENDA
        // -------------------------------------------------
        foreach ($detailDiproses as $detail) {
            $idDetail = $detail['id_detail'];
            $idAlat = $detail['id_alat'];
            $jumlah = $detail['jumlah'];
            $kondisi = $detail['kondisi'];

            // Simpan detail pengembalian.
            $stmt = mysqli_prepare(
                $conn,
                "INSERT INTO detail_pengembalian
                    (id_pengembalian, id_detail, jumlah_kembali, kondisi, catatan)
                 VALUES (?, ?, ?, ?, ?)"
            );

            mysqli_stmt_bind_param(
                $stmt,
                'iiiss',
                $idPengembalian,
                $idDetail,
                $jumlah,
                $kondisi,
                $catatan
            );

            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);

            // Update jumlah yang telah dikembalikan.
            $stmt = mysqli_prepare(
                $conn,
                "UPDATE detail_peminjaman
                 SET jumlah_kembali = jumlah_kembali + ?
                 WHERE id_detail = ?
                   AND jumlah_kembali + ? <= jumlah"
            );

            mysqli_stmt_bind_param($stmt, 'iii', $jumlah, $idDetail, $jumlah);
            mysqli_stmt_execute($stmt);

            if (mysqli_stmt_affected_rows($stmt) !== 1) {
                mysqli_stmt_close($stmt);
                throw new Exception('Gagal memperbarui jumlah pengembalian alat.');
            }

            mysqli_stmt_close($stmt);

            // Stok hanya bertambah jika kondisi alat baik.
            if ($kondisi === 'baik') {
                $stmt = mysqli_prepare(
                    $conn,
                    "UPDATE alat SET stok = stok + ? WHERE id_alat = ?"
                );

                mysqli_stmt_bind_param($stmt, 'ii', $jumlah, $idAlat);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);
            }

            // Simpan denda kerusakan atau kehilangan.
            if ($detail['aturan']) {
                $aturan = $detail['aturan'];

                $idJenis = (int)$aturan['id_jenis_denda'];
                $nominal = (float)$aturan['nominal'];

                if ($aturan['satuan'] === 'per_unit') {
                    $jumlahDenda = $jumlah;
                    $subtotal = $nominal * $jumlah;
                } else {
                    $jumlahDenda = 1;
                    $subtotal = $nominal;
                }

                $keterangan = 'Denda ' . $aturan['nama_denda'] .
                    ' - ' . $detail['nama_alat'];

                $statusPembayaran = 'belum_bayar';

                $stmt = mysqli_prepare(
                    $conn,
                    "INSERT INTO denda
                        (id_pengembalian, id_jenis_denda, jumlah,
                         nominal_satuan, subtotal, keterangan, status_pembayaran)
                     VALUES (?, ?, ?, ?, ?, ?, ?)"
                );

                mysqli_stmt_bind_param(
                    $stmt,
                    'iiiddss',
                    $idPengembalian,
                    $idJenis,
                    $jumlahDenda,
                    $nominal,
                    $subtotal,
                    $keterangan,
                    $statusPembayaran
                );

                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);

                $totalDenda += $subtotal;
            }
        }

        // -------------------------------------------------
        // DENDA KETERLAMBATAN
        // -------------------------------------------------
        if ($hariTerlambat > 0 && $aturanTerlambat) {
            $idJenis = (int)$aturanTerlambat['id_jenis_denda'];
            $nominal = (float)$aturanTerlambat['nominal'];
            $subtotal = $hariTerlambat * $nominal;

            $keterangan = 'Denda keterlambatan ' . $hariTerlambat . ' hari';
            $statusPembayaran = 'belum_bayar';

            $stmt = mysqli_prepare(
                $conn,
                "INSERT INTO denda
                    (id_pengembalian, id_jenis_denda, jumlah,
                     nominal_satuan, subtotal, keterangan, status_pembayaran)
                 VALUES (?, ?, ?, ?, ?, ?, ?)"
            );

            mysqli_stmt_bind_param(
                $stmt,
                'iiiddss',
                $idPengembalian,
                $idJenis,
                $hariTerlambat,
                $nominal,
                $subtotal,
                $keterangan,
                $statusPembayaran
            );

            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);

            $totalDenda += $subtotal;
        }

        // -------------------------------------------------
        // UPDATE TOTAL DENDA
        // -------------------------------------------------
        $stmt = mysqli_prepare(
            $conn,
            "UPDATE pengembalian SET denda = ? WHERE id_pengembalian = ?"
        );

        mysqli_stmt_bind_param($stmt, 'di', $totalDenda, $idPengembalian);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        // ==========================================
// DEBUG SEBELUM UPDATE STATUS
// ==========================================

$debugStmt = mysqli_prepare(
    $conn,
    "SELECT id_peminjaman, status
     FROM peminjaman
     WHERE id_peminjaman = ?"
);

mysqli_stmt_bind_param($debugStmt, 'i', $idPeminjaman);
mysqli_stmt_execute($debugStmt);

$debugResult = mysqli_stmt_get_result($debugStmt);
$debugData = mysqli_fetch_assoc($debugResult);

mysqli_stmt_close($debugStmt);

if (!$debugData) {
    throw new Exception(
        'DEBUG: ID peminjaman tidak ditemukan. ID: ' . $idPeminjaman
    );
}

if ($debugData['status'] !== 'disetujui') {
    throw new Exception(
        'DEBUG: Status tidak sesuai. ID: ' . $debugData['id_peminjaman']
        . ', Status: ' . $debugData['status']
    );
}

       // ==========================================
// UPDATE STATUS PEMINJAMAN
// ==========================================

$stmt = mysqli_prepare(
    $conn,
    "UPDATE peminjaman
     SET status = 'dikembalikan'
     WHERE id_peminjaman = ?
       AND status = 'disetujui'"
);

if (!$stmt) {
    throw new Exception(
        'Gagal menyiapkan query UPDATE: ' . mysqli_error($conn)
    );
}

mysqli_stmt_bind_param($stmt, 'i', $idPeminjaman);

if (!mysqli_stmt_execute($stmt)) {
    $error = mysqli_stmt_error($stmt);
    mysqli_stmt_close($stmt);

    throw new Exception(
        'Query UPDATE gagal: ' . $error
    );
}

$affectedRows = mysqli_stmt_affected_rows($stmt);

mysqli_stmt_close($stmt);

if ($affectedRows !== 1) {
    throw new Exception(
        'Status peminjaman tidak berhasil diperbarui. Baris terdampak: '
        . $affectedRows
    );
}
        // -------------------------------------------------
        // LOG AKTIVITAS
        // -------------------------------------------------
        $aktivitas = 'Memproses Pengembalian';
        $keteranganLog = 'Petugas memproses pengembalian peminjaman #' .
            $idPeminjaman . '. Total denda: ' . rupiah($totalDenda);

        if ($hariTerlambat > 0 && !$aturanTerlambat) {
            $keteranganLog .= '. Aturan denda keterlambatan belum aktif.';
        }

        $stmt = mysqli_prepare(
            $conn,
            "INSERT INTO log_aktivitas (id_user, aktivitas, keterangan)
             VALUES (?, ?, ?)"
        );

        mysqli_stmt_bind_param($stmt, 'iss', $idPetugas, $aktivitas, $keteranganLog);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        mysqli_commit($conn);

        $pesanSukses = 'Pengembalian peminjaman #' . $idPeminjaman .
            ' berhasil diproses. Total denda: ' . rupiah($totalDenda);

        if ($hariTerlambat > 0 && !$aturanTerlambat) {
            $pesanSukses .= ' Perhatian: aturan denda keterlambatan belum aktif sehingga denda keterlambatan belum dihitung.';
        }

        redirectPengembalian($pesanSukses);

    } catch (Throwable $e) {
        mysqli_rollback($conn);
        redirectPengembalian($e->getMessage(), 'error');
    }
}

// =====================================================
// STATISTIK
// =====================================================
$statistik = [
    'menunggu' => 0,
    'terlambat' => 0,
    'selesai' => 0,
    'total_denda' => 0
];

$queryStatistik = mysqli_query(
    $conn,
    "SELECT
        COALESCE(SUM(CASE WHEN status = 'disetujui' THEN 1 ELSE 0 END), 0) AS menunggu,
        COALESCE(SUM(
            CASE WHEN status = 'disetujui'
                  AND tgl_kembali_rencana < CURDATE()
                 THEN 1 ELSE 0 END
        ), 0) AS terlambat
     FROM peminjaman"
);

if ($queryStatistik) {
    $hasil = mysqli_fetch_assoc($queryStatistik);
    $statistik['menunggu'] = (int)$hasil['menunggu'];
    $statistik['terlambat'] = (int)$hasil['terlambat'];
}

$querySelesai = mysqli_query($conn, "SELECT COUNT(*) AS total FROM pengembalian");
if ($querySelesai) {
    $statistik['selesai'] = (int)mysqli_fetch_assoc($querySelesai)['total'];
}

$queryDenda = mysqli_query($conn, "SELECT COALESCE(SUM(denda), 0) AS total FROM pengembalian");
if ($queryDenda) {
    $statistik['total_denda'] = (float)mysqli_fetch_assoc($queryDenda)['total'];
}

// =====================================================
// DAFTAR PEMINJAMAN YANG BELUM DIKEMBALIKAN
// =====================================================
$sql = "
    SELECT
        p.id_peminjaman,
        p.tgl_pinjam,
        p.tgl_kembali_rencana,
        p.tgl_pengajuan,
        u.nama_lengkap,
        u.username,
        u.no_telp,
        (
            SELECT COALESCE(SUM(dp.jumlah - dp.jumlah_kembali), 0)
            FROM detail_peminjaman dp
            WHERE dp.id_peminjaman = p.id_peminjaman
        ) AS sisa_unit
    FROM peminjaman p
    JOIN users u ON u.id_user = p.id_user
    WHERE p.status = 'disetujui'
      AND NOT EXISTS (
          SELECT 1
          FROM pengembalian pg
          WHERE pg.id_peminjaman = p.id_peminjaman
      )
    ORDER BY
        CASE WHEN p.tgl_kembali_rencana < CURDATE() THEN 1 ELSE 2 END,
        p.tgl_kembali_rencana ASC
";

$resultPeminjaman = mysqli_query($conn, $sql);

if (!$resultPeminjaman) {
    die('Gagal mengambil data peminjaman: ' . e(mysqli_error($conn)));
}

$peminjamanList = mysqli_fetch_all($resultPeminjaman, MYSQLI_ASSOC);

// =====================================================
// DETAIL ALAT
// =====================================================
$detailPeminjaman = [];

if ($peminjamanList) {
    $idList = array_map(
        fn($item) => (int)$item['id_peminjaman'],
        $peminjamanList
    );

    $idListSQL = implode(',', $idList);

    $queryDetail = mysqli_query(
        $conn,
        "SELECT
            dp.id_detail,
            dp.id_peminjaman,
            dp.jumlah,
            dp.jumlah_kembali,
            a.nama_alat,
            a.kode_alat
         FROM detail_peminjaman dp
         JOIN alat a ON a.id_alat = dp.id_alat
         WHERE dp.id_peminjaman IN ($idListSQL)
         ORDER BY dp.id_detail"
    );

    if ($queryDetail) {
        while ($detail = mysqli_fetch_assoc($queryDetail)) {
            $id = (int)$detail['id_peminjaman'];
            $detailPeminjaman[$id][] = $detail;
        }
    }
}
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pengembalian Alat | Petugas</title>

    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Playfair+Display:wght@600;700&display=swap" rel="stylesheet">
    <script src="https://unpkg.com/lucide@latest"></script>

    <style>
        * { box-sizing: border-box; }

        body {
            margin: 0;
            background: #f5f0e9;
            color: #493326;
            font-family: 'DM Sans', sans-serif;
        }

        .main-content {
            margin-left: 260px;
            min-height: 100vh;
            padding: 35px;
        }

        .header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 20px;
            margin-bottom: 27px;
        }

        .breadcrumb {
            color: #a18b7a;
            font-size: 11px;
            margin-bottom: 8px;
        }

        .header h1 {
            font-family: 'Playfair Display', serif;
            font-size: 29px;
            margin: 0 0 7px;
        }

        .header p {
            color: #978474;
            font-size: 12px;
            margin: 0;
        }

        .header-icon {
            width: 55px;
            height: 55px;
            border-radius: 15px;
            background: #76513c;
            color: white;
            display: flex;
            align-items: center;
            justify-content: center;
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
            border-radius: 12px;
            padding: 18px;
            display: flex;
            align-items: center;
            gap: 12px;
            min-width: 0;
        }

        .stat-icon {
            width: 43px;
            height: 43px;
            border-radius: 11px;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }

        .waiting { background: #fff0d7; color: #b47a25; }
        .late { background: #f8e3df; color: #b45c4e; }
        .done { background: #e2f0e4; color: #4c8959; }
        .money { background: #eee4dc; color: #76513c; }

        .stat-info small {
            display: block;
            color: #978474;
            font-size: 10px;
            margin-bottom: 5px;
        }

        .stat-info strong {
            font-size: 19px;
            font-weight: 800;
            overflow-wrap: anywhere;
        }

        .alert {
            padding: 13px 16px;
            border-radius: 9px;
            font-size: 12px;
            margin-bottom: 20px;
            display: flex;
            align-items: flex-start;
            gap: 10px;
            line-height: 1.6;
        }

        .alert.success {
            background: #e6f2e7;
            border: 1px solid #c9e2cc;
            color: #397448;
        }

        .alert.error {
            background: #f9e7e3;
            border: 1px solid #edc9c1;
            color: #a94438;
        }

        .info-box {
            display: flex;
            gap: 12px;
            align-items: flex-start;
            background: #fff8e9;
            border: 1px solid #f0dfbd;
            color: #85612f;
            border-radius: 11px;
            padding: 15px 17px;
            margin-bottom: 24px;
            font-size: 11px;
            line-height: 1.7;
        }

        .info-box strong {
            display: block;
            font-size: 12px;
            margin-bottom: 3px;
        }

        .section-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 15px;
        }

        .section-heading h3 {
            font-size: 16px;
            margin: 0;
        }

        .section-heading span {
            font-size: 11px;
            color: #978474;
        }

        .loan-card {
            background: #fffdf9;
            border: 1px solid #eee3d8;
            border-radius: 13px;
            margin-bottom: 17px;
            overflow: hidden;
        }

        .loan-header {
            padding: 18px 20px;
            border-bottom: 1px solid #eee3d8;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
        }

        .loan-id {
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .loan-id-icon {
            width: 39px;
            height: 39px;
            border-radius: 10px;
            background: #f0e3d7;
            color: #76513c;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .loan-id strong {
            display: block;
            font-size: 13px;
            margin-bottom: 4px;
        }

        .loan-id small {
            color: #978474;
            font-size: 10px;
        }

        .loan-status {
            padding: 6px 10px;
            border-radius: 20px;
            font-size: 9px;
            font-weight: 800;
            background: #e2f0e4;
            color: #43804f;
            white-space: nowrap;
        }

        .loan-body { padding: 20px; }

        .borrower-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 12px;
            margin-bottom: 21px;
        }

        .borrower-item {
            background: #f8f3ed;
            border-radius: 9px;
            padding: 12px;
            min-width: 0;
        }

        .borrower-item small {
            display: block;
            color: #978474;
            font-size: 10px;
            margin-bottom: 6px;
        }

        .borrower-item strong {
            display: block;
            color: #493326;
            font-size: 11px;
            overflow-wrap: anywhere;
        }

        .late-text { color: #b45c4e !important; }

        .detail-heading {
            font-size: 12px;
            font-weight: 800;
            margin-bottom: 11px;
        }

        .item-list {
            display: flex;
            flex-direction: column;
            gap: 10px;
        }

        .item-card {
            border: 1px solid #eee3d8;
            background: #fff;
            border-radius: 10px;
            padding: 14px;
            display: grid;
            grid-template-columns: minmax(0, 1.3fr) 100px minmax(0, 1fr);
            gap: 15px;
            align-items: center;
        }

        .item-name strong {
            display: block;
            font-size: 12px;
            margin-bottom: 4px;
        }

        .item-name small {
            color: #978474;
            font-size: 10px;
        }

        .item-quantity {
            font-size: 11px;
            color: #76513c;
        }

        .item-quantity strong {
            display: block;
            font-size: 14px;
            margin-bottom: 3px;
        }

        .condition-field label,
        .fee-field label {
            display: block;
            font-size: 10px;
            font-weight: 700;
            color: #8b7564;
            margin-bottom: 6px;
        }

        .form-control {
            width: 100%;
            height: 38px;
            border: 1px solid #e8dbce;
            border-radius: 7px;
            padding: 0 10px;
            font-family: inherit;
            font-size: 11px;
            color: #493326;
            background: white;
            outline: none;
        }

        .form-control:focus {
            border-color: #a47b5b;
            box-shadow: 0 0 0 3px rgba(164,123,91,.1);
        }

        .fee-field {
            display: none;
            margin-top: 9px;
        }

        .fee-field.show { display: block; }

        .fee-field label { color: #a45a4b; }

        .no-fee-rule {
            display: none;
            font-size: 10px;
            color: #b45c4e;
            margin-top: 6px;
            line-height: 1.5;
        }

        .return-note { margin-top: 18px; }

        .return-note label {
            display: block;
            font-size: 11px;
            font-weight: 700;
            margin-bottom: 7px;
        }

        .return-note textarea {
            width: 100%;
            min-height: 75px;
            resize: vertical;
            padding: 11px;
            border: 1px solid #e8dbce;
            border-radius: 8px;
            font-family: inherit;
            font-size: 11px;
            outline: none;
        }

        .return-note textarea:focus { border-color: #a47b5b; }

        .return-footer {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            border-top: 1px solid #eee3d8;
            margin-top: 18px;
            padding-top: 17px;
        }

        .return-footer small {
            color: #978474;
            font-size: 10px;
            line-height: 1.6;
        }

        .btn {
            min-height: 41px;
            border: none;
            border-radius: 8px;
            padding: 0 16px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            font-family: inherit;
            font-size: 11px;
            font-weight: 700;
            cursor: pointer;
            transition: .2s;
        }

        .btn-primary {
            background: #76513c;
            color: white;
        }

        .btn-primary:hover { background: #493326; }

        .empty {
            background: #fffdf9;
            border: 1px solid #eee3d8;
            border-radius: 12px;
            text-align: center;
            padding: 55px 20px;
            color: #978474;
        }

        .empty i {
            display: block;
            margin: 0 auto 12px;
        }

        .empty strong {
            display: block;
            color: #493326;
            font-size: 14px;
            margin-bottom: 6px;
        }

        .empty p {
            font-size: 11px;
            margin: 0;
        }

        @media(max-width: 1150px) {
            .stats,
            .borrower-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media(max-width: 850px) {
            .main-content {
                margin-left: 220px;
                padding: 22px 15px;
            }

            .item-card { grid-template-columns: 1fr 1fr; }
            .condition-field { grid-column: 1 / -1; }
        }

        @media(max-width: 550px) {
            .main-content {
                margin-left: 220px;
                padding: 18px 12px;
            }

            .stats { gap: 9px; }
            .stat-card { padding: 12px; gap: 8px; }
            .stat-icon { width: 35px; height: 35px; }
            .stat-info strong { font-size: 15px; }
            .loan-header { align-items: flex-start; }
            .return-footer {
                align-items: stretch;
                flex-direction: column;
            }
            .return-footer .btn { width: 100%; }
        }
    </style>
</head>

<body>

<?php include __DIR__ . '/sidebar.php'; ?>

<main class="main-content">

    <header class="header">
        <div>
            <div class="breadcrumb">PETUGAS / TRANSAKSI / PENGEMBALIAN</div>
            <h1>Pengembalian Alat</h1>
            <p>Periksa kondisi alat, catat pengembalian, dan hitung denda peminjaman.</p>
        </div>

        <div class="header-icon">
            <i data-lucide="package-check" width="25"></i>
        </div>
    </header>

    <?php if ($pesan !== ''): ?>
        <div class="alert <?= $tipePesan === 'error' ? 'error' : 'success' ?>">
            <i data-lucide="<?= $tipePesan === 'error' ? 'alert-circle' : 'check-circle' ?>" width="17"></i>
            <span><?= e($pesan) ?></span>
        </div>
    <?php endif; ?>

    <section class="stats">
        <div class="stat-card">
            <div class="stat-icon waiting"><i data-lucide="clipboard-list" width="19"></i></div>
            <div class="stat-info">
                <small>Belum Dikembalikan</small>
                <strong><?= $statistik['menunggu'] ?></strong>
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-icon late"><i data-lucide="calendar-clock" width="19"></i></div>
            <div class="stat-info">
                <small>Terlambat</small>
                <strong><?= $statistik['terlambat'] ?></strong>
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-icon done"><i data-lucide="check-circle" width="19"></i></div>
            <div class="stat-info">
                <small>Total Pengembalian</small>
                <strong><?= $statistik['selesai'] ?></strong>
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-icon money"><i data-lucide="wallet" width="19"></i></div>
            <div class="stat-info">
                <small>Total Denda Tercatat</small>
                <strong style="font-size:15px"><?= rupiah($statistik['total_denda']) ?></strong>
            </div>
        </div>
    </section>

    <div class="info-box">
        <i data-lucide="info" width="19"></i>
        <div>
            <strong>Periksa kondisi setiap alat sebelum menyimpan pengembalian.</strong>
            Alat dengan kondisi baik akan menambah stok. Alat rusak atau hilang tidak akan menambah stok. Denda mengikuti aturan aktif yang dibuat Admin.
        </div>
    </div>

    <div class="section-heading">
        <h3>Daftar Peminjaman Aktif</h3>
        <span><?= count($peminjamanList) ?> transaksi</span>
    </div>

    <?php if (!$peminjamanList): ?>
        <div class="empty">
            <i data-lucide="package-check" width="42"></i>
            <strong>Tidak Ada Pengembalian Menunggu</strong>
            <p>Belum ada peminjaman yang disetujui atau semua alat sudah dikembalikan.</p>
        </div>
    <?php else: ?>

        <?php foreach ($peminjamanList as $p): ?>
            <?php
                $idP = (int)$p['id_peminjaman'];
                $tglRencana = new DateTime($p['tgl_kembali_rencana']);
                $hariIni = new DateTime(date('Y-m-d'));
                $terlambat = $hariIni > $tglRencana;
                $hariLewat = $terlambat ? (int)$tglRencana->diff($hariIni)->days : 0;
                $detailItem = $detailPeminjaman[$idP] ?? [];
                $detailTersisa = array_filter(
                    $detailItem,
                    fn($d) => (int)$d['jumlah'] > (int)$d['jumlah_kembali']
                );
            ?>

            <section class="loan-card">
                <div class="loan-header">
                    <div class="loan-id">
                        <div class="loan-id-icon">
                            <i data-lucide="clipboard-list" width="19"></i>
                        </div>
                        <div>
                            <strong>Peminjaman #<?= $idP ?></strong>
                            <small>Pengajuan <?= tanggal($p['tgl_pengajuan']) ?></small>
                        </div>
                    </div>
                    <span class="loan-status">MENUNGGU PENGEMBALIAN</span>
                </div>

                <div class="loan-body">
                    <div class="borrower-grid">
                        <div class="borrower-item">
                            <small>Nama Peminjam</small>
                            <strong><?= e($p['nama_lengkap']) ?></strong>
                        </div>

                        <div class="borrower-item">
                            <small>Username</small>
                            <strong>@<?= e($p['username']) ?></strong>
                        </div>

                        <div class="borrower-item">
                            <small>Tanggal Pinjam</small>
                            <strong><?= tanggal($p['tgl_pinjam']) ?></strong>
                        </div>

                        <div class="borrower-item">
                            <small>Rencana Kembali</small>
                            <strong class="<?= $terlambat ? 'late-text' : '' ?>">
                                <?= tanggal($p['tgl_kembali_rencana']) ?>
                                <?php if ($terlambat): ?>
                                    <br><small class="late-text">Terlambat <?= $hariLewat ?> hari</small>
                                <?php endif; ?>
                            </strong>
                        </div>
                    </div>

                    <div class="detail-heading">Pemeriksaan Alat yang Dikembalikan</div>

                    <?php if (!$detailTersisa): ?>
                        <div class="alert error">Tidak ada detail alat yang masih menunggu pengembalian.</div>
                    <?php else: ?>

                        <form method="POST" onsubmit="return konfirmasiPengembalian(this)">
                            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                            <input type="hidden" name="id_peminjaman" value="<?= $idP ?>">

                            <div class="item-list">
                                <?php foreach ($detailTersisa as $detail): ?>
                                    <?php
                                        $idDetail = (int)$detail['id_detail'];
                                        $jumlahSisa = (int)$detail['jumlah'] - (int)$detail['jumlah_kembali'];
                                    ?>

                                    <div class="item-card">
                                        <div class="item-name">
                                            <strong><?= e($detail['nama_alat']) ?></strong>
                                            <small>Kode: <?= e($detail['kode_alat']) ?></small>
                                        </div>

                                        <div class="item-quantity">
                                            <strong><?= $jumlahSisa ?> unit</strong>
                                            <small>Belum dikembalikan</small>
                                        </div>

                                        <div class="condition-field">
                                            <label>Kondisi Pengembalian</label>
                                            <select
                                                class="form-control kondisi-select"
                                                name="kondisi[<?= $idDetail ?>]"
                                                required
                                                onchange="ubahKondisi(this)"
                                            >
                                                <option value="">Pilih kondisi alat</option>
                                                <option value="baik">Baik</option>
                                                <option value="rusak ringan">Rusak Ringan</option>
                                                <option value="rusak berat">Rusak Berat</option>
                                                <option value="hilang">Hilang</option>
                                            </select>

                                            <div class="fee-field">
                                                <label>Aturan Denda</label>
                                                <select
                                                    class="form-control denda-select"
                                                    name="jenis_denda[<?= $idDetail ?>]"
                                                >
                                                    <option value="">Pilih aturan denda</option>

                                                    <?php foreach ($jenisDenda as $d): ?>
                                                        <?php if (in_array($d['kategori'], ['kerusakan', 'kehilangan'], true)): ?>
                                                            <option
                                                                value="<?= (int)$d['id_jenis_denda'] ?>"
                                                                data-kategori="<?= e($d['kategori']) ?>"
                                                            >
                                                                <?= e($d['nama_denda']) ?>
                                                                — <?= rupiah($d['nominal']) ?>
                                                                / <?= e($d['satuan']) ?>
                                                            </option>
                                                        <?php endif; ?>
                                                    <?php endforeach; ?>
                                                </select>

                                                <small class="no-fee-rule">
                                                    Belum ada aturan denda aktif untuk kondisi ini. Hubungi Admin.
                                                </small>
                                            </div>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>

                            <div class="return-note">
                                <label>Catatan Pengembalian (Opsional)</label>
                                <textarea
                                    name="catatan"
                                    maxlength="255"
                                    placeholder="Masukkan catatan kondisi alat atau proses pengembalian..."
                                ></textarea>
                            </div>

                            <div class="return-footer">
                                <small>
                                    <i data-lucide="calendar-check" width="13"></i>
                                    Tanggal pengembalian menggunakan tanggal hari ini. Denda keterlambatan dihitung otomatis jika aturan aktif tersedia.
                                </small>

                                <button type="submit" class="btn btn-primary">
                                    <i data-lucide="package-check" width="15"></i>
                                    Proses Pengembalian
                                </button>
                            </div>
                        </form>
                    <?php endif; ?>
                </div>
            </section>
        <?php endforeach; ?>

    <?php endif; ?>

</main>

<script>
lucide.createIcons();

function ubahKondisi(select) {
    const card = select.closest('.item-card');
    const feeField = card.querySelector('.fee-field');
    const feeSelect = card.querySelector('.denda-select');
    const warning = card.querySelector('.no-fee-rule');

    const kondisi = select.value;

    if (kondisi === 'baik' || kondisi === '') {
        feeField.classList.remove('show');
        feeSelect.required = false;
        feeSelect.value = '';
        feeSelect.style.display = 'block';
        warning.style.display = 'none';
        return;
    }

    feeField.classList.add('show');
    feeSelect.value = '';

    const kategoriDiperlukan = kondisi === 'hilang'
        ? 'kehilangan'
        : 'kerusakan';

    let jumlahAturan = 0;

    Array.from(feeSelect.options).forEach(option => {
        if (!option.value) {
            option.hidden = false;
            option.disabled = false;
            return;
        }

        const cocok = option.dataset.kategori === kategoriDiperlukan;
        option.hidden = !cocok;
        option.disabled = !cocok;

        if (cocok) jumlahAturan++;
    });

    feeSelect.required = true;
    warning.style.display = jumlahAturan === 0 ? 'block' : 'none';
    feeSelect.style.display = jumlahAturan === 0 ? 'none' : 'block';
}

function konfirmasiPengembalian(form) {
    const kondisiList = form.querySelectorAll('.kondisi-select');

    for (const kondisi of kondisiList) {
        if (!kondisi.value) {
            alert('Pilih kondisi untuk setiap alat terlebih dahulu.');
            kondisi.focus();
            return false;
        }

        if (kondisi.value !== 'baik') {
            const feeSelect = kondisi.closest('.item-card').querySelector('.denda-select');

            if (!feeSelect || !feeSelect.value) {
                alert('Pilih aturan denda untuk alat yang rusak atau hilang.');
                feeSelect?.focus();
                return false;
            }
        }
    }

    return confirm(
        'Yakin ingin memproses pengembalian ini?\n\n' +
        'Pastikan kondisi seluruh alat sudah diperiksa. ' +
        'Data pengembalian dan denda akan disimpan.'
    );
}
</script>

</body>
</html>
