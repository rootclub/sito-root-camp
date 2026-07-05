<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/auth.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/edition.php';
require_once __DIR__ . '/../inc/tshirt.php';
require_once __DIR__ . '/../inc/attendee.php';
require_once __DIR__ . '/../inc/admin_helpers.php';
require_once __DIR__ . '/../inc/admin_layout.php';
require_once __DIR__ . '/../inc/response.php';

auth_boot();
auth_require(['admin', 'editor', 'checkin']);

// Il ruolo checkin può SOLO validare il check-in: niente modifica anagrafica,
// categoria, token, eliminazione o export.
$me        = auth_user();
$canManage = $me['role'] !== 'checkin';

$ed = edition_active();
if (!$ed) { flash_set('error','Nessuna edizione disponibile.'); redirect('/admin/index.php'); }
$edId = (int)$ed['id'];
// Offerta media per la stima incasso: per-edizione (editabile da meta.php),
// con fallback alla costante di inc/attendee.php.
$offertaMedia = (int)($ed['offerta_media_eur'] ?? OFFERTA_MEDIA_EUR);

// =====================================================================
// POST handler
// =====================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = post_str('action');

    // checkin: unica azione consentita è la validazione del check-in.
    if (!$canManage && $action !== 'toggle_checkin') abort(403);

    switch ($action) {

        case 'toggle_checkin': {
            $id = post_int('id');
            // MariaDB valuta i SET left-to-right: al momento del CASE checked_in è già
            // il NUOVO valore. Quindi: nuovo=1 ⇒ NOW(), nuovo=0 ⇒ NULL.
            $stmt = db()->prepare(
                'UPDATE iscrizioni
                    SET checked_in = 1 - checked_in,
                        checked_in_at = CASE WHEN checked_in = 1 THEN NOW() ELSE NULL END
                  WHERE id = ? AND edition_id = ?'
            );
            $stmt->execute([$id, $edId]);
            audit_log('toggle_checkin', ['entity'=>'iscrizioni','entity_id'=>$id,'edition_id'=>$edId]);
            redirect($_POST['back'] ?? '/admin/iscrizioni.php');
        }

        case 'update': {
            $id = post_int('id');
            $name  = post_str('name');
            $email = post_str('email');
            $phone = post_str('phone');
            $age   = post_str('age');
            $diet  = post_str('diet');
            $notes = post_str('notes');

            $errors = [];
            if ($name === '' || mb_strlen($name) > 160) $errors[] = 'Nome obbligatorio (max 160).';
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'Email non valida.';
            if (mb_strlen($phone) > 40) $errors[] = 'Telefono troppo lungo.';
            if (!in_array($age, ['adult', 'minor'], true)) $errors[] = 'Età indicativa non valida.';
            if (mb_strlen($diet) > 255) $errors[] = 'Dieta troppo lunga (max 255).';

            $stmt = db()->prepare('SELECT id FROM iscrizioni WHERE id = ? AND edition_id = ? LIMIT 1');
            $stmt->execute([$id, $edId]);
            if (!$stmt->fetchColumn()) abort(404);

            if ($errors) {
                flash_set('error', implode(' ', $errors));
                redirect("/admin/iscrizioni.php?id=$id");
            }

            db()->prepare(
                'UPDATE iscrizioni SET name = ?, email = ?, phone = ?, age = ?, diet = ?, notes = ?
                  WHERE id = ? AND edition_id = ?'
            )->execute([
                $name, $email,
                $phone !== '' ? $phone : null,
                $age,
                $diet  !== '' ? $diet  : null,
                $notes !== '' ? $notes : null,
                $id, $edId
            ]);
            audit_log('update', ['entity'=>'iscrizioni','entity_id'=>$id,'edition_id'=>$edId]);
            flash_set('ok', 'Iscrizione aggiornata.');
            redirect("/admin/iscrizioni.php?id=$id");
        }

        case 'set_category': {
            $id     = post_int('id');
            $catId  = post_int('category_id'); // 0 = nessuna (comune)
            $stmt = db()->prepare('SELECT id FROM iscrizioni WHERE id = ? AND edition_id = ? LIMIT 1');
            $stmt->execute([$id, $edId]);
            if (!$stmt->fetchColumn()) abort(404);
            if ($catId > 0) {
                $ck = db()->prepare('SELECT id FROM attendee_categories WHERE id = ? AND edition_id = ? LIMIT 1');
                $ck->execute([$catId, $edId]);
                if (!$ck->fetchColumn()) abort(400);
            }
            db()->prepare('UPDATE iscrizioni SET category_id = ? WHERE id = ? AND edition_id = ?')
                ->execute([$catId > 0 ? $catId : null, $id, $edId]);
            audit_log('assign_category', ['entity'=>'iscrizioni','entity_id'=>$id,'edition_id'=>$edId,
                                          'payload'=>['category_id'=>$catId ?: null]]);
            flash_set('ok', 'Categoria aggiornata.');
            redirect($_POST['back'] ?? "/admin/iscrizioni.php?id=$id");
        }

        case 'regen_token': {
            $id = post_int('id');
            $stmt = db()->prepare('SELECT id FROM iscrizioni WHERE id = ? AND edition_id = ? LIMIT 1');
            $stmt->execute([$id, $edId]);
            if (!$stmt->fetchColumn()) abort(404);
            $newToken = bin2hex(random_bytes(16));
            db()->prepare('UPDATE iscrizioni SET edit_token = ? WHERE id = ? AND edition_id = ?')
                ->execute([$newToken, $id, $edId]);
            audit_log('regen_token', ['entity'=>'iscrizioni','entity_id'=>$id,'edition_id'=>$edId]);
            flash_set('ok', 'Token modifica rigenerato. Il link precedente non è più valido.');
            redirect("/admin/iscrizioni.php?id=$id");
        }

        case 'delete': {
            $id = post_int('id');
            $stmt = db()->prepare('SELECT name FROM iscrizioni WHERE id = ? AND edition_id = ? LIMIT 1');
            $stmt->execute([$id, $edId]);
            $row = $stmt->fetch();
            if (!$row) abort(404);
            db()->prepare('DELETE FROM iscrizioni WHERE id = ? AND edition_id = ?')->execute([$id, $edId]);
            audit_log('delete', ['entity'=>'iscrizioni','entity_id'=>$id,'edition_id'=>$edId,
                                 'payload'=>['name'=>$row['name']]]);
            flash_set('ok', "Iscrizione di «{$row['name']}» eliminata.");
            redirect('/admin/iscrizioni.php');
        }

        default: abort(400);
    }
}

