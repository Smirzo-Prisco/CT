/**
 * NuovoPersonaggio.jsx — Aggiunge un personaggio al proprio account.
 *
 * Form breve rispetto alla registrazione pubblica (public/_modals.php):
 * email e password sono già quelle dell'account loggato, qui cambiano solo
 * nome, genere, razza e mestiere. Limite personaggi e nome già in uso sono
 * verificati lato server (api_iscrizione.php?op=register_character).
 *
 * @author Crystal Tokyo Dev
 */

import { useState, useEffect } from 'react'

function navigate(url) {
    if (window.CT?.navigate) window.CT.navigate(url)
    else window.top.location.href = url
}

export default function NuovoPersonaggio() {
    const [razze, setRazze]       = useState([])
    const [mestieri, setMestieri] = useState([])

    const [nome, setNome]         = useState('')
    const [cognome, setCognome]   = useState('')
    const [genere, setGenere]     = useState('m')
    const [razza, setRazza]       = useState('0')
    const [mestiere, setMestiere] = useState('0')

    const [error, setError]       = useState(null)
    const [result, setResult]     = useState(null) // { nome, gilda_nome, mestiere_nome }
    const [submitting, setSubmitting] = useState(false)
    const [switching, setSwitching]   = useState(false)

    useEffect(() => {
        fetch('/pages/api_iscrizione.php?op=options')
            .then(r => r.json())
            .then(d => { if (d.success) { setRazze(d.razze ?? []); setMestieri(d.mestieri ?? []) } })
            .catch(() => {})
    }, [])

    const handleSubmit = async (e) => {
        e.preventDefault()
        setError(null)
        setSubmitting(true)
        try {
            const res = await fetch('/pages/api_iscrizione.php?op=register_character', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ nome, cognome, genere, razza, mestiere }),
            })
            const data = await res.json()
            if (data.success) setResult(data)
            else setError(data.message || 'Impossibile creare il personaggio.')
        } catch {
            setError('Errore di connessione — riprova.')
        } finally {
            setSubmitting(false)
        }
    }

    const handleEnterNow = async () => {
        if (switching) return
        setSwitching(true)
        try {
            const res = await fetch('/pages/api_auth.php?op=switch', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ nome: result.nome }),
            })
            const data = await res.json()
            if (data.success) { window.top.location.href = data.redirect || '/'; return }
        } catch { /* ignora, resta sulla pagina */ }
        setSwitching(false)
    }

    return (
        <div className="pagina_user_cambio_pass">
            <div className="link_back link_back--left">
                <button onClick={() => navigate('main.php?page=uffici')}>← Torna indietro</button>
            </div>

            <div className="page_title">
                <h2>Nuovo personaggio</h2>
            </div>

            <div className="page_body" style={{ fontFamily: 'DejaVu Sans', fontSize: '12px', color: '#8f8f8f' }}>
                <div className="panels_box">
                    <div className="form_gioco">

                        {result ? (
                            <>
                                <p>Personaggio <strong>{result.nome}</strong> creato con successo!</p>
                                {result.gilda_nome && <p>Razza: {result.gilda_nome}</p>}
                                {result.mestiere_nome && <p>Mestiere: {result.mestiere_nome}</p>}
                                <div className="form_submit">
                                    <input type="submit" value={switching ? 'Attendi…' : 'Entra subito con questo personaggio'} disabled={switching} onClick={handleEnterNow} />
                                </div>
                            </>
                        ) : (
                            <form onSubmit={handleSubmit}>
                                <div className="form_label">Nome personaggio <small>(max 20 caratteri)</small></div>
                                <div className="form_field">
                                    <input value={nome} onChange={e => setNome(e.target.value)} maxLength={20} required autoComplete="off" />
                                </div>

                                <div className="form_label">Cognome <small>(opzionale)</small></div>
                                <div className="form_field">
                                    <input value={cognome} onChange={e => setCognome(e.target.value)} maxLength={20} autoComplete="off" />
                                </div>

                                <div className="form_label">Genere</div>
                                <div className="form_field">
                                    <select value={genere} onChange={e => setGenere(e.target.value)}>
                                        <option value="m">Maschio</option>
                                        <option value="f">Femmina</option>
                                    </select>
                                </div>

                                <div className="form_label">Razza</div>
                                <div className="form_field">
                                    <select value={razza} onChange={e => setRazza(e.target.value)}>
                                        <option value="0">Decidi poi</option>
                                        {razze.map(r => <option key={r.id} value={r.id}>{r.nome}</option>)}
                                    </select>
                                </div>

                                <div className="form_label">Mestiere</div>
                                <div className="form_field">
                                    <select value={mestiere} onChange={e => setMestiere(e.target.value)}>
                                        <option value="0">Decidi poi</option>
                                        {mestieri.map(m => <option key={m.id} value={m.id}>{m.nome}</option>)}
                                    </select>
                                </div>

                                <div className="form_submit">
                                    <input type="submit" value={submitting ? 'Attendi…' : 'Crea personaggio'} disabled={submitting} />
                                </div>
                            </form>
                        )}

                        {error && <div className="error">{error}</div>}
                    </div>
                </div>
            </div>
        </div>
    )
}
