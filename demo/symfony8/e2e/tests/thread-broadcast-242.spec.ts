import { test, expect, type Page } from '@playwright/test';

/**
 * 2.42 (spec 027) — "Also send to Bob Lee" in the thread pane: a native checkbox, unchecked; a reply sent with it ticked
 * shows in its thread (marked "Also sent to …") and in the conversation's timeline with the "replied to a thread:"
 * row, which opens the thread at the reply. The box is unchecked again after the send.
 */
test.describe.configure({ timeout: 90_000 });
test.use({ viewport: { width: 1280, height: 800 } });

async function signIn(page: Page, username: string): Promise<void> {
  await page.goto('/en/login');
  await page.getByLabel('Username').fill(username);
  await page.getByLabel('Password').fill('password');
  await page.getByRole('button', { name: 'Sign in' }).click();
  await expect(page.getByTestId('demo-platform')).toContainText(username);
}

test('the pane checkbox sends the reply to the conversation too, with its context line', async ({ page }) => {
  await page.route('**/.well-known/mercure**', (route) => route.abort());
  await page.route('**/_wdt/**', (route) => route.abort());
  await signIn(page, 'alice');
  await page.goto('/chat/');
  await page.locator('.nowo-chat-row, .nowo-chat-sidebar__item', { hasText: 'Bob Lee' }).first().click();
  const conversation = page.locator('.nowo-chat-pagemode .nowo-chat-window');
  const log = conversation.locator('[data-part="log"]');
  const input = conversation.locator('[data-part="input"]');

  const text = `Broadcast root ${Date.now()}`;
  await input.fill(text);
  await input.press('Enter');
  const root = log.locator('.nowo-chat-msg--mine:not(.nowo-chat-msg--pending)', { hasText: text });
  await expect(root.locator('[data-part="menu"]')).toBeAttached();
  await root.scrollIntoViewIfNeeded();
  await page.waitForTimeout(300);
  await root.locator('.nowo-chat-bubble').click({ button: 'right' });
  await page.locator('.nowo-ui-context-menu:not(.nowo-ui-context-menu--sub)').getByRole('menuitem', { name: 'Reply in thread', exact: true }).click();
  const pane = page.locator('[data-part="thread-panel"]');
  await expect(pane).toBeVisible();

  // A native checkbox, labelled with the conversation's name, unchecked.
  const box = pane.getByRole('checkbox', { name: 'Also send to Bob Lee' });
  await expect(box).toBeVisible();
  await expect(box).not.toBeChecked();
  // Attachments are off in the demo: the pane composer has no files button.
  await expect(pane.locator('[data-part="thread-attach-file"]')).toHaveCount(0);

  // A plain reply stays in the thread.
  const reply = pane.getByRole('textbox', { name: 'Reply in thread' });
  await reply.fill('Only in the thread');
  await reply.press('Enter');
  await expect(pane.locator('[data-part="thread-reply"]', { hasText: 'Only in the thread' })).toBeVisible();
  await expect(log.locator('.nowo-chat-msg', { hasText: 'Only in the thread' })).toHaveCount(0);

  // Ticked: the reply is in both places; the box is unchecked again.
  await box.check();
  await reply.fill('Also in the conversation');
  await reply.press('Enter');
  const inPane = pane.locator('[data-part="thread-reply"]', { hasText: 'Also in the conversation' });
  await expect(inPane).toBeVisible();
  await expect(inPane.locator('[data-part="thread-broadcast-marker"]')).toHaveText('Also sent to Bob Lee');
  await expect(box).not.toBeChecked();
  const inLog = log.locator('.nowo-chat-msg', { hasText: 'Also in the conversation' });
  await expect(inLog).toHaveCount(1);
  const context = inLog.locator('[data-part="thread-broadcast-context"]');
  await expect(context).toBeVisible();
  await expect(context).toContainText('replied to a thread:');
  await expect(context).toContainText(text);

  // The context row opens the thread (closing it first shows it reopens).
  await pane.getByRole('button', { name: 'Close thread' }).click();
  await expect(pane).toBeHidden();
  await context.click();
  await expect(page.locator('[data-part="thread-panel"]')).toBeVisible();
  await expect(page.locator('[data-part="thread-panel"] [data-part="thread-reply"]', { hasText: 'Also in the conversation' })).toBeVisible();

  // After a reload it is still in the timeline, once.
  await page.reload();
  await page.locator('.nowo-chat-row, .nowo-chat-sidebar__item', { hasText: 'Bob Lee' }).first().click();
  await expect(page.locator('.nowo-chat-pagemode .nowo-chat-window [data-part="log"] .nowo-chat-msg', { hasText: 'Also in the conversation' })).toHaveCount(1);
});