// =====================================================================
// Build filter (usato sia per HTML che per CSV)
// =====================================================================
$filter = [
    'q'     => trim((string)($_GET['q'] ?? '')),
    'sleep' => trim((string)($_GET['sleep'] ?? '')),
    'cat'   => trim((string)($_GET['cat'] ?? '')),    // ''=tutte, 'none'=senza, oppure id categoria
    'check' => trim((string)($_GET['check'] ?? '')),  // ''=tutti, '0'=non check, '1'=check
    'from'  => trim((string)($_GET['from'] ?? '')),   // YYYY-MM-DD
    'to'    => trim((string)($_GET['to'] ?? '')),     // YYYY-MM-DD
];

$where = ['edition_id = ?'];
$args  = [$edId];

if ($filter['q'] !== '') {
    $where[] = '(name LIKE ? OR email LIKE ?)';
    $args[]  = '%' . $filter['q'] . '%';
    $args[]  = '%' . $filter['q'] . '%';
}
if ($filter['sleep'] !== '') {
    $where[] = 'sleep_kind = ?';
    $args[]  = $filter['sleep'];
}
if ($filter['cat'] === 'none') {
    $where[] = 'category_id IS NULL';
} elseif ($filter['cat'] !== '' && ctype_digit($filter['cat'])) {
    $where[] = 'category_id = ?';
    $args[]  = (int)$filter['cat'];
}
if ($filter['check'] === '0' || $filter['check'] === '1') {
    $where[] = 'checked_in = ?';
    $args[]  = (int)$filter['check'];
}
if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $filter['from'])) {
    $where[] = 'created_at >= ?';
    $args[]  = $filter['from'] . ' 00:00:00';
}
if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $filter['to'])) {
    $where[] = 'created_at <= ?';
    $args[]  = $filter['to'] . ' 23:59:59';
}
$whereSql = 'WHERE ' . implode(' AND ', $where);

