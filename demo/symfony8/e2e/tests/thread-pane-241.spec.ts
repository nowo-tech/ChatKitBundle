import { test, expect, type Page, type Locator } from '@playwright/test';
import { mkdirSync } from 'node:fs';
import { resolve } from 'node:path';

/**
 * 2.41 (spec 026) — the thread pane on the desktop (1280 × 800): in the full-page chat it docks next to the
 * conversation, which stays readable and usable; the divider resizes it from the keyboard and the width is kept; the
 * replies are the channel's own lines and the composer is the channel's. In the floating dock it slides over the
 * window, with a back button. THREAD_PANE_SHOTS=<dir> also saves light, dark and more-contrast captures.
 */
test.describe.configure({ timeout: 90_000 });
test.use({ viewport: { width: 1280, height: 800 } });

const shots = process.env.THREAD_PANE_SHOTS ? resolve(process.env.THREAD_PANE_SHOTS) : null;

async function signIn(page: Page, username: string): Promise<void> {
  await page.goto('/en/login');
  await page.getByLabel('Username').fill(username);
  await page.getByLabel('Password').fill('password');
  await page.getByRole('button', { name: 'Sign in' }).click();
  await expect(page.getByTestId('demo-platform')).toContainText(username);
}

async function capture(page: Page, name: string): Promise<void> {
  if (shots === null) {
    return;
  }
  mkdirSync(shots, { recursive: true });
  for (const [scheme, contrast] of [['light', 'no-preference'], ['dark', 'no-preference'], ['light', 'more']] as const) {
    await page.emulateMedia({ colorScheme: scheme, contrast });
    await page.evaluate((value) => document.documentElement.setAttribute('data-theme', value), scheme);
    await page.waitForTimeout(250);
    await page.screenshot({ path: resolve(shots, `${name}-${scheme}${contrast === 'more' ? '-contrast' : ''}.png`) });
  }
  await page.emulateMedia({ colorScheme: 'light', contrast: 'no-preference' });
}

