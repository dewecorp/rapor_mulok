<?php
require_once '../config/config.php';
require_once '../config/database.php';
requireLogin();
if (!hasRole('proktor') && !hasRole('wali_kelas')) {
    header('Location: /index.php');
    exit();
}

$conn = getConnection();

// Ambil parameter
$siswa_id = isset($_GET['siswa']) ? intval($_GET['siswa']) : 0;
$kelas_id = isset($_GET['kelas']) ? intval($_GET['kelas']) : 0;

// Fungsi untuk menghitung predikat berdasarkan nilai
function hitungPredikat($nilai) {
    $nilai_float = floatval($nilai);
    if ($nilai_float <= 60) return 'D';
    elseif ($nilai_float <= 69) return 'C';
    elseif ($nilai_float <= 89) return 'B';
    elseif ($nilai_float <= 100) return 'A';
    return '-';
}

// Fungsi untuk menghitung deskripsi
function hitungDeskripsi($predikat, $nama_materi, $kategori = '') {
    if (empty($predikat) || $predikat == '-') return '-';
    
    // Cek apakah kategori adalah Praktik Ibadah
    $is_praktik_ibadah = (strpos(strtolower($kategori), 'praktik') !== false && strpos(strtolower($kategori), 'ibadah') !== false);
    
    if ($is_praktik_ibadah) {
        switch ($predikat) {
            case 'A':
                return 'Sangat terampil dalam Praktik Ibadah ' . $nama_materi;
            case 'B':
                return 'Terampil dalam Praktik Ibadah ' . $nama_materi;
            case 'C':
                return 'Cukup terampil dalam Praktik Ibadah ' . $nama_materi;
            case 'D':
                return 'Kurang terampil dalam Praktik Ibadah ' . $nama_materi;
            default:
                return '-';
        }
    } else {
        // Gabungkan kategori dan nama materi jika kategori ada
        $materi_full = $nama_materi;
        if (!empty($kategori)) {
            $materi_full = $kategori . ' ' . $nama_materi;
        }
        switch ($predikat) {
            case 'A':
                return 'Sangat baik dalam ' . $materi_full;
            case 'B':
                return 'Baik dalam ' . $materi_full;
            case 'C':
                return 'Cukup dalam ' . $materi_full;
            case 'D':
                return 'Kurang dalam ' . $materi_full;
            default:
                return '-';
        }
    }
}

// Ambil data profil madrasah
$profil_madrasah = null;
try {
    $query_profil = "SELECT * FROM profil_madrasah LIMIT 1";
    $result_profil = $conn->query($query_profil);
    if ($result_profil && $result_profil->num_rows > 0) {
        $profil_madrasah = $result_profil->fetch_assoc();
    }
} catch (Exception $e) {
    // Handle error
}

// Ambil data pengaturan cetak
$pengaturan_cetak = null;
try {
    $query_pengaturan = "SELECT * FROM pengaturan_cetak LIMIT 1";
    $result_pengaturan = $conn->query($query_pengaturan);
    if ($result_pengaturan && $result_pengaturan->num_rows > 0) {
        $pengaturan_cetak = $result_pengaturan->fetch_assoc();
    }
} catch (Exception $e) {
    // Handle error
}

// Fungsi untuk format tanggal Indonesia
function formatTanggalIndonesia($tanggal) {
    if (empty($tanggal)) {
        return '';
    }
    
    $bulan = [
        1 => 'Januari',
        2 => 'Februari',
        3 => 'Maret',
        4 => 'April',
        5 => 'Mei',
        6 => 'Juni',
        7 => 'Juli',
        8 => 'Agustus',
        9 => 'September',
        10 => 'Oktober',
        11 => 'November',
        12 => 'Desember'
    ];
    
    $timestamp = strtotime($tanggal);
    $hari = date('d', $timestamp);
    $bulan_num = (int)date('m', $timestamp);
    $tahun = date('Y', $timestamp);
    
    return $hari . ' ' . $bulan[$bulan_num] . ' ' . $tahun;
}

