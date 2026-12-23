-- Introduce un livello "account" (email+password) sopra il personaggio, per
-- permettere a un utente di possedere più personaggi e passare dall'uno
-- all'altro con uno switch rapido, senza re-inserire le credenziali ogni
-- volta — invece del modello attuale "personaggio = account" (un solo
-- login possibile, un solo personaggio per email).
--
-- Migrazione pulita: ogni personaggio esistente ha già un'email univoca
-- (vincolo applicato finora in api_iscrizione.php), quindi ogni email
-- diventa il proprio account con un solo personaggio collegato — nessuna
-- ambiguità, nessun utente coinvolto in un merge imprevisto. Se per qualche
-- riga storica l'email risultasse duplicata, i personaggi coinvolti
-- finiscono comunque sotto lo stesso account: è il comportamento corretto
-- per il nuovo modello, non un effetto collaterale da correggere.
-- NO_ZERO_DATE nello sql_mode globale fa fallire l'ALTER TABLE su personaggio
-- qui sotto con "Invalid default value for 'start_date'" — colonna
-- preesistente (DEFAULT '0000-00-00 00:00:00') non toccata da questa
-- migration, ma rivalidata da MySQL ad ogni ALTER sulla stessa tabella.
-- Rilassato solo per questa sessione, non per il server.
SET SESSION sql_mode = '';

CREATE TABLE account (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    email VARCHAR(255) NOT NULL,
    pass VARCHAR(255) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_account_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE personaggio ADD COLUMN id_account INT UNSIGNED NULL AFTER email;
ALTER TABLE personaggio ADD INDEX idx_personaggio_id_account (id_account);

-- Un account per ogni email distinta già presente in personaggio (righe con
-- email vuota/NULL — PNG, record anomali — restano fuori: niente account,
-- niente login, comportamento invariato per loro).
INSERT INTO account (email, pass, created_at)
SELECT email, MIN(pass), MIN(COALESCE(data_iscrizione, NOW()))
FROM personaggio
WHERE email IS NOT NULL AND email != ''
GROUP BY email;

UPDATE personaggio p
JOIN account a ON a.email = p.email
SET p.id_account = a.id;

-- NB: la tabella privilegi NON viene toccata da questa migrazione — resta
-- indicizzata per nome come prima. Il ruolo staff "per account" richiesto
-- (vedi gestione_nomine.inc.php) è realizzato propagando ogni scrittura su
-- privilegi a tutti i personaggi dello stesso account via
-- syncPrivilegiAccount() in custom_functions.inc.php, invece di riscrivere
-- le ~17 query sparse nel codice che leggono quella tabella per nome.
