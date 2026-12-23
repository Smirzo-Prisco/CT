<?php
session_start();
header('Content-Type: application/json');

require_once(__DIR__ . '/../includes/required.php');
require_once(__DIR__ . '/../includes/custom_functions.inc.php');
$handleDBConnection = gdrcd_connect();

$op   = $_GET['op'] ?? '';
$data = json_decode(file_get_contents('php://input'), true) ?? [];

switch ($op) {

    // ── CHECK — il client chiede se c'è già una sessione attiva ──────────────
    case 'check':
        if (!empty($_SESSION['login'])) {
            echo json_encode([
                'success'    => true,
                'login'      => $_SESSION['login'],
                'mappa'      => $_SESSION['mappa']      ?? 1,
                'luogo'      => $_SESSION['luogo']      ?? -1,
                'admin'      => $_SESSION['admin']      ?? 0,
                'master'     => $_SESSION['master']     ?? 0,
                'moderatore' => $_SESSION['moderatore'] ?? 0,
            ]);
        } else {
            echo json_encode(['success' => false]);
        }
        break;

    // ── LOGIN ─────────────────────────────────────────────────────────────────
    // Login per email+password (account), non più per nome personaggio: un
    // account può avere più personaggi (vedi tabella account e
    // personaggio.id_account). Niente scelta esplicita del personaggio in
    // questa fase — si entra direttamente con quello usato più di recente,
    // lo switch verso gli altri avviene dopo (op=switch), su richiesta
    // esplicita dell'utente.
    case 'login':
        $emailIn = gdrcd_filter('get', $data['login']    ?? '');
        // Filtro la password con 'get' (= addslashes) identico a login.php
        $pass1   = gdrcd_filter('get', $data['password'] ?? '');

        // Blacklist
        $bl = gdrcd_query("SELECT ip FROM blacklist WHERE ip = '" . $_SERVER['REMOTE_ADDR'] . "' AND granted = 0", 'result');
        if (gdrcd_query($bl, 'num_rows') > 0) {
            gdrcd_query($bl, 'free');
            echo json_encode(['success' => false, 'message' => $MESSAGE['warning']['blacklisted'] ?? 'Accesso bloccato.']);
            exit;
        }
        gdrcd_query($bl, 'free');

        $emailIn = trim(strtolower($emailIn));

        $account = gdrcd_query("SELECT id, pass FROM account WHERE email = '" . gdrcd_filter('in', $emailIn) . "' LIMIT 1");

        if (empty($account) || !gdrcd_password_check($pass1, $account['pass'])) {
            // Utente inesistente o password sbagliata per uno esistente: stesso
            // codice ERRORELOGIN dei due casi sopra, ma qui nome_interessato è
            // l'email così come digitata (può anche non corrispondere a nessun
            // account reale) — troncata a 20 caratteri, limite della colonna.
            // L'IP nella descrizione è l'unico modo per riconoscere pattern
            // (stesso IP che prova email diverse, scanner automatici).
            try {
                $ip_tentativo   = gdrcd_filter('in', $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '');
                $nome_tentativo = gdrcd_filter('in', substr($emailIn !== '' ? $emailIn : '(vuoto)', 0, 20));
                gdrcd_query(
                    "INSERT INTO log (nome_interessato, autore, data_evento, codice_evento, descrizione_evento) VALUES ('$nome_tentativo', '$nome_tentativo', NOW(), " . ERRORELOGIN . ", 'Utente o password errati — IP $ip_tentativo')",
                    'query', true
                );
            } catch (\Exception $e) { /* non critico */ }

            echo json_encode(['success' => false, 'message' => 'Email o password non riconosciuti.']);
            exit;
        }

        // Personaggio di default: quello usato più di recente tra quelli
        // dell'account (i personaggi cancellati non vengono mai scelti).
        $pgDefault = gdrcd_query("SELECT nome FROM personaggio WHERE id_account = " . (int)$account['id'] . " AND permessi <> " . DELETED . " ORDER BY ora_entrata DESC LIMIT 1");
        if (empty($pgDefault)) {
            echo json_encode(['success' => false, 'message' => 'Nessun personaggio collegato a questo account.']);
            exit;
        }

        $esito = loginCharacterSession($pgDefault['nome']);
        if (!$esito['success']) {
            // isPgCancellato già escluso dalla query sopra: qui può arrivare solo
            // il caso esilio, loggato dentro loginCharacterSession() stessa? No —
            // loginCharacterSession non logga, lo facciamo qui per restare
            // allineati al comportamento precedente (tracciare il tentativo).
            try {
                gdrcd_query(
                    "INSERT INTO log (nome_interessato, autore, data_evento, codice_evento, descrizione_evento) VALUES ('" .
                    gdrcd_filter('in', $pgDefault['nome']) . "', '" . gdrcd_filter('in', $pgDefault['nome']) . "', NOW(), " . ERRORELOGIN . ", 'Tentativo di accesso bloccato: " . gdrcd_filter('in', $esito['message']) . "')",
                    'query', true
                );
            } catch (\Exception $e) { /* non critico */ }

            echo json_encode(['success' => false, 'message' => $esito['message']]);
            exit;
        }

        echo json_encode([
            'success'  => true,
            'login'    => $_SESSION['login'],
            'mappa'    => $_SESSION['mappa'],
            'luogo'    => $_SESSION['luogo'],
            'redirect' => $esito['redirect'],
        ]);

        // ── Operazioni non critiche: eseguite DOPO aver inviato la risposta ──
        // Se una di queste fallisce, il login è già completato lato client.
        $login_filtered = gdrcd_filter('in', $_SESSION['login']);

        // Stipendio automatico (se non già corrisposto oggi)
        try {
            if (isset($PARAMETERS['settings']['auto_salary']) && $PARAMETERS['settings']['auto_salary'] === 'ON') {
                $sal_row = gdrcd_query("SELECT ultimo_stipendio FROM personaggio WHERE nome = '$login_filtered' LIMIT 1", 'query', true);
                if (!empty($sal_row) && $sal_row['ultimo_stipendio'] != date('Y-m-d')) {
                    $q_stip = gdrcd_query("SELECT COALESCE(SUM(s.stipendio), 0) AS totale FROM (
                        SELECT ruolo_mestiere.stipendio FROM clgpersonaggiomestiere
                        LEFT JOIN ruolo_mestiere ON clgpersonaggiomestiere.id_ruolo = ruolo_mestiere.id_ruolo
                        WHERE clgpersonaggiomestiere.personaggio = '$login_filtered'
                        UNION ALL
                        SELECT ruolo_mestiere.stipendio FROM clgpersonaggiolavoro
                        LEFT JOIN ruolo_mestiere ON clgpersonaggiolavoro.id_ruolo = ruolo_mestiere.id_ruolo
                        WHERE clgpersonaggiolavoro.personaggio = '$login_filtered'
                    ) AS s", 'query', true);
                    gdrcd_query("UPDATE personaggio SET banca = banca + " . (int)($q_stip['totale'] ?? 0) . ", ultimo_stipendio = NOW() WHERE nome = '$login_filtered'", 'query', true);
                }
            }
        } catch (\Exception $e) { /* non critico */ }

        // Tracciamento IP + dispositivo: log_entrate + rilevamento doppi account
        try {
            $ip_raw  = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'];
            $IP      = gdrcd_filter('in', $ip_raw);
            $Host    = gdrcd_filter('in', gethostbyaddr($ip_raw));
            $Browser = gdrcd_filter('in', $_SERVER['HTTP_USER_AGENT'] ?? '');

            // Cookie di lunga durata (1 anno) con un ID casuale non legato al nome del
            // personaggio: a differenza del vecchio cookie 'lastlogin' (sovrascritto ad
            // ogni login, ricordava solo l'ultimo personaggio) sopravvive ai cambi di
            // rete/IP e, tramite log_dispositivi, risale a TUTTI i personaggi mai
            // passati da questo browser, non solo l'ultimo.
            $deviceId = $_COOKIE['device_id'] ?? bin2hex(random_bytes(16));
            setcookie('device_id', $deviceId, [
                'expires'  => time() + 86400 * 365,
                'path'     => '/',
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
            $deviceIdF = gdrcd_filter('in', $deviceId);

            // Due segnali indipendenti (IP e dispositivo), controllati ed eventualmente
            // loggati ENTRAMBI: un match sull'uno non deve più nascondere l'altro come
            // succedeva con il vecchio elseif. Query a riga singola (niente COUNT senza
            // GROUP BY): la precedente pescava un Nome arbitrario quando dallo stesso IP
            // erano passati più personaggi diversi, ORDER BY/LIMIT non avevano alcun
            // effetto perché applicati dopo che l'aggregazione aveva già collassato il
            // risultato in un'unica riga.
            //
            // Esclude i personaggi dello stesso account (LEFT JOIN, non INNER: un
            // personaggio nel frattempo cancellato non ha più riga in personaggio,
            // e deve restare visibile qui come prima — vedi stesso ragionamento in
            // api_iscrizione.php). Lo switch personaggio è ora il modo previsto per
            // usare più personaggi dallo stesso account, non più un segnale di doppio.
            $idAccountCorrente = (int)($_SESSION['id_account'] ?? 0);
            $altroPerIp = gdrcd_query("SELECT le.Nome FROM log_entrate le
                LEFT JOIN personaggio p ON p.nome = le.Nome
                WHERE le.IP = '$IP' AND le.Nome != '$login_filtered'
                AND (p.id_account IS NULL OR p.id_account != $idAccountCorrente)
                ORDER BY le.DataEvento DESC LIMIT 1", 'query', true);
            $altroPerDispositivo = gdrcd_query("SELECT ld.Nome FROM log_dispositivi ld
                LEFT JOIN personaggio p ON p.nome = ld.Nome
                WHERE ld.device_id = '$deviceIdF' AND ld.Nome != '$login_filtered'
                AND (p.id_account IS NULL OR p.id_account != $idAccountCorrente)
                ORDER BY ld.DataEvento DESC LIMIT 1", 'query', true);

            // Funzioni inline per evitare die() nei log_doppi
            $log_doppio_esiste = function(string $n1, string $n2, string $ip, string $metodo): int|false {
                $n1f = gdrcd_filter('in', $n1);
                $n2f = gdrcd_filter('in', $n2);
                $mf  = gdrcd_filter('in', $metodo);
                $r   = gdrcd_query("SELECT id FROM log_doppi WHERE ((Nome='$n1f' AND Doppio='$n2f') OR (Nome='$n2f' AND Doppio='$n1f')) AND IP='" . gdrcd_filter('in', $ip) . "' AND Metodo='$mf' LIMIT 1", 'result', true);
                $row = gdrcd_query($r, 'fetch');
                gdrcd_query($r, 'free');
                return $row ? (int)$row['id'] : false;
            };

            $logga_doppio = function(string $pg1, string $pg2, string $ip, string $host, string $browser, string $metodo) use ($log_doppio_esiste): void {
                $id = $log_doppio_esiste($pg1, $pg2, $ip, $metodo);
                if ($id !== false) {
                    gdrcd_query("UPDATE log_doppi SET DataEvento = NOW() WHERE id = $id", 'query', true);
                } else {
                    gdrcd_query("INSERT INTO log_doppi (Nome, Doppio, IP, Host, Browser, DataEvento, Metodo) VALUES ('" . gdrcd_filter('in', $pg1) . "','" . gdrcd_filter('in', $pg2) . "','$ip','$host','$browser', NOW(), '" . gdrcd_filter('in', $metodo) . "')", 'query', true);
                }
            };

            if (!empty($altroPerIp['Nome'])) {
                $logga_doppio($_SESSION['login'], $altroPerIp['Nome'], $IP, $Host, $Browser, 'ip');
            }
            if (!empty($altroPerDispositivo['Nome'])) {
                $logga_doppio($_SESSION['login'], $altroPerDispositivo['Nome'], $IP, $Host, $Browser, 'dispositivo');
            }

            // Registra questo dispositivo per questo personaggio (upsert: se la coppia
            // esiste già aggiorna solo la data dell'ultimo utilizzo).
            gdrcd_query("INSERT INTO log_dispositivi (device_id, Nome, DataEvento) VALUES ('$deviceIdF', '$login_filtered', NOW())
                         ON DUPLICATE KEY UPDATE DataEvento = NOW()", 'query', true);

            // Ogni login viene registrato, senza deduplica per finestra di 24h/IP ripetuto
            // (rimossa su richiesta esplicita: l'elenco accessi deve riflettere ogni accesso
            // reale, non solo il primo di giornata da un dato IP).
            gdrcd_query("INSERT INTO log_entrate (Nome, DataEvento, IP, Host) VALUES ('$login_filtered', NOW(), '$IP', '$Host')", 'query', true);
        } catch (\Exception $e) { /* non critico */ }

        // Reset back_chat se passate 24h o se è cambiata mattina (soglia ore 6)
        try {
            $backing      = gdrcd_query("SELECT last_date_back FROM personaggio WHERE nome = '$login_filtered' LIMIT 1", 'query', true);
            $now_ts       = time();
            $this_morning = strtotime('today 6:00');
            $last_action  = strtotime($backing['last_date_back'] ?? '');
            if ($now_ts - $last_action >= 86400 || ($last_action < $this_morning && $now_ts >= $this_morning)) {
                gdrcd_query("UPDATE personaggio SET back_chat = 0 WHERE nome = '$login_filtered'", 'query', true);
            }
        } catch (\Exception $e) { /* non critico */ }

        break;

    // ── CHARACTERS — elenco dei personaggi del proprio account (per lo switcher) ──
    case 'characters':
        if (empty($_SESSION['login'])) {
            http_response_code(401);
            echo json_encode(['success' => false, 'message' => 'Non autenticato']);
            exit;
        }

        $elenco = getPersonaggiAccount($_SESSION['login'], true);
        $characters = array_map(function($p) {
            $corrente = ($p['nome'] === $_SESSION['login']);
            return [
                'nome'         => $p['nome'],
                'url_img_chat' => $p['url_img_chat'],
                'corrente'     => $corrente,
                // Mai calcolata per il personaggio corrente: le sue notifiche
                // sono gia' i 4 badge separati dell'HUD (messaggi/chatoff/
                // forum/giocate), questo flag serve solo per segnalare un
                // fratello diverso da quello attivo.
                'hasNotification' => $corrente ? false : getPersonaggioHaNotifiche($p['nome']),
            ];
        }, $elenco);

        echo json_encode(['success' => true, 'characters' => $characters]);
        break;

    // ── SWITCH — cambia il personaggio attivo nella sessione corrente ─────────
    case 'switch':
        if (empty($_SESSION['login'])) {
            http_response_code(401);
            echo json_encode(['success' => false, 'message' => 'Non autenticato']);
            exit;
        }

        $target = gdrcd_capital_letter(gdrcd_filter('in', trim($data['nome'] ?? '')));
        if ($target === '') {
            echo json_encode(['success' => false, 'message' => 'Personaggio non specificato']);
            exit;
        }

        // Risolto sempre da DB, mai dalla sola sessione: $_SESSION['id_account']
        // non esiste per chi ha fatto login prima di questa feature (sessione
        // già aperta, mai ripopolata), e sarebbe altrimenti bloccato qui con un
        // 401 silenzioso lato client.
        $id_account_sessione = getAccountId($_SESSION['login']);
        $check = gdrcd_query("SELECT id_account FROM personaggio WHERE nome = '" . gdrcd_filter('in', $target) . "' LIMIT 1");
        if ($id_account_sessione === null || empty($check) || (int)$check['id_account'] !== $id_account_sessione) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Personaggio non associato al tuo account']);
            exit;
        }

        // Chiude la presenza del personaggio che si sta lasciando — stessa
        // operazione del logout, ma senza distruggere la sessione.
        if ($target !== $_SESSION['login']) {
            gdrcd_query("UPDATE personaggio SET ora_uscita = NOW() WHERE nome = '" . gdrcd_filter('in', $_SESSION['login']) . "'");
            notifySocketServer('users:update', 'loc:' . (int)$_SESSION['luogo']);
            notifySocketServer('presenti:update', 'global');
        }

        $esito = loginCharacterSession($target);
        if (!$esito['success']) {
            echo json_encode(['success' => false, 'message' => $esito['message']]);
            exit;
        }

        echo json_encode([
            'success'  => true,
            'login'    => $_SESSION['login'],
            'mappa'    => $_SESSION['mappa'],
            'luogo'    => $_SESSION['luogo'],
            'redirect' => $esito['redirect'],
        ]);
        break;

    // ── LOGOUT ────────────────────────────────────────────────────────────────
    case 'logout':
        if (!empty($_SESSION['login'])) {
            gdrcd_query("UPDATE personaggio SET ora_uscita = NOW() WHERE nome='" . gdrcd_filter('in', $_SESSION['login']) . "'");
            notifySocketServer('users:update', 'loc:' . (int)$_SESSION['luogo']);
            notifySocketServer('presenti:update', 'global');
        }
        session_unset();
        session_destroy();
        echo json_encode(['success' => true]);
        break;

    default:
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Operazione non valida']);
}
