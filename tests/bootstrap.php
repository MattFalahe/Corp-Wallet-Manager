<?php

// The tests run without SeAT. The services read the journal through the DB
// facade, so they get a real one, on an in-memory SQLite database that
// Journal builds with the columns and indexes SeAT gives the table. The SeAT
// classes they reach are stood in for by tests/Seat.

require __DIR__ . '/vendor/autoload.php';

spl_autoload_register(function (string $class): void {
    foreach (['CorpWalletManager\\Tests\\' => __DIR__ . '/', 'CorpWalletManager\\' => dirname(__DIR__) . '/src/', 'Seat\\' => __DIR__ . '/Seat/'] as $prefix => $root) {
        if (strncmp($class, $prefix, strlen($prefix)) === 0) {
            $file = $root . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require $file;
            }

            return;
        }
    }
});

// There is nowhere to log to here. Laravel's own facade comes with Eloquent,
// so it is replaced before anything can load it.
if (!class_exists('Illuminate\Support\Facades\Log', false)) {
    class_alias(CorpWalletManager\Tests\NoLog::class, 'Illuminate\Support\Facades\Log');
}

// now() and app() come with the framework, which is not here.
if (!function_exists('now')) {
    function now($tz = null): Illuminate\Support\Carbon
    {
        return Illuminate\Support\Carbon::now($tz);
    }
}

if (!function_exists('app')) {
    function app(string $abstract)
    {
        return Illuminate\Container\Container::getInstance()->make($abstract);
    }
}
