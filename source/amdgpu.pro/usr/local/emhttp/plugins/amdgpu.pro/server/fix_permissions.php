<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/lib.php';
amdgpu_require_post_csrf();

$persistBoot = filter_var($_POST['persist_boot'] ?? true, FILTER_VALIDATE_BOOLEAN);
$changed = [];

if (is_dir('/dev/dri')) {
    @chmod('/dev/dri', 0755);
    foreach (glob('/dev/dri/{card,renderD}*', GLOB_BRACE) ?: [] as $node) {
        if (@chmod($node, 0666)) {
            $changed[] = $node . ' (0666)';
        }
    }
}
if (file_exists('/dev/kfd')) {
    if (@chmod('/dev/kfd', 0666)) {
        $changed[] = '/dev/kfd (0666)';
    }
}

$cfg = amdgpu_load_settings();
$cfg['fix_permissions_on_boot'] = $persistBoot;
amdgpu_save_settings($cfg);

echo json_encode([
    'ok' => true,
    'changed' => $changed,
    'fix_permissions_on_boot' => $persistBoot,
    'message' => !empty($changed)
        ? ('Permissions updated: ' . implode(', ', $changed))
        : 'No /dev/dri or /dev/kfd nodes found to update.',
], JSON_UNESCAPED_SLASHES);
