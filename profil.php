<?php
require_once 'config/config.php';
require_once 'config/database.php';
requireLogin();

$conn = getConnection();
$user_id = (int) $_SESSION['user_id'];
$success = '';
$error = '';

// Ambil data user
$stmt = $conn->prepare("SELECT id, nama, username, role, nuptk, jenis_kelamin, tempat_lahir, tanggal_lahir, pendidikan, foto FROM pengguna WHERE id = ? LIMIT 1");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$data_user = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$data_user) {
    header('Location: logout.php');
    exit();
}

// Ganti password
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'ganti_password') {
    $lama = $_POST['password_lama'] ?? '';
    $baru = $_POST['password_baru'] ?? '';
    $ulang = $_POST['password_ulang'] ?? '';

    if ($lama === '' || $baru === '' || $ulang === '') {
        $error = 'Semua kolom password wajib diisi.';
    } elseif ($baru !== $ulang) {
        $error = 'Konfirmasi password baru tidak sama.';
    } elseif (mb_strlen($baru) < 6) {
        $error = 'Password baru minimal 6 karakter.';
    } else {
        $stmt = $conn->prepare("SELECT password FROM pengguna WHERE id = ? LIMIT 1");
        $stmt->bind_param("i", $user_id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        $hash = $row['password'] ?? '';
        $valid = false;
        if ($hash !== '' && password_verify($lama, $hash)) {
            $valid = true;
        } elseif ($hash !== '' && ($hash === md5($lama) || $hash === $lama)) {
            $valid = true;
        }

        if (!$valid) {
            $error = 'Password lama salah.';
        } else {
            $new_hash = password_hash($baru, PASSWORD_DEFAULT);
            $stmt = $conn->prepare("UPDATE pengguna SET password = ? WHERE id = ?");
            $stmt->bind_param("si", $new_hash, $user_id);
            if ($stmt->execute()) {
                $success = 'Password berhasil diubah.';
                if (function_exists('logAktivitas')) {
                    logAktivitas('update_profil', 'User mengubah password');
                }
            } else {
                $error = 'Gagal menyimpan password baru.';
            }
            $stmt->close();
        }
    }
}

$role_label = ucfirst(str_replace('_', ' ', $data_user['role'] ?? ''));
$inisial = strtoupper(mb_substr($data_user['nama'] ?: 'U', 0, 1));

$page_title = 'Profil Saya';

include 'includes/header.php';
?>

<div class="card">
    <div class="card-header">
        <h5 class="mb-0"><i class="fas fa-user-circle"></i> Profil Saya</h5>
    </div>
    <div class="card-body">
        <?php if ($success): ?>
            <div class="alert alert-success py-2 mb-3"><i class="fas fa-check-circle"></i> <?php echo htmlspecialchars($success); ?></div>
        <?php endif; ?>
        <?php if ($error): ?>
            <div class="alert alert-danger py-2 mb-3"><i class="fas fa-exclamation-circle"></i> <?php echo htmlspecialchars($error); ?></div>
        <?php endif; ?>

        <div class="rmd-profile-head">
            <div class="rmd-profile-avatar">
                <?php
                $foto = $data_user['foto'] ?? '';
                if ($foto !== '' && $foto !== 'default.png' && file_exists(__DIR__ . '/uploads/' . $foto)) {
                    echo '<img src="' . htmlspecialchars($basePath . 'uploads/' . $foto) . '" alt="Foto">';
                } else {
                    echo '<span>' . htmlspecialchars($inisial) . '</span>';
                }
                ?>
            </div>
            <div class="rmd-profile-id">
                <div class="rmd-profile-name"><?php echo htmlspecialchars($data_user['nama']); ?></div>
                <span class="rmd-profile-role"><?php echo htmlspecialchars($role_label); ?></span>
            </div>
        </div>

        <div class="rmd-profile-grid">
            <div class="rmd-profile-item">
                <span class="rmd-profile-label">Username</span>
                <span class="rmd-profile-value"><?php echo htmlspecialchars($data_user['username'] ?? '-'); ?></span>
            </div>
            <div class="rmd-profile-item">
                <span class="rmd-profile-label">NUPTK</span>
                <span class="rmd-profile-value"><?php echo htmlspecialchars($data_user['nuptk'] ?: '-'); ?></span>
            </div>
            <div class="rmd-profile-item">
                <span class="rmd-profile-label">Jenis Kelamin</span>
                <span class="rmd-profile-value"><?php echo ($data_user['jenis_kelamin'] === 'P') ? 'Perempuan' : (($data_user['jenis_kelamin'] === 'L') ? 'Laki-laki' : '-'); ?></span>
            </div>
            <div class="rmd-profile-item">
                <span class="rmd-profile-label">Pendidikan</span>
                <span class="rmd-profile-value"><?php echo htmlspecialchars($data_user['pendidikan'] ?: '-'); ?></span>
            </div>
            <div class="rmd-profile-item">
                <span class="rmd-profile-label">Tempat Lahir</span>
                <span class="rmd-profile-value"><?php echo htmlspecialchars($data_user['tempat_lahir'] ?: '-'); ?></span>
            </div>
            <div class="rmd-profile-item">
                <span class="rmd-profile-label">Tanggal Lahir</span>
                <span class="rmd-profile-value"><?php echo !empty($data_user['tanggal_lahir']) ? date('d/m/Y', strtotime($data_user['tanggal_lahir'])) : '-'; ?></span>
            </div>
        </div>
    </div>
</div>

<div class="card mt-3">
    <div class="card-header">
        <h5 class="mb-0"><i class="fas fa-key"></i> Ubah Password</h5>
    </div>
    <div class="card-body">
        <form method="POST" action="">
            <input type="hidden" name="action" value="ganti_password">

            <div class="mb-3">
                <label class="form-label">Password Lama <span class="text-danger">*</span></label>
                <div class="rmd-pass">
                    <input type="password" class="form-control rmd-pass-input" name="password_lama" autocomplete="current-password" required>
                    <button class="rmd-pass-toggle" type="button" onclick="rmdTogglePass(this)" aria-label="Tampilkan password">
                        <i class="fas fa-eye"></i>
                    </button>
                </div>
            </div>
            <div class="mb-3">
                <label class="form-label">Password Baru <span class="text-danger">*</span></label>
                <div class="rmd-pass">
                    <input type="password" class="form-control rmd-pass-input" name="password_baru" autocomplete="new-password" minlength="6" required>
                    <button class="rmd-pass-toggle" type="button" onclick="rmdTogglePass(this)" aria-label="Tampilkan password">
                        <i class="fas fa-eye"></i>
                    </button>
                </div>
                <small class="text-muted">Minimal 6 karakter</small>
            </div>
            <div class="mb-4">
                <label class="form-label">Ulangi Password Baru <span class="text-danger">*</span></label>
                <div class="rmd-pass">
                    <input type="password" class="form-control rmd-pass-input" name="password_ulang" autocomplete="new-password" minlength="6" required>
                    <button class="rmd-pass-toggle" type="button" onclick="rmdTogglePass(this)" aria-label="Tampilkan password">
                        <i class="fas fa-eye"></i>
                    </button>
                </div>
            </div>

            <button type="submit" class="btn btn-primary">
                <i class="fas fa-save"></i> Simpan Password
            </button>
        </form>
    </div>
</div>

<style>
.rmd-profile-head {
    display: flex;
    align-items: center;
    gap: 14px;
    padding: 14px;
    border-radius: 16px;
    background: linear-gradient(135deg, #1f3a0f 0%, #2d5016 55%, #3f6b23 100%);
    color: #fff;
    margin-bottom: 14px;
}

.rmd-profile-avatar {
    width: 58px;
    height: 58px;
    flex: 0 0 58px;
    border-radius: 50%;
    background: rgba(255, 255, 255, 0.2);
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 24px;
    font-weight: 700;
    overflow: hidden;
}

.rmd-profile-avatar img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}

.rmd-profile-name {
    font-size: 17px;
    font-weight: 700;
    line-height: 1.25;
}

.rmd-profile-role {
    display: inline-block;
    margin-top: 4px;
    padding: 3px 10px;
    border-radius: 999px;
    background: rgba(255, 255, 255, 0.2);
    font-size: 11px;
    font-weight: 600;
}

.rmd-profile-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 8px;
}

.rmd-profile-item {
    display: flex;
    flex-direction: column;
    gap: 3px;
    padding: 9px 11px;
    border-radius: 10px;
    background: #f6faf1;
    border: 1px solid #e6efe0;
    min-width: 0;
}

.rmd-profile-label {
    font-size: 10.5px;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.03em;
    color: #7a8a6b;
}

.rmd-profile-value {
    font-size: 12.5px;
    font-weight: 700;
    color: #1a3009;
    overflow-wrap: anywhere;
}

@media (max-width: 575.98px) {
    .rmd-profile-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 6px;
    }

    .rmd-profile-item {
        padding: 8px 9px;
    }

    .rmd-profile-value {
        font-size: 11.5px;
    }
}
</style>

<?php include 'includes/footer.php'; ?>
