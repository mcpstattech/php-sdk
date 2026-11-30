<?php

declare(strict_types=1);
use Composer\Autoload\ClassLoader;

$autoload = getenv('MCPSTAT_SDK_TEST_AUTOLOAD') ?: dirname(__DIR__) . '/vendor/autoload.php';
if (is_file($autoload)) {
    $loader = require $autoload;
    // Не подменяем версии PHPUnit уже запущенного внешнего test runner.
    if ($loader instanceof ClassLoader) {
        $loader->unregister();
        $loader->register(false);
    }
    $yii = dirname($autoload) . '/yiisoft/yii2/Yii.php';
    if (is_file($yii) && !class_exists('Yii', false)) {
        require_once $yii;
    }
}
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'McpStat\\')) {
        $path = dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, 8)) . '.php';
        if (is_file($path)) {
            require_once $path;
        }
    }
}, true, true);
