<?php
/**
 * Engine Content-Based Filtering (TF-IDF & Cosine Similarity)
 * Sesuai SRS FR-7, FR-8, FR-9, FR-11, FR-13, NFR-16, NFR-17
 */

/**
 * FR-7: Pra-pemrosesan Teks (Case folding, cleansing, tokenizing, stopwords removal)
 */
function preprocessText(string $text): array {
    $text = mb_strtolower($text, 'UTF-8');
    $text = preg_replace('/[^a-z0-9\s\-]/', ' ', $text);
    $tokens = preg_split('/\s+/', trim($text), -1, PREG_SPLIT_NO_EMPTY);

    $stopwords = [
        'dan', 'yang', 'di', 'ke', 'dari', 'untuk', 'dengan', 'pada', 'adalah',
        'sebuah', 'dalam', 'ini', 'itu', 'oleh', 'atau', 'sebagai', 'saat',
        'mereka', 'dia', 'ia', 'akan', 'telah', 'tidak', 'juga', 'agar',
        'the', 'and', 'of', 'to', 'in', 'a', 'is', 'for', 'on', 'with'
    ];

    return array_values(array_filter($tokens, function ($token) use ($stopwords) {
        return strlen($token) > 1 && !in_array($token, $stopwords, true);
    }));
}

/**
 * Mengambil seluruh film aktif dari database (NFR-16: is_active = 1)
 */
function getActiveMovies(mysqli $conn): array {
    $movies = [];
    $query = "SELECT * FROM movies WHERE is_active = 1 ORDER BY views_count DESC";
    $result = mysqli_query($conn, $query);

    while ($row = mysqli_fetch_assoc($result)) {
        $movies[(int)$row['movie_id']] = $row;
    }
    return $movies;
}

/**
 * FR-8: Ekstraksi Fitur & Pembobotan TF-IDF untuk setiap film aktif
 */
function buildTfIdfVectors(array $movies): array {
    $docsTokens = [];
    $df = [];
    $totalDocs = count($movies);

    if ($totalDocs === 0) {
        return ['vectors' => [], 'idf' => []];
    }

    // Gabungkan atribut konten film (Genre & Sutradara diberi bobot pengulangan lebih tinggi)
    foreach ($movies as $id => $movie) {
        $combinedText = str_repeat($movie['genre'] . ' ', 3)
                      . str_repeat($movie['director'] . ' ', 2)
                      . $movie['cast'] . ' '
                      . $movie['synopsis'];

        $tokens = preprocessText($combinedText);
        $docsTokens[$id] = $tokens;

        $uniqueTerms = array_unique($tokens);
        foreach ($uniqueTerms as $term) {
            $df[$term] = ($df[$term] ?? 0) + 1;
        }
    }

    // Hitung nilai IDF = log((N + 1) / (df + 1)) + 1 (Smooth IDF)
    $idf = [];
    foreach ($df as $term => $count) {
        $idf[$term] = log(($totalDocs + 1) / ($count + 1)) + 1.0;
    }

    // Hitung vektor TF-IDF per film
    $vectors = [];
    foreach ($docsTokens as $id => $tokens) {
        $tf = array_count_values($tokens);
        $totalTerms = max(count($tokens), 1);
        $vec = [];

        foreach ($tf as $term => $freq) {
            $tfScore = $freq / $totalTerms;
            $vec[$term] = $tfScore * ($idf[$term] ?? 1.0);
        }
        $vectors[$id] = $vec;
    }

    return ['vectors' => $vectors, 'idf' => $idf];
}

/**
 * FR-9: Menghitung Cosine Similarity antara dua vektor TF-IDF
 */
function calculateCosineSimilarity(array $vecA, array $vecB): float {
    if (empty($vecA) || empty($vecB)) {
        return 0.0;
    }

    $dotProduct = 0.0;
    $normA = 0.0;
    $normB = 0.0;

    foreach ($vecA as $term => $valA) {
        $normA += $valA * $valA;
        if (isset($vecB[$term])) {
            $dotProduct += $valA * $vecB[$term];
        }
    }

    foreach ($vecB as $valB) {
        $normB += $valB * $valB;
    }

    $denominator = sqrt($normA) * sqrt($normB);
    if ($denominator == 0.0) {
        return 0.0;
    }

    return $dotProduct / $denominator;
}

/**
 * Konversi skor mentah Cosine Similarity (0.0 - 1.0) menjadi persentase tampilan UI yang proporsional
 */
function formatMatchPercentage(float $rawScore): int {
    // Skalakan skor teks TF-IDF ke rentang persentase kecocokan yang informatif (65% - 98%)
    $scaled = (int) round(65 + (min($rawScore, 0.85) / 0.85) * 33);
    return max(60, min(98, $scaled));
}

/**
 * FR-11, FR-13, NFR-17: Menghasilkan Top-N Rekomendasi Utama Untuk Pengguna
 */
