<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/auth.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/edition.php';
require_once __DIR__ . '/../inc/crud.php';
require_once __DIR__ . '/../inc/attendee.php';
require_once __DIR__ . '/../inc/admin_helpers.php';
require_once __DIR__ . '/../inc/admin_layout.php';
require_once __DIR__ . '/../inc/response.php';

auth_boot();
auth_require();

$ed = edition_active();
if (!$ed) { flash_set('error','Nessuna edizione disponibile.'); redirect('/admin/index.php'); }
$edId = (int)$ed['id'];

// =====================================================================
// POST handler
// =====================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = post_str('action');

    switch ($action) {

        case 'seed_defaults': {
            $n = attendee_seed_defaults($edId);
            if ($n > 0) {
                audit_log('create', ['entity'=>'attendee_categories','edition_id'=>$edId,'payload'=>['seed'=>$n]]);
                flash_set('ok', "Categorie di default create ($n).");
            } else {
                flash_set('info', 'Le categorie esistono già.');
            }
            redirect('/admin/staff.php');
        }

        case 'create':
        case 'update': {
            $id     = post_int('id');
            $slug   = strtolower(post_str('slug'));
            $label  = post_str('label');
            $color  = post_str('color', '#6b7280');
            $pay    = post_str('pay_mode', 'offerta');
            $tshirt = post_str('perk_tshirt', 'offerta');
            $wrist  = post_bool('perk_wristband');
            $stick  = post_bool('perk_sticker');
            $tokens = post_int('meal_tokens', 0);
            $note   = post_str('note');
            $isDef  = post_bool('is_default');

            $errors = [];
            if (!preg_match('/^[a-z0-9_-]{1,40}$/', $slug))     $errors[] = 'Slug non valido (minuscolo, a-z 0-9 _ -, max 40).';
            if ($label === '' || mb_strlen($label) > 60)        $errors[] = 'Etichetta obbligatoria (max 60).';
            if (!preg_match('/^#[0-9a-fA-F]{6}$/', $color))     $errors[] = 'Colore non valido (es. #2b6cb0).';
            if (!in_array($pay, ATTENDEE_PAY_MODES, true))      $errors[] = 'Modalità pagamento non valida.';
            if (!in_array($tshirt, ATTENDEE_TSHIRT, true))      $errors[] = 'Opzione maglietta non valida.';
            if ($tokens < 0 || $tokens > 255)                   $errors[] = 'Gettoni pasto fuori range (0–255).';
            if (mb_strlen($note) > 160)                         $errors[] = 'Nota troppo lunga (max 160).';

            if ($errors) {
                flash_set('error', implode(' ', $errors));
                redirect('/admin/staff.php' . ($action === 'update' ? "?edit=$id" : '?new=1'));
            }

            try {
                db_tx(function (PDO $pdo) use ($action, $id, $edId, $slug, $label, $color, $pay, $tshirt, $wrist, $stick, $tokens, $note, $isDef) {
                    // Una sola categoria di default per edizione.
                    if ($isDef) {
                        $pdo->prepare('UPDATE attendee_categories SET is_default = 0 WHERE edition_id = ?')->execute([$edId]);
                    }
                    if ($action === 'create') {
                        $sort = crud_next_sort('attendee_categories', $edId);
                        $pdo->prepare(
                            'INSERT INTO attendee_categories
                               (edition_id, slug, label, color, pay_mode, perk_tshirt, perk_wristband, perk_sticker, meal_tokens, note, is_default, sort)
                             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                        )->execute([$edId, $slug, $label, $color, $pay, $tshirt, $wrist, $stick, $tokens, $note !== '' ? $note : null, $isDef, $sort]);
                    } else {
                        $chk = $pdo->prepare('SELECT id FROM attendee_categories WHERE id = ? AND edition_id = ? LIMIT 1');
                        $chk->execute([$id, $edId]);
                        if (!$chk->fetchColumn()) abort(404);
                        $pdo->prepare(
                            'UPDATE attendee_categories
                                SET slug = ?, label = ?, color = ?, pay_mode = ?, perk_tshirt = ?,
                                    perk_wristband = ?, perk_sticker = ?, meal_tokens = ?, note = ?, is_default = ?
                              WHERE id = ? AND edition_id = ?'
                        )->execute([$slug, $label, $color, $pay, $tshirt, $wrist, $stick, $tokens, $note !== '' ? $note : null, $isDef, $id, $edId]);
                    }
                });
            } catch (\PDOException $e) {
                if ((int)$e->getCode() === 23000) { // duplicate slug
                    flash_set('error', "Esiste già una categoria con slug «$slug» in questa edizione.");
                    redirect('/admin/staff.php' . ($action === 'update' ? "?edit=$id" : '?new=1'));
                }
                throw $e;
            }

            audit_log($action, ['entity'=>'attendee_categories','entity_id'=>$id ?: (int)db()->lastInsertId(),'edition_id'=>$edId]);
            flash_set('ok', $action === 'create' ? 'Categoria aggiunta.' : 'Categoria aggiornata.');
            redirect('/admin/staff.php');
        }

        case 'delete': {
            $id = post_int('id');
            // ON DELETE SET NULL: gli iscritti tornano "comune".
            if (crud_delete('attendee_categories', $id, $edId)) {
                audit_log('delete', ['entity'=>'attendee_categories','entity_id'=>$id,'edition_id'=>$edId]);
                flash_set('ok', 'Categoria rimossa. Gli iscritti che l\'avevano tornano a «comune».');
            }
            redirect('/admin/staff.php');
        }

        case 'move': {
            crud_move('attendee_categories', post_int('id'), $edId, post_str('dir'));
            redirect('/admin/staff.php');
        }

        case 'assign': {
            $back = $_POST['back'] ?? '/admin/staff.php';
            $ids  = $_POST['ids'] ?? [];
            if (!is_array($ids)) $ids = [];
            $ids  = array_values(array_filter(array_unique(array_map('intval', $ids)), fn($v) => $v > 0));
            $catId = post_int('category_id'); // 0 = nessuna (torna comune)

            if ($catId > 0 && !crud_get('attendee_categories', $catId, $edId)) abort(400);
            if (empty($ids)) {
                flash_set('error', 'Nessun iscritto selezionato.');
                redirect($back);
            }

            $in   = implode(',', array_fill(0, count($ids), '?'));
            $args = array_merge([$catId > 0 ? $catId : null, $edId], $ids);
            $stmt = db()->prepare("UPDATE iscrizioni SET category_id = ? WHERE edition_id = ? AND id IN ($in)");
            $stmt->execute($args);
            audit_log('assign_category', ['entity'=>'iscrizioni','edition_id'=>$edId,
                                          'payload'=>['category_id'=>$catId ?: null,'n'=>$stmt->rowCount()]]);
            flash_set('ok', $stmt->rowCount() . ' iscritti aggiornati.');
            redirect($back);
        }

        default: abort(400);
    }
}

