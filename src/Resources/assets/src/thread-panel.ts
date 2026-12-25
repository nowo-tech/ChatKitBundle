/**
 * 1.36: the thread pane of a message ("Reply in thread", or the "N replies" button under a root) — the root, a
 * "N replies" divider, the replies oldest first ("Earlier replies" loads older ones) and a composer whose replies go
 * through the send pipeline on the server. A reply keeps its `Idempotency-Key` until it is sent, so a retry after a lost
 * answer posts it once.
 *
 * 2.41 (spec 026): a NON-modal pane (an `<aside>`, the complementary landmark "Thread in #channel") instead of a modal
 * `<dialog>`. The conversation window that opens it passes itself as `mount`: in the full-page chat the pane docks at
 * the window's right edge (the channel narrows and stays usable; the divider resizes it with the pointer or the arrow
 * keys, the width is remembered in this browser), in the floating dock and on narrow screens it slides over the window
 * with a back button (CSS container queries decide). The window also passes its own message renderer and composer, so
 * the root and the replies look and act like the channel's messages. Escape closes the pane and focus goes back to
 * what opened it. Bodies are the server's sanitised render; everything else is text (`textContent`).
 */
import { type CardActionHost, wireCardMenus, wireCardRuns } from './card-actions';
import { ChatApiError } from './api';
import { builtinIcon, h } from './dom';
import { exactTimeLabel, startsGroup, t, timeLabel, timelineOrder } from './format';
import { stripReservedAttributes } from './message-menu';
import { newIdempotencyKey } from './forward-dialog';
import type { AttachmentStub, ChatMessage, ThreadPage, ThreadReplyExtra } from './types';
import { messageOrigin, originBadge } from './origin';

/** What the panel needs from the API client. */
export interface ThreadApi {
  thread(uuid: string, messageUuid: string, cursor?: { before?: number; after?: number }): Promise<ThreadPage>;
  threadReply(uuid: string, messageUuid: string, body: string, key: string, extra?: ThreadReplyExtra): Promise<{ message: ChatMessage; root: ChatMessage }>;
  threadRead(uuid: string, messageUuid: string, messageId: number): Promise<void>;
}

/**
 * 2.41: a composer the window built for the pane (the channel composer's markup and tools: format toolbar, emoji,
 * @mentions, #references, the send key of the viewer's preferences).
 */
export interface ThreadComposer {
  /** The composer element (a form). */
  element: HTMLElement;
  /** Its text box. */
  input: HTMLTextAreaElement;
  /** Its send button. */
  send: HTMLButtonElement;
  /** The text to send (mentions and references as tokens). */
  encode(): string;
  /** Empties it (text, mentions, references). */
  clear(): void;
  /**
   * Binds the send action (send button, send key).
   *
   * @param submit Sends the reply.
   */
  onSubmit(submit: () => void): void;
  /** The text box changed outside typing (cleared, restored): counter and send button follow. */
  changed(): void;
  /** 2.42 (spec 027, Q-026-2): the composer's files (the channel's tray: upload, scan, "send when ready"); absent while attachments are off. */
  tray?: ThreadComposerFiles;
}

/** 2.42: what the pane needs from the composer's file tray (AttachmentTray). */
export interface ThreadComposerFiles {
  readonly hasFiles: boolean;
  readonly ready: boolean;
  readonly rejected: boolean;
  readonly uuids: string[];
  waitUntilReady(): Promise<boolean>;
  reset(): void;
}

/** localStorage key of the docked pane's width (px), 2.41. */
export const PANE_WIDTH_KEY = 'nowo-chat-thread-pane-width';
/** Narrowest docked pane and narrowest channel next to it (px) when the CSS tokens cannot be read. */
const PANE_MIN = 300;
const CHANNEL_MIN = 280;
/** Arrow key step of the divider (px); with Shift. */
const STEP = 16;
const BIG_STEP = 64;
/** How long a deep-linked reply stays highlighted (ms). */
const HIGHLIGHT_MS = 2_000;
/** Distance from the bottom under which a new reply keeps the pane scrolled to the latest (px). */
const NEAR_BOTTOM_PX = 48;