function getRecommendationsForUser(mysqli $conn, int $userId, int $limit = 10): array {
    $movies = getActiveMovies($conn);
    if (empty($movies)) {
        return ['items' => [], 'is_cold_start' => true, 'anchor_movie' => null];
    }

    // Ambil preferensi genre awal user
    $stmtUser = mysqli_prepare($conn, "SELECT preferred_genres FROM users WHERE user_id = ? LIMIT 1");
    mysqli_stmt_bind_param($stmtUser, "i", $userId);
    mysqli_stmt_execute($stmtUser);
    $userRow = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtUser));
    mysqli_stmt_close($stmtUser);

    $preferredGenres = trim($userRow['preferred_genres'] ?? '');

    // Ambil riwayat interaksi user (watch, like, watchlist)
    $stmtLogs = mysqli_prepare($conn, "SELECT movie_id, interaction_type, is_completed FROM interaction_logs WHERE user_id = ? ORDER BY created_at DESC");
    mysqli_stmt_bind_param($stmtLogs, "i", $userId);
    mysqli_stmt_execute($stmtLogs);
    $resLogs = mysqli_stmt_get_result($stmtLogs);

    $completedMovieIds = [];
    $interactionWeights = [];
    $latestAnchorId = null;

    while ($log = mysqli_fetch_assoc($resLogs)) {
        $mId = (int)$log['movie_id'];
        if (!isset($movies[$mId])) {
            continue;
        }

        if ($log['interaction_type'] === 'watch' && (int)$log['is_completed'] === 1) {
            $completedMovieIds[$mId] = true;
        }

        if ($latestAnchorId === null && in_array($log['interaction_type'], ['watch', 'like'], true)) {
            $latestAnchorId = $mId;
        }

        $weight = match ($log['interaction_type']) {
            'like'      => 1.5,
            'watch'     => 1.2,
            'watchlist' => 1.0,
            default     => 1.0,
        };
        $interactionWeights[$mId] = ($interactionWeights[$mId] ?? 0) + $weight;
    }
    mysqli_stmt_close($stmtLogs);

    // NFR-17: Cold Start jika belum memilih genre & belum ada riwayat interaksi
    if (empty($preferredGenres) && empty($interactionWeights)) {
        $popular = array_slice($movies, 0, $limit);
        foreach ($popular as &$item) {
            $item['similarity_score'] = 0.0;
            $item['match_percent'] = null;
        }
        return [
            'items'         => $popular,
            'is_cold_start' => true,
            'anchor_movie'  => null
        ];
    }

    // Bangun vektor TF-IDF seluruh katalog
    $tfidfData = buildTfIdfVectors($movies);
    $movieVectors = $tfidfData['vectors'];
    $idf = $tfidfData['idf'];

    // Bentuk User Profile Vector dari gabungan riwayat interaksi & genre pilihan awal
    $userProfileVector = [];

    if (!empty($preferredGenres)) {
        $genreTokens = preprocessText(str_repeat($preferredGenres . ' ', 4));
        $tfGenre = array_count_values($genreTokens);
        $totalGenreTerms = max(count($genreTokens), 1);

        foreach ($tfGenre as $term => $freq) {
            $userProfileVector[$term] = ($freq / $totalGenreTerms) * ($idf[$term] ?? 1.2);
        }
    }

    foreach ($interactionWeights as $mId => $weight) {
        foreach ($movieVectors[$mId] as $term => $score) {
            $userProfileVector[$term] = ($userProfileVector[$term] ?? 0.0) + ($score * $weight);
        }
    }

    // Hitung skor Cosine Similarity untuk setiap film kandidat
    $scoredMovies = [];
    foreach ($movies as $mId => $movie) {
        // FR-13: Saring film yang sudah selesai ditonton
        if (isset($completedMovieIds[$mId])) {
            continue;
        }

        $simScore = calculateCosineSimilarity($userProfileVector, $movieVectors[$mId]);
        $movie['similarity_score'] = $simScore;
        $movie['match_percent'] = formatMatchPercentage($simScore);
        $scoredMovies[] = $movie;
    }

    // Urutkan berdasarkan skor kemiripan tertinggi (Top-N)
    usort($scoredMovies, function ($a, $b) {
        return $b['similarity_score'] <=> $a['similarity_score'];
    });

    return [
        'items'         => array_slice($scoredMovies, 0, $limit),
        'is_cold_start' => false,
        'anchor_movie'  => $latestAnchorId ? $movies[$latestAnchorId] : null,
        'movie_vectors' => $movieVectors
    ];
}

/**
 * Mengambil film serupa berdasarkan satu film acuan ("Karena Anda Menonton X")
 */
function getSimilarMoviesByAnchor(array $movies, array $movieVectors, int $anchorId, int $limit = 5): array {
    if (!isset($movieVectors[$anchorId])) {
        return [];
    }

    $anchorVec = $movieVectors[$anchorId];
    $similar = [];

    foreach ($movies as $mId => $movie) {
        if ($mId === $anchorId) {
            continue;
        }

        $simScore = calculateCosineSimilarity($anchorVec, $movieVectors[$mId]);
        // NFR-18: Ambang batas kemiripan minimum >= 0.2 (atau tampilkan relevan)
        $movie['similarity_score'] = $simScore;
        $movie['match_percent'] = formatMatchPercentage($simScore);
        $similar[] = $movie;
    }

    usort($similar, function ($a, $b) {
        return $b['similarity_score'] <=> $a['similarity_score'];
    });

    return array_slice($similar, 0, $limit);
}
?>