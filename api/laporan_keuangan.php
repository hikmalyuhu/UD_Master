<?php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { exit(0); }

$conn = mysqli_connect("localhost", "root", "", "ud_master");
if (!$conn) {
    echo json_encode(['success' => false, 'message' => 'Database connection failed']);
    exit;
}

// Auto-create table if not exists
$createTable = "
CREATE TABLE IF NOT EXISTS `laporan_keuangan` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `periode_mulai` DATE NOT NULL,
  `periode_akhir` DATE NOT NULL,
  `total_pesanan` INT NOT NULL DEFAULT 0,
  `total_offset` INT NOT NULL DEFAULT 0,
  `total_pound` INT NOT NULL DEFAULT 0,
  `total_pendapatan` DECIMAL(15,2) NOT NULL DEFAULT 0,
  `pendapatan_offset` DECIMAL(15,2) NOT NULL DEFAULT 0,
  `pendapatan_pound` DECIMAL(15,2) NOT NULL DEFAULT 0,
  `pesanan_selesai` INT NOT NULL DEFAULT 0,
  `pesanan_diproses` INT NOT NULL DEFAULT 0,
  `pesanan_menunggu` INT NOT NULL DEFAULT 0,
  `dibuat_oleh` VARCHAR(100) DEFAULT 'admin',
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
";
mysqli_query($conn, $createTable);

$action = $_GET['action'] ?? ($_POST['action'] ?? '');

// ─── GET: Ringkasan statistik dari tabel pesanan ─────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'GET' && $action === 'summary') {
    $dari   = mysqli_real_escape_string($conn, $_GET['dari']   ?? date('Y-m-01'));
    $sampai = mysqli_real_escape_string($conn, $_GET['sampai'] ?? date('Y-m-d'));

    // Validasi format tanggal
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dari) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $sampai)) {
        echo json_encode(['success' => false, 'message' => 'Format tanggal tidak valid']);
        exit;
    }

    // Statistik ringkasan
    $qStat = "
        SELECT
            COUNT(*) AS total_pesanan,
            SUM(CASE WHEN layanan LIKE '%Offset%' THEN 1 ELSE 0 END) AS total_offset,
            SUM(CASE WHEN layanan NOT LIKE '%Offset%' THEN 1 ELSE 0 END) AS total_pound,
            COALESCE(SUM(harga), 0) AS total_pendapatan,
            COALESCE(SUM(CASE WHEN layanan LIKE '%Offset%' THEN harga ELSE 0 END), 0) AS pendapatan_offset,
            COALESCE(SUM(CASE WHEN layanan NOT LIKE '%Offset%' THEN harga ELSE 0 END), 0) AS pendapatan_pound,
            SUM(CASE WHEN status = 'selesai' THEN 1 ELSE 0 END) AS pesanan_selesai,
            SUM(CASE WHEN status = 'diproses' THEN 1 ELSE 0 END) AS pesanan_diproses,
            SUM(CASE WHEN status = 'menunggu' THEN 1 ELSE 0 END) AS pesanan_menunggu
        FROM pesanan
        WHERE DATE(created_at) BETWEEN '$dari' AND '$sampai'
    ";
    $rStat = mysqli_query($conn, $qStat);
    $stat  = mysqli_fetch_assoc($rStat);

    // Detail pesanan dalam periode
    $qDetail = "
        SELECT id, nama, wa, layanan, jumlah, pengiriman, bayar, harga, status, created_at
        FROM pesanan
        WHERE DATE(created_at) BETWEEN '$dari' AND '$sampai'
        ORDER BY created_at DESC
    ";
    $rDetail = mysqli_query($conn, $qDetail);
    $detail  = [];
    while ($row = mysqli_fetch_assoc($rDetail)) {
        $detail[] = $row;
    }

    // Pendapatan per hari (untuk grafik)
    $qHarian = "
        SELECT DATE(created_at) AS tanggal, COALESCE(SUM(harga), 0) AS pendapatan, COUNT(*) AS jumlah_pesanan
        FROM pesanan
        WHERE DATE(created_at) BETWEEN '$dari' AND '$sampai'
        GROUP BY DATE(created_at)
        ORDER BY tanggal ASC
    ";
    $rHarian = mysqli_query($conn, $qHarian);
    $harian  = [];
    while ($row = mysqli_fetch_assoc($rHarian)) {
        $harian[] = $row;
    }

    echo json_encode([
        'success'  => true,
        'periode'  => ['dari' => $dari, 'sampai' => $sampai],
        'stat'     => $stat,
        'detail'   => $detail,
        'harian'   => $harian,
    ]);
    exit;
}

// ─── GET: Riwayat laporan yang sudah disimpan ─────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'GET' && $action === 'history') {
    $qHist = "SELECT * FROM laporan_keuangan ORDER BY created_at DESC LIMIT 50";
    $rHist = mysqli_query($conn, $qHist);
    $list  = [];
    while ($row = mysqli_fetch_assoc($rHist)) {
        $list[] = $row;
    }
    echo json_encode(['success' => true, 'data' => $list]);
    exit;
}

// ─── POST: Simpan laporan ke tabel laporan_keuangan ───────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $body = json_decode(file_get_contents('php://input'), true);
    if (!$body) {
        echo json_encode(['success' => false, 'message' => 'Payload tidak valid']);
        exit;
    }

    $pm  = mysqli_real_escape_string($conn, $body['periode_mulai'] ?? '');
    $pa  = mysqli_real_escape_string($conn, $body['periode_akhir'] ?? '');
    $tp  = (int)($body['total_pesanan'] ?? 0);
    $to  = (int)($body['total_offset'] ?? 0);
    $tpo = (int)($body['total_pound'] ?? 0);
    $tpd = (float)($body['total_pendapatan'] ?? 0);
    $po  = (float)($body['pendapatan_offset'] ?? 0);
    $pp  = (float)($body['pendapatan_pound'] ?? 0);
    $ps  = (int)($body['pesanan_selesai'] ?? 0);
    $pd  = (int)($body['pesanan_diproses'] ?? 0);
    $pmg = (int)($body['pesanan_menunggu'] ?? 0);
    $dib = mysqli_real_escape_string($conn, $body['dibuat_oleh'] ?? 'admin');

    if (!$pm || !$pa) {
        echo json_encode(['success' => false, 'message' => 'Periode tidak lengkap']);
        exit;
    }

    $qIns = "INSERT INTO laporan_keuangan
        (periode_mulai, periode_akhir, total_pesanan, total_offset, total_pound,
         total_pendapatan, pendapatan_offset, pendapatan_pound,
         pesanan_selesai, pesanan_diproses, pesanan_menunggu, dibuat_oleh)
        VALUES
        ('$pm', '$pa', $tp, $to, $tpo, $tpd, $po, $pp, $ps, $pd, $pmg, '$dib')";

    if (mysqli_query($conn, $qIns)) {
        echo json_encode(['success' => true, 'message' => 'Laporan berhasil disimpan ke database!', 'id' => mysqli_insert_id($conn)]);
    } else {
        echo json_encode(['success' => false, 'message' => mysqli_error($conn)]);
    }
    exit;
}

echo json_encode(['success' => false, 'message' => 'Aksi tidak dikenali']);
