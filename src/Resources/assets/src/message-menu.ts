/**
 * 1.33: the "More actions" menu of a message (UiKit kebab: Reply, Edit, Copy link, Pin / Unpin, Delete) and its
 * context menu (UiKit 2.54 `context-menu` runtime: right-click, Shift+F10, the ContextMenu key, long press). The kebab
 * is the only item list: the context menu mirrors it and forwards each click to it, so it can show and run nothing the
 * kebab does not. Every action is checked again by the server.
 */
import { sameOriginPath } from './sidebar';

/** UiKit's context-menu / card attributes: never in a message body (UiKit 2.54 SECURITY). */
const RESERVED = /^data-nowo-ui-(?:context-menu|card$)/i;

/** Longest excerpt of a quoted message (characters). */
export const QUOTE_MAX = 200;

/** Symbol UiKit's context-menu runtime sets once it has bound its listeners (one copy per page). */
const BOUND_KEY = Symbol.for('nowo-ui.context-menu.bound');

/** URL of UiKit's context-menu runtime the dock loaded itself (one per page, whatever the docks). */
let runtimeRequested: string | null = null;

/** What the viewer may do with a message (the server decides again on each endpoint). */
export interface MessageMenuRules {
  /** Not deleted and a plain text message (no system, pin, buzz or bot line). */
  usable: boolean;
  /** The viewer wrote it. */
  mine: boolean;
  /** Still within the edit / delete window (15 minutes). */
  inWindow: boolean;
  /** The viewer may write in the conversation. */
  canSend: boolean;
  /** The viewer may pin in the conversation. */
  canPin: boolean;
  /** The message is pinned (the item says "Unpin"). */
  pinned: boolean;
  /** The server gives message links (`endpoints.messageLink`). */
  canLink: boolean;
  /** 1.35: the items the configuration offers (`menu.items`; absent: none of the 1.35 items). */
  offered?: Record<string, boolean>;
  /** 1.35: the viewer may react (quick reactions row). */
  canReact?: boolean;
  /** 1.35: the message is in the viewer's Saved list (the item says "Remove from saved"). */
  saved?: boolean;
  /** 1.36: the message is a thread reply (no Pin, no "Reply in thread" from the main timeline). */
  reply?: boolean;
  /** 2.45 (C6, C7): an imported history row: never edited, never "Mark unread from here". */
  history?: boolean;
}

/** The items of the menu, by `data-part`. */
export type MessageMenuItem = 'reply' | 'edit' | 'copy-link' | 'pin' | 'delete' | 'quote' | 'copy-text' | 'save' | 'mark-unread' | 'info' | 'thread' | 'forward';

/**
 * Which items the viewer sees: Reply to whoever may write; Edit for the author within the window (who may still
 * write); Copy link for any shown message; Pin / Unpin to who may pin; Delete for the author within the window.
 *
 * @param rules What the viewer may do with the message.
 * @returns Whether each item is shown.
 */
export function visibleItems(rules: MessageMenuRules): Record<MessageMenuItem, boolean> {
  const own = rules.usable && rules.mine && rules.inWindow;
  const offered = (name: string): boolean => rules.usable && rules.offered?.[name] === true;
  return {
    reply: rules.usable && rules.canSend,
    edit: own && rules.canSend && rules.history !== true,
    'copy-link': rules.usable && rules.canLink,
    pin: rules.usable && rules.canPin && rules.reply !== true,
    delete: own,
    // 1.35: Quote needs the composer; Mark unread is never offered on one's own message; Info (the server decides
    // again whose messages) only on one's own unless the server says otherwise when asked.
    quote: offered('quote') && rules.canSend,
    'copy-text': offered('copy_text'),
    save: offered('save'),
    'mark-unread': offered('mark_unread') && !rules.mine && rules.history !== true,
    info: offered('info'),
    // 1.36: a thread under a message of the main timeline, for whoever may write; Forward for whoever reads it.
    thread: offered('thread') && rules.canSend && rules.reply !== true,
    forward: offered('forward'),
  };
}

/** 2.6: what the copy paths show for a secret card when no translation is given. */
export const SECRET_CARD_FALLBACK = '🔑';

/**
 * 2.6 (audit ZCI-M2): the only text a rendered typed card gives to Reply, Quote, Copy text and the previews: the generic
 * secret line for a secret card (`data-card-secret="1"`, or any card that does not say it is not one), `#Title` for
 * another card. Never its facts, badge or action labels. 2.29: a secret type may bring its own generic line
 * (`data-card-line`, written by the server in the reader's language); the title is never a fallback for it.
 *
 * @param card The rendered card (`.nowo-chat-card`).
 * @param secretLine The translated generic line (`card_secret`).
 * @returns The text.
 */
export function cardText(card: Element, secretLine: string = SECRET_CARD_FALLBACK): string {
  if (card.getAttribute('data-card-secret') !== '0') {
    const own = (card.getAttribute('data-card-line') ?? '').replace(/\s+/g, ' ').trim();
    return own !== '' ? own : secretLine;
  }
  return `#${card.querySelector('.nowo-chat-ref__title')?.textContent ?? ''}`;
}

