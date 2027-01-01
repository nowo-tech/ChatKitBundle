import { test, expect, type Page } from '@playwright/test';
import { mkdirSync, writeFileSync } from 'node:fs';
import { resolve } from 'node:path';

/**
 * 2.50.1 (CK-UNANCHORED-HAS): the full-height page rule (web_ui.page.full_height, class nowo-chat-page--fill) tested
 * `[class*="nowo-ui-host-page--"]` inside a `:has()` with a bare subject, so every class change restyled far more than
 * the changed element: a host measured 80–90 ms per key in an editor.
 *
 * Two checks on the full-page chat, with the page's nowo-chat.css as shipped ("after") and with the 2.50.0 rule in its
 * place ("before", the exact 1.21–2.50.0 text):
 *   1. typing into a contenteditable that already holds 5 000 characters, in a modal dialog over a large page (about
 *      3 000 more elements), with the three layout reads per key an editor makes. Gates: the class-toggle probe of the
 *      report is several times cheaper than with the 2.50.0 rule (main check), and so is the CDP style recalc time;
 *   2. the fill layout is the same box for box at 390, 768 and 1440 px (the content area keeps the demo's own CSS):
 *      under the UiKit content area, the UiKit bridge wrapper, a bridge wrapper in a host's own `<main>`, a parent
 *      marked `nowo-chat-page-host`, a bridge wrapper in a `div.container` or a `<section>`, a host `div` or
 *      `<article>` as parent, and a wrapper with only `nowo-ui-host-page--page` (630 px tall, not the 384 px minimum);
 *      a `data-nowo-ui-bundle` wrapper without host-page classes is the same too. A bare `.nowo-ui-host-page` wrapper
 *      is the one documented difference: 2.50.1 makes the element around it a flex column, 2.50.0 did not.
 * FILL_HAS_OUT=<dir> writes the numbers (JSON) and screenshots there.
 */
test.describe.configure({ timeout: 180_000 });

const out = process.env.FILL_HAS_OUT ? resolve(process.env.FILL_HAS_OUT) : null;

/** The 2.50.0 rule, verbatim. */
const LEGACY_RULE = `:has(> [class*="nowo-ui-host-page--"] > .nowo-chat-page.nowo-chat-page--fill),
:has(> .nowo-chat-page.nowo-chat-page--fill) {
  display: flex;
  flex: 1 1 0;
  flex-direction: column;
  min-height: 0;
}`;

async function signIn(page: Page, username: string): Promise<void> {
  await page.goto('/en/login');
  await page.getByLabel('Username').fill(username);
  await page.getByLabel('Password').fill('password');
  await page.getByRole('button', { name: 'Sign in' }).click();
  await expect(page.getByTestId('demo-platform')).toContainText(username);
}

/** The full-page chat with the class web_ui.page.full_height prints (the demo keeps the option off). */
async function openFillPage(page: Page): Promise<void> {
  await page.goto('/chat/');
  await expect(page.getByTestId('chat-page')).toBeVisible();
  await page.evaluate(() => document.querySelector('[data-testid="chat-page"]')?.classList.add('nowo-chat-page--fill'));
}

/**
 * "after": the shipped sheet; "before": the 2.50.0 rule instead of the shipped fill rule (which is deleted, so the page
 * is exactly 2.50.0 for this rule).
 */
async function useRule(page: Page, mode: 'before' | 'after'): Promise<void> {
  await page.evaluate(
    ({ mode, legacy }) => {
      const w = window as unknown as { __fillRules?: { sheet: CSSStyleSheet; index: number; text: string }[] };
      if (w.__fillRules === undefined) {
        w.__fillRules = [];
        for (const sheet of [...document.styleSheets]) {
          if (!(sheet.href ?? '').includes('nowo-chat.css')) continue;
          [...sheet.cssRules].forEach((rule, index) => {
            if (rule instanceof CSSStyleRule && rule.selectorText.includes('.nowo-chat-page-host')) {
              w.__fillRules?.push({ sheet, index, text: rule.cssText });
            }
          });
        }
      }
      if (w.__fillRules.length !== 1) throw new Error(`expected one shipped fill rule, found ${w.__fillRules.length}`);
      const [{ sheet, index, text }] = w.__fillRules;
      const present = sheet.cssRules[index] instanceof CSSStyleRule && (sheet.cssRules[index] as CSSStyleRule).cssText === text;
      document.getElementById('legacy-fill-rule')?.remove();
      if (mode === 'before') {
        if (present) sheet.deleteRule(index);
        const style = document.createElement('style');
        style.id = 'legacy-fill-rule';
        style.textContent = legacy;
        document.head.append(style);
      } else if (!present) {
        sheet.insertRule(text, index);
      }
    },
    { mode, legacy: LEGACY_RULE },
  );
}

