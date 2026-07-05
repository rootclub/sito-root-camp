<?php
declare(strict_types=1);

// =====================================================================
// Categorie di partecipante e dotazioni al check-in.
//
// Una categoria (comune/staff/relatore/sponsor/ospite...) definisce, per
// edizione, cosa l'operatore consegna a chi entra. Gli iscritti senza
// categoria (category_id = NULL) sono trattati come la categoria di
// default (is_default=1, tipicamente "comune").
//
// Usato da: admin/staff.php (CRUD + assegnazione), admin/iscrizioni.php
// (badge + checklist check-in).
// =====================================================================

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/response.php';
require_once __DIR__ . '/tshirt.php';

const ATTENDEE_PAY_MODES = ['offerta', 'gratis'];
const ATTENDEE_TSHIRT    = ['no', 'omaggio', 'offerta'];

// Ingresso a offerta libera: non esiste un prezzo del biglietto. Per stimare
// l'incasso in dashboard ipotizziamo un'offerta media per gli iscritti
// "comuni" (categorie con pay_mode='offerta'). Chi è 'gratis' (staff,
// relatori, sponsor, ospiti) non concorre alla stima.
// Il valore effettivo è per-edizione (editions.offerta_media_eur, editabile da
// meta.php); questa costante è il fallback se la colonna manca/è NULL.
const OFFERTA_MEDIA_EUR = 5;

// Categorie di default: seminate su una nuova edizione priva di categorie.
// Mirror di seed-2026.sql / migrations/2026-07-03_attendee_categories.sql.
const ATTENDEE_DEFAULTS = [
    ['slug'=>'comune',   'label'=>'Comune',   'color'=>'#6b7280', 'pay_mode'=>'offerta', 'perk_tshirt'=>'offerta', 'perk_wristband'=>1, 'perk_sticker'=>1, 'meal_tokens'=>0, 'note'=>null,                                                    'is_default'=>1, 'sort'=>10],
    ['slug'=>'staff',    'label'=>'Staff',    'color'=>'#2b6cb0', 'pay_mode'=>'gratis',  'perk_tshirt'=>'omaggio', 'perk_wristband'=>1, 'perk_sticker'=>1, 'meal_tokens'=>1, 'note'=>'Maglietta solo se supera le ore di servizio concordate', 'is_default'=>0, 'sort'=>20],
    ['slug'=>'relatore', 'label'=>'Relatore', 'color'=>'#7c3aed', 'pay_mode'=>'gratis',  'perk_tshirt'=>'omaggio', 'perk_wristband'=>1, 'perk_sticker'=>1, 'meal_tokens'=>1, 'note'=>null,                                                    'is_default'=>0, 'sort'=>30],
    ['slug'=>'sponsor',  'label'=>'Sponsor',  'color'=>'#b45309', 'pay_mode'=>'gratis',  'perk_tshirt'=>'omaggio', 'perk_wristband'=>1, 'perk_sticker'=>1, 'meal_tokens'=>0, 'note'=>'Dotazioni da concordare',                                'is_default'=>0, 'sort'=>40],
    ['slug'=>'ospite',   'label'=>'Ospite',   'color'=>'#059669', 'pay_mode'=>'gratis',  'perk_tshirt'=>'no',      'perk_wristband'=>1, 'perk_sticker'=>1, 'meal_tokens'=>0, 'note'=>'Ingresso senza donazione',                             'is_default'=>0, 'sort'=>50],
];

/** Tutte le categorie di un'edizione, ordinate per sort. */
function attendee_categories(int $edId): array
{
    $stmt = db()->prepare('SELECT * FROM attendee_categories WHERE edition_id = ? ORDER BY sort, id');
    $stmt->execute([$edId]);
    return $stmt->fetchAll();
}

/** Mappa id => categoria per lookup rapido. */
function attendee_categories_by_id(int $edId): array
{
    $map = [];
    foreach (attendee_categories($edId) as $c) {
        $map[(int)$c['id']] = $c;
    }
    return $map;
}

