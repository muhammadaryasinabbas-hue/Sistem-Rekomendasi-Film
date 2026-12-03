<?php
session_start();
require_once 'config/koneksi.php';
require_once 'includes/cbf_engine.php';
/** @var mysqli $conn */

// Pastikan pengguna sudah login
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

if ($_SESSION['role'] === 'admin') {
    header("Location: admin/dashboard.php");
    exit;
}

$userId  = (int) $_SESSION['user_id'];
$movieId = isset($_GET['id']) ? (int) $_GET['id'] : 0;

// Ambil seluruh film aktif (NFR-16)
$allActiveMovies = getActiveMovies($conn);

if ($movieId <= 0 || !isset($allActiveMovies[$movieId])) {
    header("Location: beranda.php");
    exit;
}

$currentMovie = $allActiveMovies[$movieId];
$toastMessage = '';

// FR-3, FR-13, FR-14: Tangani tombol interaksi pengguna (Tonton Selesai, Like, Watchlist)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_type'])) {
    $actionType = $_POST['action_type'];

    if ($actionType === 'like' || $actionType === 'watchlist') {
        $cek = mysqli_prepare($conn, "SELECT log_id FROM interaction_logs WHERE user_id = ? AND movie_id = ? AND interaction_type = ?");
        mysqli_stmt_bind_param($cek, "iis", $userId, $movieId, $actionType);
        mysqli_stmt_execute($cek);
        $existing = mysqli_fetch_assoc(mysqli_stmt_get_result($cek));
        mysqli_stmt_close($cek);

        if ($existing) {
            $del = mysqli_prepare($conn, "DELETE FROM interaction_logs WHERE log_id = ?");
            mysqli_stmt_bind_param($del, "i", $existing['log_id']);
            mysqli_stmt_execute($del);
            mysqli_stmt_close($del);
            $toastMessage = $actionType === 'like'
                ? "Tanda suka dihapus dari profil preferensi Anda."
                : "Film dihapus dari daftar Watchlist Anda.";
        } else {
            $ins = mysqli_prepare($conn, "INSERT INTO interaction_logs (user_id, movie_id, interaction_type, is_completed) VALUES (?, ?, ?, 0)");
            mysqli_stmt_bind_param($ins, "iis", $userId, $movieId, $actionType);
            mysqli_stmt_execute($ins);
            mysqli_stmt_close($ins);
            $toastMessage = $actionType === 'like'
                ? "Disukai! Profil rekomendasi Content-Based Filtering Anda telah diperbarui."
                : "Tersimpan ke Watchlist dan ditambahkan ke profil preferensi Anda.";
        }
    } elseif ($actionType === 'complete_watch') {
        // FR-13: Tandai selesai ditonton agar disaring dari baris rekomendasi utama beranda
        $cekWatch = mysqli_prepare($conn, "SELECT log_id FROM interaction_logs WHERE user_id = ? AND movie_id = ? AND interaction_type = 'watch'");
        mysqli_stmt_bind_param($cekWatch, "ii", $userId, $movieId);
        mysqli_stmt_execute($cekWatch);
        $watchRow = mysqli_fetch_assoc(mysqli_stmt_get_result($cekWatch));
        mysqli_stmt_close($cekWatch);

        if ($watchRow) {
            $upd = mysqli_prepare($conn, "UPDATE interaction_logs SET is_completed = 1, created_at = NOW() WHERE log_id = ?");
            mysqli_stmt_bind_param($upd, "i", $watchRow['log_id']);
            mysqli_stmt_execute($upd);
            mysqli_stmt_close($upd);
        } else {
            $ins = mysqli_prepare($conn, "INSERT INTO interaction_logs (user_id, movie_id, interaction_type, is_completed) VALUES (?, ?, 'watch', 1)");
            mysqli_stmt_bind_param($ins, "ii", $userId, $movieId);
            mysqli_stmt_execute($ins);
            mysqli_stmt_close($ins);
        }

        mysqli_query($conn, "UPDATE movies SET views_count = views_count + 1 WHERE movie_id = $movieId");
        $toastMessage = "Film ditandai selesai ditonton. Rekomendasi beranda akan menyesuaikan profil terbaru Anda.";
    }
}

