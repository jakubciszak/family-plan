const { test, expect } = require('@playwright/test');
const { setupAuthenticatedSession, mockApiResponses } = require('./fixtures');

test('administrator drags blocks, connects handles and reloads a simulated graph', async ({ page }) => {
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
        return route.fulfill({ json: { messages: input.sample.streakAtRisk
            ? [{ channel: 'sms', message: input.definition.graph.nodes.find(({ id }) => id === 'message').value }]
            : [{ channel: 'push', message: 'Keep it up!' }] } });
    });
    const open = async () => {
        await page.goto('/');
        await page.getByRole('button', { name: 'Teams', exact: true }).click();
        await page.getByRole('button', { name: /Family Team/ }).click();
        await page.getByText('Communication workflows', { exact: false }).first().click();
        await expect(page.getByRole('region', { name: 'Workflow canvas' })).toBeVisible();
    };
    await open();
    await page.getByLabel('Draft name').fill('Evening streak');
    const canvas = page.getByRole('region', { name: 'Workflow canvas' });
    const node = (id) => canvas.locator('.react-flow__node[data-id="' + id + '"]');
    await node('message').click();
    await page.getByRole('textbox', { name: 'Message text', exact: true }).fill('You can still finish a task tonight.');

    const pane = canvas.locator('.react-flow__pane');
    const { width, height } = await pane.boundingBox();
    await page.getByRole('button', { name: 'Send push', exact: false }).dragTo(pane, {
        targetPosition: { x: width * .73, y: height * .48 },
    });
    const push = canvas.locator('.react-flow__node').filter({ hasText: 'Send push' });
    await expect(push).toBeVisible();
    await page.getByRole('textbox', { name: 'Message text', exact: true }).fill('Keep it up!');
    const pushId = await push.getAttribute('data-id');

    await node('filter').click();
    await page.getByRole('button', { name: 'Does not match → End this path' }).click();
    await page.getByRole('button', { name: 'Remove connection' }).click();
    const source = node('filter').locator('.source[data-handleid="no"]');
    const target = push.locator('.target[data-handleid="in"]');
    const drag = async (from, toX, toY) => {
        const box = await from.boundingBox();
        await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2);
        await page.mouse.down();
        await page.mouse.move(toX, toY, { steps: 18 });
        await page.mouse.up();
    };
    const targetBox = await target.boundingBox();
    await drag(source, targetBox.x + targetBox.width / 2, targetBox.y + targetBox.height / 2);
    await expect(canvas.locator('.react-flow__edge[data-id="filter:no"]')).toBeVisible();
    const start = node('start');
    const oldTransform = await start.evaluate((el) => el.style.transform);
    const startBox = await start.boundingBox();
    await drag(start, startBox.x + startBox.width / 2 + 19, startBox.y + startBox.height / 2 - 30);
    await expect.poll(() => start.evaluate((el) => el.style.transform)).not.toBe(oldTransform);

    await page.getByRole('button', { name: 'Simulate without sending' }).click();
    await expect(page.getByText('You can still finish a task tonight.', { exact: false }).last()).toBeVisible();
    await page.getByRole('checkbox', { name: 'Streak at risk', exact: true }).uncheck();
    await page.getByRole('button', { name: 'Simulate without sending' }).click();
    await expect(page.getByText('PUSH: Keep it up!')).toBeVisible();
    await page.getByRole('button', { name: 'Save draft' }).click();
    await expect(page.getByText('Draft saved. Workflow is not active.')).toBeVisible();
    expect(saved).toHaveLength(1);
    expect(saved[0].definition.graph.edges).toContainEqual({ from: 'filter', port: 'no', to: pushId });
    expect(saved[0].definition.graph.nodes.find(({ id }) => id === 'start').position).not.toEqual({ x: 25, y: 120 });
    expect(simulations.map((input) => input.sample.streakAtRisk)).toEqual([true, false]);
    await open();
    await page.locator('.communication-workflows-list select').selectOption('preview-1');
    await expect(push).toBeVisible();
    await expect(canvas.locator('.react-flow__edge[data-id="filter:no"]')).toBeVisible();
    expect(sends).toEqual([]);

    await push.click();
    await page.getByRole('button', { name: 'Remove block', exact: true }).click();
    await node('filter').click();
    await page.getByRole('combobox', { name: 'Connect to', exact: true }).selectOption('stop');
    await page.getByRole('button', { name: 'Connect', exact: true }).click();
    await page.route('**/api/teams/team-1/communication-workflows/preview-1', async (route) => {
        const { definition, revision } = route.request().postDataJSON();
        expect(revision).toBe(1);
        await route.fulfill({ json: { id: 'preview-1', revision: 2, definition } });
    });
    await page.getByRole('button', { name: 'Save draft', exact: true }).click();
    await expect(page.getByText('Draft saved. Workflow is not active.')).toBeVisible();

    let publication;
    await page.route('**/api/teams/team-1/communication-workflows/preview-1/publish', async (route) => {
        expect(route.request().postDataJSON()).toEqual({ revision: 2 });
        publication = { draftId: 'preview-1', generation: 'generation-1', revision: 2, active: true };
        await route.fulfill({ json: publication });
    });
    await page.route('**/api/teams/team-1/communication-workflows/preview-1/pause', async (route) => {
        expect(route.request().postDataJSON()).toEqual({ generation: 'generation-1' });
        await route.fulfill({ json: { ...publication, active: false } });
    });
    const publish = page.getByRole('button', { name: 'Publish workflow', exact: true });
    const pause = page.getByRole('button', { name: 'Pause workflow', exact: true });
    await page.getByLabel('Draft name').fill('Unsaved edit');
    await expect(publish).toBeDisabled();
    page.once('dialog', (dialog) => dialog.dismiss());
    await page.locator('.communication-workflows-list select').selectOption('');
    await expect(page.getByLabel('Draft name')).toHaveValue('Unsaved edit');
    await page.getByLabel('Draft name').fill('Evening streak');
    page.once('dialog', (dialog) => dialog.dismiss());
    await publish.click();
    expect(publication).toBeUndefined();
    page.once('dialog', (dialog) => dialog.accept());
    await publish.click();
    await expect(page.getByText('Active revision 2')).toBeVisible();
    await pause.click();
    await expect(page.getByText('Paused', { exact: true })).toBeVisible();
    expect(sends).toEqual([]);

    if (process.env.WORKFLOW_SCREENSHOT) {
        await page.evaluate(() => localStorage.setItem('i18nextLng', 'pl'));
        await page.reload();
        await page.getByRole('button', { name: 'Zespoły', exact: true }).click();
        await page.getByRole('button', { name: /Family Team/ }).click();
        await page.locator('.communication-workflows summary').click();
        await page.locator('.react-flow__node[data-id="message"]').click();
        await page.locator('.workflow-inspector textarea').fill('Zostało jeszcze dziś trochę czasu. Wykonaj zadanie, by utrzymać serię.');
        await expect(page.locator('.react-flow__edge-path')).toHaveCount(3);
        await page.locator('.workflow-studio').screenshot({ path: process.env.WORKFLOW_SCREENSHOT, animations: 'disabled' });
    }
});