// =====================================================================
// GET / Render
// =====================================================================
$cats     = attendee_categories($edId);
$catsById = [];
foreach ($cats as $c) $catsById[(int)$c['id']] = $c;
$defaultCat = attendee_default_category($cats);

// Conteggi iscritti per categoria (NULL = default)
$countStmt = db()->prepare(
    'SELECT category_id, COUNT(*) AS n FROM iscrizioni WHERE edition_id = ? GROUP BY category_id'
);
$countStmt->execute([$edId]);
$countByCat = ['none' => 0];
foreach ($countStmt->fetchAll() as $cr) {
    if ($cr['category_id'] === null) $countByCat['none'] = (int)$cr['n'];
    else $countByCat[(int)$cr['category_id']] = (int)$cr['n'];
}

// Form categoria (edit/new)
$editId  = get_int('edit', 0);
$isNew   = get_int('new', 0) === 1;
$editing = $editId > 0 ? crud_get('attendee_categories', $editId, $edId) : null;
if ($editId > 0 && !$editing) { flash_set('error','Categoria non trovata.'); redirect('/admin/staff.php'); }

// Lista iscritti per assegnazione (filtri q + cat)
$q      = get_str('q');
$catF   = get_str('cat'); // '' tutti, 'none' senza categoria, oppure id
$where  = ['edition_id = ?'];
$args   = [$edId];
if ($q !== '') {
    $where[] = '(name LIKE ? OR email LIKE ?)';
    $args[]  = '%' . $q . '%';
    $args[]  = '%' . $q . '%';
}
if ($catF === 'none') {
    $where[] = 'category_id IS NULL';
} elseif ($catF !== '' && ctype_digit($catF)) {
    $where[] = 'category_id = ?';
    $args[]  = (int)$catF;
}
$whereSql = 'WHERE ' . implode(' AND ', $where);
$listStmt = db()->prepare(
    "SELECT id, name, email, category_id, checked_in FROM iscrizioni $whereSql ORDER BY name, id LIMIT 500"
);
$listStmt->execute($args);
$people = $listStmt->fetchAll();

