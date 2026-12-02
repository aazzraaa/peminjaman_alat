-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Host: 127.0.0.1
-- Generation Time: Dec 02, 2026 at 07:54 AM
-- Server version: 10.4.32-MariaDB
-- PHP Version: 8.2.12

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `db_peminjaman_alat`
--

DELIMITER $$
--
-- Procedures
--
CREATE DEFINER=`root`@`localhost` PROCEDURE `sp_ajukan_peminjaman` (IN `p_id_user` INT, IN `p_id_alat` INT, IN `p_jumlah` INT, IN `p_tgl_pinjam` DATE, IN `p_tgl_kembali` DATE)   BEGIN
    DECLARE v_total INT;

    SET v_total = fn_pinjam_aktif(p_id_user);

    IF v_total >= 3 THEN
        SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Maksimal 3 peminjaman aktif';
    ELSE
        INSERT INTO peminjaman (
            id_user,
            id_alat,
            jumlah,
            tgl_pinjam,
            tgl_kembali_rencana,
            status
        )
        VALUES (
            p_id_user,
            p_id_alat,
            p_jumlah,
            p_tgl_pinjam,
            p_tgl_kembali,
            'menunggu'
        );

        SELECT LAST_INSERT_ID() AS id_peminjaman;
    END IF;
END$$

CREATE DEFINER=`root`@`localhost` PROCEDURE `sp_proses_pengembalian` (IN `p_id_peminjaman` INT, IN `p_id_petugas` INT, IN `p_tgl_kembali` DATE, IN `p_kondisi` VARCHAR(20))   BEGIN
    DECLARE v_status VARCHAR(20);
    DECLARE v_rencana DATE;
    DECLARE v_jumlah INT;
    DECLARE v_hari INT;
    DECLARE v_denda DECIMAL(10,2);

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        SELECT 'GAGAL: Terjadi kesalahan saat memproses pengembalian' AS pesan;
    END;

    START TRANSACTION;

    SELECT status, tgl_kembali_rencana, jumlah
    INTO v_status, v_rencana, v_jumlah
    FROM peminjaman
    WHERE id_peminjaman = p_id_peminjaman
    FOR UPDATE;

    IF v_status IS NULL OR v_status <> 'disetujui' THEN
        ROLLBACK;
        SELECT 'GAGAL: Peminjaman tidak ditemukan atau belum disetujui' AS pesan;
    ELSE
        SET v_hari = GREATEST(
            DATEDIFF(p_tgl_kembali, v_rencana),
            0
        );

        SET v_denda = fn_hitung_denda(
            v_rencana,
            p_tgl_kembali,
            v_jumlah
        );

        INSERT INTO pengembalian (
            id_peminjaman,
            id_petugas,
            tgl_kembali,
            kondisi_kembali,
            hari_terlambat,
            denda
        )
        VALUES (
            p_id_peminjaman,
            p_id_petugas,
            p_tgl_kembali,
            p_kondisi,
            v_hari,
            v_denda
        );

        COMMIT;

        SELECT 'BERHASIL: Pengembalian berhasil diproses' AS pesan;
    END IF;
END$$

CREATE DEFINER=`root`@`localhost` PROCEDURE `sp_setujui_peminjaman` (IN `p_id_peminjaman` INT, IN `p_id_petugas` INT)   BEGIN
    DECLARE v_status VARCHAR(20);
    DECLARE v_id_alat INT;
    DECLARE v_jumlah INT;
    DECLARE v_stok INT;

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        SELECT 'GAGAL: Terjadi kesalahan saat menyetujui peminjaman' AS pesan;
    END;

    START TRANSACTION;

    SELECT status, id_alat, jumlah
    INTO v_status, v_id_alat, v_jumlah
    FROM peminjaman
    WHERE id_peminjaman = p_id_peminjaman
    FOR UPDATE;

    IF v_status IS NULL OR v_status <> 'menunggu' THEN
        ROLLBACK;
        SELECT 'GAGAL: Peminjaman tidak ditemukan atau bukan berstatus menunggu' AS pesan;
    ELSE
        SELECT stok
        INTO v_stok
        FROM alat
        WHERE id_alat = v_id_alat
        FOR UPDATE;

        IF v_stok IS NULL OR v_stok < v_jumlah THEN
            ROLLBACK;
            SELECT 'GAGAL: Stok alat tidak mencukupi' AS pesan;
        ELSE
            UPDATE alat
            SET stok = stok - v_jumlah
            WHERE id_alat = v_id_alat;

            UPDATE peminjaman
            SET status = 'disetujui',
                id_petugas = p_id_petugas
            WHERE id_peminjaman = p_id_peminjaman;

            COMMIT;

            SELECT 'BERHASIL: Peminjaman disetujui' AS pesan;
        END IF;
    END IF;
