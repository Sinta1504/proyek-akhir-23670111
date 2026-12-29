-- =====================================================================
-- Struktur Database & Seed Data UTS - API Buku
-- Nama: Sinta Nur Fiamanila Najwa | NIM: 23670111
-- =====================================================================

CREATE DATABASE IF NOT EXISTS kampus_db;
USE kampus_db;

-- Tabel Users (Autentikasi & RBAC)
DROP TABLE IF EXISTS users;
CREATE TABLE users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(50) NOT NULL UNIQUE,
    password VARCHAR(255) NOT NULL,
    role ENUM('admin', 'user') NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- Seed data users (Password di-hash menggunakan password_hash)
-- admin (password: admin123) | user (password: user123)
INSERT INTO users (username, password, role) VALUES
('admin', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'admin'),
('budi', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'user');

-- Tabel Buku (Objek UTS)
DROP TABLE IF EXISTS buku;
CREATE TABLE buku (
    id INT AUTO_INCREMENT PRIMARY KEY,
    isbn VARCHAR(50) NOT NULL UNIQUE,
    judul VARCHAR(150) NOT NULL,
    penulis VARCHAR(100) NOT NULL,
    tahun_terbit INT NOT NULL,
    stok INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- Seed data buku (Minimal 5 baris data awal)
INSERT INTO buku (isbn, judul, penulis, tahun_terbit, stok) VALUES
('978-602-03-', 'Belajar Pemrograman PHP', 'Budi Raharjo', 2022, 10),
('978-602-04-', 'Pemrograman Web Modern', 'Rian Hidayat', 2023, 15),
('978-602-05-', 'Algoritma dan Struktur Data', 'Andi Nugroho', 2021, 8),
('978-602-06-', 'Basis Data Relasional', 'Siti Aminah', 2020, 12),
('978-602-07-', 'Keamanan Jaringan Komputer', 'Eko Prasetyo', 2024, 20);

-- Tabel Log API
DROP TABLE IF EXISTS log_api;
CREATE TABLE log_api (
    id INT AUTO_INCREMENT PRIMARY KEY,
    waktu TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    method VARCHAR(10),
    path VARCHAR(255),
    status INT,
    ip VARCHAR(45),
    username VARCHAR(50),
    pesan TEXT
);