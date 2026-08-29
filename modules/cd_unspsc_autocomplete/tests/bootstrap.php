<?php

/**
 * @file
 * Bootstrap for cd_unspsc_autocomplete PHPUnit tests.
 */

// Find the Composer autoloader by walking up from the module directory.
$dir = __DIR__;
while ($dir !== '/') {
  if (file_exists($dir . '/vendor/autoload.php')) {
    require_once $dir . '/vendor/autoload.php';
    break;
  }
  $dir = dirname($dir);
}

// Register the cd_unspsc_autocomplete namespace since it's not in Composer's autoloader.
spl_autoload_register(function ($class) {
  $prefix = 'Drupal\\cd_unspsc_autocomplete\\';
  $base_dir = dirname(__DIR__) . '/src/';

  if (strncmp($prefix, $class, strlen($prefix)) !== 0) {
    return;
  }

  $relative_class = substr($class, strlen($prefix));
  $file = $base_dir . str_replace('\\', '/', $relative_class) . '.php';

  if (file_exists($file)) {
    require_once $file;
  }
});
