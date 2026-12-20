# Kref Barber

Aplikasi booking dan operasional untuk Kref Barber: pelanggan booking dan membayar sendiri lewat website, sedangkan tim mengelola jadwal, walk-in, layanan, dan pembayaran dari panel admin.

## Fitur

**Pelanggan**
- Booking online untuk satu atau beberapa tamu: pilih barber, tanggal, jam, dan layanan.
- Bayar DP atau lunas lewat QRIS DOKU, dengan status pembayaran real-time.
- Mengajukan pembatalan dan jadwal ulang (paling lambat 3 jam sebelum layanan).

**Admin**
- Dashboard, booking (termasuk ekspor Excel), pembayaran, dan refund.
- Jadwal mingguan: slot massal, template per barber, dan geser booking untuk memindahkan jadwal.
- Layanan, slot per barber, dan Combo Setting.

**Operasional**
- Halaman walk-in untuk mendaftarkan dan menyelesaikan pesanan di tempat.
- Notifikasi WhatsApp: konfirmasi, pengingat 30 menit sebelum jadwal, dan rekap harian ke grup tim.

## Teknologi

| Bagian | Yang dipakai |
|---|---|
| Backend | PHP 8.3, Laravel 13 |
| Frontend | Blade, Alpine.js, Tailwind CSS 4, Flowbite, Vite |
| Database | MySQL 8 (test memakai SQLite in-memory) |
| Real-time | Laravel Reverb |
| Pembayaran | DOKU QRIS |
| WhatsApp | [WAHA](https://waha.devlike.pro) |
| Error tracking | Sentry |

## Menjalankan di lokal

Kebutuhan: PHP 8.3+, Composer, Node.js, dan MySQL. Contoh di bawah memakai [Laravel Herd](https://herd.laravel.com) dengan domain `kref.test`.

1. Siapkan environment:

   ```bash
   cp .env.example .env
   composer install
   npm install
   php artisan key:generate
   ```

2. Isi `.env`. Minimal:

   ```dotenv
   APP_URL=http://kref.test
   APP_DOMAIN=kref.test

   DB_CONNECTION=mysql
   DB_HOST=127.0.0.1
   DB_PORT=3306
   DB_DATABASE=kref
   DB_USERNAME=root
   DB_PASSWORD=
   ```

3. Buat database, isi data awal, dan hubungkan storage:

   ```bash
   php artisan migrate --seed
   php artisan storage:link
   ```

   Seeder membuat satu akun admin untuk development (lihat `database/seeders/DatabaseSeeder.php`). Jangan pakai akun itu di production.

4. Daftarkan domain, lalu jalankan proses development:

   ```bash
   herd link kref
   composer dev
   ```

   `composer dev` menjalankan Vite, queue, Reverb, dan log sekaligus. Subdomain `admin.kref.test` otomatis dilayani Herd.

Website ada di `http://kref.test`, dan panel admin di `http://admin.kref.test`. Keduanya dibedakan lewat `APP_DOMAIN`, jadi subdomain `admin.` harus mengarah ke aplikasi yang sama.

> **Hati-hati:** kalau kredensial DOKU atau WAHA di `.env` asli, checkout dan perubahan booking di lokal bisa membuat tagihan atau mengirim WhatsApp sungguhan. Pakai sandbox DOKU untuk development.

## Konfigurasi

Daftar lengkapnya ada di `.env.example`.

| Variabel | Fungsi |
|---|---|
| `APP_DOMAIN` | Domain utama. Panel admin ada di `admin.<APP_DOMAIN>` |
| `BOOKING_DP_AMOUNT` | Nominal DP per tamu, default 40000 |
| `DOKU_*` | Kredensial pembayaran. Private key dibaca dari `storage/app/private/private.key` |
| `WAHA_*` | Alamat, API key, dan sesi WhatsApp |
| `KREF_ADMIN_PHONE` | Nomor admin yang dihubungi pelanggan |
| `KREF_OPS_GROUP_ID`, `KREF_NOTIFY_OPS_GROUP` | Grup WhatsApp penerima rekap |
| `REVERB_*`, `VITE_REVERB_*` | Koneksi real-time |
| `SENTRY_LARAVEL_DSN` | Pelaporan error |

Webhook yang perlu didaftarkan di layanan luar:
- DOKU: `POST /api/payments/webhook`
- WAHA: `POST /api/waha/webhook`

## Aturan slot booking

Satu booking bisa memakai beberapa slot jadwal berurutan. Rumusnya:

```
total = slot haircut + jumlah slot chemical + tambahan combo
```

- **Slot layanan** diatur di halaman Services, dengan angka khusus per barber jika perlu.
- **Tambahan combo** hanya berlaku kalau ada haircut, dan diatur lewat tombol **Combo Setting**. Jika ada beberapa tambahan, hanya yang terbesar yang dipakai.
- **Treatment** dikerjakan di slot yang sama, jadi slotnya sendiri hanya berpengaruh jika lebih besar dari total.
- Jika ada beberapa haircut, dipakai yang slotnya terbesar.

Perhitungan membaca kategori `Haircut`, `Chemical`, dan `Treatment`, jadi nama kategori itu jangan diganti.

Rumusnya ada di dua tempat dan harus selalu sama: `app/Services/ServiceSlotService.php` (penentu akhir) dan `resources/js/utils/serviceSlots.js` (tampilan form).

## Template jadwal

- **Save Changes** menyimpan template untuk seterusnya.
- **Terapkan** hanya mengisi minggu yang sedang dibuka, tanpa mengubah template tersimpan.

## Perintah penting

| Perintah | Fungsi |
|---|---|
| `php artisan booking:send-reminders` | Kirim pengingat booking terdekat (terjadwal tiap 15 menit) |
| `php artisan booking:expire-unpaid-payments` | Batalkan booking yang pembayarannya kedaluwarsa (terjadwal tiap 10 menit) |
| `php artisan ops:send-rekap --date=YYYY-MM-DD` | Kirim rekap harian ke grup WhatsApp |
| `php artisan waha:send {tujuan} {pesan}` | Tes pengiriman WhatsApp |

Di lokal, tugas terjadwal hanya berjalan kalau `php artisan schedule:work` dinyalakan terpisah.

## Test

```bash
composer test
```

## Deployment

Setiap push ke `main` langsung deploy ke production lewat GitHub Actions (`.github/workflows/main.yml`): server menarik kode terbaru lalu menjalankan `docker compose up -d --build`.

Container aplikasi menjalankan Nginx, PHP-FPM, queue worker, scheduler, dan Reverb. MySQL, Redis, dan WAHA berjalan di container terpisah. Variabel khusus Docker ada di `.env.docker.example`; ganti semua password dan API key contohnya.

Saat container menyala, migration berjalan otomatis. **Kegagalan migration tidak menghentikan aplikasi**, jadi setelah deploy yang membawa migration, cek hasilnya:

```bash
docker compose exec app php artisan migrate:status
```

Pada boot pertama, kunci RSA untuk DOKU dibuat otomatis di `storage/app/private`. Daftarkan isi `public.pem` di dashboard DOKU.

## Struktur kode

| Lokasi | Isi |
|---|---|
| `app/Http/Controllers` | Booking online dan walk-in. Panel admin di `Admin/`, webhook di `Api/` |
| `app/Services` | Slot, notifikasi WhatsApp, DOKU, dan pembayaran kedaluwarsa |
| `resources/views`, `resources/js` | Tampilan Blade dan komponen Alpine.js |
| `tests/Feature` | Test alur booking, jadwal, slot, dan refund |
