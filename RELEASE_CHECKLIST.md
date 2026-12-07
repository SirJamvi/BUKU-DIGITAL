# Release Checklist — BUKU-DIGITAL (Standar Kaizen 5S)

Checklist singkat sebelum dan sesudah merilis pembaruan ke server agar mencegah *human error*, file sementara tertinggal di root, atau bug berulang.

## 1. Pra-Rilis (Kebersihan & Kode)
- [ ] **5S Root Workspace:** Pastikan tidak ada skrip perbaikan sekali pakai (`fix-*.php`, `upload-*.ps1`, `*.backup`, `struktur_db.txt`) di root proyek. Gunakan `php artisan ...` Command resmi jika butuh perbaikan data.
- [ ] **Cek Status Git:** Jalankan `git status` dan tinjau `git diff` agar hanya file dalam lingkup rilis yang ikut berubah.
- [ ] **Validasi Migrasi & Cache:** Pastikan setiap perubahan skema database memiliki file migrasi idempoten dan tidak merusak SQLite/MySQL.

## 2. Verifikasi & Pengujian
- [ ] Jalankan test suite terkait (`php artisan test --filter=...`).
- [ ] Jalankan `php artisan andon:daily-anomaly --dry-run` bila menyentuh logika audit, kasir, shift, atau opname.
- [ ] Uji cepat tampilan UI di browser (Admin Dashboard, Business Intelligence, dan Audit Bukti Kasir).

## 3. Proses Deploy (Staging / Server)
- [ ] Unggah hanya file yang berubah menggunakan skrip resmi:
  ```powershell
  powershell -ExecutionPolicy Bypass -File "C:\Users\User\.gemini\config\skills\ftp-deploy\scripts\sync-sftp.ps1" -ProjectPath "E:\SYSTEM\BUKU-DIGITAL" -Recent
  ```
- [ ] Jika ada file baru yang perlu migrasi di server, jalankan `php artisan migrate --force` di server.
- [ ] Jika mengubah route, config, atau view, bersihkan cache di server (`php artisan optimize:clear`).

## 4. Verifikasi Pasca-Rilis
- [ ] Pastikan cron server aktif menjalankan `php artisan schedule:run` setiap menit (agar **Andon 22:00 WIB**, **Backup DB 02:00 WIB**, **Cleanup Sessions**, dan **Customer Churn** berjalan otomatis).
- [ ] Pantau `storage/logs/laravel.log` untuk memastikan tidak ada error 500 atau kegagalan pengiriman email/antrean.
