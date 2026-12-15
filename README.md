# AMD GPU Pro (`amdgpu.pro`)

A modern, zero-dependency **AMD Radeon GPU Management, Circular Gauge Telemetry & Docker/Plex Passthrough Plugin** for **Unraid 7.x**.

Built natively on Unraid 7's Linux 6.x `amdgpu` sysfs, `hwmon`, and DRM `fdinfo` interfaces — no fragile external binaries required. Works across AMD Radeon RDNA 1/2/3/4 discrete GPUs (RX 5000 / 6000 / 7000 / 9000 series), Polaris/Vega cards, and AMD Ryzen iGPUs/APUs.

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

## Installation

1. Open **Plugins → Install Plugin** in Unraid 7+.
2. Paste:
   ```
   https://raw.githubusercontent.com/techystreamer/amdgpu-pro/main/amdgpu.pro.plg
   ```
3. Click **Install**, then open **Settings → AMD GPU Pro** (and check your **Dashboard**!).

## License

MIT © 2026 techystreamer
