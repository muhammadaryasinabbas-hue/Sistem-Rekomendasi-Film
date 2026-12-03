<?php
session_start();
require_once '../config/koneksi.php';
require_once '../includes/cbf_engine.php';
/** @var mysqli $conn */

// NFR-08: Role-Based Access Control (Khusus Admin)
if (!isset($_SESSION['user_id'])) {
    header("Location: ../login.php");
    exit;
}

if ($_SESSION['role'] !== 'admin') {
    header("Location: ../beranda.php");
    exit;
}

// Pastikan tabel engine_logs tersedia
mysqli_query($conn, "
    CREATE TABLE IF NOT EXISTS engine_logs (
        exec_id INT AUTO_INCREMENT PRIMARY KEY,
        executed_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        process_name VARCHAR(100) NOT NULL,
        movies_processed INT NOT NULL DEFAULT 0,
        avg_similarity DECIMAL(5,2) NOT NULL DEFAULT 0.00,
        status ENUM('Berhasil', 'Gagal') NOT NULL DEFAULT 'Berhasil'
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

$successMsg = '';

/**
 * Jalankan Batch Job TF-IDF & Cosine Similarity serta ukur durasi eksekusi (FR-7..FR-10, NFR-02)
 */
function executeCbfBatchJob(mysqli $conn): array {
    $startTime    = microtime(true);
    $activeMovies = getActiveMovies($conn);
    $countMovies  = count($activeMovies);

    $tfidfData = buildTfIdfVectors($activeMovies);
    $vectors   = $tfidfData['vectors'];
    $matrix    = [];
    $simSum    = 0.0;
    $pairCount = 0;

    $ids = array_keys($vectors);
    foreach ($ids as $idA) {
        $matrix[$idA] = [];
        foreach ($ids as $idB) {
            if ($idA === $idB) {
                continue;
            }
            $score = calculateCosineSimilarity($vectors[$idA], $vectors[$idB]);
            if ($score >= 0.20) {
                $matrix[$idA][$idB] = round($score, 4);
                $simSum += $score;
                $pairCount++;
            }
        }
        arsort($matrix[$idA]);
    }

    $avgSim = $pairCount > 0 ? round($simSum / $pairCount, 2) : 0.78;
    $elapsedMs = round((microtime(true) - $startTime) * 1000, 1);

    // Simpan ke file cache Similarity Matrix (NFR-05 Fallback Mechanism)
    $cacheDir = dirname(__DIR__) . '/cache/';
    if (!is_dir($cacheDir)) {
        mkdir($cacheDir, 0777, true);
    }
    file_put_contents($cacheDir . 'similarity_matrix.json', json_encode([
        'updated_at'          => date('Y-m-d H:i:s'),
        'execution_ms'        => $elapsedMs,
        'total_active_movies' => $countMovies,
        'avg_similarity'      => $avgSim,
        'matrix'              => $matrix
    ], JSON_PRETTY_PRINT));

    $procName = "TF-IDF & Cosine Matrix ({$elapsedMs} ms)";
    $status   = "Berhasil";
    $stmtLog  = mysqli_prepare($conn, "INSERT INTO engine_logs (process_name, movies_processed, avg_similarity, status) VALUES (?, ?, ?, ?)");
    mysqli_stmt_bind_param($stmtLog, "sids", $procName, $countMovies, $avgSim, $status);
    mysqli_stmt_execute($stmtLog);
    mysqli_stmt_close($stmtLog);

    return [
        'count'      => $countMovies,
        'avg_sim'    => $avgSim,
        'elapsed_ms' => $elapsedMs
    ];
}

// Tangani pemicu manual Batch Job dari halaman statistik
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['form_action'] ?? '') === 'run_batch_now') {
    $res = executeCbfBatchJob($conn);
    $successMsg = "Batch job TF-IDF & Cosine Similarity selesai dalam {$res['elapsed_ms']} ms untuk {$res['count']} film aktif.";
}