$semester_aktif = $profil_madrasah['semester_aktif'] ?? '1';
$tahun_ajaran = $profil_madrasah['tahun_ajaran_aktif'] ?? '';

// Ambil data siswa dan tentukan kelas_id
$siswa_list = [];
$kelas_id_from_siswa = 0;
if ($siswa_id > 0) {
    $stmt = $conn->prepare("SELECT s.*, k.nama_kelas, k.wali_kelas_id FROM siswa s LEFT JOIN kelas k ON s.kelas_id = k.id WHERE s.id = ?");
    $stmt->bind_param("i", $siswa_id);
    $stmt->execute();
    $result = $stmt->get_result();
    if ($row = $result->fetch_assoc()) {
        $siswa_list[] = $row;
        $kelas_id_from_siswa = $row['kelas_id'] ?? 0;
    }
    $stmt->close();
} elseif ($kelas_id > 0) {
    $stmt = $conn->prepare("SELECT s.*, k.nama_kelas, k.wali_kelas_id FROM siswa s LEFT JOIN kelas k ON s.kelas_id = k.id WHERE s.kelas_id = ? ORDER BY s.nama");
    $stmt->bind_param("i", $kelas_id);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $nama_siswa = trim($row['nama'] ?? '');
        if (!empty($nama_siswa)) {
            $nama_lower = strtolower($nama_siswa);
            if ($nama_lower !== 'administrator' && $nama_lower !== 'admin' && $nama_lower !== 'proktor') {
                $siswa_list[] = $row;
            }
        }
    }
    $stmt->close();
}

// Tentukan kelas_id yang akan digunakan
$final_kelas_id = ($kelas_id > 0) ? $kelas_id : $kelas_id_from_siswa;

// Ambil data kelas dengan wali kelas
$kelas_data = null;
if ($final_kelas_id > 0) {
    $stmt = $conn->prepare("SELECT k.*, p.nama as wali_kelas_nama FROM kelas k LEFT JOIN pengguna p ON k.wali_kelas_id = p.id WHERE k.id = ?");
    $stmt->bind_param("i", $final_kelas_id);
    $stmt->execute();
    $result = $stmt->get_result();
    $kelas_data = $result->fetch_assoc();
    $stmt->close();
}

// Cek apakah kolom kategori_mulok ada
$has_kategori_mulok = false;
$has_kode_mulok = false;
try {
    $columns = $conn->query("SHOW COLUMNS FROM materi_mulok");
    if ($columns) {
        while ($col = $columns->fetch_assoc()) {
            if ($col['Field'] == 'kategori_mulok') {
                $has_kategori_mulok = true;
            }
            if ($col['Field'] == 'kode_mulok') {
                $has_kode_mulok = true;
            }
        }
    }
} catch (Exception $e) {
    // Ignore
}

// Ambil semua materi untuk kelas dan semester ini
$materi_list = [];
if ($final_kelas_id > 0) {
    $materi_query = "SELECT m.* FROM materi_mulok m WHERE m.kelas_id = ? AND m.semester = ? ORDER BY ";
    if ($has_kategori_mulok) {
        $materi_query .= "m.kategori_mulok, ";
    } elseif ($has_kode_mulok) {
        $materi_query .= "m.kode_mulok, ";
    }
    $materi_query .= "m.nama_mulok";
    
    $stmt_materi = $conn->prepare($materi_query);
    $stmt_materi->bind_param("is", $final_kelas_id, $semester_aktif);
    $stmt_materi->execute();
    $result_materi = $stmt_materi->get_result();
    
    while ($materi = $result_materi->fetch_assoc()) {
        $materi_list[] = $materi;
    }
    $stmt_materi->close();
}

