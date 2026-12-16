<?php
declare(strict_types=1);

/**
 * AMD GPU Pro — Core backend library for Unraid 7.x
 * Pure Linux sysfs + hwmon + DRM fdinfo + Docker template helpers (zero binary dependencies).
 */

const AMDGPU_PRO_PLUGIN = 'amdgpu.pro';
const AMDGPU_PRO_CFG_DIR = '/boot/config/plugins/amdgpu.pro';
const AMDGPU_PRO_CFG_FILE = '/boot/config/plugins/amdgpu.pro/settings.json';
const AMDGPU_PRO_TEMPLATES_DIR = '/boot/config/plugins/dockerMan/templates-user';
const AMDGPU_PRO_CACHE_DIR = '/run/amdgpu.pro';
const AMDGPU_PRO_FDINFO_CACHE = AMDGPU_PRO_CACHE_DIR . '/fdinfo.json';
const AMDGPU_PRO_DOCKER_CACHE = AMDGPU_PRO_CACHE_DIR . '/docker_map.json';

/**
 * Keep telemetry caches in a private, root-owned runtime directory.
 * Refuse unexpected existing paths rather than following or repairing them.
 */
function amdgpu_cache_ready(): bool {
    if (!file_exists(AMDGPU_PRO_CACHE_DIR) && !is_link(AMDGPU_PRO_CACHE_DIR)) {
        @mkdir(AMDGPU_PRO_CACHE_DIR, 0700);
    }
    clearstatcache(true, AMDGPU_PRO_CACHE_DIR);
    $stat = @lstat(AMDGPU_PRO_CACHE_DIR);
    return $stat !== false
        && ($stat['mode'] & 0170000) === 0040000
        && $stat['uid'] === 0
        && ($stat['mode'] & 0777) === 0700;
}

/**
 * Atomically replace a cache without exposing partial JSON to parallel polls.
 * Cache failure must not prevent returning freshly collected telemetry.
 */
function amdgpu_write_cache(string $path, array $data): void {
    if (!in_array($path, [AMDGPU_PRO_FDINFO_CACHE, AMDGPU_PRO_DOCKER_CACHE], true)
        || !amdgpu_cache_ready()) {
        return;
    }
    $json = json_encode($data);
    if ($json === false) {
        return;
    }
    $tmp = @tempnam(AMDGPU_PRO_CACHE_DIR, '.cache-');
    if ($tmp === false) {
        return;
    }
    // tempnam may fall back to the system temp directory if creation fails.
    if (dirname($tmp) !== AMDGPU_PRO_CACHE_DIR) {
        @unlink($tmp);
        return;
    }
    try {
        if (@file_put_contents($tmp, $json) === strlen($json)) {
            @rename($tmp, $path);
        }
    } finally {
        if (is_file($tmp)) {
            @unlink($tmp);
        }
    }
}

/**
 * Read a sysfs file cleanly, returning null if unreadable.
 */
function amdgpu_read_file(string $path): ?string {
    if (!is_readable($path)) {
        return null;
    }
    $val = @file_get_contents($path);
    return ($val === false) ? null : trim($val);
}

/**
 * Read an integer from a sysfs file.
 */
function amdgpu_read_int(string $path): ?int {
    $raw = amdgpu_read_file($path);
    if ($raw === null || !preg_match('/^-?\d+$/', $raw)) {
        return null;
    }
    return (int)$raw;
}

/**
 * Validate a PCI BDF address (e.g., 0000:45:00.0).
 */
function amdgpu_valid_pci(string $pci): bool {
    return (bool)preg_match('/^[0-9a-f]{4}:[0-9a-f]{2}:[0-9a-f]{2}\.[0-7]$/i', $pci);
}

/**
 * Load saved settings from flash drive.
 */
function amdgpu_load_settings(): array {
    $defaults = [
        'apply_on_boot' => true,
        'fix_permissions_on_boot' => false,
        'poll_interval_ms' => 2000,
        'gpus' => [],
    ];
    if (!is_readable(AMDGPU_PRO_CFG_FILE)) {
        return $defaults;
    }
    $decoded = json_decode((string)@file_get_contents(AMDGPU_PRO_CFG_FILE), true);
    if (!is_array($decoded)) {
        return $defaults;
    }
    return array_merge($defaults, $decoded);
}

/**
 * Persist settings safely to flash drive.
 */
function amdgpu_save_settings(array $settings): bool {
    if (!is_dir(AMDGPU_PRO_CFG_DIR)) {
        @mkdir(AMDGPU_PRO_CFG_DIR, 0755, true);
    }
    $json = json_encode($settings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    $tmp = AMDGPU_PRO_CFG_FILE . '.tmp';
    if (@file_put_contents($tmp, $json) === false) {
        return false;
    }
    return @rename($tmp, AMDGPU_PRO_CFG_FILE);
}

/**
 * Verify Unraid CSRF token on POST requests.
 */
function amdgpu_require_post_csrf(): void {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        http_response_code(405);
        echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
        exit;
    }
    $varFile = '/var/local/emhttp/var.ini';
    if (is_readable($varFile)) {
        $vars = @parse_ini_file($varFile);
        $expected = is_array($vars) ? ($vars['csrf_token'] ?? '') : '';
        $provided = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        if ($expected !== '' && !hash_equals($expected, (string)$provided)) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'Invalid CSRF token']);
            exit;
        }
    }
}

/**
 * Lookup clean human-readable model name & architecture metadata from lspci + PCI device ID.
 */
