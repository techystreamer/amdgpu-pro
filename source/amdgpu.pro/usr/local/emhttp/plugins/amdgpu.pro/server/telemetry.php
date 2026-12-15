<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

require_once __DIR__ . '/lib.php';

$gpus = amdgpu_discover_gpus();
$procs = amdgpu_get_gpu_processes();
$settings = amdgpu_load_settings();

// Strip internal filesystem paths from public JSON response
$publicGpus = array_map(static function (array $g): array {
    unset($g['sysfs_path'], $g['hwmon_path']);
    return $g;
}, $gpus);

echo json_encode([
    'ok' => true,
    'timestamp' => time(),
    'gpus' => $publicGpus,
    'processes' => $procs,
    'settings' => [
        'apply_on_boot' => $settings['apply_on_boot'],
        'fix_permissions_on_boot' => $settings['fix_permissions_on_boot'],
        'poll_interval_ms' => $settings['poll_interval_ms'],
    ],
], JSON_UNESCAPED_SLASHES);
