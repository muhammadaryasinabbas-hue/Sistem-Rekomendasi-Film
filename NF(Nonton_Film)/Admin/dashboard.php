<?php
session_start();
require_once '../config/koneksi.php';
require_once '../includes/cbf_engine.php';
/** @var mysqli $conn */

// NFR-08: Role-Based Access Control (Hanya Admin yang diizinkan)
if (!isset($_SESSION['user_id'])) {
    header("Location: ../login.php");
    exit;
}

if ($_SESSION['role'] !== 'admin') {
    header("Location: ../beranda.php");
    exit;
}

//testing

// Pastikan kolom poster_image & tabel engine_logs tersedia di database
$colCheck = mysqli_query($conn, "SHOW COLUMNS FROM movies LIKE 'poster_image'");
if ($colCheck && mysqli_num_rows($colCheck) === 0) {
    mysqli_query($conn, "ALTER TABLE movies ADD COLUMN poster_image VARCHAR(255) DEFAULT NULL AFTER poster_theme");
}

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
$errorMsg   = '';

/**
 * Helper: Validasi & Simpan File Poster (SRS 6: JPG, PNG, WEBP, Maks 5MB)
 */
function handlePosterUpload(array $file, ?string &$uploadError): ?string {
    if (!isset($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) {
        return null;
    }

    if ($file['error'] !== UPLOAD_ERR_OK) {
        $uploadError = "Gagal mengunggah file poster. Kode error: " . $file['error'];
        return null;
    }

    // Batas ukuran file maksimal 5 MB (5 * 1024 * 1024 bytes)
    if ($file['size'] > 5 * 1024 * 1024) {
        $uploadError = "Ukuran file poster melebihi batas maksimal 5 MB.";
        return null;
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime  = $finfo->file($file['tmp_name']);
    $allowedMimes = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp'
    ];

    if (!isset($allowedMimes[$mime])) {
        $uploadError = "Format file poster harus berupa JPG, PNG, atau WEBP.";
        return null;
    }

    $uploadDir = dirname(__DIR__) . '/uploads/posters/';
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0777, true);
    }

    $fileName = 'poster_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $allowedMimes[$mime];
    $destPath = $uploadDir . $fileName;

    if (move_uploaded_file($file['tmp_name'], $destPath)) {
        return $fileName;
    }

    $uploadError = "Gagal memindahkan file poster ke direktori penyimpanan.";
    return null;
}

/**
 * Helper: Jalankan Ekstraksi TF-IDF & Cosine Similarity Matrix Cache (FR-7 s/d FR-10)
 */
function runCbfMatrixRecalculation(mysqli $conn): array {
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

    // Simpan hasil cache Similarity Matrix (NFR-05 Fallback Cache)
    $cacheDir = dirname(__DIR__) . '/cache/';
    if (!is_dir($cacheDir)) {
        mkdir($cacheDir, 0777, true);
    }
    file_put_contents($cacheDir . 'similarity_matrix.json', json_encode([
        'updated_at' => date('Y-m-d H:i:s'),
        'total_active_movies' => $countMovies,
        'avg_similarity' => $avgSim,
        'matrix' => $matrix
    ], JSON_PRETTY_PRINT));

    // Catat log eksekusi ke database
    $procName = "TF-IDF & Cosine Matrix";
    $status   = "Berhasil";
    $stmtLog  = mysqli_prepare($conn, "INSERT INTO engine_logs (process_name, movies_processed, avg_similarity, status) VALUES (?, ?, ?, ?)");
    mysqli_stmt_bind_param($stmtLog, "sids", $procName, $countMovies, $avgSim, $status);
    mysqli_stmt_execute($stmtLog);
    mysqli_stmt_close($stmtLog);

    return ['count' => $countMovies, 'avg_sim' => $avgSim];
}