function amdgpu_detect_model_and_codecs(string $pci, string $deviceHex): array {
    $rawDesc = '';
    $shortPci = preg_replace('/^0000:/i', '', $pci);
    $cmd = 'lspci -s ' . escapeshellarg($shortPci) . ' 2>/dev/null';
    $out = trim((string)@shell_exec($cmd));
    if ($out !== '') {
        // Strip leading BDF + class prefix
        $rawDesc = preg_replace('/^[0-9a-f:.]+\s+[^:]+:\s*/i', '', $out);
        $rawDesc = str_replace('Advanced Micro Devices, Inc. [AMD/ATI] ', '', $rawDesc);
    }

    // Extract clean bracketed Radeon name if present
    $name = $rawDesc !== '' ? $rawDesc : ('AMD Radeon GPU (' . $deviceHex . ')');
    if (preg_match('/\[((?:Radeon|Instinct|FirePro|AMD)[^\]]+)\]/i', $rawDesc, $m)) {
        $name = 'AMD ' . trim($m[1]);
        $name = preg_replace('/^AMD\s+AMD\s+/i', 'AMD ', $name);
    }

    $dev = strtolower($deviceHex);
    $rawLower = strtolower($rawDesc);

    // Architecture & VCN Codec Capability Matrix
    $arch = 'AMD Radeon';
    $rocmOverride = null;
    $codecs = [
        'h264' => ['decode' => true, 'encode' => true],
        'hevc' => ['decode' => true, 'encode' => true],
        'hevc10' => ['decode' => true, 'encode' => true],
        'vp9' => ['decode' => true, 'encode' => false],
        'av1' => ['decode' => false, 'encode' => false],
    ];

    if (preg_match('/navi 4[0-9]|rx 90[0-9]{2}/', $rawLower) || in_array($dev, ['0x7550', '0x7590'], true)) {
        $arch = 'RDNA 4 (VCN 5.0)';
        $codecs['av1'] = ['decode' => true, 'encode' => true];
    } elseif (preg_match('/navi 3[0-9]|rx 7[0-9]{3}/', $rawLower) || in_array($dev, ['0x744c', '0x747e', '0x7480', '0x7483'], true)) {
        $arch = 'RDNA 3 (VCN 4.0)';
        $codecs['av1'] = ['decode' => true, 'encode' => true];
        $rocmOverride = '11.0.0';
    } elseif (preg_match('/navi 2[1-4]|rx 6[0-9]{3}/', $rawLower) || in_array($dev, ['0x73bf', '0x73df', '0x73ff', '0x73ef', '0x743f'], true)) {
        $arch = 'RDNA 2 (VCN 3.0)';
        // Navi 24 (RX 6400/6500 XT: 0x743f) famously lacks hardware encode & AV1 decode
        if ($dev === '0x743f' || str_contains($rawLower, 'navi 24')) {
            $arch = 'RDNA 2 (Navi 24 / VCN 3.0 — Decode Only)';
            $codecs['h264']['encode'] = false;
            $codecs['hevc']['encode'] = false;
            $codecs['hevc10']['encode'] = false;
            $codecs['av1'] = ['decode' => false, 'encode' => false];
        } else {
            $codecs['av1'] = ['decode' => true, 'encode' => false];
        }
        $rocmOverride = '10.3.0';
    } elseif (preg_match('/navi 1[0-4]|rx 5[0-9]{3}/', $rawLower) || in_array($dev, ['0x731f', '0x7340'], true)) {
        $arch = 'RDNA 1 (VCN 2.0)';
        $rocmOverride = '10.3.0';
    } elseif (preg_match('/phoenix|hawk point|strix|rembrandt|raphael|granite|mendocino/', $rawLower)) {
        $arch = 'Ryzen APU (RDNA 2/3 iGPU)';
        $codecs['av1'] = ['decode' => true, 'encode' => (bool)preg_match('/phoenix|hawk|strix/', $rawLower)];
    } elseif (preg_match('/cezanne|renoir|lucienne|barcelo|picasso|raven|vega/', $rawLower)) {
        $arch = 'Vega / Ryzen APU (VCN 1/2)';
        $codecs['hevc10']['encode'] = false;
    } elseif (preg_match('/polaris|elle?smere|baffin|rx [45][6789]0/', $rawLower)) {
        $arch = 'Polaris (UVD/VCE)';
        $codecs['hevc10']['encode'] = false;
        $codecs['vp9']['decode'] = false;
    }

    return [
        'name' => $name,
        'raw_desc' => $rawDesc,
        'arch' => $arch,
        'rocm_override' => $rocmOverride,
        'codecs' => $codecs,
    ];
}

/**
 * Parse pp_dpm_sclk / pp_dpm_mclk to get active and max MHz.
 */
function amdgpu_parse_dpm_clocks(?string $raw): array {
    $result = ['current_mhz' => null, 'max_mhz' => null, 'states' => []];
    if ($raw === null || $raw === '') {
        return $result;
    }
    foreach (preg_split('/\r?\n/', $raw) as $line) {
        if (preg_match('/^\s*(\d+):\s*(\d+)\s*Mhz\s*(\*)?/i', $line, $m)) {
            $mhz = (int)$m[2];
            $active = !empty($m[3]);
            $result['states'][] = ['idx' => (int)$m[1], 'mhz' => $mhz, 'active' => $active];
            if ($result['max_mhz'] === null || $mhz > $result['max_mhz']) {
                $result['max_mhz'] = $mhz;
            }
            if ($active) {
                $result['current_mhz'] = $mhz;
            }
        }
    }
    return $result;
}

/**
 * Parse pp_power_profile_mode into a clean list of available profiles + active index.
 */
function amdgpu_parse_power_profiles(?string $raw): array {
    $profiles = [];
    $activeIdx = null;
    if ($raw === null || $raw === '') {
        return ['active' => null, 'available' => []];
    }
    foreach (preg_split('/\r?\n/', $raw) as $line) {
        // Matches lines like: " 1 3D_FULL_SCREEN*:" or " 0 BOOTUP_DEFAULT :" or " 3 VIDEO :"
        if (preg_match('/^\s*(\d+)\s+([A-Z0-9_]+)\s*(\*)?\s*:/', $line, $m)) {
            $idx = (int)$m[1];
            $label = trim($m[2]);
            $isActive = !empty($m[3]);
            $profiles[] = ['index' => $idx, 'name' => $label, 'active' => $isActive];
            if ($isActive) {
                $activeIdx = $idx;
            }
        }
    }
    return ['active' => $activeIdx, 'available' => $profiles];
}

/**
 * Inspect a /dev node (exists, perms octal, group name, world rw).
 */
function amdgpu_inspect_dev_node(string $path): array {
    if (!file_exists($path)) {
        return ['path' => $path, 'exists' => false, 'mode' => null, 'group' => null, 'accessible' => false];
    }
    $perms = @fileperms($path);
    $mode = ($perms !== false) ? sprintf('%04o', $perms & 0777) : null;
    $gid = @filegroup($path);
    $ginfo = ($gid !== false && function_exists('posix_getgrgid')) ? @posix_getgrgid($gid) : false;
    $group = is_array($ginfo) ? ($ginfo['name'] ?? (string)$gid) : (string)$gid;
    // Accessible to non-root Docker containers if mode allows group rw (0660+) or world rw (0666)
    $accessible = ($perms !== false) && (($perms & 0066) !== 0);
    return [
        'path' => $path,
        'exists' => true,
        'mode' => $mode,
        'group' => $group,
        'gid' => $gid !== false ? $gid : null,
        'accessible' => $accessible,
    ];
}