// Ambil semua nilai untuk siswa yang sudah dikirim
$nilai_data = [];
if (!empty($siswa_list) && !empty($materi_list)) {
    $siswa_ids = array_column($siswa_list, 'id');
    $materi_ids = array_column($materi_list, 'id');
    
    if (!empty($siswa_ids) && !empty($materi_ids)) {
        $placeholders_siswa = implode(',', array_fill(0, count($siswa_ids), '?'));
        $placeholders_materi = implode(',', array_fill(0, count($materi_ids), '?'));
        
        $query_nilai = "SELECT ns.* FROM nilai_siswa ns
                        INNER JOIN nilai_kirim_status nks
                            ON nks.materi_mulok_id = ns.materi_mulok_id
                            AND nks.kelas_id = ?
                            AND nks.semester = ns.semester
                            AND nks.tahun_ajaran = ns.tahun_ajaran
                            AND nks.status = 'terkirim'
                        WHERE ns.siswa_id IN ($placeholders_siswa)
                          AND ns.materi_mulok_id IN ($placeholders_materi)
                          AND ns.semester = ?
                          AND ns.tahun_ajaran = ?";
        $stmt_nilai = $conn->prepare($query_nilai);
        
        $params = array_merge([$final_kelas_id], $siswa_ids, $materi_ids, [$semester_aktif, $tahun_ajaran]);
        
        $types = 'i' . str_repeat('i', count($siswa_ids)) . str_repeat('i', count($materi_ids)) . 'ss';
        $stmt_nilai->bind_param($types, ...$params);
        $stmt_nilai->execute();
        $result_nilai = $stmt_nilai->get_result();
        
        while ($nilai = $result_nilai->fetch_assoc()) {
            $key = $nilai['siswa_id'] . '_' . $nilai['materi_mulok_id'];
            $nilai_data[$key] = $nilai;
        }
        $stmt_nilai->close();
    }
}

$conn->close();

// Konversi semester
function getSemesterText($semester) {
    return ($semester == '1') ? 'Gasal' : 'Genap';
}

// Cek apakah kolom desa/kelurahan ada
$has_desa = false;
try {
    $conn_check = getConnection();
    $check_cols = $conn_check->query("SHOW COLUMNS FROM profil_madrasah LIKE 'desa'");
    if ($check_cols && $check_cols->num_rows > 0) {
        $has_desa = true;
    }
    $conn_check->close();
} catch (Exception $e) {
    $has_desa = false;
}

