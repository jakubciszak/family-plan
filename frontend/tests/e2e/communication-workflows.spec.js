const { test, expect } = require('@playwright/test');
const { setupAuthenticatedSession, mockApiResponses } = require('./fixtures');

test('group administrator configures and previews an isolated workflow draft', async ({ page }) => {
    await page.route('**/api/**', (route) => route.fulfill({ status: 404, json: {} }));
    await setupAuthenticatedSession(page, 'user');
    await page.route('**/api/teams', (route) => route.fulfill({ json: mockApiResponses.userTeams }));
    await page.route('**/api/teams/team-1/members', (route) => route.fulfill({ json: { members: [] } }));
    const saved = [];
    const simulations = [];
    const sends = [];
    await page.route('**/api/**/sms', (route) => { sends.push(route.request().url()); return route.abort(); });
    await page.route('**/api/teams/team-1/communication-workflows', (route) => {
        if (route.request().method() === 'POST') {
            const item = { id: 'preview-1', revision: 1, definition: route.request().postDataJSON().definition };
            saved.push(item);
            return route.fulfill({ status: 201, json: item });
        }
        return route.fulfill({ json: { drafts: saved, catalog: {
            events: ['task_execution.completed', 'points.awarded'],
            segments: ['active_members', 'no_task_completed_today', 'streak_at_risk'],
        } } });
    });
    await page.route('**/api/teams/team-1/communication-workflows/preview', (route) => {
        const input = route.request().postDataJSON();
        simulations.push(input);
        return route.fulfill({ json: { message: input.sample.streakAtRisk ? input.definition.action : null } });
    });
    await page.goto('/');
    await page.getByRole('button', { name: 'Teams', exact: true }).click();
    await page.getByRole('button', { name: /Family Team/ }).click();
    await page.getByText('Communication workflows', { exact: false }).first().click();
    await page.getByLabel('Draft name').fill('Evening streak');
    await page.getByLabel('Message text').fill('You can still finish a task tonight.');
    await page.getByRole('button', { name: 'Simulate without sending' }).click();
    await expect(page.getByText('Message preview if sent')).toBeVisible();
    await page.getByRole('checkbox', { name: 'Streak at risk', exact: true }).uncheck();
    await page.getByRole('button', { name: 'Simulate without sending' }).click();
    await expect(page.getByText('No action: recipient does not match the segment')).toBeVisible();
    await page.getByRole('button', { name: 'Save draft' }).click();
    await expect(page.getByText('Draft saved. Workflow is not active.')).toBeVisible();
    expect(saved).toHaveLength(1);
    expect(simulations.map((input) => input.sample.streakAtRisk)).toEqual([true, false]);
    expect(sends).toEqual([]);
});