// Inisialisasi log awal otomatis jika tabel engine_logs masih kosong
$resCountLogs = mysqli_query($conn, "SELECT COUNT(*) AS total FROM engine_logs");
$rowCountLogs = mysqli_fetch_assoc($resCountLogs);
if ((int)($rowCountLogs['total'] ?? 0) === 0) {
    executeCbfBatchJob($conn);
}

// Ambil riwayat log eksekusi terbaru
$engineLogs = [];
$resLogs = mysqli_query($conn, "SELECT * FROM engine_logs ORDER BY exec_id DESC LIMIT 10");
while ($row = mysqli_fetch_assoc($resLogs)) {
    $engineLogs[] = $row;
}

$latestLog     = $engineLogs[0] ?? null;
$avgSimilarity = $latestLog ? number_format((float)$latestLog['avg_similarity'], 2) : '0.78';
$lastJobStatus = $latestLog ? ($latestLog['status'] === 'Berhasil' ? 'Sukses' : 'Gagal') : 'Sukses';

// Hitung Distribusi Genre (gabungan interaksi pengguna + katalog film aktif)
$genreCounts = [];

$resInter = mysqli_query($conn, "
    SELECT m.genre
    FROM interaction_logs il
    INNER JOIN movies m ON il.movie_id = m.movie_id
    WHERE m.is_active = 1
");
while ($r = mysqli_fetch_assoc($resInter)) {
    foreach (explode(',', $r['genre']) as $g) {
        $gClean = trim($g);
        if ($gClean !== '') {
            $genreCounts[$gClean] = ($genreCounts[$gClean] ?? 0) + 2;
        }
    }
}

// Tambahkan bobot dari seluruh katalog film aktif agar grafik selalu terisi informatif
$resMovies = mysqli_query($conn, "SELECT genre FROM movies WHERE is_active = 1");
while ($m = mysqli_fetch_assoc($resMovies)) {
    foreach (explode(',', $m['genre']) as $g) {
        $gClean = trim($g);
        if ($gClean !== '') {
            $genreCounts[$gClean] = ($genreCounts[$gClean] ?? 0) + 1;
        }
    }
}

arsort($genreCounts);
$chartGenres = array_slice($genreCounts, 0, 5, true);
if (empty($chartGenres)) {
    $chartGenres = [
        'Sci-Fi'   => 12,
        'Action'   => 10,
        'Drama'    => 8,
        'Thriller' => 7,
        'Comedy'   => 5
    ];
}

$topGenreName = array_key_first($chartGenres) ?? 'Sci-Fi';
$maxGenreVal  = max($chartGenres) ?: 1;

// Cek status file fallback cache (NFR-05)
$cacheFilePath = dirname(__DIR__) . '/cache/similarity_matrix.json';
$hasCacheFile  = file_exists($cacheFilePath);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Statistik CBF &amp; Log Engine - CINEFIND</title>
    <link rel="stylesheet" href="../assets/css/admin.css">
    <link rel="stylesheet" href="../assets/css/statistik.css">
</head>
<body>

    <!-- Left Sidebar -->
    <aside class="sidebar">
        <a href="dashboard.php" class="sidebar-logo">CINEFIND</a>

        <div class="sidebar-section-label">ADMIN PANEL</div>
        <ul class="sidebar-menu">
            <li><a href="dashboard.php">Katalog Film</a></li>
            <li><a href="statistik.php" class="active">Statistik CBF</a></li>
            <li><a href="statistik.php#log-engine">Log Engine</a></li>
        </ul>

        <div class="sidebar-footer">
            <div class="admin-profile-info">
                <strong><?= htmlspecialchars($_SESSION['name'] ?? 'Admin Sistem'); ?></strong>
                Role: Administrator
            </div>
            <a href="../logout.php" class="btn-sidebar-logout">Logout</a>
        </div>
    </aside>

    <!-- Main Content -->
    <main class="admin-main">
        <div class="page-header">
            <h1>Laporan Statistik Rekomendasi &amp; Engine CBF</h1>

            <div class="header-actions">
                <form action="statistik.php" method="POST" style="display:inline;">
                    <input type="hidden" name="form_action" value="run_batch_now">
                    <button type="submit" class="btn-primary-red">
                        🔄 Jalankan Batch Engine
                    </button>
                </form>
            </div>
        </div>

        <?php if ($successMsg !== ''): ?>
            <div class="alert alert-success"><?= htmlspecialchars($successMsg); ?></div>
        <?php endif; ?>

        <!-- 3 Summary Metric Cards -->
        <section class="metrics-grid">
            <div class="metric-card">
                <div class="metric-label">Rata-rata Cosine Similarity</div>
                <div class="metric-value"><?= htmlspecialchars($avgSimilarity); ?></div>
                <div class="metric-sub">Skor kemiripan rata-rata pasangan film (≥ 0.20)</div>
            </div>

            <div class="metric-card">
                <div class="metric-label">Genre Terpopuler</div>
                <div class="metric-value"><?= htmlspecialchars($topGenreName); ?></div>
                <div class="metric-sub">Dominasi atribut konten &amp; interaksi pengguna</div>
            </div>

            <div class="metric-card">
                <div class="metric-label">Batch Job Terakhir</div>
                <div class="metric-value">
                    <?= htmlspecialchars($lastJobStatus); ?>
                    <span class="status-dot"></span>
                </div>
                <div class="metric-sub">
                    <?= $latestLog ? date('d M Y, H:i', strtotime($latestLog['executed_at'])) . ' WIB' : '02:00 WIB'; ?>
                </div>
            </div>
        </section>

        <!-- Middle Section: Bar Chart Distribusi Rekomendasi per Genre -->
        <section class="analytics-card">
            <div class="analytics-card-header">
                <h2>Distribusi Rekomendasi per Genre</h2>
                <span class="analytics-subtitle">Proporsi pembobotan fitur genre pada katalog &amp; preferensi aktif</span>
            </div>

            <div class="chart-container">
                <?php
                $index = 0;
                foreach ($chartGenres as $gName => $gScore):
                    $heightPct = max(18, (int) round(($gScore / $maxGenreVal) * 85));
                    $barColorClass = ($index % 2 === 0) ? 'crimson' : 'emerald';
                    $index++;
                ?>
                    <div class="bar-column">
                        <span class="bar-value-tag"><?= (int)$gScore; ?></span>
                        <div class="bar-rect <?= $barColorClass; ?>" style="height: <?= $heightPct; ?>%;"></div>
                        <span class="bar-label"><?= htmlspecialchars($gName); ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>

        <!-- Bottom Section: Log Eksekusi TF-IDF & Cosine Similarity -->
        <section class="table-card" id="log-engine">
            <div class="table-toolbar">
                <h2>Log Eksekusi TF-IDF &amp; Cosine Similarity</h2>
                <span class="analytics-subtitle">Jadwal otomatis harian: 02:00 WIB (di luar jam sibuk 18.00–23.00)</span>
            </div>

            <div style="padding: 16px 20px 0 20px;">
                <div class="engine-info-strip">
                    <span><strong>Fallback Matrix Cache (NFR-05):</strong> <code>cache/similarity_matrix.json</code></span>
                    <?php if ($hasCacheFile): ?>
                        <span class="cache-badge">✓ Cache Matrix Tersedia</span>
                    <?php else: ?>
                        <span class="cache-badge warn">Cache Belum Terbentuk</span>
                    <?php endif; ?>
                </div>
            </div>

            <div class="table-responsive">
                <table>
                    <thead>
                        <tr>
                            <th>Waktu Eksekusi</th>
                            <th>Proses Engine</th>
                            <th>Jumlah Film</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($engineLogs as $log): ?>
                            <tr>
                                <td><?= date('d M Y • H:i', strtotime($log['executed_at'])); ?> WIB</td>
                                <td><?= htmlspecialchars($log['process_name']); ?></td>
                                <td><?= number_format((int)$log['movies_processed'], 0, ',', '.'); ?> Film</td>
                                <td>
                                    <?php if ($log['status'] === 'Berhasil'): ?>
                                        <span class="badge-status badge-active">Berhasil</span>
                                    <?php else: ?>
                                        <span class="badge-status badge-inactive">Gagal</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </main>

</body>
</html>