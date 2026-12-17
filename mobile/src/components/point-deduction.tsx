import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { View } from 'react-native';
import { Button, Dialog, Portal, RadioButton, Text, TextInput } from 'react-native-paper';
import apiClient, { ApiError } from '@/api/client';

type Options = { teams: { id: string; name: string }[]; requestId: string | null };

export default function PointDeduction({ userId, onSaved }: { userId: string; onSaved: (date: string) => void }) {
  const { t } = useTranslation();
  const url = '/api/points/members/' + userId + '/deduction-options';
  const [available, setAvailable] = useState(false);
  const [options, setOptions] = useState<Options | null>(null);
  const [team, setTeam] = useState('');
  const [amount, setAmount] = useState('');
  const [reason, setReason] = useState('');
  const [notice, setNotice] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const pending = useRef(false);

  useEffect(() => {
    let cancelled = false;
    apiClient.get<Options>(url).then((result) => {
      if (!cancelled) setAvailable(Boolean(result?.teams?.length));
    }).catch(() => {});
    return () => { cancelled = true; };
  }, [url]);

  async function run(action: () => Promise<void>) {
    if (pending.current) return;
    pending.current = true;
    setBusy(true);
    setNotice(null);
    try {
      await action();
    } catch (error) {
      const code = error instanceof ApiError ? (error.body as { error?: string } | null)?.error : null;
      setNotice(code === 'week_closed' ? 'closed' : code === 'deduction_conflict' ? 'conflict' : 'error');
    } finally {
      pending.current = false;
      setBusy(false);
    }
  }

  const close = () => {
    setOptions(null);
    setAmount('');
    setReason('');
    setNotice(null);
  };
  if (!available) return null;
  const valid = team && /^-?[1-9]\d{0,4}$/.test(amount) && Math.abs(Number(amount)) <= 10000 && reason.trim();

  return <View>
    <Button mode="outlined" disabled={busy} onPress={() => void run(async () => {
      const result = await apiClient.get<Options>(url);
      if (!result?.teams?.length) { setAvailable(false); return; }
      setOptions(result);
      setTeam(result.teams.length === 1 ? result.teams[0].id : '');
    })}>{t('deduction.title')}</Button>
    {!options && notice ? <Text accessibilityLiveRegion="polite">{t('deduction.' + notice)}</Text> : null}
    <Portal>
      <Dialog visible={Boolean(options)} dismissable={!busy} onDismiss={close}>
        <Dialog.Title>{t('deduction.title')}</Dialog.Title>
        <Dialog.Content style={{ gap: 12 }}>
          {options && options.teams.length > 1 ? <RadioButton.Group value={team} onValueChange={setTeam}>
            <Text>{t('deduction.group')}</Text>
            {options.teams.map(({ id, name }) => <RadioButton.Item key={id} value={id} label={name} disabled={busy} />)}
          </RadioButton.Group> : null}
          <TextInput mode="outlined" label={t('deduction.amount')} keyboardType="number-pad" value={amount}
            maxLength={6} disabled={busy} onChangeText={setAmount} />
          <TextInput mode="outlined" label={t('deduction.reason')} value={reason}
            maxLength={255} disabled={busy} onChangeText={setReason} />
          {notice ? <Text accessibilityLiveRegion="polite">{t('deduction.' + notice)}</Text> : null}
        </Dialog.Content>
        <Dialog.Actions>
          <Button disabled={busy} onPress={close}>{t('common.cancel')}</Button>
          <Button loading={busy} disabled={busy || !valid} onPress={() => void run(async () => {
            const saved = await apiClient.post<{ date: string }>('/api/teams/' + team + '/members/' + userId + '/point-deductions', {
              points: -Math.abs(Number(amount)), reason: reason.trim(), requestId: options?.requestId,
            });
            close();
            setNotice('saved');
            onSaved(saved.date);
          })}>{t('deduction.save')}</Button>
        </Dialog.Actions>
      </Dialog>
    </Portal>
  </View>;
}
