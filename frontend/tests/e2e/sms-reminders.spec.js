const { test, expect } = require('@playwright/test');
const { setupAuthenticatedSession, mockApiResponses } = require('./fixtures');

test('team admin saves a timed rule and manually sends to a member', async ({ page }) => {
    await page.route('**/api/**', (route) => route.fulfill({ status: 404, json: {} }));
    await setupAuthenticatedSession(page, 'user');
    await page.route('**/api/teams', (route) => route.fulfill({ json: mockApiResponses.userTeams }));
    await page.route('**/api/teams/invitations', (route) => route.fulfill({ json: { invitations: [] } }));
    await page.route('**/api/teams/team-1/members', (route) => route.fulfill({ json: {
        members: [{ id: 'm-1', userId: 'member-1', userName: 'Alex', userEmail: 'alex@example.com', role: 'member' }],
        invitations: [],
    } }));
    await page.route('**/api/teams/team-1/sms-reminders', (route) => route.fulfill({ json: {
        configured: true,
        timezone: 'Europe/Warsaw',
        rules: [{ event: 'streak_at_risk', time: '17:00', enabled: false, message: 'A reminder' }],
    } }));
    const ruleWrites = [];
    await page.route('**/api/teams/team-1/sms-reminders/streak_at_risk', (route) => {
        ruleWrites.push(route.request().postDataJSON());
        return route.fulfill({ json: ruleWrites[0] });
    });
    const sends = [];
    await page.route('**/api/teams/team-1/members/member-1/sms', (route) => {
        sends.push(route.request().postDataJSON());
        return route.fulfill({ status: 202, json: { status: 'accepted' } });
    });

    await page.goto('/');
    await page.getByRole('button', { name: 'Teams', exact: true }).click();
    await page.getByRole('button', { name: /Family Team/ }).click();
    const rule = page.getByRole('group', { name: 'Streak at risk' });
    await rule.getByRole('switch', { name: 'Rule enabled' }).click();
    await rule.getByLabel('Time (HH:MM)').fill('17:20');
    await rule.getByLabel('SMS text').fill('Your streak is at risk.');
    await rule.getByRole('button', { name: 'Save rule' }).click();
    await expect(rule.getByText('Rule saved.')).toBeVisible();
    expect(ruleWrites).toEqual([{ event: 'streak_at_risk', time: '17:20', enabled: true, message: 'Your streak is at risk.' }]);
    expect(sends).toEqual([]);

    await page.locator('.member-card').filter({ hasText: 'Alex' }).getByRole('button', { name: 'SMS', exact: true }).click();
    const dialog = page.getByRole('dialog', { name: 'SMS to Alex' });
    await dialog.getByLabel('Message (max. 160 characters)').fill('See you soon.');
    await dialog.getByRole('button', { name: 'Send SMS' }).click();
    await expect(page.getByText('SMS accepted by the provider for sending.')).toBeVisible();
    expect(sends).toEqual([{ message: 'See you soon.' }]);
});

test('guardian can enable required SMS for the linked child but not another member', async ({ page }) => {
    await page.route('**/api/**', (route) => route.fulfill({ status: 404, json: {} }));
    await setupAuthenticatedSession(page, 'user');
    await page.route('**/api/teams', (route) => route.fulfill({ json: mockApiResponses.userTeams }));
    await page.route('**/api/teams/invitations', (route) => route.fulfill({ json: { invitations: [] } }));
    await page.route('**/api/teams/team-1/members', (route) => route.fulfill({ json: {
        members: [
            { id: 'm-1', userId: 'child', userName: 'Alex', userEmail: 'alex@example.com', role: 'member', guardianSmsRequired: false },
            { id: 'm-2', userId: 'adult', userName: 'Pat', userEmail: 'pat@example.com', role: 'member' },
        ],
        invitations: [],
    } }));
    let writes = 0;
    await page.route('**/api/teams/team-1/members/child/guardian-sms', (route) => {
        expect(route.request().method()).toBe('PUT');
        expect(route.request().postDataJSON()).toEqual({ required: true });
        writes++;
        return route.fulfill({ json: { required: true } });
    });
    await page.goto('/');
    await page.getByRole('button', { name: 'Teams', exact: true }).click();
    await page.getByRole('button', { name: /Family Team/ }).click();
    await page.locator('.member-card').filter({ hasText: 'Pat' }).getByRole('button', { name: 'SMS', exact: true }).click();
    await expect(page.getByRole('checkbox', { name: 'Require SMS in this team' })).toHaveCount(0);
    await page.getByRole('button', { name: 'Cancel', exact: true }).click();
    await page.locator('.member-card').filter({ hasText: 'Alex' }).getByRole('button', { name: 'SMS', exact: true }).click();
    const control = page.getByRole('checkbox', { name: 'Require SMS in this team' });
    await expect(control).not.toBeChecked();
    await control.click();
    await expect(control).toBeChecked();
    expect(writes).toBe(1);
});

test('group admin can fill in a missing phone without sending SMS', async ({ page }) => {
    await page.route('**/api/**', (route) => route.fulfill({ status: 404, json: {} }));
    await setupAuthenticatedSession(page, 'user');
    await page.route('**/api/teams', (route) => route.fulfill({ json: mockApiResponses.userTeams }));
    await page.route('**/api/teams/invitations', (route) => route.fulfill({ json: { invitations: [] } }));
    await page.route('**/api/teams/team-1/members', (route) => route.fulfill({ json: {
        members: [{ id: 'm-1', userId: 'member-1', userName: 'Alex', userEmail: 'alex@example.com', role: 'member', canAddPhoneNumber: true }],
    } }));
    const sends = [];
    await page.route('**/api/teams/team-1/members/member-1/sms', (route) => {
        sends.push(route.request().postDataJSON());
        return route.fulfill({ json: { status: 'accepted' } });
    });
    let saved;
    await page.route('**/api/teams/team-1/members/member-1/phone-number', (route) => {
        expect(route.request().method()).toBe('PUT');
        saved = route.request().postDataJSON();
        return route.fulfill({ json: { canAddPhoneNumber: false } });
    });
    await page.goto('/');
    await page.getByRole('button', { name: 'Teams', exact: true }).click();
    await page.getByRole('button', { name: /Family Team/ }).click();
    await page.locator('.member-card').filter({ hasText: 'Alex' }).getByRole('button', { name: 'SMS', exact: true }).click();
    const dialog = page.getByRole('dialog', { name: 'SMS to Alex' });
    await dialog.getByLabel('Member phone number').fill('500 000 123');
    await dialog.getByRole('button', { name: 'Save phone number' }).click();
    await expect(page.getByText('Phone number saved.')).toBeVisible();
    await expect(dialog.getByLabel('Member phone number')).toHaveCount(0);
    expect(saved).toEqual({ phoneNumber: '500 000 123' });
    expect(sends).toEqual([]);
});
