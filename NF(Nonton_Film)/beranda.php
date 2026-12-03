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

// Admin diarahkan ke panel admin
if ($_SESSION['role'] === 'admin') {
    header("Location: admin/dashboard.php");
    exit;
}

$userId = (int) $_SESSION['user_id'];

// FR-3 & FR-14: Tangani aksi interaksi cepat (Like / Watchlist) dari Beranda
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_action'], $_POST['movie_id'])) {
    $movieId = (int) $_POST['movie_id'];
    $type = $_POST['toggle_action'] === 'like' ? 'like' : 'watchlist';

    $cek = mysqli_prepare($conn, "SELECT log_id FROM interaction_logs WHERE user_id = ? AND movie_id = ? AND interaction_type = ?");
    mysqli_stmt_bind_param($cek, "iis", $userId, $movieId, $type);
    mysqli_stmt_execute($cek);
    $existing = mysqli_fetch_assoc(mysqli_stmt_get_result($cek));
    mysqli_stmt_close($cek);

    if ($existing) {
        $del = mysqli_prepare($conn, "DELETE FROM interaction_logs WHERE log_id = ?");
        mysqli_stmt_bind_param($del, "i", $existing['log_id']);
        mysqli_stmt_execute($del);
        mysqli_stmt_close($del);
    } else {
        $ins = mysqli_prepare($conn, "INSERT INTO interaction_logs (user_id, movie_id, interaction_type, is_completed) VALUES (?, ?, ?, 0)");
        mysqli_stmt_bind_param($ins, "iis", $userId, $movieId, $type);
        mysqli_stmt_execute($ins);
        mysqli_stmt_close($ins);
    }

    header("Location: beranda.php");
    exit;
}

// Ambil seluruh film aktif dan hasil rekomendasi Content-Based Filtering
$allActiveMovies = getActiveMovies($conn);
$recResult       = getRecommendationsForUser($conn, $userId, 10);
$recommendations = $recResult['items'];
$isColdStart     = $recResult['is_cold_start'];
$anchorMovie     = $recResult['anchor_movie'];

// Jika ada pencarian judul/genre dari navbar
$searchQuery = trim($_GET['q'] ?? '');
$searchResults = [];
if ($searchQuery !== '') {
    foreach ($allActiveMovies as $m) {
        if (
            stripos($m['title'], $searchQuery) !== false ||
            stripos($m['genre'], $searchQuery) !== false ||
            stripos($m['director'], $searchQuery) !== false
        ) {
            $searchResults[] = $m;
        }
    }
}

// Tentukan Film Unggulan untuk Hero Banner (Rekomendasi #1)
$heroMovie = $recommendations[0] ?? reset($allActiveMovies);

// Cek status Like & Watchlist user untuk Hero Movie
$heroLiked = false;
$heroWatchlisted = false;
if ($heroMovie) {
    $hId = (int) $heroMovie['movie_id'];
    $qStatus = mysqli_query($conn, "SELECT interaction_type FROM interaction_logs WHERE user_id = $userId AND movie_id = $hId");
    while ($st = mysqli_fetch_assoc($qStatus)) {
        if ($st['interaction_type'] === 'like') $heroLiked = true;
        if ($st['interaction_type'] === 'watchlist') $heroWatchlisted = true;
    }
}

// Siapkan baris kedua: "Karena Anda Menonton [Judul]" atau berdasarkan film teratas
$secondRowTitle = "Pilihan Serupa Untuk Anda";
$secondRowMovies = [];

if (!$isColdStart && !empty($recResult['movie_vectors'])) {
    if ($anchorMovie) {
        $secondRowTitle = 'Karena Anda Menonton "' . $anchorMovie['title'] . '"';
        $secondRowMovies = getSimilarMoviesByAnchor($allActiveMovies, $recResult['movie_vectors'], (int)$anchorMovie['movie_id'], 5);
    } elseif ($heroMovie) {
        $secondRowTitle = 'Mirip dengan "' . $heroMovie['title'] . '"';
        $secondRowMovies = getSimilarMoviesByAnchor($allActiveMovies, $recResult['movie_vectors'], (int)$heroMovie['movie_id'], 5);
    }
} else {
    $secondRowMovies = array_slice($allActiveMovies, 5, 5);
}

