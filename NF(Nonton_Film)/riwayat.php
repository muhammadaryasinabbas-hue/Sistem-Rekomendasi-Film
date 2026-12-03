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

$userId = (int) $_SESSION['user_id'];
$validTabs = ['watch', 'like', 'watchlist'];
$activeTab = in_array($_GET['tab'] ?? '', $validTabs, true) ? $_GET['tab'] : 'watch';

// Tangani penghapusan item dari Riwayat Tontonan, Film Disukai, atau Watchlist
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_log_id'])) {
    $logId = (int) $_POST['delete_log_id'];
    $returnTab = in_array($_POST['return_tab'] ?? '', $validTabs, true) ? $_POST['return_tab'] : 'watch';

    $del = mysqli_prepare($conn, "DELETE FROM interaction_logs WHERE log_id = ? AND user_id = ?");
    mysqli_stmt_bind_param($del, "ii", $logId, $userId);
    mysqli_stmt_execute($del);
    mysqli_stmt_close($del);

    header("Location: riwayat.php?tab=" . urlencode($returnTab) . "&removed=1");
    exit;
}

// Ambil seluruh film aktif dan skor rekomendasi CBF user saat ini
$allActiveMovies = getActiveMovies($conn);
$recResult       = getRecommendationsForUser($conn, $userId, count($allActiveMovies));

$matchMap = [];
foreach ($recResult['items'] as $item) {
    $matchMap[(int)$item['movie_id']] = $item['match_percent'] ?? 85;
}

// Ambil preferensi genre awal user dari tabel users
$stmtUser = mysqli_prepare($conn, "SELECT preferred_genres FROM users WHERE user_id = ? LIMIT 1");
mysqli_stmt_bind_param($stmtUser, "i", $userId);
mysqli_stmt_execute($stmtUser);
$userRow = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtUser));
mysqli_stmt_close($stmtUser);

$preferredGenresRaw = trim($userRow['preferred_genres'] ?? '');

