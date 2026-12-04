<?php
/**
 * gestione_news.inc.php — Pannello admin/master/moderatore per pubblicare news
 *
 * Solo inserimento (nessuna modifica/cancellazione, non richiesta): form
 * titolo+testo che pubblica via pages/api_news.php?op=create, elenco delle
 * news esistenti sotto per riferimento. Submit gestito da includes/news_admin.js
 * (fetch, niente reload PHP per ogni pubblicazione).
 */

require_once(__DIR__ . '/../includes/custom_functions.inc.php');

add_script('/includes/news_admin.js');

if (!hasPermesso($_SESSION, ['admin', 'master', 'moderatore'])) {
    echo '<div class="error">' . gdrcd_filter('out', $MESSAGE['error']['not_allowed']) . '</div>';
    return;
}

$result = gdrcd_query("SELECT id, titolo, creato_da, creato_il FROM news ORDER BY id DESC", 'result');
$news = [];
while ($row = gdrcd_query($result, 'fetch')) $news[] = $row;
gdrcd_query($result, 'free');
?>

<!-- ── Topbar ─────────────────────────────────────────────────── -->
<div class="gp-topbar">
    <div class="gp-topbar__left">
        <button type="button" class="gp-back" title="Indietro" onclick="history.back()">
            <i class="fa-solid fa-chevron-left"></i>
        </button>
    </div>
</div>

<!-- ── Nuova news ─────────────────────────────────────────────── -->
<div class="gp-form-box">
    <h2>Pubblica una news</h2>
    <form id="newsForm">
        <label for="newsTitolo">Titolo</label>
        <input type="text" id="newsTitolo" name="titolo" class="gdr-input" maxlength="255" required>

        <label for="newsTesto">Testo</label>
        <textarea id="newsTesto" name="testo" class="gdr-input" rows="6" required></textarea>

        <button type="submit" class="btn btn--primary">Pubblica</button>
        <span id="newsFormMsg"></span>
    </form>
</div>

<!-- ── Elenco news pubblicate ─────────────────────────────────── -->
<div class="gp-list">
    <table id="newsTable" class="gp-table--news">
        <thead>
            <tr>
                <th>Titolo</th>
                <th>Pubblicata da</th>
                <th>Data</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($news as $n): ?>
            <tr>
                <td><?= gdrcd_filter('out', $n['titolo']) ?></td>
                <td><?= gdrcd_filter('out', $n['creato_da']) ?></td>
                <td><?= date('d/m/Y H:i', strtotime($n['creato_il'])) ?></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>
