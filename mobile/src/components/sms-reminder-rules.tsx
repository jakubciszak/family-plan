import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { StyleSheet, View } from 'react-native';
import { Button, Card, Switch, Text, TextInput } from 'react-native-paper';

import api from '@/api/client';

type Rule = { event: string; time: string; enabled: boolean; message: string };
type Schedule = { configured: boolean; timezone: string; rules: Rule[] };

export default function SmsReminderRules({ teamId }: { teamId: string }) {
  const { t } = useTranslation();
  const [data, setData] = useState<Schedule | null>(null);
  const [error, setError] = useState(false);
  const [saving, setSaving] = useState<string | null>(null);
  const [saved, setSaved] = useState<string | null>(null);
  const path = `/api/teams/${teamId}/sms-reminders`;

  useEffect(() => {
    let active = true;
    api.get<Schedule>(path).then(
      (value) => { if (active) setData(value); },
      () => { if (active) setError(true); }
    );
    return () => { active = false; };
  }, [path]);

  function edit(event: string, changes: Partial<Rule>) {
    setSaved(null);
    setError(false);
    setData((current) => current && ({
      ...current,
      rules: current.rules.map((rule) => rule.event === event ? { ...rule, ...changes } : rule),
    }));
  }

  async function save(rule: Rule) {
    setSaving(rule.event);
    setSaved(null);
    setError(false);
    try {
      const result = await api.put<Rule>(`${path}/${rule.event}`, rule);
      edit(rule.event, result);
      setSaved(rule.event);
    } catch {
      setError(true);
    } finally {
      setSaving(null);
    }
  }

  return (
    <View style={styles.group}>
      <Text variant="titleMedium">{t('smsReminders.title')}</Text>
      {error && <Text accessibilityLiveRegion="polite">{t('smsReminders.error')}</Text>}
      {data && <>
        <Text>{t('smsReminders.hint')}</Text>
        {!data.configured && <Text>{t('smsReminders.off')}</Text>}
        {data.rules.map((rule) => (
          <Card key={rule.event} mode="outlined">
            <Card.Content style={styles.group}>
              <Text variant="titleSmall">{t(`smsReminders.events.${rule.event}`)}</Text>
              <View style={styles.row}>
                <Text>{t('smsReminders.enabled')}</Text>
                <Switch value={rule.enabled} onValueChange={(enabled) => edit(rule.event, { enabled })}
                  disabled={saving !== null} accessibilityLabel={t('smsReminders.enabled')} />
              </View>
              <TextInput label={t('smsReminders.time')} accessibilityLabel={t('smsReminders.time')} value={rule.time} maxLength={5} editable={saving === null}
                onChangeText={(time) => edit(rule.event, { time })} />
              <TextInput label={t('smsReminders.message')} accessibilityLabel={t('smsReminders.message')} value={rule.message} maxLength={160} multiline
                editable={saving === null} onChangeText={(message) => edit(rule.event, { message })} />
              <Button mode="outlined" loading={saving === rule.event} onPress={() => save(rule)}
                disabled={saving !== null || !/^(0[89]|1[0-9]|2[01]):[0-5][0-9]$/.test(rule.time) || !rule.message.trim()}>
                {t('smsReminders.save')}
              </Button>
              {saved === rule.event && <Text accessibilityLiveRegion="polite">{t('smsReminders.saved')}</Text>}
            </Card.Content>
          </Card>
        ))}
      </>}
    </View>
  );
}

const styles = StyleSheet.create({
  group: { gap: 8, marginVertical: 8 },
  row: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between' },
});
