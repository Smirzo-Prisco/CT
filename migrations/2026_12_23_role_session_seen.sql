-- Traccia, per personaggio e giocata, l'ultimo momento in cui quel
-- personaggio ha "visto" la giocata (login/switch verso di lui — vedi
-- segnaGiocateVisteDaLogin() in custom_functions.inc.php). Usata da
-- getPersonaggioHaGiocataInAttesa() per decidere se mostrare il pallino
-- rosso sullo switcher personaggi quando un fratello dell'account ha una
-- giocata aperta con una risposta non ancora vista, arrivata dopo l'ultima
-- azione inviata da quel personaggio.
--
-- Stesso sql_mode relax della migration account_multipersonaggio: non
-- necessario qui (nessun ALTER su tabelle esistenti), ma innocuo da
-- ripetere per sicurezza se la migration viene incollata insieme ad altre.
SET SESSION sql_mode = '';

CREATE TABLE role_session_seen (
    id_role INT NOT NULL,
    pg_name VARCHAR(255) NOT NULL,
    last_seen_at DATETIME NOT NULL,
    PRIMARY KEY (id_role, pg_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
