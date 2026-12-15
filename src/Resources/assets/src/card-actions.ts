/**
 * 2.16 (Beacon spec 275): the `post` and `select` buttons of typed cards (`[data-card-run]`, rendered by the server).
 *
 * - `post`: one click sends the action (CSRF header and a fresh `Idempotency-Key` per click; the button stays disabled
 *   while the request runs, so a double click sends it once).
 * - `select`: the click loads the options for this person and shows a native `<select>` next to the button (a disabled
 *   placeholder first, so nothing is chosen by accident); choosing an option sends it. Escape or leaving it without a
 *   choice puts the button back.
 *
 * 2.17 (Beacon spec 275 FR-017): a card holds up to 5 actions. The server repeats the ones after the second in a "More"
 * menu (`[data-card-more]` + `[data-card-menu]`, a `popover="auto"` holding a `focusgroup="menu"` list); CSS shows the
 * first 3 inline (2 on a narrow card) and hides their copies in the menu. wireCardMenus() makes it a menu button:
 * Enter / Space / ArrowDown open it on the first item, ArrowUp / ArrowDown / Home / End move, Escape and Tab close it
 * (Escape returns focus to "More"), choosing an item closes it. An item runs exactly like its inline button (same
 * route, CSRF header, a fresh `Idempotency-Key`, the same server checks); a `select` item opens its drop-down in place of
 * "More". Without the Popover API every action stays inline (no menu).
 *
 * 2.18 (audit ZJS follow-ups): the menu is named by its trigger (`aria-labelledby`), closes when focus lands outside it
 * and its trigger, flips above its trigger and stays inside the viewport without anchor positioning, and the drop-down
 * of a menu `select` goes after the menu (the trigger and its popover stay adjacent).
 *
 * The server checks everything again (the person, the card, the action, the value). The card itself is rendered again
 * for every reader by the `message_updated` event that follows; this module only tells the person what happened.
 * Text always goes through textContent.
 */
import { ChatApiError } from './api';
import { h } from './dom';
import { t } from './format';
import { newIdempotencyKey } from './forward-dialog';
import type { CardActionOption, CardActionTarget } from './types';

/** What the buttons need from the dock. */
export interface CardActionHost {
  cardActionOptions(target: CardActionTarget): Promise<CardActionOption[]>;
  runCardAction(target: CardActionTarget, value: string | null, key: string): Promise<{ notice: string; replayed: boolean }>;
  /** Shows a short notice to the person. */
  notify(text: string): void;
  i18n: Record<string, string>;
}

/**
 * The translated text of a refusal.
 *
 * @param error The error thrown by the request.
 * @param i18n The dock strings.
 * @returns The text.
 */
export function cardActionError(error: unknown, i18n: Record<string, string>): string {
  if (error instanceof ChatApiError && (error.code === 'card_action_forbidden' || error.code === 'card_action_invalid_value')) {
    return t(i18n, error.code);
  }
  return t(i18n, 'card_action_failed');
}

/**
 * Wires the `post` / `select` buttons of the cards of one rendered message.
 *
 * @param bubble The rendered message.
 * @param conversation Conversation uuid.
 * @param message Message uuid.
 * @param host The dock.
 */
export function wireCardRuns(bubble: HTMLElement, conversation: string, message: string, host: CardActionHost): void {
  bubble.querySelectorAll<HTMLButtonElement>('.nowo-chat-card button[data-card-run]').forEach((button) => {
    const card = button.closest<HTMLElement>('.nowo-chat-card');
    const type = card?.dataset.cardType ?? '';
    const id = card?.dataset.cardId ?? '';
    const action = button.dataset.cardAction ?? '';
    if (type === '' || id === '' || action === '') {
      return;
    }
    const target: CardActionTarget = { conversation, message, type, id, action };
    if (button.dataset.cardRun === 'select') {
      button.addEventListener('click', () => void openSelect(button, target, host, menuTrigger(button) ?? button));
    } else {
      button.addEventListener('click', () => void run(button, target, null, host));
    }
  });
}

