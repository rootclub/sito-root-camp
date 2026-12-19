<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/auth.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/edition.php';
require_once __DIR__ . '/../inc/crud.php';
require_once __DIR__ . '/../inc/admin_helpers.php';
require_once __DIR__ . '/../inc/admin_layout.php';
require_once __DIR__ . '/../inc/response.php';

auth_boot();
auth_require();

$ed = edition_active();
if (!$ed) {
    flash_set('error', 'Nessuna edizione disponibile. Crea prima un\'edizione.');
    redirect('/admin/index.php');
}
$edId = (int)$ed['id'];

// --- Upload helpers (file slide) ---
const TALK_SLIDES_DIR_FS  = __DIR__ . '/../uploads/talks';
const TALK_SLIDES_DIR_WEB = '/uploads/talks';
const TALK_SLIDES_MAX     = 150 * 1024 * 1024; // 150 MB (deve restare sotto upload_max_filesize/post_max_size di Plesk)
const TALK_SLIDES_EXT = ['pdf','ppt','pptx','odp','key','zip'];
const TALK_SLIDES_MIME = [
    'application/pdf',
    'application/vnd.ms-powerpoint',
    'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    'application/vnd.oasis.opendocument.presentation',
    'application/zip', 'application/x-zip-compressed',
    'application/octet-stream', // .key e alcuni .pptx arrivano così
];

/**
 * Sposta un file slide caricato in /uploads/talks e restituisce il path web.
 * Restituisce null se non c'è file; lancia RuntimeException se invalido.
 */
