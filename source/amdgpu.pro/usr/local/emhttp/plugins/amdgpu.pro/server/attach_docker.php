<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/lib.php';
amdgpu_require_post_csrf();

$templateFile = trim((string)($_POST['template_file'] ?? ''));
$addDri = filter_var($_POST['add_dri'] ?? true, FILTER_VALIDATE_BOOLEAN);
$addKfd = filter_var($_POST['add_kfd'] ?? false, FILTER_VALIDATE_BOOLEAN);
$hsaOverride = isset($_POST['hsa_override']) && trim((string)$_POST['hsa_override']) !== ''
    ? trim((string)$_POST['hsa_override'])
    : null;

$res = amdgpu_attach_template($templateFile, $addDri, $addKfd, $hsaOverride);
echo json_encode($res, JSON_UNESCAPED_SLASHES);
