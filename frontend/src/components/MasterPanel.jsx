/**
 * MasterPanel.jsx — Pannello master separato dalla chat GDR.
 *
 * Overlay React con portal su document.body, distinto dal pannello comune.
 * Richiede isStaff=true (visibilità controllata da ChatShell).
 *
 * Sezioni:
 *   - Chiudi turno
 *   - Modifica Personaggio: carica/salva note_fato, particolari, salute, integrita, notorieta
 *   - Gestione PNG: creazione con tutti i parametri + attacco con sistema combattimento
 *   - Attacchi PNG in sospeso: risposta dado/subisce per conto dei PNG
 *
 * API usate (tutte su pages/api_chat.php):
 *   getPgList, getPgData, savePgData, newMasterPng, newMasterPngAttack,
 *   pending_attacks_png, risposta_immediata_png
 * API esterna: pages/api_roleSession.php?op=getPngRolePlaying (lista PNG attivi)
 *              pages/api_roleSession.php?op=getRolePgs (lista PG per target selector)
 *
 * CSS: eredita le classi .gdr-* da chat.css (già caricato con la chat).
 *
 * @author Crystal Tokyo Dev
 */

import { useState, useEffect, useRef, useCallback } from 'react'
import { createPortal } from 'react-dom'
import InfoHint from './InfoHint'

// ── Modifica Personaggio ──────────────────────────────────────────────────────

function ModificaPG() {
    const [pgList, setPgList]     = useState([])
    const [selectedPg, setSelectedPg] = useState('')
    const [form, setForm]         = useState({ note_fato: '', particolari: '', salute: 0, integrita: 0, notorieta: 0 })
    const [loading, setLoading]   = useState(false)
    const [saving, setSaving]     = useState(false)
    const [msg, setMsg]           = useState('')

    // Carica la lista PG al mount
    useEffect(() => {
        fetch('pages/api_chat.php?op=getPgList')
            .then(r => r.json())
            .then(d => { if (d.success) setPgList(d.pgs) })
    }, [])

    function loadPg(name) {
        setSelectedPg(name)
        setMsg('')
        if (!name) return
        setLoading(true)
        fetch(`pages/api_chat.php?op=getPgData&pg=${encodeURIComponent(name)}`)
            .then(r => r.json())
            .then(d => {
                if (d.success) setForm(d.data)
                setLoading(false)
            })
    }

    function save() {
        setSaving(true)
        setMsg('')
        fetch('pages/api_chat.php?op=savePgData', {
            method:  'POST',
            headers: { 'Content-Type': 'application/json' },
            body:    JSON.stringify({ pg: selectedPg, ...form }),
        })
            .then(r => r.json())
            .then(d => { setMsg(d.message ?? ''); setSaving(false) })
    }

    return (
        <div className="gdr-card">
            <div className="gdr-card-title">Modifica Personaggio</div>
            <div className="gdr-form-group">
                <label className="gdr-label">Personaggio</label>
                <select className="gdr-select" value={selectedPg}
                    onChange={e => loadPg(e.target.value)}>
                    <option value="">-- seleziona --</option>
                    {pgList.map(pg => <option key={pg} value={pg}>{pg}</option>)}
                </select>
            </div>
            {loading && <p style={{ fontSize: '12px', color: '#8f8f8f' }}>Caricamento…</p>}
            {selectedPg && !loading && (
                <>
                    <div className="gdr-form-group">
                        <label className="gdr-label">Note del Fato <InfoHint /></label>
                        <textarea className="gdr-textarea" rows={3} value={form.note_fato ?? ''}
                            onChange={e => setForm(f => ({ ...f, note_fato: e.target.value }))} />
                    </div>
                    <div className="gdr-form-group">
                        <label className="gdr-label">Particolari <InfoHint /></label>
                        <textarea className="gdr-textarea" rows={3} value={form.particolari ?? ''}
                            onChange={e => setForm(f => ({ ...f, particolari: e.target.value }))} />
                    </div>
                    <div className="gdr-form-group">
                        <label className="gdr-label">Salute</label>
                        <input className="gdr-input" type="number" min={0} value={form.salute ?? 0}
                            onChange={e => setForm(f => ({ ...f, salute: e.target.value }))} />
                    </div>
                    <div className="gdr-form-group">
                        <label className="gdr-label">Integrità (0–100)</label>
                        <input className="gdr-input" type="number" min={0} max={100} value={form.integrita ?? 0}
                            onChange={e => setForm(f => ({ ...f, integrita: e.target.value }))} />
                    </div>
                    <div className="gdr-form-group">
                        <label className="gdr-label">Notorietà (0–100)</label>
                        <input className="gdr-input" type="number" min={0} max={100} value={form.notorieta ?? 0}
                            onChange={e => setForm(f => ({ ...f, notorieta: e.target.value }))} />
                    </div>
                    <button className="gdr-button" onClick={save} disabled={saving}>
                        {saving ? 'Salvataggio…' : 'Salva'}
                    </button>
                    {msg && <p style={{ color: '#8cba8c', marginTop: '6px', fontSize: '12px' }}>{msg}</p>}
                </>
            )}
        </div>
    )
}

