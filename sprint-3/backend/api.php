<?php
declare(strict_types=1);

// Berisi seluruh endpoint API. Dimuat oleh index.php.
if (!defined('PINJAMKUY')) {
    http_response_code(403);
    exit;
}

/*
 * Alur status peminjaman (sprint-2/state-diagram.md):
 *   menunggu --setujui--> disetujui --serahkan--> dipinjam --kembalikan--> selesai
 *   menunggu --tolak----> ditolak
 * Semua aksi hanya boleh dilakukan oleh PEMILIK barang.
 */
const LOAN_TRANSITIONS = [
    'setujui'    => ['from' => 'menunggu',  'to' => 'disetujui'],
    'tolak'      => ['from' => 'menunggu',  'to' => 'ditolak'],
    'serahkan'   => ['from' => 'disetujui', 'to' => 'dipinjam'],
    'kembalikan' => ['from' => 'dipinjam',  'to' => 'selesai'],
];

const KONDISI_BARANG = ['baru', 'baik', 'cukup'];

/* ============================================================
 * Fungsi murni (tanpa database) - mudah diuji
 * ============================================================ */

/** Ubah 'YYYY-MM-DD' menjadi tanggal; null jika format/tanggal tidak valid. */
function parse_date(string $s): ?DateTimeImmutable
{
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $s);
    return ($d !== false && $d->format('Y-m-d') === $s) ? $d : null;
}

/** Jumlah hari peminjaman, hari mulai dan selesai sama-sama dihitung. */
function loan_days(DateTimeImmutable $mulai, DateTimeImmutable $selesai): int
{
    return (int) $mulai->diff($selesai)->days + 1;
}

/** @return array{errors: array<string,string>, days: int} */
function validate_loan_dates(string $mulai, string $selesai, string $today): array
{
    $errors = [];
    $m = parse_date($mulai);
    $s = parse_date($selesai);

    if ($m === null) {
        $errors['tanggal_mulai'] = 'Tanggal mulai wajib diisi dengan format YYYY-MM-DD';
    } elseif ($mulai < $today) {
        $errors['tanggal_mulai'] = 'Tanggal mulai tidak boleh sebelum hari ini';
    }

    if ($s === null) {
        $errors['tanggal_selesai'] = 'Tanggal selesai wajib diisi dengan format YYYY-MM-DD';
    } elseif ($m !== null && $selesai < $mulai) {
        $errors['tanggal_selesai'] = 'Tanggal selesai tidak boleh sebelum tanggal mulai';
    }

    $days = 0;
    if (!$errors && $m !== null && $s !== null) {
        $days = loan_days($m, $s);
        if ($days > MAX_LOAN_DAYS) {
            $errors['tanggal_selesai'] = 'Maksimal ' . MAX_LOAN_DAYS . ' hari per peminjaman';
        }
    }

    return ['errors' => $errors, 'days' => $days];
}

function field_str(array $b, string $key): string
{
    return is_string($b[$key] ?? null) ? trim($b[$key]) : '';
}

function validation_error(array $errors): never
{
    throw new HttpError(422, 'Data tidak valid', ['errors' => $errors]);
}

/* ============================================================
 * Pembantu query
 * ============================================================ */

function fetch_one(string $sql, array $args = []): ?array
{
    $st = db()->prepare($sql);
    $st->execute($args);
    $row = $st->fetch();
    return $row === false ? null : $row;
}

function fetch_all(string $sql, array $args = []): array
{
    $st = db()->prepare($sql);
    $st->execute($args);
    return $st->fetchAll();
}

