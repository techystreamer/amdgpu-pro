<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

require_once __DIR__ . '/lib.php';

echo json_encode([
    'ok' => true,
    'containers' => amdgpu_scan_containers(),
    'devices' => [
        'dri_dir' => is_dir('/dev/dri'),
        'kfd' => amdgpu_inspect_dev_node('/dev/kfd'),
        'render_nodes' => array_map('amdgpu_inspect_dev_node', glob('/dev/dri/renderD*') ?: []),
        'card_nodes' => array_map('amdgpu_inspect_dev_node', glob('/dev/dri/card[0-9]*') ?: []),
    ],
], JSON_UNESCAPED_SLASHES);