// ── Crea PNG ──────────────────────────────────────────────────────────────────

function CreaPng() {
    const [newPng, setNewPng] = useState({ pngName: '', salute: 100, destrezza: '', potere: '', mente: '', tempra: '' })
    const [creating, setCreating]   = useState(false)
    const [createMsg, setCreateMsg] = useState('')

    function createPng() {
        if (!newPng.pngName.trim()) { setCreateMsg('Inserire il nome del PNG.'); return }
        setCreating(true)
        setCreateMsg('')
        fetch('pages/api_chat.php?op=newMasterPng', {
            method:  'POST',
            headers: { 'Content-Type': 'application/json' },
            body:    JSON.stringify(newPng),
        })
            .then(r => r.json())
            .then(d => {
                setCreateMsg(d.message ?? '')
                setCreating(false)
                if (d.success) {
                    setNewPng({ pngName: '', salute: 100, destrezza: '', potere: '', mente: '', tempra: '' })
                    window.dispatchEvent(new CustomEvent('png-created'))
                }
            })
    }

    return (
        <div className="gdr-card">
            <div className="gdr-card-title">Crea PNG</div>
            <div className="gdr-form-group">
                <label className="gdr-label">Nome PNG</label>
                <input className="gdr-input" value={newPng.pngName} placeholder="Nome PNG"
                    onChange={e => setNewPng(f => ({ ...f, pngName: e.target.value }))} />
            </div>
            <div className="gdr-form-group">
                <label className="gdr-label">Salute</label>
                <input className="gdr-input" type="number" min={1} max={200} value={newPng.salute}
                    onChange={e => setNewPng(f => ({ ...f, salute: +e.target.value }))} />
            </div>
            <div className="gdr-form-group">
                <label className="gdr-label">Destrezza</label>
                <input className="gdr-input" type="number" value={newPng.destrezza}
                    onChange={e => setNewPng(f => ({ ...f, destrezza: +e.target.value }))} />
            </div>
            <div className="gdr-form-group">
                <label className="gdr-label">Potere</label>
                <input className="gdr-input" type="number" value={newPng.potere}
                    onChange={e => setNewPng(f => ({ ...f, potere: +e.target.value }))} />
            </div>
            <div className="gdr-form-group">
                <label className="gdr-label">Mente</label>
                <input className="gdr-input" type="number" value={newPng.mente}
                    onChange={e => setNewPng(f => ({ ...f, mente: +e.target.value }))} />
            </div>
            <div className="gdr-form-group">
                <label className="gdr-label">Tempra</label>
                <input className="gdr-input" type="number" value={newPng.tempra}
                    onChange={e => setNewPng(f => ({ ...f, tempra: +e.target.value }))} />
            </div>
            <button className="gdr-button" onClick={createPng} disabled={creating}>
                {creating ? 'Aggiunta…' : 'Aggiungi PNG'}
            </button>
            {createMsg && <p style={{ color: '#8cba8c', marginTop: '6px', fontSize: '12px' }}>{createMsg}</p>}
        </div>
    )
}

// ── Gestione PNG ──────────────────────────────────────────────────────────────