END$$

CREATE DEFINER=`root`@`localhost` PROCEDURE `sp_tolak_peminjaman` (IN `p_id_peminjaman` INT, IN `p_id_petugas` INT, IN `p_catatan` TEXT)   BEGIN
    UPDATE peminjaman
    SET status = 'ditolak',
        id_petugas = p_id_petugas,
        catatan = p_catatan
    WHERE id_peminjaman = p_id_peminjaman
      AND status = 'menunggu';

    IF ROW_COUNT() > 0 THEN
        SELECT 'BERHASIL: Peminjaman ditolak' AS pesan;
    ELSE
        SELECT 'GAGAL: Data tidak ditemukan atau status bukan menunggu' AS pesan;
    END IF;
END$$

--
-- Functions
--
CREATE DEFINER=`root`@`localhost` FUNCTION `fn_hitung_denda` (`p_rencana` DATE, `p_kembali` DATE, `p_jumlah` INT) RETURNS DECIMAL(10,2) DETERMINISTIC BEGIN
    DECLARE v_hari INT;

    SET v_hari = DATEDIFF(p_kembali, p_rencana);

    IF v_hari > 0 THEN
        RETURN v_hari * p_jumlah * 2000;
    ELSE
        RETURN 0;
    END IF;
END$$

CREATE DEFINER=`root`@`localhost` FUNCTION `fn_pinjam_aktif` (`p_id_user` INT) RETURNS INT(11) READS SQL DATA BEGIN
    DECLARE v_total INT;

    SELECT COUNT(*)
    INTO v_total
    FROM peminjaman
    WHERE id_user = p_id_user
      AND status IN ('menunggu', 'disetujui');

    RETURN v_total;
END$$

DELIMITER ;

-- --------------------------------------------------------

--
-- Table structure for table `alat`
--

