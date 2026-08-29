<?php

/**
 * @file
 * Bootstrap for byte_theme PHPUnit tests.
 */

// Find the project Composer autoloader by walking up from the theme directory.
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

// Core-module namespaces are registered by Drupal's runtime bootstrap rather
// than Composer. These unit tests need file.module interfaces without booting a
// kernel, so map Drupal\<module>\ classes to core/modules/<module>/src/.
if ($app_root !== '' && is_dir($app_root . '/web/core/modules')) {
  $core_modules = $app_root . '/web/core/modules/';
  spl_autoload_register(function ($class) use ($core_modules) {
    if (strncmp('Drupal\\', $class, 7) !== 0) {
      return;
    }

    $parts = explode('\\', $class);
    if (count($parts) < 3) {
      return;
    }

    $module = $parts[1];
    $relative_class = implode('/', array_slice($parts, 2));
    $file = $core_modules . $module . '/src/' . $relative_class . '.php';
    if (file_exists($file)) {
      require_once $file;
    }
  });
}

// Register the theme namespace, which is also normally registered by Drupal.
spl_autoload_register(function ($class) {
  $prefix = 'Drupal\\byte_theme\\';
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

// ThemeHooks uses Drupal's procedural settings accessor. A plain unit suite has
// no theme bootstrap, so expose a narrowly-scoped test value instead.
if (!function_exists('theme_get_setting')) {
  function theme_get_setting($setting_name, $theme = NULL) {
    return $GLOBALS['byte_theme_test_theme_settings'][$setting_name] ?? NULL;
  }
}