function GestionePng() {
    // Ogni voce: { nome, livello } — livello calcolato server-side con
    // getLevelPg() sulle statistiche del PNG (custom_functions.inc.php),
    // stesso metodo usato per il livello dei personaggi normali (vedi sotto,
    // select "Livello attacco").
    const [pngList, setPngList]             = useState([])
    const [selectedPng, setSelectedPng]     = useState('')
    const [pgList, setPgList]               = useState([])
    const [message, setMessage]             = useState('')
    const [car, setCar]                     = useState('destrezza')
    const [selectedTargets, setTargets]     = useState([])
    const [damagePercent, setDamagePercent] = useState(100)
    // Livello dell'attacco (determina il moltiplicatore di danno): di default 1,
    // selezionabile fino al livello del PNG scelto — stessa select/stesso
    // comportamento del campo "Livello Abilità" nel pannello GDR dei pg normali
    // (ChatShell.jsx, aggiornaLivelli() in chat.js).
    const [attackLevel, setAttackLevel]     = useState(1)
    const [sending, setSending]             = useState(false)
    const [sendMsg, setSendMsg]             = useState('')

    const loadPngList = useCallback(() => {
        fetch('pages/api_roleSession.php?op=getPngRolePlaying')
            .then(r => r.json())
            .then(d => {
                if (d.success) {
                    const list = d.png ?? []
                    setPngList(list)
                    setSelectedPng(prev => (list.some(p => p.nome === prev) ? prev : (list[0]?.nome ?? '')))
                }
            })
    }, [])

    // PNG selezionato: livello massimo per la select attacco.
    const selectedPngLevel = pngList.find(p => p.nome === selectedPng)?.livello ?? 1

    // Cambio PNG → il livello scelto in precedenza potrebbe non esistere piu'
    // per il nuovo PNG (livello massimo diverso): torna a 1, stesso
    // comportamento di aggiornaLivelli() al cambio abilita'.
    useEffect(() => { setAttackLevel(1) }, [selectedPng])

    useEffect(() => {
        loadPngList()
        fetch('pages/api_roleSession.php?op=getRolePgs', { method: 'POST' })
            .then(r => r.json())
            .then(d => { if (d.success) setPgList(d.users ?? []) })
    }, [loadPngList])

    // Aggiorna la lista quando CreaPng crea un nuovo PNG
    useEffect(() => {
        window.addEventListener('png-created', loadPngList)
        return () => window.removeEventListener('png-created', loadPngList)
    }, [loadPngList])

    function toggleTarget(name) {
        setTargets(prev => prev.includes(name) ? prev.filter(t => t !== name) : [...prev, name])
    }

    function sendAttack() {
        if (!selectedPng) { setSendMsg('Seleziona un PNG.'); return }
        setSending(true)
        setSendMsg('')
        fetch('pages/api_chat.php?op=newMasterPngAttack', {
            method:  'POST',
            headers: { 'Content-Type': 'application/json' },
            body:    JSON.stringify({
                pngName:       selectedPng,
                pngMessage:    message,
                pngCar:        car,
                targets:       selectedTargets,
                damagePercent,
                level:         attackLevel,
            }),
        })
            .then(r => r.json())
            .then(d => {
                setSendMsg(d.message ?? '')
                setSending(false)
                if (d.success) { setMessage(''); setTargets([]) }
            })
    }

    return (
        <div className="gdr-card">
            <div className="gdr-card-title">Gestione PNG</div>
            {pngList.length === 0 ? (
                <p style={{ fontSize: '12px', color: '#8f8f8f' }}>Nessun PNG attivo.</p>
            ) : (
                <>
                    <div className="gdr-form-group">
                        <label className="gdr-label">PNG</label>
                        <select className="gdr-select" value={selectedPng}
                            onChange={e => setSelectedPng(e.target.value)}>
                            {pngList.map(p => <option key={p.nome} value={p.nome}>{p.nome}</option>)}
                        </select>
                    </div>
                    <div className="gdr-form-group">
                        <label className="gdr-label">Messaggio azione (opzionale)</label>
                        <textarea className="gdr-textarea" rows={2} value={message}
                            placeholder="Descrizione azione del PNG"
                            onChange={e => setMessage(e.target.value)} />
                    </div>
                    <div className="gdr-form-group">
                        <label className="gdr-label">Caratteristica</label>
                        <select className="gdr-select" value={car} onChange={e => setCar(e.target.value)}>
                            <option value="destrezza">Destrezza</option>
                            <option value="potere">Potere</option>
                            <option value="mente">Mente</option>
                            <option value="tempra">Tempra</option>
                        </select>
                    </div>
                    <div className="gdr-form-group">
                        <label className="gdr-label">Livello attacco</label>
                        <select className="gdr-select" value={attackLevel}
                            onChange={e => setAttackLevel(+e.target.value)}>
                            {Array.from({ length: selectedPngLevel }, (_, i) => i + 1).map(lv => (
                                <option key={lv} value={lv}>{lv}</option>
                            ))}
                        </select>
                    </div>
                    <div className="gdr-form-group">
                        <label className="gdr-label">Bersagli</label>
                        <div style={{ display: 'flex', flexWrap: 'wrap', gap: '6px', marginTop: '6px' }}>
                            {pgList.map(name => (
                                <button
                                    key={name}
                                    type="button"
                                    onClick={() => toggleTarget(name)}
                                    style={{
                                        padding: '4px 10px',
                                        fontSize: '12px',
                                        borderRadius: '4px',
                                        border: '1px solid',
                                        cursor: 'pointer',
                                        background: selectedTargets.includes(name) ? '#4a7a4a' : '#1e2238',
                                        borderColor: selectedTargets.includes(name) ? '#6aaa6a' : '#3a3f5a',
                                        color: '#ddd',
                                    }}
                                >
                                    {name}
                                </button>
                            ))}
                            {pgList.length === 0 && (
                                <span style={{ fontSize: '12px', color: '#8f8f8f' }}>Nessun PG in role.</span>
                            )}
                        </div>
                    </div>
                    <div className="gdr-form-group">
                        <label className="gdr-label">% danno per bersaglio (1–100)</label>
                        <input className="gdr-input" type="number" min={1} max={100} value={damagePercent}
                            onChange={e => setDamagePercent(Math.max(1, Math.min(100, +e.target.value)))} />
                    </div>
                    <button className="gdr-button" onClick={sendAttack} disabled={sending}>
                        {sending ? 'Invio…' : 'Invia Attacco'}
                    </button>
                    {sendMsg && <p style={{ color: '#8cba8c', marginTop: '6px', fontSize: '12px' }}>{sendMsg}</p>}
                </>
            )}
        </div>
    )
}

