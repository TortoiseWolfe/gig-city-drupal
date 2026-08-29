<?php

/**
 * @file
 * Bootstrap for cd_event_ics PHPUnit tests.
 */

// Find the Composer autoloader by walking up from the module directory.
$dir = __DIR__;
$app_root = '';
while ($dir !== '/') {
  if (file_exists($dir . '/vendor/autoload.php')) {
    require_once $dir . '/vendor/autoload.php';
    $app_root = $dir;
    break;
  }
  $dir = dirname($dir);
}

// Register core-MODULE namespaces (Drupal\node\, Drupal\user\, …) from Drupal
// core. Module namespaces are registered by Drupal's bootstrap at runtime, NOT
// in the Composer classmap (Drupal\Core\* IS in the classmap, but
// Drupal\<module>\* is not) — so a kernel-free PHPUnit run can't autoload them.
// plainSummary() type-hints NodeInterface, whose interface graph reaches
// Drupal\user\EntityOwnerInterface etc., so we map any Drupal\<module>\ class
// to web/core/modules/<module>/src/. If core isn't where we expect, this is a
// harmless no-op and the test fails loudly on the missing class.
if ($app_root !== '' && is_dir($app_root . '/web/core/modules')) {
  $core_modules = $app_root . '/web/core/modules/';
  spl_autoload_register(function ($class) use ($core_modules) {
    if (strncmp('Drupal\\', $class, 7) !== 0) {
      return;
    }
    // Drupal\<module>\<Rest> → web/core/modules/<module>/src/<Rest>.php
    $parts = explode('\\', $class);
    if (count($parts) < 3) {
      return;
    }
    $module = $parts[1];
    $rest = implode('/', array_slice($parts, 2));
    $file = $core_modules . $module . '/src/' . $rest . '.php';
    if (file_exists($file)) {
      require_once $file;
    }
  });
}

// Register the cd_event_ics namespace since it's not in Composer's autoloader.
spl_autoload_register(function ($class) {
  $prefix = 'Drupal\\cd_event_ics\\';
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
