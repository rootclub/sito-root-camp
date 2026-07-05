-- Categorie di partecipante e dotazioni al check-in.
-- Da eseguire una sola volta su prod (phpMyAdmin) PRIMA di deployare il codice.
--
-- 1) crea attendee_categories (per edizione, editabile da /admin/staff.php)
-- 2) aggiunge iscrizioni.category_id (NULL = categoria di default "comune")
-- 3) semina le 5 categorie di default su OGNI edizione esistente

-- ------------------------------------------------------------
-- 1) Tabella categorie
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS attendee_categories (
  id             INT UNSIGNED      NOT NULL AUTO_INCREMENT,
  edition_id     INT UNSIGNED      NOT NULL,
  slug           VARCHAR(40)       NOT NULL,
  label          VARCHAR(60)       NOT NULL,
  color          VARCHAR(7)        NOT NULL DEFAULT '#6b7280',
  pay_mode       ENUM('offerta','gratis')       NOT NULL DEFAULT 'offerta',
  perk_tshirt    ENUM('no','omaggio','offerta') NOT NULL DEFAULT 'offerta',
  perk_wristband TINYINT(1)        NOT NULL DEFAULT 1,
  perk_sticker   TINYINT(1)        NOT NULL DEFAULT 1,
  meal_tokens    TINYINT UNSIGNED  NOT NULL DEFAULT 0,
  note           VARCHAR(160)      DEFAULT NULL,
  is_default     TINYINT(1)        NOT NULL DEFAULT 0,
  sort           SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  UNIQUE KEY uniq_edition_slug (edition_id, slug),
  KEY idx_edition (edition_id, sort),
  CONSTRAINT fk_attcat_edition FOREIGN KEY (edition_id) REFERENCES editions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- 2) Colonna su iscrizioni
-- ------------------------------------------------------------
ALTER TABLE iscrizioni
  ADD COLUMN category_id INT UNSIGNED DEFAULT NULL AFTER edition_id,
  ADD KEY idx_category (category_id),
  ADD CONSTRAINT fk_iscr_category FOREIGN KEY (category_id)
      REFERENCES attendee_categories(id) ON DELETE SET NULL;

-- ------------------------------------------------------------
-- 3) Seed default per ogni edizione esistente
--    (uniq_edition_slug rende sicuro un secondo lancio: fallirebbe sui duplicati)
-- ------------------------------------------------------------
INSERT INTO attendee_categories
  (edition_id, slug, label, color, pay_mode, perk_tshirt, perk_wristband, perk_sticker, meal_tokens, note, is_default, sort)
SELECT e.id, d.slug, d.label, d.color, d.pay_mode, d.perk_tshirt, d.perk_wristband, d.perk_sticker, d.meal_tokens, d.note, d.is_default, d.sort
FROM editions e
CROSS JOIN (
  SELECT 'comune'   AS slug, 'Comune'   AS label, '#6b7280' AS color, 'offerta' AS pay_mode, 'offerta' AS perk_tshirt, 1 AS perk_wristband, 1 AS perk_sticker, 0 AS meal_tokens, NULL AS note, 1 AS is_default, 10 AS sort
  UNION ALL SELECT 'staff',    'Staff',    '#2b6cb0', 'gratis', 'omaggio', 1, 1, 1, 'Maglietta solo se supera le ore di servizio concordate', 0, 20
  UNION ALL SELECT 'relatore', 'Relatore', '#7c3aed', 'gratis', 'omaggio', 1, 1, 1, NULL, 0, 30
  UNION ALL SELECT 'sponsor',  'Sponsor',  '#b45309', 'gratis', 'omaggio', 1, 1, 0, 'Dotazioni da concordare', 0, 40
  UNION ALL SELECT 'ospite',   'Ospite',   '#059669', 'gratis', 'no',      1, 1, 0, 'Ingresso senza donazione', 0, 50
) d;
