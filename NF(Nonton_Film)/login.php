<?php
session_start();
require_once 'config/koneksi.php';
/** @var mysqli $conn */

// Jika sudah login, arahkan sesuai role
if (isset($_SESSION['user_id'])) {
    if ($_SESSION['role'] === 'admin') {
        header("Location: admin/dashboard.php");
    } else {
        header("Location: beranda.php");
    }
    exit;
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $identifier = trim($_POST['identifier'] ?? '');
    $password   = $_POST['password'] ?? '';

    if (empty($identifier) || empty($password)) {
        $error = "Email/Username dan Password wajib diisi.";
    } else {
        // FR-1: Verifikasi kredensial berdasarkan email atau username
        $stmt = mysqli_prepare($conn, "SELECT user_id, name, username, email, password_hash, role, preferred_genres FROM users WHERE email = ? OR username = ? LIMIT 1");
        mysqli_stmt_bind_param($stmt, "ss", $identifier, $identifier);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        $user   = mysqli_fetch_assoc($result);

        // NFR-07: Verifikasi password hash (Bcrypt)
        if ($user && password_verify($password, $user['password_hash'])) {
            session_regenerate_id(true);
            $_SESSION['user_id']  = $user['user_id'];
            $_SESSION['name']     = $user['name'];
            $_SESSION['username'] = $user['username'];
            $_SESSION['role']     = $user['role'];

            // NFR-08 & FR-2: Pemisahan akses Admin vs Viewer dan pengecekan Cold Start
            if ($user['role'] === 'admin') {
                header("Location: admin/dashboard.php");
            } elseif (empty($user['preferred_genres'])) {
                header("Location: onboarding.php");
            } else {
                header("Location: beranda.php");
            }
            exit;
        } else {
            $error = "Email/Username atau password tidak valid.";
        }
        mysqli_stmt_close($stmt);
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Masuk - CINEFIND</title>
    <link rel="stylesheet" href="assets/css/auth.css">
</head>
<body>
    <header class="navbar-brand">
        <a href="login.php">CINEFIND</a>
    </header>

    <main class="auth-wrapper">
        <div class="auth-card">
            <h1>Masuk ke Akun Anda</h1>
            <p class="subtitle">Temukan rekomendasi film sesuai preferensi Anda</p>

            <?php if (!empty($error)): ?>
                <div class="alert alert-error"><?= htmlspecialchars($error); ?></div>
            <?php endif; ?>

            <?php if (isset($_GET['logout']) && $_GET['logout'] === 'success'): ?>
                <div class="alert alert-success">Anda telah berhasil keluar dari sesi.</div>
            <?php endif; ?>

            <form action="login.php" method="POST" autocomplete="off">
                <div class="form-group">
                    <label for="identifier">Email atau Username</label>
                    <input type="text" id="identifier" name="identifier" class="form-control" 
                           placeholder="Masukkan email atau username" 
                           value="<?= htmlspecialchars($_POST['identifier'] ?? ''); ?>" required>
                </div>

                <div class="form-group">
                    <label for="password">Password</label>
                    <div class="input-wrapper">
                        <input type="password" id="password" name="password" class="form-control" 
                               placeholder="Masukkan password" required>
                        <button type="button" class="toggle-password" onclick="togglePass('password', this)">Lihat</button>
                    </div>
                </div>

                <button type="submit" class="btn-primary">Masuk</button>
            </form>

            <div class="auth-footer">
                Belum punya akun? <a href="register.php">Daftar Sekarang</a>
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