// Tentukan judul halaman untuk nama file saat di-print
$page_title_rapor = 'Rapor';
if (!empty($siswa_list) && count($siswa_list) === 1) {
    $s = $siswa_list[0];
    $nama_siswa_title = strtoupper(trim($s['nama'] ?? 'Siswa'));
    $kelas_title = trim($kelas_data['nama_kelas'] ?? ($s['nama_kelas'] ?? ''));
    $semester_title = getSemesterText($semester_aktif);
    if (!empty($kelas_title)) {
        $page_title_rapor = $nama_siswa_title . ' - ' . $kelas_title . ' - ' . $semester_title;
    } else {
        $page_title_rapor = $nama_siswa_title . ' - ' . $semester_title;
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($page_title_rapor); ?></title>
    <style>
        @media print {
            @page {
                size: A4;
                margin: 1cm 1.5cm 1cm 1.5cm;
            }
            body {
                margin: 0 !important;
                padding: 0 !important;
            }
            .container {
                margin: 0 !important;
                padding: 0 !important;
                max-width: 100% !important;
            }
            .no-print {
                display: none;
            }
            .cover-page {
                page-break-after: always;
            }
            .nilai-page {
                page-break-after: always;
                page-break-inside: auto;
            }
            .nilai-page:last-child {
                page-break-after: auto;
            }
            .nilai-table {
                page-break-inside: auto;
            }
            .nilai-table tr {
                page-break-inside: avoid;
            }
            .ttd-row, .ttd-center {
                page-break-inside: avoid;
            }
        }
        
        body {
            font-family: Arial, sans-serif;
            font-size: 12pt;
            margin: 0;
            padding: 20px;
            background-color: #fff;
        }
        
        .container {
            max-width: 21cm;
            margin: 0 auto;
            background-color: #fff;
        }
        
        /* Cover Page Styles */
        .logo-container {
            text-align: center;
            margin-bottom: 10px;
            margin-top: 0;
        }
        
        .logo {
            width: 150px;
            height: 150px;
            display: inline-block;
            padding: 10px;
            background-color: #fff;
        }
        
        .logo img {
            width: 100%;
            height: 100%;
            object-fit: contain;
        }
        
        .title {
            text-align: center;
            margin: 20px 0 15px 0;
        }
        
        .title h1 {
            font-size: 16pt;
            font-weight: bold;
            margin: 0;
        }
        
        .info-container {
            border: 2px solid #000;
            padding: 15px;
            margin: 25px 0 15px 0;
        }
        
        .info-siswa-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 20px;
        }
        
        .info-siswa-table td {
            padding: 5px 10px;
            vertical-align: top;
            font-size: 12pt;
        }
        
        .info-siswa-table td:first-child {
            text-align: left;
            width: 35%;
            padding-right: 15px;
        }
        
        .info-siswa-table td:last-child {
            text-align: left;
            width: 65%;
        }
        
        .info-table {
            width: 100%;
            border-collapse: collapse;
            margin: 20px 0;
        }
        
        .info-table td {
            padding: 5px 10px;
            vertical-align: top;
            font-size: 12pt;
        }
        
        .info-table td:first-child {
            text-align: left;
            width: 35%;
            padding-right: 15px;
        }
        
        .info-table td:last-child {
            text-align: left;
            width: 65%;
        }
        
        .footer {
            margin-top: 120px;
            text-align: center;
            font-size: 14pt;
            font-weight: bold;
        }
        
        /* Nilai Page Styles */
        .header {
            display: flex;
            align-items: center;
            margin-top: 0;
            margin-bottom: 10px;
            gap: 15px;
        }
        
        .logo-container-nilai {
            flex-shrink: 0;
            margin-top: 0;
        }
        
        .logo-nilai {
            width: 70px;
            height: 70px;
            display: block;
            padding: 5px;
            background-color: #fff;
            margin-top: 0;
        }
        
        .logo-nilai img {
            width: 100%;
            height: 100%;
            object-fit: contain;
        }
        
        .header-content {
            flex: 1;
            text-align: center;
        }
        
        .header h1 {
            font-size: 14pt;
            font-weight: bold;
            margin: 0;
        }
        
        .identitas-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 20px;
            font-size: 11pt;
        }
        
        .identitas-table td {
            padding: 5px 10px;
            text-align: left;
        }
        
        .identitas-table td.label {
            width: 18%;
        }
        
        .identitas-table td.colon {
            width: 2%;
            padding: 5px 5px;
        }
        
        .identitas-table td.value {
            width: 35%;
        }
        
        .identitas-table tr:last-child td.value {
            width: 50%;
        }
        
        .nilai-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 20px;
            font-size: 11pt;
        }
        
        .nilai-table th,
        .nilai-table td {
            border: 1px solid #000;
            padding: 8px;
            text-align: left;
        }
        
        .nilai-table th {
            background-color: #f0f0f0;
            font-weight: bold;
            text-align: center;
        }
        
        .nilai-table .no-col {
            width: 5%;
            text-align: center;
        }
        
        .nilai-table .materi-col {
            width: 30%;
        }
        
        .nilai-table .nilai-col {
            width: 10%;
            text-align: center;
        }
        
        .nilai-table .predikat-col {
            width: 10%;
            text-align: center;
        }
        
        .nilai-table .deskripsi-col {
            width: 45%;
        }
        
        .kategori-header {
            font-weight: bold;
            background-color: #e0e0e0;
        }
        
        .tanggal {
            text-align: right;
            margin-bottom: 20px;
            margin-top: 20px;
            font-size: 11pt;
        }
        
        .ttd-row {
            display: flex;
            justify-content: space-between;
            margin-bottom: 30px;
        }
        
        .ttd-item {
            width: 30%;
            text-align: center;
        }
        
        .ttd-item label {
            display: block;
            margin-bottom: 50px;
            font-size: 11pt;
        }
        
        .ttd-item .nama {
            font-weight: bold;
            margin-top: 5px;
            font-size: 11pt;
        }
        
        .ttd-center {
            text-align: center;
            margin-top: 10px;
        }
        
        .ttd-center label {
            display: block;
            margin-bottom: 40px;
            font-size: 11pt;
        }
        
        .ttd-center .nama {
            font-weight: bold;
            margin-top: 5px;
            font-size: 11pt;
        }
        
        .print-button-container {
            text-align: center;
            margin-bottom: 20px;
            padding: 10px;
        }
        
        @media print {
            .print-button-container {
                display: none;
            }
        }
    </style>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
