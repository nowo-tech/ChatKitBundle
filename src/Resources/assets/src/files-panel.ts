/**
 * 2.12 (spec 008, Beacon spec 259 FR-008): the "Files and links" tab of a conversation window — the files shared in
 * its messages (newest first, filtered by kind, paged by the server's cursor) and, with links on, the links shared in
 * them. The server applies the timeline's rules for this reader (deleted messages, files that are not clean and
 * unreadable conversations never show). Downloads ask for a URL signed for this reader at click time.
 */
import { h } from './dom';
import { downloadFile, formatSize, type AttachmentApi } from './attachments';
import { listTimeLabel, t } from './format';
import type { ChatConfig, LinksPage, SharedFilesPage } from './types';
import { isWebUrl } from './unfurls';

/** The kinds the filter offers (the server's attachment kinds). */
export const FILE_KINDS = ['image', 'pdf', 'text', 'markdown', 'code', 'office', 'audio', 'video', 'archive', 'other'] as const;

/** The filter value of the links. */
export const LINKS_FILTER = 'links';

/** The calls the panel needs (ChatApi). */
export interface FilesApi extends AttachmentApi {
  sharedFiles(uuid: string, filter?: { kind?: string; cursor?: string | null }): Promise<SharedFilesPage>;
  links(uuid: string, filter?: { q?: string; provider?: string; before?: number | null }): Promise<LinksPage>;
}

/** What the panel is given by its window. */
export interface FilesHost {
  config: ChatConfig;
  api: FilesApi;
  /** The conversation window. */
  element: HTMLElement;
  icon(name: string, size?: number): Element;
  /**
   * Uuid of the conversation shown.
   *
   * @returns The uuid.
   */
  uuid(): string;
  /**
   * Shows a short notice in the window.
   *
   * @param message Text to show.
   */
  notice(message: string): void;
}

let serial = 0;

/**
 * Adds the header's "Files and links" button and its panel (nothing while the tab is off).
 *
 * @param host The window.
 * @returns The panel, or null.
 */
export function addFilesPanel(host: FilesHost): FilesPanel | null {
  const actions = host.element.querySelector<HTMLElement>('.nowo-chat-window__actions');
  if ((host.config.attachments?.files ?? '') === '' || actions === null) {
    return null;
  }
  const label = t(host.config.i18n, 'files_panel');
  const button = h('button', { type: 'button', class: 'nowo-chat-icon-btn nowo-chat-window__files', 'data-part': 'files', 'data-testid': 'nowo-chat-files-open', 'aria-label': label, title: label, 'aria-expanded': 'false' }, host.icon('file'));
  const panel = new FilesPanel(host, button);
  button.setAttribute('aria-controls', panel.element.id);
  button.addEventListener('click', () => (panel.isOpen ? panel.close() : void panel.open()));
  actions.insertBefore(button, actions.querySelector('[data-part="popout"]') ?? actions.firstChild);
  (host.element.querySelector('.nowo-chat-window__main') ?? host.element).append(panel.element);
  return panel;
}

/** The panel: a kind filter, the list and "Load more". */
export class FilesPanel {
  readonly element: HTMLElement;
  private readonly filter: HTMLSelectElement;
  private readonly list: HTMLElement;
  private readonly state: HTMLElement;
  private readonly more: HTMLButtonElement;
  private cursor: string | null = null;
  private before: number | null = null;
  private sequence = 0;

  /**
   * Builds the (closed) panel.
   *
   * @param host The window.
   * @param toggle The header button.
   */
  constructor(
    private readonly host: FilesHost,
    private readonly toggle: HTMLButtonElement,
  ) {
    const i18n = host.config.i18n;
    serial += 1;
    const id = `nowo-chat-files-${serial}`;
    const back = h('button', { type: 'button', class: 'nowo-chat-icon-btn nowo-chat-links__close', 'aria-label': t(i18n, 'close'), title: t(i18n, 'close'), 'data-part': 'files-close' }, host.icon('back'));
    back.addEventListener('click', () => this.close());
    this.filter = h('select', { id: `${id}-kind`, class: 'nowo-chat-links__provider', 'data-part': 'files-kind' });
    const links = host.config.endpoints.links !== undefined;
    this.filter.append(
      h('option', { value: '', text: t(i18n, 'files_filter_all') }),
      ...FILE_KINDS.map((kind) => h('option', { value: kind, text: t(i18n, `files_kind.${kind}`) })),
      ...(links ? [h('option', { value: LINKS_FILTER, text: t(i18n, 'files_filter_links') })] : []),
    );
    this.filter.addEventListener('change', () => void this.refresh());
    this.state = h('p', { class: 'nowo-chat-links__state', 'data-part': 'files-state', hidden: true });
    this.list = h('ul', { class: 'nowo-chat-links__list', 'data-part': 'files-list' });
    this.more = h('button', { type: 'button', class: 'nowo-chat-links__more', 'data-part': 'files-more', text: t(i18n, 'links_load_more'), hidden: true });
    this.more.addEventListener('click', () => void this.loadMore());
    this.element = h(
      'section',
      { class: 'nowo-chat-links nowo-chat-files-panel', id, role: 'region', 'aria-labelledby': `${id}-title`, 'data-testid': 'nowo-chat-files-panel', hidden: true },
      h('header', { class: 'nowo-chat-links__header' }, back, h('h2', { class: 'nowo-chat-links__title', id: `${id}-title`, text: t(i18n, 'files_panel') })),
      h('div', { class: 'nowo-chat-links__filters' }, h('label', { class: 'nowo-chat-sr-only', for: this.filter.id, text: t(i18n, 'files_filter') }), this.filter),
      h('div', { class: 'nowo-chat-links__body' }, this.state, this.list, this.more),
    );
    this.element.addEventListener('keydown', (event) => {
      if (event.key === 'Escape') {
        event.preventDefault();
        event.stopPropagation();
        this.close();
      }
    });
  }

