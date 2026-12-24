import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { ChatApi } from '../src/api';
import { ThreadView, type ThreadHost } from '../src/thread';
import type { ChatConfig, ChatMessage, ConversationSummary } from '../src/types';
import { templates } from './support';

/** 2.41 (spec 026): the thread pane as a conversation window opens it — its lines, its composer, deep links. */
const i18n: Record<string, string> = {
  error: 'Error', send: 'Send', emoji: 'Emoji', emoji_smileys: 'Smileys', edited: 'edited', you: 'You', loading: 'Loading', today: 'Today',
  thread_title: 'Thread', thread_in: 'Thread in %name%', thread_reply_label: 'Reply in thread', thread_reply_placeholder: 'Reply…', thread_one_reply: '1 reply', thread_replies_count: '%count% replies',
  composer_hint_ctrl: 'Ctrl+Enter to send', link_copied: 'Link copied', quote_wrote: '%name% wrote:', pinned_gone: 'Gone',
};
const now = new Date('2026-10-15T10:01:00Z');
const summary = (over: Partial<ConversationSummary> = {}): ConversationSummary => ({
  uuid: 'c1', kind: 'channel', title: 'general', subtitle: '', initials: 'G', peerUuid: null, channelKey: 'general', supportStatus: null,
  canSend: true, peerOnline: false, unread: 0, lastMessageAt: null, lastMessage: null, ...over,
});
let nextId = 100;
const msg = (over: Partial<ChatMessage> = {}): ChatMessage => ({
  id: nextId++, uuid: `m${nextId}`, authorUuid: 'p', authorName: 'Luis', authorInitials: 'LU', mine: false, kind: 'text', html: '<p>hola</p>',
  createdAt: '2026-10-15T10:00:00Z', edited: false, deleted: false, moderated: false, ...over,
});
const menu = { items: { quote: true, copy_text: true, save: false, mark_unread: true, info: false, thread: true, forward: false }, quick: [], picker: false, quoteMaxLength: 200, saveDockEntry: false, forwardMaxTargets: 3, editHistory: false };

function setup(root: ChatMessage, replies: ChatMessage[], configOver: Partial<ChatConfig> = {}, over: Partial<ConversationSummary> = {}) {
  const api = {
    messages: vi.fn().mockResolvedValue({ messages: [root], hasMore: false, readUpTo: null, readers: [] }),
    pins: vi.fn().mockResolvedValue({ pins: [], canPin: true }),
    members: vi.fn().mockResolvedValue([]),
    typing: vi.fn().mockResolvedValue(undefined),
    thread: vi.fn().mockResolvedValue({ root, replies, hasMore: false, replyCount: replies.length, readUpTo: null, following: true }),
    threadRead: vi.fn().mockResolvedValue(undefined),
    threadReply: vi.fn().mockResolvedValue({ message: msg({ threadRootUuid: root.uuid, mine: true, authorUuid: 'me' }), root: { ...root, thread: { count: replies.length + 1, lastReplyAt: null } } }),
    react: vi.fn().mockResolvedValue({ '👍': ['me'] }),
    messageLink: vi.fn().mockResolvedValue('https://x/l'),
    message: vi.fn(),
  };
  const host: ThreadHost = {
    config: {
      i18n, endpoints: { page: '/chat/__uuid__', thread: '/t', messageLink: '/l', unread: '/u' }, userUuid: 'me', locale: 'en', maxLength: 300, editWindowSeconds: 900, reactions: ['👍'], isAgent: false,
      prefs: { sound: 'pop', buzz: true, presence: true }, menu, ...configOver,
    } as unknown as ChatConfig,
    api: api as unknown as ChatApi,
    templates: templates(),
    minimise: vi.fn(), close: vi.fn(), saveDraft: vi.fn(), draft: vi.fn().mockReturnValue(''),
    messagesChanged: vi.fn(), read: vi.fn(), isMobile: vi.fn().mockReturnValue(false), conversationChanged: vi.fn(),
    replaceWith: vi.fn(), linkPreview: vi.fn().mockResolvedValue(null),
  };
  const view = new ThreadView(host, summary(over));
  document.body.append(view.element);
  return { view, host, api };
}

