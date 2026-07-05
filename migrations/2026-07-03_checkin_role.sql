-- Ruolo "checkin": operatore che valida solo i check-in.
-- Accede unicamente a /admin/iscrizioni.php e può solo togglare il check-in:
-- non modifica anagrafica, categoria, token, non elimina né esporta.
-- Da eseguire una sola volta su prod (phpMyAdmin) PRIMA di deployare il codice.

ALTER TABLE admin_users
  MODIFY COLUMN role ENUM('admin','editor','checkin') NOT NULL DEFAULT 'editor';
