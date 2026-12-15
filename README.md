# AMD GPU Pro (`amdgpu.pro`)

A modern, zero-dependency **AMD Radeon GPU Management, Circular Gauge Telemetry & Docker/Plex Passthrough Plugin** for **Unraid 7.x**.

Built natively on Unraid 7's Linux 6.x `amdgpu` sysfs, `hwmon`, and DRM `fdinfo` interfaces — no fragile external binaries required.

---

## Screenshots

### 1. Native Unraid 7 Dashboard Tile
Compact 4-ring circular gauge widget right on your Unraid Dashboard displaying live **GPU Load %**, **VRAM %**, **Edge Temperature**, and **Power Draw (W)**, along with **Fan / Zero-RPM status**, **Hotspot temperature**, active GPU processes/containers, and a direct settings shortcut.

![AMD GPU Pro — Native Unraid 7 Dashboard Tile](docs/screenshots/dashboard-tile.png)

### 2. Telemetry & Overview (`Settings → AMD GPU Pro`)
Real-time **5-ring circular radial gauge bar** (GPU Core Load, VRAM/GTT Usage, Edge/Hotspot/Memory Temperature, Power Draw vs. TDP Cap, and Fan Speed/Mode), paired with a **2-minute rolling telemetry trend chart** and a **Hardware & VCN Video Codec Matrix** showing hardware decode/encode capabilities (`H.264`, `HEVC 8-bit`, `HEVC 10-bit`, `VP9`, `AV1`) and PCIe link details.

![AMD GPU Pro — Telemetry & Overview](docs/screenshots/telemetry-overview.png)

### 3. Docker & Plex / AI Passthrough Setup
Checks host **VA-API (`/dev/dri`)** and **ROCm (`/dev/kfd`)** device readiness with a 1-click permission fixer, scans your installed Docker containers (Plex, Jellyfin, Emby, Tdarr, Immich, Ollama, Scrypted, Frigate, etc.), and lets you safely back up and patch Unraid Docker XML templates with **1-click `+ Attach AMD GPU to Template`** or copy the exact `--device` flags.

![AMD GPU Pro — Docker & Plex Setup](docs/screenshots/docker-plex-setup.png)

### 4. Power, Workload Profile & Fan Tuning
Safe, hardware-clamped **Power Limit Cap (W)** slider, **Performance Level** selector (`auto`, `low`, `high`, `manual`), **AMD Workload Power Profile** selector (`VIDEO` for transcoding, `COMPUTE` for ROCm AI, `POWER_SAVING`, `3D_FULL_SCREEN`), **Fan Auto (Zero-RPM) / Manual PWM** control with thermal safety guardrails, 1-click **Restore Stock Defaults**, and automatic persistence across reboots on array start.

![AMD GPU Pro — Power, Profile & Fan Controls](docs/screenshots/power-profile-fan.png)

---

## Features

- **Animated Circular Radial Gauges:** Real-time SVG ring bars for **GPU Load %**, **VRAM Usage %**, **Temperature (Edge / Hotspot / Mem)**, **Power Draw vs. Cap (W)**, and **Fan Speed (PWM % / RPM / Zero-RPM)**.
- **Native Unraid 7 Dashboard Tile:** Sleek 4-ring circular gauge widget right on your Unraid Dashboard with live active container count and quick link to settings.
- **Per-Container GPU Activity (DRM `fdinfo`):** Shows which Docker containers (`Plex`, `Jellyfin`, `Tdarr`, `Ollama`, etc.) are using the GPU, their VRAM usage, and active `GFX`, `VCN DEC`, `VCN ENC`, and `COMPUTE` engines.
- **One-Click Docker & Plex / Jellyfin / ROCm Helper:**
  - Checks `/dev/dri` (`card*`, `renderD*`) and `/dev/kfd` device readiness with a 1-click permission fixer (with optional boot persistence).
  - Scans your Unraid Docker templates and offers **1-click `+ Attach AMD GPU to Template`** (with automatic `.amdgpu-pro.bak` backup) plus tailored setup instructions for Plex, Jellyfin, Emby, Tdarr, Frigate, Immich, and Ollama.
  - Displays your GPU's hardware **VCN Video Codec Matrix** (H.264, HEVC 8/10-bit, VP9, AV1 decode/encode).
- **Power, Workload Profile & Fan Tuning (Persisted on Array Start):**
  - Hardware-clamped Power Limit Cap (`power1_cap`).
  - AMD Workload Power Profiles (`VIDEO` for transcoding, `COMPUTE` for ROCm AI, `POWER_SAVING`, `3D_FULL_SCREEN`, `BOOTUP_DEFAULT`).
  - Fan Auto (Zero-RPM) or Manual PWM with built-in thermal safety guardrails and 1-click **Restore Stock Defaults**.

## Supported Hardware & Notes

- **Supported GPUs:** Works out of the box with modern AMD GPUs using Unraid 7's built-in `amdgpu` kernel driver:
  - **Discrete Radeon:** RX 9000 (RDNA 4), RX 7000 (RDNA 3), RX 6000 (RDNA 2), RX 5000 (RDNA 1), Vega, and Polaris (RX 400/500).
  - **AMD Ryzen iGPUs / APUs:** Ryzen 3000G / 4000G / 5000G / 7000 / 8000G / 9000 series (controls not supported by APUs, such as discrete fan PWM or power caps, are automatically disabled gracefully).
  - **Multi-GPU & VM Passthrough:** Supports switching between multiple AMD GPUs and automatically detects GPUs bound to `vfio-pci` for VM passthrough.
- **Older Pre-GCN / GCN 1.0 Cards (HD 7000 / R7 / R9 200):** Cards using the legacy `radeon` kernel module instead of `amdgpu` do not expose `amdgpu` DRM `fdinfo` or modern power profiles.
- **RDNA 3 / RDNA 4 Fan & Power Controls:** Some newer VBIOSes lock manual fan PWM or overdrive controls in Linux unless `amdgpu.ppfeaturemask=0xffffffff` is added to your Unraid syslinux boot configuration. Any locked control is safely disabled in the UI while telemetry and Docker helpers continue working normally.

## Installation

1. Open **Apps** in Unraid 7+ and search for **AMD GPU Pro** *(or go to **Plugins → Install Plugin** and paste the URL below)*:
   ```
   https://raw.githubusercontent.com/techystreamer/amdgpu-pro/main/amdgpu.pro.plg
   ```
2. Open **Settings → AMD GPU Pro** (and check your **Dashboard**!).

## License

MIT © 2026 techystreamer
