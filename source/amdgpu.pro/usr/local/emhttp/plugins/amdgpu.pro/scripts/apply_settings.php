#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Re-applies saved AMD GPU Pro tuning and /dev/dri permissions at Unraid boot / array start.
 */

require_once '/usr/local/emhttp/plugins/amdgpu.pro/server/lib.php';

$cfg = amdgpu_load_settings();

if (!empty($cfg['fix_permissions_on_boot'])) {
    if (is_dir('/dev/dri')) {
        @chmod('/dev/dri', 0755);
        foreach (glob('/dev/dri/{card,renderD}*', GLOB_BRACE) ?: [] as $node) {
            @chmod($node, 0666);
        }
    }
    if (file_exists('/dev/kfd')) {
        @chmod('/dev/kfd', 0666);
    }
}

if (!empty($cfg['apply_on_boot']) && !empty($cfg['gpus']) && is_array($cfg['gpus'])) {
    foreach ($cfg['gpus'] as $pci => $params) {
        if (is_string($pci) && is_array($params)) {
            amdgpu_apply_gpu_tuning($pci, $params, false);
        }
    }
}
