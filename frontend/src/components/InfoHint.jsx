/**
 * InfoHint.jsx — icona "i" con mini-guida a comparsa per i campi che
 * accettano HTML/CSS/script libero (vedi SandboxedHtml.jsx: background,
 * storia, dice di sé, off, particolari, note_fato, contenuto affetti).
 *
 * Riusa le classi globali .help-animated/.tooltip-animated già esistenti
 * (Scheda.jsx, IncrementoParametri.jsx) invece di introdurre un nuovo
 * stile di tooltip. Quelle sono pensate per il solo :hover (desktop); qui
 * si aggiunge l'apertura al tap tramite la classe .is-open (vedi
 * _scheda.scss), indispensabile su mobile dove l'hover non esiste.
 */

import { useState, useRef, useEffect } from 'react'

export const HTML_FIELD_HINT =
    'Questo campo accetta HTML libero (anche immagini o iframe). ' +
    'Il contenuto viene mostrato in un\'anteprima isolata: resta sicura anche se qualcuno vi scrive codice non attendibile.'

export default function InfoHint({ text = HTML_FIELD_HINT }) {
    const [open, setOpen] = useState(false)
    const wrapRef = useRef(null)

    useEffect(() => {
        if (!open) return
        const closeIfOutside = (e) => {
            if (wrapRef.current && !wrapRef.current.contains(e.target)) setOpen(false)
        }
        const closeOnEscape = (e) => { if (e.key === 'Escape') setOpen(false) }
        document.addEventListener('pointerdown', closeIfOutside)
        document.addEventListener('keydown', closeOnEscape)
        return () => {
            document.removeEventListener('pointerdown', closeIfOutside)
            document.removeEventListener('keydown', closeOnEscape)
        }
    }, [open])

    return (
        <span ref={wrapRef} style={{ position: 'relative', display: 'inline-block' }}>
            <span
                className="help-animated"
                role="button"
                tabIndex={0}
                aria-expanded={open}
                aria-label="Informazioni sul campo"
                onClick={(e) => { e.stopPropagation(); setOpen(o => !o) }}
                onKeyDown={(e) => {
                    if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); e.stopPropagation(); setOpen(o => !o) }
                }}
            >i</span>
            <div className={`tooltip-animated tooltip-animated--wide${open ? ' is-open' : ''}`}>
                {text}
            </div>
        </span>
    )
}
