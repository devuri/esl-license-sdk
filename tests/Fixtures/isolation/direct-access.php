<?php

/*
 * Includes an SDK init.php outside WordPress (no ABSPATH). The SDK must stop
 * before declaring anything.
 *
 *     php direct-access.php <path to init.php>
 */

register_shutdown_function(static function (): void {
    $declared = array_values(array_filter(get_declared_classes(), static fn ($c) => false !== stripos($c, 'LicenseSDK')));
    echo json_encode(['declared' => $declared]);
});

require $argv[1];

echo 'not reached';
