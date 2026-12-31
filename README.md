# GudangKu / BaliBelly — Inventory & POS (PHP + Supabase)

Aplikasi web manajemen stok gudang dan kasir (POS) berbasis **PHP native (cURL + Session)** dan **Supabase** (Auth, REST API, serta Admin API untuk pengelolaan akun pegawai) dengan pembagian hak akses **Owner** dan **Pegawai**.

## Fitur Utama
- **Autentikasi & RBAC**: Login/logout via Supabase Auth dengan metadata `role` (`Owner` vs `Pegawai`).
- **Dashboard (Owner)**: Ringkasan jenis barang, total stok, transaksi hari ini, grafik masuk/keluar 7 hari terakhir, dan daftar stok menipis/habis.
- **Data Barang**: Pencarian nama/SKU, filter kategori, tambah/edit/hapus barang, serta restock (`Stok +`) untuk Owner.
- **Kasir / POS**: Khusus transaksi barang **Keluar**, keranjang bersih saat reload, validasi stok tersedia, dan pembaruan stok otomatis.
- **Laporan**: Filter tanggal & jenis mutasi, urutan transaksi terbaru di atas, export CSV, dan cetak.
- **Kelola Pegawai (Owner)**: CRUD akun pegawai (`list_users`, `create_user`, `update_user`, `delete_user`) lewat endpoint backend PHP menggunakan Supabase Admin API.

## Struktur File (Ringkas)
- `index.php` — UI & logika client-side (render view, modal, keranjang, laporan).
- `api.php` — Endpoint JSON untuk auth, produk, mutasi stok, UI state, dan CRUD pegawai.
- `config.php` — Konfigurasi dasar, helper cURL Supabase, refresh token session, dan mapping data.
- `config.local.php` — **Rahasia lokal** berisi `SUPABASE_SERVICE_ROLE_KEY` (tidak di-commit).
- `config.local.example.php` — Contoh template konfigurasi rahasia.
- `css/style.css` — Styling antarmuka.

## Cara Menjalankan (Lokal / Demo)
1. Salin `config.local.example.php` menjadi `config.local.php` lalu isi `SUPABASE_SERVICE_ROLE_KEY`.
2. Pastikan ekstensi PHP `curl`, `json`, dan `session` aktif.
3. Arahkan web server (Apache/Nginx/Laragon/XAMPP) ke folder proyek.
4. Buat akun uji coba di Supabase Auth (misalnya 1 akun `Owner` dan 1 akun `Pegawai` pada `user_metadata.role`).

## Catatan Keamanan
- Kunci `service_role` hanya dipakai di server (`config.local.php`) dan **tidak** dikirim ke browser.
- Jika kunci sempat tertampil atau terpakai di luar mesin lokal, lakukan **rotate/regenerate** di Supabase Dashboard.
- Blokir akses langsung ke `config.local.php` lewat konfigurasi web server (`.htaccess` untuk Apache).