function talk_slides_store(array $file): ?string
{
    if (!isset($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE) {
        throw new RuntimeException('File troppo grande per il limite del server (upload_max_filesize/post_max_size). Alza i limiti da Plesk oppure usa il link esterno.');
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Upload fallito (codice ' . (int)$file['error'] . ').');
    }
    if (!is_uploaded_file($file['tmp_name'])) {
        throw new RuntimeException('File non valido.');
    }
    if ((int)$file['size'] <= 0 || (int)$file['size'] > TALK_SLIDES_MAX) {
        throw new RuntimeException('File troppo grande (max 150 MB).');
    }

    $origName = (string)($file['name'] ?? '');
    $ext = strtolower((string)pathinfo($origName, PATHINFO_EXTENSION));
    if (!in_array($ext, TALK_SLIDES_EXT, true)) {
        throw new RuntimeException('Formato non supportato. Usa PDF, PPT, PPTX, ODP, KEY o ZIP.');
    }

    // MIME effettivo (vincolo addizionale)
    $mime = '';
    if (function_exists('finfo_open')) {
        $fi = finfo_open(FILEINFO_MIME_TYPE);
        if ($fi) { $mime = (string)finfo_file($fi, $file['tmp_name']); finfo_close($fi); }
    }
    if ($mime !== '' && !in_array($mime, TALK_SLIDES_MIME, true)) {
        throw new RuntimeException('Tipo file non riconosciuto (' . $mime . ').');
    }

    if (!is_dir(TALK_SLIDES_DIR_FS)) {
        if (!@mkdir(TALK_SLIDES_DIR_FS, 0755, true) && !is_dir(TALK_SLIDES_DIR_FS)) {
            throw new RuntimeException('Impossibile creare la cartella ' . TALK_SLIDES_DIR_FS);
        }
    }

    // Nome file: slug leggibile dal nome originale + suffisso casuale anti-collisione.
    $stem = strtolower((string)pathinfo($origName, PATHINFO_FILENAME));
    $stem = preg_replace('/[^a-z0-9]+/', '-', $stem);
    $stem = trim((string)$stem, '-');
    if ($stem === '' || strlen($stem) > 60) $stem = substr((string)$stem, 0, 60) ?: 'slide';
    $filename = $stem . '-' . bin2hex(random_bytes(4)) . '.' . $ext;
    $destFs   = TALK_SLIDES_DIR_FS . '/' . $filename;

    if (!move_uploaded_file($file['tmp_name'], $destFs)) {
        throw new RuntimeException('Spostamento file fallito.');
    }
    @chmod($destFs, 0644);

    return TALK_SLIDES_DIR_WEB . '/' . $filename;
}

/**
 * Cancella dal disco un file slide precedentemente memorizzato (path web).
 * No-op se il path è vuoto, esterno, non sotto /uploads/talks/, oppure se altri
 * talk (es. cloni di edizioni) puntano allo stesso file.
 */
function talk_slides_unlink(?string $webPath, ?int $excludeTalkId = null): void
{
    if (!$webPath) return;
    if (!str_starts_with($webPath, TALK_SLIDES_DIR_WEB . '/')) return;
    $name = basename($webPath);
    if ($name === '' || $name === '.' || $name === '..') return;

    $sql  = 'SELECT COUNT(*) FROM talks WHERE slides_url = ?';
    $args = [$webPath];
    if ($excludeTalkId !== null) {
        $sql   .= ' AND id <> ?';
        $args[] = $excludeTalkId;
    }
    $stmt = db()->prepare($sql);
    $stmt->execute($args);
    if ((int)$stmt->fetchColumn() > 0) return;

    $fs = TALK_SLIDES_DIR_FS . '/' . $name;
    if (is_file($fs)) @unlink($fs);
}

/** Normalizza una TIME "HH:MM" o "HH:MM:SS" a "HH:MM:SS", o null se vuota/invalida. */
function talk_norm_time(string $t): ?string
{
    $t = trim($t);
    if ($t === '') return null;
    if (preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', $t, $m)) {
        $h = (int)$m[1]; $mi = (int)$m[2]; $s = isset($m[3]) ? (int)$m[3] : 0;
        if ($h <= 23 && $mi <= 59 && $s <= 59) {
            return sprintf('%02d:%02d:%02d', $h, $mi, $s);
        }
    }
    return null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = post_str('action');

    switch ($action) {
        case 'create':
        case 'update': {
            $id         = post_int('id');
            $title      = post_str('title');
            $speaker    = post_str('speaker');
            $dayDate    = post_str('day_date');
            $startTime  = post_str('start_time');
            $youtubeUrl = post_str('youtube_url');
            $slidesUrl  = post_str('slides_url');   // link esterno (alternativa al file)
            $description= post_str('description');
            $remove     = post_bool('remove_slides');

            $errors = [];
            if ($title === '' || mb_strlen($title) > 200)                          $errors[] = 'Titolo obbligatorio (max 200 caratteri).';
            if (mb_strlen($speaker) > 200)                                          $errors[] = 'Nome relatore troppo lungo (max 200).';
            if ($dayDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dayDate))  $errors[] = 'Data non valida (usa il selettore).';
            $timeNorm = talk_norm_time($startTime);
            if ($startTime !== '' && $timeNorm === null)                           $errors[] = 'Orario non valido.';
            if ($youtubeUrl !== '' && !filter_var($youtubeUrl, FILTER_VALIDATE_URL)) $errors[] = 'URL YouTube non valido.';
            if (mb_strlen($youtubeUrl) > 255)                                       $errors[] = 'URL YouTube troppo lungo.';
            if ($slidesUrl !== '' && !filter_var($slidesUrl, FILTER_VALIDATE_URL))  $errors[] = 'Link esterno slide non valido.';
            if (mb_strlen($slidesUrl) > 255)                                        $errors[] = 'Link slide troppo lungo.';

            $existing = null;
            if ($action === 'update') {
                $existing = crud_get('talks', $id, $edId);
                if (!$existing) abort(404, 'Record non trovato.');
            }

            $newSlidesPath = null;
            try {
                $newSlidesPath = talk_slides_store($_FILES['slides_file'] ?? []);
            } catch (RuntimeException $e) {
                $errors[] = $e->getMessage();
            }

            if ($errors) {
                flash_set('error', implode(' ', $errors));
                redirect('/admin/talks.php' . ($action === 'update' ? "?edit=$id" : '?new=1'));
            }

            // Risoluzione path/URL slide finale.
            // Priorità: nuovo file caricato > rimozione esplicita > link esterno > valore esistente.
            $prevSlides = $existing['slides_url'] ?? null;
            if ($newSlidesPath !== null) {
                // File caricato: se prima c'era un file interno diverso, rimuovilo.
                talk_slides_unlink($prevSlides, $existing ? (int)$existing['id'] : null);
                $finalSlides = $newSlidesPath;
            } elseif ($remove) {
                talk_slides_unlink($prevSlides, $existing ? (int)$existing['id'] : null);
                $finalSlides = $slidesUrl !== '' ? $slidesUrl : null;
            } elseif ($slidesUrl !== '') {
                // Link esterno inserito: se prima c'era un file interno, rimuovilo.
                if ($prevSlides && $prevSlides !== $slidesUrl) {
                    talk_slides_unlink($prevSlides, $existing ? (int)$existing['id'] : null);
                }
                $finalSlides = $slidesUrl;
            } else {
                $finalSlides = $prevSlides;
            }

            $yt   = $youtubeUrl !== '' ? $youtubeUrl : null;
            $desc = $description !== '' ? $description : null;
            $spk  = $speaker !== '' ? $speaker : null;
            $dd   = $dayDate !== '' ? $dayDate : null;

            if ($action === 'create') {
                $sort = crud_next_sort('talks', $edId);
                db()->prepare(
                    'INSERT INTO talks (edition_id, day_date, start_time, title, speaker, youtube_url, slides_url, description, sort)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
                )->execute([$edId, $dd, $timeNorm, $title, $spk, $yt, $finalSlides, $desc, $sort]);
                $newId = (int)db()->lastInsertId();
                audit_log('create', ['entity' => 'talks', 'entity_id' => $newId, 'edition_id' => $edId]);
                flash_set('ok', 'Talk aggiunto.');
            } else {
                db()->prepare(
                    'UPDATE talks SET day_date = ?, start_time = ?, title = ?, speaker = ?, youtube_url = ?, slides_url = ?, description = ?
                     WHERE id = ? AND edition_id = ?'
                )->execute([$dd, $timeNorm, $title, $spk, $yt, $finalSlides, $desc, $id, $edId]);
                audit_log('update', ['entity' => 'talks', 'entity_id' => $id, 'edition_id' => $edId]);
                flash_set('ok', 'Modifiche salvate.');
            }
            redirect('/admin/talks.php');
        }

        case 'delete': {
            $id  = post_int('id');
            $row = crud_get('talks', $id, $edId);
            if ($row && crud_delete('talks', $id, $edId)) {
                talk_slides_unlink($row['slides_url'] ?? null);
                audit_log('delete', ['entity' => 'talks', 'entity_id' => $id, 'edition_id' => $edId]);
                flash_set('ok', 'Talk rimosso.');
            }
            redirect('/admin/talks.php');
        }

        case 'move': {
            crud_move('talks', post_int('id'), $edId, post_str('dir'));
            redirect('/admin/talks.php');
        }

        default:
            abort(400, 'Action non valida.');
    }
}