interface Timing {
  probeMs: number;
  keyP50: number;
  keyP95: number;
  keyMax: number;
  recalcStyleMs: number;
  longTasks: number;
}

/** Adds the bulk content and the editor dialog once. */
async function mountEditor(page: Page): Promise<void> {
  await page.evaluate(() => {
    const bulk = document.createElement('section');
    bulk.id = 'perf-bulk';
    for (let i = 0; i < 1000; i++) {
      const row = document.createElement('div');
      row.className = `bulk-row bulk-row--${i % 7}`;
      row.innerHTML = `<span class="bulk-a">Row ${i}</span><span class="bulk-b">value</span>`;
      bulk.append(row);
    }
    document.querySelector('[data-testid="chat-page"]')?.after(bulk);
    const dialog = document.createElement('dialog');
    dialog.id = 'perf-dialog';
    const editor = document.createElement('div');
    editor.id = 'perf-editor';
    editor.contentEditable = 'true';
    editor.style.cssText = 'width: 40rem; max-height: 60vh; overflow: auto; white-space: pre-wrap;';
    const para = document.createElement('p');
    para.textContent = 'Lorem ipsum dolor sit amet, consectetur adipiscing elit. '.repeat(88).slice(0, 5000);
    editor.append(para);
    dialog.append(editor);
    document.body.append(dialog);
    dialog.showModal();
  });
}

async function measure(page: Page, keys: number): Promise<Timing> {
  const cdp = await page.context().newCDPSession(page);
  await cdp.send('Performance.enable');
  const probeMs = await page.evaluate(() => {
    const el = document.body.lastElementChild as HTMLElement;
    const run = (): number => {
      const t = performance.now();
      for (let i = 0; i < 200; i++) {
        el.classList.toggle('x');
        el.appendChild(document.createTextNode(''));
        void el.offsetWidth;
      }
      return (performance.now() - t) / 200;
    };
    run();
    return run();
  });
  await page.evaluate(() => {
    const editor = document.getElementById('perf-editor') as HTMLElement;
    const w = window as unknown as { __keys: number[]; __long: number; __obs?: PerformanceObserver };
    w.__keys = [];
    w.__long = 0;
    w.__obs?.disconnect();
    w.__obs = new PerformanceObserver((list) => {
      w.__long += list.getEntries().length;
    });
    w.__obs.observe({ type: 'longtask' });
    let start = 0;
    editor.onkeydown = () => {
      start = performance.now();
    };
    editor.oninput = () => {
      // What an editor does per key: a class change, then three layout reads (scroll to the caret, the caret, a handle).
      editor.classList.toggle('is-typing');
      const sel = getSelection();
      void editor.getBoundingClientRect();
      void (sel && sel.rangeCount > 0 ? sel.getRangeAt(0).getClientRects() : null);
      void editor.offsetWidth;
      w.__keys.push(performance.now() - start);
    };
    editor.focus();
    const range = document.createRange();
    range.selectNodeContents(editor);
    range.collapse(false);
    getSelection()?.removeAllRanges();
    getSelection()?.addRange(range);
  });
  const metric = async (): Promise<number> => {
    const { metrics } = await cdp.send('Performance.getMetrics');
    return (metrics.find((m) => m.name === 'RecalcStyleDuration')?.value ?? 0) * 1000;
  };
  const recalcBefore = await metric();
  await page.keyboard.type('x'.repeat(keys));
  const recalcAfter = await metric();
  const { times, long } = await page.evaluate(() => {
    const w = window as unknown as { __keys: number[]; __long: number };
    return { times: w.__keys, long: w.__long };
  });
  await cdp.detach();
  expect(times.length).toBe(keys);
  const sorted = [...times].sort((a, b) => a - b);
  const pick = (p: number): number => sorted[Math.min(sorted.length - 1, Math.ceil(p * sorted.length) - 1)];
  const round = (n: number): number => Math.round(n * 100) / 100;
  return {
    probeMs: Math.round(probeMs * 1000) / 1000,
    keyP50: round(pick(0.5)),
    keyP95: round(pick(0.95)),
    keyMax: round(sorted[sorted.length - 1]),
    recalcStyleMs: round(recalcAfter - recalcBefore),
    longTasks: long,
  };
}

