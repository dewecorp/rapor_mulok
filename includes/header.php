<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
requireLogin();

$conn = getConnection();
$user_id = $_SESSION['user_id'];
try {
    $stmt = $conn->prepare("SELECT * FROM pengguna WHERE id = ?");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $result = $stmt->get_result();
    $user = $result->fetch_assoc();
    
    // Validasi dan sinkronisasi role dari database
    // Pastikan role di session sesuai dengan role di database
    if ($user && isset($user['role'])) {
        $role_db = $user['role'];
        
        // Jika role di session berbeda dengan database, update session
        if (!isset($_SESSION['role']) || $_SESSION['role'] != $role_db) {
            $_SESSION['role'] = $role_db;
        }
        
        // Update user array dengan role yang benar
        $user['role'] = $_SESSION['role'];
    }
} catch (Exception $e) {
    $user = null;
}

// Ambil profil madrasah untuk logo
try {
    $query_profil = "SELECT * FROM profil_madrasah LIMIT 1";
    $result_profil = $conn->query($query_profil);
    $profil = $result_profil ? $result_profil->fetch_assoc() : null;
} catch (Exception $e) {
    $profil = null;
}

// Ambil materi yang diampu oleh wali kelas di semester aktif
$materi_wali_kelas = [];
$materi_wali_kelas_by_kategori = [];
$materi_guru = [];
$materi_guru_by_kategori = [];

// Cek apakah kolom kategori_mulok ada (untuk semua role)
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

// Kolom label kategori materi yang aman (fallback ke id bila kolom tidak ada)
$rmd_kolom_kategori = $has_kategori_mulok ? 'kategori_mulok' : ($has_kode_mulok ? 'kode_mulok' : 'id');

/**
 * Cek apakah nilai materi sudah dikirim untuk kelas pada semester/tahun ajaran aktif.
 */
