/**
 * 2.26 (CK-SLACK-SIDEBAR, `web_ui.page.empty_state`): the empty state of the full-page chat's thread column and of the
 * conversation list — an optional decorative picture, a title, a line and the built-in actions the server offered to
 * this viewer (never one the bundle would refuse).
 */
import { h } from './dom';
import type { BuiltInAction, EmptyStateSettings } from './types';

/**
 * Builds the block.
 *
 * @param settings The configuration (`emptyState`).
 * @param run Runs a built-in action (the opener gets the focus back).
 * @param icon The dock's icons.
 * @param heading The title's element (`h2` in the thread column, `p` in the list).
 * @returns The block.
 */
export function emptyStateBlock(settings: EmptyStateSettings, run: (kind: BuiltInAction, opener: HTMLElement) => void, icon: (name: string, size?: number) => Element, heading: 'h2' | 'p' = 'h2'): HTMLElement {
  const block = h('div', { class: 'nowo-chat-empty-state', 'data-part': 'empty-state', 'data-testid': 'nowo-chat-empty-state' });
  if (settings.image !== null) {
    block.append(h('img', { class: 'nowo-chat-empty-state__image', src: settings.image, alt: '', loading: 'lazy', decoding: 'async' }));
  }
  block.append(h(heading, { class: 'nowo-chat-empty-state__title', text: settings.title }));
  if (settings.line !== null && settings.line !== '') {
    block.append(h('p', { class: 'nowo-chat-empty-state__line', text: settings.line }));
  }
  // `new_group` waits for group conversations: never rendered (the server does not offer it either).
  const actions = settings.actions.filter((action) => action.builtIn !== undefined && action.builtIn !== 'new_group');
  if (actions.length > 0) {
    block.append(
      h(
        'div',
        { class: 'nowo-chat-empty-state__actions' },
        ...actions.map((action, index) => {
          const kind = action.builtIn as BuiltInAction;
          const button = h('button', { type: 'button', class: `nowo-chat-empty-state__action${index === 0 ? ' is-primary' : ''}`, 'data-built-in': kind, 'aria-haspopup': kind === 'new_message' ? null : 'dialog' }, h('span', { 'aria-hidden': 'true' }, icon(action.icon ?? 'plus', 16)), h('span', { text: action.label }));
          button.addEventListener('click', () => run(kind, button));
          return button;
        }),
      ),
    );
  }
  return block;
}
