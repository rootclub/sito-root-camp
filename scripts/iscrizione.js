// Iscrizione: render dinamico opzioni sleep + slot pasti, riepilogo live,
// submit reale via POST /api/iscrizione.php.

(function () {
  window.TAB_mountPartials('iscrizione');

  const ed = window.TAB_CURRENT_EDITION;
  if (!ed) {
    console.warn('[iscrizione] TAB_CURRENT_EDITION mancante. Verifica api/edition.js.php.');
    return;
  }

  const TICKET_EUR = (ed.tickets && Number.isFinite(ed.tickets.priceEur)) ? ed.tickets.priceEur : 15;
  const TICKET_LABEL = (ed.tickets && ed.tickets.price) || (TICKET_EUR + ' €');

  // --------- Render sleep options ---------
  const sleepMount = document.getElementById('sleep-options');
  const sleepOpts = (ed.sleep && ed.sleep.options) || [];
  if (sleepMount) {
    sleepMount.innerHTML = sleepOpts.map((o) => {
      const price = o.price_eur || 0;
      // available = selezionabile. Le opzioni esaurite sono comunque mostrate,
      // ma disabilitate e marcate "Esaurito". Il costo non viene mostrato.
      const soldOut = o.available === false;
      return `
        <label class="${soldOut ? 'sold-out' : ''}">
          <input type="radio" name="sleep" value="${o.kind}" data-price="${price}" ${soldOut ? 'disabled' : ''}>
          <div class="rc-text">
            <strong>${o.title}</strong>
            <span>${o.body}</span>
          </div>
          ${soldOut ? '<span class="rc-price sold">Esaurito</span>' : ''}
        </label>
      `;
    }).join('');
    // Preseleziona la prima opzione selezionabile (non esaurita).
    const firstSelectable = sleepMount.querySelector('input[name="sleep"]:not([disabled])');
    if (firstSelectable) firstSelectable.checked = true;
  }

  // --------- Render meal slots (raggruppati per giorno) ---------
  const mealMount = document.getElementById('meal-slots');
  const mealSlots = (ed.meals && ed.meals.slots) || [];
  const DAY_NAMES_IT = ['Domenica','Lunedì','Martedì','Mercoledì','Giovedì','Venerdì','Sabato'];
  const MONTH_NAMES_IT = ['gennaio','febbraio','marzo','aprile','maggio','giugno','luglio','agosto','settembre','ottobre','novembre','dicembre'];
  function dayHead(iso) {
    if (!iso) return 'Senza data';
    const d = new Date(iso + 'T12:00:00');
    if (isNaN(d.getTime())) return iso;
    return `${DAY_NAMES_IT[d.getDay()]} ${d.getDate()} ${MONTH_NAMES_IT[d.getMonth()]}`;
  }
  if (mealMount) {
    if (mealSlots.length === 0) {
      mealMount.innerHTML = `<p class="dim" style="font-size:14px;">Nessun pasto configurato per ora.</p>`;
    } else {
      const groups = new Map();
      for (const m of mealSlots) {
        const key = m.day_date || '';
        if (!groups.has(key)) groups.set(key, []);
        groups.get(key).push(m);
      }
      const sortedKeys = Array.from(groups.keys()).sort();
      mealMount.innerHTML = sortedKeys.map(key => {
        const items = groups.get(key).map(m => `
          <label>
            <input type="checkbox" name="meals" value="${escapeAttr(m.code)}">
            <span>${escapeHtml(m.label)}</span>
          </label>
        `).join('');
        return `
          <div class="meal-day">
            <div class="meal-day-head">${escapeHtml(dayHead(key))}</div>
            <div class="meal-day-items">${items}</div>
          </div>
        `;
      }).join('');
    }
  }

  // --------- Render maglietta evento ---------
  const tshirt = ed.tshirt || {};
  const tshirtSection = document.getElementById('tshirt-section');
  if (tshirtSection && tshirt.enabled) {
    const introEl = document.getElementById('tshirt-intro');
    if (introEl) {
      if (tshirt.intro) introEl.textContent = tshirt.intro;
      else introEl.style.display = 'none';
    }
    const photoWrap = document.getElementById('tshirt-photo');
    const img = document.getElementById('tshirt-img');
    if (photoWrap && img && tshirt.photo) {
      img.src = tshirt.photo;
      photoWrap.hidden = false;
      setupTshirtLightbox(photoWrap, tshirt.photo);
    }
    const priceEl = document.getElementById('tshirt-price');
    if (priceEl) {
      if (tshirt.priceLabel) priceEl.textContent = tshirt.priceLabel;
      else priceEl.style.display = 'none';
    }
    const sizesMount = document.getElementById('tshirt-sizes');
    const sizes = tshirt.sizes || [];
    if (sizesMount) {
      const noneOpt = `
        <label class="size-none">
          <input type="radio" name="tshirt_size" value="" checked>
          <span>Nessuna / non la voglio</span>
        </label>`;
      sizesMount.innerHTML = noneOpt + sizes.map((s) => `
        <label>
          <input type="radio" name="tshirt_size" value="${escapeAttr(s.code)}">
          <span>${escapeHtml(s.label)}</span>
        </label>
      `).join('');
      sizesMount.addEventListener('change', (e) => {
        if (e.target && e.target.name === 'tshirt_size') updateRiepilogo();
      });
    }
    tshirtSection.style.display = '';
  }

  // --------- Riepilogo live ---------
  function updateRiepilogo() {
    const sleepEl = document.querySelector('input[name="sleep"]:checked');
    const sleepKind  = sleepEl ? sleepEl.value : '';
    const sleepCost  = sleepEl ? parseInt(sleepEl.dataset.price, 10) || 0 : 0;
    const nMeals     = document.querySelectorAll('input[name="meals"]:checked').length;
    const total      = TICKET_EUR + sleepCost;

    const sleepObj = sleepOpts.find(o => o.kind === sleepKind);
    const sleepLine = sleepObj ? sleepObj.title : '—';

    const elTicket = document.getElementById('riepilogo-ticket');
    const elSleep = document.getElementById('riepilogo-sleep');
    const elMeals = document.getElementById('riepilogo-meals');
    const elTotal = document.getElementById('riepilogo-total');
    if (elTicket) elTicket.textContent = TICKET_LABEL;
    if (elSleep) elSleep.textContent = sleepLine;
    if (elMeals) elMeals.textContent = String(nMeals);
    if (elTotal) elTotal.textContent = total + ' €';

    if (tshirt && tshirt.enabled) {
      const tshirtRow = document.getElementById('riepilogo-tshirt-row');
      const tshirtVal = document.getElementById('riepilogo-tshirt');
      if (tshirtRow) tshirtRow.style.display = '';
      if (tshirtVal) {
        const code = (document.querySelector('input[name="tshirt_size"]:checked') || {}).value || '';
        const found = code ? (tshirt.sizes || []).find((s) => s.code === code) : null;
        tshirtVal.textContent = code ? (found ? found.label : code) : '—';
      }
    }
  }
  document.querySelectorAll('input[name="sleep"]').forEach(r => {
    r.addEventListener('change', updateRiepilogo);
  });
  if (mealMount) {
    mealMount.addEventListener('change', e => {
      if (e.target && e.target.name === 'meals') updateRiepilogo();
    });
  }
  updateRiepilogo();

  // --------- Submit ---------
  const form = document.getElementById('reg-form');
  const msg  = document.getElementById('form-msg');
  const submitBtn = form.querySelector('button[type="submit"]');

  if (!ed.registrationsOpen) {
    msg.className = 'form-msg info';
    msg.textContent = 'Le iscrizioni non sono ancora aperte. Torna fra qualche giorno.';
    submitBtn.disabled = true;
    return;
  }

  const cap = ed.capacity || {};
  if (cap.max > 0 && (cap.registered || 0) >= cap.max) {
    msg.className = 'form-msg info';
    msg.textContent = 'Posti esauriti: abbiamo raggiunto il numero massimo di partecipanti. Le iscrizioni sono chiuse.';
    submitBtn.disabled = true;
    return;
  }

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    msg.className = 'form-msg';
    msg.textContent = '';

    const name      = document.getElementById('name').value.trim();
    const email     = document.getElementById('email').value.trim();
    const phoneEl   = document.getElementById('phone');
    const phone     = phoneEl ? phoneEl.value.trim() : '';
    const ageEl     = document.getElementById('age');
    const age       = ageEl ? ageEl.value : 'adult';
    const sleepKind = (document.querySelector('input[name="sleep"]:checked') || {}).value || '';
    const meals     = Array.from(document.querySelectorAll('input[name="meals"]:checked')).map(c => c.value);
    const dietEl    = document.getElementById('diet');
    const diet      = dietEl ? dietEl.value.trim() : '';
    const notesEl   = document.getElementById('notes');
    const notes     = notesEl ? notesEl.value.trim() : '';
    const tshirtSize = (document.querySelector('input[name="tshirt_size"]:checked') || {}).value || '';
    const honeypot  = (document.getElementById('hp') || {}).value || '';
    const agree     = document.getElementById('agree').checked;
    const privacy   = document.getElementById('privacy').checked;

    if (!name || !email || !agree || !privacy) {
      msg.className = 'form-msg error';
      msg.textContent = !privacy
        ? 'Per procedere devi accettare l\'informativa privacy.'
        : 'Compila nome, email e accetta il regolamento.';
      return;
    }

    submitBtn.disabled = true;
    const oldLabel = submitBtn.textContent;
    submitBtn.textContent = 'Invio…';
    let keepDisabled = false;

    try {
      const res = await fetch('api/iscrizione.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
        body: JSON.stringify({
          name, email, phone, age,
          sleep_kind: sleepKind,
          meals,
          tshirt_size: tshirtSize,
          diet,
          notes,
          privacy_accepted: true,
          _hp: honeypot,
        }),
      });
      const data = await res.json().catch(() => ({}));

      if (res.ok && data.ok) {
        msg.className = 'form-msg success';
        const tgHandle = ((ed.contacts && ed.contacts.telegram) || '').replace('@', '').trim();
        const tgUrl = tgHandle ? `https://t.me/${encodeURIComponent(tgHandle)}` : '';
        const tgBlock = tgUrl
          ? `<br><br>Unisciti al gruppo Telegram per restare aggiornato e conoscere gli altri partecipanti:
             <a href="${tgUrl}" target="_blank" rel="noopener">t.me/${escapeHtml(tgHandle)}</a>.`
          : '';
        msg.innerHTML = `
          Iscrizione ricevuta, <strong>${escapeHtml(name)}</strong>.
          Ti abbiamo scritto a <strong>${escapeHtml(email)}</strong> con il riepilogo
          (totale previsto: <strong>${data.total_eur} €</strong>) e il link per modificare le tue scelte.
          Ci si vede nel prato.${tgBlock}
        `;
        form.reset();
        updateRiepilogo();
        return;
      }

      msg.className = 'form-msg error';
      if (data.code === 'registrations_closed') {
        msg.textContent = 'Le iscrizioni non sono aperte in questo momento.';
      } else if (data.code === 'sold_out') {
        msg.textContent = 'Posti esauriti: abbiamo raggiunto il numero massimo di partecipanti. Le iscrizioni sono chiuse.';
        keepDisabled = true;
      } else if (data.code === 'validation_failed' && Array.isArray(data.errors)) {
        msg.textContent = data.errors.join(' ');
      } else {
        msg.textContent = 'Errore inatteso. Riprova fra un momento.';
      }
    } catch (err) {
      msg.className = 'form-msg error';
      msg.textContent = 'Connessione al server fallita. Verifica la rete e riprova.';
    } finally {
      submitBtn.disabled = keepDisabled;
      submitBtn.textContent = oldLabel;
    }
  });

  function escapeHtml(s) {
    return String(s).replace(/[&<>"']/g, c => ({
      '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'
    }[c]));
  }
  function escapeAttr(s) {
    return String(s).replace(/[&<>"']/g, c => ({
      '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'
    }[c]));
  }

  // Rende la foto maglietta cliccabile: apre una lightbox a schermo intero.
  function setupTshirtLightbox(photoWrap, photoUrl) {
    const box = document.getElementById('tshirt-lightbox');
    const boxImg = document.getElementById('tshirt-lightbox-img');
    const closeBtn = document.getElementById('tshirt-lightbox-close');
    if (!box || !boxImg) return;

    photoWrap.classList.add('zoomable');
    photoWrap.setAttribute('role', 'button');
    photoWrap.setAttribute('tabindex', '0');
    photoWrap.setAttribute('aria-label', 'Ingrandisci la foto della maglietta');

    function open() {
      boxImg.src = photoUrl;
      box.classList.add('open');
      document.body.style.overflow = 'hidden';
    }
    function close() {
      box.classList.remove('open');
      document.body.style.overflow = '';
    }

    photoWrap.addEventListener('click', open);
    photoWrap.addEventListener('keydown', (e) => {
      if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); open(); }
    });
    if (closeBtn) closeBtn.addEventListener('click', close);
    // Click sullo sfondo (ma non sull'immagine) chiude
    box.addEventListener('click', (e) => { if (e.target === box) close(); });
    document.addEventListener('keydown', (e) => {
      if (e.key === 'Escape' && box.classList.contains('open')) close();
    });
  }
})();
