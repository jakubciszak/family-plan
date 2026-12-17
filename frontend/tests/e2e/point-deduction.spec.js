const { test, expect } = require('@playwright/test');
const { setupAuthenticatedSession, mockApiResponses } = require('./fixtures');

test('group administrator deducts points and sees a non-task entry in the member calendar', async ({ page }) => {
    await page.route('**/api/**', (route) => route.fulfill({ status: 404, json: {} }));
    await setupAuthenticatedSession(page, 'user');
    await page.route('**/api/teams', (route) => route.fulfill({ json: mockApiResponses.userTeams }));
    await page.route('**/api/teams/team-1/members', (route) => route.fulfill({ json: {
        members: [{ id: 'm-1', userId: 'member-1', userName: 'Alex', userEmail: 'alex@example.com', role: 'member' }], invitations: [],
    } }));
    await page.route('**/api/task-executions/of/member-1', (route) => route.fulfill({ json: { executions: [] } }));
    await page.route('**/api/points/members/member-1/deduction-options', (route) => route.fulfill({ json: {
        teams: [{ id: 'team-1', name: 'Family Team' }], requestId: 'same-request',
    } }));
    let booked = false;
    const posts = [];
    const date = '2026-12-17';
    await page.route('**/api/points/week*', (route) => route.fulfill({ json: {
        weekStart: '2026-12-14', total: booked ? -4 : 0, bonusTotal: 0,
        days: Array.from({ length: 7 }, (_, index) => ({
            date: '2026-12-' + (14 + index), points: booked && index === 3 ? -4 : 0, bonus: 0,
        })),
    } }));
    await page.route('**/api/points/day*', (route) => route.fulfill({ json: {
        date, closed: false, total: -4, bonuses: [],
        tasks: [{ id: 'deduction-1', name: 'Missed agreed duty', kind: 'point_deduction', points: -4 }],
    } }));
    await page.route('**/api/teams/team-1/members/member-1/point-deductions', (route) => {
        posts.push(route.request().postDataJSON());
        booked = true;
        if (posts.length === 1) return route.abort();
        return route.fulfill({ status: 201, json: { id: 'deduction-1', date } });
    });

    await page.goto('/');
    await page.getByRole('button', { name: 'Teams', exact: true }).click();
    await page.getByRole('button', { name: /Family Team/ }).click();
    await page.getByRole('button', { name: 'Alex', exact: true }).click();
    await page.getByRole('button', { name: 'Deduct points' }).click();
    await page.getByLabel('Points to deduct (1–10,000)').fill('4');
    const save = page.getByRole('button', { name: 'Save deduction' });
    await expect(save).toBeDisabled();
    await page.getByLabel('Reason', { exact: true }).fill('Missed agreed duty');
    await save.click();
    await expect(page.getByRole('alert')).toContainText('Could not confirm the save');
    await save.click();
    await expect(page.getByText('Point deduction saved.', { exact: true })).toBeVisible();

    expect(posts).toEqual(Array(2).fill({ points: -4, reason: 'Missed agreed duty', requestId: 'same-request' }));
    const history = page.getByTestId('week-day-detail');
    await expect(history.getByText('Point deduction: Missed agreed duty')).toBeVisible();
    await expect(history.getByText('-4 points', { exact: true })).toBeVisible();
    await expect(history.getByRole('button', { name: /delete|move/i })).toHaveCount(0);
});