// ── Attacchi PNG in sospeso ───────────────────────────────────────────────────

function AttacchiPngSospeso() {
    const [attacks, setAttacks] = useState([])
    const [loading, setLoading] = useState(false)

    const load = useCallback(() => {
        setLoading(true)
        fetch('pages/api_chat.php?op=pending_attacks_png')
            .then(r => r.json())
            .then(d => { if (d.success) setAttacks(d.attacks); setLoading(false) })
            .catch(() => setLoading(false))
    }, [])

    useEffect(() => { load() }, [load])

    function respond(id_fight, pngName, scelta) {
        fetch('pages/api_chat.php?op=risposta_immediata_png', {
            method:  'POST',
            headers: { 'Content-Type': 'application/json' },
            body:    JSON.stringify({ id_fight, pngName, scelta }),
        })
            .then(r => r.json())
            .then(() => load())
    }

    return (
        <div className="gdr-card">
            <div className="gdr-card-title">Attacchi PNG in sospeso</div>
            <button className="gdr-button" style={{ fontSize: '11px', marginBottom: '10px' }} onClick={load}>
                {loading ? 'Aggiornamento…' : 'Aggiorna'}
            </button>
            {!loading && attacks.length === 0 && (
                <p style={{ fontSize: '12px', color: '#8f8f8f' }}>Nessun attacco in sospeso.</p>
            )}
            {attacks.map(a => (
                <div key={`${a.id_fight}-${a.png}`} className="attack-prompt" style={{ marginBottom: '8px' }}>
                    <span className="attack-prompt-text">
                        <b>{a.attacker}</b> attacca <b>{a.png}</b> con <b>{a.car}</b> ({a.dice})
                    </span>
                    <div className="attack-prompt-buttons">
                        {a.choices.includes('dado') && (
                            <button type="button" className="attack-prompt-btn btn-dado"
                                onClick={() => respond(a.id_fight, a.png, 'dado')}>
                                🎲 Dado
                            </button>
                        )}
                        {a.choices.includes('subisce') && (
                            <button type="button" className="attack-prompt-btn btn-subisce"
                                onClick={() => respond(a.id_fight, a.png, 'subisce')}>
                                💔 Subisci
                            </button>
                        )}
                    </div>
                </div>
            ))}
        </div>
    )
}

// ── QuestPanel ────────────────────────────────────────────────────────────────

