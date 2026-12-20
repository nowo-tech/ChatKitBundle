/**
 * 2.27 (spec 305, CK-WEB-CONTEXT-ELSEWHERE): with a host web context (`client_api.web_context_resolver`), the line
 * "Unread in other accounts: N" above the conversation list and the notice of a conversation opened outside the current
 * context. Their "Show" button dispatches the bubbling, cancelable `nowo-chat:web-context-switch` DOM event: the bundle
 * never switches the context itself, the host does (its own header switch).
 */
import { h } from './dom';
import { t } from './format';
import type { HiddenUnreadContext, WebContextRef, WebContextSwitchDetail } from './types';

/** The DOM event the "Show" buttons dispatch (bubbling, cancelable; `detail`: WebContextSwitchDetail). */
export const WEB_CONTEXT_SWITCH_EVENT = 'nowo-chat:web-context-switch';

let ids = 0;

/**
 * Asks the host to switch to a context: dispatches the event from the given element (it bubbles to the host's wrapper).
 *
 * @param from The element the event starts from (the button).
 * @param context The context key, or null when several contexts hold the hidden unread messages.
 * @returns False when a listener called preventDefault() (the host handled it), true otherwise.
 */
export function requestContextSwitch(from: Element, context: string | null): boolean {
  const detail: WebContextSwitchDetail = { context };
  return from.dispatchEvent(new CustomEvent<WebContextSwitchDetail>(WEB_CONTEXT_SWITCH_EVENT, { bubbles: true, cancelable: true, composed: true, detail }));
}

/**
 * A line with its text and the "Show" button (the text describes the button, so several buttons stay told apart).
 *
 * @param i18n Translated strings.
 * @param className The line's class.
 * @param label The text.
 * @param context What the button asks for.
 * @returns The line.
 */
function line(i18n: Record<string, string>, className: string, label: string, context: string | null): HTMLElement {
  ids += 1;
  const id = `nowo-chat-web-context-${ids}`;
  const button = h('button', { type: 'button', class: 'nowo-chat-web-context__switch', 'data-part': 'web-context-switch', 'aria-describedby': id, text: t(i18n, 'web_context_switch') });
  button.addEventListener('click', () => requestContextSwitch(button, context));
  return h('div', { class: `nowo-chat-web-context ${className}`, 'data-context': context ?? undefined }, h('span', { id, class: 'nowo-chat-web-context__text', 'data-part': 'web-context-text', text: label }), button);
}

/**
 * The "Unread in other accounts: N" line above the list (null: nothing hidden is unread). One context: named, and the
 * button asks for it; several: the button asks with `context: null`.
 *
 * @param i18n Translated strings.
 * @param messages `hiddenUnreadMessages`.
 * @param contexts `hiddenUnreadContexts`.
 * @returns The line, or null.
 */
export function hiddenUnreadLine(i18n: Record<string, string>, messages: number, contexts: HiddenUnreadContext[]): HTMLElement | null {
  if (messages <= 0) {
    return null;
  }
  const single = contexts.length === 1 ? (contexts[0] as HiddenUnreadContext) : null;
  const label = single !== null ? t(i18n, 'web_context_hidden_unread_named', { count: messages, name: single.name }) : t(i18n, 'web_context_hidden_unread', { count: messages });
  const element = line(i18n, 'nowo-chat-web-context--unread', label, single?.key ?? null);
  element.dataset.testid = 'nowo-chat-hidden-unread';
  return element;
}

/**
 * The thread header's notice "This conversation is in <name>." with the same button.
 *
 * @param i18n Translated strings.
 * @param context The conversation's other context (`outsideContext`).
 * @returns The notice.
 */
export function outsideContextNotice(i18n: Record<string, string>, context: WebContextRef): HTMLElement {
  const element = line(i18n, 'nowo-chat-web-context--outside', t(i18n, 'web_context_outside', { name: context.name }), context.key);
  element.dataset.part = 'outside-context';
  element.dataset.testid = 'nowo-chat-outside-context';
  return element;
}
