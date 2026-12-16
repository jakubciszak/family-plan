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

test('verified guardian changes only the child setting, without sending SMS', async ({ app, page }) => {
  const team = app.world.teams[0].id;
  const child = app.world.members[team].find((member) => member.role === 'member');
  child.guardianSmsRequired = false;
  await app.signIn();
  await app.goTo('Zespoły');

  await page.getByRole('button', { name: 'SMS do: ' + child.userName }).click();
  const control = page.getByRole('switch', { name: 'Wymagaj SMS-ów w tej grupie' });
  await expect(control).not.toBeChecked();
  await control.click();
  await expect(control).toBeChecked();
  expect(app.lastSent('PUT', '/api/teams/' + team + '/members/' + child.userId + '/guardian-sms').body).toEqual({ required: true });
  expect(app.sent('POST', '/api/teams/' + team + '/members/' + child.userId + '/sms')).toEqual([]);
});

test('group admin fills a missing phone without sending SMS', async ({ app, page }) => {
  const team = app.world.teams[0].id;
  const member = app.world.members[team].find((item) => item.role === 'member');
  member.canAddPhoneNumber = true;
  await app.signIn();
  await app.goTo('Zespoły');

  await page.getByRole('button', { name: 'SMS do: ' + member.userName }).click();
  await page.getByLabel('Numer telefonu członka', { exact: true }).fill('500 000 123');
  await page.getByRole('button', { name: 'Zapisz numer', exact: true }).click();
  await expect(page.getByText('Numer telefonu zapisany.')).toBeVisible();
  await expect(page.getByLabel('Numer telefonu członka', { exact: true })).toHaveCount(0);
  const base = '/api/teams/' + team + '/members/' + member.userId;
  expect(app.lastSent('PUT', base + '/phone-number').body).toEqual({ phoneNumber: '500 000 123' });
  expect(app.sent('POST', base + '/sms')).toEqual([]);
});
