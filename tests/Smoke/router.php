<?php

// Router for PHP's built-in server, for the smoke checks only.
// It follows public/.htaccess: a file or folder that exists is served as is,
// and every other path goes to public/index.php.

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';
$file = $_SERVER['DOCUMENT_ROOT'] . $path;

if ($path !== '/' && (is_file($file) || is_dir($file))) {
    return false;
}

$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $_SERVER['DOCUMENT_ROOT'] . '/index.php';

require $_SERVER['DOCUMENT_ROOT'] . '/index.php';