</head>
<body>
    <div class="print-button-container">
        <button onclick="window.print()" style="padding: 10px 20px; font-size: 16px; cursor: pointer;">
            <i class="fas fa-print"></i> Cetak Dokumen
        </button>
    </div>
    <div class="container">
        <?php foreach ($siswa_list as $index => $siswa): ?>
            <!-- Cover Page -->
            <div class="cover-page">
                <!-- Logo -->
                <div class="logo-container">
                    <div class="logo">
                        <?php if (!empty($profil_madrasah['logo'])): ?>
                            <img src="../uploads/<?php echo htmlspecialchars($profil_madrasah['logo']); ?>" alt="Logo Madrasah">
                        <?php else: ?>
                            <div style="text-align: center; padding-top: 30px; color: #2d5016; font-weight: bold;">
                                <div style="font-size: 10pt;">MADRASAH</div>
                                <div style="font-size: 10pt;">IBTIDAIYAH</div>
                                <div style="font-size: 12pt; margin-top: 5px;">SULTAN</div>
                                <div style="font-size: 12pt;">FATTAH</div>
                                <div style="font-size: 9pt; margin-top: 5px;">SUKOSONO</div>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
                
                <!-- Judul -->
                <div class="title">
                    <h1>LAPORAN PENILAIAN<br>MULOK KHUSUS</h1>
                </div>
                
                <!-- Container untuk semua info (siswa + madrasah) -->
                <div class="info-container">
                    <!-- Info Siswa -->
                    <div class="info-siswa-box">
                        <table class="info-siswa-table">
                            <tr>
                                <td>Nama Siswa</td>
                                <td>: <?php echo htmlspecialchars(strtoupper($siswa['nama'] ?? '-')); ?></td>
                            </tr>
                            <tr>
                                <td>NISN</td>
                                <td>: <?php echo htmlspecialchars($siswa['nisn'] ?? '-'); ?></td>
                            </tr>
                        </table>
                    </div>
                    
                    <hr style="border: 1px solid #000; margin: 20px 0;">
                    
                    <!-- Info Madrasah -->
                    <table class="info-table">
                        <tr>
                            <td>Nama Madrasah</td>
                            <td>: <?php echo htmlspecialchars($profil_madrasah['nama_madrasah'] ?? 'MIS Sultan Fattah Sukosono'); ?></td>
                        </tr>
                        <tr>
                            <td>NSM</td>
                            <td>: <?php echo htmlspecialchars($profil_madrasah['nsm'] ?? '-'); ?></td>
                        </tr>
                        <tr>
                            <td>Alamat Madrasah</td>
                            <td>: <?php echo htmlspecialchars($profil_madrasah['alamat'] ?? '-'); ?></td>
                        </tr>
                        <tr>
                            <td>Desa / Kelurahan</td>
                            <td>: <?php 
                                if ($has_desa && !empty($profil_madrasah['desa'])) {
                                    echo htmlspecialchars($profil_madrasah['desa']);
                                } else {
                                    echo 'Sukosono';
                                }
                            ?></td>
                        </tr>
                        <tr>
                            <td>Kecamatan</td>
                            <td>: <?php echo htmlspecialchars($profil_madrasah['kecamatan'] ?? '-'); ?></td>
                        </tr>
                        <tr>
                            <td>Kabupaten / Kota</td>
                            <td>: <?php echo htmlspecialchars($profil_madrasah['kabupaten'] ?? '-'); ?></td>
                        </tr>
                        <tr>
                            <td>Provinsi</td>
                            <td>: <?php echo htmlspecialchars($profil_madrasah['provinsi'] ?? '-'); ?></td>
                        </tr>
                        <?php if (!empty($profil_madrasah['website'])): ?>
                        <tr>
                            <td>Website</td>
                            <td>: <?php echo htmlspecialchars($profil_madrasah['website']); ?></td>
                        </tr>
                        <?php endif; ?>
                        <?php if (!empty($profil_madrasah['email'])): ?>
                        <tr>
                            <td>Email</td>
                            <td>: <?php echo htmlspecialchars($profil_madrasah['email']); ?></td>
                        </tr>
                        <?php endif; ?>
                    </table>
                </div>
                
                <!-- Footer -->
                <div class="footer">
                    <div>YAYASAN SULTAN FATTAH JEPARA</div>
                    <div>MADRASAH IBTIDAIYAH SULTAN FATTAH</div>
                    <div>SUKOSONO KEDUNG JEPARA</div>
                </div>
            </div>
            
            <!-- Nilai Page -->
            <div class="nilai-page">
                <!-- Header -->
                <div class="header">
                    <!-- Logo -->
                    <div class="logo-container-nilai">
                        <div class="logo-nilai">
                            <?php if (!empty($profil_madrasah['logo'])): ?>
                                <img src="../uploads/<?php echo htmlspecialchars($profil_madrasah['logo']); ?>" alt="Logo Madrasah">
                            <?php else: ?>
                                <div style="text-align: center; padding-top: 15px; color: #2d5016; font-weight: bold;">
                                    <div style="font-size: 8pt;">MADRASAH</div>
                                    <div style="font-size: 8pt;">IBTIDAIYAH</div>
                                    <div style="font-size: 10pt; margin-top: 2px;">SULTAN</div>
                                    <div style="font-size: 10pt;">FATTAH</div>
                                    <div style="font-size: 7pt; margin-top: 2px;">SUKOSONO</div>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                    
                    <!-- Header Content -->
                    <div class="header-content">
                        <h1>LAPORAN PENILAIAN MULOK KHUSUS<br><?php echo htmlspecialchars(strtoupper($profil_madrasah['nama_madrasah'] ?? 'MI SULTAN FATTAH SUKOSONO')); ?></h1>
                    </div>
                </div>
                
                <!-- Identitas Siswa -->
                <table class="identitas-table">
                    <tr>
                        <td class="label">Nama Siswa</td>
                        <td class="colon">:</td>
                        <td class="value"><?php echo htmlspecialchars(strtoupper($siswa['nama'] ?? '-')); ?></td>
                        <td class="label">Kelas</td>
                        <td class="colon">:</td>
                        <td class="value"><?php echo htmlspecialchars($kelas_data['nama_kelas'] ?? '-'); ?></td>
                    </tr>
                    <tr>
                        <td class="label">NISN</td>
                        <td class="colon">:</td>
                        <td class="value"><?php echo htmlspecialchars($siswa['nisn'] ?? '-'); ?></td>
                        <td class="label">Tahun Ajaran</td>
                        <td class="colon">:</td>
                        <td class="value"><?php echo htmlspecialchars($tahun_ajaran); ?></td>
                    </tr>
                    <tr>
                        <td class="label">Semester</td>
                        <td class="colon">:</td>
                        <td class="value"><?php echo getSemesterText($semester_aktif); ?></td>
                        <td colspan="3"></td>
                    </tr>
                </table>
                
                <!-- Tabel Nilai -->
                <table class="nilai-table">
                    <thead>
                        <tr>
                            <th class="no-col">No</th>
                            <th class="materi-col">Materi</th>
                            <th class="nilai-col">Nilai</th>
                            <th class="predikat-col">Predikat</th>
                            <th class="deskripsi-col">Deskripsi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php 
                        $no = 1;
                        $total_nilai = 0;
                        $count_nilai = 0;
                        $current_kategori = '';
                        
                        foreach ($materi_list as $materi): 
                            $key = $siswa['id'] . '_' . $materi['id'];
                            $nilai = $nilai_data[$key] ?? null;
                            
                            $kategori = '';
                            if ($has_kategori_mulok && !empty($materi['kategori_mulok'])) {
                                $kategori = $materi['kategori_mulok'];
                            } elseif (!empty($materi['kode_mulok'])) {
                                $kategori = $materi['kode_mulok'];
                            }
                            
                            $nilai_value = $nilai ? ($nilai['nilai_pengetahuan'] ?? $nilai['harian'] ?? '') : '';
                            $predikat = $nilai ? ($nilai['predikat'] ?? '') : '';
                            $deskripsi = ''; // Selalu hitung ulang, tidak pakai dari database
                            
                            // Check if nilai_value is not empty string or null
                            $is_nilai_set = ($nilai_value !== '' && $nilai_value !== null);
                            
                            if (empty($predikat) && $is_nilai_set) {
                                $predikat = hitungPredikat($nilai_value);
                            }
                    
                    if (!empty($predikat) && $predikat != '-' && !empty($materi['nama_mulok'])) {
                        $deskripsi = hitungDeskripsi($predikat, $materi['nama_mulok'], $kategori);
                    }
                    
                    // Tampilkan kategori sebagai header jika berbeda
                    $show_kategori = false;
                    if (!empty($kategori) && $kategori != $current_kategori) {
                        $show_kategori = true;
                        $current_kategori = $kategori;
                    }
                    
                    if ($show_kategori && !empty($kategori)):
                        ?>
                        <tr class="kategori-header">
                            <td colspan="5"><?php echo htmlspecialchars($kategori); ?></td>
                        </tr>
                    <?php endif; ?>
                        <tr>
                            <td class="no-col"><?php echo $no++; ?></td>
                            <td class="materi-col">
                                <?php echo htmlspecialchars($materi['nama_mulok']); ?>
                            </td>
                            <td class="nilai-col"><?php echo htmlspecialchars($is_nilai_set ? $nilai_value : '-'); ?></td>
                            <td class="predikat-col"><?php echo htmlspecialchars((!empty($predikat) && $predikat != '-') ? $predikat : '-'); ?></td>
                            <td class="deskripsi-col"><?php echo htmlspecialchars((!empty($deskripsi) && $deskripsi != '-') ? $deskripsi : '-'); ?></td>
                        </tr>
                        <?php 
                            if ($is_nilai_set) {
                                $total_nilai += floatval($nilai_value);
                                $count_nilai++;
                            }
                        endforeach; 
                        ?>
                        <tr>
                            <td colspan="2" style="font-weight: bold; text-align: right;">RERATA</td>
                            <td class="nilai-col" style="font-weight: bold;"><?php echo $count_nilai > 0 ? round($total_nilai / $count_nilai, 0) : 0; ?></td>
                            <td colspan="2"></td>
                        </tr>
                    </tbody>
                </table>
                
                <!-- Tanda Tangan -->
                <div class="tanggal">
                    <?php 
                    $tempat_cetak = $pengaturan_cetak['tempat_cetak'] ?? 'Jepara';
                    $tanggal_cetak = $pengaturan_cetak['tanggal_cetak'] ?? date('Y-m-d');
                    echo htmlspecialchars($tempat_cetak) . ', ' . formatTanggalIndonesia($tanggal_cetak);
                    ?>
                </div>
                
                <div class="ttd-row">
                    <div class="ttd-item">
                        <div style="margin-bottom: 5px; font-size: 11pt;">Wali Murid,</div>
                        <div style="height: 70px;"></div>
                        <div class="nama">(<?php echo htmlspecialchars($siswa['orangtua_wali'] ?? '___________________'); ?>)</div>
                    </div>
                    <div class="ttd-item">
                        <div style="margin-bottom: 5px; font-size: 11pt;">Wali Kelas,</div>
                        
                        <?php 
                        $jenis_ttd = $profil_madrasah['jenis_ttd'] ?? 'none';
                        if ($jenis_ttd == 'qrcode'): ?>
                            <div style="height: 70px; margin: 5px auto; display: flex; justify-content: center; align-items: center;">
                                <div id="qrcode-wali-<?php echo $index; ?>"></div>
                            </div>
                            <script>
                                new QRCode(document.getElementById("qrcode-wali-<?php echo $index; ?>"), {
                                    text: "Ditandatangani secara elektronik oleh: <?php echo addslashes($kelas_data['wali_kelas_nama'] ?? 'Wali Kelas'); ?>",
                                    width: 70,
                                    height: 70,
                                    colorDark : "#000000",
                                    colorLight : "#ffffff",
                                    correctLevel : QRCode.CorrectLevel.H
                                });
                            </script>
                        <?php else: ?>
                            <div style="height: 70px;"></div>
                        <?php endif; ?>
                        
                        <div class="nama">(<?php echo htmlspecialchars($kelas_data['wali_kelas_nama'] ?? '-'); ?>)</div>
                    </div>
                </div>
                
                <div class="ttd-center">
                    <div style="margin-bottom: 5px; font-size: 11pt;">Mengetahui</div>
                    <div style="font-size: 11pt;">Kepala MI,</div>
                    
                    <!-- Area Tanda Tangan -->
                    <?php 
                    $jenis_ttd = $profil_madrasah['jenis_ttd'] ?? 'none';
                    $ttd_file = $profil_madrasah['ttd_kepala'] ?? '';
                    
                    if ($jenis_ttd == 'image' && !empty($ttd_file) && file_exists('../uploads/' . $ttd_file)): ?>
                        <div style="height: 70px; margin: 5px auto;">
                            <img src="../uploads/<?php echo htmlspecialchars($ttd_file); ?>" style="height: 100%; max-width: 200px; object-fit: contain;">
                        </div>
                    <?php elseif ($jenis_ttd == 'qrcode'): ?>
                        <div style="height: 70px; margin: 5px auto; display: flex; justify-content: center; align-items: center;">
                            <div id="qrcode-<?php echo $index; ?>"></div>
                        </div>
                        <script>
                            new QRCode(document.getElementById("qrcode-<?php echo $index; ?>"), {
                                text: "Ditandatangani secara elektronik oleh: <?php echo addslashes($profil_madrasah['nama_kepala'] ?? 'Kepala Madrasah'); ?>",
                                width: 70,
                                height: 70,
                                colorDark : "#000000",
                                colorLight : "#ffffff",
                                correctLevel : QRCode.CorrectLevel.H
                            });
                        </script>
                    <?php else: ?>
                        <div style="height: 50px;"></div>
                    <?php endif; ?>
                    
                    <div class="nama">(<?php echo htmlspecialchars($profil_madrasah['nama_kepala'] ?? '-'); ?>)</div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
</body>
</html>
