<?php
// Database settings.
// XAMPP (local):   host 127.0.0.1, user "root", empty password, database "brightpath".
// InfinityFree:    copy all four values from your hosting account's "MySQL Details"
//                  (the host is NOT localhost, e.g. sqlXXX.infinityfree.com, and the
//                  database name and user carry a prefix like if0_12345678_).
const DB_HOST = '127.0.0.1';
const DB_NAME = 'brightpath';
const DB_USER = 'root';
const DB_PASS = '';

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