function QuestPanel({ questState, luogo, roleActive }) {
    const [mins, setMins]       = useState(0)
    const [secs, setSecs]       = useState(30)
    const [timeLeft, setTimeLeft] = useState(null)
    const [pgListLocal, setPgListLocal] = useState([])
    const [localOrder, setLocalOrder]   = useState([])
    const [orderMsg, setOrderMsg]       = useState('')
    const [audioUrl, setAudioUrl]       = useState('')
    const [audioSaving, setAudioSaving] = useState(false)
    const [audioMsg, setAudioMsg]       = useState('')
    const [activating, setActivating]   = useState(false)
    const [activateMsg, setActivateMsg] = useState('')
    const [starting, setStarting]       = useState(false)
    const [startMsg, setStartMsg]       = useState('')
    const [requireMasterSaving, setRequireMasterSaving] = useState(false)
    const [requireMasterMsg, setRequireMasterMsg]       = useState('')

    // Finché la quest non è attiva, tutti i campi/pulsanti del tab restano disabilitati:
    // si abilitano solo dopo l'attivazione, che è irreversibile e richiede una giocata in corso.
    const questLocked = !questState.isQuest

    function attivaQuest() {
        setActivating(true)
        setActivateMsg('')
        fetch('/pages/api_chat.php?op=activateQuest', { method: 'POST' })
            .then(r => r.json())
            .then(d => { if (!d.success) setActivateMsg(d.message ?? 'Errore') })
            .catch(() => setActivateMsg('Errore di rete'))
            .finally(() => setActivating(false))
    }

    // Avvia una quest da zero, senza che un pg si sia unito prima: crea direttamente
    // la giocata gia' contrassegnata come Quest e col master tracciato (role:update
    // fa comparire il pannello giocata a tutti i presenti nella stanza).
    function startQuest() {
        setStarting(true)
        setStartMsg('')
        fetch('/pages/api_chat.php?op=startQuest', { method: 'POST' })
            .then(r => r.json())
            .then(d => { if (!d.success) setStartMsg(d.message ?? 'Errore') })
            .catch(() => setStartMsg('Errore di rete'))
            .finally(() => setStarting(false))
    }

    // Countdown locale
    useEffect(() => {
        if (!questState.timerEnd) { setTimeLeft(null); return }
        const tick = () => {
            const left = Math.max(0, Math.floor((questState.timerEnd - Date.now()) / 1000))
            setTimeLeft(left)
        }
        tick()
        const iv = setInterval(tick, 500)
        return () => clearInterval(iv)
    }, [questState.timerEnd])

    function avviaTimer() {
        const seconds = mins * 60 + secs
        if (seconds < 1) return
        fetch('/pages/api_chat.php?op=setQuestTimer', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ seconds }),
        })
    }

    function fermaTimer() {
        fetch('/pages/api_chat.php?op=stopQuestTimer', { method: 'POST' })
    }

    function toggleRequireMasterFirst(e) {
        const enabled = e.target.checked
        setRequireMasterSaving(true)
        setRequireMasterMsg('')
        fetch('/pages/api_chat.php?op=setRequireMasterFirst', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ enabled }),
        })
            .then(r => r.json())
            .then(d => { if (!d.success) setRequireMasterMsg(d.message ?? 'Errore') })
            .catch(() => setRequireMasterMsg('Errore di rete'))
            .finally(() => setRequireMasterSaving(false))
    }

    function setMode(mode) {
        fetch('/pages/api_chat.php?op=setTurnMode', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ mode }),
        })
    }

    function caricaGiocatori() {
        fetch('/pages/api_roleSession.php?op=getRolePgs', { method: 'POST' })
            .then(r => r.json())
            .then(d => {
                if (d.success) {
                    const users = d.users ?? []
                    setPgListLocal(users)
                    setLocalOrder(questState.turnOrder.length > 0
                        ? questState.turnOrder.filter(p => users.includes(p))
                        : [...users])
                }
            })
    }

    function moveUp(idx) {
        if (idx === 0) return
        setLocalOrder(prev => {
            const a = [...prev]
            ;[a[idx - 1], a[idx]] = [a[idx], a[idx - 1]]
            return a
        })
    }

    function moveDown(idx) {
        setLocalOrder(prev => {
            if (idx >= prev.length - 1) return prev
            const a = [...prev]
            ;[a[idx], a[idx + 1]] = [a[idx + 1], a[idx]]
            return a
        })
    }

    function salvaOrdine() {
        fetch('/pages/api_chat.php?op=setTurnOrder', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ order: localOrder }),
        })
            .then(r => r.json())
            .then(d => setOrderMsg(d.success ? 'Ordine salvato.' : (d.message ?? 'Errore')))
    }

    const fmtTime = (s) => {
        if (s === null) return '--:--'
        const m = Math.floor(s / 60)
        const r = s % 60
        return `${String(m).padStart(2, '0')}:${String(r).padStart(2, '0')}`
    }

    function avviaAudio() {
        if (!audioUrl.trim()) return
        setAudioSaving(true)
        setAudioMsg('')
        fetch('/pages/api_chat.php?op=setQuestAudio', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ url: audioUrl.trim() }),
        })
            .then(r => r.json())
            .then(d => {
                setAudioMsg(d.success ? 'Audio avviato per tutti i giocatori.' : (d.message ?? 'Errore'))
                if (d.success) setAudioUrl('')
            })
            .catch(() => setAudioMsg('Errore di rete'))
            .finally(() => setAudioSaving(false))
    }

    function rimuoviAudio() {
        setAudioSaving(true)
        setAudioMsg('')
        fetch('/pages/api_chat.php?op=stopQuestAudio', { method: 'POST' })
            .then(r => r.json())
            .then(d => setAudioMsg(d.success ? 'Audio rimosso.' : (d.message ?? 'Errore')))
            .catch(() => setAudioMsg('Errore di rete'))
            .finally(() => setAudioSaving(false))
    }

    return (
        <div className="gdr-grid">
            {!roleActive ? (
                /* Nessuna giocata in corso: la si avvia direttamente come Quest,
                   senza dover aspettare che un pg si unisca per primo. */
                <div className="gdr-card" style={{ gridColumn: '1 / -1' }}>
                    <div className="gdr-card-title">Avvia Quest</div>
                    <p style={{ fontSize: '13px', color: '#b4b6bf', marginBottom: '10px' }}>
                        Nessuna giocata in corso in questa stanza. Avviandola direttamente come Quest,
                        i pg che si uniranno dopo la troveranno già pronta.
                    </p>
                    <button className="gdr-button" onClick={startQuest} disabled={starting}>
                        {starting ? 'Avvio…' : 'Avvia Quest'}
                    </button>
                    {startMsg && <p style={{ color: '#ef5350', fontSize: '12px', marginTop: '6px' }}>{startMsg}</p>}
                </div>
            ) : (
                /* Attivazione Quest — sblocca il resto del tab, irreversibile */
                <div className="gdr-card" style={{ gridColumn: '1 / -1' }}>
                    <div className="gdr-card-title">Attiva Quest</div>
                    <label style={{ display: 'flex', alignItems: 'center', gap: '8px', cursor: questState.isQuest ? 'default' : 'pointer' }}>
                        <input
                            type="checkbox"
                            checked={questState.isQuest}
                            disabled={questState.isQuest || activating}
                            onChange={attivaQuest}
                        />
                        <span style={{ fontSize: '13px', color: '#b4b6bf' }}>
                            {questState.isQuest
                                ? 'Quest attiva — non è più possibile disattivarla su questa giocata.'
                                : 'Contrassegna questa giocata come Quest e abilita i controlli sotto.'}
                        </span>
                    </label>
                    {activateMsg && <p style={{ color: '#ef5350', fontSize: '12px', marginTop: '6px' }}>{activateMsg}</p>}
                </div>
            )}

            {/* Timer */}
            <div className="gdr-card">
                <div className="gdr-card-title">Timer Turno</div>
                <div className="gdr-form-group" style={{ display: 'flex', gap: '8px', alignItems: 'center' }}>
                    <input className="gdr-input" type="number" min={0} max={59} value={mins} disabled={questLocked}
                        onChange={e => setMins(Math.max(0, Math.min(59, +e.target.value)))}
                        style={{ width: '60px' }} />
                    <span style={{ color: '#b4b6bf' }}>min</span>
                    <input className="gdr-input" type="number" min={0} max={59} value={secs} disabled={questLocked}
                        onChange={e => setSecs(Math.max(0, Math.min(59, +e.target.value)))}
                        style={{ width: '60px' }} />
                    <span style={{ color: '#b4b6bf' }}>sec</span>
                </div>
                <div style={{ display: 'flex', gap: '8px', marginBottom: '10px' }}>
                    <button className="gdr-button" onClick={avviaTimer} disabled={questLocked}>Avvia</button>
                    {questState.timerEnd && (
                        <button className="gdr-button" onClick={fermaTimer} disabled={questLocked}>Ferma</button>
                    )}
                </div>
                {timeLeft !== null && (
                    <div style={{ fontSize: '24px', fontWeight: 'bold', color: timeLeft === 0 ? '#ef5350' : '#b4b6bf', textAlign: 'center', letterSpacing: '2px' }}>
                        {timeLeft === 0 ? 'Scaduto' : fmtTime(timeLeft)}
                    </div>
                )}
            </div>

            {/* Richiedi azione master a inizio turno — insieme al timer copre il caso
                "il master apre il turno, i giocatori hanno tot tempo per agire". */}
            <div className="gdr-card">
                <div className="gdr-card-title">Azione Master Obbligatoria</div>
                <label style={{ display: 'flex', alignItems: 'center', gap: '8px', cursor: questLocked ? 'default' : 'pointer' }}>
                    <input
                        type="checkbox"
                        checked={questState.requireMasterFirst}
                        disabled={questLocked || requireMasterSaving}
                        onChange={toggleRequireMasterFirst}
                    />
                    <span style={{ fontSize: '13px', color: '#b4b6bf' }}>
                        Blocca azioni e lanci dei giocatori finché il Master non scrive
                        qualcosa nel turno corrente.
                    </span>
                </label>
                {requireMasterMsg && <p style={{ color: '#ef5350', fontSize: '12px', marginTop: '6px' }}>{requireMasterMsg}</p>}
            </div>

            {/* Modalità */}
            <div className="gdr-card">
                <div className="gdr-card-title">Modalità Turno</div>
                <div style={{ display: 'flex', gap: '8px' }}>
                    <button
                        className={`gdr-button${questState.turnMode === 'liberi' ? ' gdr-tab--active' : ''}`}
                        onClick={() => setMode('liberi')} disabled={questLocked}>
                        Turni liberi
                    </button>
                    <button
                        className={`gdr-button${questState.turnMode === 'fissi' ? ' gdr-tab--active' : ''}`}
                        onClick={() => setMode('fissi')} disabled={questLocked}>
                        Turni fissi
                    </button>
                </div>
            </div>

            {/* Ordine turni */}
            <div className="gdr-card">
                <div className="gdr-card-title">Ordine Turni</div>
                <button className="gdr-button" style={{ marginBottom: '10px', fontSize: '11px' }} onClick={caricaGiocatori} disabled={questLocked}>
                    Carica giocatori
                </button>
                {localOrder.length === 0 && (
                    <p style={{ fontSize: '12px', color: '#8f8f8f' }}>Nessun giocatore caricato.</p>
                )}
                {localOrder.map((name, idx) => (
                    <div key={name} style={{ display: 'flex', alignItems: 'center', gap: '8px', marginBottom: '6px' }}>
                        <span style={{
                            fontSize: '12px', flex: 1,
                            fontWeight: questState.turnMode === 'fissi' && idx === questState.currentIdx ? 'bold' : 'normal',
                            color: questState.turnMode === 'fissi' && idx === questState.currentIdx ? '#ce846f' : '#b4b6bf',
                        }}>
                            {questState.turnMode === 'fissi' && idx === questState.currentIdx ? '▶ ' : ''}{name}
                        </span>
                        <button type="button" onClick={() => moveUp(idx)} disabled={questLocked}
                            style={{ background: 'none', border: '1px solid #3a3f5a', color: '#b4b6bf', cursor: 'pointer', borderRadius: '3px', padding: '2px 6px' }}>↑</button>
                        <button type="button" onClick={() => moveDown(idx)} disabled={questLocked}
                            style={{ background: 'none', border: '1px solid #3a3f5a', color: '#b4b6bf', cursor: 'pointer', borderRadius: '3px', padding: '2px 6px' }}>↓</button>
                    </div>
                ))}
                {localOrder.length > 0 && (
                    <>
                        <button className="gdr-button" onClick={salvaOrdine} disabled={questLocked} style={{ marginTop: '8px' }}>
                            Salva Ordine
                        </button>
                        {orderMsg && <p style={{ color: '#8cba8c', fontSize: '12px', marginTop: '6px' }}>{orderMsg}</p>}
                    </>
                )}
            </div>

            {/* Audio quest */}
            <div className="gdr-card">
                <div className="gdr-card-title">Audio Quest</div>
                {questState.audioVideoId ? (
                    <p style={{ fontSize: '12px', color: '#8cba8c', marginBottom: '10px' }}>
                        🎵 In riproduzione per tutti i giocatori.
                    </p>
                ) : (
                    <p style={{ fontSize: '12px', color: '#8f8f8f', marginBottom: '10px' }}>
                        Nessun audio attivo.
                    </p>
                )}
                <div className="gdr-form-group" style={{ display: 'flex', gap: '8px' }}>
                    <input className="gdr-input" type="text" placeholder="Link YouTube" disabled={questLocked}
                        value={audioUrl} onChange={e => setAudioUrl(e.target.value)}
                        style={{ flex: 1 }} />
                </div>
                <div style={{ display: 'flex', gap: '8px', marginTop: '10px' }}>
                    <button className="gdr-button" onClick={avviaAudio} disabled={questLocked || audioSaving || !audioUrl.trim()}>
                        {questState.audioVideoId ? 'Cambia' : 'Avvia'}
                    </button>
                    {questState.audioVideoId && (
                        <button className="gdr-button" onClick={rimuoviAudio} disabled={questLocked || audioSaving}>
                            Rimuovi
                        </button>
                    )}
                </div>
                {audioMsg && <p style={{ color: '#8cba8c', fontSize: '12px', marginTop: '6px' }}>{audioMsg}</p>}
            </div>
        </div>
    )
}

