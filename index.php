<?php
require_once 'config/config.php';
require_once 'config/database.php';
requireLogin();

$conn = getConnection();
$user_id = $_SESSION['user_id'];

// Validasi dan sinkronisasi role dari database
// Pastikan role di session sesuai dengan role di database
try {
    $stmt_role = $conn->prepare("SELECT role FROM pengguna WHERE id = ? LIMIT 1");
    $stmt_role->bind_param("i", $user_id);
    $stmt_role->execute();
    $result_role = $stmt_role->get_result();
    if ($result_role && $result_role->num_rows > 0) {
        $user_db = $result_role->fetch_assoc();
        $role_db = $user_db['role'] ?? null;
        
        // Jika role di session berbeda dengan database, update session
        if ($role_db && (!isset($_SESSION['role']) || $_SESSION['role'] != $role_db)) {
            $_SESSION['role'] = $role_db;
        }
    }
    $stmt_role->close();
} catch (Exception $e) {
    // Ignore error, gunakan role dari session
}

$role = $_SESSION['role'] ?? 'guru'; // Default ke guru jika tidak ada

// Inisialisasi variabel
$total_guru = 0;
$total_siswa = 0;
$total_kelas = 0;
$total_materi = 0;
$materi_diampu = null;
$materi_data = [];
$is_wali_kelas = false;
$kelas_id = 0;

