# Proyek Akhir TWS — Sistem Buku & Peminjaman

- **Nama:** Sinta Nur Fiamanila Najwa
- **NIM:** 23670111
- **Objek UTS:** Buku (`/buku`)
- **Resource tambahan:** Peminjaman (`/peminjaman`)
- **Role:** `admin`, `pustakawan`, `anggota`
- **API Pihak Ketiga:** Open Library (`GET /buku/{id}/referensi`), Nager.Date (`GET /libur-nasional`)

## Struktur Proyek
- `server/` — REST API PHP + PDO (`index.php`, `jwt.php`, `koneksi.php`, `fungsi.php`, `services/eksternal.php`)
- `client/` — Client web multi-halaman (`login.html`, `index.html`, `test_client.php`)
- `database/` — Skema & seed SQL (`skema_proyek_akhir.sql`, `buku.sql`)
- `docs/` — Dokumentasi OpenAPI 3 (`openapi.yaml`) & Swagger UI (`index.html`)
- `postman/` — Koleksi Postman (`proyek-akhir-23670111.postman_collection.json`)
- `.env.example` — Contoh variabel lingkungan (tanpa rahasia asli)
- `docker-compose.yml` — Konfigurasi opsional Docker (bonus)

## Cara Menjalankan

### 1. Laragon (PHP 8.3 + MySQL/MariaDB 8.0)
1. Salin `.env.example` menjadi `.env` lalu isi `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS`, dan `JWT_SECRET` (jangan unggah `.env` asli ke GitHub/ZIP).
2. Buat database di MySQL/MariaDB lalu impor file di `database/` (`skema_proyek_akhir.sql` dan `buku.sql`).
3. Letakkan proyek di `C:\laragon\www\TWS\proyek-akhir-23670111`, jalankan Apache & MySQL di Laragon.
4. Akses:
   - Client: `http://localhost/TWS/proyek-akhir-23670111/client/login.html`
   - API: `http://localhost/TWS/proyek-akhir-23670111/server`
   - Swagger UI: `http://localhost/TWS/proyek-akhir-23670111/docs/`

### 2. Docker (Opsional / Bonus)
1. Pastikan `.env` sudah siap (atau sesuai variabel di `docker-compose.yml`).
2. Jalankan `docker compose up -d --build`.
3. Cek status layanan dengan `docker compose ps`.

## Matriks Akses

| Endpoint / Fitur | Publik / Tamu | `anggota` | `pustakawan` | `admin` |
| --- | :---: | :---: | :---: | :---: |
| `POST /auth/register` | Ya (role `anggota`) | Ya | Ya | Ya |
| `POST /auth/login` | Ya (rate limit) | Ya | Ya | Ya |
| `GET /auth/me` | 401 | Ya | Ya | Ya |
| `GET /buku`, `GET /buku/{id}` | Ya | Ya | Ya | Ya |
| `POST /buku`, `PUT/PATCH /buku/{id}`, `DELETE /buku/{id}` | 401 | 403 | Ya | Ya |
| `GET /peminjaman` | 401 | Milik sendiri | Semua data | Semua data |
| `POST /peminjaman` | 401 | Diri sendiri | Diri sendiri / user lain | Diri sendiri / user lain |
| `PUT/PATCH /peminjaman/{id}` | 401 | Milik sendiri (403 jika milik orang lain) | Ya | Ya |
| `GET /buku/{id}/referensi`, `GET /libur-nasional` | 401 / sesuai auth | Ya | Ya | Ya |
| `GET /users`, `PATCH /users/{id}/role` | 401 | 403 | 403 | Ya |
| `GET /logs` | 401 | 403 | 403 | Ya |

## Akun Uji
Database: `kampus_buku_uas`

- **Admin:** `admin` (`admin@kampus.ac.id`) — role `admin`
- **Pustakawan:** `pustakawan` (`pustakawan@kampus.ac.id`) — role `pustakawan`
- **Anggota:** `budi` (`budi@kampus.ac.id`) — role `anggota`
- **Password awal (semua akun uji):** `password` *(disimpan dalam bentuk hash bcrypt di database)*

## API Pihak Ketiga & Penanganan Gangguan
- **Open Library** (`openlibrary.org/search.json`) — pencarian referensi buku berdasarkan judul/penulis lokal.
- **Nager.Date** (`date.nager.at/api/v3/PublicHolidays/{tahun}/ID`) — daftar hari libur nasional.
- Mekanisme keamanan: dipanggil dari server via PHP cURL dengan batas timeout singkat (`<= 5` detik), pencatatan hasil/error ke `log_api` tanpa kredensial sensitif, serta respons cadangan/fallback atau pesan error yang rapi bila layanan luar lambat/gagal.

## Pernyataan Penggunaan AI
AI digunakan sebagai asisten belajar untuk merapikan struktur dokumentasi, menyusun antarmuka dashboard klien, dan membantu pengecekan alur pengujian/pengarsipan. Seluruh konfigurasi, integrasi database, serta logika inti pada proyek ini telah ditinjau dan dipahami agar dapat dijelaskan serta dimodifikasi saat sesi tanya jawab.
