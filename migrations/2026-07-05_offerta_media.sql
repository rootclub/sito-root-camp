-- Offerta media stimata per la stima incasso in dashboard.
-- Ingresso a offerta libera: non c'è un prezzo del biglietto; per stimare
-- l'incasso ipotizziamo un'offerta media a testa per gli iscritti "comuni"
-- (categorie con pay_mode='offerta'). Valore editabile da /admin/meta.php.
--
-- Da eseguire una sola volta su prod (phpMyAdmin) PRIMA di deployare il codice.

ALTER TABLE editions
  ADD COLUMN offerta_media_eur SMALLINT UNSIGNED NOT NULL DEFAULT 5 AFTER card_price_eur;
