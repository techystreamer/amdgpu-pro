<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/lib.php';
amdgpu_require_post_csrf();

// Default to least-privilege group access (0660 root:video); only allow 0666 when explicitly requested
$reqMode = trim((string)($_POST['mode'] ?? '0660'));
$modeStr = ($reqMode === '0666') ? '0666' : '0660';
$modeOct = ($modeStr === '0666') ? 0666 : 0660;
$persistBoot = filter_var($_POST['persist_boot'] ?? false, FILTER_VALIDATE_BOOLEAN);
$changed = [];

$applyNode = static function (string $node) use ($modeOct, $modeStr, &$changed): void {
    if (is_link($node) || !file_exists($node)) {
        return;
    }
    $st = @lstat($node);
    // Only touch real character device nodes (S_IFCHR = 0020000)
    if ($st === false || (($st['mode'] & 0170000) !== 0020000)) {
        return;
    }
    @chgrp($node, 'video');
    if (@chmod($node, $modeOct)) {
        $changed[] = "{$node} ({$modeStr} video)";
    }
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

$cfg = amdgpu_load_settings();
$cfg['fix_permissions_on_boot'] = $persistBoot;
$cfg['device_permission_mode'] = $modeStr;
amdgpu_save_settings($cfg);

echo json_encode([
    'ok' => true,
    'mode' => $modeStr,
    'changed' => $changed,
    'fix_permissions_on_boot' => $persistBoot,
    'message' => !empty($changed)
        ? ('Permissions updated: ' . implode(', ', $changed))
        : 'No /dev/dri or /dev/kfd character device nodes found to update.',
], JSON_UNESCAPED_SLASHES);
