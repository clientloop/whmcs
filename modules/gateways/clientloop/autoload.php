<?php

declare(strict_types=1);

// WHMCS loads a gateway module as a plain file, with no Composer autoloader of
// its own to hook into.
spl_autoload_register(static function (string $class): void {
    $prefix = 'ClientLoop\\Whmcs\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $file = __DIR__ . '/lib/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});