/** 2.29 (audit ZOC-L2): start and end of a card line in a text to quote: private-use characters; plainText() removes any other. */
const LINE_START = '\uE000';
const LINE_END = '\uE001';

/** What a message would read as Markdown or as a link: markers (not the `_` of `snake_case`), link tokens, bare addresses. */
const MARKUP = /[*~`]|(?<!\w)_|_(?!\w)|\]\(|https?:\/\/|\bwww\.|[\w.+-]@[\w-]/i;

/**
 * 2.29 (audit ZOC-L2): the marked card lines of a quoted text as message text that reads literally. Messages have no
 * backslash escape, so a line with markup becomes inline code (its own backticks, which would end it, as `'`); any other
 * line stays as it is. Done after the text is cut, so a line cut in the middle (no end mark) is closed too.
 *
 * @param text Text to quote ({@link plainText} with `marked`), already cut.
 * @returns The Markdown.
 */
function literalLines(text: string): string {
  return text.replace(/\uE000([^\uE001]*)\uE001?/g, (_, line: string) => (MARKUP.test(line) ? `\`${line.replace(/`/g, "'")}\`` : line));
}

/** 1.35: blocks whose text starts a new line in the copied text. */
const BLOCKS = new Set(['P', 'DIV', 'LI', 'BLOCKQUOTE', 'PRE', 'UL', 'OL', 'H1', 'H2', 'H3', 'H4', 'H5', 'H6', 'TABLE', 'TR']);

/**
 * 1.35 "Copy text": the plain text the viewer sees in a rendered bubble — mentions as their names and references as
 * their titles (or the neutral placeholder), as shown; list items start with "- ", quote lines with "> ", a link whose
 * text is not its address is "text (address)", an image is its alt text; spaces inside a line are collapsed.
 *
 * @param root The rendered bubble.
 * @param secretLine 2.6: the translated generic line of a secret card (audit ZCI-M2).
 * @param marked 2.29: mark the lines of secret cards for {@link quoteOf} and {@link quoteBlock}, which keep them literal.
 * @returns The text.
 */
export function plainText(root: Element, secretLine: string = SECRET_CARD_FALLBACK, marked = false): string {
  const lines: string[] = [];
  let line = '';
  const flush = (): void => {
    lines.push(line.replace(/[ \t]+/g, ' ').trim());
    line = '';
  };
  // Audit ZOC-v-I1: a reference title or the host's line may hold the mark characters (an icon font).
  const unmarked = (text: string | null): string => (marked ? (text ?? '').replace(/[\uE000\uE001]/g, '') : text ?? '');
  const walk = (node: Node, quote: number): void => {
    if (node.nodeType === Node.TEXT_NODE) {
      line += unmarked(node.textContent);
      return;
    }
    if (!(node instanceof Element) || node.matches('[hidden], [aria-hidden="true"], script, style, template')) {
      return;
    }
    if (node.tagName === 'BR') {
      flush();
      line = '> '.repeat(quote);
      return;
    }
    if (node.tagName === 'IMG') {
      line += unmarked(node.getAttribute('alt'));
      return;
    }
    // 2.6 (audit ZCI-M2): a typed card reads as the generic secret line, or `#Title` (never its facts or actions).
    if (node.classList.contains('nowo-chat-card')) {
      const text = unmarked(cardText(node, secretLine));
      line += marked && node.getAttribute('data-card-secret') !== '0' ? `${LINE_START}${text}${LINE_END}` : text;
      return;
    }
    const block = BLOCKS.has(node.tagName);
    const depth = node.tagName === 'BLOCKQUOTE' ? quote + 1 : quote;
    if (block && line.trim() !== '') {
      flush();
    }
    if (block && !['UL', 'OL', 'TABLE', 'TR', 'BLOCKQUOTE'].includes(node.tagName)) {
      line = '> '.repeat(depth) + (node.tagName === 'LI' ? '- ' : '');
    }
    const before = line.length;
    node.childNodes.forEach((child) => walk(child, depth));
    if (node.tagName === 'A') {
      const href = unmarked(node.getAttribute('href'));
      const shown = line.slice(before).trim();
      if (/^(?:https?:|mailto:)/i.test(href) && shown !== href && shown !== href.replace(/^mailto:/i, '')) {
        line += ` (${href})`;
      }
    }
    if (block) {
      flush();
    }
  };
  root.childNodes.forEach((child) => walk(child, 0));
  flush();
  // Lines that only kept their quote / list prefix, and empty lines between blocks, are left out.
  return lines
    .filter((text) => /[^>\s-]/.test(text))
    .join('\n');
}

