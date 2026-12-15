<?php

defined('_JEXEC') or define('_JEXEC', 1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

if (!class_exists(\Joomla\Filesystem\Path::class)) {
    require_once __DIR__ . '/Stubs/FilesystemPath.php';
}
