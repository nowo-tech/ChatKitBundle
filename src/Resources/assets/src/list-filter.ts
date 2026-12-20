/**
 * 2.26 (CK-SLACK-SIDEBAR, `web_ui.list.filter_control: select`): the conversation list filter as one labelled select
 * (All, Unread, Mentions, Projects, Support, Closed) with an icon-only clear button while a filter is set. On phones
 * (<= 768px) the fields go into a bottom sheet opened by "Filters (n)": UiKit's filter-sheet anatomy (classes and the
 * `data-nowo-ui-filter-sheet-ready` gate of its CSS), driven here, a native modal `<dialog>` with a title and an icon
 * close button, closed by the backdrop (`closedby="any"`, with a pointer fallback) or Escape (native).
 */
import { h } from './dom';
import { t } from './format';
import { closeDialog } from './message-info';
import type { ListSettings } from './types';

export type ListFilter = 'all' | 'unread' | 'mentions' | 'channel' | 'support' | 'archived';

/** The options, in order, with their label keys (the chips' labels; Mentions is new). */
export const FILTER_OPTIONS: ReadonlyArray<[ListFilter, string]> = [
  ['all', 'filter_all'],
  ['unread', 'filter_unread'],
  ['mentions', 'filter_mentions'],
  ['channel', 'filter_channels'],
  ['support', 'filter_support'],
  ['archived', 'filter_archived'],
];

export interface FilterSelectHost {
  i18n: Record<string, string>;
  settings: ListSettings;
  icon(name: string, size?: number): Element;
  /** The person picked a filter (or cleared it). */
  change(filter: ListFilter): void;
}

/** Serial of the ids (unique in the document). */
let serial = 0;

/** Whether the browser closes a `closedby="any"` dialog on a backdrop click itself. */
function hasClosedBy(): boolean {
  return typeof HTMLDialogElement !== 'undefined' && 'closedBy' in HTMLDialogElement.prototype;
}

/**
 * The select filter, mounted in the list's `filters` element (its chips are removed; other controls stay).
 */
export class FilterSelect {
  readonly select: HTMLSelectElement;
  readonly clear: HTMLButtonElement;
  readonly toggle: HTMLButtonElement;
  readonly dialog: HTMLDialogElement;
  private readonly fields: HTMLElement;
  private readonly panel: HTMLElement;
  private readonly count: HTMLElement;
  private readonly body: HTMLElement;
  private readonly host: FilterSelectHost;