/**
 * 1.35 "Quote": the message as a Markdown quote block for the composer — `> **Name** wrote:` and every line of its
 * plain text (mentions are names, not tokens: quoting never notifies anyone), at most `max` characters.
 *
 * @param author Name of the author.
 * @param text Plain text of the message ({@link plainText}).
 * @param wrote The translated "%name% wrote:" pattern.
 * @param max Longest quoted text (characters).
 * @returns The quote and an empty line after it, or '' when there is no text.
 */
export function quoteBlock(author: string, text: string, wrote: string, max: number): string {
  const trimmed = text.trim();
  if (trimmed === '') {
    return '';
  }
  const cut = trimmed.length > max ? `${trimmed.slice(0, max - 1).trimEnd()}…` : trimmed;
  const name = author.replace(/\s+/g, ' ').trim().replace(/[*_`\\]/g, '\\$&');
  const head = name === '' ? '' : `> ${wrote.replace('%name%', `**${name}**`)}\n`;
  return `${head}${literalLines(cut).split('\n').map((row) => `> ${row}`.trimEnd()).join('\n')}\n\n`;
}

/**
 * 1.35: hides the separators of a kebab menu that no longer separate two visible items (a group whose items are all
 * hidden), so the kebab never shows two separators in a row, nor one at an end.
 *
 * @param menu The kebab panel.
 */
export function tidySeparators(menu: Element): void {
  let pending: HTMLElement | null = null;
  let seen = false;
  for (const child of [...menu.children] as HTMLElement[]) {
    if (child.matches('[data-part="menu-separator"]')) {
      child.hidden = true;
      if (seen && pending === null) {
        pending = child;
      }
      continue;
    }
    if (!child.hidden) {
      if (pending !== null) {
        pending.hidden = false;
        pending = null;
      }
      seen = true;
    }
  }
}

/**
 * Removes UiKit's context-menu / card attributes from every element of a rendered message body (the server strips them
 * already; this keeps a stale cache or a host's own HTML from opening another element's kebab items).
 *
 * @param root The message bubble.
 */
export function stripReservedAttributes(root: Element): void {
  for (const element of [root, ...root.querySelectorAll('*')]) {
    for (const name of element.getAttributeNames()) {
      if (RESERVED.test(name)) {
        element.removeAttribute(name);
      }
    }
  }
}

/**
 * The Markdown quote a reply starts with: `> Name: excerpt` (whitespace collapsed, at most QUOTE_MAX characters).
 *
 * @param author Name of the author of the quoted message.
 * @param text Plain text of the quoted message.
 * @returns The quote line and an empty line after it, or '' when there is no text.
 */
export function quoteOf(author: string, text: string): string {
  const flat = text.replace(/\s+/g, ' ').trim();
  if (flat === '') {
    return '';
  }
  const excerpt = flat.length > QUOTE_MAX ? `${flat.slice(0, QUOTE_MAX - 1).trimEnd()}…` : flat;
  const name = author.replace(/\s+/g, ' ').trim();
  return `> ${name === '' ? '' : `${name}: `}${literalLines(excerpt)}\n\n`;
}

/**
 * `web_ui.message_context_menu: true`: loads UiKit's context-menu runtime (js/nowo-ui-context-menu.js) once. Nothing
 * happens when it already runs (its own bound symbol), when the page has a `<script>` for it (the host's, maybe not run
 * yet), when this page asked for it already, or for a URL of another origin. The script takes the CSP nonce of the
 * page's own scripts.
 *
 * @param url Address of js/nowo-ui-context-menu.js (UiKit's asset package).
 * @returns True when a script element was added.
 */
export function loadContextMenuRuntime(url: string): boolean {
  const bound = (window as unknown as Record<symbol, unknown>)[BOUND_KEY] === true;
  const present = [...document.querySelectorAll<HTMLScriptElement>('script[src]')].some((script) => /(?:^|\/)nowo-ui-context-menu\.js(?:[?#]|$)/.test(script.getAttribute('src') ?? ''));
  if (bound || present || runtimeRequested !== null || sameOriginPath(url) === null) {
    return false;
  }
  runtimeRequested = url;
  const script = document.createElement('script');
  script.src = url;
  script.defer = true;
  script.dataset.nowoChatContextMenuRuntime = '';
  const nonce = document.querySelector<HTMLScriptElement>('script[nonce]')?.nonce ?? '';
  if (nonce !== '') {
    script.nonce = nonce;
  }
  document.head.append(script);
  return true;
}

/** Test hook: forgets that the context-menu runtime was requested. */
export function resetContextMenuRuntime(): void {
  runtimeRequested = null;
}

/**
 * `?message=<uuid>` of the address (a copied message link), dropped from the address once read.
 *
 * @returns The message uuid, or null.
 */
export function takeMessageFromUrl(): string | null {
  const url = new URL(window.location.href);
  const uuid = url.searchParams.get('message');
  if (uuid === null) {
    return null;
  }
  url.searchParams.delete('message');
  window.history.replaceState(window.history.state, '', url.toString());
  return /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/.test(uuid) ? uuid : null;
}
