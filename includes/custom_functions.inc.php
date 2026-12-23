<?php
// error_reporting(E_ALL);
// ini_set('display_errors', 1);

/**
 * Invia un'email HTML via Brevo API HTTP (porta 443).
 * Usato al posto di SMTP perché Hetzner blocca le porte 25/465/587 in uscita.
 * Richiede $PARAMETERS['smtp']['api_key'] in config.inc.php (fuori da git).
 *
 * @param string $to      Indirizzo destinatario
 * @param string $subject Oggetto
 * @param string $message Corpo HTML
 * @return bool           true se Brevo ha accettato il messaggio (HTTP 201)
 */
function send_mail(string $to, string $subject, string $message) : bool {
    $cfg = $GLOBALS['PARAMETERS']['smtp'] ?? null;
    if (!$cfg || empty($cfg['api_key'])) {
        error_log('[send_mail] api_key Brevo non configurata in config.inc.php');
        return false;
    }

    $from     = isset($cfg['from']) ? $cfg['from'] : $cfg['user'];
    $fromname = isset($cfg['fromname']) ? $cfg['fromname'] : 'Crystal Tokyo';

    $payload = json_encode([
        'sender'      => ['name' => $fromname, 'email' => $from],
        'to'          => [['email' => $to]],
        'subject'     => $subject,
        'htmlContent' => $message,
    ]);

    $ch = curl_init('https://api.brevo.com/v3/smtp/email');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_HTTPHEADER     => [
            'accept: application/json',
            'api-key: ' . $cfg['api_key'],
            'content-type: application/json',
        ],
        CURLOPT_TIMEOUT        => 15,
    ]);

    $response = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    curl_close($ch);

    if ($curlErr) { error_log("[send_mail] curl error: $curlErr"); return false; }
    if ($httpCode !== 201) { error_log("[send_mail] Brevo API HTTP $httpCode: $response"); return false; }

    return true;
}

/**
 * Offset (in anni) fra l'anno reale e l'anno dell'ambientazione, letto da
 * $PARAMETERS['date']['offset'] in config.inc.php. Unico punto da cui va letto
 * questo valore: prima era duplicato come "+1053 years" hardcoded in api_map.php
 * e mai sincronizzato col parametro di config previsto per questo scopo.
 *
 * @return int
 */
function getAnnoOffset() : int {
    return (int)($GLOBALS['PARAMETERS']['date']['offset'] ?? 0);
}

/**
 * Anno dell'ambientazione "oggi" (anno reale + offset). Per ottenere l'anno di
 * un anno reale diverso da quello corrente (es. la vista mese del calendario),
 * sommare getAnnoOffset() direttamente a quell'anno invece di usare questa.
 *
 * @return int
 */
function getAnnoGioco() : int {
    return (int)date('Y') + getAnnoOffset();
}

function generateLinks($current_page, $total_pages, $url = "?") {
    $links = '';

    if($total_pages <= 1) return $links;

    // Link Prima e Precedente
    if($current_page > 1) {
        $links .= '<a href="' . $url . '&offset=1">Prima</a>';
        $links .= '<a href="' . $url . '&offset=' . ($current_page - 1) . '">Prec</a>';
    }

    // Numeri di pagina
    $start = max(1, $current_page - 2);
    $end = min($total_pages, $current_page + 2);

    for($i = $start; $i <= $end; $i++) {
        $active = $i == $current_page ? ' class="active"' : '';
        $links .= '<a href="' . $url . '&offset=' . $i . '"' . $active . '>' . $i . '</a>';
    }

    // Link Successiva e Ultima
    if($current_page < $total_pages) {
        $links .= '<a href="' . $url . '&offset=' . ($current_page + 1) . '">Succ</a>';
        $links .= '<a href="' . $url . '&offset=' . $total_pages . '">Ultima</a>';
    }

    return '<div class="pagination">' . $links . '</div>';
}

function hasPermesso(array $permessi_utente, array $permessi_richiesti) {
    foreach ($permessi_richiesti as $p) {
        if (!empty($permessi_utente[$p]) && $permessi_utente[$p] == 1) return true;
    }
    return false;
}

