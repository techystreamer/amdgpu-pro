#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Re-applies saved AMD GPU Pro tuning and optional /dev/dri permissions at Unraid boot / array start.
 */

require_once '/usr/local/emhttp/plugins/amdgpu.pro/server/lib.php';

$cfg = amdgpu_load_settings();

if (!empty($cfg['fix_permissions_on_boot'])) {
    $modeStr = (($cfg['device_permission_mode'] ?? '0660') === '0666') ? '0666' : '0660';
    $modeOct = ($modeStr === '0666') ? 0666 : 0660;
    $applyNode = static function (string $node) use ($modeOct): void {
        if (is_link($node) || !file_exists($node)) {
            return;
        }
        $st = @lstat($node);
        if ($st === false || (($st['mode'] & 0170000) !== 0020000)) {
            return;
        }
        @chgrp($node, 'video');
        @chmod($node, $modeOct);
    };

    if (is_dir('/dev/dri') && !is_link('/dev/dri')) {
        @chmod('/dev/dri', 0755);
        foreach (glob('/dev/dri/*') ?: [] as $node) {
            if (preg_match('#^/dev/dri/(card|renderD)\d+$#', $node)) {
                $applyNode($node);
            }
        }
    }
    $applyNode('/dev/kfd');
}

if (!empty($cfg['apply_on_boot']) && !empty($cfg['gpus']) && is_array($cfg['gpus'])) {
    foreach ($cfg['gpus'] as $pci => $params) {
        if (is_string($pci) && is_array($params)) {
            amdgpu_apply_gpu_tuning($pci, $params, false);
        }
    }
}