/**
 * Discover all AMD GPUs (both amdgpu-bound DRM cards and vfio-pci VM-bound cards).
 */
function amdgpu_discover_gpus(): array {
    $gpus = [];
    $seenPci = [];

    // 1. Scan active DRM cards bound to amdgpu
    $cards = glob('/sys/class/drm/card[0-9]*') ?: [];
    natsort($cards);
    foreach ($cards as $cardPath) {
        if (!preg_match('#/card(\d+)$#', $cardPath, $cm)) {
            continue;
        }
        $devPath = $cardPath . '/device';
        $vendor = strtolower((string)amdgpu_read_file($devPath . '/vendor'));
        if ($vendor !== '0x1002') {
            continue;
        }

        $pci = basename((string)@realpath($devPath));
        $seenPci[$pci] = true;
        $deviceHex = strtolower((string)amdgpu_read_file($devPath . '/device'));
        $driverLink = @readlink($devPath . '/driver');
        $driver = $driverLink ? basename($driverLink) : 'unknown';

        $meta = amdgpu_detect_model_and_codecs($pci, $deviceHex);

        // Find matching renderD node for this card
        $renderNode = null;
        $drmNodes = glob($devPath . '/drm/renderD*') ?: [];
        if (!empty($drmNodes)) {
            $renderNode = '/dev/dri/' . basename($drmNodes[0]);
        }
        $cardNode = '/dev/dri/card' . $cm[1];

        // Locate hwmon directory
        $hwmonDirs = glob($devPath . '/hwmon/hwmon*') ?: [];
        $hwmon = $hwmonDirs[0] ?? null;

        // Temperatures (edge / junction / mem)
        $temps = ['edge' => null, 'junction' => null, 'mem' => null];
        if ($hwmon !== null) {
            for ($i = 1; $i <= 5; $i++) {
                $val = amdgpu_read_int($hwmon . "/temp{$i}_input");
                if ($val === null) {
                    continue;
                }
                $label = strtolower((string)amdgpu_read_file($hwmon . "/temp{$i}_label"));
                $c = round($val / 1000.0, 1);
                if ($label === 'edge' || ($label === '' && $i === 1)) {
                    $temps['edge'] = $c;
                } elseif ($label === 'junction' || $label === 'hotspot') {
                    $temps['junction'] = $c;
                } elseif ($label === 'mem' || $label === 'memory') {
                    $temps['mem'] = $c;
                }
            }
        }

        // Power metrics (microwatts -> watts)
        $powerNow = null;
        $powerCap = null;
        $powerMin = null;
        $powerMax = null;
        if ($hwmon !== null) {
            $pRaw = amdgpu_read_int($hwmon . '/power1_average') ?? amdgpu_read_int($hwmon . '/power1_input');
            $powerNow = ($pRaw !== null) ? round($pRaw / 1000000.0, 1) : null;
            $cRaw = amdgpu_read_int($hwmon . '/power1_cap');
            $powerCap = ($cRaw !== null) ? round($cRaw / 1000000.0, 1) : null;
            $minRaw = amdgpu_read_int($hwmon . '/power1_cap_min');
            $powerMin = ($minRaw !== null) ? round($minRaw / 1000000.0, 1) : null;
            $maxRaw = amdgpu_read_int($hwmon . '/power1_cap_max');
            $powerMax = ($maxRaw !== null) ? round($maxRaw / 1000000.0, 1) : null;
        }

        // Fan metrics
        $fanRpm = ($hwmon !== null) ? amdgpu_read_int($hwmon . '/fan1_input') : null;
        $pwm = ($hwmon !== null) ? amdgpu_read_int($hwmon . '/pwm1') : null;
        $pwmEnable = ($hwmon !== null) ? amdgpu_read_int($hwmon . '/pwm1_enable') : null;
        $pwmPct = ($pwm !== null) ? (int)round(($pwm / 255.0) * 100) : null;
        $fanControlSupported = ($hwmon !== null) && file_exists($hwmon . '/pwm1_enable');

        // VRAM & GTT
        $vramUsed = amdgpu_read_int($devPath . '/mem_info_vram_used');
        $vramTotal = amdgpu_read_int($devPath . '/mem_info_vram_total');
        $gttUsed = amdgpu_read_int($devPath . '/mem_info_gtt_used');
        $gttTotal = amdgpu_read_int($devPath . '/mem_info_gtt_total');
        $vramPct = ($vramUsed !== null && $vramTotal > 0) ? round(($vramUsed / $vramTotal) * 100.0, 1) : 0.0;

        // GPU utilization & clocks
        $gpuBusy = amdgpu_read_int($devPath . '/gpu_busy_percent');
        $sclk = amdgpu_parse_dpm_clocks(amdgpu_read_file($devPath . '/pp_dpm_sclk'));
        $mclk = amdgpu_parse_dpm_clocks(amdgpu_read_file($devPath . '/pp_dpm_mclk'));

        // Power performance level & workload profiles
        $perfLevel = amdgpu_read_file($devPath . '/power_dpm_force_performance_level');
        $profiles = amdgpu_parse_power_profiles(amdgpu_read_file($devPath . '/pp_power_profile_mode'));

        // PCIe link
        $pcieSpeed = amdgpu_read_file($devPath . '/current_link_speed');
        $pcieWidth = amdgpu_read_file($devPath . '/current_link_width');
        $pcieMaxSpeed = amdgpu_read_file($devPath . '/max_link_speed');
        $pcieMaxWidth = amdgpu_read_file($devPath . '/max_link_width');

        $gpus[] = [
            'id' => 'card' . $cm[1],
            'pci' => $pci,
            'vendor' => $vendor,
            'device_id' => $deviceHex,
            'driver' => $driver,
            'vfio_bound' => false,
            'name' => $meta['name'],
            'raw_desc' => $meta['raw_desc'],
            'arch' => $meta['arch'],
            'rocm_override' => $meta['rocm_override'],
            'codecs' => $meta['codecs'],
            'gpu_busy_pct' => $gpuBusy ?? 0,
            'vram' => [
                'used_bytes' => $vramUsed ?? 0,
                'total_bytes' => $vramTotal ?? 0,
                'used_mib' => $vramUsed !== null ? round($vramUsed / 1048576.0, 1) : 0.0,
                'total_mib' => $vramTotal !== null ? round($vramTotal / 1048576.0, 1) : 0.0,
                'pct' => $vramPct,
            ],
            'gtt' => [
                'used_mib' => $gttUsed !== null ? round($gttUsed / 1048576.0, 1) : 0.0,
                'total_mib' => $gttTotal !== null ? round($gttTotal / 1048576.0, 1) : 0.0,
            ],
            'temps' => $temps,
            'power' => [
                'now_w' => $powerNow,
                'cap_w' => $powerCap,
                'min_w' => $powerMin,
                'max_w' => $powerMax,
                'pct' => ($powerNow !== null && $powerCap > 0) ? min(100.0, round(($powerNow / $powerCap) * 100.0, 1)) : 0.0,
                'writable' => ($hwmon !== null) && is_writable($hwmon . '/power1_cap') && $powerMin !== null && $powerMax !== null && $powerMax > $powerMin,
            ],
            'fan' => [
                'rpm' => $fanRpm,
                'pwm' => $pwm,
                'pwm_pct' => $pwmPct,
                'mode' => $pwmEnable, // 1 = manual, 2 = auto, 0 = full
                'zero_rpm' => ($fanRpm === 0 && ($pwmEnable === 2 || $pwm === 0)),
                'supported' => $fanControlSupported,
            ],
            'clocks' => [
                'sclk_mhz' => $sclk['current_mhz'],
                'sclk_max_mhz' => $sclk['max_mhz'],
                'mclk_mhz' => $mclk['current_mhz'],
                'mclk_max_mhz' => $mclk['max_mhz'],
            ],
            'pcie' => [
                'speed' => $pcieSpeed,
                'width' => $pcieWidth,
                'max_speed' => $pcieMaxSpeed,
                'max_width' => $pcieMaxWidth,
            ],
            'tuning' => [
                'perf_level' => $perfLevel,
                'perf_writable' => is_writable($devPath . '/power_dpm_force_performance_level'),
                'active_profile' => $profiles['active'],
                'profiles' => $profiles['available'],
                'profile_writable' => is_writable($devPath . '/pp_power_profile_mode'),
            ],
            'nodes' => [
                'card' => amdgpu_inspect_dev_node($cardNode),
                'render' => $renderNode ? amdgpu_inspect_dev_node($renderNode) : ['path' => null, 'exists' => false],
                'kfd' => amdgpu_inspect_dev_node('/dev/kfd'),
            ],
            'sysfs_path' => $devPath,
            'hwmon_path' => $hwmon,
        ];
    }

    // 2. Also detect any AMD VGA/3D PCI devices bound to vfio-pci (VM passthrough)
    $pciDirs = glob('/sys/bus/pci/devices/*') ?: [];
    foreach ($pciDirs as $pDir) {
        $pci = basename($pDir);
        if (isset($seenPci[$pci])) {
            continue;
        }
        $vendor = strtolower((string)amdgpu_read_file($pDir . '/vendor'));
        $class = strtolower((string)amdgpu_read_file($pDir . '/class'));
        if ($vendor !== '0x1002' || (!str_starts_with($class, '0x0300') && !str_starts_with($class, '0x0380'))) {
            continue;
        }
        $deviceHex = strtolower((string)amdgpu_read_file($pDir . '/device'));
        $driverLink = @readlink($pDir . '/driver');
        $driver = $driverLink ? basename($driverLink) : 'unbound';
        $meta = amdgpu_detect_model_and_codecs($pci, $deviceHex);
        $gpus[] = [
            'id' => 'pci-' . str_replace([':', '.'], '-', $pci),
            'pci' => $pci,
            'vendor' => $vendor,
            'device_id' => $deviceHex,
            'driver' => $driver,
            'vfio_bound' => ($driver === 'vfio-pci'),
            'name' => $meta['name'],
            'raw_desc' => $meta['raw_desc'],
            'arch' => $meta['arch'],
            'rocm_override' => $meta['rocm_override'],
            'codecs' => $meta['codecs'],
            'gpu_busy_pct' => 0,
            'vram' => ['used_bytes' => 0, 'total_bytes' => 0, 'used_mib' => 0, 'total_mib' => 0, 'pct' => 0],
            'gtt' => ['used_mib' => 0, 'total_mib' => 0],
            'temps' => ['edge' => null, 'junction' => null, 'mem' => null],
            'power' => ['now_w' => null, 'cap_w' => null, 'min_w' => null, 'max_w' => null, 'pct' => 0, 'writable' => false],
            'fan' => ['rpm' => null, 'pwm' => null, 'pwm_pct' => null, 'mode' => null, 'zero_rpm' => false, 'supported' => false],
            'clocks' => ['sclk_mhz' => null, 'sclk_max_mhz' => null, 'mclk_mhz' => null, 'mclk_max_mhz' => null],
            'pcie' => ['speed' => null, 'width' => null, 'max_speed' => null, 'max_width' => null],
            'tuning' => ['perf_level' => null, 'perf_writable' => false, 'active_profile' => null, 'profiles' => [], 'profile_writable' => false],
            'nodes' => ['card' => ['exists' => false], 'render' => ['exists' => false], 'kfd' => amdgpu_inspect_dev_node('/dev/kfd')],
            'sysfs_path' => $pDir,
            'hwmon_path' => null,
        ];
    }

    return $gpus;
}

