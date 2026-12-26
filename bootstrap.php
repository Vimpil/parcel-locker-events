<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

/** An empty value is a value, for example an empty password. Only a missing variable gets the default. */
function setting(string $name, string $default): string
{
    $value = getenv($name);

    return $value === false ? $default : $value;
}

function database(): Lockers\Database
{
    return Lockers\Database::connect(
        setting('DB_DSN', 'mysql:host=127.0.0.1;port=3306;dbname=lockers;charset=utf8mb4'),
        setting('DB_USER', 'lockers'),
        setting('DB_PASSWORD', 'lockers'),
    );
}
