import React, { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import api from '../services/apiClient';
import { Button, Switch } from './md3';
import '../styles/sms-reminders.css';

export default function SmsReminderRules({ teamId }) {
    const { t } = useTranslation();
    const [data, setData] = useState(null);
    const [error, setError] = useState(false);
    const [saving, setSaving] = useState(null);
    const [saved, setSaved] = useState(null);
    const path = `/api/teams/${teamId}/sms-reminders`;

    useEffect(() => {
        let active = true;
        api.get(path).then(
            (value) => { if (active) setData(value); },
            () => { if (active) setError(true); }
        );
        return () => { active = false; };
    }, [path]);

    function edit(event, changes) {
        setSaved(null);
        setError(false);
        setData((current) => ({
            ...current,
            rules: current.rules.map((rule) => rule.event === event ? { ...rule, ...changes } : rule),
        }));
    }

    async function save(rule) {
        setSaving(rule.event);
        setSaved(null);
        setError(false);
        try {
            const result = await api.put(`${path}/${rule.event}`, rule);
            edit(rule.event, result);
            setSaved(rule.event);
        } catch {
            setError(true);
        } finally {
            setSaving(null);
        }
    }

    return (
        <section className="sms-reminder-rules" aria-label={t('smsReminders.title')}>
            <h3>{t('smsReminders.title')}</h3>
            {error && <p role="alert">{t('smsReminders.error')}</p>}
            {data && <>
                <p>{t('smsReminders.hint')}</p>
                {!data.configured && <p role="status">{t('smsReminders.off')}</p>}
                {data.rules.map((rule) => (
                    <fieldset key={rule.event} disabled={saving !== null}>
                        <legend>{t(`smsReminders.events.${rule.event}`)}</legend>
                        <Switch checked={rule.enabled} onChange={() => edit(rule.event, { enabled: !rule.enabled })} label={t('smsReminders.enabled')} />
                        <label>{t('smsReminders.time')}
                            <input type="time" min="08:00" max="21:59" value={rule.time}
                                onChange={(e) => edit(rule.event, { time: e.target.value })} />
                        </label>
                        <label>{t('smsReminders.message')}
                            <textarea rows="2" maxLength={160} value={rule.message}
                                onChange={(e) => edit(rule.event, { message: e.target.value })} />
                        </label>
                        <Button type="button" onClick={() => save(rule)} loading={saving === rule.event}
                            disabled={!/^(0[89]|1[0-9]|2[01]):[0-5][0-9]$/.test(rule.time) || !rule.message.trim()}>
                            {t('smsReminders.save')}
                        </Button>
                        {saved === rule.event && <span role="status">{t('smsReminders.saved')}</span>}
                    </fieldset>
                ))}
            </>}
        </section>
    );
}
