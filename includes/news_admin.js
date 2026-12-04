/**
 * news_admin.js — Submit del form di pubblicazione news (gestione_news.inc.php)
 */
(function () {
    const form = document.getElementById('newsForm');
    if (!form) return;

    form.addEventListener('submit', async function (e) {
        e.preventDefault();
        const msg = document.getElementById('newsFormMsg');
        const titolo = document.getElementById('newsTitolo').value.trim();
        const testo = document.getElementById('newsTesto').value.trim();
        if (!titolo || !testo) return;

        msg.textContent = 'Pubblicazione in corso...';

        try {
            const res = await fetch('/pages/api_news.php?op=create', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ titolo, testo }),
            });
            const data = await res.json();
            if (data.success) {
                msg.textContent = 'Pubblicata!';
                form.reset();
                setTimeout(() => window.location.reload(), 600);
            } else {
                msg.textContent = data.message || 'Errore nella pubblicazione';
            }
        } catch (err) {
            msg.textContent = 'Errore di rete';
        }
    });
})();