/**
 * Build a short-lived cache of Docker container full ID -> container name.
 */
function amdgpu_docker_id_map(): array {
    if (amdgpu_cache_ready() && is_readable(AMDGPU_PRO_DOCKER_CACHE) && (time() - (int)@filemtime(AMDGPU_PRO_DOCKER_CACHE)) < 5) {
        $cached = json_decode((string)@file_get_contents(AMDGPU_PRO_DOCKER_CACHE), true);
        if (is_array($cached)) {
            return $cached;
        }
    }
    $map = [];
    $out = (string)@shell_exec('docker ps --no-trunc --format "{{.ID}}|{{.Names}}" 2>/dev/null');
    foreach (preg_split('/\r?\n/', trim($out)) as $line) {
        if (str_contains($line, '|')) {
            [$id, $name] = explode('|', $line, 2);
            $map[trim($id)] = trim($name);
            $map[substr(trim($id), 0, 12)] = trim($name);
        }
    }
    amdgpu_write_cache(AMDGPU_PRO_DOCKER_CACHE, $map);
    return $map;
}

/**
 * Resolve a PID to a Docker container name if it runs inside Docker.
 */
function amdgpu_pid_to_container(int $pid, array $dockerMap): ?string {
    $cg = amdgpu_read_file("/proc/{$pid}/cgroup");
    if ($cg === null) {
        return null;
    }
    if (preg_match('/docker[-/]([0-9a-f]{12,64})/i', $cg, $m)) {
        $cid = $m[1];
        return $dockerMap[$cid] ?? ($dockerMap[substr($cid, 0, 12)] ?? ('docker:' . substr($cid, 0, 12)));
    }
    return null;
}

