# 🚀 Sprint 3 — Pengajuan dan Persetujuan Peminjaman

Target sprint (lihat roadmap di [README utama](../README.md)): **peminjam mengajukan peminjaman, pemilik menyetujui atau menolak.**
Sprint ini juga memuat alur lanjutannya (serah-terima dan pengembalian) agar status di
[state diagram](../sprint-2/state-diagram.md) lengkap dari `menunggu` sampai `selesai`.

Kode mengikuti rancangan Sprint 1 dan 2: **PHP + MySQL + JavaScript**, ERD di [erd.md](../sprint-1/erd.md), use case
**UC-07 Ajukan Peminjaman** dan **UC-11 Setujui atau Tolak Pengajuan** di [use-case.md](../sprint-2/use-case.md).

## 📁 Struktur Folder

```
sprint-3/
├── Backend/
│   ├── index.php      Pintu masuk API (semua request lewat sini)
│   ├── api.php        Endpoint, aturan peminjaman, dan router
│   ├── config.php     Koneksi database, sesi, dan fungsi bantu
│   ├── seed.php       Data contoh (jalankan sekali lewat terminal)
│   ├── .htaccess      Blokir akses langsung ke berkas internal
│   └── .gitignore     config.local.php tidak ikut ter-commit
├── Database/
│   └── schema.sql     Tabel users, categories, items, loans
└── frontend/public/
    ├── index.html
    ├── styles.css
    ├── app.js         Katalog, login, peminjam, pemilik
    └── admin.js       Panel admin (hanya baca)
```

## ▶️ Cara Menjalankan (XAMPP)

1. Salin seluruh isi repo ke `C:\xampp\htdocs\pinjamkuy\` supaya `sprint-3\Backend` dan `sprint-3\frontend\public` berdampingan.
2. Nyalakan **Apache** dan **MySQL** di XAMPP Control Panel.
3. Buka phpMyAdmin → tab **Import** → pilih `sprint-3/Database/schema.sql` → **Import**.
4. Isi data contoh lewat terminal (sekali saja):
   ```
   C:\xampp\php\php.exe C:\xampp\htdocs\pinjamkuy\sprint-3\Backend\seed.php
   ```
5. Buka **http://localhost/pinjamkuy/sprint-3/frontend/public/**

Kalau MySQL kamu memakai password atau nama database lain, buat file `sprint-3/Backend/config.local.php`
(sudah di-`.gitignore`, jadi password tidak ikut ke GitHub):

```php
<?php
define('DB_USER', 'root');
define('DB_PASS', 'password-kamu');
// opsional: DB_HOST, DB_PORT, DB_NAME
```

Kalau letak folder berbeda dari langkah 1, set alamat API sebelum `app.js` dimuat di `index.html`:
`<script>window.PINJAMKUY_API = '/jalur/ke/Backend/index.php';</script>`. Butuh PHP 8.1 atau lebih baru.

### Akun demo (hanya untuk lokal)

| Peran | Email | Password |
|-------|-------|----------|
| Admin | `admin@pinjamkuy.id` | `admin12345` |
| Pemilik (Budi) | `budi@pinjamkuy.id` | `user12345` |
| Pemilik (Sari) | `sari@pinjamkuy.id` | `user12345` |
| Peminjam (Dani) | `dani@pinjamkuy.id` | `user12345` |

Setiap pengguna biasa bisa menjadi pemilik sekaligus peminjam. Peran `admin` hanya bisa diberikan lewat database.

## 🔄 Alur Peminjaman

```mermaid
stateDiagram-v2
    [*] --> menunggu : Peminjam mengajukan
    menunggu --> disetujui : Pemilik setujui
    menunggu --> ditolak : Pemilik tolak
    disetujui --> dipinjam : Barang diserahkan
    dipinjam --> selesai : Barang dikembalikan
    ditolak --> [*]
    selesai --> [*]
```

```mermaid
sequenceDiagram
    autonumber
    actor P as Peminjam
    participant UI as Antarmuka Web
    participant API as Backend PHP
    participant DB as MySQL
    actor O as Pemilik

    P->>UI: Pilih tanggal di detail barang, tekan Ajukan
    UI->>API: POST loans (item_id, tanggal_mulai, tanggal_selesai)
    API->>DB: Kunci baris barang, cek bentrok tanggal
    alt Valid dan tanggal tersedia
        API->>DB: Simpan peminjaman (status menunggu, total biaya)
        API-->>UI: 201 Dibuat
        UI-->>P: Pengajuan terkirim, lihat di Riwayat
    else Tanggal tidak valid, bentrok, atau barang sendiri
        API-->>UI: 422 / 409 / 403 beserta alasan
        UI-->>P: Pesan error di bawah form
    end
    O->>UI: Buka Permintaan Masuk, tekan Setujui
    UI->>API: PATCH loans/{id} (action: setujui)
    API->>DB: Cek pemilik, status, dan bentrok, lalu ubah status
    API-->>UI: Status disetujui, kontak peminjam terbuka
    O->>UI: Tekan Barang diserahkan, lalu Barang dikembalikan
    UI->>API: PATCH loans/{id} (serahkan, lalu kembalikan)
    API->>DB: Status peminjaman dan status barang diperbarui
