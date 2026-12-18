<?php

/*
 * Loads plugins the way WordPress does, each with its own bundled SDK copy, and
 * reports what was declared and registered as JSON.
 *
 *     php load-plugins.php '<json list of plugin main files>'
 */

declare(strict_types=1);

require __DIR__ . '/wordpress.php';

$before = [
    'functions' => get_defined_functions()['user'],
    'constants' => array_keys(get_defined_constants(true)['user'] ?? []),
    'classes'   => get_declared_classes(),
];

$report = ['plugins' => []];
foreach (json_decode($argv[1], true) as $plugin) {
    // Include the main file in its own scope, as WordPress does, and pick up
    // the SDK instance the plugin keeps in $license.
    // A plugin whose registration throws is reported with its error.
    $error   = null;
    $license = null;
    try {
        $license = (static function (string $__file) {
            include $__file;

            return $license ?? null;
        })($plugin);
    } catch (Throwable $e) {
        $error = get_class($e) . ': ' . $e->getMessage();
    }
    $report['plugins'][basename(dirname($plugin))] = [
        'error'   => $error,
        'class'   => null === $license ? null : get_class($license),
        'file'    => null === $license ? null : (new ReflectionClass($license))->getFileName(),
        'version' => null === $license ? null : $license::SDK_VERSION,
        'route'   => null === $license ? null : $license->get_route_id(),
        // SHA-256 of the PEM the plugin's SDK instance verifies licenses with.
        'key'     => null === $license ? null : hash('sha256', (new ReflectionProperty($license, 'product'))->getValue($license)['public_key']),
    ];
}

do_action('rest_api_init');

$report['routes']     = $GLOBALS['wp_test']['routes'];
$report['wrong']      = $GLOBALS['wp_test']['wrong'];
$report['shortcodes'] = array_keys($GLOBALS['wp_test']['shortcodes']);
$report['new'] = [
    'functions' => array_values(array_diff(get_defined_functions()['user'], $before['functions'])),
    'constants' => array_values(array_diff(array_keys(get_defined_constants(true)['user'] ?? []), $before['constants'])),
    'classes'   => array_values(array_diff(get_declared_classes(), $before['classes'])),
];

echo json_encode($report, JSON_UNESCAPED_SLASHES);