// Categorie partecipante dell'edizione (badge + checklist check-in)
$cats       = attendee_categories($edId);
$catsById   = [];
foreach ($cats as $c) $catsById[(int)$c['id']] = $c;
$defaultCat = attendee_default_category($cats);

// =====================================================================
// CSV export (output prima di qualunque HTML)
// =====================================================================
if (get_str('format') === 'csv') {
    if (!$canManage) abort(403);
    $sql = "SELECT id, created_at, name, email, phone, age, category_id, sleep_kind, n_cards,
                   ticket_eur, sleep_eur, cards_eur, total_eur,
                   checked_in, checked_in_at, diet, notes, tshirt_size, ip
              FROM iscrizioni $whereSql ORDER BY created_at";
    $stmt = db()->prepare($sql);
    $stmt->execute($args);

    // Prefetch pasti per tutti gli iscritti dell'edizione
    $mealStmt = db()->prepare(
        'SELECT im.iscrizione_id, m.code
           FROM iscrizione_meals im
           JOIN meal_slots m ON m.id = im.meal_slot_id
          WHERE m.edition_id = ?
          ORDER BY m.sort, m.id'
    );
    $mealStmt->execute([$edId]);
    $mealsByIscr = [];
    foreach ($mealStmt->fetchAll() as $mr) {
        $mealsByIscr[(int)$mr['iscrizione_id']][] = (string)$mr['code'];
    }

    $filename = sprintf('iscrizioni-%d-%s.csv', (int)$ed['year'], date('Ymd-His'));
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-store');

    $out = fopen('php://output', 'w');
    // BOM UTF-8 per Excel
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, [
        'id','created_at','name','email','phone','age','categoria','sleep_kind','meals','n_meals',
        'tshirt_size',
        'ticket_eur','sleep_eur','total_eur',
        'checked_in','checked_in_at','diet','notes','ip',
    ]);
    while ($r = $stmt->fetch()) {
        $mealsList = $mealsByIscr[(int)$r['id']] ?? [];
        $catRow    = attendee_resolve($r['category_id'] !== null ? (int)$r['category_id'] : null, $catsById, $defaultCat);
        fputcsv($out, [
            $r['id'], $r['created_at'], $r['name'], $r['email'], $r['phone'],
            $r['age'] === 'minor' ? 'minorenne' : 'adulto',
            $catRow['slug'] ?? 'comune',
            $r['sleep_kind'], implode(',', $mealsList), count($mealsList),
            tshirt_size_label((string)($r['tshirt_size'] ?? '')),
            $r['ticket_eur'], $r['sleep_eur'], $r['total_eur'],
            $r['checked_in'] ? 'yes' : 'no', $r['checked_in_at'],
            $r['diet'], $r['notes'], $r['ip'],
        ]);
    }
    fclose($out);
    audit_log('export_csv', ['entity'=>'iscrizioni','edition_id'=>$edId,
                             'payload'=>['filters'=>$filter]]);
    exit;
}

// =====================================================================
// Detail view (?id=N)
// =====================================================================
$detailId = get_int('id', 0);
$detail = null;
$detailMeals = [];
if ($detailId > 0) {
    $stmt = db()->prepare('SELECT * FROM iscrizioni WHERE id = ? AND edition_id = ? LIMIT 1');
    $stmt->execute([$detailId, $edId]);
    $detail = $stmt->fetch();
    if (!$detail) {
        flash_set('error', 'Iscrizione non trovata.');
        redirect('/admin/iscrizioni.php');
    }
    // Pasti prenotati per questa iscrizione
    $stmt = db()->prepare(
        'SELECT m.code, m.label, m.day_date
           FROM iscrizione_meals im
           JOIN meal_slots m ON m.id = im.meal_slot_id
          WHERE im.iscrizione_id = ?
          ORDER BY m.sort, m.id'
    );
    $stmt->execute([$detailId]);
    $detailMeals = $stmt->fetchAll();
}

// Categoria e dotazioni del dettaglio
$detailCat   = null;
$detailPerks = null;
if ($detail) {
    $detailCat   = attendee_resolve($detail['category_id'] !== null ? (int)$detail['category_id'] : null, $catsById, $defaultCat);
    $detailPerks = attendee_perks($detailCat, (string)($detail['tshirt_size'] ?? ''));
}

