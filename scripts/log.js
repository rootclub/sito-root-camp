// Log ("amarcord") — registrazioni video + slide dei talk, ordine cronologico.
(function () {
  window.TAB_mountPartials('log');

  const mount = document.getElementById('log-mount');
  if (!mount) return;

  const ed = window.TAB_CURRENT_EDITION;
  const talks = (ed && Array.isArray(ed.talks)) ? ed.talks : [];

  function esc(s) {
    if (s == null) return '';
    return String(s)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }

  const MONTHS = ['gen', 'feb', 'mar', 'apr', 'mag', 'giu', 'lug', 'ago', 'set', 'ott', 'nov', 'dic'];
  const WDAYS = ['dom', 'lun', 'mar', 'mer', 'gio', 'ven', 'sab'];
  // Formatta "2026-07-10" -> "gio 10 lug" (in UTC per evitare shift di fuso).
  function fmtDay(iso) {
    const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(iso || ''));
    if (!m) return '';
    const y = +m[1], mo = +m[2], d = +m[3];
    const wd = new Date(Date.UTC(y, mo - 1, d)).getUTCDay();
    return `${WDAYS[wd]} ${d} ${MONTHS[mo - 1] || ''}`.trim();
  }

  // Description: escape, poi linkify URL, poi \n -> <br>.
  const URL_RE = /\b(https?:\/\/[^\s<]+[^\s<.,:;!?)\]}'"])/g;
  function renderDesc(s) {
    return esc(s)
      .replace(URL_RE, (m) => `<a href="${m}" target="_blank" rel="noopener noreferrer">${m}</a>`)
      .replace(/\r\n|\r|\n/g, '<br>');
  }

  if (talks.length === 0) {
    mount.innerHTML = `
      <div class="log-empty">
        <h2 class="h-2" style="margin-bottom:10px;">Materiali in arrivo</h2>
        <p>Stiamo montando i video e raccogliendo le slide dei relatori. Torna a trovarci tra poco.</p>
      </div>`;
    return;
  }

  // Render con separatori di giorno (i talk arrivano già ordinati dal server).
  let html = '';
  let curDay = null;
  let openGroup = false;

  talks.forEach((t) => {
    const day = t.day || '';
    if (day !== curDay) {
      if (openGroup) html += `</div>`;
      curDay = day;
      const label = day ? fmtDay(day) : 'Senza collocazione oraria';
      html += `
        <div class="day-divider"><h2>${esc(label)}</h2></div>
        <div class="talks-grid">`;
      openGroup = true;
    }

    const hasVideo = !!(t.youtube && String(t.youtube).length);
    const hasSlides = !!(t.slides && String(t.slides).length);
    const when = [t.time ? esc(t.time) : '', t.speaker ? '· ' + esc(t.speaker) : '']
      .filter(Boolean).join(' ');

    const actions = [];
    if (hasVideo) {
      actions.push(
        `<button type="button" class="btn accent" data-yt="${esc(t.youtube)}" data-title="${esc(t.title)}">▶ Guarda il talk</button>`
      );
    }
    if (hasSlides) {
      actions.push(
        `<a class="btn ghost" href="${esc(t.slides)}" target="_blank" rel="noopener" download>⬇ Scarica le slide</a>`
      );
    }

    html += `
      <article class="talk-card">
        ${when ? `<div class="talk-when">${when}</div>` : ''}
        <h3 class="talk-title">${esc(t.title)}</h3>
        ${(!when && t.speaker) ? `<div class="talk-speaker">${esc(t.speaker)}</div>` : ''}
        ${t.description ? `<p class="talk-desc">${renderDesc(t.description)}</p>` : ''}
        <div class="talk-actions">
          ${actions.length ? actions.join('') : `<span class="talk-badge-none">— materiale non ancora disponibile —</span>`}
        </div>
      </article>`;
  });
  if (openGroup) html += `</div>`;
  mount.innerHTML = html;

  // --- Modal video ---
  const modal = document.getElementById('video-modal');
  const frame = document.getElementById('vm-frame');
  const titleEl = document.getElementById('vm-title');
  const closeBtn = document.getElementById('vm-close');
  let lastFocused = null;

  function openVideo(id, title) {
    if (!modal || !frame) return;
    lastFocused = document.activeElement;
    titleEl.textContent = title || '';
    // Iniettiamo l'iframe solo all'apertura (privacy + niente preload).
    const src = 'https://www.youtube-nocookie.com/embed/' + encodeURIComponent(id)
      + '?autoplay=1&rel=0&modestbranding=1';
    frame.innerHTML = `<iframe src="${src}" title="${esc(title || 'Video del talk')}" `
      + `allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture" `
      + `allowfullscreen></iframe>`;
    modal.hidden = false;
    modal.classList.add('is-open');
    document.body.style.overflow = 'hidden';
    closeBtn.focus();
  }

  function closeVideo() {
    if (!modal) return;
    modal.classList.remove('is-open');
    modal.hidden = true;
    frame.innerHTML = '';               // rimuove l'iframe → ferma la riproduzione
    document.body.style.overflow = '';
    if (lastFocused && lastFocused.focus) lastFocused.focus();
  }

  mount.addEventListener('click', (e) => {
    const btn = e.target.closest('button[data-yt]');
    if (!btn) return;
    openVideo(btn.getAttribute('data-yt'), btn.getAttribute('data-title'));
  });

  if (closeBtn) closeBtn.addEventListener('click', closeVideo);
  if (modal) modal.addEventListener('click', (e) => { if (e.target === modal) closeVideo(); });
  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && modal && modal.classList.contains('is-open')) closeVideo();
  });
})();
