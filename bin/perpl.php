<?php

if (!class_exists(\Symfony\Component\Console\Application::class)) {
    $autoloadFileCandidates = [
        __DIR__ . '/../../../autoload.php',
        __DIR__ . '/../autoload.php',
        __DIR__ . '/../tests/autoload.php.dist',
    ];
    foreach ($autoloadFileCandidates as $file) {
        if (file_exists($file)) {
            require_once $file;

            break;
        }
    }
}

use Propel\Generator\Application;

Application::perplCli()->run();
