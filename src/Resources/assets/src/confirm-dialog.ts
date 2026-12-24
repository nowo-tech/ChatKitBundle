/**
 * 2.39 (spec 024): the dock's confirmation modal (REQ-UI-001 house modal, UiKit `confirm_dialog` anatomy): a native
 * modal `<dialog>` named by its title and described by its question, a header with the title and ×, the action first
 * and Cancel after it (primary first, UiKit form actions). Cancel has the focus when it opens (the safe choice); Escape,
 * ×, Cancel and the backdrop dismiss it. Text only (`textContent`), no inline style (CSP). The dock never calls
 * `window.confirm()` or `window.alert()`.
 */
import { h } from './dom';
import { t } from './format';
import { closeDialog, presentDialog } from './message-info';

/** What the modal says. */
export interface ConfirmOptions {
  /** The title (the dialog's name). */
  title: string;
  /** The question (the dialog's description). */
  message: string;
  /** The label of the action button. */
  confirm: string;
  /** True for a destructive or hard to undo action (the action button is styled as such). */
  danger?: boolean;
  /**
   * 2.40 (spec 025): the person types this text again to enable the action (a channel's name before Delete). The field
   * has the focus when the modal opens; the action stays disabled until the typed text matches (trimmed, a leading `#`
   * dropped).
   */
  typeToConfirm?: { label: string; expected: string };
}

/**
 * 2.40: whether the typed text is the expected one (trimmed, a leading `#` dropped on both sides).
 *
 * @param typed What the person typed.
 * @param expected The text to match.
 * @returns True when they match.
 */
export function typedMatches(typed: string, expected: string): boolean {
  const clean = (text: string): string => text.trim().replace(/^#\s*/, '');
  return clean(typed) !== '' && clean(typed) === clean(expected);
}

/**
 * Opens the confirmation modal.
 *
 * @param i18n Translated strings (`cancel`, `close`).
 * @param options Title, question and action label.
 * @param returnTo Element focused again when the modal closes.
 * @returns True when the person chose the action; false when they dismissed it.
 */
export function confirmDialog(i18n: Record<string, string>, options: ConfirmOptions, returnTo: HTMLElement | null): Promise<boolean> {
  return new Promise((resolve) => {
    const id = `nowo-chat-confirm-${Date.now()}`;
    const title = h('h2', { class: 'nowo-chat-channel__title', id: `${id}-title`, text: options.title });
    const question = h('p', { class: 'nowo-chat-confirm__message', id: `${id}-message`, text: options.message });
    const accept = h('button', {
      type: 'button',
      class: options.danger === true ? 'nowo-chat-channel__submit nowo-chat-confirm__danger' : 'nowo-chat-channel__submit',
      'data-part': 'confirm-accept',
      text: options.confirm,
    });
    const cancel = h('button', { type: 'button', class: 'nowo-chat-channel__cancel', 'data-part': 'dialog-cancel', text: t(i18n, 'cancel') });
    const cross = h('button', { type: 'button', class: 'nowo-chat-icon-btn nowo-chat-dialog__close', 'data-part': 'confirm-close', 'aria-label': t(i18n, 'close'), title: t(i18n, 'close') }, h('span', { 'aria-hidden': 'true', text: '×' }));
    const body = h('div', { class: 'nowo-chat-dialog__body' }, question);
    let field: HTMLInputElement | null = null;
    const typing = options.typeToConfirm;
    if (typing !== undefined) {
      // 2.40 (spec 025): type the name again; the action is enabled only once it matches.
      const input = h('input', { type: 'text', class: 'nowo-chat-channel__name', id: `${id}-type`, autocomplete: 'off', spellcheck: 'false', 'aria-describedby': question.id, 'data-part': 'confirm-type' });
      body.append(h('label', { class: 'nowo-chat-channel__label', for: input.id, text: typing.label }), input);
      accept.disabled = true;
      input.addEventListener('input', () => {
        accept.disabled = !typedMatches(input.value, typing.expected);
      });
      input.addEventListener('keydown', (event) => {
        if (event.key === 'Enter' && !accept.disabled) {
          event.preventDefault();
          accept.click();
        }
      });
      field = input;
    }
    const dialog = h(
      'dialog',
      { class: 'nowo-chat-dialog nowo-chat-channel nowo-chat-confirm', 'aria-labelledby': title.id, 'aria-describedby': question.id, 'data-part': 'confirm-dialog' },
      h('header', { class: 'nowo-chat-dialog__header' }, title, cross),
      body,
      // Primary first (UiKit form actions).
      h('footer', { class: 'nowo-chat-dialog__footer nowo-chat-channel__actions' }, accept, cancel),
    );
    let accepted = false;
    accept.addEventListener('click', () => {
      if (accept.disabled) {
        return;
      }
      accepted = true;
      closeDialog(dialog);
    });
    dialog.addEventListener('close', () => resolve(accepted));
    // Cancel is the safe choice; with a text to type, the field comes first.
    presentDialog(dialog, field ?? cancel, returnTo);
  });
}