// Ambil seluruh log interaksi user yang terhubung dengan katalog film aktif
$stmtLogs = mysqli_prepare($conn, "
    SELECT il.log_id, il.movie_id, il.interaction_type, il.is_completed, il.created_at,
           m.title, m.genre, m.director, m.release_year, m.poster_theme
    FROM interaction_logs il
    INNER JOIN movies m ON il.movie_id = m.movie_id
    WHERE il.user_id = ? AND m.is_active = 1
    ORDER BY il.created_at DESC
");
mysqli_stmt_bind_param($stmtLogs, "i", $userId);
mysqli_stmt_execute($stmtLogs);
$resLogs = mysqli_stmt_get_result($stmtLogs);

$watchHistory   = [];
$likedMovies    = [];
$watchlistItems = [];
$genreScores    = [];

// Masukkan bobot dasar dari genre onboarding (jika ada)
if ($preferredGenresRaw !== '') {
    $initGenres = array_filter(array_map('trim', explode(',', $preferredGenresRaw)));
    foreach ($initGenres as $g) {
        $genreScores[$g] = ($genreScores[$g] ?? 0.0) + 1.0;
    }
}

while ($row = mysqli_fetch_assoc($resLogs)) {
    $mId = (int)$row['movie_id'];
    $row['match_percent'] = $matchMap[$mId] ?? 85;

    if ($row['interaction_type'] === 'watch') {
        $watchHistory[] = $row;
        $weight = 1.2;
    } elseif ($row['interaction_type'] === 'like') {
        $likedMovies[] = $row;
        $weight = 1.5;
    } else {
        $watchlistItems[] = $row;
        $weight = 1.0;
    }

    // Akumulasi bobot genre untuk visualisasi "Profil Preferensi Konten Anda"
    $movieGenres = array_filter(array_map('trim', explode(',', $row['genre'])));
    foreach ($movieGenres as $mg) {
        $genreScores[$mg] = ($genreScores[$mg] ?? 0.0) + $weight;
    }
}
mysqli_stmt_close($stmtLogs);

// Hitung distribusi persentase top 4 genre untuk grafik batang horizontal
$genreDistribution = [];
if (!empty($genreScores)) {
    arsort($genreScores);
    $topGenres = array_slice($genreScores, 0, 4, true);
    $totalScore = array_sum($topGenres);

    if ($totalScore > 0) {
        $accumulatedPct = 0;
        $keys = array_keys($topGenres);
        $lastKey = end($keys);

        foreach ($topGenres as $gName => $gVal) {
            if ($gName === $lastKey) {
                $pct = max(1, 100 - $accumulatedPct);
            } else {
                $pct = (int) round(($gVal / $totalScore) * 100);
                $accumulatedPct += $pct;
            }
            $genreDistribution[$gName] = $pct;
        }
    }
}

// Tentukan daftar film yang ditampilkan sesuai tab aktif
$displayedList = match ($activeTab) {
    'like'      => $likedMovies,
    'watchlist' => $watchlistItems,
    default     => $watchHistory,
};
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Riwayat &amp; Favorit - CINEFIND</title>
    <link rel="stylesheet" href="assets/css/riwayat.css">
</head>
<body>

    <!-- Top Navigation Bar -->
    <nav class="navbar">
        <div class="nav-left">
            <a href="beranda.php" class="brand-logo">CINEFIND</a>
            <ul class="nav-links">
                <li><a href="beranda.php">Beranda</a></li>
                <li><a href="beranda.php#katalog">Jelajah</a></li>
                <li><a href="riwayat.php" class="active">Riwayat &amp; Favorit</a></li>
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

        <?php if (isset($_GET['removed']) && $_GET['removed'] === '1'): ?>
            <div class="toast-notice">Item berhasil dihapus dan profil preferensi Content-Based Filtering Anda telah diperbarui.</div>
        <?php endif; ?>

        <!-- Ringkasan Profil Preferensi Konten Anda (Transparansi CBF - SRS 3.1) -->
        <section class="profile-summary-card">
            <div class="profile-header">
                <h1>Profil Preferensi Konten Anda</h1>
                <div class="profile-header-actions">
                    <span class="cbf-tag">Bobot preferensi otomatis dari riwayat &amp; interaksi</span>
                    <a href="onboarding.php" class="btn-edit-genre">Atur Genre Awal</a>
                </div>
            </div>

            <?php if (empty($genreDistribution)): ?>
                <p style="color:#94A3B8; font-size:14px;">
                    Belum ada data profil preferensi. Tonton film, klik <strong>Like</strong>, atau pilih genre awal agar sistem membentuk vektor minat Anda.
                </p>
            <?php else: ?>
                <div class="genre-bars-list">
                    <?php foreach ($genreDistribution as $genreName => $percent): ?>
                        <div class="genre-bar-row">
                            <div class="genre-bar-label">
                                <span><?= htmlspecialchars($genreName); ?></span>
                                <span class="pct"><?= $percent; ?>%</span>
                            </div>
                            <div class="bar-track">
                                <div class="bar-fill" style="width: <?= $percent; ?>%;"></div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

        <!-- Navigasi 3 Tab: Riwayat Tontonan | Film Disukai | Watchlist -->
        <div class="tabs-bar">
            <a href="riwayat.php?tab=watch" class="tab-link <?= $activeTab === 'watch' ? 'active' : ''; ?>">
                Riwayat Tontonan
                <span class="tab-count"><?= count($watchHistory); ?></span>
            </a>

            <a href="riwayat.php?tab=like" class="tab-link <?= $activeTab === 'like' ? 'active' : ''; ?>">
                Film Disukai
                <span class="tab-count"><?= count($likedMovies); ?></span>
            </a>

            <a href="riwayat.php?tab=watchlist" class="tab-link <?= $activeTab === 'watchlist' ? 'active' : ''; ?>">
                Watchlist
                <span class="tab-count"><?= count($watchlistItems); ?></span>
            </a>
        </div>

        <!-- Grid Daftar Film sesuai Tab Aktif -->
        <?php if (empty($displayedList)): ?>
            <div class="empty-state-box">
                <h3>
                    <?php if ($activeTab === 'like'): ?>
                        Belum Ada Film yang Disukai
                    <?php elseif ($activeTab === 'watchlist'): ?>
                        Daftar Watchlist Masih Kosong
                    <?php else: ?>
                        Belum Ada Riwayat Tontonan
                    <?php endif; ?>
                </h3>
                <p>Jelajahi katalog film dan berinteraksi untuk memperkaya rekomendasi personal Anda.</p>
                <a href="beranda.php" class="btn-explore">Jelajahi Film di Beranda</a>
            </div>
        <?php else: ?>
            <div class="movie-grid">
                <?php foreach ($displayedList as $item): ?>
                    <div class="movie-card">
                        <a href="detail_film.php?id=<?= $item['movie_id']; ?>" class="card-poster-link">
                            <div class="poster-box theme-<?= htmlspecialchars($item['poster_theme']); ?>">
                                <div class="poster-top">
                                    <?php if ($activeTab === 'watch'): ?>
                                        <span class="status-pill <?= (int)$item['is_completed'] === 1 ? 'done' : ''; ?>">
                                            <?= (int)$item['is_completed'] === 1 ? '✓ Selesai' : 'Sedang Ditonton'; ?>
                                        </span>
                                    <?php endif; ?>
                                    <span class="poster-year"><?= htmlspecialchars($item['release_year']); ?></span>
                                </div>

                                <div class="poster-center-title"><?= htmlspecialchars($item['title']); ?></div>

                                <div>
                                    <span class="badge-match"><?= $item['match_percent']; ?>% Match</span>
                                </div>
                            </div>

                            <?php if ($activeTab === 'watch'): ?>
                                <div class="watch-progress-bar">
                                    <div class="watch-progress-fill" style="width: <?= (int)$item['is_completed'] === 1 ? '100%' : '35%'; ?>;"></div>
                                </div>
                            <?php endif; ?>
                        </a>

                        <div class="card-body">
                            <a href="detail_film.php?id=<?= $item['movie_id']; ?>" class="card-title">
                                <?= htmlspecialchars($item['title']); ?>
                            </a>
                            <div class="card-genre"><?= htmlspecialchars($item['genre']); ?></div>

                            <div class="card-footer-action">
                                <span class="log-date"><?= date('d M Y', strtotime($item['created_at'])); ?></span>
                                <form action="riwayat.php?tab=<?= htmlspecialchars($activeTab); ?>" method="POST" style="display:inline;">
                                    <input type="hidden" name="delete_log_id" value="<?= (int)$item['log_id']; ?>">
                                    <input type="hidden" name="return_tab" value="<?= htmlspecialchars($activeTab); ?>">
                                    <button type="submit" class="btn-remove-item">Hapus</button>
                                </form>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

    </main>

</body>
</html>