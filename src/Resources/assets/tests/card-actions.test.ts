import { afterEach, describe, expect, it, vi } from 'vitest';
import { ChatApiError } from '../src/api';
import { cardActionError, wireCardMenus, wireCardRuns, type CardActionHost } from '../src/card-actions';

const i18n = { card_action_forbidden: 'Not allowed', card_action_invalid_value: 'Not an option', card_action_failed: 'Failed', card_action_no_options: 'No options', card_action_choose: 'Choose…' };

function card(): HTMLElement {
  const bubble = document.createElement('div');
  bubble.innerHTML =
    '<div class="nowo-chat-card" data-card-type="alert" data-card-id="a1">' +
    '<button type="button" data-card-action="resolve" data-card-run="post">Resolve</button>' +
    '<button type="button" data-card-action="assign" data-card-run="select" aria-expanded="false">Assign</button>' +
    '<button type="button" data-card-run="post">No key</button>' +
    '</div><div class="nowo-chat-card"><button type="button" data-card-action="x" data-card-run="post">Orphan</button></div>';
  document.body.append(bubble);
  return bubble;
}

function host(over: Partial<CardActionHost> = {}): CardActionHost & { notices: string[] } {
  const notices: string[] = [];
  return {
    cardActionOptions: vi.fn(async () => [
      { value: 'm-ana', label: 'Ana' },
      { value: 'm-luis', label: '<b>Luis</b>' },
    ]),
    runCardAction: vi.fn(async () => ({ notice: 'Done', replayed: false })),
    notify: (text: string) => notices.push(text),
    i18n,
    notices,
    ...over,
  };
}

const button = (bubble: HTMLElement, action: string): HTMLButtonElement => bubble.querySelector<HTMLButtonElement>(`[data-card-action="${action}"]`) as HTMLButtonElement;
const flush = async (): Promise<void> => {
  for (let i = 0; i < 5; i++) {
    await Promise.resolve();
  }
};

