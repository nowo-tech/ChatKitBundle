import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ChatApiError, type ChatApi } from '../src/api';
import { cardText, plainText } from '../src/message-menu';
import { BEFORE_SEND, bindInsertCard, INSERT_CARD, SLOT_PAYLOAD } from '../src/slots';
import { plain, ThreadView, typedLinks, type ThreadHost } from '../src/thread';
import type { ChatConfig, ChatMessage, ConversationSlots, ConversationSummary } from '../src/types';
import { Templates } from '../src/templates';
import { templates, templatesRoot } from './support';

const i18n: Record<string, string> = { card_secret: '🔑 Shared a secret', quote_wrote: '%name% wrote:', text_copied: 'Copied', error: 'Error', card_not_allowed: 'Not allowed here', composer_actions: 'Actions', composer_cards: 'Cards', card_remove: 'Remove', card_unavailable: 'Gone', sending: 'Sending', retry: 'Retry', failed: 'Failed' };
const summary = (over: Partial<ConversationSummary> = {}): ConversationSummary => ({
  uuid: 'c1', kind: 'direct', title: 'Luis', subtitle: '', initials: 'LU', peerUuid: 'p', channelKey: null, supportStatus: null,
  canSend: true, peerOnline: false, unread: 0, lastMessageAt: null, lastMessage: null, ...over,
});
let nextId = 1;
const msg = (over: Partial<ChatMessage> = {}): ChatMessage => ({
  id: nextId++, uuid: `m${nextId}`, authorUuid: 'p', authorName: 'Luis', authorInitials: 'LU', mine: false, kind: 'text', html: '<p>hola</p>',
  createdAt: '2026-11-26T10:00:00Z', edited: false, deleted: false, moderated: false, ...over,
});
const cardHtml = '<p><span class="nowo-chat-ref nowo-chat-card nowo-chat-card--locked nowo-chat-ref--block" data-card-type="vault_item" data-card-id="v1" data-card-secret="1"><span class="nowo-chat-card__head"><span class="nowo-chat-ref__title">Prod root DB</span></span><span class="nowo-chat-card__facts" role="list"><span class="nowo-chat-card__fact">Vault Project X</span></span><span class="nowo-chat-card__actions"><a class="nowo-chat-card__action" href="/vault/v1/request" data-card-action="request_access" data-card-dialog>Request access</a><a class="nowo-chat-card__action" href="/vault/v1">Open</a></span></span></p>';
const noteHtml = '<p>see <span class="nowo-chat-ref nowo-chat-card nowo-chat-card--open" data-card-type="note" data-card-id="n1" data-card-secret="0"><span class="nowo-chat-card__head"><span class="nowo-chat-ref__title">Release notes</span></span><span class="nowo-chat-card__facts" role="list"><span class="nowo-chat-card__fact">Owner Ana</span></span></span></p>';
const cardRef = { type: 'vault_item', id: 'v1', title: 'Prod root DB', url: '', subtitle: '', badge: '', tone: 'neutral', card: { state: 'locked' as const, facts: [], actions: [] } };
const slots: ConversationSlots = {
  cardTypes: [{ key: 'vault_item', label: 'Vault item', icon: 'key', secret: true }],
  composerActions: [{ key: 'secret', label: 'One-time secret', icon: 'lock', slash: 'secret', dialogUrl: '/host/secret' }, { key: 'vault', label: 'Vault', icon: 'key', slash: null, dialogUrl: '/host/vault' }],
  menuSlots: [
    { key: 'report', label: 'Report', icon: 'key', target: 'message', cardTypes: [], ownOnly: false, dialogUrl: '/host/report' },
    { key: 'save_vault', label: 'Save to vault', icon: 'key', target: 'selection', cardTypes: [], ownOnly: false, dialogUrl: '/host/save' },
    { key: 'card_info', label: 'Card info', icon: 'key', target: 'card', cardTypes: ['vault_item'], ownOnly: false, dialogUrl: '/host/card' },
  ],
};
const menu = { order: ['reply', 'forward', 'delete'], items: { reply: true, forward: true, delete: true }, quick: [], picker: false, quoteMaxLength: 40, saveDockEntry: false };