// =====================================================================
// List + stats (vista normale)
// =====================================================================
$stmt = db()->prepare(
    "SELECT i.*,
            (SELECT COUNT(*) FROM iscrizione_meals im WHERE im.iscrizione_id = i.id) AS n_meals
       FROM iscrizioni i
       $whereSql
   ORDER BY created_at DESC"
);
$stmt->execute($args);
$rows = $stmt->fetchAll();

// Sommari sull'intera edizione (non filtrati).
// n_pay = iscritti "comuni" (categoria a offerta libera); la categoria
// effettiva di chi ha category_id NULL è quella di default dell'edizione.
$defaultPay = (string)($defaultCat['pay_mode'] ?? 'offerta');
$stats = db()->prepare(
    "SELECT
        COUNT(*) AS n,
        COALESCE(SUM(i.checked_in), 0) AS n_check,
        COALESCE(SUM(CASE WHEN COALESCE(c.pay_mode, ?) = 'offerta' THEN 1 ELSE 0 END), 0) AS n_pay,
        COALESCE(SUM(CASE WHEN COALESCE(c.pay_mode, ?) = 'offerta' AND i.checked_in = 1 THEN 1 ELSE 0 END), 0) AS n_pay_check
     FROM iscrizioni i
     LEFT JOIN attendee_categories c ON c.id = i.category_id
     WHERE i.edition_id = ?"
);
$stats->execute([$defaultPay, $defaultPay, $edId]);
$stats = $stats->fetch();

$sleepMix = db()->prepare(
    "SELECT sleep_kind, COUNT(*) AS n FROM iscrizioni WHERE edition_id = ? GROUP BY sleep_kind ORDER BY n DESC"
);
$sleepMix->execute([$edId]);
$sleepMix = $sleepMix->fetchAll();

// Lista sleep_kind possibili (per il filtro)
$sleepStmt = db()->prepare("SELECT kind FROM sleep_options WHERE edition_id = ? ORDER BY sort, id");
$sleepStmt->execute([$edId]);
$sleepKinds = array_column($sleepStmt->fetchAll(), 'kind');

admin_layout_open($detail ? 'Iscrizione · ' . $detail['name'] : 'Iscrizioni', 'iscrizioni');
?>

<style>
  .cat-badge {
    display: inline-block; padding: 2px 9px; border-radius: 999px;
    color: #fff; font-size: 12px; font-weight: 600; line-height: 1.5;
    font-family: var(--font-ui, inherit); white-space: nowrap;
  }
  .checkin-perks { list-style: none; margin: 0; padding: 0; }
  .checkin-perks li {
    padding: 8px 0; border-bottom: 1px dashed var(--line);
    font-size: 15px; display: flex; align-items: center; gap: 10px;
  }
  .checkin-perks li:last-child { border-bottom: none; }
  .checkin-perks .give { color: var(--ok); font-weight: 700; }
  .pay-line { margin-top: 12px; font-weight: 700; }
  .pay-line.gratis { color: var(--ok); }
  .cat-note { margin-top: 10px; font-size: 13px; }
</style>

