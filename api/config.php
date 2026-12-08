<?php

define('DB_HOST', 'sql109.infinityfree.com');
define('DB_NAME', 'if0_43617178_BrightPath');
define('DB_USER', 'if0_43617178');
define('DB_PASS', 'VPF9eKTZGt');

define('APP_DEBUG', true);

function db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO(
            'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
            DB_USER,
            DB_PASS,
            [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]
        );
    }
    return $pdo;
}