/**
 * Sends the action once (the button is disabled meanwhile).
 *
 * @param button The action's button.
 * @param target The action.
 * @param value The chosen option; null for `post`.
 * @param host The dock.
 */
async function run(button: HTMLButtonElement, target: CardActionTarget, value: string | null, host: CardActionHost): Promise<void> {
  if (button.disabled) {
    return;
  }
  button.disabled = true;
  button.setAttribute('aria-busy', 'true');
  try {
    const { notice } = await host.runCardAction(target, value, newIdempotencyKey());
    if (notice !== '') {
      host.notify(notice);
    }
  } catch (error) {
    host.notify(cardActionError(error, host.i18n));
  } finally {
    button.disabled = false;
    button.removeAttribute('aria-busy');
  }
}

/**
 * Loads the options and shows them in a native `<select>` in place of the anchor: the button itself inline, the "More"
 * button for an item of the menu (the menu is closed by then).
 *
 * @param button The action's button.
 * @param target The action.
 * @param host The dock.
 * @param anchor Where the drop-down shows (hidden meanwhile, focused again when it closes).
 */
async function openSelect(button: HTMLButtonElement, target: CardActionTarget, host: CardActionHost, anchor: HTMLButtonElement): Promise<void> {
  if (button.disabled || button.getAttribute('aria-expanded') === 'true' || anchor.hidden) {
    return;
  }
  button.disabled = true;
  let options: CardActionOption[];
  try {
    options = await host.cardActionOptions(target);
  } catch (error) {
    host.notify(cardActionError(error, host.i18n));
    return;
  } finally {
    button.disabled = false;
  }
  if (options.length === 0) {
    host.notify(t(host.i18n, 'card_action_no_options'));
    return;
  }
  const select = h(
    'select',
    { class: 'nowo-chat-card__select', 'aria-label': button.textContent ?? '', required: true },
    h('option', { value: '', disabled: true, selected: true, text: t(host.i18n, 'card_action_choose') }),
    ...options.map((option) => h('option', { value: option.value, text: option.label })),
  );
  const inline = anchor === button;
  const close = (): void => {
    select.remove();
    anchor.hidden = false;
    if (inline) {
      button.setAttribute('aria-expanded', 'false');
    }
  };
  select.addEventListener('change', () => {
    const value = select.value;
    close();
    anchor.focus();
    if (value !== '') {
      void run(button, target, value, host);
    }
  });
  select.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') {
      event.preventDefault();
      close();
      anchor.focus();
    }
  });
  select.addEventListener('blur', () => {
    if (select.isConnected && select.value === '') {
      close();
    }
  });
  if (inline) {
    button.setAttribute('aria-expanded', 'true');
  }
  anchor.hidden = true;
  // 2.18 (audit ZJS-I2): after "More", the drop-down goes after its menu, so the trigger and its popover stay adjacent.
  const menu = inline ? null : anchor.nextElementSibling;
  (menu instanceof HTMLElement && menu.hasAttribute('data-card-menu') ? menu : anchor).after(select);
  select.focus();
}

/** Keys that move within an open menu. */
const MOVE_KEYS: readonly string[] = ['ArrowDown', 'ArrowUp', 'Home', 'End'];

/** Ids given to the card menus of the page (the trigger points at its menu, the menu is named by its trigger). */
let menuIds = 0;

/** 2.18 (audit ZJS-I1): the open card menus and their triggers (closed when focus lands outside both). */
const openMenus = new Map<HTMLElement, HTMLButtonElement>();

/** Whether the document listener closing menus on outside focus is installed (once per page). */
let focusWatch = false;

/**
 * Closes every open card menu when focus lands outside it and its trigger (Modern Web Guidance `menu`: outside focus).
 *
 * @param event The document's `focusin`.
 */
