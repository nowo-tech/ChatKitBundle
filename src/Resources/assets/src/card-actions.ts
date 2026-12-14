/**
 * 2.16 (Beacon spec 275): the `post` and `select` buttons of typed cards (`[data-card-run]`, rendered by the server).
 *
 * - `post`: one click sends the action (CSRF header and a fresh `Idempotency-Key` per click; the button stays disabled
 *   while the request runs, so a double click sends it once).
 * - `select`: the click loads the options for this person and shows a native `<select>` next to the button (a disabled
 *   placeholder first, so nothing is chosen by accident); choosing an option sends it. Escape or leaving it without a
 *   choice puts the button back.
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
      button.addEventListener('click', () => void openSelect(button, target, host));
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
 * Loads the options and shows them in a native `<select>` after the button.
 *
 * @param button The action's button.
 * @param target The action.
 * @param host The dock.
 */
async function openSelect(button: HTMLButtonElement, target: CardActionTarget, host: CardActionHost): Promise<void> {
  if (button.disabled || button.getAttribute('aria-expanded') === 'true') {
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
  const close = (): void => {
    select.remove();
    button.hidden = false;
    button.setAttribute('aria-expanded', 'false');
  };
  select.addEventListener('change', () => {
    const value = select.value;
    close();
    button.focus();
    if (value !== '') {
      void run(button, target, value, host);
    }
  });
  select.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') {
      event.preventDefault();
      close();
      button.focus();
    }
  });
  select.addEventListener('blur', () => {
    if (select.isConnected && select.value === '') {
      close();
    }
  });
  button.setAttribute('aria-expanded', 'true');
  button.hidden = true;
  button.after(select);
  select.focus();
}