  constructor(filters: HTMLElement, host: FilterSelectHost) {
    this.host = host;
    const id = `nowo-chat-filter-${++serial}`;
    const i18n = host.i18n;
    filters.querySelectorAll('[data-filter]').forEach((chip) => chip.remove());
    filters.classList.add('nowo-chat-filters--select', 'nowo-ui-filter-sheet');
    this.select = h('select', { class: 'nowo-chat-filters__select', id: `${id}-select`, 'data-part': 'filter-select' }, ...FILTER_OPTIONS.map(([value, key]) => h('option', { value, text: t(i18n, key) })));
    const clearLabel = t(i18n, 'filter_clear');
    this.clear = h('button', { type: 'button', class: 'nowo-chat-icon-btn nowo-chat-filters__clear', 'data-part': 'filter-clear', 'aria-label': clearLabel, title: clearLabel, hidden: true }, h('span', { 'aria-hidden': 'true' }, host.icon(host.settings.clearIcon, 16)));
    this.fields = h(
      'div',
      { class: 'nowo-ui-filter-sheet__fields nowo-chat-filters__fields' },
      h('div', { class: 'nowo-chat-filters__field' }, h('label', { class: 'nowo-chat-filters__label', for: this.select.id, text: host.settings.filterLabel ?? t(i18n, 'filter_show') }), this.select),
      h('div', { class: 'nowo-ui-filter-sheet__actions nowo-chat-filters__actions' }, this.clear),
    );
    this.panel = h('div', { class: 'nowo-ui-filter-sheet__panel' }, this.fields);
    this.count = h('span', { class: 'nowo-ui-filter-sheet__count', 'aria-hidden': 'true', hidden: true });
    this.toggle = h(
      'button',
      { type: 'button', class: 'nowo-ui-filter-sheet__toggle nowo-chat-filters__toggle', 'data-part': 'filter-sheet-toggle', 'aria-haspopup': 'dialog', 'aria-label': t(i18n, 'filters_open', { count: 0 }) },
      h('span', { 'aria-hidden': 'true' }, host.icon(host.settings.filterIcon, 16)),
      h('span', { 'aria-hidden': 'true', text: t(i18n, 'filters_title') }),
      this.count,
    );
    const title = h('h2', { class: 'nowo-ui-filter-sheet__dialog-title', id: `${id}-title`, text: t(i18n, 'filters_title') });
    const closeLabel = t(i18n, 'close');
    const close = h('button', { type: 'button', class: 'nowo-chat-icon-btn nowo-ui-filter-sheet__close', 'data-part': 'filter-sheet-close', 'aria-label': closeLabel, title: closeLabel }, h('span', { 'aria-hidden': 'true' }, host.icon(host.settings.clearIcon, 16)));
    this.body = h('div', { class: 'nowo-ui-filter-sheet__dialog-body' });
    // MWG dialog: the native modal (showModal) brings the role, the modality, the focus handling and Escape.
    this.dialog = h('dialog', { class: 'nowo-ui-filter-sheet__dialog nowo-chat-filters__sheet', 'aria-labelledby': title.id, closedby: 'any', 'data-part': 'filter-sheet' }, h('header', { class: 'nowo-ui-filter-sheet__dialog-header' }, title, close), this.body);
    filters.prepend(this.toggle, this.panel);
    filters.append(this.dialog);
    filters.setAttribute('data-nowo-ui-filter-sheet-ready', '');

    this.select.addEventListener('change', () => host.change(this.select.value as ListFilter));
    this.clear.addEventListener('click', () => {
      host.change('all');
      (this.dialog.hasAttribute('open') ? this.select : (filters.closest('.nowo-chat-panel__list')?.querySelector<HTMLElement>('[data-part="search"]') ?? this.select)).focus();
    });
    this.toggle.addEventListener('click', () => this.open());
    close.addEventListener('click', () => closeDialog(this.dialog));
    // MWG dialog: the browser gives the focus back to the toggle that opened the modal (no code for it).
    this.dialog.addEventListener('close', () => this.panel.append(this.fields));
    if (!hasClosedBy()) {
      // MWG light dismiss fallback: a press and a release both outside the sheet's box (the backdrop) close it; the
      // pointer position, not the target, so the sheet's own padding never closes it.
      const outside = (event: MouseEvent): boolean => {
        const box = this.dialog.getBoundingClientRect();
        return event.clientX < box.left || event.clientX > box.right || event.clientY < box.top || event.clientY > box.bottom;
      };
      let pressedOutside = false;
      this.dialog.addEventListener('pointerdown', (event) => (pressedOutside = outside(event)));
      this.dialog.addEventListener('pointerup', (event) => {
        if (pressedOutside && outside(event)) {
          closeDialog(this.dialog);
        }
      });
    }
  }

  /** Opens the bottom sheet with the fields. */
  open(): void {
    if (this.dialog.hasAttribute('open')) {
      return;
    }
    this.body.append(this.fields);
    if (typeof this.dialog.showModal === 'function') {
      this.dialog.showModal();
    } else {
      this.dialog.setAttribute('open', '');
    }
    this.select.focus();
  }

  /**
   * Shows the current filter: the select's value, the clear button and the count of "Filters (n)".
   *
   * @param filter The current filter.
   */
  set(filter: ListFilter): void {
    this.select.value = filter;
    const active = filter === 'all' ? 0 : 1;
    this.clear.hidden = active === 0;
    this.count.hidden = active === 0;
    this.count.textContent = String(active);
    this.toggle.setAttribute('aria-label', t(this.host.i18n, 'filters_open', { count: active }));
  }
}