/** Apakah ada peminjaman lain (disetujui/dipinjam) yang bentrok tanggalnya? */
function has_overlap(PDO $pdo, int $itemId, string $mulai, string $selesai, ?int $exceptLoanId = null): bool
{
    $sql  = "SELECT 1 FROM loans WHERE item_id = ? AND status IN ('disetujui','dipinjam')
             AND tanggal_mulai <= ? AND tanggal_selesai >= ?";
    $args = [$itemId, $selesai, $mulai];
    if ($exceptLoanId !== null) {
        $sql   .= ' AND id <> ?';
        $args[] = $exceptLoanId;
    }
    $st = $pdo->prepare($sql . ' LIMIT 1');
    $st->execute($args);
    return $st->fetchColumn() !== false;
}

function shape_item(array $r): array
{
    return [
        'id'             => (int) $r['id'],
        'nama_barang'    => $r['nama_barang'],
        'deskripsi'      => $r['deskripsi'],
        'kondisi'        => $r['kondisi'],
        'harga_per_hari' => (int) $r['harga_per_hari'],
        'foto'           => $r['foto'],
        'status'         => $r['status'],
        'category_id'    => $r['category_id'] === null ? null : (int) $r['category_id'],
        'nama_kategori'  => $r['nama_kategori'] ?? null,
        'owner_id'       => (int) $r['owner_id'],
        'owner_nama'     => $r['owner_nama'] ?? null,
    ];
}

const ITEM_SELECT = 'SELECT i.id, i.nama_barang, i.deskripsi, i.kondisi, i.harga_per_hari, i.foto, i.status,
        i.category_id, c.nama_kategori, i.owner_id, u.nama AS owner_nama
    FROM items i
    JOIN users u ON u.id = i.owner_id
    LEFT JOIN categories c ON c.id = i.category_id';

const LOAN_SELECT = 'SELECT l.id, l.item_id, l.borrower_id, l.tanggal_mulai, l.tanggal_selesai,
        l.total_biaya, l.status, l.created_at,
        i.nama_barang, i.harga_per_hari, i.owner_id,
        o.nama AS owner_nama, o.no_hp AS owner_no_hp,
        b.nama AS borrower_nama, b.no_hp AS borrower_no_hp
    FROM loans l
    JOIN items i ON i.id = l.item_id
    JOIN users o ON o.id = i.owner_id
    JOIN users b ON b.id = l.borrower_id';

/**
 * Bentuk data peminjaman untuk dikirim ke klien.
 * Nomor HP pihak lawan hanya dibuka setelah pengajuan disetujui,
 * dan hanya untuk peminjam atau pemilik yang bersangkutan.
 */
function shape_loan(array $r, ?int $viewerId = null): array
{
    $out = [
        'id'              => (int) $r['id'],
        'item_id'         => (int) $r['item_id'],
        'nama_barang'     => $r['nama_barang'],
        'harga_per_hari'  => (int) $r['harga_per_hari'],
        'owner_id'        => (int) $r['owner_id'],
        'owner_nama'      => $r['owner_nama'],
        'borrower_id'     => (int) $r['borrower_id'],
        'borrower_nama'   => $r['borrower_nama'],
        'tanggal_mulai'   => $r['tanggal_mulai'],
        'tanggal_selesai' => $r['tanggal_selesai'],
        'total_biaya'     => (int) $r['total_biaya'],
        'status'          => $r['status'],
        'created_at'      => $r['created_at'],
    ];

    $aktif = in_array($r['status'], ['disetujui', 'dipinjam'], true);
    if ($aktif && $viewerId !== null) {
        if ($viewerId === (int) $r['borrower_id']) {
            $out['kontak_pemilik'] = $r['owner_no_hp'];
        }
        if ($viewerId === (int) $r['owner_id']) {
            $out['kontak_peminjam'] = $r['borrower_no_hp'];
        }
    }
    return $out;
}

function find_loan(int $id): array
{
    $row = fetch_one(LOAN_SELECT . ' WHERE l.id = ?', [$id]);
    if ($row === null) {
        throw new HttpError(404, 'Peminjaman tidak ditemukan');
    }
    return $row;
}

/* ============================================================
 * Autentikasi
 * ============================================================ */