/** Options of a panel. */
export interface ThreadPanelOptions {
  api: ThreadApi;
  i18n: Record<string, string>;
  locale: string;
  conversationUuid: string;
  /** The root (or a reply: its root's thread opens). */
  message: ChatMessage;
  /** The viewer may write in the conversation. */
  canSend: boolean;
  /** Longest reply (characters). */
  maxLength: number;
  /** Element focused again when the panel closes (a function: looked up at close time, the line may be repainted). */
  returnTo: HTMLElement | null | (() => HTMLElement | null);
  /** The root changed (its reply count): the timeline repaints it. */
  rootChanged?: (root: ChatMessage) => void;
  /** The panel closed. */
  closed?: () => void;
  /**
   * 2.6 (audit ZCI-L4): asks the host before a reply (`nowo-chat:before-send`); true when the host cancelled it. 2.7:
   * `clear` empties the reply box (a secret handed off) and `anchor` is where the dock's warning goes.
   */
  beforeSend?: (text: string, sendAnyway: () => void, clear?: () => void, anchor?: HTMLElement) => boolean;
  /**
   * 2.15 (audit ZFP-I2): renders the files of the root or a reply (the timeline's list: name, size, Download asking
   * for a URL signed for this reader, previews). Absent: files are not shown. Unused with `renderMessage`.
   */
  renderFiles?: (files: AttachmentStub[]) => HTMLElement;
  /**
   * 2.18 (audit ZJS-I3): runs the `post` / `select` card actions of the root and the replies through ChatKit's card
   * action route, as in the timeline (what happened shows in the panel's status line). Absent: they are not wired.
   * Unused with `renderMessage`.
   */
  cardActions?: Pick<CardActionHost, 'cardActionOptions' | 'runCardAction'>;
  /** 2.20 (CK-MCP-ORIGIN): the dock's `originLabels` (the "via agent" badge). */
  originLabels?: Record<string, string>;
  /**
   * 2.41: where the pane lives — the conversation window (docked or slid over it, see the CSS). Absent: the page body
   * (a floating pane at the right edge, for a host that builds the panel itself).
   */
  mount?: HTMLElement;
  /** 2.41: the conversation's name as the header shows it ("#general", "Ana Ruiz"). */
  channelLabel?: string;
  /** 2.41: the "#channel" link of the header (the window shows the root in the channel). Absent: plain text. */
  showInChannel?: (root: ChatMessage) => void;
  /**
   * 2.41: the channel's own message line (avatar, name, time, reactions, files, hover actions and menu). `root` is
   * the root shown above the divider. Absent: a compact built-in line.
   */
  renderMessage?: (message: ChatMessage, groupStart: boolean, role: 'root' | 'reply') => HTMLElement;
  /** 2.41: whether a line is being edited in place (a repaint keeps its editor). */
  isEditing?: (id: number) => boolean;
  /** 2.41: the composer (absent: a plain text box and a Send button). */
  composer?: ThreadComposer;
  /** 2.41: a reply to show and highlight once loaded (a copied link of a reply). */
  highlight?: string;
  /**
   * 2.42 (spec 027): "Also send to #channel" is offered (`menu.threadBroadcast`); the box shows only when the thread
   * says `canBroadcast`. The label names the conversation ("Also send to #ops", "Also send to Bea").
   */
  broadcast?: boolean;
  /** 2.42: a reply was sent (a broadcast one joins the timeline too). */
  replied?: (message: ChatMessage) => void;
}

/** The open thread pane of a conversation window. */
export class ThreadPanel {
  readonly element: HTMLElement;
  rootUuid: string;
  private root: ChatMessage | null = null;
  private replies: ChatMessage[] = [];
  private readUpTo = 0;
  private readonly body: HTMLElement;
  private readonly log: HTMLOListElement;
  private readonly rootHolder: HTMLElement;
  private readonly divider: HTMLElement;
  private readonly older: HTMLButtonElement;
  private readonly input: HTMLTextAreaElement;
  private readonly send: HTMLButtonElement;
  private readonly status: HTMLElement;
  private readonly composerElement: HTMLElement;
  private readonly resizer: HTMLElement | null;
  private readonly mount: HTMLElement;
  private key: string | null = null;
  private keyText = '';
  /** 2.41 (audit ZPJ-1): a reply is on its way; another submit waits for it. */
  private sending = false;
  private firstPaint = true;
  private highlight: string | null;
  private open = true;
  /** 2.42 (spec 027): the "Also send to #channel" box (null while not offered). */
  private readonly broadcastBox: HTMLInputElement | null = null;
  private readonly broadcastRow: HTMLElement | null = null;

