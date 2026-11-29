<?php
declare(strict_types=1);

// Mengisi data contoh. Jalankan SEKALI dari terminal setelah schema.sql di-import:
//   php seed.php
// Aman dijalankan ulang: data yang sudah ada dilewati.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Jalankan lewat terminal: php seed.php');
}

define('PINJAMKUY', true);
require __DIR__ . '/config.php';

$pdo = db();

// --- Kategori ---------------------------------------------------
$kategori = ['Elektronik', 'Fotografi', 'Outdoor', 'Peralatan', 'Olahraga', 'Buku'];
$catId    = [];
foreach ($kategori as $nama) {
    $st = $pdo->prepare('SELECT id FROM categories WHERE nama_kategori = ?');
    $st->execute([$nama]);
    $id = $st->fetchColumn();
    if ($id === false) {
        $pdo->prepare('INSERT INTO categories (nama_kategori) VALUES (?)')->execute([$nama]);
        $id = $pdo->lastInsertId();
    }
    $catId[$nama] = (int) $id;
}

// --- Pengguna contoh ---------------------------------------------
// Password hanya untuk demo lokal. JANGAN dipakai di server sungguhan.
$users = [
    ['Admin PinjamKuy', 'admin@pinjamkuy.id', 'admin12345', '081200000001', 'admin'],
    ['Budi Pemilik',    'budi@pinjamkuy.id',  'user12345',  '081200000002', 'user'],
    ['Sari Pemilik',    'sari@pinjamkuy.id',  'user12345',  '081200000003', 'user'],
    ['Dani Peminjam',   'dani@pinjamkuy.id',  'user12345',  '081200000004', 'user'],
];
$userId = [];
foreach ($users as [$nama, $email, $pass, $hp, $role]) {
    $st = $pdo->prepare('SELECT id FROM users WHERE email = ?');
    $st->execute([$email]);
    $id = $st->fetchColumn();
    if ($id === false) {
        $pdo->prepare('INSERT INTO users (nama, email, password, no_hp, role) VALUES (?, ?, ?, ?, ?)')
            ->execute([$nama, $email, password_hash($pass, PASSWORD_DEFAULT), $hp, $role]);
        $id = $pdo->lastInsertId();
    }
    $userId[$email] = (int) $id;
}

// --- Barang contoh -----------------------------------------------
$items = [
    ['budi@pinjamkuy.id', 'Fotografi',  'Kamera Mirrorless Sony A6000', 'Kit lensa 16-50mm, 2 baterai, tas kamera.', 'baik',  75000],
    ['budi@pinjamkuy.id', 'Elektronik', 'Proyektor Mini Portable',      'Cocok untuk presentasi dan nobar. Termasuk kabel HDMI.', 'baik', 50000],
    ['budi@pinjamkuy.id', 'Outdoor',    'Tenda Dome Kapasitas 4 Orang', 'Double layer, anti air, sudah termasuk pasak.', 'baik', 40000],
    ['sari@pinjamkuy.id', 'Peralatan',  'Bor Listrik Bosch',            'Lengkap dengan 20 mata bor.', 'cukup', 30000],
    ['sari@pinjamkuy.id', 'Olahraga',   'Sepeda Gunung 27.5 inci',      'Rem cakram, 21 speed. Helm dipinjamkan gratis.', 'baik', 60000],
    ['sari@pinjamkuy.id', 'Buku',       'Paket Buku Pemrograman Web',   'HTML, CSS, JavaScript, dan PHP. Total 4 buku.', 'baik', 10000],
];
$tambah = 0;
foreach ($items as [$owner, $kat, $nama, $desk, $kond, $harga]) {
    $st = $pdo->prepare('SELECT 1 FROM items WHERE owner_id = ? AND nama_barang = ?');
    $st->execute([$userId[$owner], $nama]);
    if ($st->fetchColumn() === false) {
        $pdo->prepare(
            'INSERT INTO items (owner_id, category_id, nama_barang, deskripsi, kondisi, harga_per_hari)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([$userId[$owner], $catId[$kat], $nama, $desk, $kond, $harga]);
        $tambah++;
    }
}

echo "Seed selesai: " . count($kategori) . " kategori, " . count($users) . " pengguna, $tambah barang baru.\n\n";
echo "Akun demo (khusus pengembangan lokal):\n";
foreach ($users as [$nama, $email, $pass, , $role]) {
    printf("  %-8s %-22s password: %s\n", $role, $email, $pass);
}