async function openPane(ctx: ReturnType<typeof setup>, root: ChatMessage): Promise<HTMLElement> {
  await ctx.view.load();
  const line = ctx.view.element.querySelector<HTMLElement>(`[data-part="log"] [data-id="${root.id}"]`) as HTMLElement;
  (line.querySelector('[data-part="thread-summary"]') ?? line.querySelector('[data-part="menu-thread"]') as HTMLElement).dispatchEvent(new MouseEvent('click', { bubbles: true }));
  await vi.waitFor(() => expect(ctx.api.thread).toHaveBeenCalled());
  await vi.waitFor(() => expect(ctx.view.element.querySelector('[data-part="thread-panel"]')).not.toBeNull());
  return ctx.view.element.querySelector('[data-part="thread-panel"]') as HTMLElement;
}

describe('thread pane in a conversation window (2.41)', () => {
  beforeEach(() => {
    vi.useFakeTimers({ toFake: ['Date', 'setTimeout', 'clearTimeout'] });
    vi.setSystemTime(now);
    Element.prototype.scrollTo = vi.fn();
    Element.prototype.scrollIntoView = vi.fn();
  });
  afterEach(() => {
    vi.useRealTimers();
    document.body.replaceChildren();
    window.localStorage.clear();
  });

  it('draws the root in full and the replies as channel lines, grouped, with their actions and menus', async () => {
    const root = msg({ mine: true, authorUuid: 'me', authorName: 'Me', thread: { count: 3, lastReplyAt: null } });
    const replies = [msg({ threadRootUuid: root.uuid }), msg({ threadRootUuid: root.uuid }), msg({ threadRootUuid: root.uuid, mine: true, authorUuid: 'me' })];
    const ctx = setup(root, replies);
    const pane = await openPane(ctx, root);
    expect(pane.getAttribute('aria-label')).toBe('Thread in #general');
    expect(pane.querySelector('[data-part="thread-channel"]')?.textContent).toBe('#general');
    await vi.waitFor(() => expect(pane.querySelectorAll('[data-part="thread-reply"] .nowo-chat-msg')).toHaveLength(3));
    const rootLine = pane.querySelector('[data-part="thread-root"] .nowo-chat-msg') as HTMLElement;
    // The root: avatar and name even for one's own message, no "N replies" button.
    expect(rootLine.classList.contains('nowo-chat-msg--thread-root')).toBe(true);
    expect(rootLine.querySelector('.nowo-chat-avatar')).not.toBeNull();
    expect((rootLine.querySelector('[data-part="author"]') as HTMLElement).hidden).toBe(false);
    expect(rootLine.querySelector('[data-part="thread-summary"]')).toBeNull();
    expect((rootLine.querySelector('[data-part="menu-thread"]') as HTMLElement).hidden).toBe(true);
    expect((rootLine.querySelector('[data-part="menu-pin"]') as HTMLElement | null)?.hidden ?? true).toBe(true);
    expect(pane.querySelector('[data-part="thread-count"]')?.textContent).toBe('3 replies');
    const lines = [...pane.querySelectorAll<HTMLElement>('[data-part="thread-reply"] .nowo-chat-msg')];
    expect(lines.map((line) => line.classList.contains('nowo-chat-msg--group-start'))).toEqual([true, false, true]);
    expect(lines[0]?.dataset.threadRole).toBe('reply');
    // Others' replies keep Mark unread out of the pane (the channel's marker), and the reply menu has no thread item.
    expect((lines[0]?.querySelector('[data-part="menu-mark-unread"]') as HTMLElement).hidden).toBe(true);
    expect((lines[0]?.querySelector('[data-part="menu-thread"]') as HTMLElement).hidden).toBe(true);
    expect((lines[0]?.querySelector('[data-part="menu-quote"]') as HTMLElement).hidden).toBe(false);
    // A tap shows one line's actions at a time inside the pane.
    lines[0]?.dispatchEvent(new MouseEvent('click', { bubbles: true }));
    lines[1]?.dispatchEvent(new MouseEvent('click', { bubbles: true }));
    expect(pane.querySelectorAll('.nowo-chat-msg.is-active')).toHaveLength(1);
    // A reaction from the pane goes through the window and repaints the reply in the pane.
    (lines[0]?.querySelector('[data-part="react"]') as HTMLButtonElement).click();
    (pane.querySelector('.nowo-chat-reaction-bar__item') as HTMLButtonElement).click();
    await vi.waitFor(() => expect(pane.querySelector(`[data-id="${replies[0]?.id}"] .nowo-chat-reaction`)).not.toBeNull());
  });

  it('Quote from a line of the pane fills the pane composer; edits keep their editor and end on the pane copy', async () => {
    const root = msg({ thread: { count: 1, lastReplyAt: null } });
    const reply = msg({ threadRootUuid: root.uuid, mine: true, authorUuid: 'me', html: '<p>mine</p>' });
    const ctx = setup(root, [reply]);
    const pane = await openPane(ctx, root);
    await vi.waitFor(() => expect(pane.querySelector(`[data-id="${reply.id}"] .nowo-chat-msg`)).not.toBeNull());
    const box = pane.querySelector('[data-part="thread-input"]') as HTMLTextAreaElement;
    const main = ctx.view.element.querySelector('[data-part="input"]') as HTMLTextAreaElement;
    (pane.querySelector(`[data-id="${reply.id}"] [data-part="menu-quote"]`) as HTMLElement).click();
    expect(box.value).toContain('mine');
    expect(main.value).toBe('');
    (pane.querySelector(`[data-id="${reply.id}"] [data-part="menu-reply"]`) as HTMLElement).click();
    expect(main.value).toBe('');
    // Edit in place, then Escape: the editor ends (the pane stays) and the line is repainted from the pane's copy.
    (pane.querySelector(`[data-id="${reply.id}"] [data-part="edit"]`) as HTMLButtonElement).click();
    const editor = pane.querySelector(`[data-id="${reply.id}"] form textarea`) as HTMLTextAreaElement;
    expect(editor).not.toBeNull();
    ctx.view.update({ ...reply, html: '<p>live</p>' });
    expect(pane.querySelector(`[data-id="${reply.id}"] form textarea`)).toBe(editor);
    editor.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }));
    expect(pane.isConnected).toBe(true);
    expect(pane.querySelector(`[data-id="${reply.id}"] [data-part="bubble"]`)?.textContent).toBe('live');
    expect(pane.querySelector(`[data-id="${reply.id}"] .nowo-chat-msg`)?.getAttribute('data-thread-role')).toBe('reply');
  });

  it('gives the pane the channel composer: send key, format shortcut, emoji, counter, Ctrl+Enter hint', async () => {
    const root = msg({ thread: { count: 0, lastReplyAt: null } });
    const ctx = setup(root, [], { prefs: { sound: 'pop', buzz: true, presence: true, sendKey: 'ctrl_enter' } } as unknown as Partial<ChatConfig>);
    const pane = await openPane(ctx, root);
    const form = pane.querySelector('[data-part="thread-composer"]') as HTMLFormElement;
    expect(form.tagName).toBe('FORM');
    expect(form.querySelector('[data-part="format-toggle"]')).not.toBeNull();
    expect(form.querySelector('.nowo-chat-composer__hint')?.textContent).toBe('Ctrl+Enter to send');
    const box = form.querySelector('[data-part="thread-input"]') as HTMLTextAreaElement;
    const send = form.querySelector('[data-part="thread-send"]') as HTMLButtonElement;
    expect(box.getAttribute('aria-label')).toBe('Reply in thread');
    expect(box.placeholder).toBe('Reply…');
    expect(document.activeElement).toBe(box);
    expect(send.disabled).toBe(true);
    box.value = 'bold';
    box.setSelectionRange(0, 4);
    box.dispatchEvent(new KeyboardEvent('keydown', { key: 'b', ctrlKey: true, bubbles: true, cancelable: true }));
    expect(box.value).toBe('**bold**');
    box.dispatchEvent(new Event('input'));
    expect(send.disabled).toBe(false);
    // Plain Enter breaks the line with the Ctrl+Enter preference; Ctrl+Enter sends.
    box.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true }));
    box.dispatchEvent(new KeyboardEvent('keydown', { key: 'a', bubbles: true }));
    expect(ctx.api.threadReply).not.toHaveBeenCalled();
    box.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', ctrlKey: true, bubbles: true, cancelable: true }));
    await vi.waitFor(() => expect(ctx.api.threadReply).toHaveBeenCalledWith('c1', root.uuid, '**bold**', expect.any(String), { attachments: [], broadcast: false }));
    await vi.waitFor(() => expect(box.value).toBe(''));
    // The emoji picker opens in the pane composer and writes there.
    const emoji = form.querySelector('[data-part="thread-emoji-toggle"]') as HTMLButtonElement;
    emoji.click();
    expect(emoji.getAttribute('aria-expanded')).toBe('true');
    (form.querySelector('.nowo-chat-emoji__item') as HTMLButtonElement).click();
    expect(box.value.length).toBeGreaterThan(0);
    expect(emoji.getAttribute('aria-expanded')).toBe('false');
    // The counter shows near the limit; the submit event sends too.
    box.value = 'x'.repeat(250);
    box.dispatchEvent(new Event('input'));
    expect((form.querySelector('[data-part="thread-counter"]') as HTMLElement).hidden).toBe(false);
    form.dispatchEvent(new Event('submit', { cancelable: true }));
    await vi.waitFor(() => expect(ctx.api.threadReply).toHaveBeenCalledTimes(2));
  });

  it('opens the pane at a reply from its link, and the #channel link shows the root', async () => {
    const root = msg({ thread: { count: 1, lastReplyAt: null } });
    const reply = msg({ threadRootUuid: root.uuid });
    const ctx = setup(root, [reply]);
    ctx.api.message.mockResolvedValue(reply);
    ctx.view.jumpWhenLoaded(reply.uuid);
    await ctx.view.load();
    await vi.waitFor(() => expect(ctx.view.element.querySelector('[data-part="thread-panel"]')).not.toBeNull());
    const pane = ctx.view.element.querySelector('[data-part="thread-panel"]') as HTMLElement;
    await vi.waitFor(() => expect(pane.querySelector(`[data-id="${reply.id}"] .nowo-chat-msg`)?.classList.contains('is-highlighted')).toBe(true));
    // jsdom has no layout: the pane counts as over the channel, so the link closes it and shows the root.
    (pane.querySelector('[data-part="thread-channel"]') as HTMLButtonElement).click();
    expect(pane.isConnected).toBe(false);
    await vi.waitFor(() => expect(document.activeElement).toBe(ctx.view.element.querySelector(`[data-part="log"] [data-id="${root.id}"]`)));
    // Copy link from a line of the pane says so in the pane.
    const again = await openPane(ctx, root);
    await vi.waitFor(() => expect(again.querySelector(`[data-id="${reply.id}"] [data-part="menu-copy-link"]`)).not.toBeNull());
    (again.querySelector('[data-part="thread-input"]') as HTMLTextAreaElement).focus();
    (again.querySelector(`[data-id="${reply.id}"] [data-part="menu-copy-link"]`) as HTMLElement).click();
    await vi.waitFor(() => expect(ctx.api.messageLink).toHaveBeenCalled());
    // Escape closes the pane only (the window is not minimised) and focus goes back to the root's "1 reply" button.
    again.querySelector('[data-part="thread-input"]')?.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }));
    expect(again.isConnected).toBe(false);
    expect(ctx.host.minimise).not.toHaveBeenCalled();
    expect(document.activeElement).toBe(ctx.view.element.querySelector(`[data-part="log"] [data-id="${root.id}"] [data-part="thread-summary"]`));
  });

  it('a direct conversation names the person; a reply link of a root not on the page still opens the pane', async () => {
    const root = msg({ thread: { count: 1, lastReplyAt: null } });
    const reply = msg({ threadRootUuid: 'elsewhere' });
    const ctx = setup(root, [], {}, { kind: 'direct', title: 'Luis' });
    ctx.api.message.mockResolvedValue(reply);
    ctx.view.jumpWhenLoaded(reply.uuid);
    await ctx.view.load();
    await vi.waitFor(() => expect(ctx.view.element.querySelector('[data-part="thread-panel"]')?.getAttribute('aria-label')).toBe('Thread in Luis'));
    expect(ctx.api.thread).toHaveBeenCalledWith('c1', 'elsewhere', {});
  });
  it('audit ZPJ-1: one reply per send while it is on its way, and what was typed meanwhile stays', async () => {
    const root = msg({ thread: { count: 0, lastReplyAt: null } });
    const ctx = setup(root, []);
    let answer: (value: unknown) => void = () => undefined;
    const reply = msg({ threadRootUuid: root.uuid, mine: true, authorUuid: 'me' });
    ctx.api.threadReply.mockImplementationOnce(() => new Promise((resolve) => {
      answer = resolve;
    }));
    const pane = await openPane(ctx, root);
    const form = pane.querySelector('[data-part="thread-composer"]') as HTMLFormElement;
    const box = form.querySelector('[data-part="thread-input"]') as HTMLTextAreaElement;
    const send = form.querySelector('[data-part="thread-send"]') as HTMLButtonElement;
    box.value = 'first';
    box.dispatchEvent(new Event('input'));
    box.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true }));
    await vi.waitFor(() => expect(ctx.api.threadReply).toHaveBeenCalledTimes(1));
    expect(form.getAttribute('aria-busy')).toBe('true');
    // Typing on while it sends keeps Send off, and Enter or the submit event sends nothing more.
    box.value = 'first and more';
    box.dispatchEvent(new Event('input'));
    expect(send.disabled).toBe(true);
    box.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true }));
    form.dispatchEvent(new Event('submit', { cancelable: true }));
    expect(ctx.api.threadReply).toHaveBeenCalledTimes(1);
    answer({ message: reply, root: { ...root, thread: { count: 1, lastReplyAt: null } } });
    await vi.waitFor(() => expect(form.hasAttribute('aria-busy')).toBe(false));
    expect(box.value).toBe('first and more');
    expect(send.disabled).toBe(false);
    // Unchanged text is cleared as before.
    box.value = 'second';
    box.dispatchEvent(new Event('input'));
    send.click();
    await vi.waitFor(() => expect(ctx.api.threadReply).toHaveBeenCalledTimes(2));
    await vi.waitFor(() => expect(box.value).toBe(''));
  });

  it('audit ZPJ-2: closing the pane while its root is edited ends the edit, and the channel line repaints again', async () => {
    const root = msg({ mine: true, authorUuid: 'me', html: '<p>root</p>', thread: { count: 0, lastReplyAt: null } });
    const ctx = setup(root, []);
    const pane = await openPane(ctx, root);
    (pane.querySelector('[data-part="thread-root"] [data-part="edit"]') as HTMLButtonElement).click();
    expect(pane.querySelector('[data-part="thread-root"] form textarea')).not.toBeNull();
    (pane.querySelector('[data-part="thread-close"]') as HTMLButtonElement).click();
    expect(pane.isConnected).toBe(false);
    ctx.view.update({ ...root, html: '<p>changed</p>' });
    expect(ctx.view.element.querySelector(`[data-part="log"] [data-id="${root.id}"] [data-part="bubble"]`)?.textContent).toBe('changed');
    // An edit in the channel itself goes on when a pane closes.
    (ctx.view.element.querySelector(`[data-part="log"] [data-id="${root.id}"] [data-part="edit"]`) as HTMLButtonElement).click();
    const editor = ctx.view.element.querySelector(`[data-part="log"] [data-id="${root.id}"] form textarea`);
    expect(editor).not.toBeNull();
    const again = await openPane(ctx, root);
    (again.querySelector('[data-part="thread-close"]') as HTMLButtonElement).click();
    ctx.view.update({ ...root, html: '<p>later</p>' });
    expect(ctx.view.element.querySelector(`[data-part="log"] [data-id="${root.id}"] form textarea`)).toBe(editor);
  });

  it('audit ZPJ-3: the pane composer has ids of its own, its labels follow, and its fields have no names', async () => {
    const root = msg({ thread: { count: 0, lastReplyAt: null } });
    const ctx = setup(root, []);
    const pane = await openPane(ctx, root);
    const form = pane.querySelector('[data-part="thread-composer"]') as HTMLFormElement;
    const ids = [...document.querySelectorAll<HTMLElement>('[id]')].map((element) => element.id);
    expect(new Set(ids).size).toBe(ids.length);
    expect((form.querySelector('[data-part="thread-input"]') as HTMLTextAreaElement).id).toMatch(/-thread$/);
    expect([form, ...form.querySelectorAll('[name]')].filter((element) => element.hasAttribute('name'))).toEqual([]);
    form.querySelectorAll<HTMLLabelElement>('label[for]').forEach((label) => expect(form.querySelector(`#${CSS.escape(label.htmlFor)}`)).not.toBeNull());
  });
});