/** Sends a root and two replies (the second one grouped with the first). */
async function thread(page: Page, input: Locator, scope: Locator): Promise<{ root: Locator; pane: Locator }> {
  const text = `Pane root ${Date.now()}`;
  await input.fill(text);
  await input.press('Enter');
  const root = scope.locator('.nowo-chat-msg--mine:not(.nowo-chat-msg--pending)', { hasText: text });
  await expect(root.locator('[data-part="menu"]')).toBeAttached();
  await root.scrollIntoViewIfNeeded();
  await page.waitForTimeout(300);
  await root.locator('.nowo-chat-bubble').click({ button: 'right' });
  await page.locator('.nowo-ui-context-menu:not(.nowo-ui-context-menu--sub)').getByRole('menuitem', { name: 'Reply in thread', exact: true }).click();
  const pane = page.locator('[data-part="thread-panel"]');
  await expect(pane).toBeVisible();
  const reply = pane.getByRole('textbox', { name: 'Reply in thread' });
  await expect(reply).toBeFocused();
  for (const line of ['First **reply** with `code`', 'Second reply']) {
    await reply.fill(line);
    await reply.press('Enter');
    await expect(pane.locator('[data-part="thread-reply"]', { hasText: line.replace(/[*`]/g, '') })).toBeVisible();
  }
  return { root, pane };
}

test('full-page chat: the pane docks next to the conversation, resizes and remembers its width', async ({ page }) => {
  await page.route('**/.well-known/mercure**', (route) => route.abort());
  await page.route('**/_wdt/**', (route) => route.abort());
  await signIn(page, 'alice');
  await page.goto('/chat/');
  await page.locator('.nowo-chat-row, .nowo-chat-sidebar__item', { hasText: 'Bob Lee' }).first().click();
  const conversation = page.locator('.nowo-chat-pagemode .nowo-chat-window');
  const input = conversation.locator('[data-part="input"]');
  const { root, pane } = await thread(page, input, conversation.locator('[data-part="log"]'));
  await expect(page.getByRole('complementary', { name: 'Thread in Bob Lee' })).toBeVisible();
  // Docked: the pane is on the right, the conversation keeps the rest and is still usable.
  const frame = (await conversation.boundingBox())!;
  const box = (await pane.boundingBox())!;
  expect(box.x).toBeGreaterThan(frame.x + 250);
  expect(Math.round(box.x + box.width)).toBeLessThanOrEqual(Math.round(frame.x + frame.width));
  await expect(root).toBeInViewport();
  await expect(pane.getByRole('button', { name: 'Close thread' })).toBeVisible();
  await expect(pane.locator('[data-part="thread-back"]')).toBeHidden();
  await input.fill('typed while the thread is open');
  await expect(input).toHaveValue('typed while the thread is open');
  await input.fill('');
  // The replies are channel lines: avatar or spacer, grouped, hover actions, the 2.39.1 code styling.
  const lines = pane.locator('[data-part="thread-reply"] .nowo-chat-msg');
  await expect(lines).toHaveCount(2);
  await expect(lines.nth(0)).toHaveClass(/nowo-chat-msg--group-start/);
  await expect(lines.nth(1)).not.toHaveClass(/nowo-chat-msg--group-start/);
  await expect(lines.nth(0).locator('code')).toHaveText('code');
  await expect(pane.locator('[data-part="thread-count"]')).toHaveText('2 replies');
  await expect(pane.locator('[data-part="thread-composer"] [data-part="format-toggle"]')).toBeVisible();
  // The divider: → narrows the pane by 16 px (← widens it); the width survives a reload.
  const divider = pane.getByRole('separator', { name: 'Resize the thread pane' });
  await divider.focus();
  const before = Number(await divider.getAttribute('aria-valuenow'));
  await page.keyboard.press('ArrowRight');
  await expect(divider).toHaveAttribute('aria-valuenow', String(before - 16));
  await capture(page, 'thread-pane-page');
  await page.reload();
  await page.locator('.nowo-chat-row, .nowo-chat-sidebar__item', { hasText: 'Bob Lee' }).first().click();
  const summary = conversation.locator('[data-part="thread-summary"]').last();
  await summary.click();
  await expect(pane).toBeVisible();
  expect(Math.round((await pane.boundingBox())!.width)).toBe(before - 16);
  // Escape closes it and focus goes back to "2 replies"; the conversation takes the whole width again.
  await pane.getByRole('textbox', { name: 'Reply in thread' }).press('Escape');
  await expect(pane).toHaveCount(0);
  await expect(summary).toBeFocused();
});

test('floating dock: the pane slides over the window with a back button', async ({ page }) => {
  await page.route('**/.well-known/mercure**', (route) => route.abort());
  await page.route('**/_wdt/**', (route) => route.abort());
  await signIn(page, 'alice');
  await page.locator('.nowo-chat-launcher').click();
  await page.locator('.nowo-chat-list .nowo-chat-row', { hasText: 'Bob Lee', hasNotText: 'General' }).click();
  const window = page.locator('.nowo-chat-dock .nowo-chat-window', { hasText: 'Bob Lee' });
  await expect(window).toBeVisible();
  const { pane } = await thread(page, window.locator('[data-part="input"]'), window.locator('[data-part="log"]'));
  await page.evaluate(() => Promise.all(document.getAnimations().map((a) => a.finished.catch(() => undefined))));
  const frame = (await window.boundingBox())!;
  const box = (await pane.boundingBox())!;
  expect(Math.abs(box.x - frame.x)).toBeLessThanOrEqual(2);
  expect(Math.abs(box.width - frame.width)).toBeLessThanOrEqual(2);
  await expect(pane.locator('[data-part="thread-resizer"]')).toBeHidden();
  await capture(page, 'thread-pane-dock');
  await pane.getByRole('button', { name: 'Back to Bob Lee' }).click();
  await expect(pane).toHaveCount(0);
  await expect(window.locator('[data-part="thread-summary"]').last()).toBeFocused();
});