describe('card actions (2.16)', () => {
  afterEach(() => {
    document.body.replaceChildren();
  });

  it('maps refusals to the dock strings', () => {
    expect(cardActionError(new ChatApiError(403, 'card_action_forbidden'), i18n)).toBe('Not allowed');
    expect(cardActionError(new ChatApiError(422, 'card_action_invalid_value'), i18n)).toBe('Not an option');
    expect(cardActionError(new ChatApiError(404, 'not_found'), i18n)).toBe('Failed');
    expect(cardActionError(new Error('x'), i18n)).toBe('Failed');
  });

  it('posts once per click, with a fresh key, and is disabled meanwhile', async () => {
    const bubble = card();
    let release: (value: { notice: string; replayed: boolean }) => void = () => undefined;
    const pending = new Promise<{ notice: string; replayed: boolean }>((resolve) => {
      release = resolve;
    });
    const dock = host({ runCardAction: vi.fn(() => pending) });
    wireCardRuns(bubble, 'c', 'm', dock);
    const resolve = button(bubble, 'resolve');
    resolve.click();
    expect(resolve.disabled).toBe(true);
    expect(resolve.getAttribute('aria-busy')).toBe('true');
    resolve.click();
    expect(dock.runCardAction).toHaveBeenCalledTimes(1);
    const [target, value, key] = vi.mocked(dock.runCardAction).mock.calls[0] as [unknown, unknown, string];
    expect(target).toEqual({ conversation: 'c', message: 'm', type: 'alert', id: 'a1', action: 'resolve' });
    expect(value).toBeNull();
    expect(key.length).toBeGreaterThan(8);
    release({ notice: 'Resolved', replayed: false });
    await flush();
    expect(resolve.disabled).toBe(false);
    expect(resolve.hasAttribute('aria-busy')).toBe(false);
    expect(dock.notices).toEqual(['Resolved']);
    // A second click is a new request with a new key; an empty notice says nothing; a refusal is told.
    vi.mocked(dock.runCardAction).mockResolvedValueOnce({ notice: '', replayed: true }).mockRejectedValueOnce(new ChatApiError(403, 'card_action_forbidden'));
    resolve.click();
    await flush();
    resolve.click();
    await flush();
    expect(vi.mocked(dock.runCardAction).mock.calls[1]?.[2]).not.toBe(key);
    expect(dock.notices).toEqual(['Resolved', 'Not allowed']);
    // Buttons without an action or outside a typed card are left alone.
    expect(bubble.querySelector<HTMLButtonElement>('button:not([data-card-action])')?.click()).toBeUndefined();
    button(bubble, 'x').click();
    expect(dock.runCardAction).toHaveBeenCalledTimes(3);
  });

  it('shows the options in a native select and sends the chosen one', async () => {
    const bubble = card();
    const dock = host();
    wireCardRuns(bubble, 'c', 'm', dock);
    const assign = button(bubble, 'assign');
    assign.click();
    assign.click();
    await flush();
    expect(dock.cardActionOptions).toHaveBeenCalledTimes(1);
    const select = bubble.querySelector('select') as HTMLSelectElement;
    expect(assign.hidden).toBe(true);
    expect(assign.getAttribute('aria-expanded')).toBe('true');
    expect(select.required).toBe(true);
    expect(select.getAttribute('aria-label')).toBe('Assign');
    expect(document.activeElement).toBe(select);
    expect([...select.options].map((option) => [option.value, option.textContent, option.disabled])).toEqual([
      ['', 'Choose…', true],
      ['m-ana', 'Ana', false],
      ['m-luis', '<b>Luis</b>', false],
    ]);
    assign.click();
    expect(dock.cardActionOptions).toHaveBeenCalledTimes(1);
    select.value = 'm-luis';
    select.dispatchEvent(new Event('change'));
    await flush();
    expect(bubble.querySelector('select')).toBeNull();
    expect(assign.hidden).toBe(false);
    expect(assign.getAttribute('aria-expanded')).toBe('false');
    expect(vi.mocked(dock.runCardAction).mock.calls[0]?.[1]).toBe('m-luis');
    expect(dock.notices).toEqual(['Done']);
  });

  it('closes on Escape or blur without a choice, and tells when there is nothing to choose', async () => {
    const bubble = card();
    const dock = host();
    wireCardRuns(bubble, 'c', 'm', dock);
    const assign = button(bubble, 'assign');
    assign.click();
    await flush();
    let select = bubble.querySelector('select') as HTMLSelectElement;
    select.dispatchEvent(new KeyboardEvent('keydown', { key: 'a' }));
    expect(select.isConnected).toBe(true);
    select.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', cancelable: true }));
    expect(select.isConnected).toBe(false);
    expect(document.activeElement).toBe(assign);
    assign.click();
    await flush();
    select = bubble.querySelector('select') as HTMLSelectElement;
    select.dispatchEvent(new Event('blur'));
    expect(select.isConnected).toBe(false);
    // A change back to the placeholder sends nothing; a blur after it was closed does nothing.
    assign.click();
    await flush();
    select = bubble.querySelector('select') as HTMLSelectElement;
    select.value = '';
    select.dispatchEvent(new Event('change'));
    select.dispatchEvent(new Event('blur'));
    expect(dock.runCardAction).not.toHaveBeenCalled();

    vi.mocked(dock.cardActionOptions).mockResolvedValueOnce([]).mockRejectedValueOnce(new ChatApiError(403, 'card_action_forbidden'));
    assign.click();
    await flush();
    assign.click();
    await flush();
    expect(dock.notices).toEqual(['No options', 'Not allowed']);
    expect(assign.disabled).toBe(false);
    expect(bubble.querySelector('select')).toBeNull();
  });
});

/** The server's markup of a card with five actions (ChatReferences::cardHtml(), 2.17). */
function wideCard(): HTMLElement {
  const bubble = document.createElement('div');
  bubble.className = 'nowo-chat-bubble';
  const action = (key: string, label: string, slot: number, run: string | null, menu: boolean): string =>
    run === null
      ? `<a class="nowo-chat-card__action nowo-chat-card__action--open${menu ? ' nowo-chat-card__menu-item' : ''}" href="/issues/a1" data-card-action="${key}" data-card-slot="${slot}">${label}</a>`
      : `<button type="button" class="nowo-chat-card__action nowo-chat-card__action--${run}${menu ? ' nowo-chat-card__menu-item' : ''}" data-card-action="${key}" data-card-slot="${slot}" data-card-run="${run}"${run === 'select' && !menu ? ' aria-expanded="false"' : ''}>${label}</button>`;
  const all: [string, string, string | null][] = [
    ['resolve', 'Resolve', 'post'],
    ['archive', 'Archive', 'post'],
    ['assign', 'Assign', 'select'],
    ['analyze', 'Analyze with AI', 'post'],
    ['open', 'Open issue', null],
  ];
  bubble.innerHTML =
    '<span class="nowo-chat-card" data-card-type="alert" data-card-id="a1"><span class="nowo-chat-card__actions" data-card-actions="5">' +
    all.map(([key, label, run], slot) => action(key, label, slot, run, false)).join('') +
    '<button type="button" class="nowo-chat-card__more" data-card-more aria-haspopup="menu" aria-expanded="false">More</button>' +
    '<span class="nowo-chat-card__menu" popover="auto" data-card-menu><span class="nowo-chat-card__menu-list" focusgroup="menu nomemory" aria-label="More actions">' +
    all
      .slice(2)
      .map(([key, label, run], index) => action(key, label, index + 2, run, true))
      .join('') +
    '</span></span></span></span>';
  document.body.append(bubble);
  return bubble;
}

