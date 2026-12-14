import { test, expect, type Page } from '@playwright/test';

/**
 * 2.17 (Beacon spec 275 FR-017): a typed card with five actions on a phone (390 × 844, `phone-chromium` and
 * `phone-webkit` projects). The markup is the server's (ChatReferences::cardHtml()) with what the dock's
 * wireCardMenus() adds (the menu id and the trigger's `popovertarget`); the stylesheet is the bundle's own: the demo's
 * copy, or the checkout's file when CHAT_CSS_PATH is set (a run without the demo stack).
 *
 * Checked: on a narrow card 2 actions inline and the other 3 in the "More" menu (the CSS container query, no script
 * measuring); the open menu stays inside the viewport with every item reachable; Escape closes it and focus is back on
 * "More"; nothing scrolls sideways. On a wide card 3 inline, and "More" only when there is a fourth action.
 */
const ACTIONS: [string, string, string | null][] = [
  ['resolve', 'Resolve', 'post'],
  ['archive', 'Archive', 'post'],
  ['assign', 'Assign', 'select'],
  ['analyze', 'Analyze with AI', 'post'],
  ['open', 'Open issue', null],
];

function action(key: string, label: string, slot: number, run: string | null, menu: boolean): string {
  const item = menu ? ' nowo-chat-card__menu-item' : '';
  return run === null
    ? `<a class="nowo-chat-card__action nowo-chat-card__action--open${item}" href="/issues/a1" data-card-action="${key}" data-card-slot="${slot}">${label}</a>`
    : `<button type="button" class="nowo-chat-card__action nowo-chat-card__action--${run}${item}" data-card-action="${key}" data-card-slot="${slot}" data-card-run="${run}"${run === 'select' && !menu ? ' aria-expanded="false"' : ''}>${label}</button>`;
}

function cardHtml(count: number, id: string): string {
  const list = ACTIONS.slice(0, count);
  const menu =
    count > 2
      ? '<button type="button" class="nowo-chat-card__more" data-card-more aria-haspopup="menu" aria-expanded="false" popovertarget="' + id + '">More</button>' +
        '<span class="nowo-chat-card__menu" popover="auto" data-card-menu id="' + id + '"><span class="nowo-chat-card__menu-list" focusgroup="menu nomemory" aria-label="More actions">' +
        list
          .slice(2)
          .map(([key, label, run], index) => action(key, label, index + 2, run, true))
          .join('') +
        '</span></span>'
      : '';
  return (
    '<div class="nowo-chat-msg"><div class="nowo-chat-msg__content"><div class="nowo-chat-bubble"><p><span class="nowo-chat-ref nowo-chat-card nowo-chat-card--open nowo-chat-ref--block" data-card-type="issue_alert" data-card-id="a1" data-card-secret="0">' +
    '<span class="nowo-chat-card__head"><span class="nowo-chat-ref__type">Issue alert</span><span class="nowo-chat-ref__title">NullPointer in checkout</span>' +
    '<span class="nowo-chat-ref__subtitle">checkout.php</span><span class="nowo-chat-ref__badge nowo-chat-ref__badge--danger">unresolved</span></span>' +
    `<span class="nowo-chat-card__actions" data-card-actions="${count}">` +
    list.map(([key, label, run], slot) => action(key, label, slot, run, false)).join('') +
    menu +
    '</span></span></p></div></div></div>'
  );
}