/**
 * Parse /proc/<pid>/fdinfo/* for live per-process & per-container AMD GPU usage (Linux 6.x DRM fdinfo).
 */
function amdgpu_get_gpu_processes(): array {
    $now = microtime(true);
    $prevData = [];
    if (amdgpu_cache_ready() && is_readable(AMDGPU_PRO_FDINFO_CACHE)) {
        $dec = json_decode((string)@file_get_contents(AMDGPU_PRO_FDINFO_CACHE), true);
        if (is_array($dec)) {
            $prevData = $dec;
        }
    }
    $prevTime = (float)($prevData['ts'] ?? 0);
    $prevClients = is_array($prevData['clients'] ?? null) ? $prevData['clients'] : [];
    $dtNs = ($prevTime > 0 && ($now - $prevTime) > 0.1 && ($now - $prevTime) < 30.0)
        ? ($now - $prevTime) * 1e9
        : 0.0;

    $dockerMap = amdgpu_docker_id_map();
    $clients = [];
    $newCache = [];

    $procDirs = glob('/proc/[0-9]*', GLOB_ONLYDIR) ?: [];
    foreach ($procDirs as $pDir) {
        $pid = (int)basename($pDir);
        if ($pid <= 1) {
            continue;
        }
        $fdinfoDir = $pDir . '/fdinfo';
        if (!is_dir($fdinfoDir) || !is_readable($fdinfoDir)) {
            continue;
        }
        $fds = @scandir($fdinfoDir);
        if (!is_array($fds)) {
            continue;
        }
        foreach ($fds as $fd) {
            if ($fd === '.' || $fd === '..') {
                continue;
            }
            $content = @file_get_contents($fdinfoDir . '/' . $fd);
            if ($content === false || !str_contains($content, 'drm-driver:') || !str_contains($content, 'amdgpu')) {
                continue;
            }
            $clientId = '';
            $pci = '';
            $vramKib = 0.0;
            $engines = ['gfx' => 0, 'dec' => 0, 'enc' => 0, 'compute' => 0];

            foreach (preg_split('/\r?\n/', $content) as $line) {
                if (preg_match('/^drm-client-id:\s*(\S+)/', $line, $m)) {
                    $clientId = $m[1];
                } elseif (preg_match('/^drm-pdev:\s*(\S+)/', $line, $m)) {
                    $pci = $m[1];
                } elseif (preg_match('/^drm-memory-vram:\s*(\d+)\s*(KiB|MiB|B)?/i', $line, $m)) {
                    $val = (float)$m[1];
                    $unit = strtolower($m[2] ?? 'kib');
                    $vramKib = ($unit === 'mib') ? ($val * 1024.0) : (($unit === 'b') ? ($val / 1024.0) : $val);
                } elseif (preg_match('/^drm-engine-(gfx|dec|enc|compute):\s*(\d+)\s*ns/i', $line, $m)) {
                    $engines[strtolower($m[1])] = (int)$m[2];
                }
            }

            $key = ($clientId !== '') ? ($pci . ':' . $clientId) : ($pci . ':pid:' . $pid);
            if (isset($clients[$key])) {
                continue; // Avoid double-counting dup'd file descriptors
            }

            $comm = amdgpu_read_file($pDir . '/comm') ?? 'unknown';
            $container = amdgpu_pid_to_container($pid, $dockerMap);

            $rates = ['gfx' => 0.0, 'dec' => 0.0, 'enc' => 0.0, 'compute' => 0.0];
            if ($dtNs > 0 && isset($prevClients[$key])) {
                foreach ($engines as $eng => $ns) {
                    $delta = $ns - (int)($prevClients[$key][$eng] ?? $ns);
                    if ($delta > 0) {
                        $rates[$eng] = min(100.0, round(($delta / $dtNs) * 100.0, 1));
                    }
                }
            }

            $newCache[$key] = $engines;
            $clients[$key] = [
                'pid' => $pid,
                'pci' => $pci,
                'process' => $comm,
                'container' => $container,
                'vram_mib' => round($vramKib / 1024.0, 1),
                'engines' => $rates,
            ];
        }
    }

    amdgpu_write_cache(AMDGPU_PRO_FDINFO_CACHE, ['ts' => $now, 'clients' => $newCache]);

    // Sort by VRAM usage desc
    $list = array_values($clients);
    usort($list, static fn($a, $b) => ($b['vram_mib'] <=> $a['vram_mib']));
    return $list;
}

/**
 * Known media / AI apps and tailored AMD GPU setup hints.
 */