// Ambil 5 film untuk baris utama "Rekomendasi Untuk Anda"
$topRowMovies = array_slice($recommendations, 0, 5);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Beranda - CINEFIND</title>
    <link rel="stylesheet" href="assets/css/beranda.css">
</head>
<body>

    <!-- Top Navigation Bar (SRS 3.1) -->
    <nav class="navbar">
        <div class="nav-left">
            <a href="beranda.php" class="brand-logo">CINEFIND</a>
            <ul class="nav-links">
                <li><a href="beranda.php" class="active">Beranda</a></li>
                <li><a href="beranda.php#katalog">Jelajah</a></li>
                <li><a href="riwayat.php">Riwayat &amp; Favorit</a></li>
            </ul>
        </div>

        <div class="nav-right">
            <form action="beranda.php" method="GET" class="search-form">
                <input type="text" name="q" class="search-input" placeholder="Cari judul, genre, sutradara..." value="<?= htmlspecialchars($searchQuery); ?>">
            </form>
            <div class="user-pill">
                <span><?= htmlspecialchars($_SESSION['name'] ?? 'Viewer'); ?></span>
                <a href="logout.php" class="btn-logout">Logout</a>
            </div>
        </div>
    </nav>

    <main class="main-container">

        <!-- Notifikasi Cold Start (NFR-17) jika user melewati pemilihan genre awal -->
        <?php if ($isColdStart): ?>
            <div class="cold-start-banner">
                <span>Anda sedang dalam mode <strong>Rekomendasi Terpopuler</strong> karena belum memilih genre favorit atau menonton film.</span>
                <a href="onboarding.php">Atur Preferensi Genre</a>
            </div>
        <?php endif; ?>

        <!-- Hasil Pencarian Jika Ada Query -->
        <?php if ($searchQuery !== ''): ?>
            <section class="movie-section">
                <div class="section-header">
                    <h2 class="section-title">Hasil Pencarian: "<?= htmlspecialchars($searchQuery); ?>"</h2>
                    <a href="beranda.php" style="color:#E50914; font-size:13px; text-decoration:none;">Reset Pencarian</a>
                </div>
                <?php if (empty($searchResults)): ?>
                    <p style="color:#94A3B8; font-size:14px;">Tidak ditemukan film yang cocok dengan kata kunci tersebut.</p>
                <?php else: ?>
                    <div class="movie-grid">
                        <?php foreach ($searchResults as $movie): ?>
                            <a href="detail_film.php?id=<?= $movie['movie_id']; ?>" class="movie-card">
                                <div class="poster-box theme-<?= htmlspecialchars($movie['poster_theme']); ?>">
                                    <span class="poster-year"><?= htmlspecialchars($movie['release_year']); ?></span>
                                    <div class="poster-center-title"><?= htmlspecialchars($movie['title']); ?></div>
                                    <div class="poster-bottom">
                                        <span class="badge-popular">Katalog</span>
                                    </div>
                                </div>
                                <div class="card-info">
                                    <div class="card-title"><?= htmlspecialchars($movie['title']); ?></div>
                                    <div class="card-genre"><?= htmlspecialchars($movie['genre']); ?></div>
                                </div>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <!-- Hero Banner (Film Rekomendasi #1) -->
        <?php if ($heroMovie): ?>
            <section class="hero-banner">
                <div class="hero-content">
                    <h1 class="hero-title"><?= htmlspecialchars($heroMovie['title']); ?></h1>
                    <div class="hero-meta">
                        <?php if (!empty($heroMovie['match_percent'])): ?>
                            <span class="badge-match"><?= $heroMovie['match_percent']; ?>% Cocok</span>
                        <?php else: ?>
                            <span class="badge-popular">Terpopuler</span>
                        <?php endif; ?>
                        <span><?= htmlspecialchars(str_replace(',', ' •', $heroMovie['genre'])); ?></span>
                        <span>•</span>
                        <span><?= htmlspecialchars($heroMovie['release_year']); ?></span>
                    </div>

                    <p class="hero-synopsis"><?= htmlspecialchars($heroMovie['synopsis']); ?></p>

                    <div class="hero-actions">
                        <a href="detail_film.php?id=<?= $heroMovie['movie_id']; ?>" class="btn-play">
                            ▶ Tonton Sekarang
                        </a>

                        <form action="beranda.php" method="POST" style="display:inline;">
                            <input type="hidden" name="movie_id" value="<?= $heroMovie['movie_id']; ?>">
                            <button type="submit" name="toggle_action" value="watchlist" class="btn-secondary <?= $heroWatchlisted ? 'active-state' : ''; ?>">
                                <?= $heroWatchlisted ? '✓ Tersimpan di Watchlist' : '+ Watchlist'; ?>
                            </button>
                        </form>

                        <form action="beranda.php" method="POST" style="display:inline;">
                            <input type="hidden" name="movie_id" value="<?= $heroMovie['movie_id']; ?>">
                            <button type="submit" name="toggle_action" value="like" class="btn-secondary <?= $heroLiked ? 'active-state' : ''; ?>">
                                <?= $heroLiked ? '♥ Disukai' : '♡ Like'; ?>
                            </button>
                        </form>
                    </div>
                </div>
            </section>
        <?php endif; ?>

        <!-- Baris 1: Rekomendasi Untuk Anda (FR-11) -->
        <section class="movie-section" id="katalog">
            <div class="section-header">
                <h2 class="section-title">
                    <?= $isColdStart ? 'Rekomendasi Terpopuler' : 'Rekomendasi Untuk Anda'; ?>
                </h2>
                <span class="section-subtitle">Dihitung menggunakan TF-IDF &amp; Cosine Similarity</span>
            </div>

            <div class="movie-grid">
                <?php foreach ($topRowMovies as $movie): ?>
                    <a href="detail_film.php?id=<?= $movie['movie_id']; ?>" class="movie-card">
                        <div class="poster-box theme-<?= htmlspecialchars($movie['poster_theme']); ?>">
                            <span class="poster-year"><?= htmlspecialchars($movie['release_year']); ?></span>
                            <div class="poster-center-title"><?= htmlspecialchars($movie['title']); ?></div>
                            <div class="poster-bottom">
                                <?php if (!empty($movie['match_percent'])): ?>
                                    <span class="badge-match"><?= $movie['match_percent']; ?>% Match</span>
                                <?php else: ?>
                                    <span class="badge-popular">Populer</span>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="card-info">
                            <div class="card-title"><?= htmlspecialchars($movie['title']); ?></div>
                            <div class="card-genre"><?= htmlspecialchars($movie['genre']); ?></div>
                        </div>
                    </a>
                <?php endforeach; ?>
            </div>
        </section>

        <!-- Baris 2: Karena Anda Menonton [Film Acuan] -->
        <?php if (!empty($secondRowMovies)): ?>
            <section class="movie-section">
                <div class="section-header">
                    <h2 class="section-title"><?= htmlspecialchars($secondRowTitle); ?></h2>
                    <span class="section-subtitle">Kemiripan atribut genre, sutradara, pemeran &amp; sinopsis</span>
                </div>

                <div class="movie-grid">
                    <?php foreach ($secondRowMovies as $movie): ?>
                        <a href="detail_film.php?id=<?= $movie['movie_id']; ?>" class="movie-card">
                            <div class="poster-box theme-<?= htmlspecialchars($movie['poster_theme']); ?>">
                                <span class="poster-year"><?= htmlspecialchars($movie['release_year']); ?></span>
                                <div class="poster-center-title"><?= htmlspecialchars($movie['title']); ?></div>
                                <div class="poster-bottom">
                                    <?php if (!empty($movie['match_percent'])): ?>
                                        <span class="badge-match"><?= $movie['match_percent']; ?>% Match</span>
                                    <?php else: ?>
                                        <span class="badge-popular">Populer</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div class="card-info">
                                <div class="card-title"><?= htmlspecialchars($movie['title']); ?></div>
                                <div class="card-genre"><?= htmlspecialchars($movie['genre']); ?></div>
                            </div>
                        </a>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>

    </main>

</body>
</html>