CREATE DATABASE IF NOT EXISTS kampus_buku_uas
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;
USE kampus_buku_uas;

-- F1 & F2: Pengguna dan role (admin, pustakawan, anggota)
CREATE TABLE IF NOT EXISTS users (
  id INT AUTO_INCREMENT PRIMARY KEY,
  nama VARCHAR(100) NOT NULL,
  username VARCHAR(30) NOT NULL UNIQUE,
  email VARCHAR(120) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  role ENUM('admin', 'pustakawan', 'anggota') NOT NULL DEFAULT 'anggota',
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- F4: Objek UTS (Buku)
CREATE TABLE IF NOT EXISTS buku (
  id INT AUTO_INCREMENT PRIMARY KEY,
  isbn VARCHAR(30) NOT NULL UNIQUE,
  judul VARCHAR(200) NOT NULL,
  penulis VARCHAR(120) NOT NULL,
  tahun_terbit INT NOT NULL,
  stok INT NOT NULL DEFAULT 0,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- F2 & F4: Resource kedua berelasi ke users dan buku
CREATE TABLE IF NOT EXISTS peminjaman (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  buku_id INT NOT NULL,
  tanggal_pinjam DATE NOT NULL,
  jatuh_tempo DATE NOT NULL,
  tanggal_kembali DATE NULL,
  status ENUM('dipinjam', 'dikembalikan', 'terlambat') NOT NULL DEFAULT 'dipinjam',
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_pinjam_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_pinjam_buku FOREIGN KEY (buku_id) REFERENCES buku(id) ON DELETE RESTRICT
) ENGINE=InnoDB;

-- F5: Logging request & panggilan API pihak ketiga
CREATE TABLE IF NOT EXISTS log_api (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  waktu DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  username VARCHAR(50) NULL,
  method VARCHAR(10) NOT NULL,
  path VARCHAR(255) NOT NULL,
  status_code INT NOT NULL,
  ip_address VARCHAR(45) NOT NULL,
  durasi_ms INT NOT NULL DEFAULT 0,
  catatan VARCHAR(255) NULL
) ENGINE=InnoDB;

-- F6: Cache / fallback data API pihak ketiga
CREATE TABLE IF NOT EXISTS cache_eksternal (
  cache_key VARCHAR(191) PRIMARY KEY,
  payload MEDIUMTEXT NOT NULL,
  expires_at DATETIME NOT NULL
) ENGINE=InnoDB;

-- Data awal buku (disesuaikan dari data UTS)
INSERT IGNORE INTO buku (isbn, judul, penulis, tahun_terbit, stok) VALUES
('978-602-03-01', 'Belajar Pemrograman PHP', 'Budi Raharjo', 2022, 10),
('978-602-04-01', 'Pemrograman Web Modern', 'Rian Hidayat', 2023, 15),
('978-602-05-01', 'Algoritma dan Struktur Data', 'Andi Nugroho', 2021, 8),
('978-602-06-01', 'Basis Data Relasional', 'Siti Aminah', 2020, 12),
('978-602-07-01', 'Keamanan Jaringan Komputer', 'Eko Prasetyo', 2024, 20),
('978-602-08-01', 'Pemrograman Web Lanjutan', 'Sinta Nur Fiamanila', 2026, 20);

-- Akun uji tiap role (password awal contoh: ganti dengan hash asli dari PHP password_hash())
INSERT IGNORE INTO users (nama, username, email, password_hash, role) VALUES
('Admin Sistem', 'admin', 'admin@kampus.ac.id', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'admin'),
('Pustakawan Utama', 'pustakawan', 'pustakawan@kampus.ac.id', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'pustakawan'),
('Anggota Uji', 'budi', 'budi@kampus.ac.id', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'anggota');