/** La categoria di default (is_default=1); fallback alla prima; null se nessuna. */
function attendee_default_category(array $cats): ?array
{
    foreach ($cats as $c) {
        if (!empty($c['is_default'])) return $c;
    }
    return $cats[0] ?? null;
}

/**
 * Semina le categorie di default se l'edizione non ne ha ancora.
 * Restituisce il numero di categorie inserite (0 se già presenti).
 */
function attendee_seed_defaults(int $edId): int
{
    $stmt = db()->prepare('SELECT COUNT(*) FROM attendee_categories WHERE edition_id = ?');
    $stmt->execute([$edId]);
    if ((int)$stmt->fetchColumn() > 0) return 0;

    $ins = db()->prepare(
        'INSERT INTO attendee_categories
           (edition_id, slug, label, color, pay_mode, perk_tshirt, perk_wristband, perk_sticker, meal_tokens, note, is_default, sort)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    foreach (ATTENDEE_DEFAULTS as $d) {
        $ins->execute([
            $edId, $d['slug'], $d['label'], $d['color'], $d['pay_mode'], $d['perk_tshirt'],
            $d['perk_wristband'], $d['perk_sticker'], $d['meal_tokens'], $d['note'], $d['is_default'], $d['sort'],
        ]);
    }
    return count(ATTENDEE_DEFAULTS);
}

/**
 * Risolve la categoria effettiva di un iscritto: quella indicata da
 * category_id, altrimenti la categoria di default. Può restituire null se
 * l'edizione non ha categorie configurate.
 */
function attendee_resolve(?int $categoryId, array $catsById, ?array $default): ?array
{
    if ($categoryId !== null && isset($catsById[$categoryId])) {
        return $catsById[$categoryId];
    }
    return $default;
}

/**
 * Checklist "da consegnare al check-in" derivata dalla categoria e dalla
 * taglia maglietta eventualmente scelta nel form pubblico.
 * Restituisce ['pay' => 'offerta'|'gratis', 'items' => string[]].
 */
function attendee_perks(?array $cat, ?string $tshirtSize): array
{
    if ($cat === null) {
        return ['pay' => 'offerta', 'items' => ['Braccialetto lasciapassare', 'Adesivo']];
    }

    $items = [];
    if (!empty($cat['perk_wristband'])) $items[] = 'Braccialetto lasciapassare';
    if (!empty($cat['perk_sticker']))   $items[] = 'Adesivo';

    $size  = tshirt_size_label($tshirtSize);
    $tshirt = (string)($cat['perk_tshirt'] ?? 'no');
    if ($tshirt === 'omaggio') {
        $items[] = 'Maglietta OMAGGIO' . ($size !== '' ? " · taglia $size" : ' · taglia da chiedere');
    } elseif ($tshirt === 'offerta' && $size !== '') {
        // La compra a offerta libera: mostrata solo se ne ha scelta una nel form.
        $items[] = "Maglietta a offerta libera · taglia $size";
    }

    $tokens = (int)($cat['meal_tokens'] ?? 0);
    if ($tokens > 0) {
        $items[] = $tokens . ' gettone' . ($tokens > 1 ? 'i' : '') . ' pasto';
    }

    return ['pay' => (string)($cat['pay_mode'] ?? 'offerta'), 'items' => $items];
}

/** Etichetta leggibile del pay_mode. */
function attendee_pay_label(string $payMode): string
{
    return $payMode === 'gratis' ? 'Ingresso gratuito' : 'Offerta libera';
}

/** Badge HTML colorato per una categoria (o "Comune" se null). */
function attendee_badge(?array $cat): string
{
    $label = $cat['label'] ?? 'Comune';
    $color = $cat['color'] ?? '#6b7280';
    // Sanitize del colore: solo #hex.
    if (!preg_match('/^#[0-9a-fA-F]{6}$/', (string)$color)) $color = '#6b7280';
    return '<span class="cat-badge" style="background:' . e($color) . ';">' . e($label) . '</span>';
}
