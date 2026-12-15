<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/lib.php';
amdgpu_require_post_csrf();

$pci = trim((string)($_POST['pci'] ?? ''));
$persist = filter_var($_POST['persist'] ?? true, FILTER_VALIDATE_BOOLEAN);

$params = [
    'reset_stock' => filter_var($_POST['reset_stock'] ?? false, FILTER_VALIDATE_BOOLEAN),
    'power_cap_w' => $_POST['power_cap_w'] ?? null,
    'perf_level' => $_POST['perf_level'] ?? null,
    'profile_index' => $_POST['profile_index'] ?? null,
    'fan_mode' => $_POST['fan_mode'] ?? null,
    'fan_pwm_pct' => $_POST['fan_pwm_pct'] ?? null,
    'apply_on_boot' => filter_var($_POST['apply_on_boot'] ?? true, FILTER_VALIDATE_BOOLEAN),
];

$res = amdgpu_apply_gpu_tuning($pci, $params, $persist);
echo json_encode($res, JSON_UNESCAPED_SLASHES);