  /**
   * Whether the panel shows.
   *
   * @returns True while open.
   */
  get isOpen(): boolean {
    return !this.element.hidden;
  }

  /** Opens the panel and loads the first page. */
  async open(): Promise<void> {
    this.element.hidden = false;
    this.toggle.setAttribute('aria-expanded', 'true');
    this.filter.focus();
    await this.refresh();
  }

  /** Closes the panel and returns focus to the header button. */
  close(): void {
    this.element.hidden = true;
    this.toggle.setAttribute('aria-expanded', 'false');
    this.toggle.focus();
  }

  /** Loads the first page of the current filter (stale answers are dropped). */
  async refresh(): Promise<void> {
    await this.load(false);
  }

  /** Appends the next page. */
  private async loadMore(): Promise<void> {
    this.more.disabled = true;
    try {
      await this.load(true);
    } finally {
      this.more.disabled = false;
    }
  }

  /**
   * Loads a page and paints it.
   *
   * @param append Next page (true) or first page.
   */
  private async load(append: boolean): Promise<void> {
    const sequence = ++this.sequence;
    const kind = this.filter.value;
    this.element.setAttribute('aria-busy', 'true');
    try {
      if (kind === LINKS_FILTER) {
        const page = await this.host.api.links(this.host.uuid(), { before: append ? this.before : null });
        if (sequence === this.sequence) {
          this.before = page.hasMore ? page.next : null;
          this.cursor = null;
          this.paint(page.links.filter((link) => isWebUrl(link.url)).map((link) => this.linkItem(link.url, link.label, link.host, link.createdAt)), append, this.before !== null);
        }
      } else {
        const page = await this.host.api.sharedFiles(this.host.uuid(), { kind, cursor: append ? this.cursor : null });
        if (sequence === this.sequence) {
          this.cursor = page.nextCursor;
          this.before = null;
          this.paint(page.files.map((file) => this.fileItem(file.uuid, file.name, file.size, file.createdAt)), append, this.cursor !== null);
        }
      }
    } catch {
      if (sequence === this.sequence) {
        this.showState(t(this.host.config.i18n, 'error'));
      }
    } finally {
      if (sequence === this.sequence) {
        this.element.removeAttribute('aria-busy');
      }
    }
  }

  /**
   * Paints the items of a page.
   *
   * @param items List items.
   * @param append Adds them after the current ones.
   * @param more Whether a next page exists.
   */
  private paint(items: HTMLElement[], append: boolean, more: boolean): void {
    if (append) {
      this.list.append(...items);
    } else {
      this.list.replaceChildren(...items);
    }
    this.more.hidden = !more;
    if (this.list.childElementCount === 0) {
      this.showState(t(this.host.config.i18n, 'files_empty'));
    } else {
      this.state.hidden = true;
      this.list.hidden = false;
    }
  }

  /**
   * Shows the empty or error line instead of the list.
   *
   * @param message Text.
   */
  private showState(message: string): void {
    this.state.hidden = false;
    this.state.textContent = message;
    this.list.hidden = true;
    this.more.hidden = true;
  }

  /**
   * One file: name, size, date and Download.
   *
   * @returns The list item.
   */
  private fileItem(uuid: string, name: string, size: number, createdAt: string): HTMLElement {
    const i18n = this.host.config.i18n;
    const download = h('button', { type: 'button', class: 'nowo-chat-icon-btn nowo-chat-links__action', 'aria-label': `${t(i18n, 'attachment.download')}: ${name}`, title: t(i18n, 'attachment.download'), 'data-part': 'file-download' }, this.host.icon('download', 16));
    download.addEventListener('click', () => {
      downloadFile(this.host.api, uuid).catch(() => this.host.notice(t(i18n, 'error')));
    });
    return h(
      'li',
      { class: 'nowo-chat-links__item', 'data-attachment': uuid },
      h('span', { class: 'nowo-chat-links__icon', 'aria-hidden': 'true' }, this.host.icon('file', 18)),
      h('span', { class: 'nowo-chat-links__text' }, h('span', { class: 'nowo-chat-links__label', text: name }), h('span', { class: 'nowo-chat-links__meta', text: `${formatSize(size)} · ${listTimeLabel(createdAt, this.host.config.locale)}` })),
      h('span', { class: 'nowo-chat-links__actions' }, download),
    );
  }

  /**
   * One link: label, host, date and Open.
   *
   * @returns The list item.
   */
  private linkItem(url: string, label: string, host: string, createdAt: string): HTMLElement {
    const i18n = this.host.config.i18n;
    const open = h('a', { class: 'nowo-chat-icon-btn nowo-chat-links__action', href: url, target: '_blank', rel: 'noopener noreferrer', 'aria-label': `${t(i18n, 'links_open')} — ${label}`, title: t(i18n, 'links_open'), 'data-part': 'link-open' }, this.host.icon('external', 16));
    return h(
      'li',
      { class: 'nowo-chat-links__item' },
      h('span', { class: 'nowo-chat-links__icon', 'aria-hidden': 'true' }, this.host.icon('link', 18)),
      h('span', { class: 'nowo-chat-links__text' }, h('span', { class: 'nowo-chat-links__label', text: label }), h('span', { class: 'nowo-chat-links__host', text: host }), h('span', { class: 'nowo-chat-links__meta', text: listTimeLabel(createdAt, this.host.config.locale) })),
      h('span', { class: 'nowo-chat-links__actions' }, open),
    );
  }
}