function setup(messages: ChatMessage[] = [], slotsAnswer: Promise<ConversationSlots> = Promise.resolve(slots), withSlots = true, bare = false, menuConfig: Record<string, unknown> = menu, linkPreviews = false) {
  const api = {
    messages: vi.fn().mockResolvedValue({ messages, hasMore: false, readUpTo: null, readers: [] }),
    send: vi.fn().mockImplementation(async (_uuid: string, body: string) => msg({ mine: true, html: `<p>${body}</p>` })),
    typing: vi.fn().mockResolvedValue(undefined),
    members: vi.fn().mockResolvedValue([]),
    pins: vi.fn().mockResolvedValue({ pins: [], canPin: false }),
    slots: vi.fn().mockReturnValue(slotsAnswer),
    card: vi.fn().mockResolvedValue(cardRef),
  };
  const root = document.createElement('div');
  root.setAttribute('data-nowo-chat-config', '{}');
  document.body.append(root);
  const dialog = document.createElement('dialog');
  dialog.id = 'slot-dialog';
  root.append(dialog);
  const linkPreview = vi.fn().mockResolvedValue(null);
  const host: ThreadHost = {
    config: {
      linkPreviews, i18n, endpoints: { page: '/chat/__uuid__', forward: '/f/__uuid__/__message__', thread: '/t/__uuid__/__message__' }, userUuid: 'me', locale: 'en', maxLength: 200, editWindowSeconds: 900, reactions: [], isAgent: false,
      prefs: { sound: 'pop', buzz: true, presence: true }, menu: menuConfig,
      ...(withSlots ? { slots: { endpoint: '/s/__uuid__', card: '/c/__uuid__/__type__/__id__', dialog: 'slot-dialog', dialogRuntime: '/ui/js/nowo-ui-dialog.js' } } : {}),
    } as unknown as ChatConfig,
    api: api as unknown as ChatApi,
    templates: bare ? bareTemplates() : templates(),
    minimise: vi.fn(), close: vi.fn(), saveDraft: vi.fn(), draft: vi.fn().mockReturnValue(''),
    messagesChanged: vi.fn(), read: vi.fn(), isMobile: vi.fn().mockReturnValue(false), conversationChanged: vi.fn(),
    replaceWith: vi.fn(), linkPreview,
  };
  const view = new ThreadView(host, summary());
  root.append(view.element);
  const stop = bindInsertCard(root);
  const opened: { src: string | null; title: string | null }[] = [];
  document.addEventListener('click', (event) => {
    const target = event.target as HTMLElement;
    if (target.hasAttribute('data-nowo-ui-dialog-open')) {
      opened.push({ src: target.getAttribute('data-nowo-ui-dialog-src'), title: target.getAttribute('data-nowo-ui-dialog-title') });
    }
  });
  const input = view.element.querySelector('[data-part="input"]') as HTMLTextAreaElement;
  const submit = () => (view.element.querySelector('[data-part="composer"]') as HTMLFormElement).dispatchEvent(new Event('submit', { cancelable: true }));
  return { view, api, root, dialog, input, submit, opened, stop, linkPreview };
}

/** A host override of the window and message templates without the composer tools, field and slot model item. */
function bareTemplates(): Templates {
  const root = templatesRoot();
  for (const template of root.querySelectorAll<HTMLTemplateElement>('template')) {
    template.content.querySelectorAll('[data-part="composer-tools"], [data-part="menu-slot"][data-slot-key=""]').forEach((node) => node.remove());
    template.content.querySelectorAll('.nowo-chat-composer__field').forEach((node) => node.classList.remove('nowo-chat-composer__field'));
  }
  return new Templates(root);
}

const flush = async () => {
  for (let i = 0; i < 5; i += 1) {
    await Promise.resolve();
  }
};