  /**
   * Builds the pane, shows it and loads the thread.
   *
   * @param options What the pane shows and does.
   */
  constructor(private readonly options: ThreadPanelOptions) {
    const { i18n } = options;
    this.rootUuid = options.message.threadRootUuid ?? options.message.uuid;
    this.highlight = options.highlight ?? null;
    this.mount = options.mount ?? document.body;
    const id = `nowo-chat-thread-${Date.now()}`;
    const label = options.channelLabel ?? '';
    const title = h('h2', { class: 'nowo-chat-thread-panel__title', id: `${id}-title`, text: t(i18n, 'thread_title') });
    const back = h('button', { type: 'button', class: 'nowo-chat-icon-btn nowo-chat-thread-panel__back', 'data-part': 'thread-back', 'aria-label': label === '' ? t(i18n, 'thread_close') : t(i18n, 'thread_back', { name: label }) }, builtinIcon('back', 18));
    const close = h('button', { type: 'button', class: 'nowo-chat-icon-btn nowo-chat-thread-panel__close', 'data-part': 'thread-close', 'aria-label': t(i18n, 'thread_close'), title: t(i18n, 'thread_close') }, builtinIcon('close', 18));
    const channel =
      label === ''
        ? null
        : options.showInChannel === undefined
          ? h('span', { class: 'nowo-chat-thread-panel__channel', 'data-part': 'thread-channel', text: label })
          : h('button', { type: 'button', class: 'nowo-chat-thread-panel__channel', 'data-part': 'thread-channel', title: t(i18n, 'thread_show_in', { name: label }), text: label });
    this.rootHolder = h('div', { class: 'nowo-chat-thread-panel__root', 'data-part': 'thread-root' });
    this.divider = h('p', { class: 'nowo-chat-thread-panel__divider', 'data-part': 'thread-divider' }, h('span', { class: 'nowo-chat-thread-panel__count', 'data-part': 'thread-count' }));
    this.older = h('button', { type: 'button', class: 'nowo-chat-thread-panel__older', 'data-part': 'thread-older', text: t(i18n, 'thread_older'), hidden: true });
    this.log = h('ol', { class: 'nowo-chat-thread-panel__replies', 'data-part': 'thread-replies', 'aria-label': t(i18n, 'thread_replies') });
    this.status = h('p', { class: 'nowo-chat-thread-panel__status', role: 'status', 'data-part': 'thread-status' });
    this.body = h('div', { class: 'nowo-chat-thread-panel__body', 'data-part': 'thread-body' }, this.rootHolder, this.divider, this.older, this.log);
    if (options.composer !== undefined) {
      this.composerElement = options.composer.element;
      this.input = options.composer.input;
      this.send = options.composer.send;
      options.composer.onSubmit(() => void this.submit());
    } else {
      this.input = h('textarea', { class: 'nowo-chat-thread-panel__input', id: `${id}-input`, rows: 2, maxlength: options.maxLength, 'data-part': 'thread-input', 'aria-label': t(i18n, 'thread_reply_label') });
      this.send = h('button', { type: 'button', class: 'nowo-chat-thread-panel__send', 'data-part': 'thread-send', text: t(i18n, 'send') });
      this.composerElement = h('div', { class: 'nowo-chat-thread-panel__composer--plain' }, this.input, this.send);
      this.send.addEventListener('click', () => void this.submit());
      this.input.addEventListener('keydown', (event) => {
        if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) {
          event.preventDefault();
          void this.submit();
        }
      });
    }
    this.composerElement.classList.add('nowo-chat-thread-panel__composer');
    this.composerElement.hidden = !options.canSend;
    if (options.broadcast === true) {
      // 2.42 (spec 027): a native checkbox, unchecked on open and after every send, shown once the thread allows it.
      const name = label === '' ? t(i18n, 'thread_title') : label;
      this.broadcastBox = h('input', { type: 'checkbox', class: 'nowo-chat-thread-panel__broadcast-box', id: `${id}-broadcast`, 'data-part': 'thread-broadcast-box', 'aria-describedby': `${id}-broadcast-hint` });
      this.broadcastRow = h(
        'div',
        { class: 'nowo-chat-thread-panel__broadcast', 'data-part': 'thread-broadcast', hidden: true },
        this.broadcastBox,
        h('label', { for: `${id}-broadcast`, text: t(i18n, 'thread_broadcast', { name }) }),
        h('span', { class: 'nowo-chat-sr-only', id: `${id}-broadcast-hint`, text: t(i18n, 'thread_broadcast_hint', { name }) }),
      );
      this.composerElement.append(this.broadcastRow);
    }
    const docked = options.mount !== undefined;
    this.resizer = docked
      ? h('div', {
          class: 'nowo-chat-thread-panel__resizer',
          role: 'separator',
          tabindex: 0,
          'aria-orientation': 'vertical',
          'aria-label': t(i18n, 'thread_resize'),
          'aria-controls': id,
          'data-part': 'thread-resizer',
        })
      : null;
    this.element = h(
      'aside',
      {
        class: `nowo-chat-thread-panel${docked ? '' : ' nowo-chat-thread-panel--floating'}`,
        id,
        'aria-label': label === '' ? t(i18n, 'thread_title') : t(i18n, 'thread_in', { name: label }),
        'data-part': 'thread-panel',
      },
      this.resizer,
      h('header', { class: 'nowo-chat-thread-panel__header' }, back, h('div', { class: 'nowo-chat-thread-panel__heading' }, title, channel), close),
      this.body,
      this.status,
      this.composerElement,
    );
    back.addEventListener('click', () => this.close());
    close.addEventListener('click', () => this.close());
    if (channel instanceof HTMLButtonElement) {
      channel.addEventListener('click', () => {
        const root = this.root ?? options.message;
        // Slid over the channel (dock, phone): the channel is under the pane, so the pane gives way.
        if (!this.isDocked()) {
          this.close(false);
        }
        options.showInChannel?.(root);
      });
    }
    this.older.addEventListener('click', () => void this.load(this.replies[0]?.id));
    // Escape closes the pane unless something inside it (a mention list, the emoji picker, an editor, a menu) used it.
    this.element.addEventListener('keydown', (event) => {
      if (event.key !== 'Escape') {
        return;
      }
      event.stopPropagation();
      if (!event.defaultPrevented) {
        event.preventDefault();
        this.close();
      }
    });
    if (this.resizer !== null) {
      this.wireResizer(this.resizer);
    }
    this.paintRoot(options.message.threadRootUuid === undefined ? options.message : null);
    this.mount.classList.add('has-thread-pane');
    this.mount.append(this.element);
    (options.canSend ? this.input : close).focus({ preventScroll: true });
    void this.load();
  }

  /**
   * Loads the newest page of the thread, or the page before a reply.
   *
   * @param before Older replies than this id; undefined for the newest page.
   */
  async load(before?: number): Promise<void> {
    const { api, conversationUuid, i18n } = this.options;
    try {
      const page = await api.thread(conversationUuid, this.rootUuid, before === undefined ? {} : { before });
      this.paintRoot(page.root);
      this.setBroadcastable(page.canBroadcast === true);
      this.readUpTo = Math.max(this.readUpTo, page.readUpTo ?? 0);
      const height = this.body.scrollHeight;
      const top = this.body.scrollTop;
      this.merge(page.replies, before === undefined ? 'latest' : 'keep');
      if (before !== undefined) {
        // Older replies go above: what was on screen stays where it was.
        this.body.scrollTop = top + (this.body.scrollHeight - height);
      }
      this.older.hidden = !page.hasMore;
      this.markRead();
      this.showHighlight();
    } catch {
      this.status.textContent = t(i18n, 'error');
    }
  }

  /**
   * A reply arrived or changed (realtime, or this panel's own): it is shown in place and read.
   *
   * @param reply The reply (other threads' replies are ignored).
   */
  receive(reply: ChatMessage): void {
    if (reply.threadRootUuid !== this.rootUuid) {
      return;
    }
    const known = this.replies.find((item) => item.id === reply.id);
    // A copy from the realtime feed says `mine: false`: the pane keeps what it knew.
    const merged = known === undefined ? reply : { ...reply, mine: known.mine || reply.mine };
    this.merge([merged], reply.mine && known === undefined ? 'latest' : 'follow');
    this.markRead();
  }

  /**
   * The root changed (edit, reactions, count).
   *
   * @param root The root.
   */
  updateRoot(root: ChatMessage): void {
    if (root.uuid === this.rootUuid) {
      this.paintRoot(root);
    }
  }

  /**
   * 2.41: the reply or root with this id, as the pane holds it.
   *
   * @param id Message id.
   * @returns The message, or undefined.
   */
  find(id: number): ChatMessage | undefined {
    return this.root?.id === id ? this.root : this.replies.find((reply) => reply.id === id);
  }

  /**
   * 2.41: shows a short notice in the pane's status line (an action run from a line of the pane).
   *
   * @param message The notice.
   */
  notify(message: string): void {
    this.status.textContent = message;
  }

  /**
   * 2.41: whether an element is inside the pane.
   *
   * @param node The element.
   * @returns True when it is.
   */
  contains(node: Node | null): boolean {
    return node !== null && this.element.contains(node);
  }

  /** 2.41: puts the caret in the reply box (nothing while the viewer may not write). */
  focusComposer(): void {
    if (!this.composerElement.hidden) {
      this.input.focus({ preventScroll: true });
    }
  }

  /**
   * 2.41: the reply box, for Reply and Quote run from a line of the pane (null while the viewer may not write).
   *
   * @returns The text box, or null.
   */
  replyBox(): HTMLTextAreaElement | null {
    return this.composerElement.hidden ? null : this.input;
  }

  /**
   * Closes the pane.
   *
   * @param restoreFocus Whether focus goes back to what opened it (false: the caller moves it).
   */
  close(restoreFocus = true): void {
    if (!this.open) {
      return;
    }
    this.open = false;
    const active = document.activeElement;
    const focusWasInside = active === null || active === document.body || this.element.contains(active);
    this.element.remove();
    this.mount.classList.remove('has-thread-pane');
    this.options.closed?.();
    if (restoreFocus && focusWasInside) {
      const target = typeof this.options.returnTo === 'function' ? this.options.returnTo() : this.options.returnTo;
      target?.focus({ preventScroll: true });
    }
  }

  /**
   * Adds or replaces replies by id and repaints the list (a line being edited keeps its node).
   *
   * @param incoming Replies.
   * @param scroll "latest" lands on the newest, "follow" stays there when it was near it, "keep" leaves the scroll.
   */
  private merge(incoming: ChatMessage[], scroll: 'latest' | 'follow' | 'keep'): void {
    const nearBottom = this.body.scrollHeight - this.body.scrollTop - this.body.clientHeight <= NEAR_BOTTOM_PX;
    const known = new Map(this.replies.map((reply) => [reply.id, reply]));
    for (const reply of incoming) {
      known.set(reply.id, reply);
    }
    // 2.45: thread order (imported replies by their original time, a native reply after them).
    this.replies = [...known.values()].sort(timelineOrder);
    const kept = new Map<number, HTMLElement>();
    for (const row of this.log.querySelectorAll<HTMLElement>(':scope > [data-part="thread-reply"]')) {
      const replyId = Number(row.dataset.id);
      if (this.options.isEditing?.(replyId) === true) {
        kept.set(replyId, row);
      }
    }
    let previous: ChatMessage | undefined;
    this.log.replaceChildren(
      ...this.replies.map((reply) => {
        const row = kept.get(reply.id) ?? this.renderLine(reply, startsGroup(previous, reply), 'reply');
        previous = reply;
        return row;
      }),
    );
    if (scroll === 'latest' || (scroll === 'follow' && nearBottom) || (this.firstPaint && scroll !== 'keep')) {
      this.firstPaint = false;
      this.body.scrollTop = this.body.scrollHeight;
    }
  }

  /** A deep-linked reply: shown in the middle of the pane and briefly highlighted. */
  private showHighlight(): void {
    const uuid = this.highlight;
    const reply = uuid === null ? undefined : this.replies.find((item) => item.uuid === uuid);
    const row = reply === undefined ? null : this.log.querySelector<HTMLElement>(`[data-id="${reply.id}"]`);
    if (row === null) {
      return;
    }
    this.highlight = null;
    row.scrollIntoView?.({ block: 'center' });
    const line = row.querySelector<HTMLElement>('.nowo-chat-msg') ?? row;
    line.classList.add('is-highlighted');
    window.setTimeout(() => line.classList.remove('is-highlighted'), HIGHLIGHT_MS);
  }

  private paintRoot(root: ChatMessage | null): void {
    if (root === null) {
      return;
    }
    this.root = root;
    if (this.options.isEditing?.(root.id) !== true || this.rootHolder.firstElementChild === null) {
      this.rootHolder.replaceChildren(this.renderLine(root, true, 'root'));
    }
    const count = root.thread?.count ?? 0;
    (this.divider.firstElementChild as HTMLElement).textContent = t(this.options.i18n, count === 1 ? 'thread_one_reply' : 'thread_replies_count', { count });
  }

  /**
   * One line: the window's renderer when given (in an `<li>` for a reply), else the built-in compact line.
   *
   * @param message Root or reply.
   * @param groupStart Whether it starts an author group.
   * @param role Root (above the divider) or reply.
   * @returns The element.
   */
  private renderLine(message: ChatMessage, groupStart: boolean, role: 'root' | 'reply'): HTMLElement {
    const render = this.options.renderMessage;
    if (render === undefined) {
      return this.renderReply(message, role === 'root' ? 'div' : 'li');
    }
    const line = render(message, groupStart, role);
    return role === 'root' ? line : h('li', { class: 'nowo-chat-thread-panel__reply', 'data-id': message.id, 'data-part': 'thread-reply' }, line);
  }

  private renderReply(message: ChatMessage, tag: 'li' | 'div' = 'li'): HTMLElement {
    const { i18n, locale } = this.options;
    const bubble = h('div', { class: 'nowo-chat-bubble', 'data-part': 'bubble' });
    if (message.deleted) {
      bubble.classList.add('nowo-chat-bubble--deleted');
      bubble.textContent = t(i18n, message.mine ? 'deleted_message_mine' : 'deleted_message');
    } else {
      // Server-sanitised Markdown render (ChatMarkdownRenderer): escape-first, closed tag set.
      // eslint-disable-next-line no-restricted-syntax -- sanitised on the server, see ChatMarkdownRenderer
      bubble.innerHTML = message.html;
      stripReservedAttributes(bubble);
      // 2.17 (FR-017): a card's "More" menu works in the thread panel too.
      wireCardMenus(bubble);
      // 2.18 (audit ZJS-I3): and so do its `post` / `select` actions.
      const cardActions = this.options.cardActions;
      if (cardActions !== undefined) {
        wireCardRuns(bubble, this.options.conversationUuid, message.uuid, {
          cardActionOptions: (target) => cardActions.cardActionOptions(target),
          runCardAction: (target, value, key) => cardActions.runCardAction(target, value, key),
          notify: (notice) => {
            this.status.textContent = notice;
          },
          i18n,
        });
      }
    }
    const time = h('time', { datetime: message.createdAt, title: exactTimeLabel(message.createdAt, locale), text: timeLabel(message.createdAt, locale) });
    const origin = message.deleted ? null : messageOrigin(message);
    // 2.15 (audit ZFP-I2): the message's files under its text; a reply of files only shows no empty bubble.
    const files = message.deleted ? [] : (message.attachments ?? []);
    const list = files.length > 0 ? this.options.renderFiles?.(files) : undefined;
    if (list !== undefined) {
      bubble.hidden = message.html === '';
    }
    return h(
      tag,
      { class: `nowo-chat-thread-panel__reply${message.mine ? ' is-mine' : ''}`, 'data-id': message.id, 'data-part': 'thread-reply' },
      h(
        'p',
        { class: 'nowo-chat-thread-panel__author' },
        h('span', { text: message.authorName ?? '' }),
        // 2.20 (CK-MCP-ORIGIN): "via agent" next to the name.
        ...(origin === null ? [] : [' ', originBadge(origin, i18n, this.options.originLabels)]),
        ' · ',
        time,
        message.edited && !message.deleted ? ` · ${t(i18n, 'edited')}` : '',
      ),
      bubble,
      ...(list === undefined ? [] : [list]),
    );
  }

  /**
   * Whether the pane sits next to the channel (full-page chat, wide enough) rather than over it.
   *
   * @returns True when docked.
   */
  private isDocked(): boolean {
    const pane = this.element.getBoundingClientRect();
    const host = this.mount.getBoundingClientRect();
    return pane.width > 0 && pane.left > host.left + 1;
  }

  /**
   * 2.41: the divider — drag it, or focus it and use ← → (Shift: bigger steps), Home and End; the width is kept in
   * this browser (`nowo-chat-thread-pane-width`).
   *
   * @param resizer The divider.
   */
  private wireResizer(resizer: HTMLElement): void {
    const stored = ((): number => {
      try {
        return Number(window.localStorage.getItem(PANE_WIDTH_KEY) ?? '');
      } catch {
        return 0;
      }
    })();
    if (Number.isFinite(stored) && stored > 0) {
      this.mount.style.setProperty('--nowo-chat-thread-pane-width', `${Math.round(stored)}px`);
    }
    const limits = (): { min: number; max: number } => {
      const style = window.getComputedStyle(this.mount);
      const min = parseFloat(style.getPropertyValue('--nowo-chat-thread-pane-min-width')) || PANE_MIN;
      const channel = parseFloat(style.getPropertyValue('--nowo-chat-thread-pane-channel-min-width')) || CHANNEL_MIN;
      return { min, max: Math.max(min, this.mount.getBoundingClientRect().width - channel) };
    };
    const current = (): number => this.element.getBoundingClientRect().width;
    const paint = (): void => {
      const { min, max } = limits();
      resizer.setAttribute('aria-valuemin', String(Math.round(min)));
      resizer.setAttribute('aria-valuemax', String(Math.round(max)));
      resizer.setAttribute('aria-valuenow', String(Math.round(Math.min(max, Math.max(min, current())))));
    };
    const apply = (width: number): void => {
      const { min, max } = limits();
      const clamped = Math.round(Math.min(max, Math.max(min, width)));
      this.mount.style.setProperty('--nowo-chat-thread-pane-width', `${clamped}px`);
      try {
        window.localStorage.setItem(PANE_WIDTH_KEY, String(clamped));
      } catch {
        // No storage: this page only.
      }
      paint();
    };
    resizer.addEventListener('focus', paint);
    resizer.addEventListener('keydown', (event) => {
      const step = event.shiftKey ? BIG_STEP : STEP;
      // The pane is on the right: ← widens it, → narrows it.
      const next = event.key === 'ArrowLeft' ? current() + step : event.key === 'ArrowRight' ? current() - step : event.key === 'Home' ? limits().min : event.key === 'End' ? limits().max : null;
      if (next === null) {
        return;
      }
      event.preventDefault();
      apply(next);
    });
    resizer.addEventListener('pointerdown', (event) => {
      if (event.button !== 0) {
        return;
      }
      event.preventDefault();
      const startX = event.clientX;
      const startWidth = current();
      resizer.setPointerCapture?.(event.pointerId);
      resizer.classList.add('is-dragging');
      const move = (moved: PointerEvent): void => apply(startWidth + (startX - moved.clientX));
      const up = (): void => {
        resizer.classList.remove('is-dragging');
        resizer.removeEventListener('pointermove', move);
        resizer.removeEventListener('pointerup', up);
        resizer.removeEventListener('pointercancel', up);
      };
      resizer.addEventListener('pointermove', move);
      resizer.addEventListener('pointerup', up);
      resizer.addEventListener('pointercancel', up);
    });
  }

  /** 2.42 (spec 027, C3): reads the thread's `canBroadcast` again (after a refused broadcast). */
  private async refreshBroadcastable(): Promise<void> {
    try {
      const page = await this.options.api.thread(this.options.conversationUuid, this.rootUuid, {});
      this.setBroadcastable(page.canBroadcast === true);
    } catch {
      // The box stays hidden.
    }
  }

  /**
   * 2.42 (spec 027): shows or hides the "Also send to #channel" box (unticked when hidden).
   *
   * @param allowed The thread's `canBroadcast`.
   */
  private setBroadcastable(allowed: boolean): void {
    if (this.broadcastRow === null || this.broadcastBox === null) {
      return;
    }
    this.broadcastRow.hidden = !allowed;
    if (!allowed) {
      this.broadcastBox.checked = false;
    }
  }

  private markRead(): void {
    const newest = this.replies.at(-1)?.id ?? 0;
    if (newest > this.readUpTo) {
      this.readUpTo = newest;
      void this.options.api.threadRead(this.options.conversationUuid, this.rootUuid, newest).catch(() => undefined);
    }
  }

  private async submit(force = false): Promise<void> {
    const { api, conversationUuid, i18n } = this.options;
    const composer = this.options.composer;
    const body = (composer?.encode() ?? this.input.value).trim();
    const tray = composer?.tray;
    // 2.42 (Q-026-2): a reply of files only is allowed, as a send.
    if ((body === '' && tray?.hasFiles !== true) || this.sending || (body !== '' && this.send.disabled)) {
      return;
    }
    // 2.6 (audit ZCI-L4): the host may warn first; sendAnyway() sends the text as it is now.
    const clear = (): void => {
      if (composer !== undefined) {
        composer.clear();
      } else {
        this.input.value = '';
      }
    };
    if (!force && body !== '' && this.options.beforeSend?.(body, () => void this.submit(true), clear, this.input.closest('form') ?? this.input) === true) {
      return;
    }
    // 2.42: send when ready — every file clean first; a blocked or failed one is removed by the person.
    if (tray?.hasFiles === true && !tray.ready && (tray.rejected || !(await tray.waitUntilReady()))) {
      this.status.textContent = t(i18n, 'attachment.blocked');
      return;
    }
    const files = tray?.uuids ?? [];
    const broadcast = this.broadcastRow?.hidden === false && this.broadcastBox?.checked === true;
    // The same reply (text, files, flag) keeps its key: a retry after a lost answer is one reply.
    const fingerprint = JSON.stringify([body, files, broadcast]);
    if (this.key === null || this.keyText !== fingerprint) {
      this.key = newIdempotencyKey();
      this.keyText = fingerprint;
    }
    this.sending = true;
    this.send.disabled = true;
    // The copied composer keeps Send off while this is set, even as the user types on.
    const form = composer?.element ?? null;
    form?.setAttribute('aria-busy', 'true');
    this.status.textContent = '';
    try {
      const { message, root } = await api.threadReply(conversationUuid, this.rootUuid, body, this.key, { attachments: files, broadcast });
      this.key = null;
      // Audit ZPJ-1: text typed while it was sending stays in the box.
      if ((composer?.encode() ?? this.input.value).trim() === body) {
        clear();
      }
      tray?.reset();
      if (this.broadcastBox !== null) {
        this.broadcastBox.checked = false;
      }
      this.receive({ ...message, mine: true });
      this.paintRoot(root);
      this.options.rootChanged?.(root);
      this.options.replied?.({ ...message, mine: true });
    } catch (error) {
      const code = error instanceof ChatApiError ? error.code : '';
      if (code === 'broadcast_not_allowed') {
        // 2.42 (spec 027, C3): rights changed since the thread was loaded: nothing was sent; the text and files stay,
        // the box goes (a fresh look at the thread decides whether it comes back).
        this.key = null;
        this.setBroadcastable(false);
        this.status.textContent = t(i18n, 'thread_broadcast_refused');
        void this.refreshBroadcastable();
      } else if (code === 'attachment_not_ready' || code === 'attachment_invalid' || code === 'too_many_attachments' || code === 'attachments_not_allowed') {
        this.status.textContent = t(i18n, 'attachment.error');
      } else {
        this.status.textContent = t(i18n, ['too_long', 'rate_limited', 'read_only'].includes(code) ? code : 'error');
      }
    } finally {
      this.sending = false;
      form?.removeAttribute('aria-busy');
      this.send.disabled = false;
      composer?.changed();
      this.input.focus({ preventScroll: true });
    }
  }
}
