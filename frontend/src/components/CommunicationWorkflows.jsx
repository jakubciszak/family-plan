import React, { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import apiClient from '../services/apiClient';
import './CommunicationWorkflows.css';

const empty = () => ({
    name: '',
    trigger: { type: 'schedule', at: '17:00' },
    segment: 'streak_at_risk',
    action: { channel: 'sms', message: '' },
});

export default function CommunicationWorkflows({ teamId }) {
    const { t } = useTranslation();
    const tr = (key) => t('communicationWorkflows.' + key);
    const base = '/api/teams/' + teamId + '/communication-workflows';
    const [catalog, setCatalog] = useState(null);
    const [drafts, setDrafts] = useState([]);
    const [selected, setSelected] = useState(null);
    const [draft, setDraft] = useState(empty);
    const [sample, setSample] = useState({ active: true, completedToday: 0, streakAtRisk: true });
    const [preview, setPreview] = useState(null);
    const [busy, setBusy] = useState(false);
    const [status, setStatus] = useState(null);
    const [loadCount, setLoadCount] = useState(0);
    const [opened, setOpened] = useState(false);

    useEffect(() => {
        if (!opened) return;
        let active = true;
        apiClient.get(base).then((response) => {
            if (!active) return;
            setDrafts(response.drafts);
            setCatalog(response.catalog);
        }).catch(() => {
            if (active) setStatus('loadError');
        });
        return () => { active = false; };
    }, [base, loadCount, opened]);

    const select = (value) => {
        setSelected(value);
        setDraft(value ? value.definition : empty());
        setPreview(null);
        setStatus(null);
    };

    const edit = (value) => {
        setDraft(value);
        setPreview(null);
        setStatus(null);
    };

    const save = async (event) => {
        event.preventDefault();
        if (busy) return;
        setBusy(true);
        setStatus(null);
        try {
            const saved = selected
                ? await apiClient.put(base + '/' + selected.id, { definition: draft, revision: selected.revision })
                : await apiClient.post(base, { definition: draft });
            setDrafts((existing) => [saved, ...existing.filter(({ id }) => id !== saved.id)]);
            setSelected(saved);
            setDraft(saved.definition);
            setStatus('saved');
        } catch (e) {
            setStatus(e.response?.status === 409 ? 'conflict' : 'error');
        } finally {
            setBusy(false);
        }
    };

    const simulate = async () => {
        if (busy) return;
        setBusy(true);
        setStatus(null);
        setPreview(null);
        try {
            setPreview(await apiClient.post(base + '/preview', { definition: draft, sample }));
        } catch {
            setStatus('error');
        } finally {
            setBusy(false);
        }
    };

    return (
        <details className="communication-workflows" onToggle={(e) => { if (e.currentTarget.open) setOpened(true); }}>
            <summary>{tr('title')} <span>{tr('draftMode')}</span></summary>
            <p>{tr('description')}</p>
            {status && <p role="status">{tr(status)}</p>}
            {status === 'loadError' && (
                <button type="button" onClick={() => { setStatus(null); setLoadCount((n) => n + 1); }}>{tr('retry')}</button>
            )}
            {catalog && (
                <>
                    <label className="communication-workflows-list">
                        {tr('workflow')}
                        <select value={selected?.id ?? ''} disabled={busy} onChange={(e) => select(drafts.find(({ id }) => id === e.target.value) ?? null)}>
                            <option value="">{tr('newDraft')}</option>
                            {drafts.map((item) => <option key={item.id} value={item.id}>{item.definition.name}</option>)}
                        </select>
                    </label>
                    <form onSubmit={save}>
                        <fieldset disabled={busy}>
                            <label>{tr('name')}
                                <input required maxLength={80} value={draft.name} onChange={(e) => edit({ ...draft, name: e.target.value })} />
                            </label>
                            <ol className="communication-workflows-flow">
                                <li>
                                    <strong>{tr('trigger')}</strong>
                                    <label>{tr('startType')}
                                        <select value={draft.trigger.type} onChange={(e) => edit({ ...draft, trigger: e.target.value === 'schedule'
                                            ? { type: 'schedule', at: '17:00' } : { type: 'event', event: catalog.events[0] } })}>
                                            <option value="schedule">{tr('schedule')}</option>
                                            <option value="event">{tr('event')}</option>
                                        </select>
                                    </label>
                                    {draft.trigger.type === 'schedule' ? (
                                        <label>{tr('at')}
                                            <input required type="time" min="08:00" max="21:59" value={draft.trigger.at}
                                                onChange={(e) => edit({ ...draft, trigger: { ...draft.trigger, at: e.target.value } })} />
                                        </label>
                                    ) : (
                                        <label>{tr('event')}
                                            <select value={draft.trigger.event} onChange={(e) => edit({ ...draft, trigger: { ...draft.trigger, event: e.target.value } })}>
                                                {catalog.events.map((event) => <option key={event} value={event}>{tr('events.' + event.replaceAll('.', '_'))}</option>)}
                                            </select>
                                        </label>
                                    )}
                                </li>
                                <li>
                                    <strong>{tr('condition')}</strong>
                                    <label>{tr('segment')}
                                        <select value={draft.segment} onChange={(e) => edit({ ...draft, segment: e.target.value })}>
                                            {catalog.segments.map((segment) => <option key={segment} value={segment}>{tr('segments.' + segment)}</option>)}
                                        </select>
                                    </label>
                                    <small>{tr('nonMatch')}</small>
                                </li>
                                <li>
                                    <strong>{tr('action')}</strong>
                                    <label>{tr('channel')}
                                        <select value={draft.action.channel} onChange={(e) => edit({ ...draft, action: { ...draft.action, channel: e.target.value } })}>
                                            <option value="sms">SMS</option>
                                            <option value="push">Push</option>
                                        </select>
                                    </label>
                                    <label>{tr('message')}
                                        <textarea required maxLength={160} value={draft.action.message}
                                            onChange={(e) => edit({ ...draft, action: { ...draft.action, message: e.target.value } })} />
                                    </label>
                                </li>
                            </ol>
                            <div className="communication-workflows-actions">
                                <button type="submit">{tr('save')}</button>
                            </div>
                            <fieldset className="communication-workflows-sample">
                                <legend>{tr('sample')}</legend>
                                <label><input type="checkbox" checked={sample.active}
                                    onChange={(e) => { setSample({ ...sample, active: e.target.checked }); setPreview(null); }} />
                                    {tr('sampleActive')}</label>
                                <label><input type="checkbox" checked={sample.completedToday > 0}
                                    onChange={(e) => { setSample({ ...sample, completedToday: e.target.checked ? 1 : 0 }); setPreview(null); }} />
                                    {tr('sampleCompleted')}</label>
                                <label><input type="checkbox" checked={sample.streakAtRisk}
                                    onChange={(e) => { setSample({ ...sample, streakAtRisk: e.target.checked }); setPreview(null); }} />
                                    {tr('sampleRisk')}</label>
                                <button type="button" onClick={simulate}>{tr('preview')}</button>
                            </fieldset>
                            {status === 'conflict' && <button type="button" onClick={() => { select(null); setLoadCount((n) => n + 1); }}>{tr('discardAndReload')}</button>}
                        </fieldset>
                    </form>
                    {preview && <section className="communication-workflows-preview" aria-live="polite">
                        <strong>{tr(preview.message ? 'wouldSend' : 'wouldSkip')}</strong>
                        {preview.message && <p>{preview.message.channel.toUpperCase()}: {preview.message.message}</p>}
                    </section>}
                </>
            )}
        </details>
    );
}