function amdgpu_match_app_profile(string $name, string $image): ?array {
    $hay = strtolower($name . ' ' . $image);
    $catalog = [
        'plex' => [
            'app' => 'Plex Media Server',
            'category' => 'Media Transcoding',
            'needs_kfd' => false,
            'tip' => 'In Plex Settings → Transcoder: enable "Use hardware acceleration when available" & "Use hardware-accelerated video encoding", and select your AMD Radeon GPU under Hardware Transcoding Device.',
        ],
        'jellyfin' => [
            'app' => 'Jellyfin',
            'category' => 'Media Transcoding',
            'needs_kfd' => false,
            'tip' => 'In Jellyfin Dashboard → Playback → Transcoding: select "Video Acceleration API (VAAPI)", set VA-API Device to /dev/dri/renderD128, and enable H.264 / HEVC / VP9 / AV1 hardware decoding.',
        ],
        'emby' => [
            'app' => 'Emby Server',
            'category' => 'Media Transcoding',
            'needs_kfd' => false,
            'tip' => 'In Emby Settings → Transcoding: enable Advanced Hardware Acceleration and select VAAPI (/dev/dri/renderD128) for your AMD GPU.',
        ],
        'tdarr' => [
            'app' => 'Tdarr',
            'category' => 'Media Transcoding',
            'needs_kfd' => false,
            'tip' => 'Enable VAAPI transcode plugins in Tdarr and pass /dev/dri into your Tdarr node container.',
        ],
        'unmanic' => [
            'app' => 'Unmanic',
            'category' => 'Media Transcoding',
            'needs_kfd' => false,
            'tip' => 'Pass /dev/dri and choose VAAPI encoder plugins inside Unmanic.',
        ],
        'fileflows' => [
            'app' => 'FileFlows',
            'category' => 'Media Transcoding',
            'needs_kfd' => false,
            'tip' => 'Pass /dev/dri and select VAAPI in your FileFlows video encoding flow.',
        ],
        'handbrake' => [
            'app' => 'HandBrake',
            'category' => 'Media Transcoding',
            'needs_kfd' => false,
            'tip' => 'Pass /dev/dri and choose VCN / VAAPI encoders in HandBrake.',
        ],
        'frigate' => [
            'app' => 'Frigate NVR',
            'category' => 'NVR / Video',
            'needs_kfd' => false,
            'tip' => 'In Frigate config.yml under ffmpeg:, set hwaccel_args: preset-vaapi (and LIBVA_DRIVER_NAME=radeonsi).',
        ],
        'immich' => [
            'app' => 'Immich',
            'category' => 'Photos & ML',
            'needs_kfd' => true,
            'tip' => 'Pass /dev/dri for VAAPI video transcoding (and /dev/kfd for ROCm machine learning containers).',
        ],
        'ollama' => [
            'app' => 'Ollama (LLM)',
            'category' => 'AI / ROCm',
            'needs_kfd' => true,
            'tip' => 'Use image ollama/ollama:rocm, attach BOTH /dev/dri and /dev/kfd, and for RX 6600 / RDNA2 add env HSA_OVERRIDE_GFX_VERSION=10.3.0.',
        ],
        'comfyui' => [
            'app' => 'ComfyUI',
            'category' => 'AI / ROCm',
            'needs_kfd' => true,
            'tip' => 'Attach both /dev/dri and /dev/kfd for ROCm acceleration.',
        ],
        'scrypted' => [
            'app' => 'Scrypted',
            'category' => 'NVR / Video',
            'needs_kfd' => false,
            'tip' => 'Pass /dev/dri for AMD VA-API camera stream transcoding.',
        ],
    ];
    foreach ($catalog as $needle => $info) {
        if (str_contains($hay, $needle)) {
            return $info;
        }
    }
    return null;
}

/**
 * Scan Docker containers + Unraid user templates to inspect AMD GPU passthrough status.
 */
function amdgpu_scan_containers(): array {
    // 1. Index Unraid XML templates by container name
    $templatesByName = [];
    $xmlFiles = glob(AMDGPU_PRO_TEMPLATES_DIR . '/*.xml') ?: [];
    foreach ($xmlFiles as $file) {
        $xml = @simplexml_load_file($file);
        if (!$xml) {
            continue;
        }
        $cName = trim((string)($xml->Name ?? ''));
        if ($cName === '') {
            continue;
        }
        $extraParams = (string)($xml->ExtraParams ?? '');
        $hasDri = str_contains($extraParams, '/dev/dri');
        $hasKfd = str_contains($extraParams, '/dev/kfd');
        $hasHsa = false;
        foreach ($xml->Config as $cfg) {
            $type = strtolower((string)($cfg['Type'] ?? ''));
            $target = (string)($cfg['Target'] ?? '');
            $val = trim((string)$cfg);
            if ($type === 'device') {
                if (str_contains($val, '/dev/dri') || str_contains($target, '/dev/dri')) {
                    $hasDri = true;
                }
                if (str_contains($val, '/dev/kfd') || str_contains($target, '/dev/kfd')) {
                    $hasKfd = true;
                }
            } elseif ($type === 'variable' && strcasecmp($target, 'HSA_OVERRIDE_GFX_VERSION') === 0) {
                $hasHsa = true;
            }
        }
        $templatesByName[$cName] = [
            'template_file' => basename($file),
            'has_dri_tpl' => $hasDri,
            'has_kfd_tpl' => $hasKfd,
            'has_hsa_tpl' => $hasHsa,
        ];
    }

    // 2. Inspect live Docker containers
    $containers = [];
    $idsRaw = trim((string)@shell_exec('docker ps -a -q 2>/dev/null'));
    if ($idsRaw !== '') {
        $ids = preg_split('/\s+/', $idsRaw);
        $cmd = 'docker inspect ' . implode(' ', array_map('escapeshellarg', $ids)) . ' 2>/dev/null';
        $inspected = json_decode((string)@shell_exec($cmd), true);
        if (is_array($inspected)) {
            foreach ($inspected as $c) {
                $name = ltrim((string)($c['Name'] ?? ''), '/');
                $image = (string)($c['Config']['Image'] ?? '');
                $running = (bool)($c['State']['Running'] ?? false);
                $status = (string)($c['State']['Status'] ?? 'unknown');

                $devices = $c['HostConfig']['Devices'] ?? [];
                $hasDriLive = false;
                $hasKfdLive = false;
                if (is_array($devices)) {
                    foreach ($devices as $d) {
                        $hp = (string)($d['PathOnHost'] ?? '');
                        if (str_starts_with($hp, '/dev/dri')) {
                            $hasDriLive = true;
                        }
                        if ($hp === '/dev/kfd') {
                            $hasKfdLive = true;
                        }
                    }
                }
                $privileged = (bool)($c['HostConfig']['Privileged'] ?? false);
                $tpl = $templatesByName[$name] ?? null;
                $profile = amdgpu_match_app_profile($name, $image);

                $containers[] = [
                    'name' => $name,
                    'image' => $image,
                    'running' => $running,
                    'status' => $status,
                    'privileged' => $privileged,
                    'has_dri_live' => $hasDriLive,
                    'has_kfd_live' => $hasKfdLive,
                    'template_file' => $tpl['template_file'] ?? null,
                    'has_dri_tpl' => $tpl['has_dri_tpl'] ?? false,
                    'has_kfd_tpl' => $tpl['has_kfd_tpl'] ?? false,
                    'has_hsa_tpl' => $tpl['has_hsa_tpl'] ?? false,
                    'recommended' => $profile !== null,
                    'app_label' => $profile['app'] ?? null,
                    'category' => $profile['category'] ?? 'Other Container',
                    'needs_kfd' => $profile['needs_kfd'] ?? false,
                    'tip' => $profile['tip'] ?? 'Attach /dev/dri to expose AMD VA-API / Vulkan hardware acceleration to this container.',
                ];
            }
        }
    }

    // Sort: recommended media/AI apps first, then running, then alphabetical
    usort($containers, static function ($a, $b) {
        if ($a['recommended'] !== $b['recommended']) {
            return $a['recommended'] ? -1 : 1;
        }
        if ($a['running'] !== $b['running']) {
            return $a['running'] ? -1 : 1;
        }
        return strcasecmp($a['name'], $b['name']);
    });

    return $containers;
}

