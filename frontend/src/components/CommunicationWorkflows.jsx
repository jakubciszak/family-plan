import React, { lazy, Suspense, useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import apiClient from '../services/apiClient';
import './CommunicationWorkflows.css';

const WorkflowCanvas = lazy(() => import('./WorkflowCanvas'));

function asGraph(draft) {
    if (draft.graph) return draft;
    return {
        name: draft.name,
        graph: {
            nodes: [
                { id: 'start', kind: draft.trigger.type, value: draft.trigger.at ?? draft.trigger.event, position: { x: 25, y: 120 } },
                { id: 'filter', kind: 'segment', value: draft.segment, position: { x: 265, y: 120 } },
                { id: 'message', kind: draft.action.channel, value: draft.action.message, position: { x: 510, y: 32 } },
                { id: 'stop', kind: 'end', value: '', position: { x: 510, y: 215 } },
            ],
            edges: [
                { from: 'start', port: 'next', to: 'filter' },
                { from: 'filter', port: 'yes', to: 'message' },
                { from: 'filter', port: 'no', to: 'stop' },
            ],
        },
    };
}

const empty = () => asGraph({
    name: '',
    trigger: { type: 'schedule', at: '17:00' },
    segment: 'streak_at_risk',
    action: { channel: 'sms', message: '' },
});

export default function CommunicationWorkflows({ teamId, onDirtyChange }) {
    const { t } = useTranslation();
    const tr = (key) => t('communicationWorkflows.' + key);
    const base = '/api/teams/' + teamId + '/communication-workflows';
    const [catalog, setCatalog] = useState(null);
    const [drafts, setDrafts] = useState([]);
    const [publications, setPublications] = useState({});
    const [selected, setSelected] = useState(null);
    const [draft, setDraft] = useState(empty);
    const [sample, setSample] = useState({ active: true, completedToday: 0, streakAtRisk: true, openChores: false, availableTask: false });
    const [preview, setPreview] = useState(null);
    const [busy, setBusy] = useState(false);
    const [status, setStatus] = useState(null);
    const [loadCount, setLoadCount] = useState(0);

    useEffect(() => {
        let active = true;
        apiClient.get(base).then((response) => {
            if (!active) return;
            setDrafts(response.drafts);
            setPublications(response.publications ?? {});
            setCatalog(response.catalog);
        }).catch(() => {
            if (active) setStatus('loadError');
        });
        return () => { active = false; };
    }, [base, loadCount]);

    const dirty = JSON.stringify(draft) !== JSON.stringify(selected ? asGraph(selected.definition) : empty());
    useEffect(() => {
        onDirtyChange(dirty);
        if (!dirty) return;
        const warn = (event) => {
            event.preventDefault();
            event.returnValue = '';
        };
        window.addEventListener('beforeunload', warn);
        return () => {
            window.removeEventListener('beforeunload', warn);
            onDirtyChange(false);
        };
    }, [dirty, onDirtyChange]);

    const publication = selected ? publications[selected.id] : null;
    const eventCode = draft.graph.nodes.find(({ kind }) => kind === 'event')?.value;
    const eventUnavailable = Boolean(eventCode && !catalog?.liveEvents?.includes(eventCode));

    const changePublication = async (action) => {
        if (busy || !selected || (action === 'publish' && (eventUnavailable || dirty || !window.confirm(tr('confirmPublish'))))) return;
        setBusy(true);
        setStatus(null);
        try {
            const payload = action === 'publish' ? { revision: selected.revision } : { generation: publication.generation };
            const next = await apiClient.post(base + '/' + selected.id + '/' + action, payload);
            setPublications((existing) => ({ ...existing, [selected.id]: next }));
            setStatus(action === 'publish' ? 'published' : 'paused');
        } catch (e) {
            const key = e.response?.data?.error;
            setStatus(key === 'unsupported_live_workflow' ? 'unsupportedLive'
                : key === 'live_segment_in_use' ? 'liveInUse'
                : e.response?.status === 409 ? 'conflict' : 'publicationError');
        } finally {
            setBusy(false);
        }
    };

    const select = (value) => {
        setSelected(value);
        setDraft(value ? asGraph(value.definition) : empty());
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
            setDraft(asGraph(saved.definition));
            setStatus(publication?.active ? 'savedLiveUnchanged' : 'saved');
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
        <section className="communication-workflows" aria-label={tr('title')}>
            <p>{tr('description')}</p>
            {status && <p role="status">{tr(status)}</p>}
            {status === 'loadError' && (
                <button type="button" onClick={() => { setStatus(null); setLoadCount((n) => n + 1); }}>{tr('retry')}</button>
            )}
            {!catalog && status !== 'loadError' && <p role="status">{t('common.loading')}</p>}
            {catalog && (
                <>
                    <label className="communication-workflows-list">
                        {tr('workflow')}
                        <select value={selected?.id ?? ''} disabled={busy} onChange={(e) => {
                            if (!dirty || window.confirm(tr('discardEdits'))) select(drafts.find(({ id }) => id === e.target.value) ?? null);
                        }}>
                            <option value="">{tr('newDraft')}</option>
                            {drafts.map((item) => <option key={item.id} value={item.id}>{item.definition.name}</option>)}
                        </select>
                    </label>
                    <form onSubmit={save}>
                        <fieldset disabled={busy}>
                            <label>{tr('name')}
                                <input required maxLength={80} value={draft.name} onChange={(e) => edit({ ...draft, name: e.target.value })} />
                            </label>
                            <Suspense fallback={<p role="status">{tr('loadingCanvas')}</p>}>
                                <WorkflowCanvas key={selected?.id ?? 'new'} graph={draft.graph} catalog={catalog} tr={tr}
                                disabled={busy} preview={preview} onChange={(graph) => edit({ ...draft, graph })} />
                            </Suspense>
                            <div className="communication-workflows-actions">
                                <button type="submit">{tr('save')}</button>
                            </div>
                            <section className="workflow-publication" aria-label={tr('publication')}>
                                <strong>{publication?.active
                                    ? t('communicationWorkflows.liveRevision', { revision: publication.revision })
                                    : tr(publication ? 'pausedRevision' : 'notPublished')}</strong>
                                <p>{tr(eventUnavailable ? 'eventUnavailable' : 'liveHint')}</p>
                                <div className="communication-workflows-actions">
                                    <button type="button" disabled={!selected || dirty || eventUnavailable || (publication?.active && selected.revision === publication.revision)}
                                        onClick={() => changePublication('publish')}>{tr('publish')}</button>
                                    {publication?.active && <button type="button" onClick={() => changePublication('pause')}>{tr('pause')}</button>}
                                </div>
                            </section>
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
                                <label><input type="checkbox" checked={sample.openChores}
                                    onChange={(e) => { setSample({ ...sample, openChores: e.target.checked }); setPreview(null); }} />
                                    {tr('sampleChores')}</label>
                                <label><input type="checkbox" checked={sample.availableTask}
                                    onChange={(e) => { setSample({ ...sample, availableTask: e.target.checked }); setPreview(null); }} />
                                    {tr('sampleAvailable')}</label>
                                <button type="button" onClick={simulate}>{tr('preview')}</button>
                            </fieldset>
                            {status === 'conflict' && <button type="button" onClick={() => { select(null); setLoadCount((n) => n + 1); }}>{tr('discardAndReload')}</button>}
                        </fieldset>
                    </form>
                    {preview && <section className="communication-workflows-preview" aria-live="polite">
                        <strong>{tr(preview.messages.length ? 'wouldSend' : 'noAction')}</strong>
                        {preview.messages.map(({ channel, message }, i) => <p key={i}>{channel.toUpperCase()}: {message}</p>)}
                    </section>}
                </>
            )}
        </section>
    );
}
