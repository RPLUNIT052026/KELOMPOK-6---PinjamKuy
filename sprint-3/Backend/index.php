<?php
declare(strict_types=1);

// Pintu masuk tunggal API PinjamKuy.
// Contoh: GET index.php?r=items   |   POST index.php?r=loans
define('PINJAMKUY', true);

require __DIR__ . '/config.php';
require __DIR__ . '/api.php';

dispatch();