/**
 * Safely patch an Unraid Docker XML template to add /dev/dri (and optional /dev/kfd + HSA_OVERRIDE_GFX_VERSION).
 */
function amdgpu_attach_template(string $templateFile, bool $addDri, bool $addKfd, ?string $hsaOverride = null): array {
    $safeName = basename($templateFile);
    if ($safeName !== $templateFile || !str_ends_with($safeName, '.xml')) {
        return ['ok' => false, 'error' => 'Invalid template filename'];
    }
    $fullPath = AMDGPU_PRO_TEMPLATES_DIR . '/' . $safeName;
    if (!is_file($fullPath) || !is_readable($fullPath)) {
        return ['ok' => false, 'error' => 'Template file not found: ' . $safeName];
    }

    $dom = new DOMDocument();
    $dom->preserveWhiteSpace = false;
    $dom->formatOutput = true;
    if (!@$dom->load($fullPath)) {
        return ['ok' => false, 'error' => 'Failed to parse Docker XML template'];
    }
    $root = $dom->documentElement;
    if (!$root) {
        return ['ok' => false, 'error' => 'Empty XML document'];
    }

    $hasDri = false;
    $hasKfd = false;
    $hasHsa = false;
    foreach ($root->getElementsByTagName('Config') as $cfg) {
        $type = strtolower($cfg->getAttribute('Type'));
        $target = $cfg->getAttribute('Target');
        $val = trim($cfg->nodeValue);
        if ($type === 'device') {
            if (str_contains($val, '/dev/dri') || str_contains($target, '/dev/dri')) {
                $hasDri = true;
            }
            if (str_contains($val, '/dev/kfd') || str_contains($target, '/dev/kfd')) {
                $hasKfd = true;
            }
        } elseif ($type === 'variable' && strcasecmp($target, 'HSA_OVERRIDE_GFX_VERSION') === 0) {
            $hasHsa = true;
        }
    }

    $added = [];
    $appendDevice = static function (string $name, string $devPath, string $desc) use ($dom, $root): void {
        $el = $dom->createElement('Config', $devPath);
        $el->setAttribute('Name', $name);
        $el->setAttribute('Target', '');
        $el->setAttribute('Default', '');
        $el->setAttribute('Mode', '');
        $el->setAttribute('Description', $desc);
        $el->setAttribute('Type', 'Device');
        $el->setAttribute('Display', 'always');
        $el->setAttribute('Required', 'false');
        $el->setAttribute('Mask', 'false');
        $root->appendChild($el);
    };

    if ($addDri && !$hasDri) {
        $appendDevice('AMD GPU (/dev/dri)', '/dev/dri', 'AMD GPU VA-API / Vulkan device (added by AMD GPU Pro)');
        $added[] = '/dev/dri';
    }
    if ($addKfd && !$hasKfd) {
        $appendDevice('AMD ROCm (/dev/kfd)', '/dev/kfd', 'AMD ROCm compute device (added by AMD GPU Pro)');
        $added[] = '/dev/kfd';
    }
    if ($hsaOverride !== null && preg_match('/^\d+\.\d+\.\d+$/', $hsaOverride) && !$hasHsa) {
        $el = $dom->createElement('Config', $hsaOverride);
        $el->setAttribute('Name', 'HSA_OVERRIDE_GFX_VERSION');
        $el->setAttribute('Target', 'HSA_OVERRIDE_GFX_VERSION');
        $el->setAttribute('Default', $hsaOverride);
        $el->setAttribute('Mode', '');
        $el->setAttribute('Description', 'ROCm GFX compatibility override (added by AMD GPU Pro)');
        $el->setAttribute('Type', 'Variable');
        $el->setAttribute('Display', 'always');
        $el->setAttribute('Required', 'false');
        $el->setAttribute('Mask', 'false');
        $root->appendChild($el);
        $added[] = 'HSA_OVERRIDE_GFX_VERSION=' . $hsaOverride;
    }

    if (empty($added)) {
        return ['ok' => true, 'changed' => false, 'message' => 'Template already includes the requested AMD GPU device mappings.'];
    }

    // Create backup before writing
    @copy($fullPath, $fullPath . '.amdgpu-pro.bak');
    $tmp = $fullPath . '.tmp';
    if ($dom->save($tmp) === false || !@rename($tmp, $fullPath)) {
        return ['ok' => false, 'error' => 'Failed to write updated template XML'];
    }

    return [
        'ok' => true,
        'changed' => true,
        'added' => $added,
        'backup' => $safeName . '.amdgpu-pro.bak',
        'message' => 'Added ' . implode(', ', $added) . ' to template! Open the Docker tab, click the container → Edit → Apply to recreate it with the AMD GPU attached.',
    ];
}

/**
 * Apply tuning settings (power cap, performance level, workload profile, fan mode/PWM) to a specific GPU.
 */