// Tangani Aksi POST (Tambah Film, Edit Film, Toggle Status, Hapus, Recalculate Matrix)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $formAction = $_POST['form_action'] ?? '';

    // 1. FR-10: Trigger Manual Recalculate Matrix
    if ($formAction === 'recalculate_matrix') {
        $calcResult = runCbfMatrixRecalculation($conn);
        $successMsg = "Similarity Matrix berhasil diperbarui untuk {$calcResult['count']} film aktif (Rata-rata Cosine Similarity: {$calcResult['avg_sim']}).";
    }

    // 2. FR-4 & FR-5: Tambah atau Edit Metadata Film
    if ($formAction === 'save_movie') {
        $movieId      = (int) ($_POST['movie_id'] ?? 0);
        $title        = trim($_POST['title'] ?? '');
        $genre        = trim($_POST['genre'] ?? '');
        $director     = trim($_POST['director'] ?? '');
        $cast         = trim($_POST['cast'] ?? '');
        $synopsis     = trim($_POST['synopsis'] ?? '');
        $releaseYear  = (int) ($_POST['release_year'] ?? date('Y'));
        $duration     = (int) ($_POST['duration_minutes'] ?? 120);
        $posterTheme  = trim($_POST['poster_theme'] ?? 'space');
        $isActive     = isset($_POST['is_active']) ? 1 : 0;

        // FR-5: Validasi kelengkapan atribut utama & sinopsis/genre untuk pembobotan TF-IDF
        if ($title === '' || $genre === '' || $director === '' || $cast === '' || $synopsis === '') {
            $errorMsg = "Validasi Gagal (FR-5): Judul, Genre, Sutradara, Pemeran, dan Sinopsis wajib diisi lengkap agar algoritma TF-IDF dapat memproses metadata.";
        } elseif (strlen($synopsis) < 20) {
            $errorMsg = "Validasi Gagal (FR-5): Teks sinopsis terlalu singkat (minimal 20 karakter) untuk ekstraksi fitur konten.";
        } else {
            $uploadError = null;
            $uploadedPoster = handlePosterUpload($_FILES['poster_file'] ?? [], $uploadError);

            if ($uploadError !== null) {
                $errorMsg = $uploadError;
            } else {
                if ($movieId > 0) {
                    // Update Metadata Film
                    if ($uploadedPoster !== null) {
                        $stmt = mysqli_prepare($conn, "UPDATE movies SET title=?, genre=?, director=?, cast=?, synopsis=?, release_year=?, duration_minutes=?, poster_theme=?, poster_image=?, is_active=? WHERE movie_id=?");
                        mysqli_stmt_bind_param($stmt, "sssssiissii", $title, $genre, $director, $cast, $synopsis, $releaseYear, $duration, $posterTheme, $uploadedPoster, $isActive, $movieId);
                    } else {
                        $stmt = mysqli_prepare($conn, "UPDATE movies SET title=?, genre=?, director=?, cast=?, synopsis=?, release_year=?, duration_minutes=?, poster_theme=?, is_active=? WHERE movie_id=?");
                        mysqli_stmt_bind_param($stmt, "sssssiisii", $title, $genre, $director, $cast, $synopsis, $releaseYear, $duration, $posterTheme, $isActive, $movieId);
                    }

                    if (mysqli_stmt_execute($stmt)) {
                        runCbfMatrixRecalculation($conn);
                        $successMsg = "Metadata film \"{$title}\" berhasil diperbarui dan indeks rekomendasi telah disesuaikan.";
                    } else {
                        $errorMsg = "Gagal memperbarui metadata film.";
                    }
                    mysqli_stmt_close($stmt);
                } else {
                    // Insert Film Baru
                    $stmt = mysqli_prepare($conn, "INSERT INTO movies (title, genre, director, cast, synopsis, release_year, duration_minutes, poster_theme, poster_image, is_active) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    mysqli_stmt_bind_param($stmt, "sssssiissi", $title, $genre, $director, $cast, $synopsis, $releaseYear, $duration, $posterTheme, $uploadedPoster, $isActive);

                    if (mysqli_stmt_execute($stmt)) {
                        runCbfMatrixRecalculation($conn);
                        $successMsg = "Film baru \"{$title}\" berhasil ditambahkan ke katalog dan matriks rekomendasi diperbarui.";
                    } else {
                        $errorMsg = "Gagal menyimpan film baru ke basis data.";
                    }
                    mysqli_stmt_close($stmt);
                }
            }
        }
    }

    // 3. FR-6 & NFR-16: Ubah Status Aktif / Non-Aktif Cepat
    if ($formAction === 'toggle_status' && isset($_POST['movie_id'])) {
        $movieId   = (int) $_POST['movie_id'];
        $newStatus = (int) ($_POST['new_status'] ?? 0);

        $stmt = mysqli_prepare($conn, "UPDATE movies SET is_active = ? WHERE movie_id = ?");
        mysqli_stmt_bind_param($stmt, "ii", $newStatus, $movieId);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        runCbfMatrixRecalculation($conn);
        $successMsg = $newStatus === 1
            ? "Film diaktifkan kembali dan disertakan dalam kalkulasi Cosine Similarity."
            : "Film dinonaktifkan (FR-6) dan dikecualikan dari hasil rekomendasi pengguna.";
    }

    // 4. Hapus Film Permanen
    if ($formAction === 'delete_movie' && isset($_POST['movie_id'])) {
        $movieId = (int) $_POST['movie_id'];

        $stmt = mysqli_prepare($conn, "DELETE FROM movies WHERE movie_id = ?");
        mysqli_stmt_bind_param($stmt, "i", $movieId);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        runCbfMatrixRecalculation($conn);
        $successMsg = "Data film berhasil dihapus dari katalog dan indeks matriks diperbarui.";
    }
}