// Rekam otomatis riwayat akses tontonan jika belum ada log 'watch' (FR-3)
$cekInitialWatch = mysqli_prepare($conn, "SELECT log_id, is_completed FROM interaction_logs WHERE user_id = ? AND movie_id = ? AND interaction_type = 'watch' LIMIT 1");
mysqli_stmt_bind_param($cekInitialWatch, "ii", $userId, $movieId);
mysqli_stmt_execute($cekInitialWatch);
$initialWatchRow = mysqli_fetch_assoc(mysqli_stmt_get_result($cekInitialWatch));
mysqli_stmt_close($cekInitialWatch);

if (!$initialWatchRow) {
    $insWatch = mysqli_prepare($conn, "INSERT INTO interaction_logs (user_id, movie_id, interaction_type, is_completed) VALUES (?, ?, 'watch', 0)");
    mysqli_stmt_bind_param($insWatch, "ii", $userId, $movieId);
    mysqli_stmt_execute($insWatch);
    mysqli_stmt_close($insWatch);
    mysqli_query($conn, "UPDATE movies SET views_count = views_count + 1 WHERE movie_id = $movieId");
}

// Ambil status interaksi saat ini untuk film yang dibuka
$isLiked       = false;
$isWatchlisted = false;
$isCompleted   = ($initialWatchRow && (int)$initialWatchRow['is_completed'] === 1);

$qStatus = mysqli_query($conn, "SELECT interaction_type, is_completed FROM interaction_logs WHERE user_id = $userId AND movie_id = $movieId");
while ($st = mysqli_fetch_assoc($qStatus)) {
    if ($st['interaction_type'] === 'like') $isLiked = true;
    if ($st['interaction_type'] === 'watchlist') $isWatchlisted = true;
    if ($st['interaction_type'] === 'watch' && (int)$st['is_completed'] === 1) $isCompleted = true;
}

// Hitung vektor TF-IDF & Cosine Similarity untuk section "Film Serupa" (FR-12)
$tfidfData    = buildTfIdfVectors($allActiveMovies);
$movieVectors = $tfidfData['vectors'];
$anchorVector = $movieVectors[$movieId] ?? [];

// Hitung kecocokan film saat ini dengan profil pengguna
$userRec      = getRecommendationsForUser($conn, $userId, count($allActiveMovies));
$currentMatch = 90;
foreach ($userRec['items'] as $recItem) {
    if ((int)$recItem['movie_id'] === $movieId && !empty($recItem['match_percent'])) {
        $currentMatch = $recItem['match_percent'];
        break;
    }
}

// Susun daftar "Film Serupa" berdasarkan Cosine Similarity >= 0.20 (FR-12 & NFR-18)
$similarMovies = [];
$anchorGenres  = array_map('trim', explode(',', $currentMovie['genre']));

foreach ($allActiveMovies as $candId => $candMovie) {
    if ($candId === $movieId) {
        continue;
    }

    $rawSim = calculateCosineSimilarity($anchorVector, $movieVectors[$candId] ?? []);

    // NFR-18: Ambang batas kemiripan minimum >= 0.20
    if ($rawSim >= 0.20) {
        $candGenres   = array_map('trim', explode(',', $candMovie['genre']));
        $sharedGenres = array_intersect($anchorGenres, $candGenres);

        if (strcasecmp(trim($candMovie['director']), trim($currentMovie['director'])) === 0 && !empty($sharedGenres)) {
            $reason = "Kemiripan: Genre & Sutradara";
        } elseif (!empty($sharedGenres)) {
            $reason = "Kemiripan: Genre " . implode(', ', $sharedGenres);
        } else {
            $reason = "Kemiripan: Konten & Sinopsis";
        }

        $candMovie['similarity_score'] = $rawSim;
        $candMovie['match_percent']    = formatMatchPercentage($rawSim);
        $candMovie['match_reason']     = $reason;
        $similarMovies[]               = $candMovie;
    }
}

usort($similarMovies, function ($a, $b) {
    return $b['similarity_score'] <=> $a['similarity_score'];
});
$similarMovies = array_slice($similarMovies, 0, 5);

