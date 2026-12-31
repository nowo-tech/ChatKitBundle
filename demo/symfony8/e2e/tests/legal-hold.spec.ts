import { test, expect, type Locator, type Page } from '@playwright/test';

/**
 * 2.51 (spec 028) — a legal hold is invisible. The demo runs with its hold on (`make test-e2e-hold`): Alice deletes two
 * messages whose texts stay stored, and an expired message that the purge kept is stored too. Bob sees the deleted ones
 * as any deleted message everywhere, never the expired one, and nothing he loads has a word of what is kept.
 * `app:demo:legal-hold` prepares the expired message, and checks afterwards that the texts really are kept.
 * Projects `legal-hold-desktop` (1280 × 720) and `legal-hold-phone` (390 × 844).
 */
test.describe.configure({ timeout: 120_000 });

/** In every text Alice deletes; never typed in a search, so the echo of a query is not taken for a trace. */
const SECRET = 'velvetfern';
/** The expired message is "heldexpired zebrawood4711" (LegalHoldDemoCommand). */
const EXPIRED_SECRET = 'zebrawood4711';

const menu = (page: Page): Locator => page.locator('.nowo-ui-context-menu:not(.nowo-ui-context-menu--sub)');
const byId = (page: Page, id: string): Locator => page.locator(`.nowo-chat-pagemode .nowo-chat-msg[data-id="${id}"]`);

async function signIn(page: Page, username: string): Promise<void> {
  await page.route('**/.well-known/mercure**', (route) => route.abort());
  await page.route('**/_wdt/**', (route) => route.abort());
  await page.goto('/en/login');
  await page.getByLabel('Username').fill(username);
  await page.getByLabel('Password').fill('password');
  await page.getByRole('button', { name: 'Sign in' }).click();
  await expect(page.getByTestId('demo-platform')).toContainText(username);
}

async function openWith(page: Page, name: string): Promise<void> {
  await page.goto('/chat/');
  await page.locator('.nowo-chat-row, .nowo-chat-sidebar__item', { hasText: name, hasNotText: 'General' }).first().click();
  await expect(page.locator('.nowo-chat-pagemode .nowo-chat-msg').last()).toBeVisible();
}

/** Sends a message and returns its row id. */
async function send(page: Page, text: string): Promise<string> {
  const input = page.locator('.nowo-chat-pagemode [data-part="input"]').first();
  await input.fill(text);
  await input.press('Enter');
  const message = page.locator('.nowo-chat-pagemode .nowo-chat-msg--mine:not(.nowo-chat-msg--pending)', { hasText: text });
  await expect(message.locator('[data-part="menu"]')).toBeAttached();
  return (await message.getAttribute('data-id'))!;
}

async function choose(page: Page, message: Locator, item: string): Promise<void> {
  await message.scrollIntoViewIfNeeded();
  // A scroll of the thread closes the menu: let it settle first.
  await page.waitForTimeout(1000);
  await message.locator('.nowo-chat-bubble').click({ button: 'right' });
  await menu(page).getByRole('menuitem', { name: item, exact: true }).click();
}

/** The row of Alice in the dock's conversation list, with the preview of the last message. */
async function preview(page: Page): Promise<Locator> {
  await page.goto('/en');
  await expect(page.locator('.nowo-chat-launcher')).toBeVisible();
  await page.waitForTimeout(500);
  // The dock comes back open when it was open on the page before.
  if ((await page.locator('.nowo-chat-panel.is-open').count()) === 0) {
    await page.locator('.nowo-chat-launcher').click();
  }
  const row = page.locator('.nowo-chat-list .nowo-chat-row', { hasText: 'Alice Martin', hasNotText: 'General' });
  await expect(row).toBeVisible();
  return row;
}