$backUrl = $_SERVER['REQUEST_URI'] ?? '/admin/staff.php';

admin_layout_open('Staff', 'staff');
?>

<style>
  .cat-badge {
    display: inline-block; padding: 2px 9px; border-radius: 999px;
    color: #fff; font-size: 12px; font-weight: 600; line-height: 1.5;
    font-family: var(--font-ui, inherit); white-space: nowrap;
  }
  .perk-tags { display: flex; flex-wrap: wrap; gap: 4px; }
  .perk-tag {
    font-size: 11px; padding: 1px 7px; border-radius: 5px;
    background: var(--cream); border: 1px solid var(--line); color: var(--ink-soft);
  }
  .perk-tag.on { background: #e8f6ec; border-color: var(--ok); color: var(--ok); }
  .cat-cards { display: flex; flex-wrap: wrap; gap: 12px; margin-bottom: 8px; }
  .cat-count-card {
    border: 1px solid var(--line); border-radius: 10px; padding: 10px 14px;
    min-width: 120px; background: #fff;
  }
  .cat-count-card .n { font-size: 22px; font-weight: 700; }
  .assign-bar {
    position: sticky; bottom: 0; background: var(--cream);
    border-top: 1px solid var(--line); padding: 12px 0; margin-top: 4px;
    display: flex; gap: 10px; align-items: center; flex-wrap: wrap;
  }
  .assign-bar select { padding: 8px 10px; }
  .swatch { display:inline-block; width:14px; height:14px; border-radius:4px; vertical-align:-2px; margin-right:6px; }
</style>

<header class="page-head">
  <div>
    <div class="eyebrow">Edizione <?= e((string)$ed['year']) ?></div>
    <h1>Staff & categorie</h1>
  </div>
  <?php if (!empty($cats) && !$editing && !$isNew): ?>
    <a href="?new=1" class="btn accent">+ Nuova categoria</a>
  <?php endif; ?>
</header>

<?= flash_render() ?>

<div class="alert info">
  Assegna a ogni iscritto la sua <strong>categoria</strong> (comune, staff, relatore, sponsor, ospite…).
  L'operatore al check-in la vede in <a href="/admin/iscrizioni.php" style="text-decoration:underline;">Iscrizioni</a>
  insieme all'elenco di cosa consegnare. Le dotazioni di ogni categoria si configurano qui sotto.
</div>

<?php if (empty($cats)): ?>
  <div class="empty">
    <p>Questa edizione non ha ancora categorie di partecipante.</p>
    <form method="post" class="inline" style="margin-top:10px;">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="seed_defaults">
      <button type="submit" class="btn accent">Crea le categorie di default</button>
    </form>
    <p class="muted small" style="margin-top:8px;">comune · staff · relatore · sponsor · ospite (potrai modificarle)</p>
  </div>
<?php else: ?>

  <!-- ============ CATEGORIE ============ -->
  <section style="margin-bottom:34px;">
    <div class="cat-cards">
      <?php foreach ($cats as $c): $n = $countByCat[(int)$c['id']] ?? 0; ?>
        <div class="cat-count-card">
          <div><?= attendee_badge($c) ?></div>
          <div class="n"><?= (int)$n ?></div>
          <div class="muted small">iscritti</div>
        </div>
      <?php endforeach; ?>
      <?php if (($countByCat['none'] ?? 0) > 0 && $defaultCat): ?>
        <div class="cat-count-card" style="border-style:dashed;">
          <div class="muted small">senza categoria →<br>trattati come <strong><?= e($defaultCat['label']) ?></strong></div>
          <div class="n"><?= (int)$countByCat['none'] ?></div>
        </div>
      <?php endif; ?>
    </div>

    <?php if ($editing || $isNew): $r = $editing ?? []; ?>
      <article class="card" style="margin:16px 0;">
        <header class="card-head">
          <h2><?= $editing ? 'Modifica categoria' : 'Nuova categoria' ?></h2>
          <a href="/admin/staff.php" class="card-cta">annulla</a>
        </header>
        <form method="post" class="form-grid">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="<?= $editing ? 'update' : 'create' ?>">
          <?php if ($editing): ?><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><?php endif; ?>

          <label class="field">
            <span class="field-label">Slug <span class="muted">(stabile, minuscolo)</span></span>
            <input type="text" name="slug" value="<?= e($r['slug'] ?? '') ?>" required maxlength="40" pattern="[a-z0-9_-]+" placeholder="es. relatore">
          </label>
          <label class="field">
            <span class="field-label">Etichetta</span>
            <input type="text" name="label" value="<?= e($r['label'] ?? '') ?>" required maxlength="60" placeholder="es. Relatore">
          </label>
          <label class="field">
            <span class="field-label">Colore badge</span>
            <input type="color" name="color" value="<?= e($r['color'] ?? '#6b7280') ?>">
          </label>

          <label class="field">
            <span class="field-label">Pagamento check-in</span>
            <select name="pay_mode">
              <option value="offerta" <?= ($r['pay_mode'] ?? 'offerta') === 'offerta' ? 'selected' : '' ?>>Offerta libera</option>
              <option value="gratis"  <?= ($r['pay_mode'] ?? '') === 'gratis' ? 'selected' : '' ?>>Gratuito</option>
            </select>
          </label>
          <label class="field">
            <span class="field-label">Maglietta</span>
            <select name="perk_tshirt">
              <option value="no"      <?= ($r['perk_tshirt'] ?? '') === 'no' ? 'selected' : '' ?>>Nessuna</option>
              <option value="omaggio" <?= ($r['perk_tshirt'] ?? '') === 'omaggio' ? 'selected' : '' ?>>Omaggio (gratis)</option>
              <option value="offerta" <?= ($r['perk_tshirt'] ?? 'offerta') === 'offerta' ? 'selected' : '' ?>>A offerta libera</option>
            </select>
          </label>
          <label class="field">
            <span class="field-label">Gettoni pasto</span>
            <input type="number" name="meal_tokens" value="<?= e((string)($r['meal_tokens'] ?? 0)) ?>" min="0" max="255">
          </label>

          <label class="field-check">
            <input type="checkbox" name="perk_wristband" value="1" <?= ($editing ? !empty($r['perk_wristband']) : true) ? 'checked' : '' ?>>
            <span>Braccialetto lasciapassare</span>
          </label>
          <label class="field-check">
            <input type="checkbox" name="perk_sticker" value="1" <?= ($editing ? !empty($r['perk_sticker']) : true) ? 'checked' : '' ?>>
            <span>Adesivo</span>
          </label>
          <label class="field-check">
            <input type="checkbox" name="is_default" value="1" <?= !empty($r['is_default']) ? 'checked' : '' ?>>
            <span>Categoria di default <span class="muted">(applicata agli iscritti senza categoria)</span></span>
          </label>

          <label class="field field-full">
            <span class="field-label">Nota per l'operatore <span class="muted">(es. condizioni)</span></span>
            <input type="text" name="note" value="<?= e((string)($r['note'] ?? '')) ?>" maxlength="160" placeholder="es. Maglietta solo se supera le ore di servizio">
          </label>

          <div class="form-actions">
            <button type="submit" class="btn accent"><?= $editing ? 'Salva' : 'Aggiungi' ?></button>
            <a href="/admin/staff.php" class="btn ghost">Annulla</a>
          </div>
        </form>
      </article>
    <?php endif; ?>

    <table class="data-table">
      <thead>
        <tr>
          <th>Categoria</th>
          <th>Pagamento</th>
          <th>Dotazioni</th>
          <th>Nota</th>
          <th style="width:170px; text-align:right;">Azioni</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($cats as $i => $c): ?>
          <tr>
            <td>
              <?= attendee_badge($c) ?>
              <?php if (!empty($c['is_default'])): ?><span class="pill pill-mute" style="margin-left:6px;">default</span><?php endif; ?>
              <div class="small muted mono"><?= e($c['slug']) ?></div>
            </td>
            <td class="small"><?= $c['pay_mode'] === 'gratis' ? 'Gratuito' : 'Offerta libera' ?></td>
            <td>
              <div class="perk-tags">
                <span class="perk-tag <?= !empty($c['perk_wristband']) ? 'on' : '' ?>">braccialetto</span>
                <span class="perk-tag <?= !empty($c['perk_sticker']) ? 'on' : '' ?>">adesivo</span>
                <?php if ($c['perk_tshirt'] === 'omaggio'): ?>
                  <span class="perk-tag on">maglietta omaggio</span>
                <?php elseif ($c['perk_tshirt'] === 'offerta'): ?>
                  <span class="perk-tag">maglietta a offerta</span>
                <?php endif; ?>
                <?php if ((int)$c['meal_tokens'] > 0): ?>
                  <span class="perk-tag on"><?= (int)$c['meal_tokens'] ?> gettone<?= (int)$c['meal_tokens'] > 1 ? 'i' : '' ?> pasto</span>
                <?php endif; ?>
              </div>
            </td>
            <td class="small muted"><?= e((string)($c['note'] ?? '')) ?: '—' ?></td>
            <td class="actions-cell">
              <form method="post" class="inline">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="move">
                <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                <button type="submit" name="dir" value="up"   class="btn-icon" title="Su"  <?= $i === 0 ? 'disabled' : '' ?>>↑</button>
                <button type="submit" name="dir" value="down" class="btn-icon" title="Giù" <?= $i === count($cats) - 1 ? 'disabled' : '' ?>>↓</button>
              </form>
              <a href="?edit=<?= (int)$c['id'] ?>" class="btn-icon" title="Modifica">✎</a>
              <form method="post" class="inline" onsubmit="return confirm('Eliminare la categoria «<?= e(addslashes($c['label'])) ?>»?\nGli iscritti che l\'hanno torneranno a «comune».');">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                <button type="submit" class="btn-icon danger" title="Elimina">×</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </section>

  <!-- ============ ASSEGNAZIONE ============ -->
  <section>
    <header class="page-head" style="margin-bottom:12px;">
      <div><h2 style="margin:0;">Assegna categoria agli iscritti</h2></div>
    </header>

    <form method="get" class="filters-bar">
      <input type="text" name="q" value="<?= e($q) ?>" placeholder="cerca nome o email…">
      <select name="cat">
        <option value="">tutte le categorie</option>
        <option value="none" <?= $catF === 'none' ? 'selected' : '' ?>>— senza categoria</option>
        <?php foreach ($cats as $c): ?>
          <option value="<?= (int)$c['id'] ?>" <?= $catF === (string)$c['id'] ? 'selected' : '' ?>><?= e($c['label']) ?></option>
        <?php endforeach; ?>
      </select>
      <button type="submit" class="btn">Filtra</button>
      <a href="/admin/staff.php" class="btn ghost">Reset</a>
    </form>

    <?php if (empty($people)): ?>
      <div class="empty"><p>Nessun iscritto corrispondente.</p></div>
    <?php else: ?>
      <form method="post" id="assign-form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="assign">
        <input type="hidden" name="back" value="<?= e($backUrl) ?>">

        <table class="data-table">
          <thead>
            <tr>
              <th style="width:34px;"><input type="checkbox" id="check-all" title="Seleziona tutti"></th>
              <th>Nome</th>
              <th>Email</th>
              <th>Categoria attuale</th>
              <th style="width:70px;">Check-in</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($people as $p):
              $pc = $p['category_id'] !== null ? ($catsById[(int)$p['category_id']] ?? null) : null;
            ?>
              <tr>
                <td><input type="checkbox" name="ids[]" value="<?= (int)$p['id'] ?>" class="row-check"></td>
                <td><a href="/admin/iscrizioni.php?id=<?= (int)$p['id'] ?>"><strong><?= e($p['name']) ?></strong></a></td>
                <td class="small"><?= e($p['email']) ?></td>
                <td>
                  <?php if ($pc): ?>
                    <?= attendee_badge($pc) ?>
                  <?php else: ?>
                    <span class="muted small">— <?= $defaultCat ? '(' . e($defaultCat['label']) . ')' : '' ?></span>
                  <?php endif; ?>
                </td>
                <td><?= $p['checked_in'] ? '<span class="pill pill-ok">✓</span>' : '<span class="muted">—</span>' ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>

        <div class="assign-bar">
          <strong><span id="sel-count">0</span> selezionati</strong> →
          <select name="category_id">
            <option value="0">— Nessuna categoria (comune)</option>
            <?php foreach ($cats as $c): ?>
              <option value="<?= (int)$c['id'] ?>"><?= e($c['label']) ?></option>
            <?php endforeach; ?>
          </select>
          <button type="submit" class="btn accent">Assegna ai selezionati</button>
        </div>
      </form>
      <p class="muted small" style="margin-top:10px;">Mostrati <?= count($people) ?> iscritti (max 500). Restringi con la ricerca se sono di più.</p>
    <?php endif; ?>
  </section>

  <script>
    (function () {
      const all = document.getElementById('check-all');
      const rows = Array.from(document.querySelectorAll('.row-check'));
      const counter = document.getElementById('sel-count');
      function refresh() {
        const n = rows.filter(r => r.checked).length;
        if (counter) counter.textContent = n;
        if (all) all.checked = n > 0 && n === rows.length;
      }
      if (all) all.addEventListener('change', () => { rows.forEach(r => r.checked = all.checked); refresh(); });
      rows.forEach(r => r.addEventListener('change', refresh));
      refresh();
    })();
  </script>
<?php endif; ?>

<?php admin_layout_close();
