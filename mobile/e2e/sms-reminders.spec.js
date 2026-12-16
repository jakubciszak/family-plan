const { test, expect } = require('./app');

test('administrator edits the evening SMS on a mobile viewport', async ({ app, page }) => {
  app.world.me.role = 'ROLE_USER';
  const team = app.world.teams[0].id;
  app.world.smsConfigured = true;
  app.world.smsReminderRules[team] = [
    { event: 'streak_at_risk', time: '17:00', enabled: false, message: 'Sprawdź serię.' },
  ];
  await app.signIn();
  await app.goTo('Zespoły');
  await expect(page.getByLabel(/SMS do:/).first()).toBeVisible();
  await expect(page.getByText('Zagrożona seria', { exact: true })).toBeVisible();
  await page.getByLabel('Reguła włączona', { exact: true }).click();
  await app.field('Godzina (GG:MM)').fill('17:10');
  await app.field('Treść SMS-a').fill('Jeszcze możesz uratować serię.');
  await page.getByRole('button', { name: 'Zapisz regułę' }).click();
  await expect(page.getByText('Reguła zapisana.')).toBeVisible();
  expect(app.lastSent('PUT', `/api/teams/${team}/sms-reminders/streak_at_risk`).body).toEqual({
    event: 'streak_at_risk', time: '17:10', enabled: true, message: 'Jeszcze możesz uratować serię.',
  });
});