function amdgpu_apply_gpu_tuning(string $pci, array $params, bool $persist = true): array {
    if (!amdgpu_valid_pci($pci)) {
        return ['ok' => false, 'error' => 'Invalid PCI address'];
    }

    $gpus = amdgpu_discover_gpus();
    $target = null;
    foreach ($gpus as $g) {
        if (strcasecmp($g['pci'], $pci) === 0) {
            $target = $g;
            break;
        }
    }
    if ($target === null || $target['vfio_bound']) {
        return ['ok' => false, 'error' => 'AMD GPU not found or currently bound to vfio-pci'];
    }

    $devPath = $target['sysfs_path'];
    $hwmon = $target['hwmon_path'];
    $applied = [];
    $errors = [];

    // 1. Reset to stock defaults shortcut
    if (!empty($params['reset_stock'])) {
        if ($hwmon && is_writable($hwmon . '/pwm1_enable')) {
            @file_put_contents($hwmon . '/pwm1_enable', '2');
            $applied[] = 'Fan -> Stock Auto';
        }
        if ($hwmon && is_writable($hwmon . '/power1_cap') && $target['power']['max_w'] !== null) {
            $uw = (int)round($target['power']['max_w'] * 1000000);
            @file_put_contents($hwmon . '/power1_cap', (string)$uw);
            $applied[] = 'Power Cap -> ' . $target['power']['max_w'] . 'W';
        }
        if (is_writable($devPath . '/power_dpm_force_performance_level')) {
            @file_put_contents($devPath . '/power_dpm_force_performance_level', 'auto');
            $applied[] = 'Perf Level -> auto';
        }
        if ($persist) {
            $cfg = amdgpu_load_settings();
            unset($cfg['gpus'][$pci]);
            amdgpu_save_settings($cfg);
        }
        return ['ok' => true, 'applied' => $applied, 'message' => 'Restored stock AMD GPU defaults.'];
    }

    $savedEntry = [];

    // 2. Power Cap (Watts -> microWatts, strictly clamped to hardware min..max)
    if (isset($params['power_cap_w']) && $params['power_cap_w'] !== '' && $hwmon && is_writable($hwmon . '/power1_cap')) {
        $reqW = (float)$params['power_cap_w'];
        $minW = $target['power']['min_w'];
        $maxW = $target['power']['max_w'];
        if ($minW !== null && $maxW !== null) {
            $clampedW = max($minW, min($maxW, $reqW));
            $uw = (int)round($clampedW * 1000000);
            if (@file_put_contents($hwmon . '/power1_cap', (string)$uw) !== false) {
                $applied[] = "Power Cap -> {$clampedW}W";
                $savedEntry['power_cap_w'] = $clampedW;
            } else {
                $errors[] = 'Failed to write power1_cap';
            }
        }
    }

    // 3. Performance Level & Workload Power Profile
    $allowedPerf = ['auto', 'low', 'high', 'manual'];
    $perfLevel = isset($params['perf_level']) ? strtolower(trim((string)$params['perf_level'])) : '';
    $profileIdx = (isset($params['profile_index']) && $params['profile_index'] !== '' && $params['profile_index'] !== null)
        ? (int)$params['profile_index']
        : null;

    // Selecting a custom AMD power profile requires perf_level = manual on Linux amdgpu
    if ($profileIdx !== null && $profileIdx >= 0 && $profileIdx <= 6) {
        if (is_writable($devPath . '/power_dpm_force_performance_level') && is_writable($devPath . '/pp_power_profile_mode')) {
            @file_put_contents($devPath . '/power_dpm_force_performance_level', 'manual');
            if (@file_put_contents($devPath . '/pp_power_profile_mode', (string)$profileIdx) !== false) {
                $applied[] = "Power Profile -> #{$profileIdx}";
                $savedEntry['perf_level'] = 'manual';
                $savedEntry['profile_index'] = $profileIdx;
            } else {
                $errors[] = 'Failed to write pp_power_profile_mode';
            }
        }
    } elseif (in_array($perfLevel, $allowedPerf, true) && is_writable($devPath . '/power_dpm_force_performance_level')) {
        if (@file_put_contents($devPath . '/power_dpm_force_performance_level', $perfLevel) !== false) {
            $applied[] = "Perf Level -> {$perfLevel}";
            $savedEntry['perf_level'] = $perfLevel;
        } else {
            $errors[] = 'Failed to write power_dpm_force_performance_level';
        }
    }

    // 4. Fan Control (Auto vs Manual PWM with thermal safety guardrail)
    if (isset($params['fan_mode']) && $hwmon && is_writable($hwmon . '/pwm1_enable')) {
        $fanMode = strtolower(trim((string)$params['fan_mode']));
        if ($fanMode === 'auto') {
            if (@file_put_contents($hwmon . '/pwm1_enable', '2') !== false) {
                $applied[] = 'Fan -> Auto (VBIOS)';
                $savedEntry['fan_mode'] = 'auto';
            } else {
                $errors[] = 'Failed to set fan to auto';
            }
        } elseif ($fanMode === 'manual' && isset($params['fan_pwm_pct'])) {
            $pct = max(0, min(100, (int)$params['fan_pwm_pct']));
            $hotspot = $target['temps']['junction'] ?? $target['temps']['edge'] ?? 0;
            // Thermal safety guardrail: disallow < 30% manual fan if GPU is already warm (>= 65C)
            if ($hotspot >= 65.0 && $pct < 30) {
                $pct = 30;
                $errors[] = 'Thermal safety floor enforced: minimum 30% fan when GPU >= 65°C';
            }
            $pwmVal = (int)round(($pct / 100.0) * 255);
            if (@file_put_contents($hwmon . '/pwm1_enable', '1') !== false && @file_put_contents($hwmon . '/pwm1', (string)$pwmVal) !== false) {
                $applied[] = "Fan -> Manual {$pct}% (PWM {$pwmVal})";
                $savedEntry['fan_mode'] = 'manual';
                $savedEntry['fan_pwm_pct'] = $pct;
            } else {
                $errors[] = 'Failed to write manual fan PWM';
            }
        }
    }

    if ($persist) {
        $cfg = amdgpu_load_settings();
        if (isset($params['apply_on_boot'])) {
            $cfg['apply_on_boot'] = (bool)$params['apply_on_boot'];
        }
        $cfg['gpus'][$pci] = array_merge($cfg['gpus'][$pci] ?? [], $savedEntry);
        amdgpu_save_settings($cfg);
    }

    return [
        'ok' => empty($errors) || !empty($applied),
        'applied' => $applied,
        'warnings' => $errors,
        'message' => !empty($applied) ? ('Applied: ' . implode(' | ', $applied)) : implode('; ', $errors),
    ];
}
