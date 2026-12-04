CREATE DATABASE IF NOT EXISTS db_nf
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE db_nf;

CREATE TABLE IF NOT EXISTS users (
    user_id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    username VARCHAR(50) NOT NULL UNIQUE,
    email VARCHAR(150) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('admin', 'viewer') NOT NULL DEFAULT 'viewer',
    preferred_genres VARCHAR(255) DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS movies (
    movie_id INT AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(150) NOT NULL,
    genre VARCHAR(150) NOT NULL,
    director VARCHAR(100) NOT NULL,
    cast VARCHAR(255) NOT NULL,
    synopsis TEXT NOT NULL,
    release_year YEAR NOT NULL,
    duration_minutes INT NOT NULL DEFAULT 120,
    poster_theme VARCHAR(50) NOT NULL DEFAULT 'scifi',
    poster_image VARCHAR(255) DEFAULT NULL,
    views_count INT NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_movies_active (is_active),
    INDEX idx_movies_title (title)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS interaction_logs (
    log_id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    movie_id INT NOT NULL,
    interaction_type ENUM('watch', 'like', 'watchlist') NOT NULL,
    is_completed TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_interactions_user_movie_type (user_id, movie_id, interaction_type),
    INDEX idx_interactions_movie (movie_id),
    CONSTRAINT fk_interaction_logs_user
        FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE,
    CONSTRAINT fk_interaction_logs_movie
        FOREIGN KEY (movie_id) REFERENCES movies(movie_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS engine_logs (
    exec_id INT AUTO_INCREMENT PRIMARY KEY,
    executed_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    process_name VARCHAR(100) NOT NULL,
    movies_processed INT NOT NULL DEFAULT 0,
    avg_similarity DECIMAL(5,2) NOT NULL DEFAULT 0.00,
    status ENUM('Berhasil', 'Gagal') NOT NULL DEFAULT 'Berhasil'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO movies
    (title, genre, director, cast, synopsis, release_year, duration_minutes, poster_theme, views_count, is_active)
VALUES
    ('Cakrawala Bintang', 'Sci-Fi, Action', 'Andi Pratama', 'Dimas Anggara, Maya Sari', 'Ekspedisi luar angkasa melintasi galaksi untuk menemukan planet layak huni baru sebelum badai radiasi matahari menghancurkan bumi.', 2025, 142, 'space', 9850, 1),
    ('Orbit Terakhir', 'Sci-Fi, Drama', 'Budi Utomo', 'Reza Rahadian, Putri Marino', 'Stasiun luar angkasa internasional kehilangan komunikasi dengan bumi saat astronot berjuang bertahan hidup di orbit rendah.', 2025, 128, 'orbit', 8740, 1),
    ('Jejak Waktu', 'Sci-Fi, Thriller', 'Andi Pratama', 'Abimana Aryasatya, Tara Basro', 'Seorang fisikawan menemukan anomali lubang cacing waktu yang memaksanya mencegah tragedi masa lalu tanpa merusak garis waktu.', 2024, 135, 'time', 8120, 1),
    ('Kode Rahasia', 'Thriller, Action', 'Rian Santoso', 'Chicco Jerikho, Marsha Timothy', 'Peretas intelijen membongkar jaringan enkripsi global yang mengendalikan satelit pertahanan dan sistem keamanan kota.', 2025, 118, 'cyber', 7690, 1),
    ('Senja di Kota', 'Drama, Romance', 'Nia Dinata', 'Nicholas Saputra, Dian Sastrowardoyo', 'Pertemuan kembali dua arsitek muda di tengah hiruk-pikuk malam metropolitan membuka rahasia janji masa lalu mereka.', 2024, 115, 'city', 7430, 1),
    ('Ekspedisi Utara', 'Action, Thriller', 'Timo Tjahjanto', 'Iko Uwais, Joe Taslim', 'Tim penyelamat menembus badai salju ekstrem di kutub utara untuk mengevakuasi peneliti yang terjebak di fasilitas rahasia.', 2025, 130, 'arctic', 7150, 1),
    ('Stasiun Alfa', 'Sci-Fi, Action', 'Andi Pratama', 'Dimas Anggara, Ario Bayu', 'Koloni penelitian di bulan menghadapi ancaman sabotase sistem oksigen dari kru misterius yang menyusup ke Stasiun Alfa.', 2024, 124, 'station', 6890, 1),
    ('Dimensi Baru', 'Sci-Fi, Thriller', 'Budi Utomo', 'Adinia Wirasti, Rio Dewanto', 'Eksperimen portal kuantum membuka gerbang menuju realitas paralel tempat setiap keputusan manusia menciptakan dunia berbeda.', 2025, 138, 'quantum', 6540, 1),
    ('Bayangan Malam', 'Horror, Thriller', 'Joko Anwar', 'Asmara Abigail, Marissa Anita', 'Sebuah keluarga pindah ke rumah tua di pinggir hutan dan menemukan rekaman kaset yang membangkitkan entitas gelap.', 2024, 112, 'horror', 8920, 1),
    ('Tawa di Sudut Jalan', 'Comedy, Drama', 'Ernest Prakasa', 'Ge Pamungkas, Muhadkly Acho', 'Tiga sahabat membuka kedai kopi kecil dengan modal pas-pasan dan menghadapi berbagai tingkah konyol pelanggan setiap hari.', 2025, 108, 'comedy', 7980, 1),
    ('Langit Kertas', 'Animation, Drama', 'Ryan Adriandhy', 'Maudy Ayunda, Ringgo Agus Rahman', 'Petualangan magis seorang anak pembuat origami yang karyanya hidup setiap malam untuk menyelamatkan desa dari kekeringan.', 2025, 102, 'animation', 7310, 1),
    ('Jejak Nusantara', 'Documentary', 'Garin Nugroho', 'Narator: Christine Hakim', 'Penjelajahan visual mendalam mengenai keanekaragaman hayati laut dalam dan ekosistem hutan hujan tropis Indonesia.', 2024, 95, 'documentary', 5400, 1);
