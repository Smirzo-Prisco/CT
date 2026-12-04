<?php
/**
 * api_news.php — API JSON per la sezione News
 *
 * Endpoint:
 *   ?op=list     — Elenco completo delle news (per la pagina Uffici -> News)
 *   ?op=unread   — Solo le news pubblicate dopo l'ultima lettura del pg
 *                  (per il modale automatico in apertura)
 *   ?op=markRead — Segna come lette tutte le news esistenti per il pg corrente
 *   ?op=create   — Pubblica una nuova news (solo staff)
 *
 * @author Crystal Tokyo Dev
 */

session_start();
header('Content-Type: application/json');

require_once(__DIR__ . '/../includes/required.php');
require_once(__DIR__ . '/../includes/custom_functions.inc.php');
$handleDBConnection = gdrcd_connect();

if (empty($_SESSION['login'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Non autenticato']);
    exit;
}

$op    = $_GET['op'] ?? '';
$data  = json_decode(file_get_contents('php://input'), true) ?? [];
$login = gdrcd_filter('in', $_SESSION['login']);

switch ($op) {

    // -------------------------------------------------------------------------
    // LIST — elenco completo, piu' recenti prima
    // -------------------------------------------------------------------------
    case 'list':
        $result = gdrcd_query("SELECT id, titolo, testo, creato_da, creato_il FROM news ORDER BY id DESC", 'result');
        $news = [];
        while ($row = gdrcd_query($result, 'fetch')) {
            $news[] = [
                'id'        => (int)$row['id'],
                'titolo'    => $row['titolo'],
                'testo'     => gdrcd_bbcoder(gdrcd_filter('out', $row['testo'])),
                'creatoDa'  => $row['creato_da'],
                'creatoIl'  => $row['creato_il'],
            ];
        }
        gdrcd_query($result, 'free');
        echo json_encode(['success' => true, 'news' => $news]);
        break;

    // -------------------------------------------------------------------------
    // UNREAD — news pubblicate dopo l'ultima lettura di questo pg
    // -------------------------------------------------------------------------
    case 'unread':
        $ultima_letta = (int)(gdrcd_query("SELECT ultima_news_letta FROM personaggio WHERE nome = '$login'")['ultima_news_letta'] ?? 0);

        $result = gdrcd_query("SELECT id, titolo, testo, creato_da, creato_il FROM news WHERE id > $ultima_letta ORDER BY id ASC", 'result');
        $news = [];
        while ($row = gdrcd_query($result, 'fetch')) {
            $news[] = [
                'id'        => (int)$row['id'],
                'titolo'    => $row['titolo'],
                'testo'     => gdrcd_bbcoder(gdrcd_filter('out', $row['testo'])),
                'creatoDa'  => $row['creato_da'],
                'creatoIl'  => $row['creato_il'],
            ];
        }
        gdrcd_query($result, 'free');
        echo json_encode(['success' => true, 'news' => $news]);
        break;

    // -------------------------------------------------------------------------
    // MARKREAD — segna lette tutte le news esistenti per il pg corrente
    // -------------------------------------------------------------------------
    case 'markRead':
        $max_id = (int)(gdrcd_query("SELECT COALESCE(MAX(id), 0) as max_id FROM news")['max_id'] ?? 0);
        gdrcd_query("UPDATE personaggio SET ultima_news_letta = $max_id WHERE nome = '$login'");
        echo json_encode(['success' => true]);
        break;

    // -------------------------------------------------------------------------
    // CREATE — pubblica una nuova news (solo staff)
    // -------------------------------------------------------------------------
    case 'create':
        if (!hasPermesso($_SESSION, ['admin', 'master', 'moderatore'])) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Accesso negato']);
            exit;
        }

        $titolo = trim((string)($data['titolo'] ?? ''));
        $testo  = trim((string)($data['testo'] ?? ''));

        if ($titolo === '' || $testo === '') {
            echo json_encode(['success' => false, 'message' => 'Titolo e testo sono obbligatori']);
            exit;
        }

        $titolo_f = gdrcd_filter('in', $titolo);
        $testo_f  = gdrcd_filter('in', $testo);
        gdrcd_query("INSERT INTO news (titolo, testo, creato_da) VALUES ('$titolo_f', '$testo_f', '$login')");

        echo json_encode(['success' => true]);
        break;

    default:
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Operazione non valida']);
}