// --- Render ---
$rows = db()->prepare('SELECT * FROM talks WHERE edition_id = ? ORDER BY sort, id');
$rows->execute([$edId]);
$rows = $rows->fetchAll();

$editId  = get_int('edit', 0);
$isNew   = get_int('new', 0) === 1;
$editing = $editId > 0 ? crud_get('talks', $editId, $edId) : null;
if ($editId > 0 && !$editing) {
    flash_set('error', 'Record non trovato.');
    redirect('/admin/talks.php');
}

/** Il slides_url è un file interno caricato (vs link esterno)? */
function talk_slides_is_internal(?string $u): bool
{
    return $u !== null && $u !== '' && str_starts_with($u, TALK_SLIDES_DIR_WEB . '/');
}

admin_layout_open('Log (video + slide)', 'talks');
?>

<header class="page-head">
  <div>
    <div class="eyebrow">Edizione <?= e((string)$ed['year']) ?></div>
    <h1>Log — registrazioni &amp; slide</h1>
  </div>
  <?php if (!$editing && !$isNew): ?>
    <a href="?new=1" class="btn accent">+ Aggiungi talk</a>
  <?php endif; ?>
</header>

<p class="muted small" style="margin:-6px 0 20px;max-width:70ch;">
  Un box per ogni talk di cui è disponibile la registrazione e/o le slide. Compaiono nella pagina pubblica
  <a href="/log.html" target="_blank" rel="noopener" class="mono">log.html</a> in ordine cronologico
  (per giorno e ora). Data e ora servono solo all'ordinamento: se le lasci vuote il talk va in fondo.