function rmd_nilai_sudah_dikirim($conn, $materi_id, $kelas_id, $semester, $tahun_ajaran): bool
{
    $materi_id = (int) $materi_id;
    $kelas_id = (int) $kelas_id;
    $semester = (string) $semester;
    $tahun_ajaran = str_replace('-', '/', trim((string) $tahun_ajaran));

    if ($materi_id <= 0 || $kelas_id <= 0 || $semester === '' || $tahun_ajaran === '') {
        return false;
    }

    try {
        $stmt_kirim = $conn->prepare("SELECT id FROM nilai_kirim_status
                                      WHERE materi_mulok_id = ?
                                        AND kelas_id = ?
                                        AND semester = ?
                                        AND REPLACE(tahun_ajaran, '-', '/') = ?
                                        AND status = 'terkirim'
                                      LIMIT 1");
        $stmt_kirim->bind_param("iiss", $materi_id, $kelas_id, $semester, $tahun_ajaran);
        $stmt_kirim->execute();
        $result_kirim = $stmt_kirim->get_result();
        $sudah_dikirim = $result_kirim && $result_kirim->num_rows > 0;
        $stmt_kirim->close();

        return $sudah_dikirim;
    } catch (Exception $e) {
        return false;
    }
}

if ($user && $user['role'] == 'wali_kelas') {
    try {
        $semester_aktif = $profil['semester_aktif'] ?? '1';
        $tahun_ajaran_aktif = $profil['tahun_ajaran_aktif'] ?? '';
        // Ambil materi yang diampu oleh wali kelas di semester aktif
        // Filter berdasarkan kelas yang diampu oleh wali kelas tersebut
        $kolom_kategori = $has_kategori_mulok ? 'm.kategori_mulok' : ($has_kode_mulok ? 'm.kode_mulok' : 'm.id');
        $stmt_materi = $conn->prepare("SELECT DISTINCT m.id, m.nama_mulok, k.nama_kelas, k.id as kelas_id, $kolom_kategori as kategori
                      FROM mengampu_materi mm
                      INNER JOIN materi_mulok m ON mm.materi_mulok_id = m.id
                      INNER JOIN kelas k ON mm.kelas_id = k.id
                      WHERE mm.guru_id = ? AND m.semester = ? AND k.wali_kelas_id = ?
                      ORDER BY kategori, m.nama_mulok");
        $stmt_materi->bind_param("isi", $user_id, $semester_aktif, $user_id);
        $stmt_materi->execute();
        $result_materi = $stmt_materi->get_result();
        if ($result_materi) {
            while ($row_materi = $result_materi->fetch_assoc()) {
                $row_materi['nilai_dikirim'] = rmd_nilai_sudah_dikirim($conn, $row_materi['id'], $row_materi['kelas_id'] ?? 0, $semester_aktif, $tahun_ajaran_aktif);
                $materi_wali_kelas[] = $row_materi;
                
                // Kelompokkan berdasarkan kategori
                $kategori = $row_materi['kategori'] ?? 'Lainnya';
                if (!isset($materi_wali_kelas_by_kategori[$kategori])) {
                    $materi_wali_kelas_by_kategori[$kategori] = [];
                }
                $materi_wali_kelas_by_kategori[$kategori][] = $row_materi;
            }
        }
        $stmt_materi->close();
    } catch (Exception $e) {
        $materi_wali_kelas = [];
        $materi_wali_kelas_by_kategori = [];
    }
} elseif ($user && $user['role'] == 'guru') {
    try {
        $semester_aktif = $profil['semester_aktif'] ?? '1';
        $tahun_ajaran_aktif = $profil['tahun_ajaran_aktif'] ?? '';
        // Ambil materi yang diampu oleh guru di semester aktif
        $kolom_kategori = $has_kategori_mulok ? 'm.kategori_mulok' : ($has_kode_mulok ? 'm.kode_mulok' : 'm.id');
        $stmt_materi = $conn->prepare("SELECT DISTINCT m.id, m.nama_mulok, k.nama_kelas, k.id as kelas_id, $kolom_kategori as kategori
                      FROM mengampu_materi mm
                      INNER JOIN materi_mulok m ON mm.materi_mulok_id = m.id
                      INNER JOIN kelas k ON mm.kelas_id = k.id
                      WHERE mm.guru_id = ? AND m.semester = ?
                      ORDER BY kategori, m.nama_mulok");
        $stmt_materi->bind_param("is", $user_id, $semester_aktif);
        $stmt_materi->execute();
        $result_materi = $stmt_materi->get_result();
        if ($result_materi) {
            while ($row_materi = $result_materi->fetch_assoc()) {
                $row_materi['nilai_dikirim'] = rmd_nilai_sudah_dikirim($conn, $row_materi['id'], $row_materi['kelas_id'] ?? 0, $semester_aktif, $tahun_ajaran_aktif);
                $materi_guru[] = $row_materi;
                
                // Kelompokkan berdasarkan kategori
                $kategori = $row_materi['kategori'] ?? 'Lainnya';
                if (!isset($materi_guru_by_kategori[$kategori])) {
                    $materi_guru_by_kategori[$kategori] = [];
                }
                $materi_guru_by_kategori[$kategori][] = $row_materi;
            }
        }
        $stmt_materi->close();
    } catch (Exception $e) {
        $materi_guru = [];
        $materi_guru_by_kategori = [];
    }
}

// Fungsi untuk mendapatkan path relatif ke root aplikasi secara konsisten
// Menggunakan session untuk menyimpan base path agar konsisten
function getBasePath() {
    // Gunakan fungsi getRelativePath() dari config.php untuk konsistensi
    return getRelativePath();
}
$basePath = getBasePath();

/** Path script saat ini (untuk sidebar: buka submenu induk + tandai menu aktif) */
$rmd_script = $_SERVER['SCRIPT_NAME'] ?? '';
$rmd_script = strtolower(str_replace('\\', '/', $rmd_script));

/**
 * Cocokkan fragmen path aplikasi terhadap SCRIPT_NAME (mis. lembaga/profil.php).
 */
function rmd_script_has(string $script, string $fragment): bool
{
    return $fragment !== '' && strpos($script, strtolower(str_replace('\\', '/', $fragment))) !== false;
}

$rmd_sidebar = [
    'open_lembagaMenu' => rmd_script_has($rmd_script, '/lembaga/'),
    'open_guruMenu' => rmd_script_has($rmd_script, '/guru/data.php') || rmd_script_has($rmd_script, '/guru/mengampu.php'),
    'open_siswaMenu' => rmd_script_has($rmd_script, '/siswa/'),
    'open_raporMenu' => rmd_script_has($rmd_script, '/rapor/'),
    'open_materiMenu' => rmd_script_has($rmd_script, '/wali-kelas/materi'),
    'open_waliMenu' => rmd_script_has($rmd_script, '/wali-kelas/siswa')
        || rmd_script_has($rmd_script, '/wali-kelas/status-nilai')
        || rmd_script_has($rmd_script, '/wali-kelas/rapor'),
    'open_materiMenuGuru' => rmd_script_has($rmd_script, '/guru/penilaian')
        || rmd_script_has($rmd_script, '/guru/materi-diampu'),
    'dashboard' => (bool) preg_match('#/index\\.php$#', $rmd_script)
        && !preg_match('#/(lembaga|guru|siswa|rapor|pengguna|pengaturan|backup|wali-kelas)/#', $rmd_script),
];

$rmd_open_kategori_wali = null;
$rmd_open_kategori_guru = null;
if (($user['role'] ?? '') === 'wali_kelas' && !empty($materi_wali_kelas_by_kategori)) {
    $mid = isset($_GET['id']) ? (int) $_GET['id'] : 0;
    if ($mid > 0) {
        foreach ($materi_wali_kelas_by_kategori as $kat => $lst) {
            foreach ($lst as $mrow) {
                if ((int) ($mrow['id'] ?? 0) === $mid) {
                    $rmd_open_kategori_wali = md5((string) $kat);
                    break 2;
                }
            }
        }
    }
}
if (($user['role'] ?? '') === 'guru' && !empty($materi_guru_by_kategori)) {
    $gid = isset($_GET['materi_id']) ? (int) $_GET['materi_id'] : 0;
    if ($gid > 0) {
        foreach ($materi_guru_by_kategori as $kat => $lst) {
            foreach ($lst as $mrow) {
                if ((int) ($mrow['id'] ?? 0) === $gid) {
                    $rmd_open_kategori_guru = md5((string) $kat);
                    break 2;
                }
            }
        }
    }
}

// Ambil page title - prioritas: variabel lokal $page_title > session > default
// Variabel lokal $page_title harus di-set sebelum include header.php
if (isset($page_title) && !empty($page_title)) {
    $page_title_value = $page_title;
} elseif (isset($_SESSION['page_title']) && !empty($_SESSION['page_title'])) {
    $page_title_value = $_SESSION['page_title'];
    // Clear session setelah digunakan
    unset($_SESSION['page_title']);
} else {
    $page_title_value = APP_SHORT;
}

// Format title: Page Title - APP_NAME
$full_title = $page_title_value . ' - ' . APP_NAME;
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <!-- Prevent browser cache untuk development -->
    <meta http-equiv="Cache-Control" content="no-cache, no-store, must-revalidate">
    <meta http-equiv="Pragma" content="no-cache">
    <meta http-equiv="Expires" content="0">
    <title><?php echo htmlspecialchars($full_title); ?></title>
    
    <!-- Favicon menggunakan logo sekolah -->
    <?php if (!empty($profil['logo'])): ?>
        <link rel="icon" type="image/png" href="<?php echo $basePath; ?>uploads/<?php echo htmlspecialchars($profil['logo']); ?>">
        <link rel="shortcut icon" type="image/png" href="<?php echo $basePath; ?>uploads/<?php echo htmlspecialchars($profil['logo']); ?>">
        <link rel="apple-touch-icon" href="<?php echo $basePath; ?>uploads/<?php echo htmlspecialchars($profil['logo']); ?>">
    <?php else: ?>
        <link rel="icon" type="image/png" href="<?php echo $basePath; ?>uploads/logo.png">
        <link rel="shortcut icon" type="image/png" href="<?php echo $basePath; ?>uploads/logo.png">
    <?php endif; ?>
    
    <!-- Cache busting version - gunakan APP_VERSION saja untuk production -->
    <?php 
    // Untuk development, gunakan timestamp. Untuk production, gunakan APP_VERSION saja
    // Ubah ke time() jika perlu force refresh saat development
    $cache_version = APP_VERSION; // Gunakan APP_VERSION untuk cache yang lebih baik
    // $cache_version = APP_VERSION . '.' . time(); // Uncomment untuk development
    ?>
    
    <!-- Bootstrap CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css?v=<?php echo $cache_version; ?>" rel="stylesheet">
    <!-- Font Awesome -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css?v=<?php echo $cache_version; ?>">
    <!-- DataTables -->
    <link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap5.min.css?v=<?php echo $cache_version; ?>">
    <!-- SweetAlert2 -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css?v=<?php echo $cache_version; ?>">
    
    <!-- Toastr -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/toastr.js/latest/toastr.min.css?v=<?php echo $cache_version; ?>">
    <!-- Select2 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet" />
    <link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet" />
    
    <style>
        :root {
            --hijau-kemenag: #2d5016;
            --hijau-kemenag-light: #4a7c2a;
            --hijau-kemenag-dark: #1a3009;
            /* Diisi ulang via JS agar konten turun dari bawah navbar fixed (tinggi mobile bisa > 56px) */
            --rmd-navbar-offset: 56px;
        }
        
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background-color: #f5f5f5;
            font-size: 14px;
            /* Optimasi rendering */
            -webkit-font-smoothing: antialiased;
            -moz-osx-font-smoothing: grayscale;
            margin: 0;
            padding: 0;
            padding-top: var(--rmd-navbar-offset);
        }
        
        html {
            scroll-behavior: smooth;
            scroll-padding-top: var(--rmd-navbar-offset);
        }
        
        /* Perbesar semua font untuk keterbacaan yang lebih baik */
        * {
            font-size: inherit;
        }
        
        h1 { font-size: 2rem; }
        h2 { font-size: 1.75rem; }
        h3 { font-size: 1.5rem; }
        h4 { font-size: 1.25rem; }
        h5 { font-size: 1.1rem; }
        h6 { font-size: 1rem; }
        
        p, span, div, label {
            font-size: 14px;
        }
        
        input, select, textarea, button {
            font-size: 14px !important;
        }
        
        .navbar {
            background: linear-gradient(135deg, var(--hijau-kemenag) 0%, var(--hijau-kemenag-light) 100%);
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
            z-index: 1030;
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            width: 100%;
        }
        
        .sidebar-overlay {
            position: fixed;
            left: 0;
            right: 0;
            bottom: 0;
            top: var(--rmd-navbar-offset, 56px);
            background: rgba(0, 0, 0, 0.5);
            z-index: 999;
            display: none;
        }
        
        .navbar-brand {
            font-weight: bold;
            color: white !important;
            display: flex;
            align-items: center;
            text-decoration: none;
        }
        
        .navbar-brand img {
            height: 40px;
            margin-right: 10px;
            filter: drop-shadow(0 0 3px rgba(255, 255, 255, 0.8));
        }
        
        .navbar-brand-content {
            display: flex;
            flex-direction: column;
            line-height: 1.2;
        }
        
        .navbar-brand-app-name {
            font-size: 20px;
            font-weight: bold;
            margin: 0;
            display: flex;
            align-items: center;
            gap: 15px;
        }
        
        .navbar-brand-school-name {
            font-size: 16px;
            font-weight: normal;
            opacity: 0.9;
            margin: 0;
            margin-top: 2px;
        }
        
        .navbar-brand-academic-info {
            font-size: 15px;
            font-weight: normal;
            opacity: 0.85;
            padding: 5px 12px;
            background-color: rgba(255, 255, 255, 0.15);
            border-radius: 4px;
            white-space: nowrap;
        }
        
        .user-info {
            display: flex;
            align-items: center;
            flex: 0 0 auto;
            margin-right: 15px;
            min-width: 0;
            max-width: 200px;
        }
        
        .user-details {
            display: flex;
            flex-direction: column;
            gap: 4px;
            text-align: right;
            min-width: 0;
            flex: 0 0 auto;
            max-width: 100%;
            overflow: hidden;
        }
        
        .user-name {
            font-weight: 600;
            font-size: 15px;
            color: white;
            margin: 0;
            padding: 0;
            white-space: nowrap;
            text-align: right;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        
        .user-role {
            display: flex;
            align-items: center;
            gap: 8px;
            margin: 0;
            padding: 0;
            justify-content: flex-end;
            min-width: 0;
        }
        
        .user-role-text {
            font-size: 13px;
            color: white;
            opacity: 0.9;
            white-space: nowrap;
            margin: 0;
            padding: 0;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        
        .user-avatar-wrapper {
            flex-shrink: 0 !important;
            width: 40px !important;
            height: 40px !important;
            position: relative !important;
            margin-left: auto !important;
            flex: 0 0 40px !important;
            order: 999 !important;
            overflow: visible !important;
        }
        
        .user-avatar {
            width: 40px !important;
            height: 40px !important;
            border-radius: 50%;
            object-fit: cover;
            border: 2px solid white;
            cursor: pointer;
            flex-shrink: 0;
            display: block !important;
        }
        
        .user-avatar:hover {
            border-color: rgba(255, 255, 255, 0.8);
            box-shadow: 0 0 0 2px rgba(255, 255, 255, 0.3);
        }
        
        .user-dropdown-menu {
            position: absolute;
            top: 100%;
            right: 0;
            margin-top: 8px;
            background: white;
            border-radius: 8px;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.15);
            min-width: 180px;
            z-index: 1050;
            display: none;
        }
        
        .user-dropdown-menu.show {
            display: block;
        }
        
        .user-dropdown-item {
            padding: 12px 16px;
            color: #333;
            text-decoration: none;
            display: flex;
            align-items: center;
            gap: 10px;
            transition: background-color 0.2s;
            border-bottom: 1px solid #f0f0f0;
        }
        
        .user-dropdown-item:last-child {
            border-bottom: none;
        }
        
        .user-dropdown-item:hover {
            background-color: #f5f5f5;
            color: #2d5016;
        }
        
        .user-dropdown-item.logout {
            color: #dc3545;
        }
        
        .user-dropdown-item.logout:hover {
            background-color: #fff5f5;
            color: #c82333;
        }
        
        .datetime-info {
            color: white;
            text-align: center;
            font-size: 14px;
            margin: 0;
            padding: 0;
            position: absolute;
            left: 50%;
            top: 50%;
            transform: translate(-50%, -50%);
            pointer-events: none;
            z-index: 0;
        }
        
        .datetime-info #datetime {
            white-space: nowrap;
        }
        
        /* Sembunyikan jam di mode mobile dan tablet */
        @media (max-width: 991px) {
            .datetime-info {
                display: none !important;
            }
        }
        
        .navbar .container-fluid {
            display: flex;
            align-items: center;
            width: 100%;
            position: relative;
            justify-content: space-between;
            padding-right: 15px;
        }
        
        .navbar-brand {
            flex: 0 0 auto;
            z-index: 1;
        }
        
        .navbar .ms-auto {
            margin-left: auto !important;
            display: flex !important;
            align-items: center !important;
            gap: 15px !important;
            width: auto !important;
            flex-wrap: nowrap !important;
            flex-shrink: 0 !important;
            z-index: 1 !important;
            justify-content: flex-end !important;
            min-width: fit-content !important;
        }
        
        .sidebar {
            min-height: calc(100vh - var(--rmd-navbar-offset));
            background: linear-gradient(180deg, #e8f5e9 0%, #c8e6c9 100%);
            box-shadow: 2px 0 10px rgba(0,0,0,0.05);
            overflow-x: hidden;
            overflow-y: auto;
            scroll-behavior: smooth;
            -webkit-overflow-scrolling: touch;
            scrollbar-width: thin;
            scrollbar-color: #a1c997 transparent;
            transition: width 0.3s ease;
            position: relative;
        }

        .sidebar::-webkit-scrollbar {
            width: 6px;
        }

        .sidebar::-webkit-scrollbar-track {
            background: transparent;
        }

        .sidebar::-webkit-scrollbar-thumb {
            background-color: rgba(45, 80, 22, 0.25);
            border-radius: 10px;
        }

        .sidebar::-webkit-scrollbar-thumb:hover {
            background-color: rgba(45, 80, 22, 0.45);
        }
        
        .sidebar .nav {
            padding-top: 20px;
        }
        
        .sidebar .nav-link:first-child {
            margin-top: 0;
        }
        
        @media (min-width: 992px) {
            .sidebar {
                position: fixed;
                top: var(--rmd-navbar-offset);
                left: 0;
                height: calc(100vh - var(--rmd-navbar-offset));
                z-index: 1020;
                width: 250px;
            }
            
            .sidebar.collapsed {
                width: 70px !important;
            }
            
            .content-wrapper {
                margin-left: 250px;
                transition: margin-left 0.3s ease;
                padding-top: 30px;
            }
            
            .sidebar.collapsed ~ .content-wrapper,
            .row .sidebar.collapsed ~ .content-wrapper {
                margin-left: 70px;
            }
        }
        
        .sidebar.collapsed {
            width: 70px !important;
        }
        
        .sidebar.collapsed .nav-link {
            padding: 10px;
            justify-content: center;
            text-align: center;
        }
        
        .sidebar.collapsed .nav-link span,
        .sidebar.collapsed .nav-link .float-end {
            display: none !important;
        }
        
        .sidebar.collapsed .nav-link i {
            margin-right: 0;
            font-size: 18px;
        }
        
        .sidebar.collapsed .collapse {
            display: none !important;
        }
        
        @media (max-width: 991px) {
            .sidebar.collapsed {
                width: 70px !important;
            }
        }
        
        .sidebar-toggle-btn {
            position: relative;
            width: 100%;
            margin: 10px 8px 0 8px;
            background: rgba(45, 80, 22, 0.1);
            border: none;
            color: #2d5016;
            padding: 8px 10px;
            border-radius: 5px;
            cursor: pointer;
            z-index: 10;
            transition: background-color 0.2s ease;
            text-align: center;
        }
        
        .sidebar-toggle-btn:hover {
            background: rgba(45, 80, 22, 0.2);
        }
        
        .sidebar.collapsed .sidebar-toggle-btn {
            margin: 10px 5px 0 5px;
            width: auto;
        }
        
        .sidebar.collapsed .sidebar-toggle-btn i {
            transform: rotate(180deg);
        }
        
        .sidebar .nav-link {
            min-width: 0;
            width: calc(100% - 16px);
            max-width: calc(100% - 16px);
            color: #2d5016;
            padding: 10px 15px;
            border-left: 4px solid transparent;
            transition: background-color 0.2s ease, border-color 0.2s ease;
            font-weight: 500;
            margin: 1px 8px;
            border-radius: 8px;
            font-size: 14px;
            line-height: 1.4;
            display: flex;
            align-items: center;
            overflow: hidden;
            box-sizing: border-box;
        }
        
        .sidebar .nav-link span {
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            min-width: 0;
            flex: 1;
        }
        
        .sidebar .nav-link:hover {
            background-color: rgba(45, 80, 22, 0.1);
            border-left-color: var(--hijau-kemenag-light);
            color: var(--hijau-kemenag-dark);
        }
        
        .sidebar .nav-link.active {
            background: linear-gradient(135deg, var(--hijau-kemenag) 0%, var(--hijau-kemenag-light) 100%) !important;
            border-left-color: #fff !important;
            color: white !important;
            font-weight: 600 !important;
            box-shadow: 0 4px 8px rgba(45, 80, 22, 0.3) !important;
        }
        
        .sidebar .nav-link.active i {
            color: white !important;
        }
        
        /* Pastikan style aktif tidak tertimpa oleh hover */
        .sidebar .nav-link.active:hover {
            background: linear-gradient(135deg, var(--hijau-kemenag-dark) 0%, var(--hijau-kemenag) 100%) !important;
            color: white !important;
        }
        
        .sidebar .nav-link.active:hover i {
            color: white !important;
        }
        
        .sidebar .nav-link i {
            width: 20px;
            margin-right: 10px;
            color: inherit;
            transition: color 0.3s ease;
            flex-shrink: 0;
        }
        
        .sidebar .nav-link:hover i {
            color: var(--hijau-kemenag-dark);
        }
        
        /* Style untuk menu materi tanpa icon */
        .sidebar .nav-link.materi-link {
            padding-left: 20px !important;
            padding-right: 10px !important;
        }

        /* Status kirim nilai di menu materi */
        .sidebar .nav-link .rmd-status-nilai {
            flex: 0 0 auto;
            width: 16px;
            margin-left: auto;
            margin-right: 0;
            font-size: 13px;
            line-height: 1;
            text-align: center;
        }

        /* Style untuk submenu */
        .sidebar .nav-link.ps-4 {
            padding-left: 1.75rem !important;
            font-size: 13px;
        }

        .sidebar .nav-link.ps-5 {
            padding-left: 2.25rem !important;
            font-size: 13px;
        }
        
        .sidebar .nav-link.ps-5.active {
            background: linear-gradient(135deg, var(--hijau-kemenag-light) 0%, var(--hijau-kemenag) 100%) !important;
            border-left-color: #fff !important;
            color: white !important;
            font-weight: 600 !important;
        }
        
        .sidebar .nav-link.ps-5.active i {
            color: white !important;
        }
        
        .sidebar .nav-link.ps-5.active:hover {
            background: linear-gradient(135deg, var(--hijau-kemenag) 0%, var(--hijau-kemenag-dark) 100%) !important;
            color: white !important;
        }
        
        .sidebar .nav-link.ps-5.active:hover i {
            color: white !important;
        }
        
        /* Style untuk menu collapse */
        .sidebar .collapse {
            margin-top: 0;
            margin-bottom: 0;
        }
        
        .sidebar .collapse .nav-link {
            background-color: rgba(255, 255, 255, 0.5);
            margin-top: 0;
            margin-bottom: 0;
        }
        
        .sidebar .collapse .nav-link:hover {
            background-color: rgba(45, 80, 22, 0.15);
        }
        
        /* Pastikan submenu tidak menumpuk */
        .sidebar .collapse .nav-link.ps-5 {
            padding-top: 6px !important;
            padding-bottom: 6px !important;
            margin-top: 0 !important;
            margin-bottom: 0 !important;
        }
        
        /* Style untuk parent menu yang memiliki child aktif */
        .sidebar .nav-link.has-active-child {
            background: linear-gradient(135deg, rgba(45, 80, 22, 0.2) 0%, rgba(74, 124, 42, 0.2) 100%) !important;
            border-left-color: var(--hijau-kemenag) !important;
            color: var(--hijau-kemenag-dark) !important;
            font-weight: 600 !important;
            box-shadow: 0 2px 4px rgba(45, 80, 22, 0.2);
        }
        
        .sidebar .nav-link.has-active-child i:not(.fa-chevron-down) {
            color: var(--hijau-kemenag-dark) !important;
        }
        
        /* Pastikan chevron icon pada parent menu yang aktif terlihat jelas */
        .sidebar .nav-link.has-active-child .fa-chevron-down {
            color: var(--hijau-kemenag-dark) !important;
        }
        
        /* Style hover untuk parent menu yang memiliki child aktif */
        .sidebar .nav-link.has-active-child:hover {
            background: linear-gradient(135deg, rgba(45, 80, 22, 0.3) 0%, rgba(74, 124, 42, 0.3) 100%) !important;
            transform: translateX(5px);
        }
        
        /* Style untuk menu logout */
        .sidebar .nav-link.text-danger {
            color: #d32f2f !important;
            border-top: 1px solid rgba(0,0,0,0.1);
            margin-top: 10px;
            padding-top: 16px;
        }
        
        .sidebar .nav-link.text-danger:hover {
            background-color: rgba(211, 47, 47, 0.1);
            color: #b71c1c !important;
        }
        
        .sidebar .nav-link.text-danger.active {
            background: linear-gradient(135deg, #d32f2f 0%, #b71c1c 100%);
            color: white !important;
        }
        
        .content-wrapper {
            padding: 20px;
            padding-top: 30px;
        }
        
        .card {
            border: none;
            border-radius: 10px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.05);
            margin-bottom: 20px;
        }
        
        .card-header {
            background: linear-gradient(135deg, var(--hijau-kemenag) 0%, var(--hijau-kemenag-light) 100%);
            color: white;
            border-radius: 10px 10px 0 0 !important;
            padding: 15px 20px;
            font-weight: 600;
            font-size: 16px;
        }
        
        .btn-primary {
            background-color: var(--hijau-kemenag);
            border-color: var(--hijau-kemenag);
        }
        
        .btn-primary:hover {
            background-color: var(--hijau-kemenag-dark);
            border-color: var(--hijau-kemenag-dark);
        }
        
        .btn-success {
            background-color: var(--hijau-kemenag-light);
            border-color: var(--hijau-kemenag-light);
        }
        
        .btn-success:hover {
            background-color: var(--hijau-kemenag);
            border-color: var(--hijau-kemenag);
        }
        
        .table {
            font-size: 14px;
        }
        
        .table th {
            font-size: 14px;
            font-weight: 600;
        }
        
        .table td {
            font-size: 14px;
        }
        
        .badge {
            padding: 7px 14px;
            font-weight: 500;
            font-size: 13px;
        }
        
        .form-label {
            font-size: 14px;
            font-weight: 500;
        }
        
        .form-control, .form-select {
            font-size: 14px;
            padding: 10px 15px;
        }

        /* Input password: tombol mata di dalam field */
        .rmd-pass {
            position: relative;
            display: block;
            width: 100%;
        }

        .rmd-pass .rmd-pass-input {
            width: 100%;
            padding-right: 46px;
        }

        .rmd-pass .rmd-pass-toggle {
            position: absolute;
            top: 50%;
            right: 6px;
            transform: translateY(-50%);
            width: 34px;
            height: 34px;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 0;
            margin: 0;
            border: 0;
            border-radius: 8px;
            background: transparent;
            color: #7a8a6b;
            font-size: 14px;
            line-height: 1;
            cursor: pointer;
            transition: background 0.15s ease, color 0.15s ease;
        }

        .rmd-pass .rmd-pass-toggle:hover,
        .rmd-pass .rmd-pass-toggle:focus-visible {
            background: #eef6e6;
            color: var(--hijau-kemenag);
            outline: none;
        }

        .rmd-pass .rmd-pass-toggle:active {
            background: #e2eed4;
        }

        .rmd-pass .rmd-pass-input::-ms-reveal,
        .rmd-pass .rmd-pass-input::-ms-clear {
            display: none;
        }
        
        .btn {
            font-size: 14px;
            padding: 10px 20px;
        }
        
        /* Style untuk tombol icon-only */
        .btn i {
            font-size: 13px;
        }
        
        .btn-sm {
            padding: 8px 12px;
        }
        
        .btn-sm i {
            font-size: 13px;
        }
        
        /* Tooltip styling */
        [title] {
            cursor: help;
        }
        
        /* Pastikan tombol icon-only memiliki ukuran konsisten */
        .btn:not(:has(span)):not(:has(strong)):not(:has(b)) {
            min-width: 38px;
        }
        
        .btn-sm:not(:has(span)):not(:has(strong)):not(:has(b)) {
            min-width: 34px;
        }
        
        .navbar-brand {
            font-size: 18px;
        }
        
        /* Perbesar font untuk elemen lainnya */
        .alert {
            font-size: 14px;
        }
        
        .modal-title {
            font-size: 18px;
        }
        
        .modal-body {
            font-size: 14px;
        }
        
        .dropdown-menu {
            font-size: 14px;
        }
        
        .dropdown-item {
            font-size: 14px;
            padding: 10px 20px;
        }
        
        .pagination {
            font-size: 14px;
        }
        
        .page-link {
            font-size: 14px;
            padding: 10px 15px;
        }
        
        .list-group-item {
            font-size: 14px;
        }
        
        .card-body {
            font-size: 14px;
        }
        
        .card-title {
            font-size: 16px;
        }
        
        .card-text {
            font-size: 14px;
        }
        
        small, .small {
            font-size: 13px;
        }
        
        .text-muted {
            font-size: 14px;
        }
        
        /* Responsive untuk navbar user info */
        @media (max-width: 991px) {
            .user-info {
                margin-right: 10px;
                max-width: 150px;
            }
            
            .user-name {
                font-size: 14px;
            }
            
            .user-role-text {
                font-size: 12px;
            }
            
            .user-avatar-wrapper {
                width: 36px;
                height: 36px;
            }
            
            .user-avatar {
                width: 36px;
                height: 36px;
            }
        }
        
        @media (max-width: 768px) {
            .user-details {
                display: none;
            }
            
            .user-info {
                margin-right: 10px;
                max-width: none;
            }
        }
        
        /* Pastikan tidak ada overlap */
        .navbar .ms-auto > * {
            position: relative;
            z-index: 1;
        }
        
        .user-avatar-wrapper {
            z-index: 2 !important;
        }
        
        /* Pastikan user-info dan avatar tidak overlap */
        .navbar .ms-auto {
            min-width: 0;
        }
        
        /* ============================================
           RESPONSIVE DESIGN - MEDIA QUERIES
           ============================================ */
        
        /* Sidebar toggle button */
        .sidebar-toggle {
            display: none;
            border: none;
            background: transparent;
            color: white;
            padding: 8px;
            margin-right: 10px;
        }
        
        .sidebar-toggle:focus {
            outline: none;
            box-shadow: none;
        }
        
        /* Tablet dan Desktop Kecil (max-width: 991px) */
        @media (max-width: 991px) {
            .sidebar-toggle {
                display: block;
            }
            
            .sidebar {
                position: fixed;
                top: var(--rmd-navbar-offset);
                left: -250px;
                width: 250px;
                z-index: 1000;
                transition: left 0.2s ease;
                height: calc(100vh - var(--rmd-navbar-offset));
                overflow-y: auto;
                will-change: left;
            }
            
            .sidebar.show {
                left: 0;
            }
            
            .main-content {
                margin-left: 0 !important;
            }

            /* Cegah konten melebar melewati viewport (scroll horizontal di mobile) */
            .content-wrapper {
                flex: 0 0 100%;
                width: 100%;
                max-width: 100%;
                min-width: 0;
                margin-left: 0 !important;
            }
            
            .card-header h5 {
                font-size: 1rem;
            }
            
            .table-responsive {
                overflow-x: auto;
                -webkit-overflow-scrolling: touch;
            }
            
            .btn-group {
                flex-wrap: wrap;
            }
            
            .btn-group .btn {
                margin-bottom: 5px;
            }
        }
        
        /* Tablet (max-width: 768px) */
        @media (max-width: 768px) {
            .container-fluid {
                padding-left: 10px;
                padding-right: 10px;
            }
            
            .card {
                margin-bottom: 15px;
            }
            
            .card-body {
                padding: 15px;
            }
            
            .card-header {
                padding: 10px 15px;
            }
            
            .card-header .btn {
                font-size: 12px;
                padding: 6px 10px;
            }
            
            .table {
                font-size: 12px;
            }
            
            .table th,
            .table td {
                padding: 8px 6px;
            }
            
            .btn {
                font-size: 12px;
                padding: 8px 12px;
            }
            
            .btn-sm {
                padding: 6px 10px;
                font-size: 11px;
            }
            
            .form-control,
            .form-select {
                font-size: 14px;
                padding: 8px 12px;
            }
            
            .navbar-brand {
                font-size: 18px;
            }
            
            .navbar-brand-app-name {
                font-size: 18px;
            }
            
            .navbar-brand-school-name {
                font-size: 15px;
            }
            
            .navbar-brand-academic-info {
                font-size: 14px;
            }
            
            .modal-dialog {
                margin: 10px;
            }
            
            .modal-content {
                border-radius: 8px;
            }
            
            .modal-header,
            .modal-body,
            .modal-footer {
                padding: 15px;
            }
            
            /* Tabel responsive dengan scroll horizontal */
            .table-responsive {
                display: block;
                width: 100%;
                overflow-x: auto;
                -webkit-overflow-scrolling: touch;
            }
            
            .table-responsive table {
                width: 100%;
                max-width: 100%;
                margin-bottom: 0;
            }
            
            /* Form responsive */
            .row {
                margin-left: -10px;
                margin-right: -10px;
            }
            
            .row > * {
                padding-left: 10px;
                padding-right: 10px;
            }
            
            /* Card columns untuk mobile */
            .card-columns {
                column-count: 1;
            }
        }
        
        /* Mobile (max-width: 576px) */
        @media (max-width: 576px) {
            body {
                font-size: 13px;
            }
            
            .container,
            .container-fluid {
                padding-left: 8px;
                padding-right: 8px;
            }

            /* Samakan gutter row dengan padding container agar tidak ada scroll horizontal */
            .row {
                margin-left: -8px;
                margin-right: -8px;
            }

            .row > * {
                padding-left: 8px;
                padding-right: 8px;
            }
            
            .card {
                border-radius: 8px;
                margin-bottom: 10px;
            }
            
            .card-header {
                padding: 8px 12px;
                flex-direction: column;
                align-items: flex-start !important;
            }
            
            .card-header h5 {
                font-size: 0.95rem;
                margin-bottom: 8px;
            }
            
            .card-header .btn-group,
            .card-header .d-flex {
                width: 100%;
                flex-wrap: wrap;
                gap: 5px;
            }

            /* Toolbar aksi di card header: tombol sama lebar & wrap rapi saat mobile */
            .card-header > div:not(.rmd-card-actions) {
                width: 100%;
                display: flex;
                flex-wrap: wrap;
                gap: 6px;
            }

            .card-header > div:not(.rmd-card-actions) > .btn {
                flex: 1 1 calc(50% - 3px);
                min-width: 0;
            }

            /* Jika jumlah tombol ganjil, tombol terakhir melebar penuh */
            .card-header > div:not(.rmd-card-actions) > .btn:last-child:nth-child(odd) {
                flex: 1 1 100%;
            }

            .card-header .btn {
                min-width: 0;
                margin: 0 !important;
                font-size: 11px;
                padding: 6px 8px;
                text-align: center;
                white-space: nowrap;
                overflow: hidden;
                text-overflow: ellipsis;
            }

            /* Tombol aksi penilaian: susun penuh ke bawah di layar sempit */
            .card-header .rmd-card-actions .btn {
                flex: 1 1 100%;
                width: 100%;
                min-width: 100%;
                margin-left: 0 !important;
            }
            
            .card-body {
                padding: 12px;
            }
            
            .table {
                font-size: 11px;
            }
            
            .table th,
            .table td {
                padding: 6px 4px;
                white-space: nowrap;
            }
            
            .table th {
                font-size: 11px;
            }
            
            .btn {
                font-size: 11px;
                padding: 6px 10px;
            }
            
            .btn-sm {
                padding: 4px 8px;
                font-size: 10px;
            }
            
            .btn i {
                font-size: 11px;
            }
            
            .form-label {
                font-size: 12px;
                margin-bottom: 5px;
            }
            
            .form-control,
            .form-select {
                font-size: 14px;
                padding: 8px 10px;
            }
            
            .input-group {
                flex-wrap: nowrap;
            }
            
            .input-group .form-control {
                flex: 1 1 auto;
                width: 1%;
                min-width: 0;
                margin-bottom: 0;
            }

            .input-group .btn,
            .input-group .input-group-text {
                flex: 0 0 auto;
                width: auto;
                margin-bottom: 0;
            }
            
            .navbar {
                padding: 8px 10px;
            }
            
            .navbar-brand {
                font-size: 12px;
            }
            
            .navbar-brand img {
                height: 30px;
                margin-right: 8px;
                filter: drop-shadow(0 0 3px rgba(255, 255, 255, 0.8));
            }
            
            .navbar-brand-app-name {
                font-size: 16px;
            }
            
            .navbar-brand-school-name {
                font-size: 14px;
            }
            
            .navbar-brand-academic-info {
                font-size: 13px;
            }
            
            .navbar-toggler {
                padding: 4px 8px;
                font-size: 14px;
            }
            
            .user-info {
                display: none;
            }
            
            .user-avatar-wrapper {
                width: 32px;
                height: 32px;
            }
            
            .user-avatar {
                width: 32px;
                height: 32px;
            }
            
            .modal-dialog {
                margin: 5px;
            }
            
            .modal-header,
            .modal-body,
            .modal-footer {
                padding: 12px;
            }
            
            .modal-title {
                font-size: 16px;
            }
            
            .alert {
                padding: 10px 12px;
                font-size: 12px;
            }
            
            .badge {
                padding: 4px 8px;
                font-size: 11px;
            }
            
            .pagination {
                font-size: 12px;
            }
            
            .page-link {
                padding: 6px 10px;
                font-size: 12px;
            }
            
            .dropdown-menu {
                font-size: 12px;
            }
            
            .dropdown-item {
                padding: 8px 15px;
                font-size: 12px;
            }
            
            /* Tombol aksi umum: full width saat mobile agar tidak sempit/berdesakan */
            .card-body > .mb-3.d-flex,
            .card-body > .mt-3.d-flex {
                flex-wrap: wrap;
            }

            .card-body > .mb-3.d-flex > .btn,
            .card-body > .mt-3.d-flex > .btn,
            .card-body > .mb-3.d-flex > div > .btn,
            .card-body > .mt-3.d-flex > div > .btn {
                flex: 1 1 auto;
            }

            /* Filter/kontrol dalam d-flex: turun ke bawah penuh */
            .card-body .d-flex.align-items-end,
            .card-body .d-flex.align-items-center.gap-2 {
                flex-wrap: wrap;
            }

            .card-body .d-flex.align-items-end > *,
            .card-body .d-flex.align-items-center.gap-2 > * {
                flex: 1 1 100%;
                min-width: 0;
            }

            .card-body .d-flex.align-items-end select,
            .card-body .d-flex.align-items-end .form-control,
            .card-body .d-flex.align-items-end .form-select {
                max-width: 100% !important;
                width: 100%;
            }
            
            /* Tabel dengan scroll horizontal di mobile */
            .table-responsive {
                border: none;
            }

            .table-responsive table {
                min-width: 600px;
            }

            /* DataTables: kontrol atas/bawah rata kiri dan selebar kartu */
            .dataTables_wrapper .row {
                margin-left: 0 !important;
                margin-right: 0 !important;
            }

            .dataTables_wrapper .row > * {
                padding-left: 0 !important;
                padding-right: 0 !important;
            }

            .dataTables_wrapper .dataTables_length,
            .dataTables_wrapper .dataTables_filter,
            .dataTables_wrapper .dataTables_info {
                text-align: left;
                margin-bottom: 8px;
            }

            .dataTables_wrapper .dataTables_length label,
            .dataTables_wrapper .dataTables_filter label {
                display: flex;
                align-items: center;
                gap: 6px;
                width: 100%;
                margin: 0;
            }

            .dataTables_wrapper .dataTables_filter input {
                flex: 1 1 auto;
                width: auto;
                min-width: 0;
                margin-left: 0;
            }

            .dataTables_wrapper .dataTables_length select {
                width: auto;
                min-width: 60px;
            }

            .dataTables_wrapper .dataTables_paginate {
                text-align: center;
                margin-top: 8px;
            }

            .dataTables_wrapper .dataTables_paginate .pagination {
                flex-wrap: wrap;
                justify-content: center;
                margin-bottom: 0;
            }
            
            /* Form grid responsive */
            .row.g-3 > *,
            .row.g-2 > * {
                margin-bottom: 10px;
            }
            
            /* Card deck menjadi single column */
            .card-deck {
                display: flex;
                flex-direction: column;
            }
            
            .card-deck .card {
                margin-bottom: 15px;
            }
            
            /* Button group menjadi vertical di mobile */
            .btn-group-vertical {
                width: 100%;
            }
            
            .btn-group-vertical .btn {
                width: 100%;
                margin-bottom: 5px;
            }
        }
        
        /* Extra Small Mobile (max-width: 400px) */
        @media (max-width: 400px) {
            .card-header .btn {
                min-width: 100%;
                margin-bottom: 5px;
            }
            
            .table {
                font-size: 10px;
            }
            
            .table th,
            .table td {
                padding: 4px 3px;
            }
            
            .btn {
                font-size: 10px;
                padding: 5px 8px;
            }
        }
        
        /* Desktop Large (min-width: 1200px) */
        @media (min-width: 1200px) {
            .container {
                max-width: 1140px;
            }
            
            .card {
                margin-bottom: 20px;
            }
        }
        
        /* Print Media */
        @media print {
            .sidebar,
            .navbar,
            .btn,
            .no-print {
                display: none !important;
            }
            
            body {
                padding-top: 0 !important;
            }
            
            .main-content {
                margin-left: 0 !important;
            }
            
            .card {
                border: none;
                box-shadow: none;
            }
        }
        
        /* Landscape Orientation */
        @media (orientation: landscape) and (max-height: 500px) {
            .navbar {
                padding: 5px 10px;
            }
            
            .card-header {
                padding: 8px 15px;
            }
        }

        /* ============================================================
           MOBILE APP SHELL (<= 991px)
           Topbar ringkas + bottom navigation + menu grid + tabel jadi kartu
           ============================================================ */
        .rmd-bottomnav,
        .rmd-app-only,
        .rmd-dash-menu-card {
            display: none;
        }

        /* ---------- Menu tile (global, dipakai di dashboard) ---------- */
        .rmd-dash-menu {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(108px, 1fr));
            gap: 10px;
        }

        .rmd-menu-tile {
            position: relative;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            gap: 8px;
            min-height: 92px;
            padding: 12px 8px;
            background: #ffffff;
            border: 1px solid #eef1f4;
            border-radius: 14px;
            color: #1a3009;
            text-decoration: none;
            text-align: center;
            transition: background 0.15s ease, box-shadow 0.15s ease, transform 0.1s ease;
            -webkit-tap-highlight-color: transparent;
        }

        .rmd-menu-tile:hover {
            background: #f6faf1;
            box-shadow: 0 3px 10px rgba(16, 24, 40, 0.08);
            color: #1a3009;
        }

        .rmd-menu-tile:active {
            transform: scale(0.97);
        }

        .rmd-menu-tile.active {
            background: #e8f5e9;
            box-shadow: inset 0 0 0 2px var(--hijau-kemenag-light);
        }

        .rmd-menu-ico {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 40px;
            height: 40px;
            border-radius: 12px;
            background: #eef6e6;
            color: var(--hijau-kemenag);
            font-size: 17px;
            flex: 0 0 auto;
        }

        .rmd-menu-label {
            font-size: 11.5px;
            font-weight: 600;
            line-height: 1.25;
            display: -webkit-box;
            -webkit-line-clamp: 2;
            -webkit-box-orient: vertical;
            overflow: hidden;
        }

        /* Status nilai pada tile menu & daftar nilai guru */
        .rmd-menu-dot {
            position: absolute;
            top: 9px;
            right: 9px;
            width: 9px;
            height: 9px;
            border-radius: 50%;
            box-shadow: 0 0 0 3px rgba(255, 255, 255, 0.9);
        }

        .rmd-menu-dot.is-ok {
            background: #22c55e;
        }

        .rmd-menu-dot.is-pending {
            background: #ef4444;
        }

        .rmd-nilai-list {
            display: flex;
            flex-direction: column;
            gap: 8px;
        }

        .rmd-nilai-row {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 10px 12px;
            border: 1px solid #eef1f4;
            border-radius: 12px;
            background: #ffffff;
            color: #1a3009;
            text-decoration: none;
            min-width: 0;
            transition: background 0.15s ease, box-shadow 0.15s ease;
        }

        .rmd-nilai-row:hover {
            background: #f6faf1;
            box-shadow: 0 2px 8px rgba(16, 24, 40, 0.07);
            color: #1a3009;
        }

        .rmd-nilai-ico {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 36px;
            height: 36px;
            flex: 0 0 36px;
            border-radius: 10px;
            background: #eef6e6;
            color: #2d5016;
            font-size: 13px;
        }

        .rmd-nilai-ico.is-pending {
            background: #fee2e2;
            color: #b91c1c;
        }

        .rmd-nilai-body {
            display: flex;
            flex-direction: column;
            gap: 2px;
            flex: 1 1 auto;
            min-width: 0;
        }

        .rmd-nilai-name {
            font-size: 13px;
            font-weight: 700;
            line-height: 1.25;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .rmd-nilai-sub {
            font-size: 11px;
            font-weight: 500;
            color: #667085;
            line-height: 1.3;
        }

        .rmd-nilai-badge {
            flex: 0 0 auto;
            padding: 4px 9px;
            border-radius: 999px;
            font-size: 10.5px;
            font-weight: 700;
            line-height: 1.4;
            background: #dcfce7;
            color: #166534;
            white-space: nowrap;
        }

        .rmd-nilai-badge.is-pending {
            background: #fee2e2;
            color: #b91c1c;
        }

        .rmd-nilai-chev {
            flex: 0 0 auto;
            color: #98a2b3;
            font-size: 11px;
        }

        /* ---------- Info RMD ala app (global: desktop + mobile) ---------- */
        .rmd-info-card,
        .rmd-progress-card {
            border-radius: 16px;
            border: 0;
            overflow: hidden;
        }

        .rmd-info-head,
        .rmd-progress-head {
            background: linear-gradient(135deg, #1f3a0f 0%, #2d5016 55%, #3f6b23 100%) !important;
            color: #ffffff !important;
            border: 0 !important;
            padding: 14px 16px !important;
            display: block !important;
            text-align: left;
        }

        .rmd-info-head-main {
            display: flex !important;
            align-items: center;
            gap: 12px;
            text-align: left;
            width: 100%;
        }

        .rmd-info-ico {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 38px;
            height: 38px;
            flex: 0 0 38px;
            border-radius: 12px;
            background: rgba(255, 255, 255, 0.18);
            color: #fff;
            font-size: 16px;
        }

        .rmd-info-head h5,
        .rmd-info-head h6,
        .rmd-progress-head h5,
        .rmd-progress-head h6,
        .rmd-info-title {
            color: #ffffff !important;
            margin: 0;
            font-size: 15px;
            font-weight: 700;
            line-height: 1.2;
        }

        .rmd-info-sub {
            display: block;
            font-size: 11px;
            font-weight: 500;
            color: rgba(255, 255, 255, 0.88) !important;
            margin-top: 2px;
        }

        .rmd-info-head i,
        .rmd-progress-head i {
            color: inherit;
        }

        .rmd-info-body {
            padding: 16px !important;
        }

        .rmd-info-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 8px;
            margin-bottom: 12px;
        }

        .rmd-info-item {
            display: flex;
            flex-direction: column;
            gap: 3px;
            background: #f6faf1;
            border: 1px solid #e6efe0;
            border-radius: 10px;
            padding: 9px 11px;
            min-width: 0;
        }

        .rmd-info-item-label {
            font-size: 10.5px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.03em;
            color: #7a8a6b;
        }

        .rmd-info-item-value {
            font-size: 12.5px;
            font-weight: 700;
            color: #1a3009;
            line-height: 1.3;
            overflow-wrap: anywhere;
            display: flex;
            align-items: center;
            gap: 5px;
        }

        .rmd-info-dot {
            display: inline-block;
            width: 7px;
            height: 7px;
            border-radius: 50%;
            background: #22c55e;
            box-shadow: 0 0 0 2px rgba(34, 197, 94, 0.18);
            flex: 0 0 7px;
        }

        .rmd-info-note {
            display: flex;
            gap: 10px;
            padding: 12px;
            border-radius: 12px;
            background: #f9fcf6;
            border-left: 3px solid var(--hijau-kemenag-light);
            color: #475467;
            font-size: 13px;
            line-height: 1.6;
        }

        .rmd-info-note > i {
            color: var(--hijau-kemenag-light);
            opacity: 0.5;
            font-size: 13px;
            margin-top: 2px;
            flex: 0 0 auto;
        }

        .rmd-info-note .info-aplikasi {
            margin: 0;
        }

        .rmd-info-note .info-aplikasi p {
            margin-bottom: 8px;
        }

        .rmd-info-note .info-aplikasi p:last-child {
            margin-bottom: 0;
        }

        .rmd-info-body .info-aplikasi {
            font-size: 13.5px;
            line-height: 1.6;
            color: #344054;
        }

        /* ---------- Tile progres nilai (global: desktop + mobile) ---------- */
        .rmd-progress-tile {
            height: 100%;
            background: #f7faf4;
            border: 1px solid #e8f0e0;
            border-radius: 14px;
            padding: 12px;
            display: flex;
            flex-direction: column;
            gap: 9px;
        }

        .rmd-progress-top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            min-width: 0;
        }

        .rmd-progress-kelas {
            font-size: 12.5px;
            font-weight: 700;
            color: #1a3009;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
            min-width: 0;
        }

        .rmd-progress-pct {
            flex: 0 0 auto;
            background: var(--hijau-kemenag);
            color: #fff;
            font-size: 11px;
            font-weight: 700;
            padding: 3px 9px;
            border-radius: 999px;
            line-height: 1.5;
        }

        .rmd-progress-bar {
            display: block;
            width: 100%;
            height: 8px;
            border-radius: 999px;
            background: #e3ebda;
            overflow: hidden;
        }

        .rmd-progress-fill {
            display: block;
            height: 100%;
            border-radius: 999px;
            background: linear-gradient(90deg, var(--hijau-kemenag) 0%, var(--hijau-kemenag-light) 100%);
            transition: width 0.4s ease;
        }

        .rmd-progress-meta {
            font-size: 11px;
            font-weight: 500;
            color: #667085;
            line-height: 1.35;
        }

        .rmd-progress-meta i {
            color: var(--hijau-kemenag);
            margin-right: 2px;
        }

        /* Tombol kembali di topbar: hanya tampil di mobile */
        .rmd-nav-back {
            display: none;
        }

        @media (max-width: 991px) {
            :root {
                --rmd-bottomnav-h: 62px;
                --rmd-topbar-gap: 8px;
            }

            body {
                background: #f2f4f7;
                padding-top: var(--rmd-navbar-offset);
                padding-bottom: calc(var(--rmd-bottomnav-h) + env(safe-area-inset-bottom, 0px));
            }

            /* ---------- Topbar (menempel atas, radius bawah saja) ---------- */
            .navbar {
                top: 0;
                left: 0;
                right: 0;
                width: 100%;
                min-height: 56px;
                padding: calc(6px + env(safe-area-inset-top, 0px)) 14px 6px;
                border-radius: 0 0 18px 18px;
                box-shadow: 0 4px 16px rgba(16, 24, 40, 0.16);
                overflow: visible;
            }

            .navbar .container-fluid {
                padding: 0;
                gap: 8px;
                justify-content: flex-start;
                overflow: visible;
            }

            /* Tombol kembali ke menu sebelumnya */
            .navbar .rmd-nav-back {
                display: flex;
                align-items: center;
                justify-content: center;
                width: 34px;
                height: 34px;
                flex: 0 0 34px;
                padding: 0;
                margin: 0 2px 0 0;
                border: 0;
                border-radius: 10px;
                background: rgba(255, 255, 255, 0.18);
                color: #ffffff;
                font-size: 14px;
                line-height: 1;
                cursor: pointer;
                -webkit-tap-highlight-color: transparent;
            }

            .navbar .rmd-nav-back:active {
                background: rgba(255, 255, 255, 0.32);
            }

            /* Dropdown user: keluar dari topbar & di atas konten */
            .navbar .user-dropdown-menu {
                position: absolute;
                top: calc(100% + 10px);
                right: 0;
                left: auto;
                min-width: 190px;
                max-width: calc(100vw - 28px);
                border-radius: 12px;
                box-shadow: 0 12px 28px rgba(16, 24, 40, 0.22);
                z-index: 2200;
                overflow: hidden;
            }

            .navbar .user-dropdown-menu.show {
                display: block;
            }

            .navbar .user-dropdown-item {
                padding: 11px 14px;
                font-size: 13px;
            }

            .navbar .sidebar-toggle,
            .sidebar-toggle,
            .sidebar-toggle-btn {
                display: none !important;
            }

            .navbar-brand {
                flex: 1 1 auto;
                min-width: 0;
                gap: 8px;
            }

            .navbar-brand img {
                height: 32px;
                margin-right: 0;
                flex: 0 0 auto;
            }

            .navbar-brand-content {
                min-width: 0;
            }

            .navbar-brand-app-name {
                font-size: 15px;
                gap: 6px;
                white-space: nowrap;
            }

            .navbar-brand-school-name {
                font-size: 11px;
                margin-top: 0;
                white-space: nowrap;
                overflow: hidden;
                text-overflow: ellipsis;
            }

            .navbar-brand-academic-info,
            .datetime-info,
            .user-info {
                display: none !important;
            }

            .navbar .ms-auto {
                gap: 0 !important;
            }

            .user-avatar-wrapper,
            .user-avatar {
                width: 34px !important;
                height: 34px !important;
                flex: 0 0 34px !important;
            }

            /* Sidebar desktop dimatikan, diganti menu grid */
            .sidebar {
                display: none !important;
            }

            /* ---------- Konten seperti app ---------- */
            .container-fluid {
                padding-left: 12px;
                padding-right: 12px;
            }

            .row {
                margin-left: -6px !important;
                margin-right: -6px !important;
            }

            .row > * {
                padding-left: 6px !important;
                padding-right: 6px !important;
            }

            .content-wrapper {
                flex: 0 0 100%;
                width: 100%;
                max-width: 100%;
                min-width: 0;
                margin-left: 0 !important;
                /* Sisakan ruang agar konten terakhir tidak tertutup bottom nav */
                padding: 12px 0 calc(var(--rmd-bottomnav-h) + 34px);
            }

            .card {
                border: 0;
                border-radius: 16px;
                box-shadow: 0 1px 3px rgba(16, 24, 40, 0.08);
                margin-bottom: 12px;
                overflow: hidden;
            }

            .card-header {
                background: #eef5e6 !important;
                color: #1a3009 !important;
                border: 0;
                border-bottom: 1px solid #d9e6cb;
                padding: 14px 16px 10px;
                flex-direction: column;
                align-items: stretch !important;
                gap: 10px;
            }

            .card-header h5,
            .card-header h6 {
                font-size: 16px;
                font-weight: 700;
                margin: 0;
                color: #1a3009;
            }

            .card-header > div:not(.rmd-card-actions) {
                width: 100%;
                display: grid;
                grid-template-columns: repeat(auto-fit, minmax(96px, 1fr));
                gap: 8px;
            }

            .card-header .btn {
                min-width: 0;
                margin: 0 !important;
                border-radius: 10px;
                font-size: 12px;
                padding: 9px 10px;
                white-space: nowrap;
                overflow: hidden;
                text-overflow: ellipsis;
            }

            .card-header .rmd-card-actions {
                display: grid !important;
                grid-template-columns: repeat(2, minmax(0, 1fr)) !important;
                gap: 8px !important;
                flex-wrap: nowrap !important;
            }

            .card-header .rmd-card-actions .btn {
                width: 100% !important;
                min-width: 0 !important;
                flex: 0 0 auto !important;
                margin: 0 !important;
            }

            .card-header .rmd-card-actions .btn:last-child:nth-child(odd) {
                grid-column: 1 / -1;
            }

            .card-body {
                padding: 14px;
            }

            footer.footer {
                display: none !important;
            }

            .alert {
                border: 0;
                border-radius: 12px;
            }

            .form-control,
            .form-select {
                border-radius: 10px;
                padding: 10px 12px;
                font-size: 14px;
            }

            /* Toolbar tombol di body: 2 per baris */
            .card-body > .d-flex.flex-wrap > .btn,
            .card-body > .d-flex.flex-wrap > .btn-group {
                flex: 1 1 calc(50% - 6px);
                min-width: 0;
                margin: 0 !important;
                white-space: nowrap;
                overflow: hidden;
                text-overflow: ellipsis;
            }

            .card-body > .d-flex.flex-wrap {
                gap: 8px !important;
            }

            .btn {
                border-radius: 10px;
            }

            .badge {
                border-radius: 8px;
                padding: 5px 9px;
            }

            /* ---------- Tabel jadi kartu ---------- */
            .table-responsive {
                overflow: visible;
                border: 0;
            }

            .table-responsive table,
            table.table {
                min-width: 0 !important;
                width: 100%;
                display: block;
                border: 0 !important;
                background: transparent;
            }

            table.table > thead {
                display: none !important;
            }

            table.table > tbody {
                display: block;
            }

            table.table > tbody > tr {
                display: block;
                background: #ffffff;
                border: 1px solid #eef1f4;
                border-radius: 14px;
                box-shadow: 0 1px 2px rgba(16, 24, 40, 0.04);
                padding: 4px 0;
                margin-bottom: 10px;
            }

            table.table > tbody > tr > td {
                display: flex;
                align-items: center;
                justify-content: space-between;
                gap: 12px;
                width: 100%;
                box-sizing: border-box;
                border: 0 !important;
                padding: 8px 14px !important;
                font-size: 13px;
                line-height: 1.4;
                white-space: normal !important;
                text-align: right;
                word-break: break-word;
            }

            table.table > tbody > tr > td::before {
                content: attr(data-label);
                flex: 0 0 38%;
                text-align: left;
                font-weight: 600;
                font-size: 12px;
                color: #667085;
                text-transform: none;
            }

            table.table > tbody > tr > td:not([data-label])::before,
            table.table > tbody > tr > td[data-label=""]::before,
            table.table > tbody > tr > td[colspan]::before {
                display: none;
            }

            table.table > tbody > tr > td[colspan] {
                justify-content: center;
                text-align: center;
                padding: 18px 14px !important;
                color: #667085;
            }

            /* Sel kosong (mis. baris grup) tidak perlu tampil di kartu */
            table.table > tbody > tr > td:empty {
                display: none !important;
            }

            /* ---------- Modal input nilai: satu baris per siswa ---------- */
            #modalTambahNilai table.table > tbody > tr {
                display: flex;
                align-items: center;
                justify-content: space-between;
                gap: 10px;
                padding: 6px 12px;
                margin-bottom: 8px;
            }

            #modalTambahNilai table.table > tbody > tr > td {
                width: auto;
                padding: 4px 0 !important;
                text-align: left;
                justify-content: flex-start;
            }

            #modalTambahNilai table.table > tbody > tr > td[data-label="No"],
            #modalTambahNilai table.table > tbody > tr > td[data-label="NISN"],
            #modalTambahNilai table.table > tbody > tr > td[data-label="L/P"] {
                display: none !important;
            }

            #modalTambahNilai table.table > tbody > tr > td[data-label="Nama Siswa"] {
                flex: 1 1 auto;
                min-width: 0;
                font-weight: 600;
                font-size: 13px;
                line-height: 1.3;
                word-break: break-word;
            }

            #modalTambahNilai table.table > tbody > tr > td[data-label="Nama Siswa"]::before {
                display: none;
            }

            #modalTambahNilai table.table > tbody > tr > td[data-label="Nilai"] {
                flex: 0 0 auto;
            }

            #modalTambahNilai table.table > tbody > tr > td[data-label="Nilai"]::before {
                display: none;
            }

            #modalTambahNilai table.table > tbody > tr > td input {
                width: 84px !important;
                max-width: 84px !important;
                text-align: center;
                font-size: 15px !important;
                padding: 8px 6px;
            }

            /* Modal sebagai bottom sheet */
            .modal {
                z-index: 2100;
            }

            .modal-backdrop {
                z-index: 2050;
            }

            .modal-dialog {
                margin: 0;
                max-width: 100%;
                width: 100%;
                min-height: 100%;
                height: 100%;
                display: flex;
                align-items: flex-end;
            }

            .modal.fade .modal-dialog {
                transform: translateY(30px);
            }

            .modal.show .modal-dialog {
                transform: none;
            }

            .modal-content {
                border: 0;
                border-radius: 18px 18px 0 0;
                max-height: 92vh;
                display: flex;
                flex-direction: column;
                overflow: hidden;
                width: 100%;
            }

            .modal-content > form {
                display: flex;
                flex-direction: column;
                min-height: 0;
                overflow: hidden;
            }

            .modal-header {
                border-bottom: 1px solid #eef1f4;
                flex: 0 0 auto;
            }

            .modal-body {
                flex: 1 1 auto;
                min-height: 0;
                overflow-y: auto;
                overflow-x: hidden;
                -webkit-overflow-scrolling: touch;
                overscroll-behavior: contain;
                padding-bottom: 16px;
            }

            .modal-footer {
                flex: 0 0 auto;
                border-top: 1px solid #eef1f4;
                padding-bottom: calc(12px + env(safe-area-inset-bottom, 0px));
                background: #ffffff;
                gap: 8px;
            }

            .modal-footer > .btn {
                flex: 1 1 0;
                margin: 0 !important;
            }

            .modal-body .row {
                margin-left: -6px;
                margin-right: -6px;
            }

            .modal-body .row > * {
                padding-left: 6px;
                padding-right: 6px;
            }

            .modal-body .form-control,
            .modal-body .form-select {
                font-size: 16px !important;
                border-radius: 10px;
                padding: 10px 12px;
            }

            .modal-body .rmd-pass .rmd-pass-input {
                padding-right: 46px !important;
            }

            .card-body .rmd-pass .rmd-pass-input {
                padding-right: 46px !important;
            }

            .modal-body .form-label {
                font-size: 13px;
                font-weight: 600;
                margin-bottom: 4px;
            }

            .modal-body small,
            .modal-body .form-text {
                font-size: 11.5px;
                line-height: 1.35;
            }

            /* Bottom nav disembunyikan saat modal terbuka */
            body.modal-open .rmd-bottomnav {
                display: none !important;
            }

            /* Kolom aksi/angka tetap rapi */
            table.table > tbody > tr > td .btn {
                margin: 2px 0 2px 6px;
            }

            table.table > tbody > tr > td > .badge {
                white-space: normal;
                text-align: right;
                max-width: 60%;
                word-break: break-word;
            }

            table.table > tbody > tr > td input[type="number"],
            table.table > tbody > tr > td input[type="text"],
            table.table > tbody > tr > td select {
                max-width: 120px;
                text-align: right;
            }

            /* DataTables: kontrol seperti app */
            .dataTables_wrapper .row {
                margin-left: 0 !important;
                margin-right: 0 !important;
            }

            .dataTables_wrapper .row > * {
                padding-left: 0 !important;
                padding-right: 0 !important;
            }

            .dataTables_wrapper .dataTables_length,
            .dataTables_wrapper .dataTables_filter,
            .dataTables_wrapper .dataTables_info {
                text-align: left;
                margin-bottom: 10px;
                font-size: 12px;
                color: #475467;
            }

            .dataTables_wrapper .dataTables_length label,
            .dataTables_wrapper .dataTables_filter label {
                display: flex;
                align-items: center;
                gap: 8px;
                width: 100%;
                margin: 0;
            }

            .dataTables_wrapper .dataTables_filter input {
                flex: 1 1 auto;
                width: auto;
                min-width: 0;
                margin-left: 0;
                border-radius: 10px;
                background: #fff;
            }

            .dataTables_wrapper .dataTables_length select {
                width: auto;
                min-width: 64px;
                border-radius: 10px;
            }

            .dataTables_wrapper .dataTables_paginate {
                text-align: center;
                margin-top: 6px;
            }

            .dataTables_wrapper .dataTables_paginate .pagination {
                flex-wrap: wrap;
                justify-content: center;
                margin-bottom: 0;
                gap: 4px;
            }

            .dataTables_wrapper .dataTables_paginate .page-link {
                border-radius: 8px;
            }

            /* ---------- Bottom navigation ---------- */
            .rmd-bottomnav {
                position: fixed;
                left: 0;
                right: 0;
                bottom: 0;
                z-index: 1900;
                display: flex;
                align-items: stretch;
                justify-content: space-around;
                background: #ffffff;
                border-top: 1px solid #eef1f4;
                box-shadow: 0 -2px 12px rgba(16, 24, 40, 0.08);
                padding-bottom: env(safe-area-inset-bottom, 0px);
                height: calc(var(--rmd-bottomnav-h) + env(safe-area-inset-bottom, 0px));
            }

            .rmd-bottomnav a,
            .rmd-bottomnav button {
                flex: 1 1 0;
                display: flex;
                flex-direction: column;
                align-items: center;
                justify-content: center;
                gap: 3px;
                border: 0;
                background: transparent;
                color: #667085;
                font-size: 10px;
                font-weight: 600;
                text-decoration: none;
                padding: 6px 2px;
                -webkit-tap-highlight-color: transparent;
            }

            .rmd-bottomnav i {
                font-size: 18px;
                line-height: 1;
            }

            .rmd-bottomnav a.active,
            .rmd-bottomnav button.active {
                color: var(--hijau-kemenag);
            }

            .rmd-bottomnav a.active i,
            .rmd-bottomnav button.active i {
                color: var(--hijau-kemenag);
            }

            .rmd-app-only {
                display: initial;
            }

            /* ---------- Dashboard: kartu statistik ---------- */
            .rmd-stats {
                display: grid;
                grid-template-columns: repeat(2, minmax(0, 1fr));
                gap: 10px;
                margin-bottom: 14px;
            }

            .rmd-stat {
                display: flex;
                align-items: flex-start;
                flex-direction: column;
                gap: 10px;
                padding: 12px;
                border-radius: 14px;
                color: #fff;
                box-shadow: 0 3px 10px rgba(16, 24, 40, 0.12);
                min-width: 0;
            }

            .rmd-stat--primary {
                background: linear-gradient(135deg, #1d4ed8 0%, #3b82f6 100%);
            }

            .rmd-stat--success {
                background: linear-gradient(135deg, var(--hijau-kemenag) 0%, var(--hijau-kemenag-light) 100%);
            }

            .rmd-stat--info {
                background: linear-gradient(135deg, #0369a1 0%, #0ea5e9 100%);
            }

            .rmd-stat--warning {
                background: linear-gradient(135deg, #b45309 0%, #f59e0b 100%);
            }

            .rmd-stat-ico {
                display: flex;
                align-items: center;
                justify-content: center;
                width: 34px;
                height: 34px;
                flex: 0 0 34px;
                border-radius: 10px;
                background: rgba(255, 255, 255, 0.2);
                font-size: 15px;
            }

            .rmd-stat-body {
                display: flex;
                flex-direction: column;
                min-width: 0;
            }

            .rmd-stat-label {
                font-size: 11px;
                font-weight: 600;
                opacity: 0.92;
                line-height: 1.2;
            }

            .rmd-stat-value {
                font-size: 22px;
                font-weight: 700;
                line-height: 1.15;
            }

            /* ---------- Info RMD ala app ---------- */
            .rmd-info-card,
            .rmd-progress-card {
                border-radius: 16px;
                border: 0;
                overflow: hidden;
            }

            .rmd-info-head,
            .rmd-progress-head {
                background: linear-gradient(135deg, #1f3a0f 0%, #2d5016 55%, #3f6b23 100%) !important;
                color: #ffffff !important;
                border: 0 !important;
                padding: 14px 16px !important;
                display: block !important;
                text-align: left;
            }

            .rmd-info-head-main {
                display: flex !important;
                grid-template-columns: none !important;
                align-items: center;
                gap: 12px;
                text-align: left;
                width: 100%;
            }

            .rmd-info-ico {
                display: flex;
                align-items: center;
                justify-content: center;
                width: 38px;
                height: 38px;
                flex: 0 0 38px;
                border-radius: 12px;
                background: rgba(255, 255, 255, 0.18);
                color: #fff;
                font-size: 16px;
            }

            .rmd-info-head h5,
            .rmd-info-head h6,
            .rmd-progress-head h5,
            .rmd-progress-head h6,
            .rmd-info-title {
                color: #ffffff !important;
                margin: 0;
                font-size: 15px;
                font-weight: 700;
                line-height: 1.2;
            }

            .rmd-info-sub {
                display: block;
                font-size: 11px;
                font-weight: 500;
                color: rgba(255, 255, 255, 0.88) !important;
                margin-top: 2px;
            }

            .rmd-info-head i,
            .rmd-progress-head i {
                color: inherit;
            }

            .rmd-info-body {
                padding: 16px !important;
            }

            .rmd-info-grid {
                display: grid;
                grid-template-columns: repeat(2, minmax(0, 1fr));
                gap: 8px;
                margin-bottom: 12px;
            }

            .rmd-info-item {
                display: flex;
                flex-direction: column;
                gap: 3px;
                background: #f6faf1;
                border: 1px solid #e6efe0;
                border-radius: 10px;
                padding: 9px 11px;
                min-width: 0;
            }

            .rmd-info-item-label {
                font-size: 10.5px;
                font-weight: 600;
                text-transform: uppercase;
                letter-spacing: 0.03em;
                color: #7a8a6b;
            }

            .rmd-info-item-value {
                font-size: 12.5px;
                font-weight: 700;
                color: #1a3009;
                line-height: 1.3;
                overflow-wrap: anywhere;
                display: flex;
                align-items: center;
                gap: 5px;
            }

            .rmd-info-dot {
                display: inline-block;
                width: 7px;
                height: 7px;
                border-radius: 50%;
                background: #22c55e;
                box-shadow: 0 0 0 2px rgba(34, 197, 94, 0.18);
                flex: 0 0 7px;
            }

            .rmd-info-note {
                display: flex;
                gap: 10px;
                padding: 12px;
                border-radius: 12px;
                background: #f9fcf6;
                border-left: 3px solid var(--hijau-kemenag-light);
                color: #475467;
                font-size: 13px;
                line-height: 1.6;
            }

            .rmd-info-note > i {
                color: var(--hijau-kemenag-light);
                opacity: 0.5;
                font-size: 13px;
                margin-top: 2px;
                flex: 0 0 auto;
            }

            .rmd-info-note .info-aplikasi {
                margin: 0;
            }

            .rmd-info-note .info-aplikasi p {
                margin-bottom: 8px;
            }

            .rmd-info-note .info-aplikasi p:last-child {
                margin-bottom: 0;
            }

            .rmd-info-body .info-aplikasi {
                font-size: 13.5px;
                line-height: 1.6;
                color: #344054;
            }

            /* ---------- Tile progres nilai: spasi grid mobile ---------- */
            .rmd-progress-grid {
                margin-left: -6px !important;
                margin-right: -6px !important;
            }

            .rmd-progress-grid > * {
                padding-left: 6px !important;
                padding-right: 6px !important;
                margin-bottom: 12px;
            }

            /* Aktivitas pengguna disembunyikan di mobile */
            .rmd-aktivitas-card {
                display: none !important;
            }

            /* ---------- Menu grid di dashboard ---------- */
            .rmd-dash-menu-card {
                display: flex !important;
            }

            .rmd-dash-menu-card > .card-body {
                padding: 12px !important;
            }

            .rmd-dash-menu {
                display: grid;
                grid-template-columns: repeat(4, minmax(0, 1fr));
                gap: 8px;
            }

            .rmd-dash-menu .rmd-menu-tile {
                min-height: 84px;
                padding: 10px 6px;
                gap: 6px;
                border: 1px solid #eef1f4;
                box-shadow: none;
            }
            .rmd-dash-menu .rmd-menu-ico {
                width: 34px;
                height: 34px;
                border-radius: 10px;
                font-size: 14px;
            }

            .rmd-dash-menu .rmd-menu-label {
                font-size: 10px;
                line-height: 1.15;
            }
        }

        @media (max-width: 430px) {
            .rmd-dash-menu {
                grid-template-columns: repeat(3, minmax(0, 1fr)) !important;
            }
        }
    </style>
</head>
<body>
    <nav class="navbar navbar-expand-lg navbar-dark sticky-top">
        <div class="container-fluid">
            <?php /* Chevron hanya di halaman, bukan dashboard */ ?>
            <?php if (empty($rmd_sidebar['dashboard'])): ?>
            <button type="button" class="rmd-nav-back" onclick="rmdGoBack()" aria-label="Kembali ke menu sebelumnya" title="Kembali">
                <i class="fas fa-chevron-left"></i>
            </button>
            <?php endif; ?>
            <a class="navbar-brand" href="<?php echo $basePath; ?>index.php">
                <img src="<?php echo $basePath; ?>uploads/<?php echo htmlspecialchars($profil['logo'] ?? 'logo.png'); ?>" alt="Logo" onerror="this.onerror=null; this.style.display='none';">
                <div class="navbar-brand-content">
                    <div class="navbar-brand-app-name">
                        <?php echo APP_SHORT; ?>
                        <?php if (!empty($profil['tahun_ajaran_aktif']) || !empty($profil['semester_aktif'])): ?>
                            <span class="navbar-brand-academic-info">
                                <?php echo htmlspecialchars($profil['tahun_ajaran_aktif'] ?? '-'); ?> / Semester <?php echo htmlspecialchars($profil['semester_aktif'] ?? '-'); ?>
                            </span>
                        <?php endif; ?>
                    </div>
                    <div class="navbar-brand-school-name"><?php echo htmlspecialchars($profil['nama_madrasah'] ?? 'Nama Sekolah'); ?></div>
                </div>
            </a>
            <div class="datetime-info">
                <div id="datetime"></div>
            </div>
            <div class="ms-auto d-flex align-items-center">
                <div class="user-info">
                    <div class="user-details">
                        <div class="user-name"><?php echo htmlspecialchars($user['nama']); ?></div>
                        <div class="user-role">
                            <span class="user-role-text"><?php echo ucfirst(str_replace('_', ' ', $user['role'])); ?></span>
                        </div>
                    </div>
                </div>
                <div class="user-avatar-wrapper">
                    <?php 
                    $user_foto = $user['foto'] ?? '';
                    $user_role = $user['role'] ?? '';
                    $user_nama = $user['nama'] ?? 'User';
                    $foto_path = !empty($user_foto) ? __DIR__ . '/../uploads/' . $user_foto : '';
                    $foto_exists = !empty($user_foto) && file_exists($foto_path);
                    
                    // Admin tetap menggunakan logo madrasah
                    if ($user_role == 'proktor') {
                        // Admin tetap logo madrasah
                        $avatar_src = $basePath . 'uploads/' . htmlspecialchars($profil['logo'] ?? 'logo.png');
                        $avatar_alt = 'Logo Madrasah';
                        $onerror_handler = "this.onerror=null; this.style.display='none';";
                    } elseif ($foto_exists) {
                        // User dengan foto: gunakan foto user
                        $avatar_src = $basePath . 'uploads/' . htmlspecialchars($user_foto);
                        $avatar_alt = htmlspecialchars($user_nama);
                        // Jika foto gagal load, gunakan avatar dengan inisial
                        $inisial = strtoupper(substr($user_nama, 0, 1));
                        $avatar_fallback = 'data:image/svg+xml;base64,' . base64_encode('<svg width="40" height="40" xmlns="http://www.w3.org/2000/svg"><circle cx="20" cy="20" r="20" fill="#2d5016"/><text x="20" y="20" font-family="Arial, sans-serif" font-size="18" font-weight="bold" fill="white" text-anchor="middle" dominant-baseline="central">' . htmlspecialchars($inisial) . '</text></svg>');
                        $onerror_handler = "this.onerror=null; this.src='" . $avatar_fallback . "';";
                    } else {
                        // User tanpa foto: gunakan avatar dengan inisial
                        $inisial = strtoupper(substr($user_nama, 0, 1));
                        $avatar_src = 'data:image/svg+xml;base64,' . base64_encode('<svg width="40" height="40" xmlns="http://www.w3.org/2000/svg"><circle cx="20" cy="20" r="20" fill="#2d5016"/><text x="20" y="20" font-family="Arial, sans-serif" font-size="18" font-weight="bold" fill="white" text-anchor="middle" dominant-baseline="central">' . htmlspecialchars($inisial) . '</text></svg>');
                        $avatar_alt = htmlspecialchars($user_nama);
                        $onerror_handler = '';
                    }
                    ?>
                    <img src="<?php echo $avatar_src; ?>" alt="<?php echo $avatar_alt; ?>" class="user-avatar" id="userAvatarDropdown" onerror="<?php echo $onerror_handler; ?>">
                    <div class="user-dropdown-menu" id="userDropdownMenu">
                        <?php if ($user['role'] == 'proktor'): ?>
                            <a href="javascript:void(0);" onclick="updateAplikasi();" class="user-dropdown-item">
                                <i class="fas fa-sync-alt"></i> Update Sistem
                            </a>
                        <?php endif; ?>
                        <a href="<?php echo $basePath; ?>profil.php" class="user-dropdown-item">
                            <i class="fas fa-user-circle"></i> Profil Saya
                        </a>
                        <a href="#" class="user-dropdown-item logout" onclick="logout(); return false;">
                            <i class="fas fa-sign-out-alt"></i> Logout
                        </a>
                    </div>
                </div>
            </div>
        </div>
    </nav>

    <?php
    /* ============================================================
       Mobile app navigation: menu grid + bottom navigation
       ============================================================ */
    $rmd_mobile_items = [];
    $rmd_mobile_quick = [];

    $rmd_add_item = function (string $label, string $icon, string $href, bool $active = false) use (&$rmd_mobile_items) {
        $rmd_mobile_items[] = [
            'label' => $label,
            'icon' => $icon,
            'href' => $href,
            'active' => $active,
        ];
    };

    /* Render grid menu (dipakai di dashboard) */
    $rmd_render_menu = function (array $items) {
        echo '<div class="rmd-dash-menu">';
        foreach ($items as $item) {
            $active = !empty($item['active']) ? ' active' : '';
            echo '<a class="rmd-menu-tile' . $active . '" href="' . htmlspecialchars($item['href']) . '">';
            echo '<span class="rmd-menu-ico"><i class="fas ' . htmlspecialchars($item['icon']) . '"></i></span>';
            echo '<span class="rmd-menu-label">' . htmlspecialchars($item['label']) . '</span>';
            echo '</a>';
        }
        echo '<a class="rmd-menu-tile" href="#" onclick="logout(); return false;">';
        echo '<span class="rmd-menu-ico"><i class="fas fa-sign-out-alt"></i></span>';
        echo '<span class="rmd-menu-label">Logout</span>';
        echo '</a>';
        echo '</div>';
    };

    if ($user && $user['role'] == 'proktor') {
        $rmd_add_item('Dashboard', 'fa-home', $basePath . 'index.php', $rmd_sidebar['dashboard']);
        $rmd_add_item('Profil Madrasah', 'fa-school', $basePath . 'lembaga/profil.php', rmd_script_has($rmd_script, '/lembaga/profil.php'));
        $rmd_add_item('Kategori Materi', 'fa-tags', $basePath . 'lembaga/kategori_materi.php', rmd_script_has($rmd_script, '/lembaga/kategori_materi.php'));
        $rmd_add_item('Materi Mulok', 'fa-book', $basePath . 'lembaga/materi.php', rmd_script_has($rmd_script, '/lembaga/materi.php'));
        $rmd_add_item('Kelas', 'fa-chalkboard', $basePath . 'lembaga/kelas.php', rmd_script_has($rmd_script, '/lembaga/kelas.php'));
        $rmd_add_item('Data Guru', 'fa-chalkboard-teacher', $basePath . 'guru/data.php', rmd_script_has($rmd_script, '/guru/data.php'));
        $rmd_add_item('Mengampu', 'fa-book-reader', $basePath . 'guru/mengampu.php', rmd_script_has($rmd_script, '/guru/mengampu.php'));
        $rmd_add_item('Data Siswa', 'fa-user-graduate', $basePath . 'siswa/index.php', rmd_script_has($rmd_script, '/siswa/index.php'));
        $rmd_add_item('Pindah Kelas', 'fa-exchange-alt', $basePath . 'siswa/pindah-kelas.php', rmd_script_has($rmd_script, '/siswa/pindah-kelas.php'));
        $rmd_add_item('Naik Kelas', 'fa-arrow-up', $basePath . 'siswa/naik-kelas.php', rmd_script_has($rmd_script, '/siswa/naik-kelas.php'));
        $rmd_add_item('Data Alumni', 'fa-graduation-cap', $basePath . 'siswa/alumni.php', rmd_script_has($rmd_script, '/siswa/alumni.php'));
        $rmd_add_item('Pengaturan Cetak', 'fa-print', $basePath . 'rapor/pengaturan-cetak.php', rmd_script_has($rmd_script, '/rapor/pengaturan-cetak.php'));
        $rmd_add_item('Status Nilai', 'fa-clipboard-check', $basePath . 'rapor/status-nilai.php', rmd_script_has($rmd_script, '/rapor/status-nilai.php'));
        $rmd_add_item('Cetak Rapor', 'fa-file-pdf', $basePath . 'rapor/cetak.php', rmd_script_has($rmd_script, '/rapor/cetak.php'));
        $rmd_add_item('Pengguna', 'fa-users', $basePath . 'pengguna/index.php', rmd_script_has($rmd_script, '/pengguna/'));
        $rmd_add_item('Pengaturan', 'fa-cog', $basePath . 'pengaturan/index.php', rmd_script_has($rmd_script, '/pengaturan/'));
        $rmd_add_item('Backup', 'fa-database', $basePath . 'backup/index.php', rmd_script_has($rmd_script, '/backup/'));

        $rmd_mobile_quick = [
            ['label' => 'Beranda', 'icon' => 'fa-home', 'href' => $basePath . 'index.php', 'active' => $rmd_sidebar['dashboard']],
            ['label' => 'Guru', 'icon' => 'fa-chalkboard-teacher', 'href' => $basePath . 'guru/data.php', 'active' => rmd_script_has($rmd_script, '/guru/data.php') || rmd_script_has($rmd_script, '/guru/mengampu.php')],
            ['label' => 'Siswa', 'icon' => 'fa-user-graduate', 'href' => $basePath . 'siswa/index.php', 'active' => rmd_script_has($rmd_script, '/siswa/')],
            ['label' => 'Rapor', 'icon' => 'fa-file-alt', 'href' => $basePath . 'rapor/cetak.php', 'active' => rmd_script_has($rmd_script, '/rapor/')],
        ];
    } elseif ($user && $user['role'] == 'wali_kelas') {
        $rmd_add_item('Dashboard', 'fa-home', $basePath . 'index.php', $rmd_sidebar['dashboard']);
        if (!empty($materi_wali_kelas_by_kategori)) {
            foreach ($materi_wali_kelas_by_kategori as $kategori => $rmd_kategori_materi) {
                foreach ($rmd_kategori_materi as $materi) {
                    $rmd_add_item(
                        (string) $materi['nama_mulok'],
                        'fa-book',
                        $basePath . 'wali-kelas/materi.php?id=' . $materi['id'],
                        (isset($_GET['id']) && (int) $_GET['id'] === (int) $materi['id'])
                    );
                }
            }
        } else {
            $rmd_add_item('Materi Mulok', 'fa-book', $basePath . 'wali-kelas/materi.php', rmd_script_has($rmd_script, '/wali-kelas/materi'));
        }
        $rmd_add_item('Data Siswa', 'fa-user-graduate', $basePath . 'wali-kelas/siswa.php', rmd_script_has($rmd_script, '/wali-kelas/siswa'));
        $rmd_add_item('Status Nilai', 'fa-clipboard-check', $basePath . 'wali-kelas/status-nilai.php', rmd_script_has($rmd_script, '/wali-kelas/status-nilai'));
        $rmd_add_item('Rapor', 'fa-file-pdf', $basePath . 'wali-kelas/rapor.php', rmd_script_has($rmd_script, '/wali-kelas/rapor'));

        $rmd_mobile_quick = [
            ['label' => 'Beranda', 'icon' => 'fa-home', 'href' => $basePath . 'index.php', 'active' => $rmd_sidebar['dashboard']],
            ['label' => 'Materi', 'icon' => 'fa-book', 'href' => $basePath . 'wali-kelas/materi.php', 'active' => rmd_script_has($rmd_script, '/wali-kelas/materi')],
            ['label' => 'Siswa', 'icon' => 'fa-user-graduate', 'href' => $basePath . 'wali-kelas/siswa.php', 'active' => rmd_script_has($rmd_script, '/wali-kelas/siswa')],
            ['label' => 'Rapor', 'icon' => 'fa-file-pdf', 'href' => $basePath . 'wali-kelas/rapor.php', 'active' => rmd_script_has($rmd_script, '/wali-kelas/rapor')],
        ];
    } elseif ($user && $user['role'] == 'guru') {
        $rmd_add_item('Dashboard', 'fa-home', $basePath . 'index.php', $rmd_sidebar['dashboard']);
        if (!empty($materi_guru_by_kategori)) {
            foreach ($materi_guru_by_kategori as $kategori => $rmd_kategori_materi) {
                foreach ($rmd_kategori_materi as $materi) {
                    $rmd_add_item(
                        (string) $materi['nama_mulok'],
                        'fa-book',
                        $basePath . 'guru/penilaian.php?materi_id=' . $materi['id'],
                        (isset($_GET['materi_id']) && (int) $_GET['materi_id'] === (int) $materi['id'])
                    );
                }
            }
        } else {
            $rmd_add_item('Materi Diampu', 'fa-book', $basePath . 'guru/materi-diampu.php', rmd_script_has($rmd_script, '/guru/materi-diampu'));
        }

        $rmd_quick_nilai = $basePath . 'guru/materi-diampu.php';
        if (!empty($materi_guru)) {
            $rmd_quick_nilai = $basePath . 'guru/penilaian.php?materi_id=' . $materi_guru[0]['id'];
        }
        $rmd_mobile_quick = [
            ['label' => 'Beranda', 'icon' => 'fa-home', 'href' => $basePath . 'index.php', 'active' => $rmd_sidebar['dashboard']],
            ['label' => 'Nilai', 'icon' => 'fa-clipboard-check', 'href' => $rmd_quick_nilai, 'active' => rmd_script_has($rmd_script, '/guru/penilaian') || rmd_script_has($rmd_script, '/guru/materi-diampu')],
            ['label' => 'Materi', 'icon' => 'fa-book-open', 'href' => $basePath . 'guru/materi-diampu.php', 'active' => false],
            ['label' => 'Profil', 'icon' => 'fa-user-circle', 'href' => $basePath . 'profil.php', 'active' => rmd_script_has($rmd_script, '/profil.php')],
        ];
    }
    ?>

    <nav class="rmd-bottomnav" aria-label="Navigasi bawah">
        <?php foreach ($rmd_mobile_quick as $item): ?>
            <a href="<?php echo htmlspecialchars($item['href']); ?>" class="<?php echo !empty($item['active']) ? 'active' : ''; ?>">
                <i class="fas <?php echo htmlspecialchars($item['icon']); ?>"></i>
                <span><?php echo htmlspecialchars($item['label']); ?></span>
            </a>
        <?php endforeach; ?>
        <button type="button" onclick="logout();" aria-label="Keluar">
            <i class="fas fa-sign-out-alt"></i>
            <span>Keluar</span>
        </button>
    </nav>

    <script>
    (function () {
        /* Tabel -> kartu: salin header kolom jadi label tiap sel */
        function labelTables(root) {
            (root || document).querySelectorAll('table.table').forEach(function (table) {
                if (window.matchMedia('(min-width: 992px)').matches) return;
                var headCells = table.querySelectorAll('thead th');
                if (!headCells.length) return;
                var labels = [];
                headCells.forEach(function (th) {
                    labels.push((th.textContent || '').replace(/\s+/g, ' ').trim());
                });
                table.querySelectorAll('tbody tr').forEach(function (tr) {
                    var cells = tr.children;
                    for (var i = 0; i < cells.length; i++) {
                        if (cells[i].hasAttribute('colspan')) {
                            cells[i].removeAttribute('data-label');
                            continue;
                        }
                        if (labels[i]) cells[i].setAttribute('data-label', labels[i]);
                    }
                });
            });
        }

        function boot() {
            labelTables(document);            /* DataTables menggambar ulang isi tabel */
            if (window.MutationObserver) {
                var obs = new MutationObserver(function (mutations) {
                    for (var i = 0; i < mutations.length; i++) {
                        if (mutations[i].type === 'childList' && mutations[i].target.closest('tbody')) {
                            labelTables(document);
                            break;
                        }
                    }
                });
                document.querySelectorAll('table.table tbody').forEach(function (tb) {
                    obs.observe(tb, { childList: true });
                });
            }
        }

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', boot);
        } else {
            boot();
        }
        window.addEventListener('resize', function () { labelTables(document); });
    })();
    </script>

    <script>
    /* Tombol kembali ke halaman/menu sebelumnya */
    function rmdGoBack() {
        var home = <?php echo json_encode($basePath . 'index.php'); ?>;

        try {
            if (window.history.length > 1 && document.referrer) {
                var ref = new URL(document.referrer, location.href);
                if (ref.origin === location.origin && ref.href !== location.href) {
                    window.history.back();
                    return;
                }
            }
        } catch (e) {
            /* abaikan, pakai fallback */
        }

        /* Fallback ke dashboard; jangan reload jika sudah di dashboard */
        var normalize = function (path) {
            return path.replace(/index\.php$/, '').replace(/\/+$/, '/');
        };

        try {
            var target = new URL(home, location.href);
            if (normalize(target.pathname) === normalize(location.pathname)) {
                return;
            }
            location.href = target.href;
        } catch (e) {
            location.href = home;
        }
    }
    </script>

    <script>
    /* Toggle visibilitas password: tombol mata di dalam input */
    function rmdTogglePass(btnOrId, maybeBtn) {
        var btn = btnOrId;
        var input = null;

        if (typeof btnOrId === 'string') {
            input = document.getElementById(btnOrId);
            btn = maybeBtn;
        } else {
            var wrap = btnOrId.closest('.rmd-pass');
            input = wrap ? wrap.querySelector('input') : null;
        }

        if (!input || !btn) return;

        var icon = btn.querySelector('i');
        var show = input.type === 'password';
        input.type = show ? 'text' : 'password';

        if (icon) {
            icon.classList.toggle('fa-eye', !show);
            icon.classList.toggle('fa-eye-slash', show);
        }

        btn.setAttribute('aria-label', show ? 'Sembunyikan password' : 'Tampilkan password');
    }
    </script>

    <script>
    /**
     * Fungsi untuk update aplikasi dari GitHub menggunakan AJAX
     */
    function updateAplikasi() {
        Swal.fire({
            title: 'Update Aplikasi?',
            text: 'Sistem akan mengambil perubahan terbaru. Pastikan koneksi internet stabil.',
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#2d5016',
            cancelButtonColor: '#d33',
            confirmButtonText: 'Ya, Update!',
            cancelButtonText: 'Batal',
            reverseButtons: true
        }).then((result) => {
            if (result.isConfirmed) {
                // Tampilkan loading
                Swal.fire({
                    title: 'Sedang Memperbarui...',
                    text: 'Mohon tunggu sebentar, sistem sedang menarik data dari GitHub.',
                    allowOutsideClick: false,
                    allowEscapeKey: false,
                    showConfirmButton: false,
                    didOpen: () => {
                        Swal.showLoading();
                    }
                });

                // Jalankan AJAX
                fetch('<?php echo $basePath; ?>update_github.php')
                    .then(response => response.json())
                    .then(data => {
                        if (data.success) {
                            Swal.fire({
                                title: 'Update Berhasil!',
                                text: data.message,
                                icon: 'success',
                                confirmButtonColor: '#2d5016'
                            }).then(() => {
                                // Reload halaman untuk menerapkan perubahan
                                window.location.reload();
                            });
                        } else {
                            Swal.fire({
                                title: 'Update Gagal',
                                html: `
                                    <div class="text-start">
                                        <p class="text-danger fw-bold mb-1">${data.message}</p>
                                        ${data.advice ? `<p class="small text-muted mb-2">${data.advice}</p>` : ''}
                                        ${data.detail ? `
                                            <div class="bg-light p-2 rounded" style="font-family: monospace; font-size: 11px; max-height: 150px; overflow-y: auto;">
                                                ${data.detail.replace(/\n/g, '<br>')}
                                            </div>
                                        ` : ''}
                                    </div>
                                `,
                                icon: 'error',
                                confirmButtonColor: '#2d5016',
                                customClass: {
                                    htmlContainer: 'text-start'
                                }
                            });
                        }
                    })
                    .catch(error => {
                        console.error('Error:', error);
                        Swal.fire({
                            title: 'Terjadi Kesalahan',
                            text: 'Gagal menghubungi server. Pastikan server aktif.',
                            icon: 'error',
                            confirmButtonColor: '#2d5016'
                        });
                    });
            }
        });
    }

    (function () {
        function syncRmdNavbarOffset() {
            var nav = document.querySelector('nav.navbar');
            if (!nav) return;
            var h = Math.ceil(nav.getBoundingClientRect().height);
            if (h < 48) return;
            document.documentElement.style.setProperty('--rmd-navbar-offset', h + 'px');
        }
        function bind() {
            syncRmdNavbarOffset();
            window.addEventListener('resize', syncRmdNavbarOffset);
            window.addEventListener('orientationchange', function () {
                setTimeout(syncRmdNavbarOffset, 150);
            });
            var nav = document.querySelector('nav.navbar');
            if (nav && typeof ResizeObserver !== 'undefined') {
                new ResizeObserver(syncRmdNavbarOffset).observe(nav);
            }
            window.addEventListener('load', syncRmdNavbarOffset);
            if (window.requestAnimationFrame) {
                window.requestAnimationFrame(function () {
                    window.requestAnimationFrame(syncRmdNavbarOffset);
                });
            }
        }
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', bind);
        } else {
            bind();
        }
    })();
    </script>
    
    <div class="container-fluid">
        <div class="row">
            <div class="col-md-3 col-lg-2 sidebar p-0" id="sidebar">
                <nav class="nav flex-column mt-3">
                    <?php if ($user['role'] == 'proktor'): ?>
                        <a class="nav-link<?php echo $rmd_sidebar['dashboard'] ? ' active' : ''; ?>" href="<?php echo $basePath; ?>index.php">
                            <i class="fas fa-home"></i> <span>Dashboard</span>
                        </a>
                        <a class="nav-link<?php echo $rmd_sidebar['open_lembagaMenu'] ? ' has-active-child' : ''; ?>" href="javascript:void(0);" data-bs-toggle="collapse" data-bs-target="#lembagaMenu" onclick="event.stopPropagation();">
                            <i class="fas fa-school"></i> <span>Lembaga</span> <i class="fas fa-chevron-down float-end"></i>
                        </a>
                        <div class="collapse<?php echo $rmd_sidebar['open_lembagaMenu'] ? ' show' : ''; ?>" id="lembagaMenu" data-bs-parent=".sidebar">
                        <a class="nav-link ps-5<?php echo rmd_script_has($rmd_script, '/lembaga/profil.php') ? ' active' : ''; ?>" href="<?php echo $basePath; ?>lembaga/profil.php">
                            <i class="fas fa-circle"></i> <span>Profil Madrasah</span>
                        </a>
                        <a class="nav-link ps-5<?php echo rmd_script_has($rmd_script, '/lembaga/kategori_materi.php') ? ' active' : ''; ?>" href="<?php echo $basePath; ?>lembaga/kategori_materi.php">
                            <i class="fas fa-circle"></i> <span>Kategori Materi Mulok</span>
                        </a>
                        <a class="nav-link ps-5<?php echo rmd_script_has($rmd_script, '/lembaga/materi.php') ? ' active' : ''; ?>" href="<?php echo $basePath; ?>lembaga/materi.php">
                            <i class="fas fa-circle"></i> <span>Materi Mulok</span>
                        </a>
                        <a class="nav-link ps-5<?php echo rmd_script_has($rmd_script, '/lembaga/kelas.php') ? ' active' : ''; ?>" href="<?php echo $basePath; ?>lembaga/kelas.php">
                            <i class="fas fa-circle"></i> <span>Kelas</span>
                        </a>
                        </div>
                        <a class="nav-link<?php echo $rmd_sidebar['open_guruMenu'] ? ' has-active-child' : ''; ?>" href="javascript:void(0);" data-bs-toggle="collapse" data-bs-target="#guruMenu" onclick="event.stopPropagation();">
                            <i class="fas fa-chalkboard-teacher"></i> <span>Guru</span> <i class="fas fa-chevron-down float-end"></i>
                        </a>
                        <div class="collapse<?php echo $rmd_sidebar['open_guruMenu'] ? ' show' : ''; ?>" id="guruMenu" data-bs-parent=".sidebar">
                            <a class="nav-link ps-5<?php echo rmd_script_has($rmd_script, '/guru/data.php') ? ' active' : ''; ?>" href="<?php echo $basePath; ?>guru/data.php">
                                <i class="fas fa-circle"></i> <span>Data Guru</span>
                            </a>
                            <a class="nav-link ps-5<?php echo rmd_script_has($rmd_script, '/guru/mengampu.php') ? ' active' : ''; ?>" href="<?php echo $basePath; ?>guru/mengampu.php">
                                <i class="fas fa-circle"></i> <span>Mengampu Materi</span>
                            </a>
                        </div>
                        <a class="nav-link<?php echo $rmd_sidebar['open_siswaMenu'] ? ' has-active-child' : ''; ?>" href="javascript:void(0);" data-bs-toggle="collapse" data-bs-target="#siswaMenu" onclick="event.stopPropagation();">
                            <i class="fas fa-user-graduate"></i> <span>Siswa</span> <i class="fas fa-chevron-down float-end"></i>
                        </a>
                        <div class="collapse<?php echo $rmd_sidebar['open_siswaMenu'] ? ' show' : ''; ?>" id="siswaMenu" data-bs-parent=".sidebar">
                            <a class="nav-link ps-5<?php echo rmd_script_has($rmd_script, '/siswa/index.php') ? ' active' : ''; ?>" href="<?php echo $basePath; ?>siswa/index.php">
                                <i class="fas fa-circle"></i> <span>Data Siswa</span>
                            </a>
                            <a class="nav-link ps-5<?php echo rmd_script_has($rmd_script, '/siswa/pindah-kelas.php') ? ' active' : ''; ?>" href="<?php echo $basePath; ?>siswa/pindah-kelas.php">
                                <i class="fas fa-circle"></i> <span>Pindah Kelas</span>
                            </a>
                            <a class="nav-link ps-5<?php echo rmd_script_has($rmd_script, '/siswa/naik-kelas.php') ? ' active' : ''; ?>" href="<?php echo $basePath; ?>siswa/naik-kelas.php">
                                <i class="fas fa-circle"></i> <span>Naik Kelas</span>
                            </a>
                            <a class="nav-link ps-5<?php echo rmd_script_has($rmd_script, '/siswa/alumni.php') ? ' active' : ''; ?>" href="<?php echo $basePath; ?>siswa/alumni.php">
                                <i class="fas fa-circle"></i> <span>Data Alumni</span>
                            </a>
                        </div>
                        <a class="nav-link<?php echo $rmd_sidebar['open_raporMenu'] ? ' has-active-child' : ''; ?>" href="javascript:void(0);" data-bs-toggle="collapse" data-bs-target="#raporMenu" onclick="event.stopPropagation();">
                            <i class="fas fa-file-alt"></i> <span>Rapor</span> <i class="fas fa-chevron-down float-end"></i>
                        </a>
                        <div class="collapse<?php echo $rmd_sidebar['open_raporMenu'] ? ' show' : ''; ?>" id="raporMenu" data-bs-parent=".sidebar">
                            <a class="nav-link ps-5<?php echo rmd_script_has($rmd_script, '/rapor/pengaturan-cetak.php') ? ' active' : ''; ?>" href="<?php echo $basePath; ?>rapor/pengaturan-cetak.php">
                                <i class="fas fa-circle"></i> <span>Pengaturan Cetak</span>
                            </a>
                            <a class="nav-link ps-5<?php echo rmd_script_has($rmd_script, '/rapor/status-nilai.php') ? ' active' : ''; ?>" href="<?php echo $basePath; ?>rapor/status-nilai.php">
                                <i class="fas fa-circle"></i> <span>Status Nilai</span>
                            </a>
                            <a class="nav-link ps-5<?php echo rmd_script_has($rmd_script, '/rapor/cetak.php') ? ' active' : ''; ?>" href="<?php echo $basePath; ?>rapor/cetak.php">
                                <i class="fas fa-circle"></i> <span>Cetak Rapor</span>
                            </a>
                        </div>
                        <a class="nav-link<?php echo rmd_script_has($rmd_script, '/pengguna/') ? ' active' : ''; ?>" href="<?php echo $basePath; ?>pengguna/index.php">
                            <i class="fas fa-users"></i> <span>Pengguna</span>
                        </a>
                        <a class="nav-link<?php echo rmd_script_has($rmd_script, '/pengaturan/') ? ' active' : ''; ?>" href="<?php echo $basePath; ?>pengaturan/index.php">
                            <i class="fas fa-cog"></i> <span>Pengaturan</span>
                        </a>
                        <a class="nav-link<?php echo rmd_script_has($rmd_script, '/backup/') ? ' active' : ''; ?>" href="<?php echo $basePath; ?>backup/index.php">
                            <i class="fas fa-database"></i> <span>Backup & Restore</span>
                        </a>
                    <?php elseif ($user['role'] == 'wali_kelas'): ?>
                        <?php $rmd_wali_materi_id = isset($_GET['id']) ? (int) $_GET['id'] : 0; ?>
                        <a class="nav-link<?php echo $rmd_sidebar['dashboard'] ? ' active' : ''; ?>" href="<?php echo $basePath; ?>index.php">
                            <i class="fas fa-home"></i> <span>Dashboard</span>
                        </a>
                        <?php if (!empty($materi_wali_kelas_by_kategori)): ?>
                            <?php foreach ($materi_wali_kelas_by_kategori as $kategori => $rmd_kategori_materi): ?>
                                <a class="nav-link fw-bold pe-none text-dark" href="javascript:void(0);" style="opacity: 0.85;">
                                    <i class="fas fa-folder text-warning"></i> <span><?php echo htmlspecialchars($kategori); ?></span>
                                </a>
                                <?php foreach ($rmd_kategori_materi as $materi): ?>
                                    <?php
                                    $rmd_is_active = ($rmd_wali_materi_id === (int) $materi['id']);
                                    $rmd_dikirim = !empty($materi['nilai_dikirim']);
                                    ?>
                                    <a class="nav-link materi-link<?php echo $rmd_is_active ? ' active' : ''; ?>" href="<?php echo $basePath; ?>wali-kelas/materi.php?id=<?php echo $materi['id']; ?>">
                                        <span><?php echo htmlspecialchars($materi['nama_mulok']); ?></span>
                                        <i class="fas fa-check-circle rmd-status-nilai <?php echo $rmd_dikirim ? ($rmd_is_active ? 'text-white' : 'text-success') : 'text-danger'; ?>" title="<?php echo $rmd_dikirim ? 'Nilai sudah dikirim' : 'Nilai belum dikirim'; ?>" aria-label="<?php echo $rmd_dikirim ? 'Nilai sudah dikirim' : 'Nilai belum dikirim'; ?>"></i>
                                    </a>
                                <?php endforeach; ?>
                            <?php endforeach; ?>
                        <?php elseif (!empty($materi_wali_kelas)): ?>
                            <?php foreach ($materi_wali_kelas as $materi): ?>
                                <?php
                                $rmd_is_active = ($rmd_wali_materi_id === (int) $materi['id']);
                                $rmd_dikirim = !empty($materi['nilai_dikirim']);
                                ?>
                                <a class="nav-link materi-link<?php echo $rmd_is_active ? ' active' : ''; ?>" href="<?php echo $basePath; ?>wali-kelas/materi.php?id=<?php echo $materi['id']; ?>">
                                    <span><?php echo htmlspecialchars($materi['nama_mulok']); ?></span>
                                    <i class="fas fa-check-circle rmd-status-nilai <?php echo $rmd_dikirim ? ($rmd_is_active ? 'text-white' : 'text-success') : 'text-danger'; ?>" title="<?php echo $rmd_dikirim ? 'Nilai sudah dikirim' : 'Nilai belum dikirim'; ?>" aria-label="<?php echo $rmd_dikirim ? 'Nilai sudah dikirim' : 'Nilai belum dikirim'; ?>"></i>
                                </a>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <a class="nav-link materi-link<?php echo rmd_script_has($rmd_script, '/wali-kelas/materi.php') ? ' active' : ''; ?>" href="<?php echo $basePath; ?>wali-kelas/materi.php">
                                <span>Materi Mulok</span>
                            </a>
                        <?php endif; ?>
                        <a class="nav-link<?php echo $rmd_sidebar['open_waliMenu'] ? ' has-active-child' : ''; ?>" href="javascript:void(0);" data-bs-toggle="collapse" data-bs-target="#waliMenu" onclick="event.stopPropagation();">
                            <i class="fas fa-user-tie"></i> <span>Wali Kelas</span> <i class="fas fa-chevron-down float-end"></i>
                        </a>
                        <div class="collapse<?php echo $rmd_sidebar['open_waliMenu'] ? ' show' : ''; ?>" id="waliMenu" data-bs-parent=".sidebar">
                            <a class="nav-link ps-5<?php echo rmd_script_has($rmd_script, '/wali-kelas/siswa.php') ? ' active' : ''; ?>" href="<?php echo $basePath; ?>wali-kelas/siswa.php">
                                <i class="fas fa-circle"></i> <span>Data Siswa</span>
                            </a>
                            <a class="nav-link ps-5<?php echo rmd_script_has($rmd_script, '/wali-kelas/status-nilai.php') ? ' active' : ''; ?>" href="<?php echo $basePath; ?>wali-kelas/status-nilai.php">
                                <i class="fas fa-circle"></i> <span>Status Nilai</span>
                            </a>
                            <a class="nav-link ps-5<?php echo rmd_script_has($rmd_script, '/wali-kelas/rapor.php') ? ' active' : ''; ?>" href="<?php echo $basePath; ?>wali-kelas/rapor.php">
                                <i class="fas fa-circle"></i> <span>Rapor</span>
                            </a>
                        </div>
                    <?php elseif ($user['role'] == 'guru'): ?>
                        <?php $rmd_guru_materi_id = isset($_GET['materi_id']) ? (int) $_GET['materi_id'] : 0; ?>
                        <a class="nav-link<?php echo $rmd_sidebar['dashboard'] ? ' active' : ''; ?>" href="<?php echo $basePath; ?>index.php">
                            <i class="fas fa-home"></i> <span>Dashboard</span>
                        </a>
                        <?php if (!empty($materi_guru_by_kategori)): ?>
                            <?php foreach ($materi_guru_by_kategori as $kategori => $rmd_kategori_materi): ?>
                                <a class="nav-link fw-bold pe-none text-dark" href="javascript:void(0);" style="opacity: 0.85;">
                                    <i class="fas fa-folder text-warning"></i> <span><?php echo htmlspecialchars($kategori); ?></span>
                                </a>
                                <?php foreach ($rmd_kategori_materi as $materi): ?>
                                    <?php
                                    $rmd_is_active = ($rmd_guru_materi_id === (int) $materi['id']);
                                    $rmd_dikirim = !empty($materi['nilai_dikirim']);
                                    ?>
                                    <a class="nav-link materi-link<?php echo $rmd_is_active ? ' active' : ''; ?>" href="<?php echo $basePath; ?>guru/penilaian.php?materi_id=<?php echo $materi['id']; ?>">
                                        <span><?php echo htmlspecialchars($materi['nama_mulok']); ?></span>
                                        <i class="fas fa-check-circle rmd-status-nilai <?php echo $rmd_dikirim ? ($rmd_is_active ? 'text-white' : 'text-success') : 'text-danger'; ?>" title="<?php echo $rmd_dikirim ? 'Nilai sudah dikirim' : 'Nilai belum dikirim'; ?>" aria-label="<?php echo $rmd_dikirim ? 'Nilai sudah dikirim' : 'Nilai belum dikirim'; ?>"></i>
                                    </a>
                                <?php endforeach; ?>
                            <?php endforeach; ?>
                        <?php elseif (!empty($materi_guru)): ?>
                            <?php foreach ($materi_guru as $materi): ?>
                                <?php
                                $rmd_is_active = ($rmd_guru_materi_id === (int) $materi['id']);
                                $rmd_dikirim = !empty($materi['nilai_dikirim']);
                                ?>
                                <a class="nav-link materi-link<?php echo $rmd_is_active ? ' active' : ''; ?>" href="<?php echo $basePath; ?>guru/penilaian.php?materi_id=<?php echo $materi['id']; ?>">
                                    <span><?php echo htmlspecialchars($materi['nama_mulok']); ?></span>
                                    <i class="fas fa-check-circle rmd-status-nilai <?php echo $rmd_dikirim ? ($rmd_is_active ? 'text-white' : 'text-success') : 'text-danger'; ?>" title="<?php echo $rmd_dikirim ? 'Nilai sudah dikirim' : 'Nilai belum dikirim'; ?>" aria-label="<?php echo $rmd_dikirim ? 'Nilai sudah dikirim' : 'Nilai belum dikirim'; ?>"></i>
                                </a>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <a class="nav-link materi-link<?php echo rmd_script_has($rmd_script, '/guru/materi-diampu.php') ? ' active' : ''; ?>" href="<?php echo $basePath; ?>guru/materi-diampu.php">
                                <span>Materi yang Diampu</span>
                            </a>
                        <?php endif; ?>
                    <?php endif; ?>
                    <a class="nav-link<?php echo rmd_script_has($rmd_script, '/profil.php') ? ' active' : ''; ?>" href="<?php echo $basePath; ?>profil.php">
                        <i class="fas fa-user-circle"></i> <span>Profil Saya</span>
                    </a>
                    <a class="nav-link text-danger" href="#" onclick="logout(); return false;">
                        <i class="fas fa-sign-out-alt"></i> <span>Logout</span>
                    </a>
                    <button class="sidebar-toggle-btn" onclick="toggleSidebar()" title="Toggle Sidebar" style="margin-top: 10px;">
                        <i class="fas fa-chevron-left"></i>
                    </button>
                </nav>
            </div>
            <div class="col-md-9 col-lg-10 content-wrapper">

