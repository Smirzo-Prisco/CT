/**
 * News.jsx — Archivio news (Uffici -> News).
 *
 * Elenco completo e persistente delle news pubblicate (pages/api_news.php
 * ?op=list), piu' recenti prima. La scoperta "in tempo reale" e' affidata al
 * modale automatico (NewsModal.jsx, montato globalmente); questa pagina serve
 * solo per la consultazione volontaria di quanto gia' pubblicato.
 *
 * @author Crystal Tokyo Dev
 */

import { useState, useEffect } from 'react'

function navigate(url) {
    if (window.CT?.navigate) window.CT.navigate(url)
    else window.top.location.href = url
}

function formatDate(dateString) {
    const d = new Date(dateString.replace(' ', 'T'))
    if (isNaN(d)) return dateString
    return d.toLocaleDateString('it-IT', { year: 'numeric', month: 'long', day: 'numeric' })
}

export default function News() {
    const [news, setNews] = useState([])
    const [loading, setLoading] = useState(true)

    useEffect(() => {
        fetch('/pages/api_news.php?op=list')
            .then(res => res.json())
            .then(data => { if (data.success) setNews(data.news) })
            .finally(() => setLoading(false))
    }, [])

    return (
        <div className="news-page">
            <div className="link_back link_back--left">
                <button onClick={() => navigate('main.php?page=uffici')}>← Torna indietro</button>
            </div>

            <div className="news-page__title">News</div>

            {loading && <div className="news-page__empty">Caricamento…</div>}
            {!loading && news.length === 0 && <div className="news-page__empty">Nessuna news pubblicata.</div>}

            <div className="news-page__list">
                {news.map(n => (
                    <article key={n.id} className="news-page__item">
                        <h2>{n.titolo}</h2>
                        <div className="news-page__meta">{formatDate(n.creatoIl)}</div>
                        <div className="news-page__body" dangerouslySetInnerHTML={{ __html: n.testo }} />
                    </article>
                ))}
            </div>
        </div>
    )
}