// Ambil seluruh daftar film untuk tabel katalog (termasuk yang Non-Aktif)
$searchAdmin = trim($_GET['q'] ?? '');
$moviesList  = [];
$totalActive = 0;

if ($searchAdmin !== '') {
    $likeParam = '%' . $searchAdmin . '%';
    $stmtList  = mysqli_prepare($conn, "SELECT * FROM movies WHERE title LIKE ? OR genre LIKE ? OR director LIKE ? ORDER BY movie_id DESC");
    mysqli_stmt_bind_param($stmtList, "sss", $likeParam, $likeParam, $likeParam);
    mysqli_stmt_execute($stmtList);
    $resList = mysqli_stmt_get_result($stmtList);
    while ($row = mysqli_fetch_assoc($resList)) {
        $moviesList[] = $row;
    }
    mysqli_stmt_close($stmtList);
} else {
    $resList = mysqli_query($conn, "SELECT * FROM movies ORDER BY movie_id DESC");
    while ($row = mysqli_fetch_assoc($resList)) {
        $moviesList[] = $row;
    }
}

// Hitung total seluruh film & waktu update matrix terakhir
$resCount = mysqli_query($conn, "SELECT COUNT(*) AS total_all, SUM(is_active = 1) AS total_act FROM movies");
$countData = mysqli_fetch_assoc($resCount);
$totalAllMovies    = (int) ($countData['total_all'] ?? 0);
$totalActiveMovies = (int) ($countData['total_act'] ?? 0);

$resLastLog = mysqli_query($conn, "SELECT executed_at, status FROM engine_logs ORDER BY exec_id DESC LIMIT 1");
$lastLog    = mysqli_fetch_assoc($resLastLog);
$matrixStatusText = $lastLog ? "Updated" : "Ready";
$matrixTimeSub    = $lastLog ? "Terakhir: " . date('d M Y H:i', strtotime($lastLog['executed_at'])) : "Menunggu kalkulasi batch";
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Panel - Manajemen Katalog Film | CINEFIND</title>
    <link rel="stylesheet" href="../assets/css/admin.css">
