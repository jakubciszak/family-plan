const { test, expect } = require('./app');

test('administrator edits the evening SMS on a mobile viewport', async ({ app, page }) => {
  app.world.me.role = 'ROLE_ADMIN';
  const team = app.world.teams[0].id;
  const cors = { 'Access-Control-Allow-Origin': '*', 'Access-Control-Allow-Headers': 'authorization,content-type', 'Access-Control-Allow-Methods': 'GET,PUT,OPTIONS' };
  const writes = [];
  await page.route(`**/api/teams/${team}/sms-reminders`, (route) => route.fulfill({ headers: cors, json: {
    configured: true, timezone: 'Europe/Warsaw',
    rules: [{ event: 'streak_at_risk', time: '17:00', enabled: false, message: 'Sprawdź serię.' }],
  } }));
  await page.route(`**/api/teams/${team}/sms-reminders/streak_at_risk`, (route) => {
    if (route.request().method() === 'OPTIONS') return route.fulfill({ status: 204, headers: cors });
    const data = route.request().postDataJSON();
    writes.push(data);
    return route.fulfill({ headers: cors, json: data });
  });
  await app.signIn();
  await app.goTo('Zespoły');
  await expect(page.getByText('Zagrożona seria', { exact: true })).toBeVisible();
  await page.getByLabel('Reguła włączona', { exact: true }).click();
  await app.field('Godzina (GG:MM)').fill('17:10');
  await app.field('Treść SMS-a').fill('Jeszcze możesz uratować serię.');
  await page.getByRole('button', { name: 'Zapisz regułę' }).click();
  await expect(page.getByText('Reguła zapisana.')).toBeVisible();
  expect(writes).toEqual([{ event: 'streak_at_risk', time: '17:10', enabled: true, message: 'Jeszcze możesz uratować serię.' }]);
});
