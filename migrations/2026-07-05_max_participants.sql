-- Tetto massimo partecipanti per edizione (staff e relatori compresi).
-- Alimenta il badge "posti disponibili" in home. 0 = nessun limite (badge nascosto).
-- Valore editabile da /admin/meta.php.
--
-- Da eseguire una sola volta su prod (phpMyAdmin) PRIMA di deployare il codice.

ALTER TABLE editions
  ADD COLUMN max_participants SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER registrations_open;

-- 2026: tetto a 200. Rimuovi/adatta se non vuoi impostarlo subito.
UPDATE editions SET max_participants = 200 WHERE is_current = 1;