</p>

<?= flash_render() ?>

<?php if ($editing || $isNew): $r = $editing ?? []; ?>
  <article class="card" style="margin-bottom:24px;">
    <header class="card-head">
      <h2><?= $editing ? 'Modifica talk' : 'Nuovo talk' ?></h2>
      <a href="/admin/talks.php" class="card-cta">annulla</a>
    </header>
    <form method="post" class="form-grid" enctype="multipart/form-data">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="<?= $editing ? 'update' : 'create' ?>">
      <?php if ($editing): ?><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><?php endif; ?>

      <label class="field field-full">
        <span class="field-label">Titolo <span class="muted">obbligatorio</span></span>
        <input type="text" name="title" value="<?= e($r['title'] ?? '') ?>" required maxlength="200">
      </label>

      <label class="field">
        <span class="field-label">Relatore/i</span>
        <input type="text" name="speaker" value="<?= e($r['speaker'] ?? '') ?>" maxlength="200" placeholder="Nome Cognome">
      </label>

      <label class="field">
        <span class="field-label">Giorno <span class="muted">solo per l'ordine</span></span>
        <input type="date" name="day_date" value="<?= e($r['day_date'] ?? '') ?>">
      </label>

      <label class="field">
        <span class="field-label">Ora <span class="muted">solo per l'ordine</span></span>
        <input type="time" name="start_time" value="<?= e(isset($r['start_time']) ? substr((string)$r['start_time'], 0, 5) : '') ?>">
      </label>

      <label class="field field-full">
        <span class="field-label">Link YouTube <span class="muted">registrazione del talk</span></span>
        <input type="url" name="youtube_url" value="<?= e($r['youtube_url'] ?? '') ?>" maxlength="255"
               placeholder="https://www.youtube.com/watch?v=...  ·  youtu.be/...  ·  youtube.com/live/...">
      </label>

      <div class="field field-full">
        <span class="field-label">Slide — file <span class="muted">PDF / PPT / PPTX / ODP / KEY / ZIP · max 150 MB</span></span>
        <?php if (talk_slides_is_internal($r['slides_url'] ?? null)): ?>
          <div style="display:flex;align-items:center;gap:18px;margin:6px 0 10px;flex-wrap:wrap;">
            <a href="<?= e($r['slides_url']) ?>" target="_blank" rel="noopener" class="mono small">📎 <?= e(basename((string)$r['slides_url'])) ?></a>
            <label class="field-check" style="margin:0;">
              <input type="checkbox" name="remove_slides" value="1">
              <span>Rimuovi il file attuale</span>
            </label>
          </div>
        <?php endif; ?>
        <input type="file" name="slides_file" accept=".pdf,.ppt,.pptx,.odp,.key,.zip,application/pdf">
        <?php if (talk_slides_is_internal($r['slides_url'] ?? null)): ?>
          <span class="muted small">Carica un nuovo file per sostituire quello attuale.</span>
        <?php endif; ?>
      </div>

      <label class="field field-full">
        <span class="field-label">Slide — link esterno <span class="muted">alternativa al file (es. Speaker Deck, Drive)</span></span>
        <input type="url" name="slides_url"
               value="<?= e(talk_slides_is_internal($r['slides_url'] ?? null) ? '' : ($r['slides_url'] ?? '')) ?>"
               maxlength="255" placeholder="https://...">
      </label>

      <label class="field field-full">
        <span class="field-label">Descrizione <span class="muted">opzionale — breve abstract</span></span>
        <textarea name="description" rows="3" maxlength="1000"><?= e($r['description'] ?? '') ?></textarea>
      </label>

      <div class="form-actions">
        <button type="submit" class="btn accent"><?= $editing ? 'Salva modifiche' : 'Aggiungi' ?></button>
        <a href="/admin/talks.php" class="btn ghost">Annulla</a>
      </div>
    </form>
  </article>
