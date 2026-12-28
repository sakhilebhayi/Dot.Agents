<?php

ini_set('memory_limit', '512M');

// The suite never touches a real database: it runs in memory unless the MariaDB rehearsal says to keep the one it made (mariadb.yml).
if (getenv('TESTS_KEEP_DATABASE') !== '1') {
    putenv('DB_CONNECTION=sqlite');
    putenv('DB_DATABASE=:memory:');
    $_ENV['DB_CONNECTION'] = 'sqlite';
    $_ENV['DB_DATABASE'] = ':memory:';
}

require __DIR__.'/../vendor/autoload.php';