function h_register(array $m, ?array $me): never
{
    $b     = body();
    $nama  = field_str($b, 'nama');
    $email = strtolower(field_str($b, 'email'));
    $hp    = field_str($b, 'no_hp');
    $pass  = is_string($b['password'] ?? null) ? $b['password'] : '';

    $err = [];
    if ($nama === '' || mb_strlen($nama) > 100) {
        $err['nama'] = 'Nama wajib diisi (maksimal 100 karakter)';
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 150) {
        $err['email'] = 'Email tidak valid';
    }
    if (strlen($pass) < 8 || strlen($pass) > 72) {
        $err['password'] = 'Password harus 8 sampai 72 karakter';
    }
    if ($hp !== '' && !preg_match('/^\+?[0-9]{8,15}$/', $hp)) {
        $err['no_hp'] = 'Nomor HP tidak valid (hanya angka, 8-15 digit)';
    }
    if ($err) {
        validation_error($err);
    }

    if (fetch_one('SELECT 1 FROM users WHERE email = ?', [$email]) !== null) {
        validation_error(['email' => 'Email sudah dipakai']);
    }

    try {
        $st = db()->prepare("INSERT INTO users (nama, email, password, no_hp, role) VALUES (?, ?, ?, ?, 'user')");
        $st->execute([$nama, $email, password_hash($pass, PASSWORD_DEFAULT), $hp === '' ? null : $hp]);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') { // email dobel akibat dua request bersamaan
            validation_error(['email' => 'Email sudah dipakai']);
        }
        throw $e;
    }

    // Peran selalu 'user'. Peran admin hanya bisa diberikan lewat database.
    json_out(201, ['data' => ['id' => (int) db()->lastInsertId(), 'nama' => $nama, 'email' => $email]]);
}

function h_login(array $m, ?array $me): never
{
    $b     = body();
    $email = strtolower(field_str($b, 'email'));
    $pass  = is_string($b['password'] ?? null) ? $b['password'] : '';

    $row = fetch_one('SELECT id, nama, email, no_hp, role, password FROM users WHERE email = ?', [$email]);
    // password_verify tetap dijalankan walau email tidak ada, supaya waktu respons relatif sama.
    $ok = password_verify($pass, $row['password'] ?? password_hash('dummy', PASSWORD_DEFAULT));

    if ($row === null || !$ok) {
        throw new HttpError(401, 'Email atau password salah');
    }

    start_session();
    session_regenerate_id(true);
    $_SESSION['uid'] = (int) $row['id'];

    unset($row['password']);
    $row['id'] = (int) $row['id'];
    json_out(200, ['data' => $row]);
}

