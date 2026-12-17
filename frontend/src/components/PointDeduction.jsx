import React from 'react';
import { useTranslation } from 'react-i18next';
import apiClient from '../services/apiClient';
import Button from './md3/Button';
import TextField from './md3/TextField';

export default function PointDeduction({ userId, onSaved }) {
    const { t } = useTranslation();
    const [available, setAvailable] = React.useState(false);
    const [options, setOptions] = React.useState(null);
    const [team, setTeam] = React.useState('');
    const [amount, setAmount] = React.useState('');
    const [reason, setReason] = React.useState('');
    const [notice, setNotice] = React.useState(null);
    const [busy, setBusy] = React.useState(false);
    const pending = React.useRef(false);
    const optionsUrl = '/api/points/members/' + userId + '/deduction-options';

    React.useEffect(() => {
        let cancelled = false;
        apiClient.get(optionsUrl).then((result) => {
            if (!cancelled) setAvailable(Boolean(result?.teams?.length));
        }).catch(() => {});
        return () => { cancelled = true; };
    }, [optionsUrl]);

    async function run(action) {
        if (pending.current) return;
        pending.current = true;
        setBusy(true);
        setNotice(null);
        try {
            await action();
        } catch (error) {
            setNotice(error.response?.data?.error === 'week_closed' ? 'closed'
                : error.response?.data?.error === 'deduction_conflict' ? 'conflict' : 'error');
        } finally {
            pending.current = false;
            setBusy(false);
        }
    }

    if (!available) return null;
    const valid = team && /^-?[1-9]\d{0,4}$/.test(amount) && Math.abs(Number(amount)) <= 10000 && reason.trim();

    return <section aria-label={t('deduction.title')}>
        {!options && <Button variant="outlined" disabled={busy} onClick={() => run(async () => {
            const result = await apiClient.get(optionsUrl);
            if (!result?.teams?.length) { setAvailable(false); return; }
            setOptions(result);
            setTeam(result.teams.length === 1 ? result.teams[0].id : '');
        })}>{t('deduction.title')}</Button>}
        {options && <form onSubmit={(event) => {
            event.preventDefault();
            if (!valid) return;
            void run(async () => {
                const saved = await apiClient.post('/api/teams/' + team + '/members/' + userId + '/point-deductions', {
                    points: -Math.abs(Number(amount)), reason: reason.trim(), requestId: options.requestId,
                });
                setOptions(null);
                setAmount('');
                setReason('');
                setNotice('saved');
                onSaved(saved.date);
            });
        }}>
            {options.teams.length > 1 && <TextField as="select" id="deduction-team" label={t('deduction.group')}
                value={team} onChange={(event) => setTeam(event.target.value)} disabled={busy} required>
                <option value="">{t('deduction.chooseGroup')}</option>
                {options.teams.map(({ id, name }) => <option key={id} value={id}>{name}</option>)}
            </TextField>}
            <TextField id="deduction-amount" label={t('deduction.amount')} value={amount}
                inputMode="numeric" maxLength={6} disabled={busy} onChange={(event) => setAmount(event.target.value)} required />
            <TextField id="deduction-reason" label={t('deduction.reason')} value={reason}
                maxLength={255} disabled={busy} onChange={(event) => setReason(event.target.value)} required />
            <Button type="submit" disabled={busy || !valid}>{t('deduction.save')}</Button>
            <Button type="button" variant="text" disabled={busy} onClick={() => { setOptions(null); setAmount(''); setReason(''); setNotice(null); }}>
                {t('common.cancel')}
            </Button>
        </form>}
        {notice && <p role={notice === 'saved' ? 'status' : 'alert'}>{t('deduction.' + notice)}</p>}
    </section>;
}
