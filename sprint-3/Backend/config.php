<?php
declare(strict_types=1);

// File ini hanya boleh dimuat lewat index.php / seed.php.
if (!defined('PINJAMKUY')) {
    http_response_code(403);
    exit;
}

// Jangan tampilkan error PHP ke pengguna (bisa membocorkan path & query).
ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

// Pengaturan lokal (kredensial database dll.). File config.local.php
// ada di .gitignore sehingga tidak ikut ter-commit. Contoh isinya:
//   <?php
//   define('DB_USER', 'root');
//   define('DB_PASS', 'rahasia');
$localConfig = __DIR__ . '/config.local.php';
if (is_file($localConfig)) {
    require $localConfig;
}

/** Ambil pengaturan dari environment variable, lalu config.local.php, lalu default. */
function cfg(string $key, string $default = ''): string
{
    $env = getenv($key);
    if ($env !== false && $env !== '') {
        return $env;
    }
    return defined($key) ? (string) constant($key) : $default;
}

date_default_timezone_set(cfg('APP_TZ', 'Asia/Jakarta'));

const SESSION_NAME  = 'pinjamkuy_sid';
const MAX_LOAN_DAYS = 30;

/** Error yang aman ditampilkan ke klien (status HTTP + pesan). */
class HttpError extends RuntimeException
{
    public function __construct(public int $status, string $message, public array $extra = [])
    {
        parent::__construct($message);
    }
}

/** Koneksi database (PDO), dibuat sekali per request. */
function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    if (cfg('DB_DRIVER', 'mysql') === 'sqlite') {
        // Hanya untuk uji cepat tanpa MySQL. Aplikasi sebenarnya memakai MySQL.
        $pdo = new PDO('sqlite:' . cfg('DB_PATH', ':memory:'));
        $pdo->exec('PRAGMA foreign_keys = ON');
    } else {
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            cfg('DB_HOST', '127.0.0.1'),
            cfg('DB_PORT', '3306'),
            cfg('DB_NAME', 'pinjamkuy')
        );
        $pdo = new PDO($dsn, cfg('DB_USER', 'root'), cfg('DB_PASS', ''));
    }

    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
    return $pdo;
}

/** Jalankan $fn dalam transaksi; rollback otomatis jika ada error. */
function in_tx(callable $fn): mixed
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $result = $fn($pdo);
        $pdo->commit();
        return $result;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/** Kunci baris selama transaksi (MySQL). SQLite tidak mendukungnya. */
function for_update(): string
{
    return db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
}

function json_out(int $status, array $payload): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    exit;
}

/** Baca body request sebagai JSON (objek). */
function body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    try {
        $data = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new HttpError(400, 'Body request bukan JSON yang valid');
    }
    if (!is_array($data)) {
        throw new HttpError(400, 'Body request harus berupa objek JSON');
    }
    return $data;
}

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    ini_set('session.use_strict_mode', '1');
    session_name(SESSION_NAME);
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'samesite' => 'Lax',
    ]);
    session_start();
}

/** Pengguna yang sedang login (dibaca ulang dari database), atau null. */
function current_user(): ?array
{
    if (empty($_COOKIE[SESSION_NAME])) {
        return null;
    }
    start_session();
    $id = $_SESSION['uid'] ?? null;
    if (!is_int($id)) {
        return null;
    }
    $st = db()->prepare('SELECT id, nama, email, no_hp, role FROM users WHERE id = ?');
    $st->execute([$id]);
    $user = $st->fetch();
    if (!$user) {
        return null;
    }
    $user['id'] = (int) $user['id'];
    return $user;
}