// Pecah daftar genre menjadi array untuk badge pill
$genreList = array_map('trim', explode(',', $currentMovie['genre']));
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($currentMovie['title']); ?> - CINEFIND</title>
    <link rel="stylesheet" href="assets/css/detail.css">
</head>
<body>

    <!-- Top Navigation Bar -->
    <nav class="navbar">
        <div class="nav-left">
            <a href="beranda.php" class="brand-logo">CINEFIND</a>
            <ul class="nav-links">
                <li><a href="beranda.php">Beranda</a></li>
                <li><a href="beranda.php#katalog">Jelajah</a></li>
                <li><a href="riwayat.php">Riwayat &amp; Favorit</a></li>
            </ul>
        </div>

        <div class="nav-right">
            <div class="user-pill">
                <span><?= htmlspecialchars($_SESSION['name'] ?? 'Viewer'); ?></span>
                <a href="logout.php" class="btn-logout">Logout</a>
            </div>
        </div>
    </nav>

    <main class="main-container">
        <a href="beranda.php" class="breadcrumb-back">← Kembali ke Beranda</a>

        <?php if (!empty($toastMessage)): ?>
            <div class="toast-notice"><?= htmlspecialchars($toastMessage); ?></div>
        <?php endif; ?>

        <!-- Area Pemutar & Metadata Konten Film -->
        <section class="detail-hero-grid">
            <!-- Kiri: Pemutar Video Simulasi -->
            <div class="player-wrapper">
                <div class="video-screen theme-<?= htmlspecialchars($currentMovie['poster_theme']); ?>" id="videoScreen" onclick="togglePlayback()">
                    <span class="video-overlay-label">HD 1080p • <?= (int)$currentMovie['duration_minutes']; ?> Menit</span>
                    <button type="button" class="play-circle-btn" id="centerPlayBtn" aria-label="Putar Video">▶</button>
                    <div class="player-status-text" id="playerStatusText">Klik untuk memutar film</div>
                </div>

                <div class="player-controls">
                    <button type="button" class="ctrl-btn" id="barPlayBtn" onclick="togglePlayback()">▶</button>
                    <div class="progress-track" onclick="seekProgress(event)">
                        <div class="progress-fill" id="progressFill" style="width: <?= $isCompleted ? '100%' : '18%'; ?>;"></div>
                    </div>
                    <span class="time-indicator" id="timeIndicator">
                        <?= $isCompleted ? (int)$currentMovie['duration_minutes'] . ':00' : '24:15'; ?> / <?= (int)$currentMovie['duration_minutes']; ?>:00
                    </span>
                </div>
            </div>

            <!-- Kanan: Panel Metadata Atribut TF-IDF -->
            <div class="metadata-panel">
                <h1 class="movie-title"><?= htmlspecialchars($currentMovie['title']); ?></h1>

                <div class="meta-badges">
                    <span class="badge-match"><?= $currentMatch; ?>% Cocok</span>
                    <?php foreach ($genreList as $g): ?>
                        <span class="genre-pill"><?= htmlspecialchars($g); ?></span>
                    <?php endforeach; ?>
                    <span class="meta-subinfo">• <?= htmlspecialchars($currentMovie['release_year']); ?> • <?= (int)$currentMovie['duration_minutes']; ?> mnt</span>
                </div>

                <div class="cbf-attributes">
                    <div class="attr-row">
                        <span class="attr-label">Sutradara:</span>
                        <?= htmlspecialchars($currentMovie['director']); ?>
                    </div>
                    <div class="attr-row">
                        <span class="attr-label">Pemeran:</span>
                        <?= htmlspecialchars($currentMovie['cast']); ?>
                    </div>
                </div>

                <p class="synopsis-box"><?= htmlspecialchars($currentMovie['synopsis']); ?></p>

                <!-- Tombol Interaksi Pengguna (FR-3, FR-13, FR-14) -->
                <div class="action-buttons">
                    <button type="button" class="btn-primary-red" onclick="togglePlayback()">
                        ▶ Tonton
                    </button>

                    <form action="detail_film.php?id=<?= $movieId; ?>" method="POST" style="display:inline;">
                        <button type="submit" name="action_type" value="watchlist" class="btn-action-outline <?= $isWatchlisted ? 'is-active' : ''; ?>">
                            <?= $isWatchlisted ? '✓ Watchlist' : '+ Watchlist'; ?>
                        </button>
                    </form>

                    <form action="detail_film.php?id=<?= $movieId; ?>" method="POST" style="display:inline;">
                        <button type="submit" name="action_type" value="like" class="btn-action-outline <?= $isLiked ? 'is-active' : ''; ?>">
                            <?= $isLiked ? '♥ Disukai' : '♡ Like'; ?>
                        </button>
                    </form>

                    <form action="detail_film.php?id=<?= $movieId; ?>" method="POST" style="display:inline;">
                        <button type="submit" name="action_type" value="complete_watch" class="btn-action-outline <?= $isCompleted ? 'is-active' : ''; ?>">
                            <?= $isCompleted ? '✓ Selesai Ditonton' : 'Tandai Selesai'; ?>
                        </button>
                    </form>
                </div>
            </div>
        </section>

        <!-- Section "Film Serupa" (Use Case <<extend>> & FR-12) -->
        <section class="similar-section">
            <div class="section-header">
                <h2 class="section-title">Film Serupa</h2>
                <span class="section-subtitle">Cosine Similarity ≥ 0.20 berdasarkan atribut konten film ini</span>
            </div>

            <?php if (empty($similarMovies)): ?>
                <p style="color:#94A3B8; font-size:14px;">Belum ada film lain dengan skor kemiripan ≥ 20% pada katalog saat ini.</p>
            <?php else: ?>
                <div class="movie-grid">
                    <?php foreach ($similarMovies as $simMovie): ?>
                        <a href="detail_film.php?id=<?= $simMovie['movie_id']; ?>" class="movie-card">
                            <div class="poster-box theme-<?= htmlspecialchars($simMovie['poster_theme']); ?>">
                                <span class="poster-year"><?= htmlspecialchars($simMovie['release_year']); ?></span>
                                <div class="poster-center-title"><?= htmlspecialchars($simMovie['title']); ?></div>
                                <div>
                                    <span class="badge-match"><?= $simMovie['match_percent']; ?>% Match</span>
                                </div>
                            </div>
                            <div class="card-info">
                                <div class="card-title"><?= htmlspecialchars($simMovie['title']); ?></div>
                                <div class="card-reason"><?= htmlspecialchars($simMovie['match_reason']); ?></div>
                                <div class="card-genre"><?= htmlspecialchars($simMovie['genre']); ?></div>
                            </div>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    </main>

    <script>
        let isPlaying = false;
        let simTimer = null;
        let currentProgress = <?= $isCompleted ? 100 : 18; ?>;

        function togglePlayback() {
            const centerBtn = document.getElementById('centerPlayBtn');
            const barBtn = document.getElementById('barPlayBtn');
            const statusText = document.getElementById('playerStatusText');
            const progressFill = document.getElementById('progressFill');

            isPlaying = !isPlaying;

            if (isPlaying) {
                centerBtn.textContent = '❚❚';
                barBtn.textContent = '❚❚';
                statusText.textContent = 'Sedang memutar: <?= addslashes($currentMovie['title']); ?>';

                simTimer = setInterval(() => {
                    if (currentProgress < 100) {
                        currentProgress += 1;
                        progressFill.style.width = currentProgress + '%';
                    } else {
                        clearInterval(simTimer);
                        isPlaying = false;
                        centerBtn.textContent = '▶';
                        barBtn.textContent = '▶';
                        statusText.textContent = 'Pemutaran selesai';
                    }
                }, 800);
            } else {
                centerBtn.textContent = '▶';
                barBtn.textContent = '▶';
                statusText.textContent = 'Pemutaran dijeda';
                clearInterval(simTimer);
            }
        }

        function seekProgress(event) {
            const track = event.currentTarget;
            const rect = track.getBoundingClientRect();
            const clickX = event.clientX - rect.left;
            currentProgress = Math.max(0, Math.min(100, Math.round((clickX / rect.width) * 100)));
            document.getElementById('progressFill').style.width = currentProgress + '%';
        }
    </script>
</body>
</html>