test('typing over the full-height page restyles far less than with the 2.50.0 rule', async ({ page, browserName }) => {
  test.skip(browserName !== 'chromium', 'CDP metrics: Chromium only');
  await page.setViewportSize({ width: 1440, height: 900 });
  await signIn(page, 'alice');
  await openFillPage(page);
  await mountEditor(page);
  const elements = await page.evaluate(() => document.getElementsByTagName('*').length);
  const result: Record<string, Timing | number> = { elements };
  // Warm-up, then after / before / after so neither side gets the cold run.
  await useRule(page, 'after');
  await measure(page, 20);
  result.after = await measure(page, 150);
  await useRule(page, 'before');
  result.before = await measure(page, 150);
  await useRule(page, 'after');
  result.afterAgain = await measure(page, 150);
  console.log(`fill-page-has: ${JSON.stringify(result)}`);
  if (out !== null) {
    mkdirSync(out, { recursive: true });
    writeFileSync(resolve(out, `timing-${Date.now()}.json`), JSON.stringify(result, null, 2));
  }
  const after = result.after as Timing;
  const afterAgain = result.afterAgain as Timing;
  const before = result.before as Timing;
  // Main check: the 2.50.0 rule makes the same probe several times slower on this page.
  expect(before.probeMs).toBeGreaterThan(Math.max(after.probeMs, afterAgain.probeMs) * 3);
  // And the style recalc time of the typing run (CDP) tells the two versions apart too.
  expect(before.recalcStyleMs).toBeGreaterThan(Math.max(after.recalcStyleMs, afterAgain.recalcStyleMs) * 2);
});

type Shape =
  | 'uikit-content' | 'bridge' | 'host-main' | 'other-parent'
  | 'bridge-in-container' | 'bridge-in-section' | 'host-div' | 'host-article'
  | 'bundle-attr-no-id' | 'page-modifier-only' | 'bare-host-page';

/** Shapes with a 630 px tall container that the page fills, in 2.50.0 and 2.50.1 alike. */
const TALL: Shape[] = ['bridge-in-container', 'bridge-in-section', 'host-div', 'host-article', 'page-modifier-only'];

/**
 * Wrappers UiKit does not print for the chat page, in a 630 px container: a `data-nowo-ui-bundle` div without host-page
 * classes (the element around it matches in neither version) and a bare `.nowo-ui-host-page` without a `--<type>`
 * class, the one documented difference: 2.50.1 makes the element around it a flex column, 2.50.0 did not.
 */
const EDGE: Shape[] = ['bundle-attr-no-id', 'bare-host-page'];

/**
 * Moves the page into the wrappers of one host layout (the demo renders it straight in the UiKit content area).
 * The bridge wrapper is what UiKit's `_bridge.html.twig` prints for the chat page (slot class, page type class,
 * `data-nowo-ui-bundle`). host-main = a bridge wrapper in a host's own `<main>` (Beacon's shell); other-parent = a host
 * element marked `nowo-chat-page-host`; the TALL shapes put the wrapper, or the page itself, in a 630 px tall
 * `div.container`, `<section>`, `<div>` or `<article>`.
 */
async function shape(page: Page, kind: Shape): Promise<void> {
  await page.evaluate((kind) => {
    const chat = document.querySelector('[data-testid="chat-page"]') as HTMLElement;
    const outer = document.getElementById('shape-outer');
    (outer ?? document.getElementById('shape-wrapper'))?.replaceWith(chat);
    if (kind === 'uikit-content') return;
    const bridge = (): HTMLElement => {
      const el = document.createElement('div');
      el.className = 'nowo-ui-host-page nowo-ui-host-page--page';
      el.dataset.nowoUiBundle = 'NowoChatKitBundle';
      return el;
    };
    const tall = (tag: string, className = ''): HTMLElement => {
      const el = document.createElement(tag);
      el.className = className;
      el.style.cssText = 'height: 630px;';
      return el;
    };
    let wrapper: HTMLElement;
    let around: HTMLElement | null = null;
    switch (kind) {
      case 'bridge': wrapper = bridge(); break;
      case 'host-main': wrapper = bridge(); wrapper.classList.add('kit-admin'); around = tall('main', 'app-main__inner'); break;
      case 'other-parent': wrapper = document.createElement('div'); wrapper.className = 'host-column nowo-chat-page-host'; break;
      case 'bridge-in-container': wrapper = bridge(); around = tall('div', 'container'); break;
      case 'bridge-in-section': wrapper = bridge(); around = tall('section'); break;
      case 'host-div': wrapper = tall('div'); break;
      case 'bundle-attr-no-id': wrapper = document.createElement('div'); wrapper.dataset.nowoUiBundle = 'NowoChatKitBundle'; around = tall('div'); break;
      case 'page-modifier-only': wrapper = document.createElement('div'); wrapper.className = 'nowo-ui-host-page--page'; around = tall('div'); break;
      case 'bare-host-page': wrapper = document.createElement('div'); wrapper.className = 'nowo-ui-host-page'; around = tall('div'); break;
      default: wrapper = tall('article'); break;
    }
    wrapper.id = 'shape-wrapper';
    chat.replaceWith(wrapper);
    wrapper.append(chat);
    if (around !== null) {
      around.id = 'shape-outer';
      wrapper.replaceWith(around);
      around.append(wrapper);
    }
  }, kind);
}

