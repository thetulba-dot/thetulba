<?php
// Router for PHP's built-in server (stands in for .htaccess): real files are served directly, the rest goes to index.php
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$file = $_SERVER['DOCUMENT_ROOT'] . $path;
if ($path !== '/' && is_file($file) && !preg_match('/\.php$/', $file)) return false;
require $_SERVER['DOCUMENT_ROOT'] . '/index.php';