function h_logout(array $m, ?array $me): never
{
    if (!empty($_COOKIE[SESSION_NAME])) {
        start_session();
        $_SESSION = [];
        session_destroy();
        setcookie(SESSION_NAME, '', ['expires' => time() - 3600, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
    }
    json_out(200, ['data' => true]);
}

function h_me(array $m, ?array $me): never
{
    json_out(200, ['data' => $me]);
}

/* ============================================================
 * Katalog barang
 * ============================================================ */

function h_categories(array $m, ?array $me): never
{
    $rows = fetch_all('SELECT id, nama_kategori FROM categories ORDER BY nama_kategori');
    foreach ($rows as &$r) {
        $r['id'] = (int) $r['id'];
    }
    json_out(200, ['data' => $rows]);
}

function h_items_list(array $m, ?array $me): never
{
    $where = [];
    $args  = [];

    $q = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
    if ($q !== '') {
        $like    = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q) . '%';
        $where[] = "(i.nama_barang LIKE ? ESCAPE '!' OR i.deskripsi LIKE ? ESCAPE '!')";
        array_push($args, $like, $like);
    }

    $cat = filter_var($_GET['category'] ?? null, FILTER_VALIDATE_INT);
    if ($cat !== false && $cat > 0) {
        $where[] = 'i.category_id = ?';
        $args[]  = $cat;
    }

    if (($_GET['mine'] ?? '') === '1') {
        if ($me === null) {
            throw new HttpError(401, 'Silakan login terlebih dahulu');
        }
        $where[] = 'i.owner_id = ?';
        $args[]  = $me['id'];
    }

    $sql  = ITEM_SELECT . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY i.id DESC LIMIT 100';
    $rows = array_map('shape_item', fetch_all($sql, $args));
    json_out(200, ['data' => $rows]);
}

function h_item_show(array $m, ?array $me): never
{
    $row = fetch_one(ITEM_SELECT . ' WHERE i.id = ?', [(int) $m[1]]);
    if ($row === null) {
        throw new HttpError(404, 'Barang tidak ditemukan');
    }
    $item = shape_item($row);

    // Rentang tanggal yang sudah terisi, supaya peminjam tidak memilih tanggal bentrok.
    $item['booked'] = fetch_all(
        "SELECT tanggal_mulai, tanggal_selesai FROM loans
         WHERE item_id = ? AND status IN ('disetujui','dipinjam') AND tanggal_selesai >= ?
         ORDER BY tanggal_mulai",
        [$item['id'], date('Y-m-d')]
    );
    json_out(200, ['data' => $item]);
}

function h_item_create(array $m, ?array $me): never
{
    $b     = body();
    $nama  = field_str($b, 'nama_barang');
    $desk  = field_str($b, 'deskripsi');
    $kond  = field_str($b, 'kondisi') ?: 'baik';
    $foto  = field_str($b, 'foto');
    $cat   = filter_var($b['category_id'] ?? null, FILTER_VALIDATE_INT);
    $harga = filter_var($b['harga_per_hari'] ?? null, FILTER_VALIDATE_INT);

    $err = [];
    if ($nama === '' || mb_strlen($nama) > 150) {
        $err['nama_barang'] = 'Nama barang wajib diisi (maksimal 150 karakter)';
    }
    if (mb_strlen($desk) > 2000) {
        $err['deskripsi'] = 'Deskripsi maksimal 2000 karakter';
    }
    if (!in_array($kond, KONDISI_BARANG, true)) {
        $err['kondisi'] = 'Kondisi harus salah satu dari: ' . implode(', ', KONDISI_BARANG);
    }
    if ($harga === false || $harga < 1 || $harga > 100000000) {
        $err['harga_per_hari'] = 'Harga per hari harus berupa angka bulat antara 1 dan 100.000.000';
    }
    if ($cat === false || $cat < 1 || fetch_one('SELECT 1 FROM categories WHERE id = ?', [$cat]) === null) {
        $err['category_id'] = 'Kategori tidak ditemukan';
    }
    if ($foto !== '' && (strlen($foto) > 255 || !preg_match('#^https?://#i', $foto) || !filter_var($foto, FILTER_VALIDATE_URL))) {
        $err['foto'] = 'Foto harus berupa URL http(s) yang valid';
    }
    if ($err) {
        validation_error($err);
    }

    $st = db()->prepare(
        'INSERT INTO items (owner_id, category_id, nama_barang, deskripsi, kondisi, harga_per_hari, foto)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    $st->execute([$me['id'], $cat, $nama, $desk === '' ? null : $desk, $kond, $harga, $foto === '' ? null : $foto]);

    $row = fetch_one(ITEM_SELECT . ' WHERE i.id = ?', [(int) db()->lastInsertId()]);
    json_out(201, ['data' => shape_item($row)]);
}

/* ============================================================
 * Peminjaman (inti Sprint 3)
 * ============================================================ */

/** UC-07 Ajukan Peminjaman: peminjam memilih tanggal, status awal 'menunggu'. */
function h_loan_create(array $m, ?array $me): never
{
    $b      = body();
    $itemId = filter_var($b['item_id'] ?? null, FILTER_VALIDATE_INT);
    $mulai  = field_str($b, 'tanggal_mulai');
    $selesai = field_str($b, 'tanggal_selesai');

    if ($itemId === false || $itemId < 1) {
        validation_error(['item_id' => 'Barang tidak valid']);
    }
    $chk = validate_loan_dates($mulai, $selesai, date('Y-m-d'));
    if ($chk['errors']) {
        validation_error($chk['errors']);
    }

    $loanId = in_tx(function (PDO $pdo) use ($itemId, $mulai, $selesai, $chk, $me): int {
        // Baris barang dikunci supaya dua pengajuan bersamaan untuk barang yang sama diproses bergantian.
        $st = $pdo->prepare('SELECT id, owner_id, harga_per_hari FROM items WHERE id = ?' . for_update());
        $st->execute([$itemId]);
        $item = $st->fetch();

        if ($item === false) {
            throw new HttpError(404, 'Barang tidak ditemukan');
        }
        if ((int) $item['owner_id'] === $me['id']) {
            throw new HttpError(403, 'Kamu tidak bisa meminjam barang milikmu sendiri');
        }
        if (has_overlap($pdo, $itemId, $mulai, $selesai)) {
            throw new HttpError(409, 'Barang sudah dipesan pada tanggal tersebut. Pilih tanggal lain.');
        }

        // Cegah pengajuan ganda yang masih menunggu untuk rentang tanggal yang beririsan.
        $dup = $pdo->prepare(
            "SELECT 1 FROM loans WHERE item_id = ? AND borrower_id = ? AND status = 'menunggu'
             AND tanggal_mulai <= ? AND tanggal_selesai >= ? LIMIT 1"
        );
        $dup->execute([$itemId, $me['id'], $selesai, $mulai]);
        if ($dup->fetchColumn() !== false) {
            throw new HttpError(409, 'Kamu sudah mengajukan barang ini pada tanggal tersebut dan masih menunggu jawaban pemilik.');
        }

        $total = (int) $item['harga_per_hari'] * $chk['days'];
        $ins   = $pdo->prepare(
            "INSERT INTO loans (item_id, borrower_id, tanggal_mulai, tanggal_selesai, total_biaya, status)
             VALUES (?, ?, ?, ?, ?, 'menunggu')"
        );
        $ins->execute([$itemId, $me['id'], $mulai, $selesai, $total]);
        return (int) $pdo->lastInsertId();
    });

    json_out(201, ['data' => shape_loan(find_loan($loanId), $me['id'])]);
}

/** Riwayat peminjaman milik peminjam yang login. */
function h_loans_mine(array $m, ?array $me): never
{
    $rows = fetch_all(LOAN_SELECT . ' WHERE l.borrower_id = ? ORDER BY l.id DESC LIMIT 200', [$me['id']]);
    json_out(200, ['data' => array_map(fn ($r) => shape_loan($r, $me['id']), $rows)]);
}

/** Pengajuan yang masuk ke barang milik pemilik yang login. */
function h_loans_incoming(array $m, ?array $me): never
{
    $where = 'i.owner_id = ?';
    $args  = [$me['id']];

    $status = is_string($_GET['status'] ?? null) ? $_GET['status'] : '';
    if ($status !== '') {
        if (!in_array($status, ['menunggu', 'disetujui', 'ditolak', 'dipinjam', 'selesai'], true)) {
            throw new HttpError(422, 'Status tidak dikenal');
        }
        $where .= ' AND l.status = ?';
        $args[] = $status;
    }

    // Pengajuan yang menunggu keputusan ditampilkan paling atas.
    $rows = fetch_all(
        LOAN_SELECT . " WHERE $where ORDER BY (l.status = 'menunggu') DESC, l.id DESC LIMIT 200",
        $args
    );
    json_out(200, ['data' => array_map(fn ($r) => shape_loan($r, $me['id']), $rows)]);
}

/**
 * UC-11 Setujui atau Tolak Pengajuan, ditambah serah-terima dan pengembalian.
 * Body: {"action": "setujui" | "tolak" | "serahkan" | "kembalikan"}
 */
function h_loan_action(array $m, ?array $me): never
{
    $id     = (int) $m[1];
    $b      = body();
    $action = field_str($b, 'action');

    if (!isset(LOAN_TRANSITIONS[$action])) {
        validation_error(['action' => 'Aksi harus salah satu dari: ' . implode(', ', array_keys(LOAN_TRANSITIONS))]);
    }
    $tr = LOAN_TRANSITIONS[$action];

    in_tx(function (PDO $pdo) use ($id, $me, $action, $tr): void {
        $st = $pdo->prepare(
            'SELECT l.id, l.item_id, l.status, l.tanggal_mulai, l.tanggal_selesai,
                    i.owner_id, i.status AS item_status
             FROM loans l JOIN items i ON i.id = l.item_id
             WHERE l.id = ?' . for_update()
        );
        $st->execute([$id]);
        $loan = $st->fetch();

        if ($loan === false) {
            throw new HttpError(404, 'Peminjaman tidak ditemukan');
        }
        if ((int) $loan['owner_id'] !== $me['id']) {
            throw new HttpError(403, 'Hanya pemilik barang yang boleh mengubah status peminjaman ini');
        }
        if ($loan['status'] !== $tr['from']) {
            throw new HttpError(409, "Pengajuan berstatus '{$loan['status']}', jadi tidak bisa diproses dengan aksi '$action'");
        }

        if ($action === 'setujui') {
            if ($loan['tanggal_selesai'] < date('Y-m-d')) {
                throw new HttpError(409, 'Tanggal peminjaman sudah lewat. Silakan tolak pengajuan ini.');
            }
            if (has_overlap($pdo, (int) $loan['item_id'], $loan['tanggal_mulai'], $loan['tanggal_selesai'], $id)) {
                throw new HttpError(409, 'Bentrok dengan peminjaman lain yang sudah disetujui pada tanggal tersebut.');
            }
        }
        if ($action === 'serahkan' && $loan['item_status'] === 'dipinjam') {
            throw new HttpError(409, 'Barang masih dipinjam orang lain. Tunggu sampai dikembalikan.');
        }

        // Syarat "AND status = ?" menjaga agar perubahan status hanya berhasil satu kali.
        $up = $pdo->prepare('UPDATE loans SET status = ? WHERE id = ? AND status = ?');
        $up->execute([$tr['to'], $id, $tr['from']]);
        if ($up->rowCount() !== 1) {
            throw new HttpError(409, 'Status peminjaman baru saja berubah. Muat ulang halaman.');
        }

        if ($action === 'serahkan' || $action === 'kembalikan') {
            $itemStatus = $action === 'serahkan' ? 'dipinjam' : 'tersedia';
            $pdo->prepare('UPDATE items SET status = ? WHERE id = ?')->execute([$itemStatus, $loan['item_id']]);
        }
    });

    json_out(200, ['data' => shape_loan(find_loan($id), $me['id'])]);
}

/* ============================================================
 * Admin (hanya baca)
 * ============================================================ */

function h_admin_stats(array $m, ?array $me): never
{
    $count = fn (string $table): int => (int) db()->query("SELECT COUNT(*) FROM $table")->fetchColumn();

    $byStatus = array_fill_keys(['menunggu', 'disetujui', 'ditolak', 'dipinjam', 'selesai'], 0);
    foreach (fetch_all('SELECT status, COUNT(*) AS jumlah FROM loans GROUP BY status') as $r) {
        $byStatus[$r['status']] = (int) $r['jumlah'];
    }

    json_out(200, ['data' => [
        'users'        => $count('users'),
        'items'        => $count('items'),
        'loans'        => $count('loans'),
        'loans_status' => $byStatus,
    ]]);
}

function h_admin_users(array $m, ?array $me): never
{
    $rows = fetch_all('SELECT id, nama, email, no_hp, role, created_at FROM users ORDER BY id');
    foreach ($rows as &$r) {
        $r['id'] = (int) $r['id'];
    }
    json_out(200, ['data' => $rows]);
}

function h_admin_items(array $m, ?array $me): never
{
    json_out(200, ['data' => array_map('shape_item', fetch_all(ITEM_SELECT . ' ORDER BY i.id DESC LIMIT 500'))]);
}

function h_admin_loans(array $m, ?array $me): never
{
    $rows = fetch_all(LOAN_SELECT . ' ORDER BY l.id DESC LIMIT 500');
    json_out(200, ['data' => array_map(fn ($r) => shape_loan($r), $rows)]);
}

/* ============================================================
 * Router
 * ============================================================ */

/** [metode, pola rute, fungsi, akses: public | user | admin] */
function routes(): array
{
    return [
        ['POST',  '#^register$#',        'h_register',       'public'],
        ['POST',  '#^login$#',           'h_login',          'public'],
        ['POST',  '#^logout$#',          'h_logout',         'public'],
        ['GET',   '#^me$#',              'h_me',             'public'],
        ['GET',   '#^categories$#',      'h_categories',     'public'],
        ['GET',   '#^items$#',           'h_items_list',     'public'],
        ['GET',   '#^items/(\d+)$#',     'h_item_show',      'public'],
        ['POST',  '#^items$#',           'h_item_create',    'user'],
        ['POST',  '#^loans$#',           'h_loan_create',    'user'],
        ['GET',   '#^loans/mine$#',      'h_loans_mine',     'user'],
        ['GET',   '#^loans/incoming$#',  'h_loans_incoming', 'user'],
        ['PATCH', '#^loans/(\d+)$#',     'h_loan_action',    'user'],
        ['GET',   '#^admin/stats$#',     'h_admin_stats',    'admin'],
        ['GET',   '#^admin/users$#',     'h_admin_users',    'admin'],
        ['GET',   '#^admin/items$#',     'h_admin_items',    'admin'],
        ['GET',   '#^admin/loans$#',     'h_admin_loans',    'admin'],
    ];
}

function dispatch(): never
{
    try {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $route  = is_string($_GET['r'] ?? null) ? trim($_GET['r'], '/') : '';

        // Perubahan data wajib berformat JSON. Form lintas-situs tidak bisa mengirim
        // Content-Type ini tanpa izin CORS, jadi ini sekaligus melindungi dari CSRF.
        if (!in_array($method, ['GET', 'HEAD'], true)) {
            $ct = $_SERVER['CONTENT_TYPE'] ?? '';
            if (stripos($ct, 'application/json') !== 0) {
                throw new HttpError(415, 'Content-Type harus application/json');
            }
        }

        $pathFound = false;
        foreach (routes() as [$verb, $pattern, $handler, $access]) {
            if (!preg_match($pattern, $route, $match)) {
                continue;
            }
            $pathFound = true;
            if ($verb !== $method) {
                continue;
            }

            $me = current_user();
            if ($access !== 'public' && $me === null) {
                throw new HttpError(401, 'Silakan login terlebih dahulu');
            }
            if ($access === 'admin' && $me['role'] !== 'admin') {
                throw new HttpError(403, 'Halaman ini khusus admin');
            }
            $handler($match, $me);
        }

        throw $pathFound
            ? new HttpError(405, 'Metode tidak diizinkan untuk rute ini')
            : new HttpError(404, 'Rute tidak ditemukan');
    } catch (HttpError $e) {
        json_out($e->status, ['error' => $e->getMessage()] + $e->extra);
    } catch (Throwable $e) {
        error_log('[PinjamKuy] ' . $e::class . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
        json_out(500, ['error' => 'Terjadi kesalahan di server. Coba lagi nanti.']);
    }
}