async function mount(page: Page, count: number): Promise<void> {
  const file = process.env.CHAT_CSS_PATH;
  let link = '';
  if (file === undefined || file === '') {
    // The demo's copy of the bundle's stylesheet, as the full page loads it.
    await page.goto('/en/login');
    await page.getByLabel('Username').fill('alice');
    await page.getByLabel('Password').fill('password');
    await page.getByRole('button', { name: 'Sign in' }).click();
    await expect(page.getByTestId('demo-platform')).toContainText('alice');
    const stylesheet = page.locator('link[rel="stylesheet"][href*="nowo-chat.css"]');
    if ((await stylesheet.count()) === 0) {
      await page.goto('/chat/');
    }
    const href = await stylesheet.first().getAttribute('href');
    link = `<link rel="stylesheet" href="${new URL(href ?? '', page.url()).href}">`;
  }
  await page.setContent(
    '<!doctype html><html><head><meta name="viewport" content="width=device-width, initial-scale=1">' +
      link +
      '</head><body style="margin:0"><div class="nowo-chat" style="position:static;pointer-events:auto;padding:8px 16px">' +
      cardHtml(count, 'm' + count) +
      '</div></body></html>',
  );
  if (link === '') {
    await page.addStyleTag({ path: file });
  }
}

async function inlineKeys(page: Page): Promise<string[]> {
  return page.locator('.nowo-chat-card__actions > .nowo-chat-card__action:visible').evaluateAll((nodes) => nodes.map((node) => node.getAttribute('data-card-action') ?? ''));
}

async function menuKeys(page: Page): Promise<string[]> {
  return page.locator('.nowo-chat-card__menu-item:visible').evaluateAll((nodes) => nodes.map((node) => node.getAttribute('data-card-action') ?? ''));
}

test.describe('card actions on a phone (2.17, FR-017)', () => {
  test('two inline, three in a "More" menu that fits the screen and closes on Escape', async ({ page }, testInfo) => {
    await mount(page, 5);
    const actions = page.locator('.nowo-chat-card__actions');
    expect((await actions.boundingBox())?.width ?? 999).toBeLessThanOrEqual(320);
    expect(await inlineKeys(page)).toEqual(['resolve', 'archive']);
    const more = page.getByRole('button', { name: 'More' });
    await expect(more).toBeVisible();
    await expect(more).toHaveAttribute('aria-haspopup', 'menu');
    const menu = page.locator('[data-card-menu]');
    await expect(menu).toBeHidden();

    await more.focus();
    await page.keyboard.press('Enter');
    await expect(menu).toBeVisible();
    expect(await menuKeys(page)).toEqual(['assign', 'analyze', 'open']);
    const box = await menu.boundingBox();
    expect(box?.x ?? -1).toBeGreaterThanOrEqual(0);
    expect((box?.x ?? 0) + (box?.width ?? 999)).toBeLessThanOrEqual(390);
    expect((box?.y ?? 0) + (box?.height ?? 999)).toBeLessThanOrEqual(844);
    for (const key of ['assign', 'analyze', 'open']) {
      const item = page.locator(`.nowo-chat-card__menu-item[data-card-action="${key}"]`);
      await expect(item).toBeInViewport();
      expect((await item.boundingBox())?.height ?? 0).toBeGreaterThanOrEqual(28);
    }
    await page.screenshot({ path: testInfo.outputPath('card-actions-390.png') });

    await page.keyboard.press('Escape');
    await expect(menu).toBeHidden();
    await expect(more).toBeFocused();
    expect(await page.evaluate(() => document.scrollingElement?.scrollWidth ?? 0)).toBeLessThanOrEqual(390);
  });

  test('a wide card shows three inline, and "More" only for a fourth action', async ({ page }) => {
    await page.setViewportSize({ width: 800, height: 844 });
    await mount(page, 5);
    expect(await inlineKeys(page)).toEqual(['resolve', 'archive', 'assign']);
    await page.getByRole('button', { name: 'More' }).click();
    expect(await menuKeys(page)).toEqual(['analyze', 'open']);

    await mount(page, 3);
    expect(await inlineKeys(page)).toEqual(['resolve', 'archive', 'assign']);
    await expect(page.locator('[data-card-more]')).toBeHidden();
    await page.setViewportSize({ width: 390, height: 844 });
    expect(await inlineKeys(page)).toEqual(['resolve', 'archive']);
    await expect(page.locator('[data-card-more]')).toBeVisible();
  });
});
