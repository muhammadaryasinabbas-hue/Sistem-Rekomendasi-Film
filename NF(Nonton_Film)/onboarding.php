<?php
session_start();
require_once 'config/koneksi.php';
/** @var mysqli $conn */

// Pastikan pengguna sudah login
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

// Admin tidak memerlukan onboarding viewer
if ($_SESSION['role'] === 'admin') {
    header("Location: admin/dashboard.php");
    exit;
}

// Daftar genre standar sesuai desain UI & atribut CBF
$available_genres = [
    'Action',
    'Sci-Fi',
    'Thriller',
    'Drama',
    'Comedy',
    'Horror',
    'Romance',
    'Animation',
    'Documentary'
];

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // NFR-17: Penanganan Cold Start jika pengguna memilih "Lewati"
    if ($action === 'skip') {
        $_SESSION['cold_start_mode'] = true;
        header("Location: beranda.php");
        exit;
    }

    // FR-2: Simpan minimal 3 genre favorit sebagai profil awal pengguna
    if ($action === 'save') {
        $selected = $_POST['genres'] ?? [];

        // Filter hanya genre yang valid dari daftar
        $valid_genres = array_values(array_intersect($selected, $available_genres));

        if (count($valid_genres) < 3) {
            $error = "Silakan pilih minimal 3 genre favorit terlebih dahulu, atau klik Lewati.";
        } else {
            $genres_string = implode(',', $valid_genres);
            $user_id = (int) $_SESSION['user_id'];

            $stmt = mysqli_prepare($conn, "UPDATE users SET preferred_genres = ? WHERE user_id = ?");
            mysqli_stmt_bind_param($stmt, "si", $genres_string, $user_id);

            if (mysqli_stmt_execute($stmt)) {
                $_SESSION['preferred_genres'] = $genres_string;
                unset($_SESSION['cold_start_mode']);
                mysqli_stmt_close($stmt);

                header("Location: beranda.php");
                exit;
            } else {
                $error = "Gagal menyimpan preferensi genre. Silakan coba lagi.";
            }
            mysqli_stmt_close($stmt);
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pilih Preferensi Genre - CINEFIND</title>
    <link rel="stylesheet" href="assets/css/onboarding.css">
</head>
<body>
    <header class="navbar-brand">
        <a href="onboarding.php" class="logo">CINEFIND</a>
        <div class="user-greeting">
            Halo, <strong><?= htmlspecialchars($_SESSION['name'] ?? 'Pengguna'); ?></strong>
        </div>
    </header>

    <main class="onboarding-wrapper">
        <div class="onboarding-card">
            <h1>Pilih Minimal 3 Genre Favorit Anda</h1>
            <p class="subtitle">Sistem menyusun rekomendasi awal berdasarkan preferensi konten Anda</p>

            <div class="selection-status">
                Terpilih: <span id="selectedCount">0</span> / minimal 3 genre
            </div>

            <?php if (!empty($error)): ?>
                <div class="alert-error"><?= htmlspecialchars($error); ?></div>
            <?php endif; ?>

            <form action="onboarding.php" method="POST" id="onboardingForm">
                <div class="genre-grid">
                    <?php foreach ($available_genres as $genre): ?>
                        <?php $id = 'genre_' . strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $genre)); ?>
                        <div class="genre-item">
                            <input type="checkbox" 
                                   id="<?= $id; ?>" 
                                   name="genres[]" 
                                   value="<?= htmlspecialchars($genre); ?>"
                                   class="genre-checkbox">
                            <label for="<?= $id; ?>" class="genre-pill">
                                <span class="icon-symbol">+</span>
                                <span><?= htmlspecialchars($genre); ?></span>
                            </label>
                        </div>
                    <?php endforeach; ?>
                </div>

                <div class="action-group">
                    <button type="submit" name="action" value="save" id="btnContinue" class="btn-continue" disabled>
                        Lanjutkan ke Beranda
                    </button>
                    <button type="submit" name="action" value="skip" class="btn-skip" formnovalidate>
                        Lewati
                    </button>
                </div>
            </form>
        </div>
    </main>

    <script>
        const checkboxes = document.querySelectorAll('.genre-checkbox');
        const countDisplay = document.getElementById('selectedCount');
        const btnContinue = document.getElementById('btnContinue');

        function updateSelectionUI() {
            let checkedCount = 0;

            checkboxes.forEach((cb) => {
                const icon = cb.nextElementSibling.querySelector('.icon-symbol');
                if (cb.checked) {
                    checkedCount++;
                    icon.textContent = '✓';
                } else {
                    icon.textContent = '+';
                }
            });

            countDisplay.textContent = checkedCount;
            btnContinue.disabled = checkedCount < 3;
        }

        checkboxes.forEach((cb) => {
            cb.addEventListener('change', updateSelectionUI);
        });

        // Inisialisasi saat halaman dimuat
        updateSelectionUI();
    </script>
</body>
</html>