```

### Aturan yang diterapkan

- Tanggal harus berformat `YYYY-MM-DD`, mulai tidak boleh sebelum hari ini, selesai tidak boleh sebelum mulai, **maksimal 30 hari**.
- **Total biaya** = harga per hari × jumlah hari. Hari mulai dan selesai sama-sama dihitung (tanggal sama = 1 hari). Total disimpan di `loans.total_biaya`.
- Tidak bisa meminjam barang milik sendiri.
- Pengajuan **ditolak** bila tanggalnya bentrok dengan peminjaman lain yang sudah `disetujui` atau `dipinjam`. Pengajuan yang masih `menunggu` tidak memblokir tanggal.
- Peminjam tidak bisa mengajukan dua kali untuk barang dan tanggal yang beririsan selama pengajuan pertama masih menunggu.
- **Hanya pemilik barang** yang bisa menyetujui, menolak, menyerahkan, dan menerima pengembalian. Admin hanya melihat.
- Saat menyetujui, sistem mengecek bentrok sekali lagi. Jika dua pengajuan menunggu saling bentrok, yang kedua tidak bisa disetujui dan sebaiknya ditolak.
- `serahkan` ditolak selama barang masih berstatus `dipinjam` oleh orang lain. Status barang menjadi `dipinjam` saat diserahkan dan kembali `tersedia` saat dikembalikan.
- Nomor HP pihak lawan hanya terlihat oleh peminjam dan pemilik yang bersangkutan, **setelah** pengajuan disetujui.

## 🔌 Endpoint API

Semua lewat `Backend/index.php?r=<rute>`. Request yang mengubah data wajib berformat JSON (`Content-Type: application/json`).
Respons sukses berbentuk `{"data": ...}`, respons gagal `{"error": "pesan", "errors": {"kolom": "pesan"}}`.

| Metode | Rute | Akses | Fungsi |
|--------|------|-------|--------|
| POST | `register` | Publik | Daftar akun (peran selalu `user`) |
| POST | `login` / `logout` | Publik | Masuk dan keluar |
| GET | `me` | Publik | Pengguna yang sedang login, atau `null` |
| GET | `categories` | Publik | Daftar kategori |
| GET | `items?q=&category=&mine=1` | Publik (`mine` perlu login) | Katalog dan pencarian |
| GET | `items/{id}` | Publik | Detail barang + tanggal yang sudah terisi |
| POST | `items` | Login | Tambah barang |
| POST | `loans` | Login | **Ajukan peminjaman** |
| GET | `loans/mine` | Login | Riwayat peminjam |
| GET | `loans/incoming?status=` | Login | Permintaan masuk untuk barang milik pemilik |
| PATCH | `loans/{id}` | Pemilik barang | **Setujui / tolak / serahkan / kembalikan** (`{"action": "..."}`) |
| GET | `admin/stats` `admin/users` `admin/items` `admin/loans` | Admin | Pemantauan |

## 🔒 Keamanan

- Password disimpan dengan `password_hash()`, bukan teks asli. Login memakai `password_verify()` dan mengganti ID sesi.
- Semua query memakai *prepared statement*. Pencarian `LIKE` meng-*escape* karakter `%` dan `_`.
- Cookie sesi `HttpOnly` + `SameSite=Lax`. Request pengubah data wajib JSON sehingga form dari situs lain tidak bisa memicunya (CSRF).
- Peran tidak pernah diterima dari klien. Hak akses diperiksa di server pada setiap request.
- Frontend menyisipkan teks lewat `textContent`, bukan `innerHTML`, sehingga nama barang berisi tag HTML tampil sebagai teks (aman dari XSS). URL foto divalidasi hanya `http(s)`.
- Pembukaan langsung `config.php`, `api.php`, dan `seed.php` dari browser diblokir (`.htaccess` dan penjaga di tiap berkas). `seed.php` hanya jalan lewat terminal.
- Error server dicatat di log PHP dan tidak dibocorkan ke pengguna.

## 🧪 Pengujian

Diuji di lingkungan pengembangan (PHP 8.3) dengan **SQLite sebagai pengganti MySQL**, karena MySQL tidak tersedia di sana:

| Jenis | Cakupan | Hasil |
|-------|---------|-------|
| Fungsi murni | Validasi tanggal, hitung hari, batas 30 hari, tabel transisi status | 18 dari 18 lulus |
| API lewat HTTP | Registrasi, login, katalog, ajukan, bentrok tanggal, setujui/tolak, serah-terima, hak akses, admin, kasus error | 79 dari 79 lulus |
| UI di Chrome | Alur lengkap peminjam → pemilik → admin, pencarian, proteksi halaman, XSS, tampilan mobile 390px | 30 dari 30 lulus |

> ⚠️ **Belum dicoba di MySQL/XAMPP sungguhan.** `schema.sql` dan klausa `FOR UPDATE` (penguncian baris) khusus MySQL belum dijalankan.
> Mohon import `schema.sql` dan jalankan alur di bagian "Cara Menjalankan" sebagai uji terakhir. Kalau ada error SQL, kabari tim.

## 📝 Catatan Penyimpangan dari Rancangan

- **Kolom `loans.total_biaya`** ditambahkan (belum ada di ERD Sprint 1) agar total tidak berubah jika harga barang diedit kemudian. `erd.md` dan `class-diagram.md` perlu diperbarui.
- **Pembayaran tidak dikerjakan.** Sequence diagram Sprint 2 (skenario A dan B) memuat pembayaran, tetapi target Sprint 3 di roadmap hanya pengajuan dan persetujuan. Kelas `Pembayaran` belum ada di ERD.
- **Barang berstatus `dihapus`** (state diagram) belum ada. Pemilik belum bisa menghapus atau mengedit barang.
- Foto barang berupa **URL**, belum upload file.

## ⏭️ Belum Dikerjakan (kandidat Sprint 4)

Chat antar pengguna, ulasan setelah peminjaman selesai, pembatalan pengajuan oleh peminjam, edit/hapus barang, upload foto, pembatasan percobaan login, dan pembayaran.