<?php endif; ?>

<?php if (empty($rows)): ?>
  <div class="empty">
    <p>Ancora nessun talk registrato per questa edizione.</p>
    <?php if (!$isNew): ?><p><a href="?new=1" class="btn accent">+ Aggiungine uno</a></p><?php endif; ?>
  </div>
<?php else: ?>
  <table class="data-table">
    <thead>
      <tr>
        <th style="width:120px;">Quando</th>
        <th>Titolo / relatore</th>
        <th style="width:60px;text-align:center;">Video</th>
        <th style="width:60px;text-align:center;">Slide</th>
        <th style="width:170px; text-align:right;">Azioni</th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($rows as $i => $r): ?>
        <tr>
          <td class="small mono">
            <?php if (!empty($r['day_date'])): ?><?= e((string)$r['day_date']) ?><?php endif; ?>
            <?php if (!empty($r['start_time'])): ?><br><?= e(substr((string)$r['start_time'], 0, 5)) ?><?php endif; ?>
            <?php if (empty($r['day_date']) && empty($r['start_time'])): ?><span class="muted">—</span><?php endif; ?>
          </td>
          <td>
            <strong><?= e($r['title']) ?></strong>
            <?php if (!empty($r['speaker'])): ?><br><span class="muted small"><?= e($r['speaker']) ?></span><?php endif; ?>
          </td>
          <td style="text-align:center;">
            <?php if (!empty($r['youtube_url'])): ?>
              <a href="<?= e($r['youtube_url']) ?>" target="_blank" rel="noopener" title="Apri su YouTube">▶</a>
            <?php else: ?><span class="muted">—</span><?php endif; ?>
          </td>
          <td style="text-align:center;">
            <?php if (!empty($r['slides_url'])): ?>
              <a href="<?= e($r['slides_url']) ?>" target="_blank" rel="noopener" title="Apri le slide">📎</a>
            <?php else: ?><span class="muted">—</span><?php endif; ?>
          </td>
          <td class="actions-cell">
            <form method="post" class="inline">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="move">
              <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
              <button type="submit" name="dir" value="up"   class="btn-icon" title="Su"  <?= $i === 0 ? 'disabled' : '' ?>>↑</button>
              <button type="submit" name="dir" value="down" class="btn-icon" title="Giù" <?= $i === count($rows) - 1 ? 'disabled' : '' ?>>↓</button>
            </form>
            <a href="?edit=<?= (int)$r['id'] ?>" class="btn-icon" title="Modifica">✎</a>
            <form method="post" class="inline" onsubmit="return confirm('Eliminare «<?= e(addslashes($r['title'])) ?>»?');">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="delete">
              <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
              <button type="submit" class="btn-icon danger" title="Elimina">×</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
<?php endif; ?>

<?php admin_layout_close();