test('what a hold keeps shows nowhere to the other person', async ({ page: alice, browser }) => {
  const word = `quagga${Date.now()}`;
  const reply = `Reply that stays ${word.slice(-6)}`;

  // Alice: a pinned message with a thread, then the last message of the conversation.
  await signIn(alice, 'alice');
  await openWith(alice, 'Bob Lee');
  const root = await send(alice, `${word} root ${SECRET}`);
  await choose(alice, byId(alice, root), 'Pin');
  await expect(alice.locator('.nowo-chat-pagemode .nowo-chat-pins')).toContainText(SECRET);
  await choose(alice, byId(alice, root), 'Reply in thread');
  const pane = alice.locator('[data-part="thread-panel"]');
  await pane.getByRole('textbox', { name: 'Reply in thread' }).fill(reply);
  await pane.getByRole('textbox', { name: 'Reply in thread' }).press('Enter');
  await expect(pane.locator('[data-part="thread-reply"]', { hasText: reply })).toBeVisible();
  await alice.keyboard.press('Escape');
  await expect(pane).toHaveCount(0);
  const last = await send(alice, `${word} last ${SECRET}`);

  // Bob (his own session, on the project's screen) reads both everywhere first: the places below are the right ones.
  const session = await browser.newContext();
  const bob = await session.newPage();
  await signIn(bob, 'bob');
  await expect(await preview(bob)).toContainText(SECRET);
  await openWith(bob, 'Alice Martin');
  for (const id of [root, last]) {
    await expect(byId(bob, id).locator('.nowo-chat-bubble')).toContainText(SECRET);
  }
  await expect(bob.locator('.nowo-chat-pagemode .nowo-chat-pins')).toContainText(SECRET);
  await bob.goto(`/chat/search?q=${word}`);
  await expect(bob.getByTestId('chat-search-item')).toHaveCount(2);

  // Alice deletes both.
  await openWith(alice, 'Bob Lee');
  for (const id of [root, last]) {
    await choose(alice, byId(alice, id), 'Delete');
    await byId(alice, id).locator('[data-part="confirm"]').click();
    await expect(byId(alice, id).locator('.nowo-chat-bubble--deleted')).toBeVisible();
  }

  // From here on, everything Bob's browser loads is read.
  const loaded: Array<Promise<{ url: string; type: string; body: string }>> = [];
  bob.on('response', (response) => {
    const type = response.headers()['content-type'] ?? '';
    if (/json|html/.test(type)) {
      loaded.push(response.text().then((body) => ({ url: response.url(), type, body }), () => ({ url: response.url(), type, body: '' })));
    }
  });
  const nothingKept = async (): Promise<void> => {
    const html = await bob.content();
    expect(html).not.toContain(SECRET);
    expect(html).not.toContain(EXPIRED_SECRET);
    // Before the next page: a body can no longer be read once its page is gone.
    await bob.waitForLoadState('networkidle');
    await Promise.all(loaded);
  };

  // The list.
  await expect(await preview(bob)).toContainText('This message was deleted');
  await nothingKept();

  // The conversation, its pins and the thread.
  await openWith(bob, 'Alice Martin');
  for (const id of [root, last]) {
    await expect(byId(bob, id).locator('.nowo-chat-bubble--deleted')).toHaveText('This message was deleted');
  }
  await expect(bob.locator('.nowo-chat-pagemode .nowo-chat-msg', { hasText: 'heldexpired' })).toHaveCount(0);
  await expect(bob.locator('.nowo-chat-pins', { hasText: word })).toHaveCount(0);
  await nothingKept();
  await byId(bob, root).locator('[data-part="thread-summary"]').click();
  const thread = bob.locator('[data-part="thread-panel"]');
  await expect(thread.locator('[data-part="thread-reply"]', { hasText: reply })).toBeVisible();
  await expect(thread.locator('[data-part="thread-root"] .nowo-chat-bubble--deleted')).toHaveText('This message was deleted');
  await nothingKept();

  // The search, for the deleted messages and for the expired one.
  for (const query of [word, 'heldexpired']) {
    await bob.goto(`/chat/search?q=${query}`);
    await expect(bob.getByTestId('chat-search-empty')).toBeVisible();
    await expect(bob.getByTestId('chat-search-item')).toHaveCount(0);
    await nothingKept();
  }

  const answers = await Promise.all(loaded);
  // The thread came as JSON and the pages as HTML: the last check is not empty.
  expect(answers.filter(({ type, body }) => type.includes('json') && body.includes(reply)).length).toBeGreaterThan(0);
  expect(answers.filter(({ type, body }) => type.includes('html') && body !== '').length).toBeGreaterThanOrEqual(4);
  expect(answers.filter(({ body }) => body.includes(SECRET) || body.includes(EXPIRED_SECRET)).map(({ url }) => url)).toEqual([]);
  await session.close();
});