<?php if ($detail): // ============= DETAIL ============= ?>
  <header class="page-head">
    <div>
      <div class="eyebrow"><a href="/admin/iscrizioni.php" style="color:inherit;">← tutte le iscrizioni</a></div>
      <h1>
        <?= e($detail['name']) ?>
        <?php if ($detailCat): ?>
          <span style="font-size:15px;vertical-align:middle;"><?= attendee_badge($detailCat) ?></span>
        <?php endif; ?>
        <?php if ($detail['checked_in']): ?>
          <span class="pill pill-ok" style="font-size:14px;vertical-align:middle;">✓ check-in fatto</span>
        <?php endif; ?>
      </h1>
    </div>
    <div style="display:flex;gap:10px;">
      <form method="post" class="inline">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="toggle_checkin">
        <input type="hidden" name="id" value="<?= (int)$detail['id'] ?>">
        <input type="hidden" name="back" value="/admin/iscrizioni.php?id=<?= (int)$detail['id'] ?>">
        <button type="submit" class="btn <?= $detail['checked_in'] ? 'ghost' : 'accent' ?>">
          <?= $detail['checked_in'] ? '↺ Annulla check-in' : '✓ Check-in' ?>
        </button>
      </form>
      <?php if ($canManage): ?>
        <form method="post" class="inline" onsubmit="return confirm('Eliminare definitivamente l\'iscrizione di «<?= e(addslashes($detail['name'])) ?>»?');">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="delete">
          <input type="hidden" name="id" value="<?= (int)$detail['id'] ?>">
          <button type="submit" class="btn ghost" style="border-color:var(--error);color:var(--error);">Elimina</button>
        </form>
      <?php endif; ?>
    </div>
  </header>

  <?= flash_render() ?>

  <section class="dash-grid">
    <article class="card" style="border:2px solid var(--hot);">
      <header class="card-head">
        <h2>Al check-in consegnare</h2>
        <?php if ($detailCat): ?><span><?= attendee_badge($detailCat) ?></span><?php endif; ?>
      </header>
      <?php if ($detailPerks && !empty($detailPerks['items'])): ?>
        <ul class="checkin-perks">
          <?php foreach ($detailPerks['items'] as $it): ?>
            <li><span class="give">✓</span> <?= e($it) ?></li>
          <?php endforeach; ?>
        </ul>
      <?php else: ?>
        <p class="muted">Nessuna dotazione prevista per questa categoria.</p>
      <?php endif; ?>

      <?php $payGratis = ($detailPerks['pay'] ?? 'offerta') === 'gratis'; ?>
      <p class="pay-line <?= $payGratis ? 'gratis' : '' ?>">
        Pagamento: <?= $payGratis ? 'INGRESSO GRATUITO' : 'offerta libera' ?>
      </p>
      <?php if ($detailCat && !empty($detailCat['note'])): ?>
        <p class="cat-note alert info" style="margin-bottom:0;">⚠ <?= e((string)$detailCat['note']) ?></p>
      <?php endif; ?>

      <?php if ($canManage): ?>
        <form method="post" class="inline" style="margin-top:16px;display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="set_category">
          <input type="hidden" name="id" value="<?= (int)$detail['id'] ?>">
          <input type="hidden" name="back" value="/admin/iscrizioni.php?id=<?= (int)$detail['id'] ?>">
          <label class="field" style="margin:0;">
            <span class="field-label">Categoria</span>
            <select name="category_id" onchange="this.form.submit()">
              <option value="0" <?= $detail['category_id'] === null ? 'selected' : '' ?>>— Nessuna (comune)</option>
              <?php foreach ($cats as $c): ?>
                <option value="<?= (int)$c['id'] ?>" <?= (int)($detail['category_id'] ?? 0) === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['label']) ?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <noscript><button type="submit" class="btn">Salva</button></noscript>
        </form>
      <?php endif; ?>
    </article>

    <article class="card">
      <header class="card-head"><h2>Dati anagrafici</h2></header>
      <?php if ($canManage): ?>
        <form method="post" class="form-grid" style="border:none;box-shadow:none;padding:0;">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="update">
          <input type="hidden" name="id" value="<?= (int)$detail['id'] ?>">

          <label class="field">
            <span class="field-label">Nome</span>
            <input type="text" name="name" value="<?= e($detail['name']) ?>" required maxlength="160">
          </label>
          <label class="field">
            <span class="field-label">Email</span>
            <input type="email" name="email" value="<?= e($detail['email']) ?>" maxlength="180">
          </label>
          <label class="field">
            <span class="field-label">Telefono</span>
            <input type="text" name="phone" value="<?= e((string)$detail['phone']) ?>" maxlength="40">
          </label>
          <label class="field">
            <span class="field-label">Età indicativa</span>
            <select name="age">
              <option value="adult"<?= ($detail['age'] ?? 'adult') === 'adult' ? ' selected' : '' ?>>adulto</option>
              <option value="minor"<?= ($detail['age'] ?? '') === 'minor' ? ' selected' : '' ?>>minorenne accompagnato</option>
            </select>
          </label>
          <label class="field field-full">
            <span class="field-label">Note</span>
            <input type="text" name="diet" value="<?= e((string)($detail['diet'] ?? '')) ?>" maxlength="255">
          </label>
          <label class="field field-full">
            <span class="field-label">Richieste Aggiuntive</span>
            <textarea name="notes" rows="3"><?= e((string)$detail['notes']) ?></textarea>
          </label>
          <div class="form-actions">
            <button type="submit" class="btn accent">Salva</button>
          </div>
        </form>
      <?php else: ?>
        <dl class="kv">
          <dt>Nome</dt><dd><?= e($detail['name']) ?></dd>
          <dt>Email</dt><dd><?= e((string)$detail['email']) ?: '<span class="muted">—</span>' ?></dd>
          <dt>Telefono</dt><dd><?= e((string)$detail['phone']) ?: '<span class="muted">—</span>' ?></dd>
          <dt>Età indicativa</dt><dd><?= ($detail['age'] ?? 'adult') === 'minor' ? 'minorenne accompagnato' : 'adulto' ?></dd>
          <?php if (!empty($detail['diet'])): ?><dt>Note</dt><dd><?= e((string)$detail['diet']) ?></dd><?php endif; ?>
          <?php if (!empty($detail['notes'])): ?><dt>Richieste</dt><dd><?= e((string)$detail['notes']) ?></dd><?php endif; ?>
        </dl>
      <?php endif; ?>
    </article>

    <article class="card">
      <header class="card-head"><h2>Pasti prenotati</h2></header>
      <?php if (empty($detailMeals)): ?>
        <p class="muted">Nessun pasto selezionato.</p>
      <?php else: ?>
        <ul style="margin:0;padding-left:18px;">
          <?php foreach ($detailMeals as $m): ?>
            <li><?= e($m['label']) ?>
              <?php if (!empty($m['day_date'])): ?>
                <span class="muted small mono"><?= e((string)$m['day_date']) ?></span>
              <?php endif; ?>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
      <p class="muted small" style="margin-top:14px;">L'iscritto può cambiare le sue scelte dal link in email.</p>
    </article>

    <?php if ($canManage): ?>
    <article class="card">
      <header class="card-head"><h2>Link di modifica</h2></header>
      <?php
        $editUrl = (defined('APP_URL') && APP_URL !== '' ? APP_URL : '') . '/modifica.php?t=' . urlencode((string)($detail['edit_token'] ?? ''));
      ?>
      <p class="small">Questo è il link che l'utente ha ricevuto via email per modificare la sua iscrizione:</p>
      <p class="mono small" style="word-break:break-all;background:#f5f3e8;padding:10px;border-radius:6px;border:1px solid rgba(15,42,26,.15);">
        <?= e($editUrl) ?>
      </p>
      <form method="post" class="inline" onsubmit="return confirm('Rigenerare il token? Il link precedente smetterà di funzionare immediatamente.');">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="regen_token">
        <input type="hidden" name="id" value="<?= (int)$detail['id'] ?>">
        <button type="submit" class="btn ghost">Rigenera token</button>
      </form>
    </article>
    <?php endif; ?>

    <article class="card">
      <header class="card-head"><h2>Riepilogo iscrizione</h2></header>
      <dl class="kv">
        <dt>Iscritto il</dt>
        <dd class="mono small"><?= e(date('d/m/Y H:i', strtotime((string)$detail['created_at']))) ?></dd>

        <dt>Pernotto</dt>
        <dd><?= e($detail['sleep_kind']) ?></dd>

        <dt>N. pasti</dt>
        <dd><strong><?= count($detailMeals) ?></strong></dd>

        <?php if (!empty($detail['tshirt_size'])): ?>
          <dt>Maglietta</dt>
          <dd><span class="pill pill-info"><?= e(tshirt_size_label((string)$detail['tshirt_size'])) ?: e((string)$detail['tshirt_size']) ?></span></dd>
        <?php endif; ?>

        <dt>Biglietto</dt>
        <dd><?= (int)$detail['ticket_eur'] ?> €</dd>

        <dt>Sleep</dt>
        <dd><?= (int)$detail['sleep_eur'] ?> €</dd>

        <dt>Totale</dt>
        <dd><strong><?= (int)$detail['total_eur'] ?> €</strong></dd>

        <?php if ((int)$detail['n_cards'] > 0): ?>
          <dt>Tessere <span class="muted small">(legacy)</span></dt>
          <dd><?= (int)$detail['n_cards'] ?> × <?= (int)$detail['cards_eur'] ?> €</dd>
        <?php endif; ?>

        <?php if ($detail['checked_in']): ?>
          <dt>Check-in</dt>
          <dd class="small mono">
            <?php if (!empty($detail['checked_in_at'])): ?>
              <?= e(date('d/m/Y H:i', strtotime((string)$detail['checked_in_at']))) ?>
            <?php else: ?>
              <span class="muted">orario non registrato</span>
            <?php endif; ?>
          </dd>
        <?php endif; ?>

        <?php if (!empty($detail['ip'])): ?>
          <dt>IP iscrizione</dt>
          <dd class="small mono"><?= e($detail['ip']) ?></dd>
        <?php endif; ?>
      </dl>
    </article>
  </section>