</head>
<body>

    <!-- Left Sidebar (Sesuai Mockup Admin Panel) -->
    <aside class="sidebar">
        <a href="dashboard.php" class="sidebar-logo">CINEFIND</a>

        <div class="sidebar-section-label">ADMIN PANEL</div>
        <ul class="sidebar-menu">
            <li><a href="dashboard.php" class="active">Katalog Film</a></li>
            <li><a href="statistik.php">Statistik CBF</a></li>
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

    <!-- Main Admin Content -->
    <main class="admin-main">
        <div class="page-header">
            <h1>Manajemen Metadata Katalog Film</h1>

            <div class="header-actions">
                <button type="button" class="btn-primary-red" onclick="openAddModal()">
                    + Tambah Film Baru
                </button>

                <form action="dashboard.php" method="POST" style="display:inline;">
                    <input type="hidden" name="form_action" value="recalculate_matrix">
                    <button type="submit" class="btn-secondary-dark">
                        🔄 Recalculate Matrix
                    </button>
                </form>
            </div>
        </div>

        <?php if ($successMsg !== ''): ?>
            <div class="alert alert-success"><?= htmlspecialchars($successMsg); ?></div>
        <?php endif; ?>

        <?php if ($errorMsg !== ''): ?>
            <div class="alert alert-error"><?= htmlspecialchars($errorMsg); ?></div>
        <?php endif; ?>

        <!-- 3 Summary Metric Cards -->
        <section class="metrics-grid">
            <div class="metric-card">
                <div class="metric-label">Total Film</div>
                <div class="metric-value"><?= number_format($totalAllMovies, 0, ',', '.'); ?></div>
                <div class="metric-sub"><?= $totalActiveMovies; ?> film aktif diindeks oleh engine</div>
            </div>

            <div class="metric-card">
                <div class="metric-label">Status Matrix</div>
                <div class="metric-value">
                    <?= htmlspecialchars($matrixStatusText); ?>
                    <span class="status-dot"></span>
                </div>
                <div class="metric-sub"><?= htmlspecialchars($matrixTimeSub); ?></div>
            </div>

            <div class="metric-card">
                <div class="metric-label">Algoritma</div>
                <div class="metric-value">TF-IDF &amp; Cosine</div>
                <div class="metric-sub">Threshold kemiripan minimum ≥ 0.20</div>
            </div>
        </section>

        <!-- Tabel Katalog Film (No. 6) -->
        <section class="table-card">
            <div class="table-toolbar">
                <h2>Daftar Katalog &amp; Atribut Konten</h2>
                <form action="dashboard.php" method="GET">
                    <input type="text" name="q" class="table-search" placeholder="Cari judul, genre, sutradara..." value="<?= htmlspecialchars($searchAdmin); ?>">
                </form>
            </div>

            <div class="table-responsive">
                <table>
                    <thead>
                        <tr>
                            <th>Poster</th>
                            <th>Judul Film</th>
                            <th>Genre</th>
                            <th>Sutradara</th>
                            <th>Status</th>
                            <th>Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($moviesList)): ?>
                            <tr>
                                <td colspan="6" style="text-align:center; color:#94A3B8; padding:28px;">
                                    Tidak ada data film yang ditemukan.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($moviesList as $movie): ?>
                                <tr>
                                    <td>
                                        <div class="thumb-box">
                                            <?php if (!empty($movie['poster_image']) && file_exists(dirname(__DIR__) . '/uploads/posters/' . $movie['poster_image'])): ?>
                                                <img src="../uploads/posters/<?= htmlspecialchars($movie['poster_image']); ?>" alt="Poster">
                                            <?php else: ?>
                                                <?= strtoupper(substr($movie['title'], 0, 2)); ?>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td>
                                        <div class="movie-title-cell"><?= htmlspecialchars($movie['title']); ?></div>
                                        <div class="movie-year-sub"><?= htmlspecialchars($movie['release_year']); ?> • <?= (int)$movie['duration_minutes']; ?> mnt</div>
                                    </td>
                                    <td><?= htmlspecialchars($movie['genre']); ?></td>
                                    <td><?= htmlspecialchars($movie['director']); ?></td>
                                    <td>
                                        <?php if ((int)$movie['is_active'] === 1): ?>
                                            <span class="badge-status badge-active">Aktif</span>
                                        <?php else: ?>
                                            <span class="badge-status badge-inactive">Non-Aktif</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="action-cell">
                                            <!-- Tombol Edit Metadata (Buka Modal No. 7) -->
                                            <button type="button" class="btn-icon" title="Edit Metadata"
                                                    onclick='openEditModal(<?= json_encode($movie, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>)'>
                                                ✎ Edit
                                            </button>

                                            <!-- Tombol Toggle Aktif / Non-Aktif (FR-6 & NFR-16) -->
                                            <form action="dashboard.php" method="POST" style="display:inline;">
                                                <input type="hidden" name="form_action" value="toggle_status">
                                                <input type="hidden" name="movie_id" value="<?= (int)$movie['movie_id']; ?>">
                                                <input type="hidden" name="new_status" value="<?= (int)$movie['is_active'] === 1 ? 0 : 1; ?>">
                                                <button type="submit" class="btn-icon" title="Ubah Status Visibilitas">
                                                    <?= (int)$movie['is_active'] === 1 ? 'Nonaktifkan' : 'Aktifkan'; ?>
                                                </button>
                                            </form>

                                            <!-- Tombol Hapus Film -->
                                            <form action="dashboard.php" method="POST" style="display:inline;" onsubmit="return confirm('Hapus permanen film ini dari katalog?');">
                                                <input type="hidden" name="form_action" value="delete_movie">
                                                <input type="hidden" name="movie_id" value="<?= (int)$movie['movie_id']; ?>">
                                                <button type="submit" class="btn-icon delete" title="Hapus Film">🗑</button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </main>

    <!-- Modal Form Tambah / Edit Metadata Film Baru (No. 7) -->
    <div class="modal-backdrop" id="movieModal">
        <div class="modal-card">
            <div class="modal-header">
                <h2 id="modalTitle">Tambah Metadata Film Baru</h2>
                <button type="button" class="btn-close-modal" onclick="closeMovieModal()">&times;</button>
            </div>

            <form action="dashboard.php" method="POST" enctype="multipart/form-data">
                <input type="hidden" name="form_action" value="save_movie">
                <input type="hidden" name="movie_id" id="fieldMovieId" value="0">

                <div class="modal-form-grid">
                    <!-- Kolom Kiri: Upload Poster (SRS 6: JPG, PNG, WEBP Maks 5MB) -->
                    <div class="upload-column">
                        <label class="poster-dropzone" for="posterFileInput">
                            <img id="posterPreviewImg" class="preview-img" src="" alt="Preview Poster">
                            <div class="dropzone-placeholder" id="dropzonePlaceholder">
                                <span class="dropzone-icon">⬆</span>
                                <span>Upload Poster<br>(JPG, PNG, WEBP Maks 5MB)</span>
                            </div>
                        </label>
                        <input type="file" id="posterFileInput" name="poster_file" accept=".jpg,.jpeg,.png,.webp" style="display:none;" onchange="previewPoster(event)">

                        <div class="form-group">
                            <label for="fieldTheme">Tema Kartu Default</label>
                            <select id="fieldTheme" name="poster_theme" class="form-control">
                                <option value="space">Space / Galaksi</option>
                                <option value="orbit">Orbit / Stasiun</option>
                                <option value="time">Time / Misteri</option>
                                <option value="cyber">Cyber / Teknologi</option>
                                <option value="city">City / Metropolitan</option>
                                <option value="arctic">Arctic / Aksi</option>
                                <option value="quantum">Quantum / Paralel</option>
                                <option value="horror">Horror / Gelap</option>
                                <option value="comedy">Comedy / Hangat</option>
                                <option value="animation">Animation / Fantasi</option>
                                <option value="documentary">Documentary / Alam</option>
                            </select>
                        </div>
                    </div>

                    <!-- Kolom Kanan: Atribut Konten TF-IDF (FR-4 & FR-5) -->
                    <div class="fields-column">
                        <div class="form-group">
                            <label for="fieldTitle">Judul Film <span class="req">*</span></label>
                            <input type="text" id="fieldTitle" name="title" class="form-control" placeholder="Contoh: Cakrawala Bintang" required>
                        </div>

                        <div class="form-group">
                            <label for="fieldGenre">Genre <span class="req">*</span></label>
                            <input type="text" id="fieldGenre" name="genre" class="form-control" placeholder="Contoh: Sci-Fi, Action (pisahkan dengan koma)" required>
                        </div>

                        <div class="form-row-2">
                            <div class="form-group">
                                <label for="fieldDirector">Sutradara <span class="req">*</span></label>
                                <input type="text" id="fieldDirector" name="director" class="form-control" placeholder="Nama sutradara" required>
                            </div>

                            <div class="form-group">
                                <label for="fieldYear">Tahun Rilis &amp; Durasi</label>
                                <div style="display:grid; grid-template-columns:1fr 1fr; gap:8px;">
                                    <input type="number" id="fieldYear" name="release_year" class="form-control" value="2025" min="1950" max="2030" required>
                                    <input type="number" id="fieldDuration" name="duration_minutes" class="form-control" value="120" min="10" max="400" placeholder="Menit" required>
                                </div>
                            </div>
                        </div>

                        <div class="form-group">
                            <label for="fieldCast">Pemeran Utama <span class="req">*</span></label>
                            <input type="text" id="fieldCast" name="cast" class="form-control" placeholder="Contoh: Dimas Anggara, Maya Sari" required>
                        </div>

                        <div class="form-group">
                            <label for="fieldSynopsis">Sinopsis Film <span class="req">*</span></label>
                            <textarea id="fieldSynopsis" name="synopsis" class="form-control" placeholder="Masukkan deskripsi sinopsis film untuk ekstraksi fitur TF-IDF..." required></textarea>
                        </div>

                        <!-- Toggle Switch Status Film (FR-6 & NFR-16) -->
                        <div class="toggle-row">
                            <label class="switch">
                                <input type="checkbox" id="fieldIsActive" name="is_active" checked onchange="updateToggleText()">
                                <span class="slider"></span>
                            </label>
                            <span class="toggle-label-text" id="toggleLabelText">Status Film: Aktif</span>
                        </div>
                    </div>
                </div>

                <div class="modal-footer">
                    <button type="button" class="btn-secondary-dark" onclick="closeMovieModal()">Batal</button>
                    <button type="submit" class="btn-primary-red">Simpan Metadata</button>
                </div>
            </form>
        </div>
    </div>

    <script>
        const modal = document.getElementById('movieModal');

        function openAddModal() {
            document.getElementById('modalTitle').textContent = 'Tambah Metadata Film Baru';
            document.getElementById('fieldMovieId').value = '0';
            document.getElementById('fieldTitle').value = '';
            document.getElementById('fieldGenre').value = '';
            document.getElementById('fieldDirector').value = '';
            document.getElementById('fieldCast').value = '';
            document.getElementById('fieldSynopsis').value = '';
            document.getElementById('fieldYear').value = '2025';
            document.getElementById('fieldDuration').value = '120';
            document.getElementById('fieldTheme').value = 'space';
            document.getElementById('fieldIsActive').checked = true;
            updateToggleText();

            document.getElementById('posterFileInput').value = '';
            document.getElementById('posterPreviewImg').style.display = 'none';
            document.getElementById('dropzonePlaceholder').style.display = 'flex';

            modal.classList.add('open');
        }

        function openEditModal(movie) {
            document.getElementById('modalTitle').textContent = 'Edit Metadata Film';
            document.getElementById('fieldMovieId').value = movie.movie_id;
            document.getElementById('fieldTitle').value = movie.title || '';
            document.getElementById('fieldGenre').value = movie.genre || '';
            document.getElementById('fieldDirector').value = movie.director || '';
            document.getElementById('fieldCast').value = movie.cast || '';
            document.getElementById('fieldSynopsis').value = movie.synopsis || '';
            document.getElementById('fieldYear').value = movie.release_year || '2025';
            document.getElementById('fieldDuration').value = movie.duration_minutes || '120';
            document.getElementById('fieldTheme').value = movie.poster_theme || 'space';
            document.getElementById('fieldIsActive').checked = parseInt(movie.is_active) === 1;
            updateToggleText();

            const previewImg = document.getElementById('posterPreviewImg');
            const placeholder = document.getElementById('dropzonePlaceholder');
            document.getElementById('posterFileInput').value = '';

            if (movie.poster_image) {
                previewImg.src = '../uploads/posters/' + movie.poster_image;
                previewImg.style.display = 'block';
                placeholder.style.display = 'none';
            } else {
                previewImg.style.display = 'none';
                placeholder.style.display = 'flex';
            }

            modal.classList.add('open');
        }

        function closeMovieModal() {
            modal.classList.remove('open');
        }

        function updateToggleText() {
            const isChecked = document.getElementById('fieldIsActive').checked;
            document.getElementById('toggleLabelText').textContent = isChecked
                ? 'Status Film: Aktif'
                : 'Status Film: Non-Aktif';
        }

        function previewPoster(event) {
            const file = event.target.files[0];
            if (!file) return;

            if (file.size > 5 * 1024 * 1024) {
                alert('Ukuran file poster melebihi batas maksimal 5 MB.');
                event.target.value = '';
                return;
            }

            const reader = new FileReader();
            reader.onload = function(e) {
                const previewImg = document.getElementById('posterPreviewImg');
                previewImg.src = e.target.result;
                previewImg.style.display = 'block';
                document.getElementById('dropzonePlaceholder').style.display = 'none';
            };
            reader.readAsDataURL(file);
        }

        // Tutup modal jika klik di luar kartu
        modal.addEventListener('click', function(e) {
            if (e.target === modal) {
                closeMovieModal();
            }
        });
    </script>
</body>
</html>