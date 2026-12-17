/* AMD GPU Pro — Interactive Circular Gauge Telemetry, Docker Setup & Tuning UI */
(function () {
  'use strict';

  const API_BASE = '/plugins/amdgpu.pro/server';
  const RING_R = 52;
  const RING_CIRC = 2 * Math.PI * RING_R;
  const RING_ARC = RING_CIRC * 0.75; // 270-degree circular gauge arc
  const MAX_HISTORY = 60;

  const state = {
    gpus: [],
    selectedPci: null,
    processes: [],
    containers: [],
    devices: null,
    settings: { apply_on_boot: true, fix_permissions_on_boot: false },
    history: {}, // pci -> [{load, temp, powerPct}]
    pollTimer: null,
    tuningSyncedPci: null,
    showAllContainers: false,
  };

  function getCsrf() {
    if (typeof window.csrf_token === 'string' && window.csrf_token) return window.csrf_token;
    const el = document.querySelector('input[name="csrf_token"]');
    return el ? el.value : '';
  }

  function esc(str) {
    return String(str ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  function showToast(msg, isError) {
    const el = document.getElementById('agp-toast');
    if (!el) return;
    el.textContent = msg;
    el.style.borderColor = isError ? 'rgba(239, 68, 68, 0.85)' : 'rgba(34, 197, 94, 0.75)';
    el.classList.add('show');
    clearTimeout(el._t);
    el._t = setTimeout(() => el.classList.remove('show'), 4800);
  }

  function colorForPct(pct, mode) {
    if (mode === 'temp') {
      if (pct >= 80) return '#ef4444';
      if (pct >= 62) return '#f59e0b';
      return '#22c55e';
    }
    if (mode === 'vram') {
      if (pct >= 88) return '#ef4444';
      if (pct >= 70) return '#f59e0b';
      return '#38bdf8';
    }
    if (mode === 'fan') {
      return pct === 0 ? '#64748b' : '#38bdf8';
    }
    if (pct >= 85) return '#ef4444';
    if (pct >= 60) return '#f59e0b';
    return '#ff5e1a';
  }

  function setCircularGauge(idPrefix, pct, primaryText, unitText, colorMode) {
    const clamped = Math.max(0, Math.min(100, Number(pct) || 0));
    const fill = document.getElementById(idPrefix + '-fill');
    const valEl = document.getElementById(idPrefix + '-val');
    const unitEl = document.getElementById(idPrefix + '-unit');
    if (fill) {
      const filledLen = (clamped / 100) * RING_ARC;
      fill.setAttribute('stroke-dasharray', `${RING_ARC.toFixed(2)} ${RING_CIRC.toFixed(2)}`);
      fill.setAttribute('stroke-dashoffset', (RING_ARC - filledLen).toFixed(2));
      const stroke = colorForPct(clamped, colorMode);
      fill.setAttribute('stroke', stroke);
      fill.style.filter = `drop-shadow(0 0 6px ${stroke}66)`;
    }
    if (valEl) valEl.textContent = primaryText;
    if (unitEl) unitEl.textContent = unitText;
  }

  function initGaugeTracks() {
    document.querySelectorAll('.agp-ring-track').forEach((el) => {
      el.setAttribute('stroke-dasharray', `${RING_ARC.toFixed(2)} ${RING_CIRC.toFixed(2)}`);
      el.setAttribute('stroke-dashoffset', '0');
    });
  }

  function formatGiB(mib) {
    const n = Number(mib) || 0;
    return n >= 1024 ? `${(n / 1024).toFixed(2)} GiB` : `${Math.round(n)} MiB`;
  }

  function getSelectedGpu() {
    if (!state.gpus.length) return null;
    return state.gpus.find((g) => g.pci === state.selectedPci) || state.gpus[0];
  }

  function renderGpuSelector() {
    const sel = document.getElementById('agp-gpu-select');
    if (!sel) return;
    if (!state.gpus.length) {
      sel.innerHTML = '<option value="">No AMD GPU detected</option>';
      return;
    }
    if (!state.selectedPci || !state.gpus.some((g) => g.pci === state.selectedPci)) {
      state.selectedPci = state.gpus[0].pci;
    }
    const existing = Array.from(sel.options).map((o) => o.value).join(',');
    const next = state.gpus.map((g) => g.pci).join(',');
    if (existing !== next) {
      sel.innerHTML = state.gpus
        .map((g) => `<option value="${esc(g.pci)}">${esc(g.name)} (${esc(g.pci)})</option>`)
        .join('');
    }
    sel.value = state.selectedPci;
  }

  function renderTelemetry() {
    const gpu = getSelectedGpu();
    const emptyBanner = document.getElementById('agp-no-gpu');
    const mainBody = document.getElementById('agp-main-content');
    if (!gpu) {
      if (emptyBanner) emptyBanner.style.display = 'block';
      if (mainBody) mainBody.style.display = 'none';
      return;
    }
    if (emptyBanner) emptyBanner.style.display = 'none';
    if (mainBody) mainBody.style.display = 'block';

    // Header badges
    const drvPill = document.getElementById('agp-driver-pill');
    if (drvPill) {
      drvPill.className = 'agp-pill ' + (gpu.vfio_bound ? 'warn' : 'ok');
      drvPill.innerHTML = `<span class="agp-dot" style="background:${gpu.vfio_bound ? '#f59e0b' : '#22c55e'}"></span> Driver: ${esc(gpu.driver)}`;
    }
    const archPill = document.getElementById('agp-arch-pill');
    if (archPill) archPill.textContent = gpu.arch || 'AMD Radeon';

    // 1. GPU Load Circular Gauge
    const loadPct = gpu.gpu_busy_pct ?? 0;
    const sclkTxt = gpu.clocks?.sclk_mhz != null ? `${gpu.clocks.sclk_mhz} MHz` : 'Idle / Auto';
    setCircularGauge('agp-g-load', loadPct, `${Math.round(loadPct)}%`, sclkTxt, 'load');
    const loadMeta = document.getElementById('agp-g-load-meta');
    if (loadMeta) {
      loadMeta.innerHTML = `
        <span class="agp-meta-chip">Max: ${gpu.clocks?.sclk_max_mhz ? gpu.clocks.sclk_max_mhz + ' MHz' : 'N/A'}</span>
        <span class="agp-meta-chip">Perf: ${esc(gpu.tuning?.perf_level || 'auto')}</span>
      `;
    }

    // 2. VRAM Circular Gauge
    const vramPct = gpu.vram?.pct ?? 0;
    const vramUsedTxt = formatGiB(gpu.vram?.used_mib);
    const vramTotTxt = formatGiB(gpu.vram?.total_mib);
    setCircularGauge('agp-g-vram', vramPct, `${vramPct.toFixed(0)}%`, `${vramUsedTxt}`, 'vram');
    const vramMeta = document.getElementById('agp-g-vram-meta');
    if (vramMeta) {
      vramMeta.innerHTML = `
        <span class="agp-meta-chip">Total: ${vramTotTxt}</span>
        <span class="agp-meta-chip">GTT: ${formatGiB(gpu.gtt?.used_mib)}</span>
      `;
    }

    // 3. Temperature Circular Gauge (scaled 20C..105C)
    const edge = gpu.temps?.edge;
    const hotspot = gpu.temps?.junction;
    const memT = gpu.temps?.mem;
    const primaryTemp = edge ?? hotspot ?? 0;
    const tempPct = primaryTemp ? Math.max(5, Math.min(100, ((primaryTemp - 20) / 85) * 100)) : 0;
    setCircularGauge(
      'agp-g-temp',
      tempPct,
      edge != null ? `${Math.round(edge)}°C` : 'N/A',
      'Edge Temp',
      'temp'
    );
    const tempMeta = document.getElementById('agp-g-temp-meta');
    if (tempMeta) {
      tempMeta.innerHTML = `
        <span class="agp-meta-chip">Hotspot: ${hotspot != null ? Math.round(hotspot) + '°C' : 'N/A'}</span>
        <span class="agp-meta-chip">Mem: ${memT != null ? Math.round(memT) + '°C' : 'N/A'}</span>
      `;
    }

    // 4. Power Draw Circular Gauge
    const pNow = gpu.power?.now_w;
    const pCap = gpu.power?.cap_w;
    const pPct = gpu.power?.pct ?? 0;
    setCircularGauge(
      'agp-g-power',
      pPct,
      pNow != null ? `${pNow.toFixed(1)}W` : 'N/A',
      pCap != null ? `of ${Math.round(pCap)}W Cap` : 'Power',
      'load'
    );
    const pMeta = document.getElementById('agp-g-power-meta');
    if (pMeta) {
      const activeProf = (gpu.tuning?.profiles || []).find((p) => p.active);
      pMeta.innerHTML = `
        <span class="agp-meta-chip">${Math.round(pPct)}% TDP</span>
        <span class="agp-meta-chip">${esc(activeProf ? activeProf.name : 'DEFAULT')}</span>
      `;
    }

    // 5. Fan Speed Circular Gauge
    const fanPct = gpu.fan?.pwm_pct ?? 0;
    const fanRpm = gpu.fan?.rpm;
    const fanSub = gpu.fan?.zero_rpm
      ? 'Zero-RPM (Auto)'
      : fanRpm != null
      ? `${fanRpm} RPM`
      : 'Passive / N/A';
    setCircularGauge('agp-g-fan', fanPct, `${fanPct}%`, fanSub, 'fan');
    const fanMeta = document.getElementById('agp-g-fan-meta');
    if (fanMeta) {
      const modeLbl = gpu.fan?.mode === 1 ? 'Manual' : gpu.fan?.mode === 2 ? 'Auto VBIOS' : 'System';
      fanMeta.innerHTML = `<span class="agp-meta-chip">Mode: ${modeLbl}</span>`;
    }

    // Record history sample & redraw sparkline
    if (!state.history[gpu.pci]) state.history[gpu.pci] = [];
    const hist = state.history[gpu.pci];
    hist.push({ load: loadPct, temp: primaryTemp, powerPct: pPct });
    if (hist.length > MAX_HISTORY) hist.shift();
    renderSparkline(hist);

    // Hardware Details & VCN Codecs
    renderSpecsAndCodecs(gpu);

    // Active GPU Processes
    renderProcesses(gpu);

    // Sync Tuning controls once per GPU switch
    if (state.tuningSyncedPci !== gpu.pci) {
      syncTuningControls(gpu);
      state.tuningSyncedPci = gpu.pci;
    }
  }

  function buildPolyline(points, width, height, padY) {
    if (points.length < 2) return '';
    const stepX = width / (MAX_HISTORY - 1);
    const startIdx = MAX_HISTORY - points.length;
    return points
      .map((val, i) => {
        const x = (startIdx + i) * stepX;
        const clamped = Math.max(0, Math.min(100, val));
        const y = height - padY - (clamped / 100) * (height - padY * 2);
        return `${x.toFixed(1)},${y.toFixed(1)}`;
      })
      .join(' ');
  }

  function renderSparkline(hist) {
    const svg = document.getElementById('agp-sparkline-svg');
    if (!svg) return;
    const W = 600;
    const H = 120;
    const loadPts = buildPolyline(hist.map((h) => h.load), W, H, 10);
    const tempPts = buildPolyline(hist.map((h) => h.temp), W, H, 10);
    const powPts = buildPolyline(hist.map((h) => h.powerPct), W, H, 10);

    svg.innerHTML = `
      <line x1="0" y1="30" x2="${W}" y2="30" stroke="rgba(128,128,128,0.16)" stroke-dasharray="4 4"/>
      <line x1="0" y1="60" x2="${W}" y2="60" stroke="rgba(128,128,128,0.16)" stroke-dasharray="4 4"/>
      <line x1="0" y1="90" x2="${W}" y2="90" stroke="rgba(128,128,128,0.16)" stroke-dasharray="4 4"/>
      ${loadPts ? `<polyline fill="none" stroke="#ff5e1a" stroke-width="2.5" stroke-linejoin="round" points="${loadPts}"/>` : ''}
      ${tempPts ? `<polyline fill="none" stroke="#22c55e" stroke-width="2" stroke-linejoin="round" points="${tempPts}"/>` : ''}
      ${powPts ? `<polyline fill="none" stroke="#38bdf8" stroke-width="2" stroke-linejoin="round" stroke-dasharray="5 3" points="${powPts}"/>` : ''}
    `;
  }

  function renderSpecsAndCodecs(gpu) {
    const kv = document.getElementById('agp-specs-kv');
    if (kv) {
      const pcie = gpu.pcie?.speed ? `${gpu.pcie.speed} (x${gpu.pcie.width || '?'})` : 'N/A';
      kv.innerHTML = `
        <div class="agp-kv"><span class="agp-kv-k">PCI Slot</span><span class="agp-kv-v">${esc(gpu.pci)}</span></div>
        <div class="agp-kv"><span class="agp-kv-k">PCI ID</span><span class="agp-kv-v">${esc(gpu.vendor)}:${esc(gpu.device_id)}</span></div>
        <div class="agp-kv"><span class="agp-kv-k">PCIe Link</span><span class="agp-kv-v">${esc(pcie)}</span></div>
        <div class="agp-kv"><span class="agp-kv-k">VRAM Clock</span><span class="agp-kv-v">${gpu.clocks?.mclk_mhz != null ? gpu.clocks.mclk_mhz + ' MHz' : 'Auto'}</span></div>
        <div class="agp-kv"><span class="agp-kv-k">Render Node</span><span class="agp-kv-v">${esc(gpu.nodes?.render?.path || 'Missing')}</span></div>
        <div class="agp-kv"><span class="agp-kv-k">ROCm KFD</span><span class="agp-kv-v">${gpu.nodes?.kfd?.exists ? '/dev/kfd (' + esc(gpu.nodes.kfd.mode) + ')' : 'Not present'}</span></div>
      `;
    }

    const codecsEl = document.getElementById('agp-codecs-grid');
    if (codecsEl && gpu.codecs) {
      const labels = [
        ['h264', 'H.264 / AVC'],
        ['hevc', 'HEVC 8-bit'],
        ['hevc10', 'HEVC 10-bit'],
        ['vp9', 'VP9'],
        ['av1', 'AV1'],
      ];
      codecsEl.innerHTML = labels
        .map(([k, lbl]) => {
          const c = gpu.codecs[k] || { decode: false, encode: false };
          return `
            <div class="agp-codec-box">
              <div class="agp-codec-name">${lbl}</div>
              <div>
                <span class="agp-pill ${c.decode ? 'ok' : ''}" style="padding:2px 7px;font-size:11px;">DEC ${c.decode ? '✓' : '—'}</span>
                <span class="agp-pill ${c.encode ? 'ok' : ''}" style="padding:2px 7px;font-size:11px;">ENC ${c.encode ? '✓' : '—'}</span>
              </div>
            </div>
          `;
        })
        .join('');
    }
  }

  function renderProcesses(gpu) {
    const tbody = document.getElementById('agp-procs-body');
    if (!tbody) return;
    const list = state.processes.filter((p) => !p.pci || p.pci.toLowerCase() === gpu.pci.toLowerCase());
    if (!list.length) {
      tbody.innerHTML = '<tr><td colspan="5" style="text-align:center;opacity:0.65;padding:16px;">No active Docker containers or processes currently holding an AMD GPU context (idle).</td></tr>';
      return;
    }
    tbody.innerHTML = list
      .map((p) => {
        const eng = p.engines || {};
        const badges = [];
        if (eng.gfx > 0.1) badges.push(`<span class="agp-pill warn">GFX ${eng.gfx}%</span>`);
        if (eng.dec > 0.1) badges.push(`<span class="agp-pill info">VCN DEC ${eng.dec}%</span>`);
        if (eng.enc > 0.1) badges.push(`<span class="agp-pill ok">VCN ENC ${eng.enc}%</span>`);
        if (eng.compute > 0.1) badges.push(`<span class="agp-pill info">COMPUTE ${eng.compute}%</span>`);
        if (!badges.length) badges.push('<span class="agp-pill">Active Context</span>');

        return `
          <tr>
            <td><strong>${esc(p.container || 'Host Process')}</strong></td>
            <td><code>${esc(p.process)}</code></td>
            <td>${p.pid}</td>
            <td style="font-variant-numeric:tabular-nums;">${formatGiB(p.vram_mib)}</td>
            <td>${badges.join(' ')}</td>
          </tr>
        `;
      })
      .join('');
  }

  function renderContainers() {
    const devBanner = document.getElementById('agp-dev-status');
    if (devBanner && state.devices) {
      const rNodes = state.devices.render_nodes || [];
      const kfd = state.devices.kfd || {};
      const rOk = rNodes.some((n) => n.exists && n.accessible);
      devBanner.innerHTML = `
        <span class="agp-pill ${rOk ? 'ok' : 'warn'}">VA-API /dev/dri: ${rNodes.length ? esc(rNodes.map((n) => `${n.path} (${n.mode})`).join(', ')) : 'Not detected'}</span>
        <span class="agp-pill ${kfd.exists ? 'ok' : ''}">ROCm /dev/kfd: ${kfd.exists ? `Ready (${esc(kfd.mode)})` : 'Not detected'}</span>
      `;
    }

    const grid = document.getElementById('agp-docker-grid');
    if (!grid) return;

    const gpu = getSelectedGpu();
    const rocmOverride = gpu?.rocm_override || '';
    const filtered = state.showAllContainers
      ? state.containers
      : state.containers.filter((c) => c.recommended || c.has_dri_live || c.has_dri_tpl);

    const list = filtered.length ? filtered : state.containers;
    if (!list.length) {
      grid.innerHTML = '<div style="opacity:0.7;">No Docker containers detected on this server.</div>';
      return;
    }

    grid.innerHTML = list
      .map((c) => {
        const driAttached = c.has_dri_live;
        const driPendingRestart = !c.has_dri_live && c.has_dri_tpl;
        const kfdAttached = c.has_kfd_live;
        const canPatch = Boolean(c.template_file);

        return `
          <div class="agp-docker-card ${c.recommended ? 'recommended' : ''}">
            <div class="agp-docker-top">
              <div>
                <div class="agp-docker-name">${esc(c.name)} ${c.app_label ? `<span style="opacity:0.65;font-weight:500;">(${esc(c.app_label)})</span>` : ''}</div>
                <div class="agp-docker-image">${esc(c.image)}</div>
              </div>
              <span class="agp-pill ${c.running ? 'ok' : ''}">${c.running ? 'Running' : esc(c.status)}</span>
            </div>
            <div class="agp-docker-badges">
              <span class="agp-pill ${driAttached ? 'ok' : driPendingRestart ? 'warn' : 'crit'}">
                /dev/dri: ${driAttached ? 'Attached ✓' : driPendingRestart ? 'In Template (Apply in Docker tab)' : 'Not Attached'}
              </span>
              ${
                c.needs_kfd || kfdAttached || c.has_kfd_tpl
                  ? `<span class="agp-pill ${kfdAttached ? 'ok' : c.has_kfd_tpl ? 'warn' : ''}">/dev/kfd (ROCm): ${kfdAttached ? 'Attached ✓' : c.has_kfd_tpl ? 'In Template' : 'Missing'}</span>`
                  : ''
              }
            </div>
            <div class="agp-docker-tip">${esc(c.tip)}</div>
            <div class="agp-docker-actions">
              ${
                canPatch && (!c.has_dri_tpl || (c.needs_kfd && !c.has_kfd_tpl))
                  ? `<button class="agp-btn primary sm" data-attach-tpl="${esc(c.template_file)}" data-needs-kfd="${c.needs_kfd ? '1' : '0'}" data-hsa="${c.needs_kfd ? esc(rocmOverride) : ''}">
                      + Attach AMD GPU to Template
                    </button>`
                  : canPatch
                  ? `<span class="agp-pill ok">Template Ready ✓</span>`
                  : `<span class="agp-pill">No User XML Template</span>`
              }
              <button class="agp-btn sm" data-copy-flag="--device=/dev/dri:/dev/dri${c.needs_kfd ? ' --device=/dev/kfd:/dev/kfd' : ''}">
                Copy Docker Flag
              </button>
            </div>
          </div>
        `;
      })
      .join('');
  }

  function syncTuningControls(gpu) {
    // Power cap slider
    const pSlider = document.getElementById('agp-power-slider');
    const pVal = document.getElementById('agp-power-val');
    const pRow = document.getElementById('agp-power-row');
    if (pSlider && pVal) {
      if (gpu.power?.writable && gpu.power.min_w != null && gpu.power.max_w != null) {
        pSlider.disabled = false;
        pSlider.min = Math.floor(gpu.power.min_w);
        pSlider.max = Math.ceil(gpu.power.max_w);
        pSlider.value = Math.round(gpu.power.cap_w ?? gpu.power.max_w);
        pVal.textContent = `${pSlider.value} W`;
        if (pRow) pRow.style.opacity = '1';
      } else {
        pSlider.disabled = true;
        pVal.textContent = gpu.power?.cap_w != null ? `${Math.round(gpu.power.cap_w)} W (Fixed)` : 'N/A';
        if (pRow) pRow.style.opacity = '0.6';
      }
    }

    // Perf level
    const perfSel = document.getElementById('agp-perf-select');
    if (perfSel) {
      perfSel.disabled = !gpu.tuning?.perf_writable;
      perfSel.value = gpu.tuning?.perf_level || 'auto';
    }

    // Workload power profile
    const profSel = document.getElementById('agp-profile-select');
    if (profSel) {
      const profiles = gpu.tuning?.profiles || [];
      profSel.disabled = !gpu.tuning?.profile_writable || !profiles.length;
      profSel.innerHTML =
        '<option value="">— Keep Default / Auto —</option>' +
        profiles
          .map((p) => `<option value="${p.index}" ${p.active ? 'selected' : ''}>${p.index}: ${esc(p.name)}</option>`)
          .join('');
    }

    // Fan mode & slider
    const fanModeSel = document.getElementById('agp-fan-mode');
    const fanSlider = document.getElementById('agp-fan-slider');
    const fanVal = document.getElementById('agp-fan-val');
    if (fanModeSel && fanSlider && fanVal) {
      fanModeSel.disabled = !gpu.fan?.supported;
      const isManual = gpu.fan?.mode === 1;
      fanModeSel.value = isManual ? 'manual' : 'auto';
      fanSlider.disabled = !gpu.fan?.supported || !isManual;
      const curPct = gpu.fan?.pwm_pct ?? 40;
      fanSlider.value = curPct;
      fanVal.textContent = isManual ? `${curPct}%` : 'Auto';
    }

    const bootCb = document.getElementById('agp-apply-boot');
    if (bootCb) bootCb.checked = Boolean(state.settings.apply_on_boot);
  }

  async function postForm(endpoint, data) {
    const fd = new URLSearchParams();
    fd.set('csrf_token', getCsrf());
    Object.entries(data).forEach(([k, v]) => {
      if (v !== undefined && v !== null) fd.set(k, String(v));
    });
    const res = await fetch(`${API_BASE}/${endpoint}`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: fd.toString(),
    });
    return res.json();
  }

  async function pollTelemetry() {
    if (document.visibilityState === 'hidden') return;
    try {
      const res = await fetch(`${API_BASE}/telemetry.php`, { cache: 'no-store' });
      const data = await res.json();
      if (data && data.ok) {
        state.gpus = data.gpus || [];
        state.processes = data.processes || [];
        if (data.settings) state.settings = data.settings;
        renderGpuSelector();
        renderTelemetry();
      }
    } catch (err) {
      // Quietly retry on next interval
    }
  }

  async function loadContainers() {
    try {
      const res = await fetch(`${API_BASE}/containers.php`, { cache: 'no-store' });
      const data = await res.json();
      if (data && data.ok) {
        state.containers = data.containers || [];
        state.devices = data.devices || null;
        renderContainers();
      }
    } catch (err) {
      showToast('Failed to scan Docker containers.', true);
    }
  }

  function bindEvents() {
    // Tabs
    document.querySelectorAll('.agp-tab-btn').forEach((btn) => {
      btn.addEventListener('click', () => {
        const target = btn.getAttribute('data-tab');
        document.querySelectorAll('.agp-tab-btn').forEach((b) => b.classList.toggle('active', b === btn));
        document.querySelectorAll('.agp-panel').forEach((p) => p.classList.toggle('active', p.id === target));
        if (target === 'agp-tab-docker') loadContainers();
      });
    });

    // GPU selector
    const sel = document.getElementById('agp-gpu-select');
    if (sel) {
      sel.addEventListener('change', () => {
        state.selectedPci = sel.value;
        state.tuningSyncedPci = null;
        renderTelemetry();
      });
    }

    // Show all containers toggle
    const allBtn = document.getElementById('agp-toggle-all-docker');
    if (allBtn) {
      allBtn.addEventListener('click', () => {
        state.showAllContainers = !state.showAllContainers;
        allBtn.textContent = state.showAllContainers ? 'Show Media / AI Only' : 'Show All Containers';
        renderContainers();
      });
    }

    // Refresh containers
    const refBtn = document.getElementById('agp-refresh-docker');
    if (refBtn) refBtn.addEventListener('click', loadContainers);

    // Fix /dev/dri & /dev/kfd permissions (least-privilege 0660 root:video by default)
    const permBtn = document.getElementById('agp-fix-perms-btn');
    if (permBtn) {
      permBtn.addEventListener('click', async () => {
        if (!window.confirm('Set AMD GPU device nodes (/dev/dri/card*, /dev/dri/renderD*, /dev/kfd) to least-privilege mode 0660 (group: video)?')) {
          return;
        }
        permBtn.disabled = true;
        try {
          const r = await postForm('fix_permissions.php', { mode: '0660', persist_boot: 'false' });
          showToast(r.message || 'Permissions updated.', !r.ok);
          loadContainers();
        } finally {
          permBtn.disabled = false;
        }
      });
    }

    // Delegated clicks inside Docker grid
    const grid = document.getElementById('agp-docker-grid');
    if (grid) {
      grid.addEventListener('click', async (e) => {
        const copyBtn = e.target.closest('[data-copy-flag]');
        if (copyBtn) {
          const flag = copyBtn.getAttribute('data-copy-flag');
          try {
            await navigator.clipboard.writeText(flag);
            showToast(`Copied: ${flag}`);
          } catch {
            showToast(`Flag: ${flag}`);
          }
          return;
        }
        const attachBtn = e.target.closest('[data-attach-tpl]');
        if (attachBtn) {
          const tpl = attachBtn.getAttribute('data-attach-tpl');
          const needsKfd = attachBtn.getAttribute('data-needs-kfd') === '1';
          const hsa = attachBtn.getAttribute('data-hsa') || '';
          const devs = ['/dev/dri'].concat(needsKfd ? ['/dev/kfd'] : []).concat(hsa ? [`HSA_OVERRIDE_GFX_VERSION=${hsa}`] : []);
          if (!window.confirm(`Update Unraid Docker template "${tpl}" to add ${devs.join(', ')}?\n\nA backup (${tpl}.amdgpu-pro.bak) will be created automatically before modifying the XML.`)) {
            return;
          }
          attachBtn.disabled = true;
          try {
            const r = await postForm('attach_docker.php', {
              template_file: tpl,
              add_dri: true,
              add_kfd: needsKfd,
              hsa_override: hsa,
            });
            showToast(r.message || r.error || 'Updated template.', !r.ok);
            loadContainers();
          } finally {
            attachBtn.disabled = false;
          }
        }
      });
    }

    // Tuning sliders live readout
    const pSlider = document.getElementById('agp-power-slider');
    const pVal = document.getElementById('agp-power-val');
    if (pSlider && pVal) {
      pSlider.addEventListener('input', () => (pVal.textContent = `${pSlider.value} W`));
    }

    const fanModeSel = document.getElementById('agp-fan-mode');
    const fanSlider = document.getElementById('agp-fan-slider');
    const fanVal = document.getElementById('agp-fan-val');
    if (fanModeSel && fanSlider && fanVal) {
      fanModeSel.addEventListener('change', () => {
        const manual = fanModeSel.value === 'manual';
        fanSlider.disabled = !manual;
        fanVal.textContent = manual ? `${fanSlider.value}%` : 'Auto';
      });
      fanSlider.addEventListener('input', () => (fanVal.textContent = `${fanSlider.value}%`));
    }

    // Apply tuning
    const applyBtn = document.getElementById('agp-apply-tuning-btn');
    if (applyBtn) {
      applyBtn.addEventListener('click', async () => {
        const gpu = getSelectedGpu();
        if (!gpu) return;
        applyBtn.disabled = true;
        try {
          const payload = {
            pci: gpu.pci,
            persist: true,
            apply_on_boot: document.getElementById('agp-apply-boot')?.checked ? 'true' : 'false',
            perf_level: document.getElementById('agp-perf-select')?.value || 'auto',
            profile_index: document.getElementById('agp-profile-select')?.value ?? '',
            fan_mode: document.getElementById('agp-fan-mode')?.value || 'auto',
            fan_pwm_pct: document.getElementById('agp-fan-slider')?.value || '40',
          };
          if (pSlider && !pSlider.disabled) payload.power_cap_w = pSlider.value;
          const r = await postForm('apply_tuning.php', payload);
          showToast(r.message || r.error || 'Settings applied.', !r.ok);
          state.tuningSyncedPci = null;
          pollTelemetry();
        } finally {
          applyBtn.disabled = false;
        }
      });
    }

    // Reset stock
    const resetBtn = document.getElementById('agp-reset-stock-btn');
    if (resetBtn) {
      resetBtn.addEventListener('click', async () => {
        const gpu = getSelectedGpu();
        if (!gpu) return;
        resetBtn.disabled = true;
        try {
          const r = await postForm('apply_tuning.php', { pci: gpu.pci, reset_stock: 'true', persist: 'true' });
          showToast(r.message || r.error || 'Restored stock defaults.', !r.ok);
          state.tuningSyncedPci = null;
          pollTelemetry();
        } finally {
          resetBtn.disabled = false;
        }
      });
    }

    document.addEventListener('visibilitychange', () => {
      if (document.visibilityState === 'visible') pollTelemetry();
    });
  }

  function start() {
    if (!document.getElementById('agp-app')) return;
    initGaugeTracks();
    bindEvents();
    pollTelemetry();
    loadContainers();
    state.pollTimer = setInterval(pollTelemetry, 2000);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', start);
  } else {
    start();
  }
})();