/** jsdom has no Popover API: open state, `toggle` events and `popovertarget` / `commandfor` clicks, as a browser does. */
function installPopover(): () => void {
  const open = new WeakSet<HTMLElement>();
  const toggle = (element: HTMLElement, state: 'open' | 'closed'): void => {
    if (open.has(element) === (state === 'open')) {
      return;
    }
    // jsdom never focuses inside a `[popover]`: an open one drops the attribute until it closes.
    if (state === 'open') {
      open.add(element);
      element.removeAttribute('popover');
    } else {
      open.delete(element);
      element.setAttribute('popover', 'auto');
    }
    element.dispatchEvent(Object.assign(new Event('toggle'), { newState: state }));
  };
  const proto = HTMLElement.prototype as unknown as Record<string, unknown>;
  proto.showPopover = function (this: HTMLElement) {
    toggle(this, 'open');
  };
  proto.hidePopover = function (this: HTMLElement) {
    toggle(this, 'closed');
  };
  const invoke = (event: Event): void => {
    const invoker = (event.target as HTMLElement).closest('[popovertarget], [commandfor]');
    const target = invoker === null ? null : document.getElementById(invoker.getAttribute('popovertarget') ?? invoker.getAttribute('commandfor') ?? '');
    if (target !== null) {
      toggle(target, open.has(target) ? 'closed' : 'open');
    }
  };
  document.addEventListener('click', invoke);
  return () => {
    delete proto.showPopover;
    delete proto.hidePopover;
    document.removeEventListener('click', invoke);
  };
}

const keydown = (target: Element, key: string): KeyboardEvent => {
  const event = new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true });
  target.dispatchEvent(event);
  return event;
};

