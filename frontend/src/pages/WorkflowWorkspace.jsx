import React, { useCallback, useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import CommunicationWorkflows from '../components/CommunicationWorkflows';
import teamService from '../services/teamService';

export default function WorkflowWorkspace({ onDirtyChange }) {
    const { t } = useTranslation();
    const tr = (key) => t('communicationWorkflows.' + key);
    const [teams, setTeams] = useState(null);
    const [teamId, setTeamId] = useState('');
    const [dirty, setDirty] = useState(false);
    const [error, setError] = useState(false);
    const [loadCount, setLoadCount] = useState(0);

    const changeDirty = useCallback((value) => {
        setDirty(value);
        onDirtyChange(value);
    }, [onDirtyChange]);

    useEffect(() => {
        let current = true;
        teamService.getTeams().then(({ teams: memberships }) => {
            if (!current) return;
            const managed = (memberships ?? []).filter(({ role }) => role === 'admin');
            setTeams(managed);
            setTeamId((previous) => managed.some(({ id }) => id === previous) ? previous : managed[0]?.id ?? '');
        }).catch(() => { if (current) setError(true); });
        return () => { current = false; };
    }, [loadCount]);

    return <div className="workflow-workspace">
        <header className="workflow-workspace-header">
            <h1>{tr('navTitle')}</h1>
            {Boolean(teams?.length) && <label>{tr('team')}
                <select value={teamId} onChange={(event) => {
                    if (!dirty || window.confirm(tr('discardEdits'))) setTeamId(event.target.value);
                }}>
                    {teams.map(({ id, name }) => <option key={id} value={id}>{name}</option>)}
                </select>
            </label>}
        </header>
        {error && <p role="status">{tr('teamLoadError')} <button type="button" onClick={() => {
            setError(false);
            setLoadCount((n) => n + 1);
        }}>{tr('retry')}</button></p>}
        {!teams && !error && <p role="status">{t('common.loading')}</p>}
        {teams?.length === 0 && <p>{tr('noManagedTeams')}</p>}
        {teamId && <CommunicationWorkflows key={teamId} teamId={teamId} onDirtyChange={changeDirty} />}
    </div>;
}