<?php else: // ============= LIST ============= ?>

  <header class="page-head">
    <div>
      <div class="eyebrow">Edizione <?= e((string)$ed['year']) ?></div>
      <h1>Iscrizioni</h1>
    </div>
    <div style="display:flex;gap:10px;">
      <?php if ($canManage): ?>
        <a href="?<?= http_build_query(array_merge($filter, ['format'=>'csv'])) ?>" class="btn">Esporta CSV</a>
      <?php endif; ?>
    </div>
  </header>

  <?= flash_render() ?>

  <section class="stats">
    <div class="stat-card">
      <div class="stat-num"><?= (int)$stats['n'] ?></div>
      <div class="stat-lab">iscritti totali</div>
    </div>
    <div class="stat-card">
      <div class="stat-num"><?= (int)$stats['n_check'] ?></div>
      <div class="stat-lab">check-in fatti</div>
    </div>
    <div class="stat-card">
      <div class="stat-num"><?= (int)$stats['n_pay'] * $offertaMedia ?> €</div>
      <div class="stat-lab">stima incasso</div>
      <div class="stat-sub"><?= (int)$stats['n_pay'] ?> comuni × <?= $offertaMedia ?> € offerta media</div>
    </div>
    <div class="stat-card">
      <div class="stat-num"><?= (int)$stats['n_pay_check'] * $offertaMedia ?> €</div>
      <div class="stat-lab">stima già entrata</div>
      <div class="stat-sub"><?= (int)$stats['n_pay_check'] ?> comuni al check-in × <?= $offertaMedia ?> €</div>
    </div>
  </section>

  <?php if (!empty($sleepMix)): ?>
    <p style="margin: -8px 0 18px; font-size: 13px; color: var(--ink-dim);">
      <strong>Sleep mix:</strong>
      <?php foreach ($sleepMix as $s): ?>
        <span class="pill" style="margin-left:6px;"><?= e($s['sleep_kind']) ?> · <?= (int)$s['n'] ?></span>
      <?php endforeach; ?>
    </p>
  <?php endif; ?>

  <form method="get" class="filters-bar">
    <input type="text" name="q" value="<?= e($filter['q']) ?>" placeholder="cerca nome o email…">

    <select name="sleep">
      <option value="">tutti i pernotti</option>
      <?php foreach ($sleepKinds as $k): ?>
        <option value="<?= e($k) ?>" <?= $filter['sleep'] === $k ? 'selected' : '' ?>><?= e($k) ?></option>
      <?php endforeach; ?>
    </select>

    <?php if (!empty($cats)): ?>
      <select name="cat">
        <option value="">tutte le categorie</option>
        <option value="none" <?= $filter['cat'] === 'none' ? 'selected' : '' ?>>— senza categoria</option>
        <?php foreach ($cats as $c): ?>
          <option value="<?= (int)$c['id'] ?>" <?= $filter['cat'] === (string)$c['id'] ? 'selected' : '' ?>><?= e($c['label']) ?></option>
        <?php endforeach; ?>
      </select>
    <?php endif; ?>

    <select name="check">
      <option value=""  <?= $filter['check'] === '' ? 'selected' : '' ?>>tutti</option>
      <option value="0" <?= $filter['check'] === '0' ? 'selected' : '' ?>>non checkin</option>
      <option value="1" <?= $filter['check'] === '1' ? 'selected' : '' ?>>checkin fatto</option>
    </select>

    <label class="filter-date">da <input type="date" name="from" value="<?= e($filter['from']) ?>"></label>
    <label class="filter-date">a  <input type="date" name="to"   value="<?= e($filter['to']) ?>"></label>

    <button type="submit" class="btn">Filtra</button>
    <a href="/admin/iscrizioni.php" class="btn ghost">Reset</a>
  </form>

  <?php if (empty($rows)): ?>
    <div class="empty">
      <p>Nessuna iscrizione corrispondente ai filtri.</p>
      <?php if ((int)$stats['n'] === 0): ?>
        <p class="muted">Quando il form pubblico riceverà la prima iscrizione, comparirà qui.</p>
      <?php endif; ?>
    </div>
  <?php else: ?>
    <table class="data-table">
      <thead>
        <tr>
          <th style="width:56px;">ID</th>
          <th>Quando</th>
          <th>Nome</th>
          <th>Categoria</th>
          <th>Email</th>
          <th>Sleep</th>
          <th>Pasti</th>
          <th>Maglietta</th>
          <th>Note</th>
          <th>€</th>
          <th>Check-in</th>
          <th style="width:130px;text-align:right;">Azioni</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($rows as $r): ?>
          <tr>
            <td class="mono small muted">#<?= (int)$r['id'] ?></td>
            <td class="mono small"><?= e(date('d/m H:i', strtotime((string)$r['created_at']))) ?></td>
            <td>
              <a href="?id=<?= (int)$r['id'] ?>"><strong><?= e($r['name']) ?></strong></a>
              <?php if (!empty($r['phone'])): ?>
                <div class="small muted mono"><?= e($r['phone']) ?></div>
              <?php endif; ?>
            </td>
            <td>
              <?php $rc = attendee_resolve($r['category_id'] !== null ? (int)$r['category_id'] : null, $catsById, $defaultCat); ?>
              <?php if ($rc): ?><?= attendee_badge($rc) ?><?php else: ?><span class="muted">—</span><?php endif; ?>
            </td>
            <td class="small"><?= e($r['email']) ?></td>
            <td class="small"><?= e($r['sleep_kind']) ?></td>
            <td class="mono"><?= (int)($r['n_meals'] ?? 0) ?></td>
            <td class="mono small">
              <?php $tshirt = tshirt_size_label((string)($r['tshirt_size'] ?? '')); ?>
              <?php if ($tshirt !== ''): ?>
                <span class="pill pill-info"><?= e($tshirt) ?></span>
              <?php else: ?>
                <span class="muted">—</span>
              <?php endif; ?>
            </td>
            <td class="note-dots">
              <?php if (!empty($r['diet'])): ?>
                <span class="note-dot note-dot-diet" tabindex="0">N<span class="note-tip"><strong>Note:</strong> <?= e((string)$r['diet']) ?></span></span>
              <?php endif; ?>
              <?php if (!empty($r['notes'])): ?>
                <span class="note-dot note-dot-req" tabindex="0">R<span class="note-tip"><strong>Richieste:</strong> <?= e((string)$r['notes']) ?></span></span>
              <?php endif; ?>
              <?php if (empty($r['diet']) && empty($r['notes'])): ?>
                <span class="muted">—</span>
              <?php endif; ?>
            </td>
            <td class="mono"><strong><?= (int)$r['total_eur'] ?></strong></td>
            <td>
              <?php if ($r['checked_in']): ?>
                <span class="pill pill-ok">✓</span>
                <?php if (!empty($r['checked_in_at'])): ?>
                  <span class="muted small mono"><?= e(date('d/m H:i', strtotime((string)$r['checked_in_at']))) ?></span>
                <?php endif; ?>
              <?php else: ?>
                <span class="muted">—</span>
              <?php endif; ?>
            </td>
            <td class="actions-cell">
              <form method="post" class="inline">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="toggle_checkin">
                <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                <input type="hidden" name="back" value="<?= e($_SERVER['REQUEST_URI'] ?? '/admin/iscrizioni.php') ?>">
                <button type="submit" class="btn-icon" title="<?= $r['checked_in'] ? 'Annulla check-in' : 'Check-in' ?>">
                  <?= $r['checked_in'] ? '↺' : '✓' ?>
                </button>
              </form>
              <a href="?id=<?= (int)$r['id'] ?>" class="btn-icon" title="Apri">→</a>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <p class="muted small" style="margin-top:14px;">
      Mostrati <strong><?= count($rows) ?></strong> risultati su <?= (int)$stats['n'] ?> totali nell'edizione.
    </p>
  <?php endif; ?>

<?php endif; ?>

<?php admin_layout_close();