describe('ThreadView cards and slots (2.6)', () => {
  beforeEach(() => {
    Element.prototype.scrollTo = vi.fn();
    Element.prototype.scrollIntoView = vi.fn();
    vi.stubGlobal('requestAnimationFrame', (cb: FrameRequestCallback) => {
      cb(0);
      return 1;
    });
  });
  afterEach(() => {
    vi.unstubAllGlobals();
    document.body.replaceChildren();
    document.head.querySelectorAll('script').forEach((script) => script.remove());
  });

  it('shows the composer actions, inserts a card from the dialog and sends it after the text', async () => {
    const ctx = setup();
    await flush();
    const buttons = [...ctx.view.element.querySelectorAll<HTMLButtonElement>('.nowo-chat-composer__action')];
    expect(buttons.map((button) => button.getAttribute('aria-label'))).toEqual(['One-time secret (/secret)', 'Vault']);
    expect(document.head.querySelector('script[data-nowo-chat-dialog-runtime]')).not.toBeNull();
    buttons[1]?.click();
    expect(ctx.opened.at(-1)).toEqual({ src: '/host/vault?conversation=c1', title: 'Vault' });
    // The host page inserts a card (it bubbles to the dock root).
    ctx.dialog.dispatchEvent(new CustomEvent(INSERT_CARD, { detail: { type: 'vault_item', id: 'v1' }, bubbles: true }));
    await flush();
    expect(ctx.view.element.querySelector('.nowo-chat-cardtray__title')?.textContent).toBe('Prod root DB');
    expect(ctx.api.card).toHaveBeenCalledWith('c1', 'vault_item', 'v1');
    // A second card, then both removed: focus goes to the other chip, then back to the text box.
    ctx.dialog.dispatchEvent(new CustomEvent(INSERT_CARD, { detail: { type: 'vault_item', id: 'v2' }, bubbles: true }));
    const removes = () => [...ctx.view.element.querySelectorAll<HTMLButtonElement>('.nowo-chat-cardtray__remove')];
    expect(removes()).toHaveLength(2);
    removes()[1]?.click();
    expect(document.activeElement).toBe(removes()[0]);
    removes()[0]?.click();
    expect(document.activeElement).toBe(ctx.input);
    ctx.dialog.dispatchEvent(new CustomEvent(INSERT_CARD, { detail: { type: 'vault_item', id: 'v1' }, bubbles: true }));
    await flush();
    const send = ctx.view.element.querySelector('[data-part="send"]') as HTMLButtonElement;
    expect(send.disabled).toBe(false);
    ctx.submit();
    await flush();
    expect(ctx.api.send).toHaveBeenCalledWith('c1', '#[…](vault_item:v1)');
    expect(ctx.view.element.querySelector('.nowo-chat-cardtray')?.hasAttribute('hidden')).toBe(true);
    ctx.stop();
  });

  it('opens an action from its slash alias, and asks the host before sending', async () => {
    const ctx = setup();
    await flush();
    ctx.input.value = '/secret';
    ctx.submit();
    await flush();
    expect(ctx.api.send).not.toHaveBeenCalled();
    expect(ctx.opened.at(-1)?.src).toBe('/host/secret?conversation=c1');
    expect(ctx.input.value).toBe('');

    let pending: { sendAnyway: () => void; text: string } | null = null;
    ctx.root.addEventListener(BEFORE_SEND, (event) => {
      pending = (event as CustomEvent).detail;
      event.preventDefault();
    });
    ctx.input.value = 'password hunter2';
    ctx.submit();
    await flush();
    expect(ctx.api.send).not.toHaveBeenCalled();
    expect(ctx.input.value).toBe('password hunter2');
    expect((pending as unknown as { text: string }).text).toBe('password hunter2');
    (pending as unknown as { sendAnyway: () => void }).sendAnyway();
    await flush();
    expect(ctx.api.send).toHaveBeenCalledWith('c1', 'password hunter2');
  });

  it('says why a card was refused and keeps working without a dialog', async () => {
    const ctx = setup();
    await flush();
    ctx.api.send.mockRejectedValueOnce(new ChatApiError(422, 'card_not_allowed'));
    ctx.input.value = 'x';
    ctx.submit();
    await flush();
    expect(ctx.view.element.textContent).toContain('Not allowed here');
    ctx.dialog.remove();
    (ctx.view.element.querySelector('.nowo-chat-composer__action') as HTMLButtonElement).click();
    expect(ctx.view.element.querySelector('[data-part="notice"]')?.textContent).toBe('Error');
    // A card inserted with no composer waiting is ignored.
    ctx.root.dispatchEvent(new CustomEvent(INSERT_CARD, { detail: { type: 'vault_item', id: 'v9' } }));
    expect(ctx.view.element.querySelectorAll('.nowo-chat-cardtray__chip')).toHaveLength(0);
  });

  it('offers the menu slots on the messages they fit, and card actions in the dialog', async () => {
    const carded = msg({ uuid: 'carded', html: cardHtml, references: [cardRef], hasCards: true });
    const own = msg({ uuid: 'own', mine: true, authorUuid: 'me' });
    const ctx = setup([carded, own]);
    await ctx.view.load();
    await flush();
    const article = (id: number) => ctx.view.element.querySelector(`[data-id="${id}"]`) as HTMLElement;
    const a = article(carded.id);
    const slot = (node: Element, key: string) => node.querySelector<HTMLElement>(`[data-part="menu-slot"][data-slot-key="${key}"]`) as HTMLElement;
    expect(slot(a, 'report').hidden).toBe(false);
    expect(slot(a, 'report').textContent).toBe('Report');
    expect(slot(a, 'card_info').hidden).toBe(false);
    expect(slot(a, 'save_vault').hidden).toBe(true);
    expect((a.querySelector('[data-part="menu-forward"]') as HTMLElement).hidden).toBe(true);
    const o = article(own.id);
    expect(slot(o, 'card_info').hidden).toBe(true);

    slot(a, 'card_info').click();
    expect(ctx.opened.at(-1)?.src).toBe('/host/card?conversation=c1&message=carded&card=vault_item%3Av1');

    // A selection inside the message shows the selection slot; its text reaches the dialog in the browser only.
    const words = a.querySelector('.nowo-chat-ref__title') as HTMLElement;
    const range = document.createRange();
    range.selectNodeContents(words);
    window.getSelection()?.removeAllRanges();
    window.getSelection()?.addRange(range);
    a.dispatchEvent(new MouseEvent('contextmenu', { bubbles: true }));
    expect(slot(a, 'save_vault').hidden).toBe(false);
    const payloads: string[] = [];
    ctx.dialog.addEventListener(SLOT_PAYLOAD, (event) => payloads.push((event as CustomEvent<{ selection: string }>).detail.selection));
    slot(a, 'save_vault').click();
    expect(payloads[0]).toBe('Prod root DB');
    expect(ctx.opened.at(-1)?.src).toBe('/host/save?conversation=c1&message=carded');
    expect(ctx.opened.at(-1)?.src).not.toContain('Prod');

    // A card action marked for the dialog opens there; the plain link stays a link.
    (a.querySelector('[data-card-dialog]') as HTMLAnchorElement).click();
    expect(ctx.opened.at(-1)).toEqual({ src: '/vault/v1/request', title: 'Request access' });
    expect(a.querySelector('[data-card-dialog]')?.getAttribute('aria-haspopup')).toBe('dialog');

    // Copy text and the editor never read a card's facts or actions; a secret card reads the generic line (audit
    // ZCI-M2 / ZCI-L2), another card `#Title`; a card that does not say it is no secret is one.
    expect(plainText(a.querySelector('[data-part="bubble"]') as HTMLElement, 'SECRET')).toBe('SECRET');
    expect(plain(cardHtml)).toBe('🔑');
    expect(plain(cardHtml.replace(' data-card-secret="1"', ''), false, 'SECRET')).toBe('SECRET');
    expect(plain(noteHtml)).toBe('see #Release notes');
    expect(plain(`<p>text</p>${cardHtml}`, true)).toBe('text');

    // Without a dialog element, a slot says so.
    ctx.dialog.remove();
    slot(a, 'report').click();
    expect(ctx.view.element.querySelector('[data-part="notice"]')?.textContent).toBe('Error');
  });

  it('never copies a secret card into a reply, a quote, the clipboard or a preview (audit ZCI-M2 / ZCI-L2)', async () => {
    const writeText = vi.fn().mockResolvedValue(undefined);
    vi.stubGlobal('navigator', { clipboard: { writeText } });
    const carded = msg({ uuid: 'carded', html: `<p>look</p>${cardHtml}${noteHtml}`, references: [cardRef], hasCards: true });
    const full = { ...menu, order: ['reply', 'quote', 'copy_text'], items: { reply: true, quote: true, copy_text: true }, quoteMaxLength: 1000 };
    const ctx = setup([carded], Promise.resolve(slots), true, false, full);
    await ctx.view.load();
    await flush();
    const article = ctx.view.element.querySelector(`[data-id="${carded.id}"]`) as HTMLElement;
    const leaks = ['Prod root DB', 'Project X', 'Request access', 'Open', 'Owner Ana'];
    const clean = (text: string): void => {
      for (const leak of leaks) {
        expect(text).not.toContain(leak);
      }
    };
    (article.querySelector('[data-part="menu-reply"]') as HTMLElement).click();
    expect(ctx.input.value).toContain('🔑 Shared a secret');
    expect(ctx.input.value).toContain('#Release notes');
    clean(ctx.input.value);
    ctx.input.value = '';
    (article.querySelector('[data-part="menu-quote"]') as HTMLElement).click();
    expect(ctx.input.value).toContain('🔑 Shared a secret');
    clean(ctx.input.value);
    (article.querySelector('[data-part="menu-copy-text"]') as HTMLElement).click();
    await vi.waitFor(() => expect(writeText).toHaveBeenCalled());
    const copied = String(writeText.mock.calls[0]?.[0]);
    expect(copied).toContain('🔑 Shared a secret');
    clean(copied);
    // Previews, the pins bar and the live region read the generic line too.
    expect(plain(carded.html, false, i18n.card_secret)).toBe('look 🔑 Shared a secret see #Release notes');
  });

  it('asks for previews of typed links only, not of card actions, references or link cards (CK-CARD-PREVIEWS)', async () => {
    const only = msg({ html: cardHtml, references: [cardRef], hasCards: true });
    const typed = msg({
      html: `${cardHtml}<p><a class="nowo-chat-ref" href="/t/1"><span class="nowo-chat-ref__title">Deploy</span></a> <a href="mailto:a@example.test">a@example.test</a> <a class="nowo-chat-linkcard" href="https://card.example/">x</a>`
        + ' <a href="https://a.example/1">1</a> <a href="https://a.example/2">2</a> <a href="https://a.example/1">1</a> <a href="https://a.example/3">3</a> <a href="https://a.example/4">4</a></p>',
      references: [cardRef], hasCards: true,
    });
    const ctx = setup([only, typed], undefined, undefined, undefined, undefined, true);
    ctx.linkPreview.mockResolvedValue({ title: 'Shown', subtitle: '', badge: '' });
    await ctx.view.load();
    await flush();
    expect(ctx.linkPreview.mock.calls.map((call) => call[0])).toEqual(['https://a.example/1', 'https://a.example/2', 'https://a.example/3']);
    const holder = (id: number) => ctx.view.element.querySelector(`[data-id="${id}"] [data-part="previews"]`) as HTMLElement;
    expect(holder(only.id).hidden).toBe(true);
    expect(holder(only.id).childElementCount).toBe(0);
    expect(holder(typed.id).querySelectorAll('.nowo-chat-preview')).toHaveLength(3);
    const empty = document.createElement('div');
    empty.innerHTML = '<a href="">x</a><a>y</a>';
    expect(typedLinks(empty)).toEqual([]);
  });

  it('reads the generic line of a secret card type, as text and never its title (CK-CARD-PREVIEWS)', () => {
    const lined = (line: string, secret = '1'): string => cardHtml.replace('data-card-secret="1"', `data-card-secret="${secret}" data-card-line="${line}"`);
    const bubble = (html: string): HTMLElement => {
      const element = document.createElement('div');
      element.innerHTML = html;
      return element;
    };
    const both = `<p>look</p>${lined('🚨 Issue alert')}`;
    expect(plain(both, false, i18n.card_secret)).toBe('look 🚨 Issue alert');
    expect(plainText(bubble(both), i18n.card_secret)).toBe('look\n🚨 Issue alert');
    expect(plain(both, true)).toBe('look');
    // Markup stays text, line breaks collapse, and an empty line falls back to the secret line.
    expect(plain(lined('&lt;b&gt;Issue&lt;/b&gt;\n alert'), false, i18n.card_secret)).toBe('<b>Issue</b> alert');
    expect(cardText(bubble(lined(' \n ')).querySelector('.nowo-chat-card') as Element, i18n.card_secret)).toBe('🔑 Shared a secret');
    // A card that is not a secret keeps its title.
    expect(plain(lined('🚨 Issue alert', '0'), false, i18n.card_secret)).toBe('#Prod root DB');
  });

  it('puts a card line that holds markup in a reply and a quote as inline code (audit ZOC-L2)', async () => {
    const writeText = vi.fn().mockResolvedValue(undefined);
    vi.stubGlobal('navigator', { clipboard: { writeText } });
    const full = { ...menu, order: ['reply', 'quote', 'copy_text'], items: { reply: true, quote: true, copy_text: true }, quoteMaxLength: 60 };
    const quoted = async (line: string, around = '<p>*look*</p>', secret = '1'): Promise<{ reply: string; quote: string; copy: string }> => {
      const html = `${around}${cardHtml.replace('data-card-secret="1"', `data-card-secret="${secret}" data-card-line="${line}"`)}`;
      const message = msg({ html, authorName: 'Bot', references: [cardRef], hasCards: true });
      const ctx = setup([message], Promise.resolve(slots), true, false, full);
      await ctx.view.load();
      await flush();
      const article = ctx.view.element.querySelector(`[data-id="${message.id}"]`) as HTMLElement;
      const click = (item: string): string => {
        ctx.input.value = '';
        (article.querySelector(`[data-part="menu-${item}"]`) as HTMLElement).click();
        return ctx.input.value;
      };
      writeText.mockClear();
      const [reply, quote] = [click('reply'), click('quote')];
      click('copy-text');
      await vi.waitFor(() => expect(writeText).toHaveBeenCalled());
      return { reply, quote, copy: String(writeText.mock.calls[0]?.[0]) };
    };
    const line = '*bold* [link](https://example.org)';
    // The line is code; the message's own text, and the copied text, stay as they were.
    const texts = await quoted(line);
    expect(texts.reply).toBe(`> Bot: *look* \`${line}\`\n\n`);
    expect(texts.quote.endsWith(`> *look*\n> \`${line}\`\n\n`)).toBe(true);
    expect(texts.copy).toBe(`*look*\n${line}`);
    // Ordinary lines are not touched, nor is the title of a card that is not a secret.
    for (const ordinary of ['🚨 Issue alert', 'snake_case (3) #4 - done!']) {
      expect((await quoted(ordinary)).reply).toBe(`> Bot: *look* ${ordinary}\n\n`);
    }
    expect((await quoted(line, '', '0')).reply).toBe('> Bot: #Prod root DB\n\n');
    // Every form the message renderer reads; a backtick cannot be inside code.
    for (const markup of ['_x_', '~~x~~', 'https://a.example', 'www.a.example', 'a@a.example', '@[Ana](u1)', '#[x](task:1)', '!link[x](https://a.example)']) {
      expect((await quoted(markup, '')).reply).toBe(`> Bot: \`${markup}\`\n\n`);
    }
    expect((await quoted('run `x` now', '')).reply).toBe("> Bot: `run 'x' now`\n\n");
    // Cut in the middle of the line: the code is closed after the ellipsis.
    const cut = (await quoted(line, `<p>${'a'.repeat(45)}</p>`)).quote;
    expect(cut.endsWith('> `*bold* [link…`\n\n')).toBe(true);
    expect((await quoted(line, `<p>${'a'.repeat(190)}</p>`)).reply.endsWith('a `*bold*…`\n\n')).toBe(true);
    expect(`${cut}${texts.reply}${texts.quote}`).not.toMatch(/[\uE000\uE001]/);
    // Audit ZOC-v-I1: the mark characters in a title, an image, an address or the line itself garble nothing.
    const icon = '\uE000';
    const end = '\uE001';
    const title = `<p><span class="nowo-chat-ref"><span class="nowo-chat-ref__title">${icon}Deploy</span></span> <img alt="${end}pic"> <a href="https://a.example/${icon}">x${end}</a></p>`;
    const garbled = await quoted(`${icon}*a*${end} _b_`, title);
    expect(garbled.reply).toBe('> Bot: Deploy pic x (https://a.example/) `*a* _b_`\n\n');
    expect(garbled.quote.endsWith('> Deploy pic x (https://a.example/)\n> `*a* _b_`\n\n')).toBe(true);
    // Copy text has no marks, so it keeps the characters as shown.
    expect(garbled.copy).toContain(`${icon}Deploy`);
    expect(garbled.copy.endsWith(`${icon}*a*${end} _b_`)).toBe(true);
  });

  it('asks the host before a thread reply and an edit (audit ZCI-L4)', async () => {
    const own = msg({ uuid: 'own', mine: true, authorUuid: 'me', html: '<p>old</p>' });
    const full = { ...menu, order: ['thread', 'edit'], items: { thread: true, edit: true }, threads: true };
    const ctx = setup([own], Promise.resolve(slots), true, false, full);
    const edit = vi.fn().mockResolvedValue({ ...own, html: '<p>new</p>', edited: true });
    Object.assign(ctx.api, { edit });
    await ctx.view.load();
    await flush();
    const seen: { kind: string; text: string; sendAnyway: () => void }[] = [];
    ctx.root.addEventListener(BEFORE_SEND, (event) => {
      seen.push((event as CustomEvent).detail);
      event.preventDefault();
    });
    const article = ctx.view.element.querySelector(`[data-id="${own.id}"]`) as HTMLElement;
    (article.querySelector('[data-part="menu-edit"]') as HTMLElement).click();
    const editor = ctx.view.element.querySelector('form [data-part="input"]') as HTMLTextAreaElement;
    editor.value = 'password hunter2';
    editor.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
    await flush();
    expect(edit).not.toHaveBeenCalled();
    expect(seen.map((detail) => [detail.kind, detail.text])).toEqual([['edit', 'password hunter2']]);
    seen[0]?.sendAnyway();
    await flush();
    expect(edit).toHaveBeenCalledWith('c1', 'own', 'password hunter2');

    const threadReply = vi.fn().mockResolvedValue({ message: msg({ uuid: 'r1', threadRootUuid: 'own' }), root: { ...own, thread: { count: 1, lastReplyAt: null } } });
    Object.assign(ctx.api, { threadReply, thread: vi.fn().mockResolvedValue({ root: own, replies: [], hasMore: false, replyCount: 0, readUpTo: null, following: true }), threadRead: vi.fn().mockResolvedValue(undefined) });
    const current = ctx.view.element.querySelector(`[data-id="${own.id}"]`) as HTMLElement;
    (current.querySelector('[data-part="menu-thread"]') as HTMLElement).click();
    await vi.waitFor(() => expect(document.querySelector('[data-part="thread-input"]')).not.toBeNull());
    const replyBox = document.querySelector('[data-part="thread-input"]') as HTMLTextAreaElement;
    replyBox.value = 'token abc';
    // 2.41: the pane's composer is the channel's: Send follows the typed text.
    replyBox.dispatchEvent(new Event('input'));
    (document.querySelector('[data-part="thread-send"]') as HTMLButtonElement).click();
    await flush();
    expect(threadReply).not.toHaveBeenCalled();
    expect(seen.map((detail) => [detail.kind, detail.text])).toEqual([['edit', 'password hunter2'], ['thread', 'token abc']]);
    seen[1]?.sendAnyway();
    await vi.waitFor(() => expect(threadReply).toHaveBeenCalledWith('c1', 'own', 'token abc', expect.any(String), { attachments: [], broadcast: false }));
  });

  it('fits host templates without the composer tools or the slot model item', async () => {
    const ctx = setup([msg()], Promise.resolve(slots), true, true);
    await ctx.view.load();
    await flush();
    const composer = ctx.view.element.querySelector('[data-part="composer"]') as HTMLElement;
    expect(composer.firstElementChild?.getAttribute('data-part')).toBe('composer-actions');
    expect(composer.querySelector('.nowo-chat-cardtray')).not.toBeNull();
    expect(ctx.view.element.querySelectorAll('[data-part="menu-slot"]')).toHaveLength(1);
  });

  it('stays as before without slots, or when they cannot be loaded', async () => {
    const off = setup([msg({ html: cardHtml })], Promise.resolve(slots), false);
    await off.view.load();
    expect(off.api.slots).not.toHaveBeenCalled();
    expect(off.view.element.querySelector('.nowo-chat-cardtray')).toBeNull();
    (off.view.element.querySelector('[data-card-dialog]') as HTMLAnchorElement).dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
    document.body.replaceChildren();
    const failing = setup([], Promise.reject(new Error('down')));
    await flush();
    expect(failing.view.element.querySelector('.nowo-chat-composer__action')).toBeNull();
    const empty = setup([], Promise.resolve({ cardTypes: [], composerActions: [], menuSlots: [] }));
    await flush();
    expect(empty.view.element.querySelector('[data-part="composer-actions"]')).toBeNull();
  });
});