function closeOnOutsideFocus(event: FocusEvent): void {
  const target = event.target instanceof Node ? event.target : null;
  for (const [menu, trigger] of openMenus) {
    if (!menu.isConnected) {
      // Re-rendered while open: nothing to close.
      openMenus.delete(menu);
    } else if (target === null || (!menu.contains(target) && !trigger.contains(target))) {
      menu.hidePopover();
    }
  }
}

/**
 * The "More" button of the menu an item belongs to (null for an inline action).
 *
 * @param item An action element.
 * @returns The trigger, or null.
 */
function menuTrigger(item: HTMLElement): HTMLButtonElement | null {
  const menu = item.closest<HTMLElement>('[data-card-menu]');
  const trigger = menu?.previousElementSibling;
  return trigger instanceof HTMLButtonElement && trigger.hasAttribute('data-card-more') ? trigger : null;
}

/**
 * The items of a menu the person can reach now (CSS hides the copies of the actions shown inline).
 *
 * @param menu The menu popover.
 * @returns The items, in order.
 */
function menuItems(menu: HTMLElement): HTMLElement[] {
  return [...menu.querySelectorAll<HTMLElement>('.nowo-chat-card__menu-item')].filter(
    (item) => !(item instanceof HTMLButtonElement && item.disabled) && getComputedStyle(item).display !== 'none',
  );
}

/**
 * Wires the "More" menus of the cards of one rendered message (any action kind: links, `post`, `select`).
 *
 * @param bubble The rendered message.
 */
export function wireCardMenus(bubble: HTMLElement): void {
  bubble.querySelectorAll<HTMLButtonElement>('.nowo-chat-card button[data-card-more]').forEach((trigger) => {
    const menu = trigger.nextElementSibling;
    if (!(menu instanceof HTMLElement) || !menu.hasAttribute('data-card-menu') || trigger.dataset.cardMoreWired !== undefined) {
      return;
    }
    trigger.dataset.cardMoreWired = '';
    if (typeof menu.showPopover !== 'function') {
      // No Popover API: every action stays inline (CSS hides "More" and the menu).
      trigger.closest('.nowo-chat-card__actions')?.classList.add('nowo-chat-card__actions--flat');
      return;
    }
    wireMenu(trigger, menu);
  });
}

/**
 * Makes one trigger and its popover a menu button (APG menu button, Modern Web Guidance `menu`).
 *
 * @param trigger The "More" button.
 * @param menu The popover after it.
 */