// Manda sms interni alla land
// On e off game usano conversazioni separate tra la stessa coppia di utenti.
// $notifyNewDm: accoda una notifica email (evento nuovo_dm, Fase E) solo per
// i DM realmente scambiati fra due giocatori — mai per i mittenti di sistema
// (Notifiche, Staff, System, Segnalazione, bot...), altrimenti un DM di
// sistema finirebbe per generare un'email "hai un nuovo messaggio" ricorsiva.
// Va passato true esplicitamente dai soli punti dove $from e' un personaggio
// reale che sta scrivendo a un altro giocatore (vedi api_messages.php).
function send_sms($from, $to, $title, $text, $ongame = 0, $notifyNewDm = false) {
    $from_safe  = gdrcd_filter('in', $from);
    $to_safe    = gdrcd_filter('in', $to);
    $ongame_int = $ongame ? 1 : 0;

    // Cerca una conversazione PURA con questo tipo ongame tra questa coppia.
    // NOT EXISTS esclude le conversazioni miste (legacy) che contengono anche
    // messaggi dell'altro tipo — quelle non vanno riutilizzate.
    $exists = gdrcd_query(
        "SELECT DISTINCT s.id_conversazione FROM sms s
         WHERE ((s.mittente_nome = '$from_safe' AND s.destinatario_nome = '$to_safe')
             OR (s.mittente_nome = '$to_safe'   AND s.destinatario_nome = '$from_safe'))
           AND s.ongame = $ongame_int
           AND NOT EXISTS (
             SELECT 1 FROM sms s2
             WHERE s2.id_conversazione = s.id_conversazione
               AND s2.ongame != $ongame_int
           )
         LIMIT 1",
        'result'
    );

    if (gdrcd_query($exists, 'num_rows') > 0) {
        $id_conversazione = gdrcd_query($exists, 'fetch')['id_conversazione'];

        gdrcd_query("INSERT INTO sms (mittente_nome, destinatario_nome, testo, id_conversazione, tipo_messaggio, ongame, ora_spedizione)
                    VALUES ('$from_safe', '$to_safe', '$text', $id_conversazione, 'individuale', $ongame_int, NOW())");
        // Catturato subito dopo l'INSERT in sms: LAST_INSERT_ID() e' per
        // sessione, non per tabella — gli INSERT successivi su
        // conversazioni_individuali qui sotto lo sovrascriverebbero.
        $sms_id = (int)gdrcd_query('SELECT LAST_INSERT_ID() AS id')['id'];

        // Garantisce che entrambi abbiano la riga (può mancare in conversazioni pre-fix)
        $chkFrom = gdrcd_query("SELECT COUNT(*) AS n FROM conversazioni_individuali WHERE id_conversazione = $id_conversazione AND utente_nome = '$from_safe'");
        if ($chkFrom['n'] == 0) gdrcd_query("INSERT INTO conversazioni_individuali (id_conversazione, utente_nome, lettura) VALUES ($id_conversazione, '$from_safe', 1)");

        $chkTo = gdrcd_query("SELECT COUNT(*) AS n FROM conversazioni_individuali WHERE id_conversazione = $id_conversazione AND utente_nome = '$to_safe'");
        if ($chkTo['n'] == 0) gdrcd_query("INSERT INTO conversazioni_individuali (id_conversazione, utente_nome, lettura) VALUES ($id_conversazione, '$to_safe', 0)");

        // Solo il destinatario vede il nuovo messaggio come non letto
        gdrcd_query("UPDATE conversazioni_individuali SET lettura = 0 WHERE id_conversazione = $id_conversazione AND utente_nome = '$to_safe'");
    } else {
        $new_id = (gdrcd_query(gdrcd_query("SELECT MAX(id_conversazione) as max_id FROM sms", 'result'), 'fetch')['max_id'] + 1);

        gdrcd_query("INSERT INTO sms (mittente_nome, destinatario_nome, testo, id_conversazione, tipo_messaggio, ongame, ora_spedizione)
                    VALUES ('$from_safe', '$to_safe', '$text', $new_id, 'individuale', $ongame_int, NOW())");
        $sms_id = (int)gdrcd_query('SELECT LAST_INSERT_ID() AS id')['id'];

        // Riga per entrambi: destinatario non letto, mittente già letto
        gdrcd_query("INSERT INTO conversazioni_individuali (id_conversazione, utente_nome, lettura) VALUES ($new_id, '$to_safe',   0)");
        gdrcd_query("INSERT INTO conversazioni_individuali (id_conversazione, utente_nome, lettura) VALUES ($new_id, '$from_safe', 1)");
    }

    notifySocketServer('dm:update', 'dm:' . $to);
    // In piu' della room 'dm:$to' sopra (che raggiunge $to solo se $to e'
    // ATTIVO in questo momento): se $to ha un fratello attivo sullo stesso
    // account, questo lo avvisa comunque per il pallino "cambia personaggio".
    notifyAccountUpdate($to_safe);

    if ($notifyNewDm) {
        queueNewDmEmailNotification($to_safe, $sms_id);
        queueNewDmPopupNotification($to_safe, $from_safe);
    }
}

// Notifiche "Popup": avviso live via socket sulla room personale dm:<nome>
// (stessa room gia' usata per DM/combattimento in tempo reale, vedi
// nodeserver/server.js) — fire-and-forget, nessuna coda ne' persistenza: se il
// pg non e' online in quel momento il popup semplicemente non arriva,
// esattamente come un avviso dal vivo (a differenza di dm/email, che restano
// in coda finche' non vengono consegnati). Helper condiviso da tutte le
// funzioni queue*Notification() sotto.
function notifyPopup(string $nome, string $evento, string $testo): void {
    notifySocketServer('notification:popup', 'dm:' . $nome, ['evento' => $evento, 'testo' => $testo]);
}

// Notifiche Fase E: accoda un'email "hai un nuovo messaggio privato" per il
// destinatario di un DM reale, se ha attivato il canale email per l'evento
// nuovo_dm (default OFF: a differenza degli altri eventi, il DM e' gia'
// visibile subito nell'inbox/badge, l'email qui e' un extra opt-in, non
// una mancata notifica in-app come per forum/DM — vedi brief originale).
// Nessun via_dm per questo evento: notificare un DM con un altro DM interno
// sarebbe circolare, l'unico canale applicabile e' l'email.
// riferimento_id = sms.id (non piu' sempre 0): il worker email lo usa per
// includere mittente e testo del messaggio direttamente nel corpo dell'email.
function queueNewDmEmailNotification(string $to_safe, int $sms_id): void {
    $pref = gdrcd_query("SELECT via_email FROM preferenze_notifiche
        WHERE nome = '$to_safe' AND evento = 'nuovo_dm'");
    $via_email = $pref ? (int)$pref['via_email'] : 0;
    if (!$via_email) return;

    gdrcd_query("INSERT INTO notifiche (nome, evento, riferimento_id, canale, stato)
        VALUES ('$to_safe', 'nuovo_dm', $sms_id, 'email', 'pending')");
}

// Notifiche "Popup" per nuovo_dm: a differenza di via_dm (sempre 0, vedi sopra:
// un DM non puo' notificare un altro DM), qui ha senso — e' un avviso live
// mentre si e' altrove nella SPA, non un secondo messaggio nella stessa inbox.
// Default ON (vedi api_global.php::getNotificationPrefs), a differenza
// dell'email che e' un opt-in esplicito.
function queueNewDmPopupNotification(string $to_safe, string $from_safe): void {
    $pref = gdrcd_query("SELECT via_popup FROM preferenze_notifiche
        WHERE nome = '$to_safe' AND evento = 'nuovo_dm'");
    $via_popup = $pref ? (int)$pref['via_popup'] : 1;
    if (!$via_popup) return;

    notifyPopup($to_safe, 'nuovo_dm', "Nuovo messaggio privato da $from_safe");
}

// Notifiche: "hai messaggi non letti nella chattina off" (vedi api_chatoff.php,
// che chiama questa funzione solo alla transizione letto->non letto, non ad
// ogni riga scritta da altri). A differenza degli altri eventi, qui il
// default e' OFF su entrambi i canali (gestito in api_global.php::
// getNotificationPrefs) — la chattina off e' molto attiva, un default ON
// sarebbe troppo invasivo.
function queueChatOffUnreadNotification(string $nome_f): void {
    $pref = gdrcd_query("SELECT via_dm, via_email, via_popup FROM preferenze_notifiche
        WHERE nome = '$nome_f' AND evento = 'chat_off_non_letta'");
    $via_dm    = $pref ? (int)$pref['via_dm']    : 0;
    $via_email = $pref ? (int)$pref['via_email'] : 0;
    $via_popup = $pref ? (int)$pref['via_popup'] : 0;

    if ($via_dm) {
        gdrcd_query("INSERT INTO notifiche (nome, evento, riferimento_id, canale, stato, data_invio)
            VALUES ('$nome_f', 'chat_off_non_letta', 0, 'dm', 'sent', NOW())");
        send_sms('Notifiche', $nome_f, '', 'Hai messaggi non letti nella chattina off.', 0);
    }

    if ($via_email) {
        gdrcd_query("INSERT INTO notifiche (nome, evento, riferimento_id, canale, stato)
            VALUES ('$nome_f', 'chat_off_non_letta', 0, 'email', 'pending')");
    }

    if ($via_popup) notifyPopup($nome_f, 'chat_off_non_letta', 'Hai messaggi non letti nella chattina off.');
}

// Notifiche: "sei stato aggiunto a un impegno nel calendario" — accodata da
// api_calendario.php?op=create per ogni partecipante coinvolto in un nuovo
// evento (mai per l'autore, che lo sa gia' avendolo creato lui). Default
// OFF su entrambi i canali (come chat_off_non_letta): l'impegno e' gia'
// visibile nel proprio calendario, questa e' un extra opt-in.
function queueCalendarioEventoNotification(string $nome_f, int $evento_id, string $autore, string $data_evento): void {
    $pref = gdrcd_query("SELECT via_dm, via_email, via_popup FROM preferenze_notifiche
        WHERE nome = '$nome_f' AND evento = 'calendario_nuovo_impegno'");
    $via_dm    = $pref ? (int)$pref['via_dm']    : 0;
    $via_email = $pref ? (int)$pref['via_email'] : 0;
    $via_popup = $pref ? (int)$pref['via_popup'] : 0;
    if (!$via_dm && !$via_email && !$via_popup) return;

    $data_fmt = date('d/m/Y', strtotime($data_evento));
    $autore_html = htmlspecialchars($autore, ENT_QUOTES, 'UTF-8');
    $testo = "$autore_html ti ha aggiunto a un impegno nel calendario per il $data_fmt.";

    if ($via_dm) {
        gdrcd_query("INSERT INTO notifiche (nome, evento, riferimento_id, canale, stato, data_invio)
            VALUES ('$nome_f', 'calendario_nuovo_impegno', $evento_id, 'dm', 'sent', NOW())");
        send_sms('Notifiche', $nome_f, '', $testo, 0);
    }

    if ($via_email) {
        gdrcd_query("INSERT INTO notifiche (nome, evento, riferimento_id, canale, stato)
            VALUES ('$nome_f', 'calendario_nuovo_impegno', $evento_id, 'email', 'pending')");
    }

    // Testo semplice (niente entita' HTML: $testo sopra e' per send_sms(), che va
    // in dangerouslySetInnerHTML nell'inbox DM) — il popup renderizza come testo
    // puro, "&amp;" ci finirebbe scritto cosi' com'e' invece che come "&".
    if ($via_popup) notifyPopup($nome_f, 'calendario_nuovo_impegno', "$autore ti ha aggiunto a un impegno nel calendario per il $data_fmt.");
}

// Notifiche: avvisa chi e' gia' presente in una stanza quando qualcuno vi entra
// (mai per chi esce). Chiamata da pages/api_map.php (op=move) e main.php
// (navigazione diretta ?dir=X) — gli unici due punti che aggiornano
// personaggio.ultimo_luogo verso una stanza reale. Solo canale popup (vedi
// migrations/2026_11_19_notifica_popup.sql): via_dm/via_email non esistono per
// questo evento, un DM o un'email per ogni ingresso sarebbe troppo invasivo in
// una stanza affollata. $new_luogo < 0 (mappa/home) non e' una stanza: il
// chiamante lo esclude gia' passando solo luoghi validi, ma il controllo resta
// qui per sicurezza se la funzione viene richiamata da altri punti in futuro.
function notifyRoomEntry(string $login, int $new_luogo, int $mappa): void {
    if ($new_luogo < 0) return;

    $login_f = gdrcd_filter('in', $login);
    $condizione_online = gdrcd_condizione_online();

    $result = gdrcd_query("SELECT p.nome FROM personaggio p
        WHERE $condizione_online AND p.ultimo_luogo = $new_luogo AND p.ultima_mappa = $mappa
          AND p.nome != '$login_f'", 'result');

    while ($r = gdrcd_query($result, 'fetch')) {
        $nome_f = gdrcd_filter('in', $r['nome']);
        $pref = gdrcd_query("SELECT via_popup FROM preferenze_notifiche
            WHERE nome = '$nome_f' AND evento = 'ingresso_stanza'");
        $via_popup = $pref ? (int)$pref['via_popup'] : 0; // default OFF: puo' essere frequente in stanze affollate

        if ($via_popup) notifyPopup($r['nome'], 'ingresso_stanza', "$login ha raggiunto la stanza.");
    }
    gdrcd_query($result, 'free');
}

function isAdminMasterMod($session) {
    return (isset($session['admin']) && $session['admin'] == 1) ||
           (isset($session['master']) && $session['master'] == 1) ||
           (isset($session['moderatore']) && $session['moderatore'] == 1);
}

/************* OGGETTI ******************************/

/**
 * Mappa mestiere -> tipo oggetto per i mestieri con un "negozio" dedicato: i
 * loro dipendenti confermati possono vedere/modificare/assegnare gli oggetti
 * di quel tipo (main.php?page=gestione_oggetti, canEditOggetto(),
 * api_mestiere.php per il pulsante "Gestisci oggetti del mestiere").
 * Unica fonte di verita' per questa associazione — prima duplicata in due
 * switch identici (qui sotto e in gestione_oggetti.inc.php). Estendere qui
 * per aggiungere altri mestieri con lo stesso meccanismo.
 */
function getTipoOggettoMestiere(int $idMestiere): ?int {
    return match ($idMestiere) {
        3       => 8,  // Shirokuro Magic Shop
        4       => 9,  // Secret
        1       => 10, // ICC
        default => null,
    };
}

function canEditOggetto($oggetto) {
    session_start();

    // Admin può modificare tutto
    if ($_SESSION['admin'] == 1) return true;

    // Master può modificare solo i propri oggetti o quelli di tipo speciale
    if ($_SESSION['master'] == 1) {
        return $oggetto['creatore'] == $_SESSION['login'] || in_array($oggetto['tipo'], [8, 9, 10]);
    }

    // Altri ruoli possono modificare solo oggetti del loro mestiere
    $mestiere = gdrcd_query("SELECT id_mestiere FROM personaggio WHERE nome = '".$_SESSION['login']."'");
    $tipo     = getTipoOggettoMestiere((int)($mestiere['id_mestiere'] ?? 0));

    return $tipo !== null && (int)$oggetto['tipo'] === $tipo;
}

function getFiltriCategoria($categoria) {
    $filtri = ['escluse' => [], 'permesse' => []];

    switch ($categoria) {
        case 'standard':
            $filtri['escluse'] = ['Arma di Gilda', 'Armi', 'Droga', 'Magic Shop', 'Medicine', 'Mods', 'STRIKE', 'Secret Pandora'];
            break;
        case 'arma':
            $filtri['permesse'] = ['Arma di Gilda', 'Armi', 'STRIKE', 'Secret Pandora'];
            break;
        case 'curativo':
            $filtri['permesse'] = ['Magic Shop', 'Medicine', 'STRIKE', 'Secret Pandora'];
            break;
        case 'statistica':
            $filtri['permesse'] = ['Droga', 'Magic Shop', 'Mods', 'STRIKE', 'Secret Pandora'];
            break;
        case 'magico':
            $filtri['permesse'] = ['Magic Shop', 'Secret Pandora', 'Generico', 'Gioielli'];
            break;
    }

    return $filtri;
}

function shouldShowTipo($tipo, $filtri) {
    $descrizione = gdrcd_filter('out', $tipo['descrizione']);

    if (!empty($filtri['escluse']) && in_array($descrizione, $filtri['escluse'])) {
        return false;
    }

    if (!empty($filtri['permesse']) && !in_array($descrizione, $filtri['permesse'])) {
        return false;
    }

    return true;
}

function prepareDatiBase($post) {
    session_start();

    return [
        'nome' => gdrcd_filter('in', $post['nome']),
        'descrizione' => gdrcd_filter('in', $post['descrizione']),
        'ubicabile' => (int) $post['ubicabile'],
        'tipo' => (int) $post['tipo'],
        'categoria' => gdrcd_filter('in', $post['categoria']),
        'creatore' => $_SESSION['login']
    ];
}

function getCampiSpecificiCategoria($categoria, $post) {
    $campi = [];

    switch($categoria) {
        case 'arma':
            $campi = [
                'tipo_arma' => (int) $post['tipo_arma'],
                'attacco' => (int) $post['bonus_arma'],
                'ricarica_massima' => (int) $post['ricarica_massima'],
                'richiede_ricarica' => 1,
                'cariche' => 1 // Default per armi
            ];
            break;

        case 'curativo':
            $campi = [
                'heal' => (int) $post['salute_integra'],
                'bonus_car0' => (int) $post['integrita_integra'],
                'cariche' => (int) $post['cariche_curativo'], // NOME CORRETTO
                'ricarica_massima' => 0, // Curativo non ha ricarica massima
                'richiede_ricarica' => 0
            ];

            break;

        case 'statistica':
            $campi = [
                'temp_giorni' => (int) $post['temp_giorni'],
                'isTemp' => 1,
                'cariche' => (int) $post['cariche_statistica'], // NOME CORRETTO
                'ricarica_massima' => (int) $post['ricarica_massima_statistica'], // NOME CORRETTO
                'richiede_ricarica' => 1,
                'bonus_car1_extra' => (int) $post['bonus_car1_extra'],
                'bonus_car2_extra' => (int) $post['bonus_car2_extra'],
                'bonus_car3_extra' => (int) $post['bonus_car3_extra'],
                'bonus_car4_extra' => (int) $post['bonus_car4_extra'],
                'bonus_car5_extra' => (int) $post['bonus_car5_extra']
            ];
            break;

        case 'magico':
            $campi = [
                'cariche' => (int) $post['cariche_magico'], // NOME CORRETTO
                'ricarica_massima' => (int) $post['ricarica_massima_magico'], // NOME CORRETTO
                'richiede_ricarica' => 1
            ];
            break;

        case 'standard':
            $cariche = ($post['cariche_standard'] === 'illimitato') ? 'illimitato' : (int) $post['cariche_standard']; // NOME CORRETTO
            $campi = [
                'cariche' => $cariche,
                'richiede_ricarica' => 0
            ];
            break;
    }

    return $campi;
}

/**
 * Valida e salva un'immagine caricata via $_FILES, con naming collision-proof.
 * Funzione centralizzata: usata da saveImgObj(), saveImgGuild() e da qualsiasi
 * altro modulo che debba gestire l'upload di un'immagine (es. mestieri).
 *
 * @param array       $file       Sotto-array $_FILES['campo'] (tmp_name, name, error, size)
 * @param string      $folder     Cartella di destinazione relativa alla root, es. 'imgs/items/'
 * @param string      $prefix     Prefisso del nome file generato, es. 'oggetto_'
 * @param string|null $imgEsistente Nome file da cancellare se viene sostituito
 * @param int         $maxBytes   Dimensione massima consentita (default 3 MB)
 * @return string|null Nome del nuovo file salvato, o null se non è stato caricato nulla
 * @throws Exception se il file è presente ma non valido (tipo, dimensione, errore upload)
 */
function saveUploadedImage(array $file, string $folder, string $prefix, ?string $imgEsistente = null, int $maxBytes = 3145728): ?string {
    if (empty($file['tmp_name'])) {
        return null;
    }

    if ($file['error'] !== UPLOAD_ERR_OK) {
        throw new Exception('Errore durante il caricamento del file.');
    }

    if ($file['size'] > $maxBytes) {
        throw new Exception('Immagine troppo grande (massimo ' . round($maxBytes / 1048576, 1) . ' MB).');
    }

    $allowedTypes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
    $fileInfo = finfo_open(FILEINFO_MIME_TYPE);
    $mimeType = finfo_file($fileInfo, $file['tmp_name']);
    finfo_close($fileInfo);

    if (!in_array($mimeType, $allowedTypes)) {
        throw new Exception('Tipo file non supportato. Usa JPEG, PNG, GIF o WebP.');
    }

    $img_ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    $nomeFile = $prefix . uniqid() . '.' . $img_ext;
    $target_file = __DIR__ . '/../' . $folder . '/' . $nomeFile;

    if (!move_uploaded_file($file['tmp_name'], $target_file)) {
        throw new Exception('Errore nel caricamento dell\'immagine');
    }

    if ($imgEsistente && file_exists(__DIR__ . '/../' . $folder . '/' . $imgEsistente)) {
        unlink(__DIR__ . '/../' . $folder . '/' . $imgEsistente);
    }

    return $nomeFile;
}

function saveImgObj($dati, $imgEsistente, $files) {
    $nomeFile = saveUploadedImage($files['img_oggetto'] ?? [], 'imgs/items', 'oggetto_', $imgEsistente);

    if ($nomeFile !== null) {
        $dati['urlimg'] = $nomeFile;
    } elseif ($imgEsistente) {
        $dati['urlimg'] = $imgEsistente;
    } else {
        $dati['urlimg'] = '';
    }

    return $dati;
}

function updateOggetto($id, $dati) {
    $setParts = [];

    foreach ($dati as $campo => $valore) {
        if ($valore === 'illimitato') $setParts[] = "`$campo` = 'illimitato'";
        else $setParts[] = "`$campo` = '" . gdrcd_filter('in', $valore) . "'";
    }

    gdrcd_query("UPDATE oggetto SET " . implode(', ', $setParts) . " WHERE id_oggetto = $id");
}

function insertOggetto($dati) {
    $campi = [];
    $valori = [];

    foreach ($dati as $campo => $valore) {
        $campi[] = "`$campo`";

        if ($valore === 'illimitato') $valori[] = "'illimitato'";
        else $valori[] = "'" . gdrcd_filter('in', $valore) . "'";
    }

    // Aggiungi data creazione
    $campi[] = "data_inserimento";
    $valori[] = "NOW()";

    gdrcd_query("INSERT INTO oggetto (" . implode(', ', $campi) . ") VALUES (" . implode(', ', $valori) . ")");
}
/************* FINE OGGETTI ******************************/



/************* PERSONAGGI ******************************/

/**
 * Modifica salute e/o integrità di un personaggio rispettando i cap di gioco.
 *
 * Cap: salute 0–100, integrità 0–10.
 * Usare sempre questa funzione anziché UPDATE diretti su questi due campi.
 *
 * @param string $nome             Nome del personaggio (viene filtrato internamente)
 * @param int    $delta_salute     Variazione PS (+/-)
 * @param int    $delta_integrita  Variazione integrità (+/-)
 * @return array|false  ['salute', 'integrita', 'delta_salute', 'delta_integrita']
 *                      oppure false se il personaggio non esiste
 */
function adjustPgStats(string $nome, int $delta_salute = 0, int $delta_integrita = 0): array|false {
    $nome_f = gdrcd_filter('in', $nome);
    $pg = gdrcd_query("SELECT salute, integrita, salute_max, integrita_max FROM personaggio WHERE nome = '$nome_f'");
    if (!$pg) return false;

    $prev_salute    = (int)$pg['salute'];
    $prev_integrita = (int)$pg['integrita'];
    $cap_salute     = max(1, (int)($pg['salute_max']    ?? 100));
    $cap_integrita  = max(1, (int)($pg['integrita_max'] ?? 10));

    $new_salute    = max(0, min($cap_salute,    $prev_salute    + $delta_salute));
    $new_integrita = max(0, min($cap_integrita, $prev_integrita + $delta_integrita));

    $updates = [];
    if ($new_salute    !== $prev_salute)    $updates[] = "salute = $new_salute";
    if ($new_integrita !== $prev_integrita) $updates[] = "integrita = $new_integrita";

    if (!empty($updates))
        gdrcd_query("UPDATE personaggio SET " . implode(', ', $updates) . " WHERE nome = '$nome_f'");

    return [
        'salute'          => $new_salute,
        'integrita'       => $new_integrita,
        'salute_max'      => $cap_salute,
        'integrita_max'   => $cap_integrita,
        'delta_salute'    => $new_salute    - $prev_salute,
        'delta_integrita' => $new_integrita - $prev_integrita,
    ];
}

function getPuntiPg($pg = '') {
    $where = $pg != '' ? " WHERE nome = '$pg'" : '';

    $query_punti = "SELECT
                        ROW_NUMBER() OVER (ORDER BY (tot_shin + tot_xp + shin_to_spend + punto_skill) DESC) AS riga,
                        nome,
                        esperienza,
                        punto_skill,
                        shin_to_spend,
                        tot_shin,
                        tot_xp,
                        (tot_shin + tot_xp + shin_to_spend + punto_skill) as tot
                    FROM (
                        SELECT
                            nome,
                            esperienza,
                            punto_skill,
                            CAST(COALESCE(shin, 0) AS SIGNED) as shin_to_spend,
                            SUM(COALESCE(car1, 0) + COALESCE(car3, 0) + COALESCE(car5, 0) + COALESCE(car7, 0) + COALESCE(car9, 0)) as tot_shin,
                            SUM((COALESCE(car0, 0) - COALESCE(car1, 0)) + (COALESCE(car2, 0) - COALESCE(car3, 0)) + (COALESCE(car4, 0) - COALESCE(car5, 0)) + (COALESCE(car6, 0) - COALESCE(car7, 0)) + (COALESCE(car8, 0) - COALESCE(car9, 0))) as tot_xp
                        FROM personaggio
                        $where
                        GROUP BY nome
                    ) AS subquery
                    ORDER BY tot DESC";

    $punti = $pg != '' ? gdrcd_query($query_punti) : gdrcd_query($query_punti, 'result');

    return $punti;
}

function getExp_rPg($esperienza) {
    // Esempio del calcolo su 1.000 punti esperienza: (100/5=20) + (400/10=40) + (300/15=20) + (200/20=10) = 90

    $scaglioni = [[100,5], [500,10], [800,15], [1200,20], [1600,25], [1000000,30]];
    $punti = 0;
    $prec = 0;

    foreach ($scaglioni as $scaglione) {
        if ($esperienza <= $prec) break;

        $limite = $scaglione[0];
        $divisore = $scaglione[1];
        $diff = min($esperienza, $limite) - $prec;

        if ($diff > 0) $punti += $diff / $divisore;

        $prec = $limite;
    }

    // Niente (int) qui: da regolamento lo schema px->punti e' un rapporto
    // continuo (es. 1 ogni 15 px da 501 a 800), non un arrotondamento per
    // scaglione — troncare a intero qui perdeva silenziosamente il resto
    // frazionario (mai assegnabile, ma comunque accumulato) prima ancora
    // che arrivasse a xp_da_assegnare. round(2) evita rumore di virgola
    // mobile sui divisori non decimali (15, 30) restando coerente con la
    // colonna personaggio.esperienza_r, DECIMAL(14,5).
    return round($punti, 2);
}

/**
 * Azzera un personaggio: statistiche riportate a 10, shin spesi/da spendere/
 * skill consolidati in un unico pool spendibile, skill e talenti acquistati
 * rimossi (Talento/Skill temporanea esclusi), storico spese cancellato.
 * Stessa identica logica del pulsante "Reset punti" in Gestione > Gestione
 * Personaggi (api_personaggio.php op=resetPg) — centralizzata qui per poter
 * essere richiamata anche dalla cancellazione soft (api_account.php
 * op=delete), senza duplicare la query in due file.
 * $nomeFiltrato va gia' passato da gdrcd_filter('in', ...) a cura del chiamante
 * (stessa convenzione delle altre funzioni PERSONAGGI in questo file).
 */
function resetPuntiPg(string $nomeFiltrato): bool {
    $punti        = getPuntiPg($nomeFiltrato);
    $esperienza_r = getExp_rPg($punti['esperienza']);
    $tot_shin     = $punti['shin_to_spend'] + $punti['tot_shin'] + $punti['punto_skill'];

    $ok1 = gdrcd_query("UPDATE personaggio SET
                    esperienza_r = $esperienza_r,
                    car0 = 10, car2 = 10, car4 = 10, car6 = 10, car8 = 10,
                    car1 = 0, car3 = 0, car5 = 0, car7 = 0, car9 = 0,
                    shin = $tot_shin,
                    punto_skill = 0.0, esperienza_s = 0
                WHERE nome = '$nomeFiltrato'");
    $ok2 = gdrcd_query("DELETE FROM clgpersonaggioabilita WHERE nome = '$nomeFiltrato' AND id_abilita NOT IN (SELECT id_abilita FROM abilita WHERE tipo IN ('Talento', 'Skill temporanea'))");
    $ok3 = gdrcd_query("DELETE FROM log_spesa WHERE nome = '$nomeFiltrato'");

    return (bool)$ok1 && (bool)$ok2 && (bool)$ok3;
}

/**
 * Scioglie tutti i legami di un personaggio con razza (clgpersonaggioruolo),
 * mestiere vero (clgpersonaggiomestiere) e gilde giocatore
 * (clgpersonaggioaffiliazione — puo' essercene piu' di una, limite separato
 * da quello dei mestieri), azzerando anche le colonne denormalizzate su
 * personaggio. Stesso pattern di "Abbandona Razza" (leaveGuild, api_gilda.php)
 * e di "Dimettiti/Espelli" (servizi_adm_mestieri.inc.php op=fire), applicato
 * pero' a TUTTE le affiliazioni del personaggio insieme invece che a una sola
 * per volta.
 *
 * Complementare a resetPuntiPg(), non sovrapposta: qui non si toccano
 * shin/statistiche/skill, ne' si sottraggono i bonus statistiche di razza
 * dalle car0-9 (a differenza di leaveGuild) perche' quando le due funzioni
 * vengono usate insieme (cancellazione soft, vedi api_account.php e
 * api_manutenzione.php op=missing_soft) le statistiche sono gia' azzerate a
 * monte da resetPuntiPg() — sottrarre di nuovo i bonus li porterebbe sotto
 * il valore base.
 * $nomeFiltrato va gia' passato da gdrcd_filter('in', ...) a cura del chiamante.
 */
function scioglieAffiliazioniPg(string $nomeFiltrato): bool {
    $ok1 = gdrcd_query("DELETE FROM clgpersonaggioruolo WHERE personaggio = '$nomeFiltrato'");
    $ok2 = gdrcd_query("DELETE FROM clgpersonaggiomestiere WHERE personaggio = '$nomeFiltrato'");
    $ok3 = gdrcd_query("DELETE FROM clgpersonaggioaffiliazione WHERE personaggio = '$nomeFiltrato'");
    $ok4 = gdrcd_query("UPDATE personaggio SET
                    id_gilda = 0, id_ruolo_gilda = 0,
                    id_mestiere = 0, id_ruolo_mestiere = 1
                WHERE nome = '$nomeFiltrato'");

    return (bool)$ok1 && (bool)$ok2 && (bool)$ok3 && (bool)$ok4;
}

/**
 * Cancellazione logica (soft) di un personaggio: azzera statistiche/skill
 * (resetPuntiPg), scioglie le affiliazioni (scioglieAffiliazioniPg), marca
 * permessi=DELETED e registra l'evento in log. Unico punto che esegue questa
 * sequenza — usata da auto-cancellazione (api_account.php op=delete),
 * cancellazione forzata da staff (api_account.php op=admin_delete) e pulizia
 * automatica inattivi (api_manutenzione.php op=missing_soft): prima la stessa
 * sequenza era duplicata in due di questi tre punti (la terza, missing_soft,
 * non registrava nemmeno il log).
 * $nomeFiltrato e $autoreFiltrato vanno gia' passati da gdrcd_filter('in', ...)
 * a cura del chiamante (stessa convenzione delle altre funzioni PERSONAGGI).
 */
function softDeletePg(string $nomeFiltrato, string $autoreFiltrato, string $motivo): void {
    resetPuntiPg($nomeFiltrato);
    scioglieAffiliazioniPg($nomeFiltrato);
    gdrcd_query("UPDATE personaggio SET permessi = " . DELETED . " WHERE nome = '$nomeFiltrato'");
    gdrcd_query(
        "INSERT INTO log (nome_interessato, autore, data_evento, codice_evento, descrizione_evento)
         VALUES ('$nomeFiltrato', '$autoreFiltrato', NOW(), " . DELETEPG . ", '" . gdrcd_filter('in', $motivo) . "')"
    );
}

function getTotStatsPg($pg) {
    $where = $pg != '' ? " WHERE nome = '$pg'" : '';

    return gdrcd_query("SELECT SUM(COALESCE(car2, 0) + COALESCE(car4, 0) + COALESCE(car6, 0) + COALESCE(car8, 0)) as tot_stats FROM personaggio $where")['tot_stats'];
}

/**
 * Bonus di abilità per i tiri "non basati sulla fortuna" (dado generico, skill generiche).
 * Pari alla media delle quattro caratteristiche (car2+car4+car6+car8), divisa per 10 e poi per 2, arrotondata per difetto.
 *
 * @param int $totStats Somma di car2+car4+car6+car8 del personaggio (vedi getTotStatsPg()).
 */
function getBonusAbilita(int $totStats): int {
    return (int) floor(($totStats / 4 / 10) / 2);
}

/**
 * Applica il bonus di abilità sommandolo direttamente all'esito del dado.
 *
 * @param int $dado     Esito grezzo del dado (es. mt_rand(1, 20)).
 * @param int $totStats Somma di car2+car4+car6+car8 del personaggio (vedi getTotStatsPg()).
 */
function applicaBonusAbilita(int $dado, int $totStats): int {
    return $dado + getBonusAbilita($totStats);
}

/**
 * Calcola il livello di un personaggio in base al totale delle sue caratteristiche.
 *
 * @param int   $totStats Somma di car2+car4+car6+car8 del personaggio.
 * @param array $soglie   Soglie precaricate [{livello, soglia}, …] ordinate per soglia ASC.
 *                        Se vuoto, vengono lette dal DB (usare il parametro per query in lista).
 */
function getLevelPg(int $totStats, array $soglie = []): int {
    if (empty($soglie)) {
        $res = gdrcd_query("SELECT livello, soglia FROM gilda_soglie ORDER BY soglia ASC", 'result');
        while ($row = gdrcd_query($res, 'fetch')) $soglie[] = $row;
    }

    $level = 1;
    foreach ($soglie as $row) {
        if ($totStats <= (int)$row['soglia']) return max(1, (int)$row['livello']);
        $level = (int)$row['livello'];
    }
    return $level;
}
/************* FINE PERSONAGGI ******************************/


/************* GILDA ******************************/
function saveImgGuild($dati, $imgEsistente, $files) {
    $nomeFile = saveUploadedImage($files['immagine'] ?? [], 'imgs/guilds', 'guild_', $imgEsistente);

    if ($nomeFile !== null) {
        $dati['immagine'] = $nomeFile;
    } elseif ($imgEsistente) {
        $dati['immagine'] = $imgEsistente;
    } else {
        $dati['immagine'] = '';
    }

    return $dati;
}
/************* FINE GILDA ******************************/

/************* MESTIERI / GILDE GIOCATORE ******************************/

/**
 * Vero se il personaggio occupa, tramite un suo ruolo, la posizione di capo
 * su questo mestiere. Controlla sia clgpersonaggiomestiere (mestieri veri,
 * tipo=1) che clgpersonaggioaffiliazione (gilde giocatore, tipo!=1): un dato
 * id_mestiere può avere righe solo in una delle due, quindi nessuna ambiguità.
 * Centralizzata qui perché usata sia da pages/api_mestieri.php che da
 * pages/servizi_adm_mestieri.inc.php.
 */
function mestiere_e_capo_di($login, $id_mestiere) {
    if ($id_mestiere <= 0) return false;
    $login_esc = gdrcd_filter('in', $login);
    $id_mestiere = (int)$id_mestiere;
    $r = gdrcd_query(
        "SELECT COUNT(*) AS n FROM (
            SELECT rm.capo FROM clgpersonaggiomestiere cpm
             JOIN ruolo_mestiere rm ON cpm.id_ruolo = rm.id_ruolo
            WHERE cpm.personaggio = '$login_esc' AND rm.mestiere = $id_mestiere AND rm.capo = 1
            UNION ALL
            SELECT rm.capo FROM clgpersonaggioaffiliazione cpm
             JOIN ruolo_mestiere rm ON cpm.id_ruolo = rm.id_ruolo
            WHERE cpm.personaggio = '$login_esc' AND rm.mestiere = $id_mestiere AND rm.capo = 1
         ) t"
    );
    return ((int)($r['n'] ?? 0)) > 0;
}

/**
 * Luogo (mappa.id) associato a un mestiere, impostato dal pannello admin
 * "Luoghi mestiere" (gestione.php?page=gestione_luoghi_mestiere, mestiere.id_luogo).
 * Sostituisce i vecchi array/confronti hardcoded id_mestiere->luogo sparsi nel
 * codice (bonus punti mestiere, mercato, cure in ospedale).
 * @return int|null null se il mestiere non esiste o non ha un luogo associato
 */
function mestiere_luogo(int $id_mestiere): ?int {
    if ($id_mestiere <= 0) return null;
    $row = gdrcd_query("SELECT id_luogo FROM mestiere WHERE id_mestiere = $id_mestiere");
    return ($row && $row['id_luogo'] !== null) ? (int)$row['id_luogo'] : null;
}

/**
 * Rinomina un personaggio in ogni tabella del DB dove il suo nome compare come
 * riferimento (~45 colonne, censite a mano incrociando information_schema con
 * i dati reali — vedi conversazione di progetto del 2026-08-28). Sostituisce
 * la vecchia cascata parziale in user_cambio_nome.inc.php, che copriva solo
 * 8 tabelle su una quarantina.
 *
 * Il chiamante deve aver gia' validato che $vecchio esista e $nuovo sia libero
 * PRIMA di invocare questa funzione: qui non ci sono controlli. Non e'
 * atomica -- la maggior parte delle tabelle del DB e' MyISAM (nessun supporto
 * transazioni), quindi un fallimento a meta' non puo' essere annullato in
 * automatico.
 *
 * Escluse deliberatamente: PNG.Nome (nome di una reliquia, non di un
 * personaggio), PuntiPNG.Nome (sempre vuoto, feature morta),
 * clgpersonaggioruolo.nickname (soprannome di ruolo, non collegato).
 */
function rename_personaggio_completo(string $vecchio, string $nuovo): bool {
    $v = gdrcd_filter('in', $vecchio);
    $n = gdrcd_filter('in', $nuovo);

    // Tabelle/colonne con corrispondenza 1:1 (valore = nome esatto del personaggio)
    $semplici = [
        ['personaggio', 'nome'],
        ['personaggio', 'autore_esilio'],
        ['log', 'nome_interessato'],
        ['log', 'autore'],
        ['messaggi', 'mittente'],
        ['messaggi', 'destinatario'],
        ['backmessaggi', 'mittente'],
        ['backmessaggi', 'destinatario'],
        ['clgpersonaggioabilita', 'nome'],
        ['clgpersonaggiomostrine', 'nome'],
        ['clgpersonaggiooggetto', 'nome'],
        ['clgpersonaggiooggetto2', 'nome'],
        ['clgpersonaggioruolo', 'personaggio'],
        ['clgpersonaggioaffiliazione', 'personaggio'],
        ['clgpersonaggioinclinazione', 'personaggio'],
        ['clgpersonaggiolavoro', 'personaggio'],
        ['clgpersonaggiomestiere', 'personaggio'],
        ['BakCalendario', 'Destinatario'],
        ['BakCalendario', 'Mittente'],
        ['Punti', 'nome'],
        ['PuntiMestiere', 'nome'],
        ['araldo_follow', 'nome'],
        ['araldo_letto', 'nome'],
        ['bak_chat', 'destinatario'],
        ['bak_chat', 'mittente'],
        ['calendario_eventi', 'autore'],
        ['calendario_partecipanti', 'nome'],
        ['chat', 'destinatario'],
        ['chat', 'mittente'],
        ['chat_letta', 'nome'],
        ['chat_master', 'pg'],
        ['chatbot_log', 'nome_personaggio'],
        ['chess', 'nome'],
        ['conversazioni_individuali', 'utente_nome'],
        ['ctnews', 'autore'],
        ['cure', 'nome'],
        ['cure_emergenza', 'nome'],
        ['log_doppi', 'Nome'],
        ['log_doppi', 'Doppio'],
        ['log_entrate', 'Nome'],
        ['log_spesa', 'nome'],
        ['mappa', 'proprietario'],
        ['mappa_click', 'nome'],
        ['messaggio_moderazione', 'autore'],
        ['messaggio_quest', 'autore'],
        ['messaggioaraldo', 'autore'],
        ['notifiche', 'nome'],
        ['oggetto', 'creatore'],
        ['oggetto2', 'creatore'],
        ['preferenze_notifiche', 'nome'],
        ['privilegi', 'nome'],
        ['quest_turn_order', 'pg_name'],
        ['role_durations', 'pg_name'],
        ['role_fights', 'target'],
        ['role_item_buffs', 'pg_name'],
        ['role_session_players', 'pg_name'],
        ['role_session_shin', 'pg_name'],
        ['role_skill_buffs', 'pg_name'],
        ['role_sessions', 'master'],
        ['scelte_utenti', 'nome'],
        ['sms', 'destinatario_nome'],
        ['sms', 'mittente_nome'],
        ['struttura_affetti', 'nomePg'],
        ['struttura_affetti', 'username'],
    ];

    foreach ($semplici as [$tabella, $colonna]) {
        gdrcd_query("UPDATE $tabella SET $colonna = '$n' WHERE $colonna = '$v'");
    }

    // Caso speciale: appuntamenti.autore e' un nome singolo, ma .destinatario e'
    // una lista di piu' nomi separati da virgola (es. "Acamar, Macbeth, Enma") --
    // un UPDATE diretto per uguaglianza romperebbe la lista invece di sostituire
    // solo il nome interessato
    gdrcd_query("UPDATE appuntamenti SET autore = '$n' WHERE autore = '$v'");

    $righe = gdrcd_query(
        "SELECT id, destinatario FROM appuntamenti WHERE FIND_IN_SET('$v', REPLACE(destinatario, ', ', ','))",
        'result'
    );
    while ($riga = gdrcd_query($righe, 'fetch')) {
        $nomi = array_map('trim', explode(',', $riga['destinatario']));
        $nomi = array_map(fn($x) => $x === $vecchio ? $nuovo : $x, $nomi);
        $nuovo_destinatario = gdrcd_filter('in', implode(', ', $nomi));
        gdrcd_query("UPDATE appuntamenti SET destinatario = '$nuovo_destinatario' WHERE id = " . (int)$riga['id']);
    }
    gdrcd_query($righe, 'free');

    return true;
}

/**
 * Vero se il personaggio ha una qualunque affiliazione (anche non da capo)
 * su questo mestiere, tramite clgpersonaggiomestiere o clgpersonaggioaffiliazione.
 */
function mestiere_e_membro_di($login, $id_mestiere) {
    if ($id_mestiere <= 0 && $id_mestiere !== -1) return false;
    $login_esc = gdrcd_filter('in', $login);
    $id_mestiere = (int)$id_mestiere;
    $r = gdrcd_query(
        "SELECT COUNT(*) AS n FROM (
            SELECT cpm.personaggio FROM clgpersonaggiomestiere cpm
             JOIN ruolo_mestiere rm ON cpm.id_ruolo = rm.id_ruolo
            WHERE cpm.personaggio = '$login_esc' AND rm.mestiere = $id_mestiere
            UNION ALL
            SELECT cpm.personaggio FROM clgpersonaggioaffiliazione cpm
             JOIN ruolo_mestiere rm ON cpm.id_ruolo = rm.id_ruolo
            WHERE cpm.personaggio = '$login_esc' AND rm.mestiere = $id_mestiere
         ) t"
    );
    return ((int)($r['n'] ?? 0)) > 0;
}
/************* FINE MESTIERI / GILDE GIOCATORE ******************************/

/**
 * Frammento SQL condiviso: vero se il personaggio è da considerarsi online.
 * Centralizza una condizione che prima era duplicata testualmente in tre punti
 * (api_map.php op=presenti, op=presenti_estesi, themes/crystal/home/index.php)
 * — tenerle sincronizzate a mano è stata la causa di un blocco del sito.
 *
 * Richiede che la query chiamante usi l'alias "p" per personaggio.
 *
 * Un personaggio è online se: ha una sessione aperta (ora_entrata > ora_uscita)
 * con attività recente — oppure, a prescindere dalla sessione, se
 * personaggio.sempre_online è attivo. Il flag vive direttamente su
 * personaggio (non su privilegi, che si è rivelata più fragile:
 * gestione_nomine.inc.php itera dinamicamente ogni sua colonna).
 */
function gdrcd_condizione_online() {
    return "(
        (
            p.ora_entrata > p.ora_uscita
            AND DATE_ADD(p.ultimo_refresh, INTERVAL 4 MINUTE) > NOW()
        )
        OR COALESCE(p.sempre_online, 0) = 1
    )";
}

/**
 * Conteggio utenti online sul sito intero, con le stesse esclusioni/visibilità
 * di 'presenti_estesi' (pages/api_map.php): usata sia da 'presenti_totale' sia
 * dal totale mostrato nel badge del popover "Presenti" (case 'presenti') —
 * un'unica implementazione invece di riscrivere la query in ogni endpoint, per
 * evitare che si scollino di nuovo (successo gia' una volta: il totale del
 * badge non contava lo staff sempre_online perche' la query era stata
 * ricopiata a mano invece di riusare gdrcd_condizione_online()).
 */
function gdrcd_conteggio_online_totale(string $login, bool $is_staff): int {
    if ($login === 'Mino' || $login === 'Lii') {
        $exclude = '';
    } elseif ($login === 'Jamal' || $login === 'Alice') {
        $exclude = "AND p.nome NOT IN ('Megan', 'Niklaus')";
    } else {
        $exclude = "AND p.nome != 'Mino'";
    }

    $condizione_online = gdrcd_condizione_online();
    $invisible_filter  = $is_staff ? '' : 'AND p.is_invisible = 0';

    $tot = gdrcd_query(
        "SELECT COUNT(*) AS n
         FROM personaggio p
         WHERE $condizione_online
           $exclude
           $invisible_filter"
    );

    return (int)$tot['n'];
}

/************* FORUM / QUEST ******************************/

/**
 * Recupera lo stato quest di una role_sessions, verificando che sia effettivamente
 * una quest (is_quest=1). Centralizza il controllo ripetuto identico in
 * getQuestRecapData e saveQuestRecap (api_roleSession.php).
 *
 * @return array|null ['is_quest' => 1, 'quest_recap_thread_id' => int|null], null se la
 *                     giocata non esiste o non è una quest.
 */
function getQuestRoleRow(int $id_role): ?array {
    $role = gdrcd_query("SELECT is_quest, quest_recap_thread_id FROM role_sessions WHERE id_role = $id_role");
    return ($role && !empty($role['is_quest'])) ? $role : null;
}

/**
 * Nome della mappa/location associata a una role_sessions. Centralizza una query
 * ripetuta in modo leggermente diverso in tre punti (awardShin, getQuestRecapData,
 * saveQuestRecap in api_roleSession.php).
 *
 * @return string Nome della location, stringa vuota se non trovata.
 */
function getRoleLocationName(int $id_role): string {
    $row = gdrcd_query("SELECT mappa.nome FROM role_sessions rs JOIN mappa ON mappa.id = rs.location WHERE rs.id_role = $id_role");
    return $row['nome'] ?? '';
}

/**
 * Cancellazione soft dei personaggi: la riga resta in `personaggio`, viene
 * solo marcata con permessi = DELETED (vedi api_account.php op=delete/
 * restore, api_manutenzione.php op=MISSING_SOFT). Centralizza qui la regola
 * di controllo cosi' cambiarla (es. introdurre altri stati di cancellazione)
 * richiede di toccare un solo punto invece di ogni query sparsa nel codice.
 */

/** Frammento SQL da mettere in AND: seleziona solo i personaggi NON cancellati. */
function sqlPgAttivo(string $colonna = 'permessi'): string {
    return "$colonna > " . DELETED;
}

/** Complementare a sqlPgAttivo(): frammento SQL per i soli personaggi cancellati. */
function sqlPgCancellato(string $colonna = 'permessi'): string {
    return "$colonna = " . DELETED;
}

/** Versione booleana, per quando il valore di permessi e' gia' stato letto (non una query). */
function isPgCancellato($permessi): bool {
    return (int)$permessi === DELETED;
}

/**
 * Risolve uno o più IP in paese/città/ISP tramite ip-api.com (servizio terzo
 * gratuito, nessuna chiave richiesta, limite 45 richieste/minuto — vedi tab
 * Accessi/Doppi/Movimenti/Injection in main.php?page=log). Cache permanente
 * su DB: un IP viene interrogato una sola volta, mai più aggiornato — qui
 * serve solo un'indicazione indicativa per l'analisi dei log, non un dato
 * sempre fresco, e la posizione di un IP non cambia abbastanza spesso da
 * giustificare una scadenza.
 *
 * Per un nodo di uscita Tor mostra solo la posizione del nodo, non quella
 * reale di chi lo usa — 'proxy' segnala quando ip-api riconosce l'IP come
 * VPN/proxy/hosting (i nodi Tor rientrano quasi sempre in questa categoria).
 *
 * Fallisce in silenzio: un lookup non riuscito (rete, rate limit, IP privato)
 * non deve mai rompere la pagina di log che lo richiede — quell'IP resta
 * semplicemente assente dal risultato.
 *
 * @param string[] $ips
 * @return array<string, array{country:?string, city:?string, isp:?string, proxy:bool}>
 */
function gdrcd_geoip_lookup(array $ips): array {
    $ips = array_values(array_unique(array_filter($ips)));
    if (!$ips) return [];

    $risultati = [];
    $mancanti  = [];

    foreach ($ips as $ip) {
        $ipF = gdrcd_filter('in', $ip);
        $row = gdrcd_query("SELECT Country, City, Isp, Proxy FROM geoip_cache WHERE IP = '$ipF'");
        if ($row) {
            $risultati[$ip] = [
                'country' => $row['Country'] !== '' ? $row['Country'] : null,
                'city'    => $row['City']    !== '' ? $row['City']    : null,
                'isp'     => $row['Isp']     !== '' ? $row['Isp']     : null,
                'proxy'   => (bool)$row['Proxy'],
            ];
        } else {
            $mancanti[] = $ip;
        }
    }

    // Niente chiamata per IP privati/riservati (127.0.0.1, rete locale, ecc.):
    // ip-api risponderebbe comunque "fail", inutile consumare quota per quello.
    $mancanti = array_values(array_filter(
        $mancanti,
        fn($ip) => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false
    ));
    if (!$mancanti) return $risultati;

    // Batch: una sola richiesta HTTP per fino a 100 IP (limite del servizio),
    // molto più efficiente di una chiamata per riga quando una tabella di log
    // mostra decine di IP diversi nella stessa pagina.
    $mancanti = array_slice($mancanti, 0, 100);
    $payload  = json_encode(array_map(fn($ip) => ['query' => $ip], $mancanti));

    $ch = curl_init('http://ip-api.com/batch?fields=status,country,city,isp,proxy,query');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_HTTPHEADER     => ['content-type: application/json'],
        CURLOPT_TIMEOUT        => 5,
    ]);
    $response = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    curl_close($ch);

    if ($curlErr || $httpCode !== 200) {
        if ($curlErr) error_log("[geoip] curl error: $curlErr");
        return $risultati;
    }

    $dati = json_decode($response, true);
    if (!is_array($dati)) return $risultati;

    foreach ($dati as $voce) {
        if (($voce['status'] ?? '') !== 'success') continue;

        $ip   = (string)$voce['query'];
        $info = [
            'country' => $voce['country'] ?? null,
            'city'    => $voce['city']    ?? null,
            'isp'     => $voce['isp']     ?? null,
            'proxy'   => (bool)($voce['proxy'] ?? false),
        ];
        $risultati[$ip] = $info;

        gdrcd_query(
            "INSERT INTO geoip_cache (IP, Country, City, Isp, Proxy, DataRisoluzione) VALUES ('" .
            gdrcd_filter('in', $ip) . "', '" .
            gdrcd_filter('in', (string)$info['country']) . "', '" .
            gdrcd_filter('in', (string)$info['city']) . "', '" .
            gdrcd_filter('in', (string)$info['isp']) . "', " .
            ($info['proxy'] ? 1 : 0) . ", NOW())
             ON DUPLICATE KEY UPDATE Country=VALUES(Country), City=VALUES(City), Isp=VALUES(Isp), Proxy=VALUES(Proxy), DataRisoluzione=VALUES(DataRisoluzione)"
        );
    }

    return $risultati;
}

/**
 * Formatta il risultato di gdrcd_geoip_lookup() per una singola riga di
 * tabella: "Città, Paese" (+ badge se è un proxy/VPN/hosting noto), oppure
 * un trattino se l'IP non è stato risolto.
 */
function gdrcd_geoip_label(?array $info): string {
    if (!$info || (!$info['city'] && !$info['country'])) return '—';

    $parti = array_filter([$info['city'], $info['country']]);
    $label = gdrcd_filter('out', implode(', ', $parti));

    if ($info['proxy']) {
        $label .= ' <span class="status Alta" title="IP riconosciuto come VPN/proxy/hosting (include i nodi Tor)">VPN/Proxy</span>';
    }

    return $label;
}

// Helper: verifica se l'utente corrente può accedere a una sezione araldo.
// Spostata qui da api_forum.php (era locale al file) perché ora serve anche
// a createQuestPost(), condivisa con la generazione quest da role_recap.
function can_access_section(array $section): bool {
    $tipo        = (int)$section['tipo'];
    $proprietari = $section['proprietari'];

    // Capo-mestiere che ha confermato il mestiere
    $con_job = false;
    if ($tipo == SOLOMESTIERE) {
        $pg_m = gdrcd_query("SELECT conferma_mestiere FROM clgpersonaggiomestiere WHERE personaggio = '" . gdrcd_filter('in', $_SESSION['login']) . "' LIMIT 1");
        $con_job = ($pg_m && $pg_m['conferma_mestiere'] == 1);
    }

    if ($_SESSION['admin'] == 1) return true;

    return match($tipo) {
        ONGAME, INFO, COMUNICAZIONI, PERTUTTI => true,
        SOLORAZZA        => $_SESSION['id_razza'] == $proprietari,
        SOLOGILDA        => strpos($_SESSION['gilda'] ?? '', '*' . $proprietari . '*') !== false,
        SOLOMESTIERE     => ($_SESSION['mestiere'] == $proprietari && $con_job) || $_SESSION['capomestiere'] == 1,
        SOLOMASTERS      => $_SESSION['master'] == 1,
        SOLOMODERATORS   => $_SESSION['moderatore'] == 1,
        SOLOGUIDES       => $_SESSION['guida'] == 1,
        SOLOCAPOGILDA    => $_SESSION['capogilda'] == 1,
        SOLOCAPOMESTIERI => $_SESSION['capomestiere'] == 1,
        SOLOADMIN        => $_SESSION['admin'] == 1,
        default          => false,
    };
}

/**
 * Crea un post quest nella bacheca (araldo), inserisce i dati grezzi in
 * messaggio_quest e assegna esperienza/shin/mestiere/notorietà al master e ai
 * partecipanti. Stessa logica usata sia dal composer manuale nel forum
 * (api_forum.php?op=post_quest) sia dalla generazione automatica da role_recap
 * (api_roleSession.php?op=saveQuestRecap) — centralizzata per non doverle
 * tenere allineate a mano in due punti diversi.
 *
 * @param array $pg_punti [{nome, exp, shin, notorieta, mestiere}, ...]
 * @return int|null id del thread creato, null se la sezione non è valida/accessibile
 */
function createQuestPost(int $araldo_id, int $padre, string $titolo, string $tipologia, string $partec, string $location, string $riassunto, string $cons, string $note, string $valu, array $pg_punti, string $login): ?int {
    $section = gdrcd_query("SELECT id_araldo, tipo, proprietari, punti FROM araldo WHERE id_araldo = $araldo_id AND invisibile = 0 LIMIT 1");
    if (!$section || !can_access_section($section)) return null;

    // Corpo HTML formattato della quest (identico al vecchio insert_quest.inc.php)
    $t_h  = htmlspecialchars($titolo);
    $tp_h = htmlspecialchars($tipologia);
    $l_h  = htmlspecialchars($location);
    $p_h  = htmlspecialchars($partec);
    $r_h  = htmlspecialchars($riassunto);
    $c_h  = htmlspecialchars($cons);
    $n_h  = htmlspecialchars($note);
    $v_h  = htmlspecialchars($valu);

    $testo_quest = "<center>
<font color=\"#9a6353\" style=\"font-size:20px; text-transform: uppercase;\"><b>$t_h</b></font><br>
<font color=\"#9a6353\" style=\"font-size:12px;\">$tp_h</font>
</center><br><br>
<font color=\"#e8967e\" style=\"font-size:12px;\">Luogo</font><br>
<font color=\"#8f8f8f\" style=\"font-size:12px; text-align: justify;\">$l_h</font><br><br>
<font color=\"#e8967e\" style=\"font-size:12px;\">Partecipanti</font><br>
<font color=\"#8f8f8f\" style=\"font-size:12px; text-align: justify;\">$p_h</font><br><br>
<font color=\"#e8967e\" style=\"font-size:12px;\">Riassunto</font><br>
<font color=\"#8f8f8f\" style=\"font-size:12px; text-align: justify;\">$r_h</font><br><br>
<font color=\"#e8967e\" style=\"font-size:12px;\">Conseguenze</font><br>
<font color=\"#8f8f8f\" style=\"font-size:12px; text-align: justify;\">$c_h</font><br><br>
<font color=\"#e8967e\" style=\"font-size:12px;\">Note</font><br>
<font color=\"#8f8f8f\" style=\"font-size:12px; text-align: justify;\">$n_h</font><br><br>
<font color=\"#e8967e\" style=\"font-size:12px;\">Valutazioni</font><br>
<font color=\"#8f8f8f\" style=\"font-size:12px; text-align: justify;\">$v_h</font>";

    $login_f = gdrcd_filter('in', $login);

    // Inserisce il post nella bacheca
    gdrcd_query("INSERT INTO messaggioaraldo
        (id_messaggio_padre, id_araldo, titolo, messaggio, autore, data_messaggio, data_ultimo_messaggio, giornalista, anonimo)
        VALUES ($padre, $araldo_id, '" . gdrcd_filter('in', $titolo) . "', '" . gdrcd_filter('in', $testo_quest) . "',
        '$login_f', NOW(), NOW(), 'no', 'no')");

    $new_id    = (int)gdrcd_query('', 'last_id');
    $thread_id = ($padre == -1) ? $new_id : $padre;

    if ($padre != -1) {
        gdrcd_query("UPDATE messaggioaraldo SET data_ultimo_messaggio = NOW() WHERE id_messaggio = $padre");
        gdrcd_query("DELETE FROM araldo_letto WHERE thread_id = $padre AND nome != '$login_f'");
    }

    // Inserisce i dati grezzi nella tabella messaggio_quest
    gdrcd_query("INSERT INTO messaggio_quest
        (id_messaggio, autore, titolo, location, partecipanti, riassunto, conseguenze, note, valutazioni, tipologia)
        VALUES ($thread_id, '$login_f',
        '" . gdrcd_filter('in', $titolo)    . "',
        '" . gdrcd_filter('in', $location)  . "',
        '" . gdrcd_filter('in', $partec)    . "',
        '" . gdrcd_filter('in', $riassunto) . "',
        '" . gdrcd_filter('in', $cons)      . "',
        '" . gdrcd_filter('in', $note)      . "',
        '" . gdrcd_filter('in', $valu)      . "',
        '" . gdrcd_filter('in', $tipologia) . "')");

    // XP al master in base alla tipologia
    $master_xp = match(true) {
        in_array($tipologia, ['Quest Singola', 'Evento']) => 2,
        $tipologia === 'Quest di Gilda'                    => 1,
        $tipologia === 'Assegnazione Esperienza o Notorietà' => 0,
        default                                            => 3,
    };

    if ($master_xp > 0) {
        gdrcd_query("INSERT INTO Punti (nome, esperienza, data_evento, id_messaggio, commento)
            VALUES ('$login_f', '$master_xp', NOW(), '$thread_id', 'Master della quest')");
        gdrcd_query("UPDATE personaggio SET esperienza = esperienza + $master_xp, esperienza_r = esperienza_r + $master_xp
            WHERE nome = '$login_f'");
    }

    // Shin fisso al master per ogni resoconto pubblicato, indipendente dalla
    // tipologia (a differenza del master_xp sopra, che varia/si azzera per tipo)
    gdrcd_query("INSERT INTO Punti (nome, shin, data_evento, id_messaggio, commento)
        VALUES ('$login_f', '2', NOW(), '$thread_id', 'Master della quest')");
    gdrcd_query("UPDATE personaggio SET shin = shin + 2 WHERE nome = '$login_f'");

    // Punti ai partecipanti (solo se la sezione lo prevede)
    if ((int)$section['punti'] > 0) {
        foreach ($pg_punti as $pg) {
            $pg_nome = trim($pg['nome'] ?? '');
            $pg_exp  = (float)($pg['exp']      ?? 0);
            $pg_shin = (float)($pg['shin']     ?? 0);
            $pg_not  = (int)($pg['notorieta']  ?? 0);
            $pg_mest = (float)($pg['mestiere'] ?? 0);

            if ($pg_nome === '' || ($pg_exp == 0 && $pg_shin == 0 && $pg_not == 0 && $pg_mest == 0)) continue;

            $pg_f = gdrcd_filter('in', $pg_nome);
            gdrcd_query("INSERT INTO Punti (nome, esperienza, notorieta, mestiere, shin, data_evento, id_messaggio, commento)
                VALUES ('$pg_f', '$pg_exp', '$pg_not', '$pg_mest', '$pg_shin', NOW(), '$thread_id', '')");
            gdrcd_query("UPDATE personaggio SET
                esperienza = esperienza + '$pg_exp',
                esperienza_r = esperienza_r + '$pg_exp',
                notorieta = notorieta + '$pg_not',
                esperienza_mestiere = esperienza_mestiere + '$pg_mest',
                shin = shin + '$pg_shin'
                WHERE nome = '$pg_f'");
        }
    }

    notifySocketServer('forum:update', 'global', ['araldo_id' => $araldo_id, 'thread_id' => $thread_id]);

    return $thread_id;
}

/**
 * Genera un riassunto narrativo (max 800 token) chiamando Claude Haiku sui messaggi
 * master (tipo 'M') di una giocata — stesso pattern di chiamata di api_chatbot.php.
 * Usata da api_roleSession.php?op=saveQuestRecap al posto del campo "riassunto"
 * libero del composer manuale nel forum.
 *
 * @return string Riassunto generato, stringa vuota se non ci sono messaggi master
 *                o se la chiamata fallisce (log dell'errore, il salvataggio della
 *                quest prosegue comunque senza bloccarsi).
 */
function generateQuestRiassunto(int $id_role): string {
    $result = gdrcd_query("SELECT mittente, testo FROM chat WHERE id_role = $id_role AND tipo = 'M' ORDER BY ora ASC", 'result');
    $azioni = [];
    while ($row = gdrcd_query($result, 'fetch')) {
        $azioni[] = trim($row['mittente'] . ': ' . strip_tags($row['testo']));
    }
    gdrcd_query($result, 'free');

    if (empty($azioni)) return '';

    $api_key = $GLOBALS['PARAMETERS']['anthropic']['api_key'] ?? '';
    if (empty($api_key)) {
        error_log('[quest_recap] api_key Anthropic non configurata in config.inc.php');
        return '';
    }

    $system = "Sei un narratore che riassume le azioni di una giocata di ruolo (GDR) a partire dalle "
            . "azioni testuali del master. Scrivi un riassunto narrativo in italiano, chiaro e scorrevole, "
            . "che copra TUTTI gli eventi principali nell'ordine in cui sono accaduti, anche se le azioni "
            . "fornite sono molte: non troncare né tralasciare eventi per stare corto, piuttosto scrivi in "
            . "modo più sintetico frase per frase. Non inventare eventi non presenti nel testo fornito. Il "
            . "testo verrà pubblicato in un forum che interpreta il BBCode, non il Markdown: per la "
            . "formattazione usa ESCLUSIVAMENTE tag BBCode (es. [b]testo[/b] per il grassetto, [i]testo[/i] "
            . "per il corsivo, [u]testo[/u] per il sottolineato) — non usare mai gli asterischi ** o * "
            . "tipici del Markdown.";

    $payload = json_encode([
        'model'      => 'claude-haiku-4-5-20251001',
        // 800 tagliava a meta' il riassunto nelle quest con molte azioni master: il
        // modello si fermava esattamente al limite di token, a prescindere da dove
        // fosse arrivato nel racconto. Alzato con margine ampio: resta comunque un
        // riassunto (vedi system prompt), non una trascrizione integrale.
        'max_tokens' => 4000,
        'system'     => $system,
        'messages'   => [
            ['role' => 'user', 'content' => implode("\n\n", $azioni)],
        ],
    ]);

    $ch = curl_init('https://api.anthropic.com/v1/messages');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_HTTPHEADER     => [
            'x-api-key: ' . $api_key,
            'anthropic-version: 2023-06-01',
            'content-type: application/json',
        ],
        CURLOPT_TIMEOUT        => 30,
    ]);

    $response = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    curl_close($ch);

    if ($curlErr) {
        error_log("[quest_recap] curl error: $curlErr");
        return '';
    }
    if ($httpCode !== 200) {
        error_log("[quest_recap] Anthropic API HTTP $httpCode: $response");
        return '';
    }

    $result_data = json_decode($response, true);
    return trim($result_data['content'][0]['text'] ?? '');
}

/**
 * Affilia un personaggio al ruolo base (livello=1) di una razza (tabella
 * gilda, vedi [[project_gilda_razza_naming]]). Centralizza la logica già
 * usata da api_gilda.php?op=joinGuild (scelta razza post-iscrizione, da
 * ScegliRazza.jsx) così che l'iscrizione (api_iscrizione.php?op=register)
 * possa applicare subito la razza scelta nel modulo invece di lasciare il
 * personaggio "Senza razza" fino a un'affiliazione manuale successiva.
 *
 * @return bool false se la razza non ha un ruolo base configurato (gilda non valida)
 */
function gdrcd_affilia_razza_base(string $nome, int $id_gilda): bool {
    $ruolo_base = gdrcd_query("SELECT id_ruolo FROM ruolo WHERE gilda = $id_gilda AND livello = 1 LIMIT 1");
    if (!$ruolo_base) return false;
    $id_ruolo = (int)$ruolo_base['id_ruolo'];

    gdrcd_query("DELETE FROM clgpersonaggioruolo WHERE personaggio = '$nome'");
    gdrcd_query("INSERT INTO clgpersonaggioruolo (personaggio, id_ruolo) VALUES ('$nome', $id_ruolo)");
    gdrcd_query("UPDATE personaggio SET id_gilda = $id_gilda, id_ruolo_gilda = $id_ruolo WHERE nome = '$nome'");

    return true;
}
/************* FINE FORUM / QUEST ******************************/

/************* ACCOUNT MULTI-PERSONAGGIO *************************/
// Introduce un livello "account" (email+password, tabella account) sopra il
// personaggio: un account può possedere più personaggi, con switch rapido
// senza re-inserire le credenziali (vedi api_auth.php?op=switch). I ruoli
// staff (tabella privilegi) restano tecnicamente indicizzati per nome come
// prima — invece di riscrivere tutte le query sparse nel codice che li
// leggono, le scritture (gestione_nomine.inc.php, api_admin.php) propagano
// lo stesso set di privilegi a tutti i personaggi dello stesso account via
// syncPrivilegiAccount(), così il ruolo è di fatto "dell'account" per chi lo
// usa, con un impatto sul codice molto più piccolo che spostare la chiave
// della tabella.

function getAccountId(string $nome): ?int {
    $row = gdrcd_query("SELECT id_account FROM personaggio WHERE nome = '" . gdrcd_filter('in', $nome) . "' LIMIT 1");
    return ($row && $row['id_account'] !== null) ? (int)$row['id_account'] : null;
}

/**
 * Notifica in tempo reale la room socket dell'account di $nome (vedi
 * nodeserver/server.js, join `account:X` in connessione) — usata per far
 * ricalcolare subito ad Hud.jsx il pallino "cambia personaggio" quando
 * succede qualcosa a un fratello non attivo (nuovo DM, azione in una sua
 * giocata), invece di aspettare il prossimo giro di polling. $nome e' il
 * personaggio INTERESSATO dall'evento (destinatario del DM, partecipante
 * alla giocata), non chi lo genera.
 */
function notifyAccountUpdate(string $nome): void {
    $id_account = getAccountId($nome);
    if ($id_account !== null) notifySocketServer('account:update', 'account:' . $id_account);
}

/**
 * Elenco dei personaggi che condividono lo stesso account di $nome (ordinati
 * per ultimo accesso). Vuoto se $nome non ha un account oppure ne è l'unico
 * personaggio (a meno di $includiSe).
 */
function getPersonaggiAccount(string $nome, bool $includiSe = false): array {
    $id_account = getAccountId($nome);
    if ($id_account === null) return [];

    $nomeFiltrato = gdrcd_filter('in', $nome);
    $escludi = $includiSe ? '' : " AND nome != '$nomeFiltrato'";
    $res = gdrcd_query("SELECT nome, url_img_chat, permessi FROM personaggio WHERE id_account = $id_account $escludi ORDER BY ora_entrata DESC", 'result');
    $elenco = [];
    while ($row = gdrcd_query($res, 'fetch')) {
        $elenco[] = $row;
    }
    gdrcd_query($res, 'free');
    return $elenco;
}

/** True se almeno un personaggio dell'account di $nome ha privilegi.admin = 1. */
function accountHaAdmin(string $nome): bool {
    $id_account = getAccountId($nome);
    if ($id_account === null) return false;
    $row = gdrcd_query("SELECT 1 FROM personaggio p JOIN privilegi pr ON pr.nome = p.nome WHERE p.id_account = $id_account AND pr.admin = 1 LIMIT 1");
    return !empty($row);
}

/**
 * Propaga i privilegi appena scritti per $nome a tutti gli altri personaggi
 * dello stesso account, così un ruolo assegnato a un personaggio vale per
 * l'intero account. Se $nome non ha (più) alcun privilegio — riga cancellata
 * da gestione_nomine.inc.php — rimuove la riga anche dai fratelli, invece di
 * lasciarli con un ruolo residuo. Va chiamata dopo ogni scrittura su
 * privilegi fatta a partire da un'azione dell'utente/staff.
 */
function syncPrivilegiAccount(string $nome): void {
    $fratelli = getPersonaggiAccount($nome);
    if (empty($fratelli)) return;

    $nomeFiltrato = gdrcd_filter('in', $nome);
    $sorgente = gdrcd_query("SELECT * FROM privilegi WHERE nome = '$nomeFiltrato' LIMIT 1");
    $valori   = $sorgente ? array_diff_key($sorgente, ['nome' => true]) : null;

    foreach ($fratelli as $fratello) {
        $nomeFratello = gdrcd_filter('in', $fratello['nome']);

        if ($valori === null) {
            gdrcd_query("DELETE FROM privilegi WHERE nome = '$nomeFratello'");
            continue;
        }

        $assegnazioni = [];
        foreach ($valori as $colonna => $valore) {
            $assegnazioni[] = "$colonna = " . ($valore === null ? 'NULL' : "'" . gdrcd_filter('in', (string)$valore) . "'");
        }

        $esiste = gdrcd_query("SELECT 1 FROM privilegi WHERE nome = '$nomeFratello' LIMIT 1");
        if ($esiste) {
            gdrcd_query("UPDATE privilegi SET " . implode(', ', $assegnazioni) . " WHERE nome = '$nomeFratello'");
        } else {
            $valoriSql = implode(', ', array_map(fn($v) => $v === null ? 'NULL' : "'" . gdrcd_filter('in', (string)$v) . "'", $valori));
            gdrcd_query("INSERT INTO privilegi (nome, " . implode(', ', array_keys($valori)) . ") VALUES ('$nomeFratello', $valoriSql)");
        }
    }
}

/**
 * Popola $_SESSION per $nome dopo che l'identità è già stata verificata (la
 * password per il login in api_auth.php?op=login, l'appartenenza allo stesso
 * account per api_auth.php?op=switch) — centralizza il blocco che prima
 * viveva solo dentro il login, ora condiviso anche dallo switch personaggio.
 *
 * @return array{success: bool, message?: string, redirect?: string}
 */
function loginCharacterSession(string $nome): array {
    global $PARAMETERS;

    $nomeFiltrato = gdrcd_filter('in', $nome);
    $record = gdrcd_query("SELECT
            personaggio.id_account, personaggio.id_gilda, personaggio.ctnews_letto,
            personaggio.nome, personaggio.cognome, personaggio.permessi, personaggio.esilio,
            personaggio.sesso, personaggio.ultima_mappa, personaggio.ultimo_luogo,
            personaggio.id_razza, personaggio.id_mestiere, personaggio.id_ruolo_mestiere,
            personaggio.ultimo_messaggio, personaggio.blocca_media, personaggio.ora_uscita,
            personaggio.suono_dm, personaggio.suono_chat, personaggio.suono_scheda,
            razza.sing_m, razza.sing_f, razza.icon AS url_img_razza,
            privilegi.admin, privilegi.moderatore, privilegi.master,
            privilegi.guida, privilegi.capomestiere, privilegi.capogilda, privilegi.grafico
        FROM personaggio
        LEFT JOIN razza     ON personaggio.id_razza = razza.id_razza
        LEFT JOIN privilegi ON personaggio.nome = privilegi.nome
        WHERE personaggio.nome = '$nomeFiltrato' LIMIT 1");

    if (empty($record)) {
        return ['success' => false, 'message' => 'Personaggio non trovato.'];
    }

    if (isPgCancellato($record['permessi'])) {
        return ['success' => false, 'message' => 'Personaggio non disponibile.'];
    }

    if (!empty($record['esilio']) && strtotime($record['esilio']) > time()) {
        return ['success' => false, 'message' => 'Il tuo personaggio è attualmente in esilio.'];
    }

    $_SESSION['magic']               = ($record['id_mestiere'] == 3 ? 1 : 0);
    $_SESSION['custode']             = ($record['id_gilda'] == 4 ? 1 : 0);
    $_SESSION['login']               = $record['nome'];
    $_SESSION['id_account']          = (int)$record['id_account'];
    $_SESSION['cognome']             = $record['cognome'];
    $_SESSION['permessi']            = $record['permessi'];
    $_SESSION['sesso']               = $record['sesso'];
    $_SESSION['admin']               = $record['admin'];
    $_SESSION['capogilda']           = $record['capogilda'];
    $_SESSION['capomestiere']        = $record['capomestiere'];
    $_SESSION['master']              = $record['master'];
    $_SESSION['moderatore']          = $record['moderatore'];
    $_SESSION['guida']               = $record['guida'];
    $_SESSION['grafico']             = $record['grafico'];
    $_SESSION['ctnews_letto']        = $record['ctnews_letto'];
    $_SESSION['user']                = 1;
    $_SESSION['blocca_media']        = $record['blocca_media'];
    $_SESSION['suono_dm']            = (int)($record['suono_dm']     ?? 1);
    $_SESSION['suono_chat']          = (int)($record['suono_chat']   ?? 1);
    $_SESSION['suono_scheda']        = (int)($record['suono_scheda'] ?? 1);
    $_SESSION['ultima_uscita']       = $record['ora_uscita'];
    $_SESSION['razza']               = ($record['sesso'] == 'f') ? $record['sing_f'] : $record['sing_m'];
    $_SESSION['mestiere']            = $record['id_mestiere'];
    $_SESSION['img_razza']           = $record['url_img_razza'];
    $_SESSION['id_razza']            = $record['id_razza'];
    $_SESSION['mappa']               = (empty($record['ultima_mappa'])) ? 1 : $record['ultima_mappa'];
    $_SESSION['luogo']               = (empty($record['ultimo_luogo'])) ? -1 : $record['ultimo_luogo'];
    $_SESSION['tag']                 = '';
    $_SESSION['last_message']        = 0;
    $_SESSION['last_istant_message'] = $record['ultimo_messaggio'];

    $_SESSION['gilda']     = '';
    $_SESSION['img_gilda'] = '';
    $res = gdrcd_query("SELECT ruolo.gilda, ruolo.immagine
        FROM ruolo JOIN clgpersonaggioruolo ON clgpersonaggioruolo.id_ruolo = ruolo.id_ruolo
        WHERE clgpersonaggioruolo.personaggio = '$nomeFiltrato'", 'result');
    while ($row = gdrcd_query($res, 'fetch')) {
        $_SESSION['gilda']     .= ',*' . $row['gilda'] . '*';
        $_SESSION['img_gilda'] .= $row['immagine'] . ',';
    }
    gdrcd_query($res, 'free');

    $remote_addr = $_SERVER['REMOTE_ADDR'];
    if ($PARAMETERS['mode']['log_back_location'] == 'OFF') {
        $_SESSION['luogo'] = '-1';
        gdrcd_query("UPDATE personaggio SET ora_entrata = NOW(), ultimo_luogo='-1', ultimo_refresh = NOW(), last_ip = '$remote_addr', is_invisible = 0 WHERE nome = '$nomeFiltrato'");
        notifySocketServer('users:update', 'loc:-1');
    } else {
        gdrcd_query("UPDATE personaggio SET ora_entrata = NOW(), ultimo_refresh = NOW(), last_ip = '$remote_addr', is_invisible = 0 WHERE nome = '$nomeFiltrato'");
        notifySocketServer('users:update', 'loc:' . (int)$_SESSION['luogo']);
    }
    notifySocketServer('presenti:update', 'global');

    // Da qui in poi $nome e' di nuovo il personaggio attivo: le sue giocate
    // aperte contano come "viste" (vedi getPersonaggioHaGiocataInAttesa),
    // cosi' il pallino sullo switcher sparisce per lui finche' non arriva
    // davvero qualcosa di nuovo dopo questo momento.
    segnaGiocateVisteDaLogin($nomeFiltrato);

    $redirect = ($PARAMETERS['mode']['log_back_location'] == 'OFF')
        ? 'main.php?page=mappaclick&map_id=' . (int)$_SESSION['mappa']
        : 'main.php?dir=' . (int)$_SESSION['luogo'];

    return ['success' => true, 'redirect' => $redirect];
}

/**
 * Notifiche "da non perdere" per un personaggio non attualmente loggato:
 * messaggi privati e giocate aperte in attesa di una risposta — usato per
 * mostrare un pallino sul pulsante "cambia personaggio" quando arriva
 * qualcosa per un fratello dell'account diverso da quello attivo (vedi
 * api_auth.php op=characters). Query parametrizzate sul nome invece che su
 * $_SESSION, perché il personaggio sibling non ha una sessione propria da
 * leggere.
 *
 * Esclusi volutamente:
 * - chat off (richiesto dall'utente: troppo rumoroso, non "urgente" quanto
 *   un turno di gioco in attesa);
 * - il forum: can_access_section() decide la visibilità delle sezioni
 *   leggendo $_SESSION (razza/gilda/mestiere/ruoli dell'utente loggato) e
 *   non ha un equivalente "per nome" — replicarla qui rischierebbe di dare
 *   risultati sbagliati invece di limitarsi a ometterla.
 */
function getPersonaggioHaNotifiche(string $nome): bool {
    $n = gdrcd_filter('in', $nome);

    $msgIndividuali = (int)gdrcd_query("
        SELECT COUNT(*) AS cnt FROM conversazioni_individuali c
        WHERE c.utente_nome = '$n' AND c.lettura = 0
          AND EXISTS (
              SELECT 1 FROM sms s
              WHERE s.id_conversazione = c.id_conversazione
                AND s.mittente_nome != s.destinatario_nome
          )
    ")['cnt'];
    $msgGruppo = (int)gdrcd_query("
        SELECT COUNT(*) AS cnt FROM partecipazione_gruppo pg
        WHERE pg.utente_nome = '$n' AND pg.lettura = 0
          AND EXISTS (
              SELECT 1 FROM sms s
              WHERE s.gruppo_id = pg.gruppo_id
                AND s.is_globale = 0
          )
    ")['cnt'];
    if ($msgIndividuali + $msgGruppo > 0) return true;

    return getPersonaggioHaGiocataInAttesa($nome);
}

/**
 * Vero se $nome ha gia' inviato la propria azione nel turno corrente di una
 * giocata ancora aperta (role_session_players.sent = 1 — lo stesso flag che
 * il gioco usa per bloccare "due azioni nello stesso turno", vedi
 * api_chat.php op=new_chat_message) E qualcun altro ha risposto DOPO quella
 * azione, cosa che $nome non ha ancora "visto" (vedi role_session_seen,
 * aggiornata in loginCharacterSession() ad ogni login/switch verso $nome —
 * tornare sul personaggio conta come averlo visto, anche senza aprire la
 * chat). Tipi P/M/C: sono gli unici che fanno scattare checkTurnEnd() nel
 * codice di invio (chat_functions.inc.php), cioe' i soli messaggi che il
 * gioco stesso considera "un'azione di turno" — non 'A' (azioni "+", libere
 * e non legate alla chiusura del turno), ne' System/sussurri.
 */
function getPersonaggioHaGiocataInAttesa(string $nome): bool {
    $n = gdrcd_filter('in', $nome);

    return (int)gdrcd_query("
        SELECT COUNT(*) AS n
        FROM role_session_players rsp
        INNER JOIN role_sessions rs ON rsp.id_role = rs.id_role
        LEFT JOIN role_session_seen seen ON seen.id_role = rsp.id_role AND seen.pg_name = rsp.pg_name
        WHERE rsp.pg_name = '$n'
          AND rsp.end IS NULL
          AND rs.end IS NULL
          AND rsp.sent = 1
          AND EXISTS (
              SELECT 1 FROM chat c
              WHERE c.id_role = rsp.id_role
                AND c.tipo IN ('P', 'M', 'C')
                AND c.mittente != rsp.pg_name
                AND c.ora > COALESCE((
                    SELECT MAX(c2.ora) FROM chat c2
                    WHERE c2.id_role = rsp.id_role AND c2.mittente = rsp.pg_name AND c2.tipo IN ('P', 'M', 'C')
                ), rs.start)
                AND c.ora > COALESCE(seen.last_seen_at, rs.start)
          )
    ")['n'] > 0;
}

/**
 * Segna come "viste" tutte le giocate attive di $nome al momento del login/
 * switch verso di lui (vedi getPersonaggioHaGiocataInAttesa sopra) — un solo
 * INSERT...SELECT invece di una riga per ogni giocata, utile perche' un
 * personaggio puo' avere piu' giocate aperte in stanze diverse insieme.
 */
function segnaGiocateVisteDaLogin(string $nome): void {
    $n = gdrcd_filter('in', $nome);
    gdrcd_query("
        INSERT INTO role_session_seen (id_role, pg_name, last_seen_at)
        SELECT rsp.id_role, '$n', NOW()
        FROM role_session_players rsp
        INNER JOIN role_sessions rs ON rsp.id_role = rs.id_role
        WHERE rsp.pg_name = '$n' AND rsp.end IS NULL AND rs.end IS NULL
        ON DUPLICATE KEY UPDATE last_seen_at = NOW()
    ");
}
/************* FINE ACCOUNT MULTI-PERSONAGGIO *********************/
?>