/** Waits until no animation or transition runs and two frames have passed. */
async function settle(page: Page): Promise<void> {
  await page.waitForFunction(() => document.getAnimations().every((a) => a.playState !== 'running'), null, { timeout: 10_000 });
  await page.evaluate(() => new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(() => done(null)))));
}

async function boxes(page: Page): Promise<Record<string, unknown>> {
  return page.evaluate(() => {
    const chat = document.querySelector('[data-testid="chat-page"]') as HTMLElement;
    const parts: Record<string, Element | null> = {
      page: chat,
      parent: chat.parentElement,
      grandparent: chat.parentElement?.parentElement ?? null,
      list: chat.querySelector('.nowo-chat-pagemode__list'),
      thread: chat.querySelector('.nowo-chat-pagemode__thread'),
    };
    const result: Record<string, unknown> = {};
    for (const [name, el] of Object.entries(parts)) {
      if (el === null) continue;
      const r = el.getBoundingClientRect();
      const cs = getComputedStyle(el);
      result[name] = {
        x: r.x, y: r.y, w: r.width, h: r.height,
        display: cs.display, flex: cs.flex, direction: cs.flexDirection, minHeight: cs.minHeight,
      };
    }
    return result;
  });
}

test('the full-height layout is unchanged box for box at 390, 768 and 1440 px', async ({ page }) => {
  await signIn(page, 'alice');
  await openFillPage(page);
  const report: Record<string, unknown> = {};
  for (const width of [390, 768, 1440]) {
    await page.setViewportSize({ width, height: 900 });
    for (const kind of ['uikit-content', 'bridge', 'host-main', 'other-parent', ...TALL, ...EDGE] as Shape[]) {
      await shape(page, kind);
      await useRule(page, 'after');
      await settle(page);
      const after = await boxes(page);
      if (out !== null) await page.screenshot({ path: resolve(out, `fill-${width}-${kind}-after.png`) });
      await useRule(page, 'before');
      await settle(page);
      const before = await boxes(page);
      if (out !== null) await page.screenshot({ path: resolve(out, `fill-${width}-${kind}-before.png`) });
      await useRule(page, 'after');
      await settle(page);
      expect(await boxes(page), `${kind} at ${width}px (again)`).toEqual(after);
      if (kind === 'bare-host-page') {
        // The documented difference: only the element around the bare wrapper changes (flex column in 2.50.1).
        const display = (b: Record<string, unknown>): string => (b.grandparent as { display: string }).display;
        expect([display(before), display(after)], `${kind} at ${width}px: the grandparent`).toEqual(['block', 'flex']);
        expect(after.parent, `${kind} at ${width}px: the wrapper's own rule`).toMatchObject({ display: 'flex', direction: 'column' });
        report[`${width}-${kind}`] = { before, after };
        continue;
      }
      expect(after, `${kind} at ${width}px`).toEqual(before);
      expect((after.parent as { display: string }).display, `${kind} at ${width}px: the parent is a flex column`).toBe('flex');
      if (TALL.includes(kind)) {
        const h = (after.page as { h: number }).h;
        expect(h, `${kind} at ${width}px: the page fills its 630 px container, not the 24rem minimum`).toBeGreaterThan(600);
      }
      report[`${width}-${kind}`] = after;
    }
  }
  if (out !== null) {
    mkdirSync(out, { recursive: true });
    writeFileSync(resolve(out, 'layout.json'), JSON.stringify(report, null, 2));
  }
});