function wireMenu(trigger: HTMLButtonElement, menu: HTMLElement): void {
  menuIds += 1;
  menu.id = `nowo-chat-card-menu-${menuIds}`;
  if (trigger.id === '') {
    trigger.id = `nowo-chat-card-more-${menuIds}`;
  }
  if (!focusWatch) {
    focusWatch = true;
    document.addEventListener('focusin', closeOnOutsideFocus);
  }
  // The browser toggles the popover on click, Enter and Space, and keeps the trigger in its light-dismiss group.
  if ('command' in HTMLButtonElement.prototype) {
    trigger.setAttribute('commandfor', menu.id);
    trigger.setAttribute('command', 'toggle-popover');
  } else {
    trigger.setAttribute('popovertarget', menu.id);
  }
  const list = menu.querySelector<HTMLElement>('[focusgroup]') ?? menu;
  // 2.18 (audit ZJS-I1): the menu is named by its trigger (the server's `aria-label` is the fallback before wiring).
  list.setAttribute('aria-labelledby', trigger.id);
  list.removeAttribute('aria-label');
  const nativeFocusgroup = 'focusGroup' in HTMLElement.prototype;
  if (!nativeFocusgroup) {
    // Without native focusgroup: the roles it would infer, one tab stop (arrows move, see below).
    list.setAttribute('role', 'menu');
    list.querySelectorAll<HTMLElement>('.nowo-chat-card__menu-item').forEach((item) => {
      item.setAttribute('role', 'menuitem');
      item.tabIndex = -1;
    });
  }
  let enter = false;
  const isOpen = (): boolean => trigger.getAttribute('aria-expanded') === 'true';
  const close = (refocus: boolean): void => {
    if (refocus) {
      trigger.focus();
    }
    if (isOpen()) {
      menu.hidePopover();
    }
  };
  trigger.addEventListener('pointerdown', () => {
    enter = false;
  });
  trigger.addEventListener('keydown', (event) => {
    if (event.key === 'Enter' || event.key === ' ') {
      // The native click toggles it; a keyboard open enters the menu.
      enter = !isOpen();
    } else if (event.key === 'ArrowDown') {
      event.preventDefault();
      if (isOpen()) {
        menuItems(menu)[0]?.focus();
      } else {
        enter = true;
        trigger.click();
      }
    }
  });
  menu.addEventListener('toggle', (event) => {
    const open = (event as ToggleEvent).newState === 'open';
    trigger.setAttribute('aria-expanded', open ? 'true' : 'false');
    if (open) {
      openMenus.set(menu, trigger);
    } else {
      openMenus.delete(menu);
    }
    if (open) {
      placeMenu(trigger, menu);
      if (enter) {
        menuItems(menu)[0]?.focus();
      }
    }
    enter = false;
  });
  menu.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') {
      event.preventDefault();
      close(true);
      return;
    }
    if (event.key === 'Tab') {
      // Tab leaves the menu: no focus trap, nothing left open behind.
      menu.hidePopover();
      return;
    }
    if (nativeFocusgroup || !MOVE_KEYS.includes(event.key)) {
      return;
    }
    const items = menuItems(menu);
    const current = items.indexOf(document.activeElement as HTMLElement);
    const last = items.length - 1;
    const next = event.key === 'Home' ? 0 : event.key === 'End' ? last : event.key === 'ArrowDown' ? (current >= last ? 0 : current + 1) : current <= 0 ? last : current - 1;
    event.preventDefault();
    items[next]?.focus();
  });
  menu.addEventListener('pointermove', (event) => {
    // Hover follows focus: one highlighted item.
    const item = (event.target as HTMLElement).closest<HTMLElement>('.nowo-chat-card__menu-item');
    if (item !== null && document.activeElement !== item) {
      item.focus();
    }
  });
  menu.addEventListener('click', (event) => {
    // Choosing an item closes the menu and puts focus back on "More"; the item's own listener runs the action.
    if ((event.target as HTMLElement).closest('.nowo-chat-card__menu-item') !== null) {
      close(true);
    }
  });
}

/** Space kept between the menu and the viewport's edges, and between the menu and its trigger (px). */
const EDGE = 8;
const GAP = 4;

/**
 * Without CSS anchor positioning the menu is placed from script (Modern Web Guidance `menu`): below its trigger, or
 * above it when it would overflow the viewport and fits there better (2.18, audit ZJS-L2), then clamped inside the
 * viewport on both axes (CSS caps its height to the viewport, so a long menu scrolls instead).
 *
 * @param trigger The "More" button.
 * @param menu The open menu.
 */
function placeMenu(trigger: HTMLElement, menu: HTMLElement): void {
  if (typeof CSS !== 'undefined' && typeof CSS.supports === 'function' && CSS.supports('position-area: block-end')) {
    return;
  }
  const box = trigger.getBoundingClientRect();
  const width = menu.offsetWidth;
  const height = menu.offsetHeight;
  const below = box.bottom + GAP;
  const above = box.top - GAP - height;
  const fitsBelow = below + height <= window.innerHeight - EDGE;
  const flip = !fitsBelow && (above >= EDGE || box.top > window.innerHeight - box.bottom);
  const top = Math.max(EDGE, Math.min(flip ? above : below, window.innerHeight - height - EDGE));
  const left = Math.max(EDGE, Math.min(box.left, window.innerWidth - width - EDGE));
  menu.dataset.cardMenuSide = flip ? 'above' : 'below';
  menu.style.position = 'fixed';
  menu.style.margin = '0';
  menu.style.inset = 'auto';
  menu.style.left = `${left}px`;
  menu.style.top = `${top}px`;
}
