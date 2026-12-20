(function () {
  'use strict';

  const cfg = window.SMSHARBOR_BOOT || {};
  const esc = (s) => String(s == null ? '' : s).replace(/[&<>"']/g, (c) => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
  }[c]));

  function fmtLocalTime(utcStr, withDate) {
    if (!utcStr) return '—';
    const iso = String(utcStr).replace(' ', 'T') + (String(utcStr).includes('Z') ? '' : 'Z');
    const d = new Date(iso);
    if (isNaN(d.getTime())) return String(utcStr).slice(0, 19);
    try {
      return new Intl.DateTimeFormat(cfg.lang === 'en' ? 'en-GB' : 'fa-IR', {
        timeZone: cfg.tz || 'Asia/Tehran',
        ...(withDate ? { year: 'numeric', month: '2-digit', day: '2-digit' } : {}),
        hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false
      }).format(d);
    } catch (_) {
      return String(utcStr).slice(11, 19);
    }
  }

  // Normalize Persian/Arabic digits for recipient preview
  function normalizeDigits(str) {
    const p = '۰۱۲۳۴۵۶۷۸۹', a = '٠١٢٣٤٥٦٧٨٩';
    return String(str || '').replace(/[۰-۹]/g, (d) => p.indexOf(d)).replace(/[٠-٩]/g, (d) => a.indexOf(d));
  }

  // Sidebar & Drawer
  window.toggleSidebar = function (forceClose) {
    const sb = document.getElementById('sidebar');
    if (!sb) return;
    if (forceClose === false) sb.classList.remove('open');
    else sb.classList.toggle('open');
  };

  window.showPane = function (id, btn) {
    document.querySelectorAll('.section-pane').forEach((p) => p.classList.remove('active'));
    document.querySelectorAll('.nav-item').forEach((n) => n.classList.remove('active'));
    const pane = document.getElementById('pane-' + id);
    if (pane) pane.classList.add('active');
    if (btn) btn.classList.add('active');
    const rail = document.getElementById('toolsRail');
    const grid = document.getElementById('mainGrid');
    if (rail && grid) {
      if (id === 'overview') { rail.style.display = ''; grid.classList.remove('single-col'); }
      else { rail.style.display = 'none'; grid.classList.add('single-col'); }
    }
    window.toggleSidebar(false);
  };

  // Interactive Chart (14-day default stacked bars: Outbound #42AFF5 + Inbound #F7BE45)
  let showOutSeries = true, showInSeries = true;
  window.toggleChartSeries = function (which) {
    if (which === 'out') showOutSeries = !showOutSeries;
    if (which === 'in') showInSeries = !showInSeries;
    renderChart(window._lastDays || cfg.chartDays || []);
  };

  function renderChart(days) {
    window._lastDays = days;
    const box = document.getElementById('chartBox');
    const srBody = document.getElementById('chartSrBody');
    if (!box) return;
    const rows = (days && days.length) ? days : [{ d: 'Today', out_cnt: 0, in_cnt: 0 }];
    const maxV = Math.max(4, ...rows.map((r) => (showOutSeries ? Number(r.out_cnt || 0) : 0) + (showInSeries ? Number(r.in_cnt || 0) : 0)));
    const barStep = rows.length > 10 ? 38 : 54;
    const W = Math.max(320, rows.length * barStep + 36);
    const H = 220;
    const chartH = 165;

    let gridLines = '';
    for (let g = 0; g <= 4; g++) {
      const y = 18 + Math.round((chartH / 4) * g);
      const val = Math.round(maxV * (1 - g / 4));
      gridLines += `<line x1="34" y1="${y}" x2="${W - 8}" y2="${y}" stroke="var(--divider)" stroke-dasharray="3 3"/>`
        + `<text x="28" y="${y + 4}" font-size="10" text-anchor="end" fill="var(--text-sec)">${val}</text>`;
    }

    const bars = rows.map((r, i) => {
      const outC = showOutSeries ? Number(r.out_cnt || 0) : 0;
      const inC = showInSeries ? Number(r.in_cnt || 0) : 0;
      const outH = Math.round((outC / maxV) * chartH);
      const inH = Math.round((inC / maxV) * chartH);
      const x = 44 + i * barStep;
      const baseY = 18 + chartH;
      const showLbl = rows.length <= 8 || i % 2 === 0;
      return `<g tabindex="0" aria-label="${esc(r.d)}: ${outC} outbound, ${inC} inbound">`
        + `<rect x="${x}" y="${baseY - outH}" width="16" height="${outH}" rx="4" fill="#42AFF5"><title>${esc(r.d)} — خروجی: ${outC}</title></rect>`
        + `<rect x="${x}" y="${baseY - outH - inH}" width="16" height="${inH}" rx="4" fill="#F7BE45"><title>${esc(r.d)} — ورودی: ${inC}</title></rect>`
        + (showLbl ? `<text x="${x + 8}" y="${baseY + 18}" font-size="10" text-anchor="middle" fill="var(--text-sec)">${esc(String(r.d).slice(5))}</text>` : '')
        + `</g>`;
    }).join('');

    box.innerHTML = `<svg viewBox="0 0 ${W} ${H}" width="100%" height="230" role="img" aria-label="Message trend chart">${gridLines}${bars}</svg>`;
    if (srBody) {
      srBody.innerHTML = rows.map((r) => `<tr><td>${esc(r.d)}</td><td>${Number(r.out_cnt || 0)}</td><td>${Number(r.in_cnt || 0)}</td></tr>`).join('');
    }
  }

  function badgeCls(st) {
    if (st === 'DELIVERED' || st === 'SENT') return 'ok';
    if (st === 'FAILED') return 'bad';
    if (st === 'UNKNOWN' || st === 'PARTIALLY_SENT') return 'warn';
    return 'info';
  }

  // Message Details Slide-Over Drawer
  window.openMsgDrawer = async function (msgId) {
    const bd = document.getElementById('drawerBackdrop');
    const dp = document.getElementById('drawerPanel');
    const body = document.getElementById('drawerBody');
    if (!bd || !dp || !body) return;
    bd.classList.add('open');
    dp.classList.add('open');
    body.innerHTML = '<div style="color:var(--text-sec)">Loading...</div>';
    try {
      const res = await fetch('?ajax=msg_detail&id=' + encodeURIComponent(msgId), { credentials: 'same-origin' });
      const d = await res.json();
      if (!d.message) { body.innerHTML = 'Not found'; return; }
      const m = d.message;
      const evs = (d.events || []).map((e) => {
        let reasonHtml = '';
        if (e.metadata_json) {
          try {
            const md = JSON.parse(e.metadata_json) || {};
            if (md.reason) reasonHtml = `<div style="margin-top:4px"><code dir="ltr">${esc(md.reason)}</code></div>`;
          } catch (_) {}
        }
        return `<div style="padding:8px 0;border-bottom:1px solid var(--divider);font-size:0.84rem"><strong>${esc(e.to_state)}</strong> <span style="color:var(--text-sec)">(${esc(e.actor)}) · ${esc(fmtLocalTime(e.created_at, true))}</span>${reasonHtml}</div>`;
      }).join('');
      let actions = '';
      if (m.state === 'QUEUED' || m.state === 'SCHEDULED' || m.state === 'LEASED') {
        actions = `<form method="post"><input type="hidden" name="csrf" value="${esc(cfg.csrf)}"><input type="hidden" name="action" value="cancel_msg"><input type="hidden" name="message_id" value="${esc(m.id)}"><button type="submit" class="ctrl-btn" style="color:var(--bad)">لغو پیام در صف</button></form>`;
      } else if (m.state === 'UNKNOWN') {
        actions = `<form method="post" style="display:flex;gap:8px"><input type="hidden" name="csrf" value="${esc(cfg.csrf)}"><input type="hidden" name="action" value="resolve_unknown"><input type="hidden" name="message_id" value="${esc(m.id)}"><button type="submit" name="target_state" value="SENT" class="ctrl-btn">تایید SENT</button><button type="submit" name="target_state" value="FAILED" class="ctrl-btn">تایید FAILED</button></form>`;
      }
      body.innerHTML = `
        <div><strong>ID:</strong> <code dir="ltr">${esc(m.id)}</code></div>
        <div><strong>وضعیت:</strong> <span class="pill ${badgeCls(m.state)}">${esc(m.state)}</span></div>
        <div><strong>گیرنده/فرستنده:</strong> <bdi dir="ltr">${esc(m.recipient_e164 || m.sender_e164)}</bdi></div>
        <div><strong>سگمنت / کدینگ:</strong> ${Number(m.segment_count)} (${esc(m.encoding)})</div>
        ${actions}
        <h4 style="margin:12px 0 4px">خط زمانی رویدادها</h4>
        ${evs || '<div style="color:var(--text-sec)">بدون رویداد</div>'}
      `;
    } catch (_) {
      body.innerHTML = 'Error loading details.';
    }
  };

  window.closeMsgDrawer = function () {
    document.getElementById('drawerBackdrop')?.classList.remove('open');
    document.getElementById('drawerPanel')?.classList.remove('open');
  };

  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') {
      window.closeMsgDrawer();
      window.toggleSidebar(false);
    }
  });

  window.switchMsgTab = function (tab, btn) {
    ['all', 'out', 'in', 'sch', 'unk'].forEach((t) => {
      const el = document.getElementById('tab-' + t);
      if (el) el.style.display = t === tab ? 'block' : 'none';
    });
    document.querySelectorAll('.tab-btn').forEach((b) => b.classList.remove('active'));
    const targetBtn = btn || document.querySelector('.tab-btn[data-tab="' + tab + '"]');
    if (targetBtn) targetBtn.classList.add('active');
  };

  function renderMessages(list, tbodyId, mobileId) {
    const qEl = document.getElementById('msgSearch');
    const q = (qEl && qEl.value ? qEl.value.trim().toLowerCase() : '');
    const filtered = q ? (list || []).filter((m) => {
      const peer = String(m.direction === 'inbound' ? m.sender_e164 : m.recipient_e164 || '').toLowerCase();
      return peer.includes(q) || String(m.id || '').toLowerCase().includes(q) || String(m.state || '').toLowerCase().includes(q);
    }) : (list || []);
    const tb = document.getElementById(tbodyId);
    const mb = document.getElementById(mobileId);
    if (tb) {
      const showDevCol = (tbodyId !== 'unkTbody');
      tb.innerHTML = filtered.slice(0, 10).map((m) => {
        const peer = m.direction === 'inbound' ? m.sender_e164 : m.recipient_e164;
        const devTxt = m.device_name || (m.device_id ? String(m.device_id).slice(0, 8) : 'auto');
        const simTxt = m.sim_carrier ? ` · ${m.sim_carrier}` : '';
        const srcTxt = m.source_ref ? ` <span class="pill info" style="font-size:0.7rem">${esc(m.source_ref)}</span>` : '';
        const devTd = showDevCol ? `<td style="font-size:0.8rem">${esc(devTxt)}${esc(simTxt)}${srcTxt}</td>` : '';
        return `<tr>
          <td><button type="button" class="ctrl-btn" style="padding:2px 8px;min-height:32px" onclick="openMsgDrawer('${esc(m.id)}')"><code>${esc(String(m.id).slice(0, 8))}</code></button></td>
          <td><bdi dir="ltr">${esc(peer)}</bdi></td>
          <td><span class="pill ${badgeCls(m.state)}">${esc(m.state)}</span></td>
          ${devTd}
          <td>${Number(m.segment_count || 1)}</td>
          <td style="color:var(--text-sec)"><bdi dir="ltr">${esc(fmtLocalTime(m.created_at, false))}</bdi></td>
        </tr>`;
      }).join('');
    }
    if (mb) {
      mb.innerHTML = filtered.slice(0, 10).map((m) => {
        const peer = m.direction === 'inbound' ? m.sender_e164 : m.recipient_e164;
        return `<div class="card" style="padding:12px" onclick="openMsgDrawer('${esc(m.id)}')">
          <div style="display:flex;justify-content:space-between;align-items:center">
            <bdi dir="ltr"><strong>${esc(peer)}</strong></bdi>
            <span class="pill ${badgeCls(m.state)}">${esc(m.state)}</span>
          </div>
          <div style="font-size:0.78rem;color:var(--text-sec);margin-top:6px">${esc(fmtLocalTime(m.created_at, true))} · ${Number(m.segment_count || 1)} seg</div>
        </div>`;
      }).join('');
    }
  }

  document.getElementById('msgSearch')?.addEventListener('input', () => renderAll(window._lastLiveData || cfg));

  function renderAll(d) {
    window._lastLiveData = d;
    const out = d.outbound || [], inb = d.inbound || [], unk = d.unknown || [];
    const all = [...out, ...inb].sort((a, b) => String(b.created_at).localeCompare(String(a.created_at)));
    renderMessages(all, 'allTbody', 'allMobile');
    renderMessages(out, 'outTbody', 'outMobile');
    renderMessages(inb, 'inTbody', 'inMobile');
    renderMessages(unk, 'unkTbody', 'unkMobile');
    const unkEl = document.getElementById('unkCnt');
    if (unkEl) unkEl.textContent = unk.length;

    const devTb = document.getElementById('devTbody');
    if (devTb) {
      devTb.innerHTML = (d.devices || []).map((dv) => {
        let ev = {}; try { ev = JSON.parse(dv.evidence_json || '{}') || {}; } catch (_) {}
        const bat = dv.battery_pct != null ? `${dv.battery_pct}%${dv.is_charging ? '⚡' : ''}` : '—';
        const ram = ev.free_ram_mb != null ? `${ev.free_ram_mb}MB` : '—';
        const sims = Array.isArray(dv.sims) && dv.sims.length
          ? dv.sims.map((s) => {
              const lbl = s.carrier_name || s.display_label || ('SIM ' + ((Number(s.slot_index) || 0) + 1));
              const bal = s.balance_amount != null ? `${Number(s.balance_amount).toLocaleString()} T` : '—';
              return `<span class="pill info" style="margin:2px">${esc(lbl)}: ${esc(bal)}</span>`;
            }).join(' ')
          : '<span style="color:var(--text-sec)">—</span>';
        const delBtn = `<form method="post" style="display:inline" onsubmit="return confirm('${cfg.lang === 'en' ? 'Delete this device?' : 'آیا از حذف این دستگاه مطمئن هستید؟'}')"><input type="hidden" name="csrf" value="${esc(cfg.csrf)}"><input type="hidden" name="action" value="delete_device"><input type="hidden" name="device_id" value="${esc(dv.id)}"><button type="submit" class="ctrl-btn" style="min-height:30px;padding:2px 8px;color:var(--bad)">${cfg.lang === 'en' ? 'Delete' : 'حذف'}</button></form>`;
        return `<tr><td><strong>${esc(dv.name)}</strong></td><td>${esc(dv.platform)}</td><td><span class="pill ${dv.status === 'online' ? 'ok' : 'warn'}">${esc(dv.status)}</span></td><td>${bat} · ${esc(dv.network_type || '—')} · RAM ${ram}</td><td>${sims}</td><td>${delBtn}</td></tr>`;
      }).join('');
    }
    renderChart(d.chartDays || []);
  }

  renderAll(cfg);

  if (typeof window.renderQrSvg === 'function') {
    const qrBox = document.getElementById('qrBox');
    if (qrBox && cfg.pairingUrl) qrBox.innerHTML = window.renderQrSvg(cfg.pairingUrl, 160);
    const totpBox = document.getElementById('totpQrBox');
    if (totpBox && cfg.totpUri) totpBox.innerHTML = window.renderQrSvg(cfg.totpUri, 150);
  }

  // Quick Send Segment Counter + Digit Normalization + Idempotency Key
  const bodyEl = document.getElementById('smsBody');
  const rcptEl = document.getElementById('quickRcpt');
  const infoEl = document.getElementById('segInfo');
  const quickForm = document.getElementById('quickSendForm');
  const idemEl = document.getElementById('quickIdem');
  const tplSel = document.getElementById('quickTemplateSel');

  if (tplSel && bodyEl) {
    tplSel.addEventListener('change', () => {
      if (tplSel.value) {
        bodyEl.value = tplSel.value;
        bodyEl.dispatchEvent(new Event('input'));
      }
    });
  }

  window.openConversation = async function (peer) {
    const box = document.getElementById('convThreadBox');
    const title = document.getElementById('convPeerTitle');
    const list = document.getElementById('convMessagesList');
    const inp = document.getElementById('convReplyPeer');
    if (!box || !list || !inp) return;
    box.style.display = 'block';
    if (title) title.textContent = peer;
    inp.value = peer;
    list.innerHTML = '<div style="color:var(--text-sec)">...</div>';
    try {
      const res = await fetch('?ajax=conv_messages&peer=' + encodeURIComponent(peer), { credentials: 'same-origin' });
      const d = await res.json();
      const msgs = d.messages || [];
      if (!msgs.length) {
        list.innerHTML = '<div style="color:var(--text-sec)">پیامی ثبت نشده است.</div>';
        return;
      }
      list.innerHTML = msgs.map((m) => {
        const isOut = m.direction === 'outbound';
        return `<div style="align-self:${isOut ? 'flex-start' : 'flex-end'};max-width:85%;padding:8px 12px;border-radius:12px;background:${isOut ? 'rgba(22,119,210,0.12)' : 'var(--surface-sub)'};border:1px solid var(--divider);font-size:0.86rem">
          <div>${esc(m.body)}</div>
          <div style="font-size:0.72rem;color:var(--text-sec);margin-top:4px">${esc(m.state)} · ${esc(String(m.created_at).slice(11, 19))}</div>
        </div>`;
      }).join('');
    } catch (_) {
      list.innerHTML = '<div style="color:var(--bad)">Error loading thread.</div>';
    }
  };

  if (rcptEl) {
    rcptEl.addEventListener('blur', () => { rcptEl.value = normalizeDigits(rcptEl.value); });
  }
  if (bodyEl && infoEl) {
    bodyEl.addEventListener('input', () => {
      const txt = bodyEl.value, isGsm = /^[\x20-\x7E\r\n]*$/.test(txt), len = txt.length;
      const seg = isGsm ? (len <= 160 ? 1 : Math.ceil(len / 153)) : (len <= 70 ? 1 : Math.ceil(len / 67));
      infoEl.textContent = cfg.lang === 'en'
        ? `${isGsm ? 'GSM-7' : 'UCS-2'} · ${len} chars · ${Math.max(1, seg)} segment(s)`
        : `${isGsm ? 'GSM-7' : 'UCS-2'} · ${len} کاراکتر · ${Math.max(1, seg)} بخش`;
    });
  }
  if (quickForm && idemEl) {
    quickForm.addEventListener('submit', (e) => {
      if (!idemEl.value) idemEl.value = 'qs_' + Date.now() + '_' + Math.random().toString(16).slice(2, 8);
      const btn = quickForm.querySelector('button[type="submit"]');
      if (btn) btn.disabled = true;
    });
  }

  // Live 5s Poll (pauses when tab hidden)
  const toggle = document.getElementById('liveToggle');
  let live = true;
  if (toggle) {
    toggle.addEventListener('click', () => {
      live = !live;
      toggle.textContent = live ? '● LIVE' : '❚❚ PAUSED';
      toggle.style.color = live ? 'var(--ok)' : 'var(--text-sec)';
    });
  }
  setInterval(async () => {
    if (!live || document.hidden) return;
    try {
      const res = await fetch('?ajax=live', { credentials: 'same-origin' });
      if (!res.ok) return;
      const d = await res.json();
      const st = d.stats || {};
      const ok = (st.SENT || 0) + (st.DELIVERED || 0);
      const deliv = (st.DELIVERED || 0);
      const q = (st.QUEUED || 0) + (st.RETRY_PENDING || 0);
      const fail = (st.FAILED || 0);
      const setTxt = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = v; };
      setTxt('kpi-SENT', ok);
      setTxt('kpi-DELIVERED', deliv);
      setTxt('kpi-QUEUED', q);
      setTxt('kpi-FAILED', fail);
      setTxt('jalaliClock', d.jalali || '');
      renderAll(d);
    } catch (_) {}
  }, 5000);
})();