CREATE TABLE `alat` (
  `id_alat` int(11) NOT NULL,
  `id_kategori` int(11) NOT NULL,
  `kode_alat` varchar(20) NOT NULL,
  `barcode` varchar(30) DEFAULT NULL,
  `nama_alat` varchar(100) NOT NULL,
  `stok` int(11) NOT NULL DEFAULT 0,
  `kondisi` enum('baik','rusak ringan','rusak berat') NOT NULL DEFAULT 'baik',
  `keterangan` varchar(255) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `alat`
--

INSERT INTO `alat` (`id_alat`, `id_kategori`, `kode_alat`, `barcode`, `nama_alat`, `stok`, `kondisi`, `keterangan`) VALUES
(1, 1, 'ALT-001', 'ALT-001', 'Laptop Praktik', 11, 'baik', NULL),
(2, 1, 'ALT-002', 'ALT-002', 'Mouse USB', 15, 'baik', NULL),
(3, 2, 'ALT-003', 'ALT-003', 'Router MikroTik', 3, 'baik', NULL),
(4, 2, 'ALT-004', 'ALT-004', 'Switch 8 Port', 6, 'baik', NULL),
(5, 2, 'ALT-005', 'ALT-005', 'Crimping Tool', 7, 'baik', NULL),
(6, 3, 'ALT-006', 'ALT-006', 'Multimeter Digital', 6, 'baik', NULL),
(7, 3, 'ALT-007', 'ALT-007', 'Solder Set', 5, 'rusak ringan', NULL),
(8, 4, 'ALT-008', 'ALT-008', 'Proyektor', 3, 'baik', NULL),
(9, 1, 'ALT-009', 'ALT-009', 'Keyboard USB', 12, 'baik', 'Keyboard untuk praktik komputer'),
(10, 4, 'ALT-261202-2217', '8994457494272', 'KARTU', 1, 'baik', 'DSDSD');

--
-- Triggers `alat`
--
DELIMITER $$
CREATE TRIGGER `trg_alat_bi_barcode` BEFORE INSERT ON `alat` FOR EACH ROW BEGIN
    IF NEW.barcode IS NULL OR NEW.barcode = '' THEN
        SET NEW.barcode = NEW.kode_alat;
    END IF;
END
$$
DELIMITER ;
DELIMITER $$
CREATE TRIGGER `trg_alat_bu_cek_stok` BEFORE UPDATE ON `alat` FOR EACH ROW BEGIN
    IF NEW.stok < 0 THEN
        SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Stok alat tidak boleh negatif';
    END IF;
END
$$
DELIMITER ;

-- --------------------------------------------------------

--
-- Table structure for table `denda`
--

CREATE TABLE `denda` (
  `id_denda` int(11) NOT NULL,
  `id_pengembalian` int(11) NOT NULL,
  `id_jenis_denda` int(11) NOT NULL,
  `jumlah` int(11) NOT NULL DEFAULT 1,
  `nominal_satuan` decimal(12,2) NOT NULL,
  `subtotal` decimal(12,2) NOT NULL,
  `keterangan` varchar(255) DEFAULT NULL,
  `status_pembayaran` enum('belum_bayar','lunas') NOT NULL DEFAULT 'belum_bayar',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `detail_peminjaman`
--

CREATE TABLE `detail_peminjaman` (
  `id_detail` int(11) NOT NULL,
  `id_peminjaman` int(11) NOT NULL,
  `id_alat` int(11) NOT NULL,
  `jumlah` int(11) NOT NULL DEFAULT 1,
  `jumlah_kembali` int(11) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `detail_peminjaman`
--

INSERT INTO `detail_peminjaman` (`id_detail`, `id_peminjaman`, `id_alat`, `jumlah`, `jumlah_kembali`) VALUES
(1, 1, 3, 2, 2),
(2, 2, 8, 5, 0),
(3, 3, 1, 1, 1),
(4, 4, 2, 1, 0),
(5, 5, 4, 1, 0),
(6, 6, 1, 1, 1),
(8, 7, 5, 1, 1),
(9, 7, 10, 1, 1),
(10, 7, 9, 1, 1),
(11, 8, 6, 1, 1),
(12, 9, 9, 1, 0),
(13, 9, 10, 1, 0),
(14, 10, 2, 1, 0);

-- --------------------------------------------------------

--
-- Table structure for table `detail_pengembalian`
--

CREATE TABLE `detail_pengembalian` (
  `id_detail_pengembalian` int(11) NOT NULL,
  `id_pengembalian` int(11) NOT NULL,
  `id_detail` int(11) NOT NULL,
  `jumlah_kembali` int(11) NOT NULL DEFAULT 0,
  `kondisi` enum('baik','rusak ringan','rusak berat','hilang') NOT NULL DEFAULT 'baik',
  `catatan` varchar(255) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `detail_pengembalian`
--

INSERT INTO `detail_pengembalian` (`id_detail_pengembalian`, `id_pengembalian`, `id_detail`, `jumlah_kembali`, `kondisi`, `catatan`) VALUES
(1, 1, 1, 2, 'baik', NULL),
(2, 2, 3, 1, 'baik', ''),
(10, 8, 8, 1, 'baik', ''),
(11, 8, 10, 1, 'baik', ''),
(12, 8, 9, 1, 'baik', ''),
(14, 10, 6, 1, 'baik', ''),
(15, 11, 11, 1, 'baik', '');

-- --------------------------------------------------------

--
-- Table structure for table `jenis_denda`
--

CREATE TABLE `jenis_denda` (
  `id_jenis_denda` int(11) NOT NULL,
  `nama_denda` varchar(100) NOT NULL,
  `kategori` enum('terlambat','kerusakan','kehilangan') NOT NULL,
  `nominal` decimal(12,2) NOT NULL DEFAULT 0.00,
  `satuan` enum('per_hari','per_unit','tetap') NOT NULL,
  `deskripsi` varchar(255) DEFAULT NULL,
  `status` enum('aktif','nonaktif') NOT NULL DEFAULT 'aktif',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `jenis_denda`
--

INSERT INTO `jenis_denda` (`id_jenis_denda`, `nama_denda`, `kategori`, `nominal`, `satuan`, `deskripsi`, `status`, `created_at`) VALUES
(1, 'keterlambatan', 'terlambat', 5000.00, 'per_unit', 'membayar 5k jika telat mengembalikan', 'aktif', '2026-12-02 01:48:59');

-- --------------------------------------------------------

--
-- Table structure for table `kategori`
--

CREATE TABLE `kategori` (
  `id_kategori` int(11) NOT NULL,
  `nama_kategori` varchar(50) NOT NULL,
  `deskripsi` varchar(255) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `kategori`
--

INSERT INTO `kategori` (`id_kategori`, `nama_kategori`, `deskripsi`) VALUES
(1, 'Komputer', 'Peralatan komputer dan periferal'),
(2, 'Jaringan', 'Peralatan jaringan komputer'),
(3, 'Elektronika', 'Peralatan praktik elektronika'),
(4, 'Presentasi', 'Peralatan presentasi pembelajaran');

-- --------------------------------------------------------

--
-- Table structure for table `log_aktivitas`
--

CREATE TABLE `log_aktivitas` (
  `id_log` int(11) NOT NULL,
  `id_user` int(11) DEFAULT NULL,
  `aktivitas` varchar(100) NOT NULL,
  `keterangan` text DEFAULT NULL,
  `waktu` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `log_aktivitas`
--

INSERT INTO `log_aktivitas` (`id_log`, `id_user`, `aktivitas`, `keterangan`, `waktu`) VALUES
(1, 4, 'PENGAJUAN PEMINJAMAN', 'Pengajuan peminjaman ID 6, jumlah 1', '2026-11-30 03:03:55'),
(2, 3, 'STATUS DISETUJUI', 'Status peminjaman ID 3 berubah dari menunggu menjadi disetujui', '2026-12-02 01:38:36'),
(3, 5, 'STATUS DISETUJUI', 'Status peminjaman ID 6 berubah dari menunggu menjadi disetujui', '2026-12-02 02:29:20'),
(4, 5, 'Menyetujui Peminjaman', 'Petugas menyetujui pengajuan peminjaman #6', '2026-12-02 02:29:20'),
(5, 6, 'PENGAJUAN PEMINJAMAN', 'Pengajuan peminjaman ID 7, jumlah 1', '2026-12-02 03:38:47'),
(6, 6, 'Mengajukan peminjaman', 'Mengajukan 3 unit alat dengan ID peminjaman #7.', '2026-12-02 03:38:47'),
(7, 3, 'STATUS DISETUJUI', 'Status peminjaman ID 7 berubah dari menunggu menjadi disetujui', '2026-12-02 03:47:58'),
(8, 3, 'STATUS DIKEMBALIKAN', 'Status peminjaman ID 3 berubah dari disetujui menjadi dikembalikan', '2026-12-02 04:01:00'),
(14, 3, 'STATUS DIKEMBALIKAN', 'Status peminjaman ID 7 berubah dari disetujui menjadi dikembalikan', '2026-12-02 04:36:07'),
(16, 5, 'STATUS DIKEMBALIKAN', 'Status peminjaman ID 6 berubah dari disetujui menjadi dikembalikan', '2026-12-02 04:42:13'),
(17, 5, 'Memproses Pengembalian', 'Petugas memproses pengembalian peminjaman #6. Total denda: Rp 0', '2026-12-02 04:42:13'),
(18, 6, 'PENGAJUAN PEMINJAMAN', 'Pengajuan peminjaman ID 8, jumlah 1', '2026-12-02 04:43:36'),
(19, 6, 'Mengajukan peminjaman', 'Mengajukan 1 unit alat dengan ID peminjaman #8.', '2026-12-02 04:43:36'),
(20, 3, 'STATUS DISETUJUI', 'Status peminjaman ID 8 berubah dari menunggu menjadi disetujui', '2026-12-02 04:44:35'),
(21, 3, 'STATUS DIKEMBALIKAN', 'Status peminjaman ID 8 berubah dari disetujui menjadi dikembalikan', '2026-12-02 04:44:50'),
(22, 6, 'PENGAJUAN PEMINJAMAN', 'Pengajuan peminjaman ID 9, jumlah 1', '2026-12-02 05:32:43'),
(23, 4, 'PENGAJUAN PEMINJAMAN', 'Pengajuan peminjaman ID 10, jumlah 1', '2026-12-02 05:33:09');

-- --------------------------------------------------------

--
-- Table structure for table `peminjaman`
--

CREATE TABLE `peminjaman` (
  `id_peminjaman` int(11) NOT NULL,
  `id_user` int(11) NOT NULL,
  `id_alat` int(11) NOT NULL,
  `id_petugas` int(11) DEFAULT NULL,
  `jumlah` int(11) NOT NULL DEFAULT 1,
  `tgl_pengajuan` datetime NOT NULL DEFAULT current_timestamp(),
  `tgl_pinjam` date NOT NULL,
  `tgl_kembali_rencana` date NOT NULL,
  `status` enum('menunggu','disetujui','ditolak','dikembalikan') NOT NULL DEFAULT 'menunggu',
  `catatan` varchar(255) DEFAULT NULL
) ;

--
-- Dumping data for table `peminjaman`
--

INSERT INTO `peminjaman` (`id_peminjaman`, `id_user`, `id_alat`, `id_petugas`, `jumlah`, `tgl_pengajuan`, `tgl_pinjam`, `tgl_kembali_rencana`, `status`, `catatan`) VALUES
(1, 4, 3, 2, 2, '2026-11-30 09:36:46', '2026-11-30', '2026-12-02', 'disetujui', NULL),
(2, 3, 8, 2, 5, '2026-11-30 09:54:25', '2026-11-30', '2026-12-02', 'ditolak', 'Stok tidak mencukupi'),
(3, 3, 1, 3, 1, '2026-11-30 09:55:44', '2026-11-30', '2026-12-03', 'dikembalikan', NULL),
(4, 3, 2, NULL, 1, '2026-11-30 09:55:44', '2026-11-30', '2026-12-03', 'menunggu', NULL),
(5, 3, 4, NULL, 1, '2026-11-30 09:55:44', '2026-11-30', '2026-12-03', 'menunggu', NULL),
(6, 4, 1, 5, 1, '2026-11-30 10:03:55', '2026-11-30', '2026-12-03', 'dikembalikan', NULL),
(7, 6, 5, 3, 1, '2026-12-02 10:38:47', '2026-12-02', '2026-12-03', 'dikembalikan', 'aku izin pinjam yaaa kakak'),
(8, 6, 6, 3, 1, '2026-12-02 11:43:36', '2026-12-02', '2026-12-02', 'dikembalikan', 'pinjam duluu'),
(9, 6, 9, NULL, 1, '2026-12-02 12:32:43', '2026-12-02', '2026-12-02', 'menunggu', 'pinjam'),
(10, 4, 2, NULL, 1, '2026-12-02 12:33:09', '2026-12-02', '2026-12-02', 'menunggu', 'dfgsdhgvsdj');

--
-- Triggers `peminjaman`
--
DELIMITER $$
CREATE TRIGGER `trg_peminjaman_ai_log` AFTER INSERT ON `peminjaman` FOR EACH ROW BEGIN
    INSERT INTO log_aktivitas (
        id_user,
        aktivitas,
        keterangan
    )
    VALUES (
        NEW.id_user,
        'PENGAJUAN PEMINJAMAN',
        CONCAT(
            'Pengajuan peminjaman ID ',
            NEW.id_peminjaman,
            ', jumlah ',
            NEW.jumlah
        )
    );
END
$$
DELIMITER ;
DELIMITER $$
CREATE TRIGGER `trg_peminjaman_au_log` AFTER UPDATE ON `peminjaman` FOR EACH ROW BEGIN
    IF OLD.status <> NEW.status THEN
        INSERT INTO log_aktivitas (
            id_user,
            aktivitas,
            keterangan
        )
        VALUES (
            COALESCE(NEW.id_petugas, NEW.id_user),
            CONCAT('STATUS ', UPPER(NEW.status)),
            CONCAT(
                'Status peminjaman ID ',
                NEW.id_peminjaman,
                ' berubah dari ',
                OLD.status,
                ' menjadi ',
                NEW.status
            )
        );
    END IF;
END
$$
DELIMITER ;

-- --------------------------------------------------------

--
-- Table structure for table `pengembalian`
--

CREATE TABLE `pengembalian` (
  `id_pengembalian` int(11) NOT NULL,
  `id_peminjaman` int(11) NOT NULL,
  `id_petugas` int(11) NOT NULL,
  `tgl_kembali` date NOT NULL,
  `kondisi_kembali` enum('baik','rusak ringan','rusak berat') NOT NULL DEFAULT 'baik',
  `hari_terlambat` int(11) NOT NULL DEFAULT 0,
  `denda` decimal(10,2) NOT NULL DEFAULT 0.00,
  `catatan` varchar(255) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `pengembalian`
--

INSERT INTO `pengembalian` (`id_pengembalian`, `id_peminjaman`, `id_petugas`, `tgl_kembali`, `kondisi_kembali`, `hari_terlambat`, `denda`, `catatan`) VALUES
(1, 1, 2, '2026-12-06', 'baik', 4, 16000.00, NULL),
(2, 3, 3, '2026-12-02', 'baik', 0, 0.00, ''),
(8, 7, 3, '2026-12-02', 'baik', 0, 0.00, ''),
(10, 6, 5, '2026-12-02', 'baik', 0, 0.00, ''),
(11, 8, 3, '2026-12-02', 'baik', 0, 0.00, '');

-- --------------------------------------------------------

--
-- Table structure for table `users`
--

CREATE TABLE `users` (
  `id_user` int(11) NOT NULL,
  `nama_lengkap` varchar(100) NOT NULL,
  `username` varchar(50) NOT NULL,
  `password` varchar(255) NOT NULL,
  `role` enum('admin','petugas','peminjam') NOT NULL DEFAULT 'peminjam',
  `no_telp` varchar(15) DEFAULT NULL,
  `status` enum('aktif','nonaktif','menunggu','ditolak') NOT NULL DEFAULT 'aktif',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `users`
--

INSERT INTO `users` (`id_user`, `nama_lengkap`, `username`, `password`, `role`, `no_telp`, `status`, `created_at`) VALUES
(2, 'Budi Petugas', 'petugas1', '$2y$10$FRByeSjfzVXyoY1MPpRJueEbLW5PfdZ84Rjbl10YW2W2mjKaNiJT2', 'petugas', '081200000002', 'aktif', '2026-11-30 02:14:31'),
(3, 'reze', 'admin', '$2y$10$9OkIA/thoJ.zpcEg.aHYCO8dFC3OBBqRhYjoUxhMxwOMDlu0z7ykK', 'admin', '081200000003', 'aktif', '2026-11-30 02:14:31'),
(4, 'Andi Pratama', 'siswa2', '$2y$10$DVIzyQW5.ZSMyZJHsuCWwOvt9PQsq4jDpZP5jPoWSEM.nr.Qi68N2', 'peminjam', '081200000004', 'aktif', '2026-11-30 02:14:31'),
(5, 'lila', 'lila', '$2y$10$iSB9BRzL9fm4GTeWGz9QRurwC6O9cyP.SyzTS6NF73ybU9CmQ4lJO', 'petugas', '086563456364', 'aktif', '2026-11-30 06:18:03'),
(6, 'budi', 'budi', '$2y$10$ObLpzBbx4NoA7qR3VXLZOOLBi4JMlglWvACe844SoyD4z7eBS6wbS', 'peminjam', '0839748472356', 'aktif', '2026-12-02 03:20:23');

-- --------------------------------------------------------

--
-- Stand-in structure for view `v_inventaris_alat`
-- (See below for the actual view)
--
CREATE TABLE `v_inventaris_alat` (
`id_alat` int(11)
,`kode_alat` varchar(20)
,`barcode` varchar(30)
,`nama_alat` varchar(100)
,`nama_kategori` varchar(50)
,`kondisi` enum('baik','rusak ringan','rusak berat')
,`stok_tersedia` int(11)
,`sedang_dipinjam` decimal(32,0)
,`total_aset` decimal(33,0)
);

-- --------------------------------------------------------

--
-- Structure for view `v_inventaris_alat`
--
DROP TABLE IF EXISTS `v_inventaris_alat`;

CREATE ALGORITHM=UNDEFINED DEFINER=`root`@`localhost` SQL SECURITY DEFINER VIEW `v_inventaris_alat`  AS SELECT `a`.`id_alat` AS `id_alat`, `a`.`kode_alat` AS `kode_alat`, `a`.`barcode` AS `barcode`, `a`.`nama_alat` AS `nama_alat`, `k`.`nama_kategori` AS `nama_kategori`, `a`.`kondisi` AS `kondisi`, `a`.`stok` AS `stok_tersedia`, coalesce(sum(case when `p`.`status` = 'disetujui' then `p`.`jumlah` else 0 end),0) AS `sedang_dipinjam`, `a`.`stok`+ coalesce(sum(case when `p`.`status` = 'disetujui' then `p`.`jumlah` else 0 end),0) AS `total_aset` FROM ((`alat` `a` join `kategori` `k` on(`a`.`id_kategori` = `k`.`id_kategori`)) left join `peminjaman` `p` on(`a`.`id_alat` = `p`.`id_alat`)) GROUP BY `a`.`id_alat`, `a`.`kode_alat`, `a`.`barcode`, `a`.`nama_alat`, `k`.`nama_kategori`, `a`.`kondisi`, `a`.`stok` ;

--
-- Indexes for dumped tables
--

--
-- Indexes for table `alat`
--
ALTER TABLE `alat`
  ADD PRIMARY KEY (`id_alat`),
  ADD UNIQUE KEY `kode_alat` (`kode_alat`),
  ADD UNIQUE KEY `uq_alat_barcode` (`barcode`),
  ADD KEY `fk_alat_kategori` (`id_kategori`),
  ADD KEY `idx_alat_nama` (`nama_alat`);

--
-- Indexes for table `denda`
--
ALTER TABLE `denda`
  ADD PRIMARY KEY (`id_denda`),
  ADD KEY `fk_denda_pengembalian` (`id_pengembalian`),
  ADD KEY `fk_denda_jenis` (`id_jenis_denda`);

--
-- Indexes for table `detail_peminjaman`
--
ALTER TABLE `detail_peminjaman`
  ADD PRIMARY KEY (`id_detail`),
  ADD UNIQUE KEY `unik_alat_transaksi` (`id_peminjaman`,`id_alat`),
  ADD KEY `fk_detail_peminjaman_alat` (`id_alat`);

--
-- Indexes for table `detail_pengembalian`
--
ALTER TABLE `detail_pengembalian`
  ADD PRIMARY KEY (`id_detail_pengembalian`),
  ADD KEY `fk_detail_kembali_transaksi` (`id_pengembalian`),
  ADD KEY `fk_detail_kembali_barang` (`id_detail`);

--
-- Indexes for table `jenis_denda`
--
ALTER TABLE `jenis_denda`
  ADD PRIMARY KEY (`id_jenis_denda`);

--
-- Indexes for table `kategori`
--
ALTER TABLE `kategori`
  ADD PRIMARY KEY (`id_kategori`),
  ADD UNIQUE KEY `nama_kategori` (`nama_kategori`);

--
-- Indexes for table `log_aktivitas`
--
ALTER TABLE `log_aktivitas`
  ADD PRIMARY KEY (`id_log`),
  ADD KEY `fk_log_user` (`id_user`),
  ADD KEY `idx_log_waktu` (`waktu`);

--
-- Indexes for table `peminjaman`
--
ALTER TABLE `peminjaman`
  ADD PRIMARY KEY (`id_peminjaman`),
  ADD KEY `fk_peminjaman_user` (`id_user`),
  ADD KEY `fk_peminjaman_alat` (`id_alat`),
  ADD KEY `fk_peminjaman_petugas` (`id_petugas`),
  ADD KEY `idx_peminjaman_status` (`status`);

--
-- Indexes for table `pengembalian`
--
ALTER TABLE `pengembalian`
  ADD PRIMARY KEY (`id_pengembalian`),
  ADD UNIQUE KEY `id_peminjaman` (`id_peminjaman`),
  ADD KEY `fk_pengembalian_petugas` (`id_petugas`);

--
-- Indexes for table `users`
--
ALTER TABLE `users`
  ADD PRIMARY KEY (`id_user`),
  ADD UNIQUE KEY `username` (`username`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `alat`
--
ALTER TABLE `alat`
  MODIFY `id_alat` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=12;

--
-- AUTO_INCREMENT for table `denda`
--
ALTER TABLE `denda`
  MODIFY `id_denda` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `detail_peminjaman`
--
ALTER TABLE `detail_peminjaman`
  MODIFY `id_detail` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=15;

--
-- AUTO_INCREMENT for table `detail_pengembalian`
--
ALTER TABLE `detail_pengembalian`
  MODIFY `id_detail_pengembalian` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=16;

--
-- AUTO_INCREMENT for table `jenis_denda`
--
ALTER TABLE `jenis_denda`
  MODIFY `id_jenis_denda` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `kategori`
--
ALTER TABLE `kategori`
  MODIFY `id_kategori` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=5;

--
-- AUTO_INCREMENT for table `log_aktivitas`
--
ALTER TABLE `log_aktivitas`
  MODIFY `id_log` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=24;

--
-- AUTO_INCREMENT for table `peminjaman`
--
ALTER TABLE `peminjaman`
  MODIFY `id_peminjaman` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `pengembalian`
--
ALTER TABLE `pengembalian`
  MODIFY `id_pengembalian` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=12;

--
-- AUTO_INCREMENT for table `users`
--
ALTER TABLE `users`
  MODIFY `id_user` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=7;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `alat`
--
ALTER TABLE `alat`
  ADD CONSTRAINT `fk_alat_kategori` FOREIGN KEY (`id_kategori`) REFERENCES `kategori` (`id_kategori`) ON UPDATE CASCADE;

--
-- Constraints for table `denda`
--
ALTER TABLE `denda`
  ADD CONSTRAINT `fk_denda_jenis` FOREIGN KEY (`id_jenis_denda`) REFERENCES `jenis_denda` (`id_jenis_denda`),
  ADD CONSTRAINT `fk_denda_pengembalian` FOREIGN KEY (`id_pengembalian`) REFERENCES `pengembalian` (`id_pengembalian`);

--
-- Constraints for table `detail_peminjaman`
--
ALTER TABLE `detail_peminjaman`
  ADD CONSTRAINT `fk_detail_peminjaman_alat` FOREIGN KEY (`id_alat`) REFERENCES `alat` (`id_alat`),
  ADD CONSTRAINT `fk_detail_peminjaman_transaksi` FOREIGN KEY (`id_peminjaman`) REFERENCES `peminjaman` (`id_peminjaman`);

--
-- Constraints for table `detail_pengembalian`
--
ALTER TABLE `detail_pengembalian`
  ADD CONSTRAINT `fk_detail_kembali_barang` FOREIGN KEY (`id_detail`) REFERENCES `detail_peminjaman` (`id_detail`),
  ADD CONSTRAINT `fk_detail_kembali_transaksi` FOREIGN KEY (`id_pengembalian`) REFERENCES `pengembalian` (`id_pengembalian`);

--
-- Constraints for table `log_aktivitas`
--
ALTER TABLE `log_aktivitas`
  ADD CONSTRAINT `fk_log_user` FOREIGN KEY (`id_user`) REFERENCES `users` (`id_user`) ON DELETE SET NULL ON UPDATE CASCADE;

--
-- Constraints for table `peminjaman`
--
ALTER TABLE `peminjaman`
  ADD CONSTRAINT `fk_peminjaman_alat` FOREIGN KEY (`id_alat`) REFERENCES `alat` (`id_alat`) ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_peminjaman_petugas` FOREIGN KEY (`id_petugas`) REFERENCES `users` (`id_user`) ON DELETE SET NULL ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_peminjaman_user` FOREIGN KEY (`id_user`) REFERENCES `users` (`id_user`) ON UPDATE CASCADE;

--
-- Constraints for table `pengembalian`
--
ALTER TABLE `pengembalian`
  ADD CONSTRAINT `fk_pengembalian_peminjaman` FOREIGN KEY (`id_peminjaman`) REFERENCES `peminjaman` (`id_peminjaman`) ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_pengembalian_petugas` FOREIGN KEY (`id_petugas`) REFERENCES `users` (`id_user`) ON UPDATE CASCADE;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
