<?php
session_start();
require_once 'config/koneksi.php';
/** @var mysqli $conn */

if (isset($_SESSION['user_id'])) {
    header("Location: beranda.php");
    exit;
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $name             = trim($_POST['name'] ?? '');
    $username         = trim($_POST['username'] ?? '');
    $email            = trim($_POST['email'] ?? '');
    $password         = $_POST['password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';

    if (empty($name) || empty($username) || empty($email) || empty($password)) {
        $error = "Semua kolom wajib diisi.";
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = "Format email tidak valid.";
    } elseif (strlen($password) < 6) {
        $error = "Password minimal terdiri dari 6 karakter.";
    } elseif ($password !== $confirm_password) {
        $error = "Konfirmasi password tidak cocok.";
    } else {
        // Cek apakah username atau email sudah terdaftar
        $cek = mysqli_prepare($conn, "SELECT user_id FROM users WHERE email = ? OR username = ? LIMIT 1");
        mysqli_stmt_bind_param($cek, "ss", $email, $username);
        mysqli_stmt_execute($cek);
        mysqli_stmt_store_result($cek);

        if (mysqli_stmt_num_rows($cek) > 0) {
            $error = "Email atau Username sudah digunakan. Silakan pilih yang lain.";
        } else {
            // NFR-07: Hashing password menggunakan Bcrypt
            $password_hash = password_hash($password, PASSWORD_BCRYPT);
            $role = 'viewer';

            $insert = mysqli_prepare($conn, "INSERT INTO users (name, username, email, password_hash, role) VALUES (?, ?, ?, ?, ?)");
            mysqli_stmt_bind_param($insert, "sssss", $name, $username, $email, $password_hash, $role);

            if (mysqli_stmt_execute($insert)) {
                // Buat sesi otomatis setelah registrasi dan arahkan ke Onboarding (FR-2)
                session_regenerate_id(true);
                $_SESSION['user_id']  = mysqli_insert_id($conn);
                $_SESSION['name']     = $name;
                $_SESSION['username'] = $username;
                $_SESSION['role']     = $role;

                header("Location: onboarding.php");
                exit;
            } else {
                $error = "Terjadi kesalahan saat menyimpan akun. Coba lagi.";
            }
            mysqli_stmt_close($insert);
        }
        mysqli_stmt_close($cek);
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Daftar Akun - CINEFIND</title>
    <link rel="stylesheet" href="assets/css/auth.css">
</head>
<body>
    <header class="navbar-brand">
        <a href="login.php">CINEFIND</a>
    </header>

    <main class="auth-wrapper">
        <div class="auth-card">
            <h1>Buat Akun Baru</h1>
            <p class="subtitle">Daftar untuk menyusun profil rekomendasi film personal Anda</p>

            <?php if (!empty($error)): ?>
                <div class="alert alert-error"><?= htmlspecialchars($error); ?></div>
            <?php endif; ?>

            <form action="register.php" method="POST" autocomplete="off">
                <div class="form-group">
                    <label for="name">Nama Lengkap</label>
                    <input type="text" id="name" name="name" class="form-control" 
                           placeholder="Masukkan nama lengkap" 
                           value="<?= htmlspecialchars($_POST['name'] ?? ''); ?>" required>
                </div>

                <div class="form-group">
                    <label for="username">Username</label>
                    <input type="text" id="username" name="username" class="form-control" 
                           placeholder="Pilih username unik" 
                           value="<?= htmlspecialchars($_POST['username'] ?? ''); ?>" required>
                </div>

                <div class="form-group">
                    <label for="email">Email</label>
                    <input type="email" id="email" name="email" class="form-control" 
                           placeholder="nama@email.com" 
                           value="<?= htmlspecialchars($_POST['email'] ?? ''); ?>" required>
                </div>

                <div class="form-group">
                    <label for="password">Password</label>
                    <div class="input-wrapper">
                        <input type="password" id="password" name="password" class="form-control" 
                               placeholder="Minimal 6 karakter" required>
                        <button type="button" class="toggle-password" onclick="togglePass('password', this)">Lihat</button>
                    </div>
                </div>

                <div class="form-group">
                    <label for="confirm_password">Konfirmasi Password</label>
                    <div class="input-wrapper">
                        <input type="password" id="confirm_password" name="confirm_password" class="form-control" 
                               placeholder="Ulangi password" required>
                        <button type="button" class="toggle-password" onclick="togglePass('confirm_password', this)">Lihat</button>
                    </div>
                </div>

                <button type="submit" class="btn-primary">Daftar Sekarang</button>
            </form>

            <div class="auth-footer">
                Sudah punya akun? <a href="login.php">Masuk</a>
            </div>
        </div>
    </main>

    <script>
        function togglePass(inputId, btn) {
            const input = document.getElementById(inputId);
            if (input.type === "password") {
                input.type = "text";
                btn.textContent = "Tutup";
            } else {
                input.type = "password";
                btn.textContent = "Lihat";
            }
        }
    </script>
</body>
</html>