// ── Componente principale ─────────────────────────────────────────────────────

/**
 * @param {boolean}  props.isOpen      - Il pannello master è visibile
 * @param {Function} props.onClose     - Callback per chiudere il pannello
 * @param {boolean}  props.showPulisci - Mostra l'icona pulisci chat (solo staff abilitato)
 * @param {object}   props.questState  - Stato quest: timerEnd, turnMode, turnOrder, currentIdx, audioVideoId, audioStartedAt, isQuest
 * @param {number}   props.luogo       - ID stanza corrente
 */
export default function MasterPanel({ isOpen, onClose, showPulisci, questState, luogo, roleActive }) {
    const [activeTab, setActiveTab] = useState('pg-png')

    if (!isOpen) return null

    return createPortal(
        <div
            className="gdr-modal-overlay"
            style={{
                display:  'flex',
                position: 'fixed',
                top:      0,
                left:     'var(--sidebar-modal-offset, 5%)',
                right:    'var(--sidebar-modal-offset, 5%)',
                bottom:   0,
                zIndex:   1001,
            }}
        >
            <div className="gdr-panel-container">

                {/* Header */}
                <div className="gdr-header">
                    <div className="gdr-logo">Pannello Master</div>
                    <div className="gdr-tab-bar">
                        <button
                            className={`gdr-tab${activeTab === 'pg-png' ? ' gdr-tab--active' : ''}`}
                            onClick={() => setActiveTab('pg-png')}>
                            PG &amp; PNG
                        </button>
                        <button
                            className={`gdr-tab${activeTab === 'quest' ? ' gdr-tab--active' : ''}`}
                            onClick={() => setActiveTab('quest')}>
                            Quest
                        </button>
                    </div>
                    <div className="gdr-main-controls">
                        <a href="#" id="endTurnMaster" className="gdr-control-btn" title="Chiudi turno"
                            onClick={e => { e.preventDefault(); window.closeTurn?.() }}>
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 448 512" width="20" height="20" fill="#e8e6e3">
                                <path d="M144 144v48H304V144c0-44.2-35.8-80-80-80s-80 35.8-80 80zM80 192V144C80 64.5 144.5 0 224 0s144 64.5 144 144v48h16c35.3 0 64 28.7 64 64V448c0 35.3-28.7 64-64 64H64c-35.3 0-64-28.7-64-64V256c0-35.3 28.7-64 64-64H80z"/>
                            </svg>
                        </a>
                        {showPulisci && (
                            <a href="#" className="gdr-control-btn" title="Pulisci chat"
                                onClick={e => { e.preventDefault(); window.pulisciChat?.() }}>
                                <img src="themes/crystal/imgs/chat/pulisci_chat.png" alt="Pulisci chat" />
                            </a>
                        )}
                    </div>
                    <button className="gdr-close-btn" onClick={onClose}>&times;</button>
                </div>

                {/* Corpo scrollabile */}
                <div style={{ overflowY: 'auto', padding: '16px', flex: 1 }}>

                    {activeTab === 'pg-png' && (
                        <div className="gdr-grid">
                            <CreaPng />
                            <GestionePng />
                            <AttacchiPngSospeso />
                            <ModificaPG />
                        </div>
                    )}

                    {activeTab === 'quest' && (
                        <QuestPanel questState={questState} luogo={luogo} roleActive={roleActive} />
                    )}

                </div>
            </div>
        </div>,
        document.body
    )
}