describe('card "More" menu (2.17, FR-017)', () => {
  let uninstall: () => void = () => undefined;

  afterEach(() => {
    uninstall();
    document.body.replaceChildren();
  });

  it('is a menu button: keyboard open enters it, arrows move, Escape closes and returns focus', () => {
    uninstall = installPopover();
    const bubble = wideCard();
    wireCardMenus(bubble);
    wireCardMenus(bubble);
    const more = bubble.querySelector<HTMLButtonElement>('[data-card-more]') as HTMLButtonElement;
    const menu = bubble.querySelector<HTMLElement>('[data-card-menu]') as HTMLElement;
    const list = menu.querySelector('[focusgroup]') as HTMLElement;
    const items = [...menu.querySelectorAll<HTMLElement>('.nowo-chat-card__menu-item')];
    expect(menu.id).toMatch(/^nowo-chat-card-menu-\d+$/);
    expect(more.getAttribute('popovertarget')).toBe(menu.id);
    expect(more.getAttribute('aria-haspopup')).toBe('menu');
    // Without native focusgroup: the inferred roles, one tab stop.
    expect(list.getAttribute('role')).toBe('menu');
    expect(items.map((item) => [item.getAttribute('role'), item.tabIndex])).toEqual([
      ['menuitem', -1],
      ['menuitem', -1],
      ['menuitem', -1],
    ]);
    // A wide card shows `assign` inline: CSS hides its copy in the menu, so the keyboard skips it.
    (items[0] as HTMLElement).style.display = 'none';

    more.focus();
    expect(keydown(more, 'ArrowDown').defaultPrevented).toBe(true);
    expect(more.getAttribute('aria-expanded')).toBe('true');
    expect(document.activeElement).toBe(items[1]);
    keydown(items[1] as HTMLElement, 'ArrowDown');
    expect(document.activeElement).toBe(items[2]);
    keydown(items[2] as HTMLElement, 'ArrowDown');
    expect(document.activeElement).toBe(items[1]);
    keydown(items[1] as HTMLElement, 'ArrowUp');
    expect(document.activeElement).toBe(items[2]);
    keydown(items[2] as HTMLElement, 'Home');
    expect(document.activeElement).toBe(items[1]);
    keydown(items[1] as HTMLElement, 'End');
    expect(document.activeElement).toBe(items[2]);
    keydown(items[2] as HTMLElement, 'ArrowUp');
    expect(document.activeElement).toBe(items[1]);
    expect(keydown(items[1] as HTMLElement, 'a').defaultPrevented).toBe(false);
    // ArrowDown on the trigger of an open menu enters it again.
    more.focus();
    keydown(more, 'ArrowDown');
    expect(document.activeElement).toBe(items[1]);
    expect(keydown(items[1] as HTMLElement, 'Escape').defaultPrevented).toBe(true);
    expect(more.getAttribute('aria-expanded')).toBe('false');
    expect(document.activeElement).toBe(more);

    // Enter and Space: the native click toggles it, and a keyboard open enters the menu.
    keydown(more, 'Enter');
    more.click();
    expect(more.getAttribute('aria-expanded')).toBe('true');
    expect(document.activeElement).toBe(items[1]);
    // Tab leaves the menu and closes it (no focus trap).
    keydown(items[1] as HTMLElement, 'Tab');
    expect(more.getAttribute('aria-expanded')).toBe('false');
    keydown(more, ' ');
    more.click();
    expect(document.activeElement).toBe(items[1]);
    more.click();
    expect(more.getAttribute('aria-expanded')).toBe('false');

    // A pointer open stays on the trigger; hovering an item focuses it.
    more.dispatchEvent(new Event('pointerdown'));
    more.focus();
    more.click();
    expect(more.getAttribute('aria-expanded')).toBe('true');
    expect(document.activeElement).toBe(more);
    items[2]?.dispatchEvent(new Event('pointermove', { bubbles: true }));
    expect(document.activeElement).toBe(items[2]);
    items[2]?.dispatchEvent(new Event('pointermove', { bubbles: true }));
    list.dispatchEvent(new Event('pointermove', { bubbles: true }));
    expect(document.activeElement).toBe(items[2]);
    // A click on the menu outside an item keeps it open; an item closes it and focus goes back to "More".
    list.click();
    expect(more.getAttribute('aria-expanded')).toBe('true');
    (items[2] as HTMLAnchorElement).addEventListener('click', (event) => event.preventDefault());
    items[2]?.click();
    expect(more.getAttribute('aria-expanded')).toBe('false');
    expect(document.activeElement).toBe(more);
  });

  it('runs a menu action exactly like the inline one, and opens a select in place of "More"', async () => {
    uninstall = installPopover();
    const bubble = wideCard();
    const dock = host({ runCardAction: vi.fn(async () => ({ notice: 'Analyzed', replayed: false })) });
    wireCardMenus(bubble);
    wireCardRuns(bubble, 'c', 'm', dock);
    const more = bubble.querySelector<HTMLButtonElement>('[data-card-more]') as HTMLButtonElement;
    const item = (key: string): HTMLButtonElement => bubble.querySelector<HTMLButtonElement>(`.nowo-chat-card__menu-item[data-card-action="${key}"]`) as HTMLButtonElement;

    keydown(more, 'ArrowDown');
    item('analyze').click();
    expect(more.getAttribute('aria-expanded')).toBe('false');
    expect(document.activeElement).toBe(more);
    await flush();
    expect(dock.runCardAction).toHaveBeenCalledTimes(1);
    const [target, value, key] = vi.mocked(dock.runCardAction).mock.calls[0] as [unknown, unknown, string];
    expect(target).toEqual({ conversation: 'c', message: 'm', type: 'alert', id: 'a1', action: 'analyze' });
    expect(value).toBeNull();
    expect(key.length).toBeGreaterThan(8);
    expect(dock.notices).toEqual(['Analyzed']);

    // The inline twin of the same action sends the same request with its own fresh key.
    bubble.querySelector<HTMLButtonElement>('.nowo-chat-card__actions > [data-card-action="analyze"]')?.click();
    await flush();
    expect(vi.mocked(dock.runCardAction).mock.calls[1]?.[0]).toEqual(target);
    expect(vi.mocked(dock.runCardAction).mock.calls[1]?.[2]).not.toBe(key);

    // A `select` of the menu: the drop-down shows in place of "More", and focus comes back to it.
    keydown(more, 'ArrowDown');
    item('assign').click();
    await flush();
    const select = bubble.querySelector('select') as HTMLSelectElement;
    expect(more.hidden).toBe(true);
    // 2.18 (audit ZJS-I2): after the menu, so "More" and its popover stay adjacent.
    expect(more.nextElementSibling).toBe(bubble.querySelector('[data-card-menu]'));
    expect(bubble.querySelector('[data-card-menu]')?.nextElementSibling).toBe(select);
    expect(select.getAttribute('aria-label')).toBe('Assign');
    expect(document.activeElement).toBe(select);
    expect(item('assign').hasAttribute('aria-expanded')).toBe(false);
    expect(dock.cardActionOptions).toHaveBeenCalledTimes(1);
    select.value = 'm-ana';
    select.dispatchEvent(new Event('change'));
    await flush();
    expect(more.hidden).toBe(false);
    expect(document.activeElement).toBe(more);
    expect(vi.mocked(dock.runCardAction).mock.calls[2]?.[0]).toEqual({ conversation: 'c', message: 'm', type: 'alert', id: 'a1', action: 'assign' });
    expect(vi.mocked(dock.runCardAction).mock.calls[2]?.[1]).toBe('m-ana');

    // Escape on that drop-down puts "More" back too.
    item('assign').click();
    await flush();
    keydown(bubble.querySelector('select') as HTMLSelectElement, 'Escape');
    expect(bubble.querySelector('select')).toBeNull();
    expect(more.hidden).toBe(false);
    expect(document.activeElement).toBe(more);
  });

  it('uses invoker commands and native focusgroup when the browser has them, and places the menu without anchor positioning', () => {
    uninstall = installPopover();
    const buttonProto = HTMLButtonElement.prototype as unknown as Record<string, unknown>;
    const elementProto = HTMLElement.prototype as unknown as Record<string, unknown>;
    buttonProto.command = '';
    elementProto.focusGroup = '';
    const supports = vi.spyOn(CSS, 'supports').mockReturnValue(false);
    try {
      const bubble = wideCard();
      wireCardMenus(bubble);
      const more = bubble.querySelector<HTMLButtonElement>('[data-card-more]') as HTMLButtonElement;
      const menu = bubble.querySelector<HTMLElement>('[data-card-menu]') as HTMLElement;
      expect(more.getAttribute('commandfor')).toBe(menu.id);
      expect(more.getAttribute('command')).toBe('toggle-popover');
      expect(more.hasAttribute('popovertarget')).toBe(false);
      expect(menu.querySelector('[role]')).toBeNull();
      more.click();
      expect(menu.style.position).toBe('fixed');
      // 2.18 (audit ZJS-L2): jsdom's zero-size trigger sits at the top edge; the menu is kept 8 px inside the viewport.
      expect(menu.style.top).toBe('8px');
      // Native focusgroup moves focus itself: the script leaves the arrows alone.
      const first = menu.querySelector<HTMLElement>('.nowo-chat-card__menu-item') as HTMLElement;
      first.focus();
      expect(keydown(first, 'ArrowDown').defaultPrevented).toBe(false);

      supports.mockReturnValue(true);
      more.click();
      const other = wideCard();
      wireCardMenus(other);
      const otherMenu = other.querySelector<HTMLElement>('[data-card-menu]') as HTMLElement;
      (other.querySelector('[data-card-more]') as HTMLButtonElement).click();
      expect(otherMenu.style.position).toBe('');
    } finally {
      delete buttonProto.command;
      delete elementProto.focusGroup;
    }
  });

  it('names the menu by its trigger and closes it when focus lands outside (2.18, ZJS-I1)', () => {
    uninstall = installPopover();
    const bubble = wideCard();
    const named = wideCard();
    (named.querySelector('[data-card-more]') as HTMLButtonElement).id = 'host-more';
    wireCardMenus(bubble);
    wireCardMenus(named);
    const more = bubble.querySelector<HTMLButtonElement>('[data-card-more]') as HTMLButtonElement;
    const menu = bubble.querySelector<HTMLElement>('[data-card-menu]') as HTMLElement;
    const list = menu.querySelector('[focusgroup]') as HTMLElement;
    expect(more.id).toMatch(/^nowo-chat-card-more-\d+$/);
    expect(list.getAttribute('aria-labelledby')).toBe(more.id);
    expect(list.hasAttribute('aria-label')).toBe(false);
    expect(named.querySelector('[focusgroup]')?.getAttribute('aria-labelledby')).toBe('host-more');

    const outside = document.createElement('button');
    document.body.append(outside);
    keydown(more, 'ArrowDown');
    expect(more.getAttribute('aria-expanded')).toBe('true');
    // Focus inside the menu or on its trigger keeps it open.
    const item = menu.querySelector<HTMLElement>('.nowo-chat-card__menu-item') as HTMLElement;
    item.focus();
    more.focus();
    expect(more.getAttribute('aria-expanded')).toBe('true');
    // Anywhere else closes it, without moving focus back.
    outside.focus();
    expect(more.getAttribute('aria-expanded')).toBe('false');
    expect(document.activeElement).toBe(outside);

    // A focus event without a node target closes it too; a menu re-rendered while open is forgotten.
    more.click();
    expect(more.getAttribute('aria-expanded')).toBe('true');
    document.dispatchEvent(new FocusEvent('focusin'));
    expect(more.getAttribute('aria-expanded')).toBe('false');
    more.click();
    bubble.remove();
    const hide = vi.spyOn(HTMLElement.prototype as unknown as { hidePopover: () => void }, 'hidePopover');
    outside.blur();
    outside.focus();
    expect(hide).not.toHaveBeenCalled();
    outside.blur();
    outside.focus();
    expect(hide).not.toHaveBeenCalled();
  });

  it('flips above its trigger and stays inside the viewport without anchor positioning (2.18, ZJS-L2)', () => {
    uninstall = installPopover();
    vi.spyOn(CSS, 'supports').mockReturnValue(false);
    const bubble = wideCard();
    wireCardMenus(bubble);
    const more = bubble.querySelector<HTMLButtonElement>('[data-card-more]') as HTMLButtonElement;
    const menu = bubble.querySelector<HTMLElement>('[data-card-menu]') as HTMLElement;
    const place = (box: { top: number; bottom: number; left: number }, width: number, height: number): [string, string, string | undefined] => {
      vi.spyOn(more, 'getBoundingClientRect').mockReturnValue({ ...box, right: box.left + 40, width: 40, height: box.bottom - box.top, x: box.left, y: box.top, toJSON: () => ({}) } as DOMRect);
      Object.defineProperty(menu, 'offsetWidth', { configurable: true, value: width });
      Object.defineProperty(menu, 'offsetHeight', { configurable: true, value: height });
      more.click();
      const placed: [string, string, string | undefined] = [menu.style.top, menu.style.left, menu.dataset.cardMenuSide];
      more.click();
      return placed;
    };
    // jsdom's viewport: 1024 × 768.
    expect(place({ top: 100, bottom: 120, left: 50 }, 160, 120)).toEqual(['124px', '50px', 'below']);
    // Near the bottom: above its trigger.
    expect(place({ top: 680, bottom: 700, left: 50 }, 160, 200)).toEqual(['476px', '50px', 'above']);
    // Near the right edge: pulled back inside.
    expect(place({ top: 100, bottom: 120, left: 1000 }, 200, 120)).toEqual(['124px', '816px', 'below']);
    // Fits neither side: the roomier side, clamped inside the viewport.
    expect(place({ top: 100, bottom: 120, left: 0 }, 160, 700)).toEqual(['60px', '8px', 'below']);
    expect(place({ top: 600, bottom: 620, left: 0 }, 160, 700)).toEqual(['8px', '8px', 'above']);
  });

  it('keeps every action inline without the Popover API, and ignores a stray "More"', () => {
    const bubble = wideCard();
    const stray = document.createElement('span');
    stray.className = 'nowo-chat-card';
    stray.innerHTML = '<button type="button" data-card-more>More</button><span>no menu</span>';
    bubble.append(stray);
    wireCardMenus(bubble);
    expect(bubble.querySelector('.nowo-chat-card__actions')?.classList.contains('nowo-chat-card__actions--flat')).toBe(true);
    expect(bubble.querySelector('[data-card-menu]')?.id).toBe('');
    expect(stray.querySelector('button')?.hasAttribute('data-card-more-wired')).toBe(false);
  });
});
