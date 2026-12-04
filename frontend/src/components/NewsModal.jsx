/**
 * NewsModal.jsx — Modale automatico per le news non lette.
 *
 * Montato una volta in header.inc.php (stesso pattern di NotificationPopup).
 * Al mount chiede pages/api_news.php?op=unread: se il pg ha news pubblicate
 * dopo la sua ultima lettura, le mostra tutte in un modale bloccante (resta
 * aperto finche' non viene chiuso a mano — a differenza del toast Popup,
 * qui l'informazione non va persa se l'utente non nota nulla). Alla chiusura,
 * op=markRead segna tutte le news esistenti come lette per questo pg.
 *
 * @author Crystal Tokyo Dev
 */

import { useState, useEffect } from 'react'
import { createPortal } from 'react-dom'
import styles from './NewsModal.module.css'

function navigate(url) {
    if (window.CT?.navigate) window.CT.navigate(url)
    else window.top.location.href = url
}

function formatDate(dateString) {
    const d = new Date(dateString.replace(' ', 'T'))
    if (isNaN(d)) return dateString
    return d.toLocaleDateString('it-IT', { year: 'numeric', month: 'long', day: 'numeric' })
}

export default function NewsModal() {
    const [news, setNews] = useState([])
    const [visible, setVisible] = useState(false)

    useEffect(() => {
        fetch('/pages/api_news.php?op=unread')
            .then(res => res.json())
            .then(data => {
                if (data.success && data.news.length > 0) {
                    setNews(data.news)
                    setVisible(true)
                }
            })
            .catch(() => {})
    }, [])

    const close = () => {
        setVisible(false)
        fetch('/pages/api_news.php?op=markRead', { method: 'POST' }).catch(() => {})
    }

    const goToNews = () => {
        close()
        navigate('main.php?page=news')
    }

    if (!visible) return null

    return createPortal(
        <div className={styles.backdrop}>
            <div className={styles.modal} role="dialog" aria-modal="true" aria-label="Novità">
                <div className={styles.header}>
                    <i className="fa-solid fa-newspaper" />
                    <h2>Novità</h2>
                </div>

                <p className={styles.hint}>
                    Trovi sempre tutte le novità in{' '}
                    <a href="main.php?page=news" onClick={e => { e.preventDefault(); goToNews() }}>
                        Uffici &rarr; News
                    </a>
                </p>

                <div className={styles.list}>
                    {news.map(n => (
                        <article key={n.id} className={styles.item}>
                            <h3>{n.titolo}</h3>
                            <div className={styles.meta}>{formatDate(n.creatoIl)}</div>
                            <div className={styles.body} dangerouslySetInnerHTML={{ __html: n.testo }} />
                        </article>
                    ))}
                </div>

                <button type="button" className={styles.close} onClick={close}>
                    Chiudi
                </button>
            </div>
        </div>,
        document.body
    )
}
