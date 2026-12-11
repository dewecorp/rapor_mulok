<?php
// Start session hanya jika belum aktif
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once 'config/config.php';
require_once 'config/database.php';

// Jika sudah login, redirect ke dashboard
if (isLoggedIn()) {
    // Pastikan tidak ada output sebelum redirect
    if (ob_get_level() > 0) {
        ob_clean();
    }
    // Gunakan path absolut ke root untuk menghindari masalah redirect di subdirektori
    $path = getRelativePath();
    header('Location: ' . $path . 'index.php');
    exit();
}

$error = '';
$login_success = false;
$welcome_name = '';
$welcome_role = '';
$conn = getConnection();

// Ambil foto login, logo, nama sekolah, tahun ajaran dan semester dari pengaturan (handle jika tabel belum ada)
$foto_login = 'login-bg.jpg';
$logo_sekolah = 'logo.png';
$nama_sekolah = 'Nama Sekolah';
$tahun_ajaran = '';
$semester = '';
try {
    $query_profil = "SELECT foto_login, logo, nama_madrasah, tahun_ajaran_aktif, semester_aktif FROM profil_madrasah LIMIT 1";
    $result_profil = $conn->query($query_profil);
    if ($result_profil && $result_profil->num_rows > 0) {
        $profil = $result_profil->fetch_assoc();
        $foto_login = $profil['foto_login'] ?? 'login-bg.jpg';
        $logo_sekolah = $profil['logo'] ?? 'logo.png';
        $nama_sekolah = $profil['nama_madrasah'] ?? 'Nama Sekolah';
        $tahun_ajaran = $profil['tahun_ajaran_aktif'] ?? '';
        $semester = $profil['semester_aktif'] ?? '';
    }
} catch (Exception $e) {
    // Tabel belum ada, gunakan default
}

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    
    if (!empty($username) && !empty($password)) {
        try {
            // Debug mode - uncomment untuk debugging
            // error_log("Login attempt: username=$username");
            
            // Cek apakah kolom nuptk ada di tabel
            $check_nuptk = false;
            try {
                $check_query = $conn->query("SHOW COLUMNS FROM pengguna LIKE 'nuptk'");
                $check_nuptk = $check_query && $check_query->num_rows > 0;
            } catch (Exception $e) {
                $check_nuptk = false;
            }
            
            // Query login: Admin/Proktor hanya menggunakan username, Guru/Wali Kelas menggunakan NUPTK atau username
            if ($check_nuptk) {
                // Jika kolom nuptk ada, cek berdasarkan role
                // Proktor hanya bisa login dengan username
                // Guru dan wali_kelas bisa login dengan NUPTK atau username
                $query = "SELECT * FROM pengguna WHERE username = ? OR (role IN ('guru', 'wali_kelas') AND nuptk = ?)";
                $stmt = $conn->prepare($query);
                
                if (!$stmt) {
                    $error = 'Error prepare query: ' . $conn->error;
                    error_log("Login error: " . $conn->error);
                } else {
                    $stmt->bind_param("ss", $username, $username);
                    $stmt->execute();
                    $result = $stmt->get_result();
                }
            } else {
                // Jika kolom nuptk belum ada, gunakan username saja
                $query = "SELECT * FROM pengguna WHERE username = ?";
                $stmt = $conn->prepare($query);
                
                if (!$stmt) {
                    $error = 'Error prepare query: ' . $conn->error;
                    error_log("Login error: " . $conn->error);
                } else {
                    $stmt->bind_param("s", $username);
                    $stmt->execute();
                    $result = $stmt->get_result();
                }
            }
            
            // Verifikasi hasil query
            if ($result && $result->num_rows > 0) {
                $user = $result->fetch_assoc();
                
                // Validasi: Jika user adalah proktor, pastikan login menggunakan username
                if ($user['role'] == 'proktor' && $check_nuptk) {
                    // Proktor harus login dengan username, bukan NUPTK
                    if ($user['username'] != $username) {
                        $error = 'Admin/Proktor hanya bisa login menggunakan Username!';
                        $user = null;
                    }
                }
                
                if ($user) {
                    // Verifikasi password
                    if (password_verify($password, $user['password'])) {
                        // Set session
                        $_SESSION['user_id'] = $user['id'];
                        $_SESSION['username'] = $user['username'];
                        $_SESSION['nama'] = $user['nama'];
                        $_SESSION['role'] = $user['role'];
                        $_SESSION['foto'] = $user['foto'] ?? 'default.png';
                        
                        
                        // Catat aktivitas login menggunakan fungsi helper
                        logAktivitas('login', 'User berhasil login ke sistem');
                        
                        // Set variable untuk trigger alert sukses di frontend
                        $login_success = true;
                        $welcome_name = $user['nama'];
                        $welcome_role = $user['role'];
                    } else {
                        // Cek apakah password menggunakan hash lama (md5 atau plain)
                        if ($user['password'] === md5($password) || $user['password'] === $password) {
                            // Update ke password_hash yang baru
                            $new_hash = password_hash($password, PASSWORD_DEFAULT);
                            $update_stmt = $conn->prepare("UPDATE pengguna SET password = ? WHERE id = ?");
                            $update_stmt->bind_param("si", $new_hash, $user['id']);
                            $update_stmt->execute();
                            
                            // Set session setelah update password
                            $_SESSION['user_id'] = $user['id'];
                            $_SESSION['username'] = $user['username'];
                            $_SESSION['nama'] = $user['nama'];
                            $_SESSION['role'] = $user['role'];
                            $_SESSION['foto'] = $user['foto'] ?? 'default.png';
                            
                            // Catat aktivitas login menggunakan fungsi helper
                            logAktivitas('login', 'User berhasil login ke sistem');
                            
                            // Set variable untuk trigger alert sukses di frontend
                            $login_success = true;
                            $welcome_name = $user['nama'];
                            $welcome_role = $user['role'];
                        } else {
                            $error = 'Password salah! Silakan <a href="reset_admin.php" style="color: #2d5016; text-decoration: underline; font-weight: bold;">Reset Password Disini</a>';
                        }
                    }
                } else {
                    if (empty($error)) {
                        $error = 'Username/NUPTK tidak ditemukan! Pastikan database sudah diimport dengan benar.';
                    }
                }
            } else {
                if (empty($error)) {
                    $error = 'Username/NUPTK tidak ditemukan! Pastikan database sudah diimport dengan benar.';
                }
            }
        } catch (Exception $e) {
            $error = 'Error: ' . $e->getMessage();
            error_log("Login exception: " . $e->getMessage());
        }
    } else {
        $error = 'Username dan password harus diisi!';
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login - <?php echo APP_NAME; ?></title>
    
    <!-- Favicon menggunakan logo sekolah -->
    <?php if (!empty($logo_sekolah)): ?>
        <link rel="icon" type="image/png" href="uploads/<?php echo htmlspecialchars($logo_sekolah); ?>">
        <link rel="shortcut icon" type="image/png" href="uploads/<?php echo htmlspecialchars($logo_sekolah); ?>">
        <link rel="apple-touch-icon" href="uploads/<?php echo htmlspecialchars($logo_sekolah); ?>">
    <?php else: ?>
        <link rel="icon" type="image/png" href="uploads/logo.png">
        <link rel="shortcut icon" type="image/png" href="uploads/logo.png">
    <?php endif; ?>
    
    <!-- Bootstrap CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- Font Awesome -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <!-- SweetAlert2 -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css">
    
    <style>
        :root {
            --hijau-kemenag: #2d5016;
            --hijau-kemenag-light: #4a7c2a;
        }
        
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background: linear-gradient(135deg, var(--hijau-kemenag) 0%, var(--hijau-kemenag-light) 100%);
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 13px;
            margin: 0;
            padding: 20px;
        }
        
        body > .container {
            width: 100%;
            max-width: 1000px;
            margin: 0 !important;
            padding: 0 !important;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        
        body > .container > .row {
            margin: 0;
            width: 100%;
        }
        
        @media (max-width: 768px) {
            body {
                padding: 10px;
            }
            
            .login-container {
                max-width: 100%;
            }
        }
        
        /* Font size untuk form login */
        h1, h2, h3, h4, h5, h6 {
            font-size: inherit;
        }
        
        h2 { font-size: 1.5rem; }
        p { font-size: 13px; }
        label { font-size: 13px; font-weight: 500; }
        input, select, textarea, button {
            font-size: 13px !important;
        }
        
        .login-container {
            background: white;
            border-radius: 15px;
            box-shadow: 0 10px 40px rgba(0,0,0,0.2);
            overflow: hidden;
            max-width: 1000px;
            width: 100%;
            margin: 0 auto;
        }
        
        .login-image {
            background: linear-gradient(135deg, var(--hijau-kemenag) 0%, var(--hijau-kemenag-light) 100%);
            padding: 0;
            display: flex;
            align-items: center;
            justify-content: center;
            min-height: 400px;
        }
        
        .login-image img {
            width: 100%;
            height: 100%;
            object-fit: cover;
        }
        
        .login-form {
            padding: 30px;
            display: flex;
            flex-direction: column;
            justify-content: center;
        }
        
        .login-logo {
            text-align: center;
            margin-bottom: 20px;
        }
        
        .login-logo .logo-sekolah {
            height: 70px;
            margin-bottom: 10px;
            display: block;
            margin-left: auto;
            margin-right: auto;
        }
        
        .login-logo img {
            height: 60px;
            margin-bottom: 10px;
        }
        
        .login-logo h2 {
            color: var(--hijau-kemenag);
            font-weight: bold;
            margin: 0;
            font-size: 1.5rem;
        }
        
        .login-logo p {
            color: #666;
            margin: 5px 0 0 0;
            font-size: 13px;
        }
        
        .login-logo .school-info {
            margin-top: 10px;
            padding-top: 10px;
            border-top: 1px solid #e0e0e0;
        }
        
        .login-logo .school-name {
            color: var(--hijau-kemenag);
            font-size: 15px;
            font-weight: 600;
            margin: 5px 0;
        }
        
        .login-logo .academic-info {
            color: #666;
            font-size: 12px;
            margin: 3px 0;
            font-weight: 500;
        }
        
        .form-control {
            border-radius: 8px;
            padding: 8px 12px;
            border: 1px solid #ddd;
            font-size: 13px;
        }
        
        .form-control:focus {
            border-color: var(--hijau-kemenag);
            box-shadow: 0 0 0 0.2rem rgba(45, 80, 22, 0.25);
        }
        
        .btn-login {
            background: linear-gradient(135deg, var(--hijau-kemenag) 0%, var(--hijau-kemenag-light) 100%);
            border: none;
            border-radius: 8px;
            padding: 10px;
            color: white;
            font-weight: 600;
            font-size: 13px;
            width: 100%;
            transition: transform 0.2s;
        }
        
        .btn-login:hover {
            transform: translateY(-2px);
            box-shadow: 0 5px 15px rgba(45, 80, 22, 0.3);
        }
        
        /* Username & Password: satu wrapper, ikon di dalam field */
        .rmd-pass {
            position: relative;
            display: block;
            width: 100%;
            background: #ffffff;
            border: 1px solid #ddd;
            border-radius: 8px;
            overflow: hidden;
            transition: border-color 0.15s ease, box-shadow 0.15s ease;
        }

        .rmd-pass:focus-within {
            border-color: var(--hijau-kemenag);
            box-shadow: 0 0 0 0.2rem rgba(45, 80, 22, 0.18);
        }

        .rmd-pass .rmd-pass-input,
        .rmd-pass .rmd-pass-input:focus {
            width: 100%;
            background: transparent;
            border: 0;
            border-radius: 0;
            box-shadow: none;
            padding: 8px 46px 8px 40px;
            font-size: 13px;
        }

        .rmd-pass .rmd-pass-icon {
            position: absolute;
            top: 50%;
            left: 13px;
            transform: translateY(-50%);
            color: #98a2b3;
            font-size: 13px;
            pointer-events: none;
        }

        .rmd-pass .rmd-pass-toggle {
            position: absolute;
            top: 50%;
            right: 5px;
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
            color: #98a2b3;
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

        .rmd-pass .rmd-pass-input::-ms-reveal,
        .rmd-pass .rmd-pass-input::-ms-clear {
            display: none;
        }

        /* ============================================================
           LOGIN MOBILE: tanpa box, pattern islami, form langsung
           ============================================================ */
        .login-pattern {
            display: none;
        }

        @media (max-width: 767.98px) {
            body {
                padding: 0;
                align-items: stretch;
                background: #1f3a0f;
                position: relative;
                overflow-x: hidden;
            }

            /* Pattern islami geometris */
            .login-pattern {
                display: block;
                position: fixed;
                inset: 0;
                pointer-events: none;
                z-index: 0;
                background:
                    radial-gradient(circle at 12% 4%, rgba(74, 124, 42, 0.55) 0%, transparent 45%),
                    radial-gradient(circle at 88% 96%, rgba(45, 80, 22, 0.75) 0%, transparent 50%),
                    linear-gradient(135deg, #16290b 0%, #2d5016 55%, #24430f 100%);
            }

            .login-pattern::before {
                content: '';
                position: absolute;
                inset: 0;
                opacity: 0.22;
                background-image:
                    repeating-linear-gradient(45deg, #ffffff17 0 1px, transparent 1px 28px),
                    repeating-linear-gradient(-45deg, #ffffff17 0 1px, transparent 1px 28px);
            }

            .login-pattern::after {
                content: '';
                position: absolute;
                inset: 0;
                opacity: 0.14;
                background-image: radial-gradient(circle, #ffffff 0 1.6px, transparent 1.6px);
                background-size: 40px 40px;
                background-position: 0 0;
            }

            body > .container {
                position: relative;
                z-index: 1;
                display: block;
                max-width: none;
                padding: 0 !important;
            }

            .login-container {
                background: transparent;
                box-shadow: none;
                border-radius: 0;
                overflow: visible;
                max-width: none;
                min-height: 100vh;
                min-height: 100dvh;
                display: flex;
                flex-direction: column;
            }

            .login-container > .row {
                display: flex;
                flex-direction: column;
                flex: 1;
            }

            .login-image {
                display: none !important;
            }

            .login-form {
                padding: calc(28px + env(safe-area-inset-top, 0px)) 22px calc(28px + env(safe-area-inset-bottom, 0px));
                justify-content: flex-start;
                flex: 1;
                color: #fff;
            }

            .login-logo {
                margin-bottom: 22px;
            }

            .login-logo .logo-sekolah {
                height: 78px;
                margin-bottom: 14px;
                filter: drop-shadow(0 6px 14px rgba(0, 0, 0, 0.35));
            }

            .login-logo h2 {
                color: #ffffff;
                font-size: 1.75rem;
                letter-spacing: 0.04em;
            }

            .login-logo p {
                color: rgba(255, 255, 255, 0.82);
                font-size: 13px;
                margin-top: 4px;
            }

            .login-logo .school-info {
                margin-top: 14px;
                padding-top: 12px;
                border-top: 1px solid rgba(255, 255, 255, 0.18);
            }

            .login-logo .school-name {
                color: #ffffff;
                font-size: 14.5px;
                font-weight: 600;
            }

            .login-logo .academic-info {
                color: rgba(255, 255, 255, 0.72);
                font-size: 12px;
            }

            .login-form form {
                margin-top: 6px;
            }

            .login-form .form-label {
                color: rgba(255, 255, 255, 0.92);
                font-size: 13px;
                font-weight: 600;
                margin-bottom: 6px;
            }

            .login-form .rmd-pass {
                background: rgba(255, 255, 255, 0.12);
                border: 1px solid rgba(255, 255, 255, 0.26);
                border-radius: 12px;
                overflow: hidden;
                backdrop-filter: blur(6px);
            }

            .login-form .rmd-pass .rmd-pass-icon {
                color: rgba(255, 255, 255, 0.8);
                left: 14px;
            }

            .login-form .rmd-pass .rmd-pass-toggle {
                right: 4px;
                color: rgba(255, 255, 255, 0.8);
            }

            .login-form .rmd-pass .rmd-pass-toggle:hover,
            .login-form .rmd-pass .rmd-pass-toggle:focus-visible {
                background: rgba(255, 255, 255, 0.16);
                color: #ffffff;
            }

            .login-form .form-control,
            .login-form .rmd-pass-input {
                background: transparent;
                border: 0;
                color: #ffffff;
                padding: 12px 14px 12px 10px;
                font-size: 15px !important;
            }

            .login-form .rmd-pass .rmd-pass-input {
                padding-right: 46px;
            }

            .login-form .rmd-pass .rmd-pass-input--icon {
                padding-left: 42px;
            }

            .login-form .form-control::placeholder {
                color: rgba(255, 255, 255, 0.55);
            }

            .login-form .form-control:focus {
                background: transparent;
                border: 0;
                box-shadow: none;
                color: #ffffff;
            }

            .login-form .rmd-pass:focus-within {
                border-color: #ffffff;
                box-shadow: 0 0 0 3px rgba(255, 255, 255, 0.18);
            }

            .btn-login {
                border-radius: 12px;
                padding: 13px;
                font-size: 14.5px !important;
                background: #ffffff;
                color: var(--hijau-kemenag);
                box-shadow: 0 8px 20px rgba(0, 0, 0, 0.25);
            }

            .btn-login:hover {
                transform: none;
                background: #f2f6ed;
                color: var(--hijau-kemenag);
            }
        }
    </style>
</head>
<body>
    <div class="login-pattern" aria-hidden="true"></div>
    <div class="container">
        <div class="login-container">
            <div class="row g-0">
                <div class="col-md-6 login-image">
                    <img src="uploads/<?php echo htmlspecialchars($foto_login); ?>" alt="Login Image" onerror="this.onerror=null; this.style.display='none';">
                </div>
                <div class="col-md-6 login-form">
                    <div class="login-logo">
                        <img src="uploads/<?php echo htmlspecialchars($logo_sekolah); ?>" alt="Logo Sekolah" class="logo-sekolah" onerror="this.onerror=null; this.style.display='none';">
                        <h2><?php echo APP_SHORT; ?></h2>
                        <p><?php echo APP_NAME; ?></p>
                        <div class="school-info">
                            <div class="school-name"><?php echo htmlspecialchars($nama_sekolah); ?></div>
                            <?php if (!empty($tahun_ajaran) || !empty($semester)): ?>
                                <div class="academic-info">
                                    <?php echo htmlspecialchars($tahun_ajaran); ?><?php echo !empty($tahun_ajaran) && !empty($semester) ? ' / ' : ''; ?><?php echo !empty($semester) ? 'Semester ' . htmlspecialchars($semester) : ''; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                    
                    
                    
                    <form method="POST" action="">
                        <div class="mb-3">
                            <label for="username" class="form-label">Username / NUPTK</label>
                            <div class="rmd-pass">
                                <span class="rmd-pass-icon"><i class="fas fa-user"></i></span>
                                <input type="text" class="form-control rmd-pass-input rmd-pass-input--icon" id="username" name="username" placeholder="Masukkan username atau NUPTK" required>
                            </div>
                        </div>
                        
                        <div class="mb-4">
                            <label for="password" class="form-label">Password</label>
                            <div class="rmd-pass">
                                <span class="rmd-pass-icon"><i class="fas fa-lock"></i></span>
                                <input type="password" class="form-control rmd-pass-input rmd-pass-input--icon" id="password" name="password" placeholder="Masukkan password" required>
                                <button class="rmd-pass-toggle" type="button" onclick="rmdTogglePass(this)" aria-label="Tampilkan password">
                                    <i class="fas fa-eye"></i>
                                </button>
                            </div>
                        </div>
                        
                        <button type="submit" class="btn btn-login">
                            <i class="fas fa-right-to-bracket"></i> Masuk
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>
    
    <!-- Bootstrap JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <!-- jQuery -->
    <script src="https://code.jquery.com/jquery-3.7.0.min.js"></script>
    <!-- SweetAlert2 -->
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    
    <script>
        function rmdTogglePass(btn) {
            var wrap = btn.closest('.rmd-pass');
            var input = wrap ? wrap.querySelector('input') : null;
            if (!input) return;
            var icon = btn.querySelector('i');
            var show = input.type === 'password';
            input.type = show ? 'text' : 'password';
            if (icon) {
                icon.classList.toggle('fa-eye', !show);
                icon.classList.toggle('fa-eye-slash', show);
            }
            btn.setAttribute('aria-label', show ? 'Sembunyikan password' : 'Tampilkan password');
        }

        <?php if ($login_success): ?>
        Swal.fire({
            icon: 'success',
            title: 'Login Berhasil!',
            html: 'Selamat datang kembali, <b><?php echo addslashes($welcome_name); ?></b><br><span class="badge bg-success" style="margin-top: 5px; background-color: #2d5016 !important;"><?php echo ucfirst(str_replace("_", " ", $welcome_role)); ?></span>',
            confirmButtonColor: '#2d5016',
            timer: 1500,
            timerProgressBar: true,
            showConfirmButton: false,
            allowOutsideClick: false,
            allowEscapeKey: false,
            didOpen: () => {
                Swal.showLoading();
            }
        }).then((result) => {
            window.location.href = 'index.php';
        });
        <?php endif; ?>

        <?php if ($error): ?>
        Swal.fire({
            icon: 'error',
            title: 'Login Gagal',
            html: '<?php echo addslashes($error); ?>',
            confirmButtonColor: '#2d5016',
            timer: 5000,
            timerProgressBar: true,
            showConfirmButton: true
        });
        <?php endif; ?>
    </script>
</body>
</html>