// Ambil data untuk dashboard berdasarkan role
if ($role == 'proktor') {
    // Dashboard Proktor
    try {
        $result = $conn->query("SELECT COUNT(*) as total FROM pengguna WHERE role IN ('guru', 'wali_kelas')");
        $total_guru = $result ? $result->fetch_assoc()['total'] : 0;
    } catch (Exception $e) {
        $total_guru = 0;
    }
    
    try {
        // Hitung siswa yang tidak berada di kelas Alumni
        $result = $conn->query("SELECT COUNT(*) as total FROM siswa s 
                                INNER JOIN kelas k ON s.kelas_id = k.id 
                                WHERE LOWER(TRIM(k.nama_kelas)) != 'alumni' 
                                AND LOWER(TRIM(k.nama_kelas)) NOT LIKE '%lulus%'");
        $total_siswa = $result ? $result->fetch_assoc()['total'] : 0;
    } catch (Exception $e) {
        $total_siswa = 0;
    }
    
    try {
        // Hitung kelas yang bukan Alumni
        $result = $conn->query("SELECT COUNT(*) as total FROM kelas 
                                WHERE LOWER(TRIM(nama_kelas)) != 'alumni' 
                                AND LOWER(TRIM(nama_kelas)) NOT LIKE '%lulus%'");
        $total_kelas = $result ? $result->fetch_assoc()['total'] : 0;
    } catch (Exception $e) {
        $total_kelas = 0;
    }
    
    try {
        $result = $conn->query("SELECT COUNT(*) as total FROM materi_mulok");
        $total_materi = $result ? $result->fetch_assoc()['total'] : 0;
    } catch (Exception $e) {
        $total_materi = 0;
    }
    
    // Progres Nilai Per Kelas (semester & tahun ajaran aktif)
    $progres_nilai_kelas_list = [];
    $semester_aktif_proktor = '1';
    $tahun_ajaran_proktor = '';
    try {
        $result_profil = $conn->query("SELECT semester_aktif, tahun_ajaran_aktif FROM profil_madrasah LIMIT 1");
        if ($result_profil && $result_profil->num_rows > 0) {
            $profil_p = $result_profil->fetch_assoc();
            $semester_aktif_proktor = $profil_p['semester_aktif'] ?? '1';
            $tahun_ajaran_proktor = trim($profil_p['tahun_ajaran_aktif'] ?? '');
        }
    } catch (Exception $e) {
        $semester_aktif_proktor = '1';
        $tahun_ajaran_proktor = '';
    }
    
    $has_kelas_id_mm = false;
    $has_semester_mm = false;
    try {
        $columns_mm = $conn->query("SHOW COLUMNS FROM materi_mulok");
        if ($columns_mm) {
            while ($col_mm = $columns_mm->fetch_assoc()) {
                if ($col_mm['Field'] === 'kelas_id') {
                    $has_kelas_id_mm = true;
                }
                if ($col_mm['Field'] === 'semester') {
                    $has_semester_mm = true;
                }
            }
        }
    } catch (Exception $e) {
        $has_kelas_id_mm = false;
        $has_semester_mm = false;
    }
    
    $semester_esc = $conn->real_escape_string($semester_aktif_proktor);
    $tahun_esc = $conn->real_escape_string($tahun_ajaran_proktor);
    
    try {
        $kelas_prog_rs = $conn->query(
            "SELECT id, nama_kelas FROM kelas
             WHERE LOWER(TRIM(nama_kelas)) != 'alumni'
             AND LOWER(TRIM(nama_kelas)) NOT LIKE '%lulus%'
             ORDER BY nama_kelas"
        );
        if ($kelas_prog_rs) {
            while ($k_prog = $kelas_prog_rs->fetch_assoc()) {
                $kid = (int) $k_prog['id'];
                $total_m_kelas = 0;
                $terkirim_kelas = 0;
                
                if ($has_kelas_id_mm && $has_semester_mm) {
                    $query_mat = "SELECT m.id AS materi_id
                                  FROM materi_mulok m
                                  WHERE m.kelas_id = {$kid} AND m.semester = '{$semester_esc}'";
                } else {
                    $query_mat = "SELECT m.id AS materi_id FROM materi_mulok m ORDER BY m.nama_mulok";
                }
                $mr = $conn->query($query_mat);
                if ($mr) {
                    while ($mrow = $mr->fetch_assoc()) {
                        $total_m_kelas++;
                        $mid = (int) $mrow['materi_id'];
                        $ada_nilai = false;
                        if ($tahun_ajaran_proktor !== '') {
                            $q_cek = "SELECT COUNT(*) AS cnt FROM nilai_kirim_status
                                     WHERE materi_mulok_id = {$mid}
                                     AND kelas_id = {$kid}
                                     AND semester = '{$semester_esc}'
                                     AND tahun_ajaran = '{$tahun_esc}'
                                     AND status = 'terkirim'";
                            $r_cek = $conn->query($q_cek);
                            if ($r_cek) {
                                $row_cek = $r_cek->fetch_assoc();
                                $ada_nilai = ((int) ($row_cek['cnt'] ?? 0)) > 0;
                            }
                        }
                        if ($ada_nilai) {
                            $terkirim_kelas++;
                        }
                    }
                    $mr->free();
                }
                
                $persen_kelas = $total_m_kelas > 0 ? round(($terkirim_kelas / $total_m_kelas) * 100, 2) : 0;
                $progres_nilai_kelas_list[] = [
                    'nama_kelas' => $k_prog['nama_kelas'],
                    'total_materi' => $total_m_kelas,
                    'terkirim' => $terkirim_kelas,
                    'persen' => $persen_kelas,
                ];
            }
            $kelas_prog_rs->free();
        }
    } catch (Exception $e) {
        $progres_nilai_kelas_list = [];
    }
} elseif ($role == 'wali_kelas') {
    // Dashboard Wali Kelas
    try {
        $query_kelas = "SELECT id FROM kelas WHERE wali_kelas_id = $user_id LIMIT 1";
        $result = $conn->query($query_kelas);
        $kelas_data = $result ? $result->fetch_assoc() : null;
        $kelas_id = $kelas_data['id'] ?? 0;
    } catch (Exception $e) {
        $kelas_id = 0;
    }
    
    try {
        $result = $conn->query("SELECT COUNT(*) as total FROM siswa WHERE kelas_id = $kelas_id");
        $total_siswa = $result ? $result->fetch_assoc()['total'] : 0;
    } catch (Exception $e) {
        $total_siswa = 0;
    }
    
    // Ambil semester aktif dan tahun ajaran aktif
    $semester_aktif = '1';
    $tahun_ajaran = '';
    try {
        $query_profil = "SELECT semester_aktif, tahun_ajaran_aktif FROM profil_madrasah LIMIT 1";
        $result_profil = $conn->query($query_profil);
        $profil = $result_profil ? $result_profil->fetch_assoc() : null;
        $semester_aktif = $profil['semester_aktif'] ?? '1';
        $tahun_ajaran = $profil['tahun_ajaran_aktif'] ?? '';
    } catch (Exception $e) {
        $semester_aktif = '1';
        $tahun_ajaran = '';
    }
    
    // Ambil materi yang diampu di kelas dalam semester aktif
    $materi_data = [];
    if ($kelas_id > 0) {
        try {
            $stmt = $conn->prepare("SELECT DISTINCT m.id, m.nama_mulok
                      FROM mengampu_materi mm
                      INNER JOIN materi_mulok m ON mm.materi_mulok_id = m.id
                      WHERE mm.guru_id = ? AND mm.kelas_id = ? AND m.semester = ?
                      ORDER BY m.nama_mulok");
            $stmt->bind_param("iis", $user_id, $kelas_id, $semester_aktif);
            $stmt->execute();
            $result = $stmt->get_result();
            
            if ($result) {
                while ($row = $result->fetch_assoc()) {
                    $materi_id = $row['id'];
                    
                    // Cek apakah nilai sudah dikirim untuk materi ini
                    $status_nilai = 'belum';
                    if (!empty($tahun_ajaran)) {
                        $stmt_cek = $conn->prepare("SELECT status FROM nilai_kirim_status 
                                                   WHERE materi_mulok_id = ? 
                                                   AND kelas_id = ? 
                                                   AND semester = ? 
                                                   AND tahun_ajaran = ? 
                                                   AND status = 'terkirim'");
                        $stmt_cek->bind_param("iiss", $materi_id, $kelas_id, $semester_aktif, $tahun_ajaran);
                        $stmt_cek->execute();
                        $result_cek = $stmt_cek->get_result();
                        if ($result_cek && $result_cek->num_rows > 0) {
                            $status_nilai = 'terkirim';
                        }
                        $stmt_cek->close();
                    }
                    
                    $materi_data[] = [
                        'id' => $row['id'],
                        'nama_mulok' => $row['nama_mulok'],
                        'status_nilai' => $status_nilai
                    ];
                }
            }
            $stmt->close();
        } catch (Exception $e) {
            $materi_data = [];
        }
    }
    
    // Untuk kompatibilitas dengan kode lama
    $materi_diampu = null;
    if (!empty($materi_data)) {
        // Buat object result dummy untuk kompatibilitas
        $materi_diampu = (object)['num_rows' => count($materi_data)];
    }
    
    // Cek apakah user adalah wali kelas
    try {
        $result = $conn->query("SELECT COUNT(*) as total FROM kelas WHERE wali_kelas_id = $user_id");
        $is_wali_kelas = $result ? ($result->fetch_assoc()['total'] > 0) : false;
    } catch (Exception $e) {
        $is_wali_kelas = false;
    }
    
    // Ambil data lengkap user untuk identitas
    $user_data = null;
    try {
        $stmt_user = $conn->prepare("SELECT nama, tempat_lahir, tanggal_lahir, pendidikan FROM pengguna WHERE id = ?");
        $stmt_user->bind_param("i", $user_id);
        $stmt_user->execute();
        $result_user = $stmt_user->get_result();
        $user_data = $result_user ? $result_user->fetch_assoc() : null;
        $stmt_user->close();
    } catch (Exception $e) {
        $user_data = null;
    }
} elseif ($role == 'guru') {
    // Dashboard Guru - sama dengan wali kelas tapi tanpa menu wali kelas
    // Ambil semester aktif dan tahun ajaran aktif
    $semester_aktif = '1';
    $tahun_ajaran = '';
    try {
        $query_profil = "SELECT semester_aktif, tahun_ajaran_aktif FROM profil_madrasah LIMIT 1";
        $result_profil = $conn->query($query_profil);
        $profil = $result_profil ? $result_profil->fetch_assoc() : null;
        $semester_aktif = $profil['semester_aktif'] ?? '1';
        $tahun_ajaran = $profil['tahun_ajaran_aktif'] ?? '';
    } catch (Exception $e) {
        $semester_aktif = '1';
        $tahun_ajaran = '';
    }
    
    // Ambil materi yang diampu di semester aktif
    $materi_data = [];
    try {
        $stmt = $conn->prepare("SELECT DISTINCT m.id, m.nama_mulok, k.nama_kelas, k.id as kelas_id
                      FROM mengampu_materi mm
                      INNER JOIN materi_mulok m ON mm.materi_mulok_id = m.id
                      INNER JOIN kelas k ON mm.kelas_id = k.id
                      WHERE mm.guru_id = ? AND m.semester = ?
                      ORDER BY m.nama_mulok");
        $stmt->bind_param("is", $user_id, $semester_aktif);
        $stmt->execute();
        $result = $stmt->get_result();
        
        if ($result) {
            while ($row = $result->fetch_assoc()) {
                $materi_id = $row['id'];
                $kelas_id_materi = $row['kelas_id'];
                
                // Cek apakah nilai sudah dikirim untuk materi ini
                $status_nilai = 'belum';
                if (!empty($tahun_ajaran)) {
                    $stmt_cek = $conn->prepare("SELECT status FROM nilai_kirim_status 
                                               WHERE materi_mulok_id = ? 
                                               AND kelas_id = ? 
                                               AND semester = ? 
                                               AND tahun_ajaran = ? 
                                               AND status = 'terkirim'");
                    $stmt_cek->bind_param("iiss", $materi_id, $kelas_id_materi, $semester_aktif, $tahun_ajaran);
                    $stmt_cek->execute();
                    $result_cek = $stmt_cek->get_result();
                    if ($result_cek && $result_cek->num_rows > 0) {
                        $status_nilai = 'terkirim';
                    }
                    $stmt_cek->close();
                }
                
                $materi_data[] = [
                    'id' => $row['id'],
                    'nama_mulok' => $row['nama_mulok'],
                    'nama_kelas' => $row['nama_kelas'],
                    'status_nilai' => $status_nilai
                ];
            }
        }
        $stmt->close();
    } catch (Exception $e) {
        $materi_data = [];
    }
    
    // Untuk kompatibilitas dengan kode lama
    $materi_diampu = null;
    if (!empty($materi_data)) {
        // Buat object result dummy untuk kompatibilitas
        $materi_diampu = (object)['num_rows' => count($materi_data)];
    }
    
    // Ambil data lengkap user untuk identitas
    $user_data = null;
    try {
        $stmt_user = $conn->prepare("SELECT nama, tempat_lahir, tanggal_lahir, pendidikan FROM pengguna WHERE id = ?");
        $stmt_user->bind_param("i", $user_id);
        $stmt_user->execute();
        $result_user = $stmt_user->get_result();
        $user_data = $result_user ? $result_user->fetch_assoc() : null;
        $stmt_user->close();
    } catch (Exception $e) {
        $user_data = null;
    }
}

// Set page title (variabel lokal)
$page_title = 'Dashboard';
?>
<?php include 'includes/header.php'; ?>

<?php
/* Sapaan atas dashboard: langsung nama pengguna, tanpa sebutan role */
$rmd_salam_nama = trim((string) ($_SESSION['nama'] ?? ''));
$rmd_salam_text = 'Assalamu&rsquo;alaikum';
if ($rmd_salam_nama !== '') {
    $rmd_salam_text .= ', ' . htmlspecialchars($rmd_salam_nama);
}
?>
<div class="rmd-greet">
    <div class="rmd-greet-pattern" aria-hidden="true"></div>
    <div class="rmd-greet-body">
        <div class="rmd-greet-name"><?php echo $rmd_salam_text; ?></div>
        <div class="rmd-greet-meta">
            <span id="rmdGreetDate" class="rmd-greet-date">
                <i class="far fa-calendar-alt"></i>
                <span data-date>-</span>
            </span>
            <span class="rmd-greet-time">
                <i class="far fa-clock"></i>
                <span id="rmdGreetClock">--:--:--</span>
            </span>
        </div>
    </div>
</div>

<script>
(function () {
    var hari = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];
    var bulan = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
    var elTgl = document.querySelector('#rmdGreetDate [data-date]');
    var elJam = document.getElementById('rmdGreetClock');

    function pad(n) { return n < 10 ? '0' + n : '' + n; }

    function tick() {
        var now = new Date();
        var tglTeks = hari[now.getDay()] + ', ' + now.getDate() + ' ' + bulan[now.getMonth()] + ' ' + now.getFullYear();
        if (elTgl) elTgl.textContent = tglTeks;
        if (elJam) elJam.textContent = pad(now.getHours()) + ':' + pad(now.getMinutes()) + ':' + pad(now.getSeconds());
    }

    tick();
    setInterval(tick, 1000);
})();
</script>

<div class="card">
    <div class="card-header">
        <h5 class="mb-0"><i class="fas fa-home"></i> Dashboard</h5>
    </div>
    <div class="card-body">
        <?php if ($role == 'proktor'): ?>
            <div class="rmd-stats">
                <div class="rmd-stat rmd-stat--primary">
                    <span class="rmd-stat-ico"><i class="fas fa-chalkboard-teacher"></i></span>
                    <div class="rmd-stat-body">
                        <span class="rmd-stat-label">Total Guru</span>
                        <span class="rmd-stat-value"><?php echo $total_guru; ?></span>
                    </div>
                </div>
                <div class="rmd-stat rmd-stat--success">
                    <span class="rmd-stat-ico"><i class="fas fa-user-graduate"></i></span>
                    <div class="rmd-stat-body">
                        <span class="rmd-stat-label">Total Siswa</span>
                        <span class="rmd-stat-value"><?php echo $total_siswa; ?></span>
                    </div>
                </div>
                <div class="rmd-stat rmd-stat--info">
                    <span class="rmd-stat-ico"><i class="fas fa-school"></i></span>
                    <div class="rmd-stat-body">
                        <span class="rmd-stat-label">Total Kelas</span>
                        <span class="rmd-stat-value"><?php echo $total_kelas; ?></span>
                    </div>
                </div>
                <div class="rmd-stat rmd-stat--warning">
                    <span class="rmd-stat-ico"><i class="fas fa-book"></i></span>
                    <div class="rmd-stat-body">
                        <span class="rmd-stat-label">Total Materi</span>
                        <span class="rmd-stat-value"><?php echo $total_materi; ?></span>
                    </div>
                </div>
            </div>
            
            <?php
            // Buat tabel dan ambil info aplikasi
            $info_aplikasi = '';
            try {
                // Buat tabel jika belum ada
                $conn->query("CREATE TABLE IF NOT EXISTS `pengaturan_aplikasi` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `info_aplikasi` text DEFAULT NULL,
                    `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    `updated_by` int(11) DEFAULT NULL,
                    PRIMARY KEY (`id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
                
                // Cek apakah ada data, jika tidak insert default
                $check = $conn->query("SELECT COUNT(*) as total FROM pengaturan_aplikasi");
                $count = $check ? $check->fetch_assoc()['total'] : 0;
                if ($count == 0) {
                    $default_info = 'Selamat datang di aplikasi Rapor Mulok Digital. Aplikasi ini digunakan untuk mengelola rapor mata pelajaran muatan lokal.';
                    $stmt = $conn->prepare("INSERT INTO pengaturan_aplikasi (info_aplikasi) VALUES (?)");
                    $stmt->bind_param("s", $default_info);
                    $stmt->execute();
                }
                
                // Ambil info aplikasi
                $result_info = $conn->query("SELECT info_aplikasi FROM pengaturan_aplikasi LIMIT 1");
                if ($result_info && $result_info->num_rows > 0) {
                    $info_data = $result_info->fetch_assoc();
                    $info_aplikasi = $info_data['info_aplikasi'] ?? '';
                }
            } catch (Exception $e) {
                // Error, tetap tampilkan default
                $info_aplikasi = 'Selamat datang di aplikasi Rapor Mulok Digital. Aplikasi ini digunakan untuk mengelola rapor mata pelajaran muatan lokal.';
            }
            
            // Ambil aktivitas pengguna (24 jam terakhir)
            $aktivitas_data = [];
            $total_aktivitas = 0;
            try {
                // Pastikan tabel aktivitas_pengguna ada (dibuat oleh fungsi logAktivitas)
                // Migrasi data dari aktivitas_login jika ada
                $conn->query("CREATE TABLE IF NOT EXISTS `aktivitas_pengguna` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `user_id` int(11) NOT NULL,
                    `nama` varchar(255) NOT NULL,
                    `role` varchar(50) NOT NULL,
                    `jenis_aktivitas` varchar(50) NOT NULL,
                    `deskripsi` text DEFAULT NULL,
                    `tabel_target` varchar(100) DEFAULT NULL,
                    `record_id` int(11) DEFAULT NULL,
                    `ip_address` varchar(50) DEFAULT NULL,
                    `user_agent` text DEFAULT NULL,
                    `waktu` datetime DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    KEY `idx_user_id` (`user_id`),
                    KEY `idx_waktu` (`waktu`),
                    KEY `idx_role` (`role`),
                    KEY `idx_jenis_aktivitas` (`jenis_aktivitas`),
                    KEY `idx_tabel_target` (`tabel_target`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
                
                // Migrasi data dari aktivitas_login jika tabel lama masih ada
                $check_old = $conn->query("SHOW TABLES LIKE 'aktivitas_login'");
                if ($check_old && $check_old->num_rows > 0) {
                    // Migrasi data login dari tabel lama
                    $conn->query("INSERT INTO aktivitas_pengguna (user_id, nama, role, jenis_aktivitas, deskripsi, ip_address, user_agent, waktu)
                        SELECT user_id, nama, role, 'login', 'User login ke sistem', ip_address, user_agent, waktu_login
                        FROM aktivitas_login
                        WHERE waktu_login >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
                        AND NOT EXISTS (
                            SELECT 1 FROM aktivitas_pengguna ap 
                            WHERE ap.user_id = aktivitas_login.user_id 
                            AND ap.waktu = aktivitas_login.waktu_login
                        )");
                }
                
                // Hapus aktivitas yang lebih dari 24 jam
                // Gunakan waktu PHP (Asia/Jakarta) untuk konsistensi
                $cutoff_time = date('Y-m-d H:i:s', strtotime('-24 hours'));
                $conn->query("DELETE FROM aktivitas_pengguna WHERE waktu < '$cutoff_time'");
                
                // Ambil aktivitas 24 jam terakhir
                // Kita hitung selisih waktu di PHP agar sesuai timezone aplikasi
                $query_aktivitas = "SELECT *
                    FROM aktivitas_pengguna 
                    WHERE waktu >= '$cutoff_time'
                    ORDER BY waktu DESC 
                    LIMIT 100";
                $result_aktivitas = $conn->query($query_aktivitas);
                if ($result_aktivitas) {
                    while ($row = $result_aktivitas->fetch_assoc()) {
                        $aktivitas_data[] = $row;
                    }
                    $total_aktivitas = $result_aktivitas->num_rows;
                }
            } catch (Exception $e) {
                // Error
            }
            ?>
            
            <div class="card mt-3 rmd-info-card">
                <div class="card-header rmd-info-head">
                    <div class="rmd-info-head-main">
                        <span class="rmd-info-ico"><i class="fas fa-circle-info"></i></span>
                        <div>
                            <h6 class="rmd-info-title">Info RMD</h6>
                            <span class="rmd-info-sub">Rapor Mulok Digital v<?php echo htmlspecialchars(APP_VERSION); ?></span>
                        </div>
                    </div>
                </div>
                <div class="card-body rmd-info-body">
                    <div class="rmd-info-grid">
                        <div class="rmd-info-item">
                            <span class="rmd-info-item-label">Tahun Ajaran</span>
                            <span class="rmd-info-item-value"><?php echo htmlspecialchars($profil['tahun_ajaran_aktif'] ?? '-'); ?></span>
                        </div>
                        <div class="rmd-info-item">
                            <span class="rmd-info-item-label">Semester</span>
                            <span class="rmd-info-item-value"><?php echo htmlspecialchars($profil['semester_aktif'] ?? '-'); ?></span>
                        </div>
                        <div class="rmd-info-item">
                            <span class="rmd-info-item-label">Madrasah</span>
                            <span class="rmd-info-item-value"><?php echo htmlspecialchars($profil['nama_madrasah'] ?? '-'); ?></span>
                        </div>
                        <div class="rmd-info-item">
                            <span class="rmd-info-item-label">Status</span>
                            <span class="rmd-info-item-value"><span class="rmd-info-dot"></span> Aktif</span>
                        </div>
                    </div>

                    <div class="rmd-info-note">
                        <i class="fas fa-quote-left"></i>
                        <div class="info-aplikasi">
                            <?php 
                            if (!empty($info_aplikasi)) {
                                echo $info_aplikasi; 
                            } else {
                                echo 'Selamat datang di aplikasi Rapor Mulok Digital. Aplikasi ini digunakan untuk mengelola rapor mata pelajaran muatan lokal.';
                            }
                            ?>
                        </div>
                    </div>
                </div>
            </div>

            <div class="card mt-3 rmd-dash-menu-card">
                <div class="card-header rmd-progress-head">
                    <div class="rmd-info-head-main">
                        <span class="rmd-info-ico"><i class="fas fa-th-large"></i></span>
                        <div>
                            <h6 class="rmd-info-title">Menu Aplikasi</h6>
                            <span class="rmd-info-sub">Akses cepat semua fitur</span>
                        </div>
                    </div>
                </div>
                <div class="card-body">
                    <?php $rmd_render_menu($rmd_mobile_items); ?>
                </div>
            </div>

            <div class="card mt-3 rmd-progress-card">
                <div class="card-header rmd-progress-head">
                    <div class="rmd-info-head-main">
                        <span class="rmd-info-ico"><i class="fas fa-chart-line"></i></span>
                        <div>
                            <h6 class="rmd-info-title">Progres Nilai Per Kelas</h6>
                            <span class="rmd-info-sub">Pengiriman nilai materi mulok</span>
                        </div>
                    </div>
                </div>
                <div class="card-body">
                    <?php if ($tahun_ajaran_proktor === ''): ?>
                        <div class="alert alert-warning py-2 small mb-3" role="alert">
                            Isi tahun ajaran aktif di menu Profil Madrasah agar progres pengiriman nilai bisa dihitung.
                        </div>
                    <?php endif; ?>

                    <?php if (empty($progres_nilai_kelas_list)): ?>
                        <p class="text-muted text-center mb-0 py-2">
                            <i class="fas fa-inbox"></i> Belum ada kelas aktif untuk ditampilkan.
                        </p>
                    <?php else: ?>
                        <div class="row g-2 g-md-3 rmd-progress-grid">
                            <?php foreach ($progres_nilai_kelas_list as $pn_kelas): 
                                $p_pct = min(100, max(0, (float) $pn_kelas['persen']));
                                $pn_total = (int) $pn_kelas['total_materi'];
                                $pn_ok = (int) $pn_kelas['terkirim'];
                                ?>
                                <div class="col-6 col-md-6 col-xl-4">
                                    <div class="rmd-progress-tile">
                                        <div class="rmd-progress-top">
                                            <span class="rmd-progress-kelas"><?php echo htmlspecialchars($pn_kelas['nama_kelas']); ?></span>
                                            <span class="rmd-progress-pct"><?php echo (int) round((float) $pn_kelas['persen']); ?>%</span>
                                        </div>
                                        <div class="rmd-progress-bar">
                                            <span class="rmd-progress-fill" style="width: <?php echo $p_pct; ?>%;"></span>
                                        </div>
                                        <div class="rmd-progress-meta">
                                            <?php if ($pn_total > 0): ?>
                                                <span><i class="fas fa-check-circle"></i> <?php echo $pn_ok; ?> / <?php echo $pn_total; ?> materi</span>
                                            <?php else: ?>
                                                <span>Belum ada materi</span>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <div class="card mt-3 rmd-aktivitas-card">
                <div class="card-header" style="background-color: #2d5016; color: white;">
                    <h6 class="mb-0">
                        <i class="fas fa-history"></i> Aktivitas Pengguna (24 Jam Terakhir)
                        <span class="badge bg-light text-dark ms-2"><?php echo $total_aktivitas; ?></span>
                    </h6>
                </div>
                <div class="card-body" style="max-height: 500px; overflow-y: auto;">
                    <?php if (count($aktivitas_data) > 0): ?>
                        <div class="timeline-container">
                            <div class="timeline">
                                <?php foreach ($aktivitas_data as $index => $aktivitas): 
                                    // Gunakan selisih waktu dari database untuk perhitungan yang akurat
                                    try {
                                        // Set timezone untuk DateTime
                                        $timezone = new DateTimeZone('Asia/Jakarta');
                                        
                                        // Parse waktu dari database dengan timezone (gunakan 'waktu' bukan 'waktu_login')
                                        $waktu_aktivitas = new DateTime($aktivitas['waktu'] ?? $aktivitas['waktu_login'] ?? 'now', $timezone);
                                        
                                        // Gunakan selisih waktu dari database (dalam detik)
                                        // Jika tidak ada, hitung manual
                                        if (isset($aktivitas['selisih_detik']) && $aktivitas['selisih_detik'] !== null) {
                                            $selisih = (int)$aktivitas['selisih_detik'];
                                        } else {
                                            // Fallback: hitung manual
                                            $waktu_sekarang = new DateTime('now', $timezone);
                                            $selisih = $waktu_sekarang->getTimestamp() - $waktu_aktivitas->getTimestamp();
                                        }
                                        
                                        // Pastikan selisih tidak negatif
                                        if ($selisih < 0) {
                                            $selisih = 0;
                                        }
                                        
                                        $menit = floor($selisih / 60);
                                        $jam = floor($selisih / 3600);
                                        $hari = floor($selisih / 86400);
                                        
                                        // Format waktu relatif
                                        if ($selisih < 60) {
                                            $waktu_text = 'Baru saja';
                                        } elseif ($menit < 60) {
                                            $waktu_text = $menit . ' menit yang lalu';
                                        } elseif ($jam < 24) {
                                            $waktu_text = $jam . ' jam yang lalu';
                                        } elseif ($hari == 1) {
                                            $waktu_text = 'Kemarin';
                                        } else {
                                            $waktu_text = $hari . ' hari yang lalu';
                                        }
                                        
                                        // Format tanggal dan waktu lengkap
                                        $waktu_timestamp = $waktu_aktivitas->getTimestamp();
                                        $tanggal_waktu = $waktu_aktivitas->format('d/m/Y H:i:s');
                                        $hari_nama = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];
                                        $bulan_nama = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
                                        $hari_indonesia = $hari_nama[(int)$waktu_aktivitas->format('w')];
                                        $tanggal_lengkap = $hari_indonesia . ', ' . $waktu_aktivitas->format('d') . ' ' . $bulan_nama[(int)$waktu_aktivitas->format('n') - 1] . ' ' . $waktu_aktivitas->format('Y') . ' pukul ' . $waktu_aktivitas->format('H:i:s');
                                        
                                        // Icon dan warna berdasarkan jenis aktivitas
                                        $jenis_aktivitas = $aktivitas['jenis_aktivitas'] ?? 'login';
                                        $deskripsi = $aktivitas['deskripsi'] ?? '';
                                        $icon_map = [
                                            'login' => 'fa-right-to-bracket',
                                            'logout' => 'fa-sign-out-alt',
                                            'create' => 'fa-plus-circle',
                                            'read' => 'fa-eye',
                                            'update' => 'fa-edit',
                                            'delete' => 'fa-trash'
                                        ];
                                        $color_map = [
                                            'login' => 'success',
                                            'logout' => 'warning',
                                            'create' => 'primary',
                                            'read' => 'info',
                                            'update' => 'warning',
                                            'delete' => 'danger'
                                        ];
                                        $icon = $icon_map[$jenis_aktivitas] ?? 'fa-circle';
                                        $color = $color_map[$jenis_aktivitas] ?? 'secondary';
                                    } catch (Exception $e) {
                                        // Fallback jika parsing gagal
                                        $waktu_text = 'Waktu tidak valid';
                                        $tanggal_waktu = $aktivitas['waktu'] ?? $aktivitas['waktu_login'] ?? date('d/m/Y H:i:s');
                                        $tanggal_lengkap = $tanggal_waktu;
                                        $waktu_timestamp = time();
                                        $jenis_aktivitas = 'unknown';
                                        $deskripsi = '';
                                        $icon = 'fa-circle';
                                        $color = 'secondary';
                                    }
                                    
                                    $role_badge = [
                                        'proktor' => 'danger',
                                        'wali_kelas' => 'info',
                                        'guru' => 'success'
                                    ];
                                    $badge_color = $role_badge[$aktivitas['role']] ?? 'secondary';
                                    
                                    // Label jenis aktivitas
                                    $jenis_label = [
                                        'login' => 'Login',
                                        'logout' => 'Logout',
                                        'create' => 'Tambah Data',
                                        'read' => 'Lihat Data',
                                        'update' => 'Ubah Data',
                                        'delete' => 'Hapus Data'
                                    ];
                                    $label_jenis = $jenis_label[$jenis_aktivitas] ?? ucfirst($jenis_aktivitas);
                                ?>
                                    <div class="timeline-item">
                                        <div class="timeline-marker" style="background-color: var(--bs-<?php echo $color; ?>);">
                                            <i class="fas <?php echo $icon; ?>"></i>
                                        </div>
                                        <div class="timeline-content">
                                            <div class="d-flex justify-content-between align-items-start">
                                                <div class="flex-grow-1">
                                                    <h6 class="mb-1">
                                                        <?php echo htmlspecialchars($aktivitas['nama']); ?>
                                                        <span class="badge bg-<?php echo $badge_color; ?> ms-2">
                                                            <?php echo ucfirst(str_replace('_', ' ', $aktivitas['role'])); ?>
                                                        </span>
                                                        <span class="badge bg-<?php echo $color; ?> ms-2">
                                                            <i class="fas <?php echo $icon; ?>"></i> <?php echo $label_jenis; ?>
                                                        </span>
                                                    </h6>
                                                    <?php if (!empty($deskripsi)): ?>
                                                        <p class="mb-1" style="color: #495057; font-weight: 500;">
                                                            <?php echo htmlspecialchars($deskripsi); ?>
                                                        </p>
                                                    <?php endif; ?>
                                                    <p class="text-muted mb-1">
                                                        <i class="fas fa-clock"></i> <strong><?php echo $waktu_text; ?></strong>
                                                        <span class="ms-2 text-muted" style="font-size: 0.9em;">
                                                            (<?php echo $tanggal_lengkap; ?>)
                                                        </span>
                                                    </p>
                                                    <p class="text-muted mb-0" style="font-size: 0.85em;">
                                                        <i class="fas fa-globe"></i> IP: <?php echo htmlspecialchars($aktivitas['ip_address'] ?? 'unknown'); ?>
                                                        <span class="ms-3">
                                                            <i class="fas fa-calendar-alt"></i> <?php echo $tanggal_waktu; ?>
                                                        </span>
                                                    </p>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php else: ?>
                        <p class="text-muted text-center py-3">
                            <i class="fas fa-inbox"></i> Belum ada aktivitas pengguna dalam 24 jam terakhir.
                        </p>
                    <?php endif; ?>
                </div>
            </div>
            
        <?php elseif ($role == 'wali_kelas'): ?>
            <div class="row mb-4">
                <div class="col-md-4">
                    <div class="card">
                        <div class="card-body text-center">
                            <div class="position-relative d-inline-block">
                                <?php 
                                $foto_wali = $_SESSION['foto'] ?? '';
                                $nama_wali = $_SESSION['nama'] ?? 'User';
                                $inisial_wali = strtoupper(substr($nama_wali, 0, 1));
                                
                                // Cek apakah foto ada dan file exist
                                if (!empty($foto_wali) && file_exists('uploads/' . $foto_wali) && $foto_wali != 'default.png') {
                                    $foto_src = 'uploads/' . htmlspecialchars($foto_wali);
                                    $use_avatar = false;
                                } else {
                                    // Gunakan avatar dengan inisial
                                    $foto_src = 'data:image/svg+xml;base64,' . base64_encode('<svg width="150" height="150" xmlns="http://www.w3.org/2000/svg"><circle cx="75" cy="75" r="75" fill="#2d5016"/><text x="75" y="75" font-family="Arial, sans-serif" font-size="60" font-weight="bold" fill="white" text-anchor="middle" dominant-baseline="central">' . htmlspecialchars($inisial_wali) . '</text></svg>');
                                    $use_avatar = true;
                                }
                                ?>
                                <img src="<?php echo $foto_src; ?>" 
                                     alt="Foto" class="rounded-circle mb-3" width="150" height="150" 
                                     id="fotoProfilWaliKelas"
                                     style="object-fit: cover;" 
                                     onerror="<?php if (!$use_avatar): ?>this.onerror=null; this.src='data:image/svg+xml;base64,<?php echo base64_encode('<svg width="150" height="150" xmlns="http://www.w3.org/2000/svg"><circle cx="75" cy="75" r="75" fill="#2d5016"/><text x="75" y="75" font-family="Arial, sans-serif" font-size="60" font-weight="bold" fill="white" text-anchor="middle" dominant-baseline="central">' . htmlspecialchars($inisial_wali) . '</text></svg>'); ?>';<?php endif; ?>">
                                <?php if (!$use_avatar): ?>
                                <button type="button" class="btn btn-sm btn-primary position-absolute bottom-0 end-0 rounded-circle" 
                                        style="width: 40px; height: 40px; padding: 0; border: 2px solid white;"
                                        onclick="openEditFotoModal('wali_kelas')" title="Edit Foto">
                                    <i class="fas fa-camera"></i>
                                </button>
                                <?php else: ?>
                                <button type="button" class="btn btn-sm btn-primary position-absolute bottom-0 end-0 rounded-circle" 
                                        style="width: 40px; height: 40px; padding: 0; border: 2px solid white;"
                                        onclick="openEditFotoModal('wali_kelas')" title="Upload Foto">
                                    <i class="fas fa-camera"></i>
                                </button>
                                <?php endif; ?>
                            </div>
                            <h5><?php echo htmlspecialchars($nama_wali); ?></h5>
                            <p class="text-muted"><?php echo ucfirst(str_replace('_', ' ', $_SESSION['role'])); ?></p>
                            <?php if ($is_wali_kelas): ?>
                                <span class="badge bg-success">Wali Kelas Aktif</span>
                            <?php else: ?>
                                <span class="badge bg-secondary">Bukan Wali Kelas</span>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="card">
                        <div class="card-header" style="background-color: #2d5016; color: white;">
                            <h6 class="mb-0"><i class="fas fa-school"></i> Identitas Kelas</h6>
                        </div>
                        <div class="card-body">
                            <div class="mb-3">
                                <strong><i class="fas fa-user-graduate"></i> Jumlah Siswa:</strong><br>
                                <h4 class="mb-0 mt-1"><?php echo $total_siswa; ?></h4>
                            </div>
                            <div class="mb-0">
                                <strong><i class="fas fa-book"></i> Materi yang Diampu:</strong><br>
                                <h4 class="mb-0 mt-1"><?php echo !empty($materi_data) ? count($materi_data) : 0; ?></h4>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="card">
                        <div class="card-header" style="background-color: #2d5016; color: white;">
                            <h6 class="mb-0"><i class="fas fa-id-card"></i> Identitas Wali</h6>
                        </div>
                        <div class="card-body">
                            <div class="mb-2">
                                <strong><i class="fas fa-user"></i> Nama:</strong><br>
                                <span><?php echo htmlspecialchars($user_data['nama'] ?? $nama_wali); ?></span>
                            </div>
                            <div class="mb-2">
                                <strong><i class="fas fa-map-marker-alt"></i> Tempat Lahir:</strong><br>
                                <span><?php echo htmlspecialchars($user_data['tempat_lahir'] ?? '-'); ?></span>
                            </div>
                            <div class="mb-2">
                                <strong><i class="fas fa-calendar"></i> Tanggal Lahir:</strong><br>
                                <span><?php echo !empty($user_data['tanggal_lahir']) ? date('d/m/Y', strtotime($user_data['tanggal_lahir'])) : '-'; ?></span>
                            </div>
                            <div class="mb-0">
                                <strong><i class="fas fa-graduation-cap"></i> Pendidikan:</strong><br>
                                <span><?php echo htmlspecialchars($user_data['pendidikan'] ?? '-'); ?></span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            
            <div class="card">
                <div class="card-header bg-light">
                    <h6 class="mb-0">Materi yang Diampu</h6>
                </div>
                <div class="card-body">
                    <?php if (!empty($materi_data)): ?>
                        <div class="table-responsive">
                            <table class="table table-bordered">
                                <thead>
                                    <tr>
                                        <th>No</th>
                                        <th>Materi Mulok</th>
                                        <th>Status Nilai</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php 
                                    $no = 1;
                                    foreach ($materi_data as $materi): 
                                    ?>
                                        <tr>
                                            <td><?php echo $no++; ?></td>
                                            <td><?php echo htmlspecialchars($materi['nama_mulok']); ?></td>
                                            <td>
                                                <?php if ($materi['status_nilai'] == 'terkirim'): ?>
                                                    <span class="badge bg-success">Terkirim</span>
                                                <?php else: ?>
                                                    <span class="badge bg-danger">Belum</span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php else: ?>
                        <p class="text-muted">Belum ada materi yang diampu.</p>
                    <?php endif; ?>
                </div>
            </div>
            
        <?php elseif ($role == 'guru'): ?>
            <?php
            $guru_kelas_unik = [];
            $guru_total_terkirim = 0;
            foreach ($materi_data as $rmd_materi_row) {
                $guru_kelas_unik[(string) ($rmd_materi_row['nama_kelas'] ?? '')] = true;
                if (($rmd_materi_row['status_nilai'] ?? '') === 'terkirim') {
                    $guru_total_terkirim++;
                }
            }
            $guru_total_materi = count($materi_data);
            $guru_total_kelas = count($guru_kelas_unik);
            $guru_total_belum = max(0, $guru_total_materi - $guru_total_terkirim);
            ?>

            <div class="rmd-stats">
                <div class="rmd-stat rmd-stat--primary">
                    <span class="rmd-stat-ico"><i class="fas fa-book"></i></span>
                    <div class="rmd-stat-body">
                        <span class="rmd-stat-label">Materi Diampu</span>
                        <span class="rmd-stat-value"><?php echo $guru_total_materi; ?></span>
                    </div>
                </div>
                <div class="rmd-stat rmd-stat--info">
                    <span class="rmd-stat-ico"><i class="fas fa-school"></i></span>
                    <div class="rmd-stat-body">
                        <span class="rmd-stat-label">Kelas Diampu</span>
                        <span class="rmd-stat-value"><?php echo $guru_total_kelas; ?></span>
                    </div>
                </div>
                <div class="rmd-stat rmd-stat--success">
                    <span class="rmd-stat-ico"><i class="fas fa-check-circle"></i></span>
                    <div class="rmd-stat-body">
                        <span class="rmd-stat-label">Nilai Terkirim</span>
                        <span class="rmd-stat-value"><?php echo $guru_total_terkirim; ?></span>
                    </div>
                </div>
                <div class="rmd-stat rmd-stat--warning">
                    <span class="rmd-stat-ico"><i class="fas fa-clock"></i></span>
                    <div class="rmd-stat-body">
                        <span class="rmd-stat-label">Belum Dikirim</span>
                        <span class="rmd-stat-value"><?php echo $guru_total_belum; ?></span>
                    </div>
                </div>
            </div>

            <div class="card mt-3 rmd-info-card">
                <div class="card-header rmd-info-head">
                    <div class="rmd-info-head-main">
                        <span class="rmd-info-ico"><i class="fas fa-circle-info"></i></span>
                        <div>
                            <h6 class="rmd-info-title">Info RMD</h6>
                            <span class="rmd-info-sub">Rapor Mulok Digital v<?php echo htmlspecialchars(APP_VERSION); ?></span>
                        </div>
                    </div>
                </div>
                <div class="card-body rmd-info-body">
                    <div class="rmd-info-grid">
                        <div class="rmd-info-item">
                            <span class="rmd-info-item-label">Tahun Ajaran</span>
                            <span class="rmd-info-item-value"><?php echo htmlspecialchars($profil['tahun_ajaran_aktif'] ?? '-'); ?></span>
                        </div>
                        <div class="rmd-info-item">
                            <span class="rmd-info-item-label">Semester</span>
                            <span class="rmd-info-item-value"><?php echo htmlspecialchars($profil['semester_aktif'] ?? '-'); ?></span>
                        </div>
                        <div class="rmd-info-item">
                            <span class="rmd-info-item-label">Madrasah</span>
                            <span class="rmd-info-item-value"><?php echo htmlspecialchars($profil['nama_madrasah'] ?? '-'); ?></span>
                        </div>
                        <div class="rmd-info-item">
                            <span class="rmd-info-item-label">Status</span>
                            <span class="rmd-info-item-value"><span class="rmd-info-dot"></span> Aktif</span>
                        </div>
                    </div>

                    <div class="rmd-info-note">
                        <i class="fas fa-quote-left"></i>
                        <div class="info-aplikasi">
                            Isi nilai setiap materi, lalu kirim sebelum batas akhir penilaian semester agar rapor dapat dicetak tepat waktu.
                        </div>
                    </div>
                </div>
            </div>

            <div class="card mt-3 rmd-dash-menu-card">
                <div class="card-header rmd-progress-head">
                    <div class="rmd-info-head-main">
                        <span class="rmd-info-ico"><i class="fas fa-th-large"></i></span>
                        <div>
                            <h6 class="rmd-info-title">Menu Aplikasi</h6>
                            <span class="rmd-info-sub">Akses cepat fitur guru</span>
                        </div>
                    </div>
                </div>
                <div class="card-body">
                    <div class="rmd-dash-menu">
                        <a class="rmd-menu-tile" href="<?php echo $basePath; ?>index.php">
                            <span class="rmd-menu-ico"><i class="fas fa-home"></i></span>
                            <span class="rmd-menu-label">Dashboard</span>
                        </a>
                        <a class="rmd-menu-tile" href="<?php echo $basePath; ?>guru/materi-diampu.php">
                            <span class="rmd-menu-ico"><i class="fas fa-clipboard-check"></i></span>
                            <span class="rmd-menu-label">Nilai</span>
                        </a>
                        <?php
                        $guru_menu_seen = [];
                        foreach ($materi_data as $rmd_menu_materi):
                            $rmd_menu_id = (int) $rmd_menu_materi['id'];
                            if (isset($guru_menu_seen[$rmd_menu_id])) {
                                continue;
                            }
                            $guru_menu_seen[$rmd_menu_id] = true;
                            $rmd_menu_ok = ($rmd_menu_materi['status_nilai'] ?? '') === 'terkirim';
                        ?>
                        <a class="rmd-menu-tile" href="<?php echo $basePath; ?>guru/penilaian.php?materi_id=<?php echo $rmd_menu_id; ?>">
                            <span class="rmd-menu-dot <?php echo $rmd_menu_ok ? 'is-ok' : 'is-pending'; ?>" title="<?php echo $rmd_menu_ok ? 'Nilai sudah dikirim' : 'Nilai belum dikirim'; ?>"></span>
                            <span class="rmd-menu-ico"><i class="fas fa-book"></i></span>
                            <span class="rmd-menu-label"><?php echo htmlspecialchars($rmd_menu_materi['nama_mulok']); ?></span>
                        </a>
                        <?php endforeach; ?>
                        <a class="rmd-menu-tile" href="<?php echo $basePath; ?>profil.php">
                            <span class="rmd-menu-ico"><i class="fas fa-user-circle"></i></span>
                            <span class="rmd-menu-label">Profil</span>
                        </a>
                        <a class="rmd-menu-tile" href="#" onclick="logout(); return false;">
                            <span class="rmd-menu-ico"><i class="fas fa-sign-out-alt"></i></span>
                            <span class="rmd-menu-label">Logout</span>
                        </a>
                    </div>
                </div>
            </div>

            <div class="card mt-3 rmd-progress-card">
                <div class="card-header rmd-progress-head">
                    <div class="rmd-info-head-main">
                        <span class="rmd-info-ico"><i class="fas fa-chart-line"></i></span>
                        <div>
                            <h6 class="rmd-info-title">Nilai Per Materi</h6>
                            <span class="rmd-info-sub">Status pengiriman nilai yang Anda ampu</span>
                        </div>
                    </div>
                </div>
                <div class="card-body">
                    <?php if (!empty($materi_data)): ?>
                        <div class="rmd-nilai-list">
                            <?php foreach ($materi_data as $materi): 
                                $rmd_ok = ($materi['status_nilai'] ?? '') === 'terkirim';
                            ?>
                            <a class="rmd-nilai-row" href="<?php echo $basePath; ?>guru/penilaian.php?materi_id=<?php echo (int) $materi['id']; ?>">
                                <span class="rmd-nilai-ico<?php echo $rmd_ok ? '' : ' is-pending'; ?>">
                                    <i class="fas <?php echo $rmd_ok ? 'fa-check' : 'fa-pen'; ?>"></i>
                                </span>
                                <span class="rmd-nilai-body">
                                    <span class="rmd-nilai-name"><?php echo htmlspecialchars($materi['nama_mulok']); ?></span>
                                    <span class="rmd-nilai-sub">Kelas <?php echo htmlspecialchars($materi['nama_kelas']); ?></span>
                                </span>
                                <span class="rmd-nilai-badge<?php echo $rmd_ok ? '' : ' is-pending'; ?>"><?php echo $rmd_ok ? 'Terkirim' : 'Belum'; ?></span>
                                <i class="fas fa-chevron-right rmd-nilai-chev"></i>
                            </a>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <div class="alert alert-warning py-2 small mb-0" role="alert">
                            <i class="fas fa-info-circle"></i> Belum ada materi yang diampu pada semester aktif.
                        </div>
                    <?php endif; ?>

                    <a class="btn btn-primary w-100 mt-3" href="<?php echo $basePath; ?>guru/materi-diampu.php">
                        <i class="fas fa-tasks"></i> Lihat Semua Status Nilai
                    </a>
                </div>
            </div>
        <?php endif; ?>
    </div>
</div>

<style>
/* Style untuk card statistik dashboard */
.card.bg-primary .card-body h2,
.card.bg-success .card-body h2,
.card.bg-info .card-body h2,
.card.bg-warning .card-body h2 {
    font-size: 1.75rem;
}

.card.bg-primary .card-body h6,
.card.bg-success .card-body h6,
.card.bg-info .card-body h6,
.card.bg-warning .card-body h6 {
    font-size: 0.9rem;
}

.card.bg-primary .card-body i,
.card.bg-success .card-body i,
.card.bg-info .card-body i,
.card.bg-warning .card-body i {
    font-size: 2rem !important;
}

/* ---------- Sapaan dashboard (pattern islami) ---------- */
.rmd-greet {
    position: relative;
    overflow: hidden;
    border-radius: 18px;
    margin-bottom: 16px;
    background: linear-gradient(135deg, #1f3a0f 0%, #2d5016 55%, #3f6b23 100%);
    color: #ffffff;
    box-shadow: 0 6px 20px rgba(16, 24, 40, 0.18);
}

.rmd-greet-pattern {
    position: absolute;
    inset: 0;
    opacity: 0.16;
    background-image:
        radial-gradient(circle at 50% 0, #ffffff 0 2px, transparent 2px),
        linear-gradient(45deg, transparent 46%, #ffffff 46% 54%, transparent 54%),
        linear-gradient(-45deg, transparent 46%, #ffffff 46% 54%, transparent 54%);
    background-size: 46px 46px, 46px 46px, 46px 46px;
    background-position: 0 0, 0 0, 0 0;
    pointer-events: none;
}

.rmd-greet-body {
    position: relative;
    padding: 16px 18px 18px;
}

.rmd-greet-salam {
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 13px;
    font-weight: 600;
    letter-spacing: 0.01em;
    opacity: 0.95;
}

.rmd-greet-salam i {
    font-size: 14px;
    opacity: 0.9;
}

.rmd-greet-name {
    font-size: 20px;
    font-weight: 700;
    line-height: 1.3;
    margin-top: 0;
    overflow-wrap: anywhere;
}

.rmd-greet-meta {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    margin-top: 12px;
}

.rmd-greet-date,
.rmd-greet-time {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 6px 11px;
    border-radius: 999px;
    background: rgba(255, 255, 255, 0.16);
    font-size: 11.5px;
    font-weight: 600;
    line-height: 1.3;
}

.rmd-greet-time {
    font-variant-numeric: tabular-nums;
}

@media (max-width: 767.98px) {
    .rmd-greet {
        border-radius: 16px;
        margin-bottom: 12px;
    }

    .rmd-greet-body {
        padding: 14px 16px 16px;
    }

    .rmd-greet-salam {
        font-size: 12px;
    }

    .rmd-greet-name {
        font-size: 17px;
    }

    .rmd-greet-meta {
        gap: 6px;
        margin-top: 10px;
    }

    .rmd-greet-date,
    .rmd-greet-time {
        font-size: 10.5px;
        padding: 5px 9px;
    }
}

/* Dashboard proktor: grid statistik adaptif */
.rmd-stats {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 14px;
    margin-bottom: 20px;
}

.rmd-stat {
    display: flex;
    align-items: center;
    gap: 14px;
    padding: 16px 18px;
    border-radius: 16px;
    color: #fff;
    box-shadow: 0 4px 14px rgba(16, 24, 40, 0.12);
    min-width: 0;
}

.rmd-stat--primary {
    background: linear-gradient(135deg, #1d4ed8 0%, #3b82f6 100%);
}

.rmd-stat--success {
    background: linear-gradient(135deg, #2d5016 0%, #4a7c2a 100%);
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
    width: 46px;
    height: 46px;
    flex: 0 0 46px;
    border-radius: 14px;
    background: rgba(255, 255, 255, 0.2);
    font-size: 20px;
}

.rmd-stat-body {
    display: flex;
    flex-direction: column;
    min-width: 0;
}

.rmd-stat-label {
    font-size: 12px;
    font-weight: 600;
    opacity: 0.92;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.rmd-stat-value {
    font-size: 26px;
    font-weight: 700;
    line-height: 1.15;
}

@media (max-width: 767.98px) {
    .rmd-stats {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 10px;
        margin-bottom: 14px;
    }

    .rmd-stat {
        gap: 10px;
        padding: 12px;
        border-radius: 14px;
        align-items: flex-start;
        flex-direction: column;
    }

    .rmd-stat-ico {
        width: 34px;
        height: 34px;
        flex: 0 0 34px;
        border-radius: 10px;
        font-size: 15px;
    }

    .rmd-stat-label {
        font-size: 11px;
        white-space: normal;
        line-height: 1.2;
    }

    .rmd-stat-value {
        font-size: 22px;
    }
}

.timeline-container {
    position: relative;
    padding: 20px 0;
}

.timeline {
    position: relative;
    padding-left: 30px;
}

.timeline::before {
    content: '';
    position: absolute;
    left: 15px;
    top: 0;
    bottom: 0;
    width: 2px;
    background: linear-gradient(to bottom, #2d5016, #4a7c2a);
}

.timeline-item {
    position: relative;
    margin-bottom: 25px;
    padding-left: 40px;
    /* Disable animation untuk performa yang lebih baik */
    /* animation: fadeInUp 0.5s ease-out; */
}

.timeline-item:last-child {
    margin-bottom: 0;
}

@keyframes fadeInUp {
    from {
        opacity: 0;
        transform: translateY(20px);
    }
    to {
        opacity: 1;
        transform: translateY(0);
    }
}

.timeline-marker {
    position: absolute;
    left: -15px;
    top: 0;
    width: 32px;
    height: 32px;
    background: linear-gradient(135deg, #2d5016, #4a7c2a);
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    color: white;
    font-size: 12px;
    box-shadow: 0 2px 8px rgba(45, 80, 22, 0.3);
    z-index: 1;
}

.timeline-content {
    background: #f8f9fa;
    border-left: 3px solid #2d5016;
    padding: 12px;
    border-radius: 8px;
    transition: background-color 0.2s ease, transform 0.2s ease, box-shadow 0.2s ease;
    font-size: 13px;
}

.timeline-content h6 {
    font-size: 0.95rem;
}

.timeline-content p {
    font-size: 0.85rem;
    margin-bottom: 0.5rem;
}

.timeline-content:hover {
    background: #e9ecef;
    transform: translateX(5px);
    box-shadow: 0 2px 8px rgba(0,0,0,0.1);
}

.info-aplikasi {
    line-height: 1.6;
    color: #333;
    font-size: 13px;
}

.info-aplikasi p {
    font-size: 13px;
    margin-bottom: 0.75rem;
}

.info-aplikasi h1 {
    font-size: 1.5rem;
    font-weight: 700;
    margin-bottom: 1rem;
    color: #2d5016;
}

.info-aplikasi h2 {
    font-size: 1.25rem;
    font-weight: 600;
    margin-bottom: 0.875rem;
    color: #2d5016;
}

.info-aplikasi h3 {
    font-size: 1.1rem;
    font-weight: 600;
    margin-bottom: 0.75rem;
    color: #2d5016;
}

.info-aplikasi h4 {
    font-size: 1rem;
    font-weight: 600;
    margin-bottom: 0.625rem;
    color: #2d5016;
}

.info-aplikasi h5, .info-aplikasi h6 {
    font-size: 0.95rem;
    font-weight: 600;
    margin-bottom: 0.625rem;
}

.info-aplikasi ul, .info-aplikasi ol {
    font-size: 13px;
    margin-bottom: 0.75rem;
    padding-left: 1.5rem;
}

.info-aplikasi li {
    margin-bottom: 0.5rem;
}

.info-aplikasi strong, .info-aplikasi b {
    font-weight: 600;
    color: #2d5016;
}

.info-aplikasi a {
    color: #2d5016;
    text-decoration: underline;
}

.info-aplikasi a:hover {
    color: #4a7c2a;
}

/* Style untuk foto profil dengan tombol edit */
.position-relative.d-inline-block {
    position: relative;
    display: inline-block;
}

.position-relative.d-inline-block .btn {
    box-shadow: 0 2px 4px rgba(0,0,0,0.2);
    transition: transform 0.2s ease, box-shadow 0.2s ease;
}

.position-relative.d-inline-block .btn:hover {
    transform: scale(1.1);
    box-shadow: 0 4px 8px rgba(0,0,0,0.3);
}

#previewFoto {
    border: 3px solid #2d5016;
    box-shadow: 0 4px 8px rgba(0,0,0,0.1);
}
</style>

<!-- Modal Edit Foto -->
<div class="modal fade" id="modalEditFoto" tabindex="-1" aria-labelledby="modalEditFotoLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="modalEditFotoLabel"><i class="fas fa-camera"></i> Edit Foto Profil</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form id="formEditFoto" enctype="multipart/form-data">
                <div class="modal-body">
                    <div class="text-center mb-3">
                        <img id="previewFoto" src="" alt="Preview" class="rounded-circle" width="200" height="200" style="object-fit: cover; border: 3px solid #2d5016;">
                    </div>
                    <div class="mb-3">
                        <label for="fotoInput" class="form-label">Pilih Foto</label>
                        <input type="file" class="form-control" id="fotoInput" name="foto" accept="image/*" required>
                        <small class="text-muted">Format: JPG, PNG, GIF. Maksimal 2MB</small>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-primary">
                        <i class="fas fa-save"></i> Simpan Foto
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
function openEditFotoModal(role) {
    // Ambil foto saat ini
    var fotoElement = role === 'wali_kelas' ? document.getElementById('fotoProfilWaliKelas') : document.getElementById('fotoProfilGuru');
    var fotoSrc = fotoElement ? fotoElement.src : 'uploads/default.png';
    
    // Set preview foto
    document.getElementById('previewFoto').src = fotoSrc;
    
    // Reset form
    document.getElementById('formEditFoto').reset();
    document.getElementById('fotoInput').value = '';
    
    // Buka modal
    var modal = new bootstrap.Modal(document.getElementById('modalEditFoto'));
    modal.show();
    
    // Simpan role untuk digunakan saat submit
    document.getElementById('formEditFoto').setAttribute('data-role', role);
}

// Preview foto saat file dipilih (event delegation)
document.addEventListener('change', function(e) {
    if (e.target && e.target.id === 'fotoInput') {
        var file = e.target.files[0];
        if (file) {
            // Validasi ukuran file (max 2MB)
            if (file.size > 2 * 1024 * 1024) {
                Swal.fire({
                    icon: 'error',
                    title: 'Ukuran File Terlalu Besar',
                    text: 'Ukuran file maksimal 2MB',
                    confirmButtonColor: '#2d5016'
                });
                e.target.value = '';
                return;
            }
            
            // Validasi tipe file
            if (!file.type.match('image.*')) {
                Swal.fire({
                    icon: 'error',
                    title: 'Format File Tidak Valid',
                    text: 'Hanya file gambar yang diperbolehkan',
                    confirmButtonColor: '#2d5016'
                });
                e.target.value = '';
                return;
            }
            
            // Preview gambar
            var reader = new FileReader();
            reader.onload = function(e) {
                document.getElementById('previewFoto').src = e.target.result;
            };
            reader.readAsDataURL(file);
        }
    }
});

// Handle submit form
document.getElementById('formEditFoto').addEventListener('submit', function(e) {
    e.preventDefault();
    
    var form = this;
    var formData = new FormData(form);
    formData.append('action', 'upload_foto');
    
    // Tampilkan loading
    Swal.fire({
        title: 'Mengupload Foto...',
        text: 'Mohon tunggu',
        allowOutsideClick: false,
        didOpen: () => {
            Swal.showLoading();
        }
    });
    
    fetch('upload_foto.php', {
        method: 'POST',
        body: formData
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            Swal.fire({
                icon: 'success',
                title: 'Berhasil',
                text: 'Foto profil berhasil diupdate',
                confirmButtonColor: '#2d5016'
            }).then(() => {
                // Update foto di halaman
                var role = form.getAttribute('data-role');
                var fotoElement = role === 'wali_kelas' ? document.getElementById('fotoProfilWaliKelas') : document.getElementById('fotoProfilGuru');
                if (fotoElement) {
                    fotoElement.src = 'uploads/' + data.filename + '?t=' + new Date().getTime();
                }
                
                // Update session foto di navbar jika ada (hanya untuk non-admin)
                var navbarFoto = document.getElementById('userAvatarDropdown');
                if (navbarFoto && role !== 'proktor') {
                    navbarFoto.src = 'uploads/' + data.filename + '?t=' + new Date().getTime();
                    navbarFoto.onerror = null; // Reset error handler
                }
                
                // Tutup modal
                var modal = bootstrap.Modal.getInstance(document.getElementById('modalEditFoto'));
                modal.hide();
                
                // Reload halaman setelah 1 detik untuk memastikan semua foto terupdate
                setTimeout(() => {
                    window.location.reload();
                }, 1000);
            });
        } else {
            Swal.fire({
                icon: 'error',
                title: 'Gagal',
                text: data.message || 'Gagal mengupload foto',
                confirmButtonColor: '#2d5016'
            });
        }
    })
    .catch(error => {
        Swal.fire({
            icon: 'error',
            title: 'Error',
            text: 'Terjadi kesalahan saat mengupload foto',
            confirmButtonColor: '#2d5016'
        });
    });
});
</script>

<script>
// Auto close alert sukses di dashboard wali dan guru
$(document).ready(function() {
    // Cek apakah role adalah wali_kelas atau guru
    var role = '<?php echo $role; ?>';
    
    if (role === 'wali_kelas' || role === 'guru') {
        // Fungsi untuk auto close alert sukses
        function autoCloseSuccessAlert($alert) {
            setTimeout(function() {
                if ($alert.hasClass('alert-dismissible')) {
                    // Gunakan Bootstrap alert close method
                    if (typeof bootstrap !== 'undefined' && bootstrap.Alert) {
                        var bsAlert = new bootstrap.Alert($alert[0]);
                        bsAlert.close();
                    } else {
                        // Fallback: fade out dan remove
                        $alert.fadeOut(300, function() {
                            $(this).remove();
                        });
                    }
                } else {
                    // Fade out dan remove
                    $alert.fadeOut(300, function() {
                        $(this).remove();
                    });
                }
            }, 3000);
        }
        
        // Cari semua alert sukses yang sudah ada
        $('.alert-success').each(function() {
            autoCloseSuccessAlert($(this));
        });
        
        // Handle alert sukses yang muncul setelah halaman dimuat (menggunakan MutationObserver)
        if (typeof MutationObserver !== 'undefined') {
            var observer = new MutationObserver(function(mutations) {
                mutations.forEach(function(mutation) {
                    mutation.addedNodes.forEach(function(node) {
                        if (node.nodeType === 1) { // Element node
                            var $node = $(node);
                            if ($node.hasClass('alert-success')) {
                                autoCloseSuccessAlert($node);
                            }
                            // Juga cek child elements
                            $node.find('.alert-success').each(function() {
                                autoCloseSuccessAlert($(this));
                            });
                        }
                    });
                });
            });
            
            // Observe perubahan di body
            observer.observe(document.body, {
                childList: true,
                subtree: true
            });
        }
    }
});
</script>

<?php include 'includes/footer.php'; ?>

