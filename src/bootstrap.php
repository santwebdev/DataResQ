<?php
declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    $prefix = 'DataResQ\\';
    if (str_starts_with($class, $prefix)) {
        $path = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($path)) {
            require $path;
        }
    }
});

require __DIR__ . '/helpers.php';

return DataResQ\Config::load(dirname(__DIR__));
