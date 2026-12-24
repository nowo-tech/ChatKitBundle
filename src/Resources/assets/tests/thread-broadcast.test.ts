import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ChatApiError, type ChatApi } from '../src/api';
import { startsGroup } from '../src/format';
import { ThreadView, type ThreadHost } from '../src/thread';
import { ThreadPanel, type ThreadApi } from '../src/thread-panel';
import type { ChatConfig, ChatMessage, ConversationSummary, ThreadPage } from '../src/types';
import { templates } from './support';

/** 2.42 (spec 027): "Also send to #channel" in the pane, the timeline's context row, files in the pane composer. */
const i18n: Record<string, string> = {
  error: 'Error', send: 'Send', emoji: 'Emoji', emoji_smileys: 'Smileys', edited: 'edited', you: 'You', loading: 'Loading', today: 'Today',
  thread_title: 'Thread', thread_in: 'Thread in %name%', thread_reply_label: 'Reply in thread', thread_reply_placeholder: 'Reply…', thread_one_reply: '1 reply', thread_replies_count: '%count% replies',
  composer_hint_ctrl: 'Ctrl+Enter to send', quote_wrote: '%name% wrote:', pinned_gone: 'Gone',
  thread_broadcast: 'Also send to %name%', thread_broadcast_hint: 'Also shows in %name%', thread_broadcast_sent: 'Also sent to %name%',
  thread_broadcast_context: 'replied to a thread:', thread_broadcast_root_deleted: 'Original message deleted', thread_broadcast_root_missing: 'Original message not imported',
  thread_broadcast_refused: 'Refused, nothing sent', 'attachment.blocked': 'Blocked', 'attachment.attach': 'Attach', 'attachment.attach_hint': 'Attach (%max%)', 'attachment.files': 'Files',
};
const now = new Date('2026-10-15T10:01:00Z');
let nextId = 100;
const msg = (over: Partial<ChatMessage> = {}): ChatMessage => ({
  id: nextId++, uuid: `m${nextId}`, authorUuid: 'p', authorName: 'Luis', authorInitials: 'LU', mine: false, kind: 'text', html: '<p>hola</p>',
  createdAt: '2026-10-15T10:00:00Z', edited: false, deleted: false, moderated: false, ...over,
});

describe('thread broadcast: the pane checkbox (2.42)', () => {
  const root = msg({ thread: { count: 0, lastReplyAt: null } });
  const page = (over: Partial<ThreadPage> = {}): ThreadPage => ({ root, replies: [], hasMore: false, replyCount: 0, readUpTo: null, following: true, canBroadcast: true, ...over });
  const api = (over: Partial<ThreadApi> = {}): ThreadApi => ({
    thread: vi.fn().mockResolvedValue(page()),
    threadReply: vi.fn().mockResolvedValue({ message: msg({ threadRootUuid: root.uuid, threadBroadcast: true }), root }),
    threadRead: vi.fn().mockResolvedValue(undefined),
    ...over,
  });
  const base = (client: ThreadApi, over: Record<string, unknown> = {}) => ({ api: client, i18n, locale: 'en', conversationUuid: 'c', message: root, canSend: true, maxLength: 100, returnTo: null, channelLabel: '#ops', broadcast: true, ...over });
  const box = (panel: ThreadPanel): HTMLInputElement => panel.element.querySelector('[data-part="thread-broadcast-box"]') as HTMLInputElement;
  const row = (panel: ThreadPanel): HTMLElement => panel.element.querySelector('[data-part="thread-broadcast"]') as HTMLElement;

  afterEach(() => document.body.replaceChildren());

  it('is a labelled native checkbox, unchecked, shown once the thread allows it, and reset after a send', async () => {
    const client = api();
    const replied = vi.fn();
    const panel = new ThreadPanel(base(client, { replied }));
    expect(row(panel).hidden).toBe(true);
    await vi.waitFor(() => expect(row(panel).hidden).toBe(false));
    expect(box(panel).type).toBe('checkbox');
    expect(box(panel).checked).toBe(false);
    const label = panel.element.querySelector(`label[for="${box(panel).id}"]`);
    expect(label?.textContent).toBe('Also send to #ops');
    expect(document.getElementById(box(panel).getAttribute('aria-describedby') ?? '')?.textContent).toBe('Also shows in #ops');

    box(panel).checked = true;
    (panel.replyBox() as HTMLTextAreaElement).value = 'ship it';
    (panel.element.querySelector('[data-part="thread-send"]') as HTMLButtonElement).click();
    await vi.waitFor(() => expect(client.threadReply).toHaveBeenCalledWith('c', root.uuid, 'ship it', expect.any(String), { attachments: [], broadcast: true }));
    await vi.waitFor(() => expect(replied).toHaveBeenCalled());
    expect(replied.mock.calls[0]?.[0]).toMatchObject({ threadBroadcast: true, mine: true });
    expect(box(panel).checked).toBe(false);

    // Not ticked: the flag is false.
    (panel.replyBox() as HTMLTextAreaElement).value = 'only here';
    (panel.element.querySelector('[data-part="thread-send"]') as HTMLButtonElement).click();
    await vi.waitFor(() => expect(client.threadReply).toHaveBeenLastCalledWith('c', root.uuid, 'only here', expect.any(String), { attachments: [], broadcast: false }));
  });

  it('stays hidden when the thread says no, or when the menu does not offer it', async () => {
    const client = api({ thread: vi.fn().mockResolvedValue(page({ canBroadcast: false })) });
    const panel = new ThreadPanel(base(client));
    await vi.waitFor(() => expect(client.thread).toHaveBeenCalled());
    await Promise.resolve();
    expect(row(panel).hidden).toBe(true);
    panel.close();
    const off = new ThreadPanel(base(api(), { broadcast: false }));
    expect(off.element.querySelector('[data-part="thread-broadcast"]')).toBeNull();
  });

  it('C3: a refused broadcast keeps the text, hides the box, says so and asks the thread again', async () => {
    const client = api({
      threadReply: vi.fn().mockRejectedValue(new ChatApiError(422, 'broadcast_not_allowed')),
    });
    const panel = new ThreadPanel(base(client));
    await vi.waitFor(() => expect(row(panel).hidden).toBe(false));
    vi.mocked(client.thread).mockResolvedValue(page({ canBroadcast: false }));
    box(panel).checked = true;
    (panel.replyBox() as HTMLTextAreaElement).value = 'keep me';
    (panel.element.querySelector('[data-part="thread-send"]') as HTMLButtonElement).click();
    await vi.waitFor(() => expect(panel.element.querySelector('[data-part="thread-status"]')?.textContent).toBe('Refused, nothing sent'));
    expect((panel.replyBox() as HTMLTextAreaElement).value).toBe('keep me');
    expect(row(panel).hidden).toBe(true);
    expect(box(panel).checked).toBe(false);
    await vi.waitFor(() => expect(client.thread).toHaveBeenCalledTimes(2));
  });

  it('a new flag is a new idempotency key; the same reply retried keeps its key', async () => {
    const client = api({ threadReply: vi.fn().mockRejectedValue(new Error('lost')) });
    const panel = new ThreadPanel(base(client));
    await vi.waitFor(() => expect(row(panel).hidden).toBe(false));
    const send = panel.element.querySelector('[data-part="thread-send"]') as HTMLButtonElement;
    (panel.replyBox() as HTMLTextAreaElement).value = 'same';
    send.click();
    await vi.waitFor(() => expect(client.threadReply).toHaveBeenCalledTimes(1));
    await vi.waitFor(() => expect(send.disabled).toBe(false));
    send.click();
    await vi.waitFor(() => expect(client.threadReply).toHaveBeenCalledTimes(2));
    await vi.waitFor(() => expect(send.disabled).toBe(false));
    box(panel).checked = true;
    send.click();
    await vi.waitFor(() => expect(client.threadReply).toHaveBeenCalledTimes(3));
    const keys = vi.mocked(client.threadReply).mock.calls.map((call) => call[3]);
    expect(keys[0]).toBe(keys[1]);
    expect(keys[2]).not.toBe(keys[1]);
  });
});

describe('thread broadcast: grouping (Q-027-14)', () => {
  it('a broadcast line starts a new author group', () => {
    const previous = { authorUuid: 'p', createdAt: '2026-10-15T10:00:00Z' };
    expect(startsGroup(previous, { authorUuid: 'p', createdAt: '2026-10-15T10:01:00Z' })).toBe(false);
    expect(startsGroup(previous, { authorUuid: 'p', createdAt: '2026-10-15T10:01:00Z', threadBroadcast: true })).toBe(true);
  });
});

describe('thread broadcast in a conversation window (2.42)', () => {
  const summary = (over: Partial<ConversationSummary> = {}): ConversationSummary => ({
    uuid: 'c1', kind: 'channel', title: 'ops', subtitle: '', initials: 'O', peerUuid: null, channelKey: 'ops', supportStatus: null,
    canSend: true, peerOnline: false, unread: 0, lastMessageAt: null, lastMessage: null, ...over,
  });
  const menu = { items: { quote: true, copy_text: true, save: false, mark_unread: true, info: false, thread: true, forward: false }, quick: [], picker: false, quoteMaxLength: 200, saveDockEntry: false, forwardMaxTargets: 3, editHistory: false, threadBroadcast: true };

  function setup(timeline: ChatMessage[], root: ChatMessage, configOver: Partial<ChatConfig> = {}) {
    const api = {
      messages: vi.fn().mockResolvedValue({ messages: timeline, hasMore: false, readUpTo: null, readers: [] }),
      pins: vi.fn().mockResolvedValue({ pins: [], canPin: true }),
      members: vi.fn().mockResolvedValue([]),
      typing: vi.fn().mockResolvedValue(undefined),
      thread: vi.fn().mockResolvedValue({ root, replies: timeline.filter((line) => line.threadRootUuid === root.uuid), hasMore: false, replyCount: 1, readUpTo: null, following: true, canBroadcast: true }),
      threadRead: vi.fn().mockResolvedValue(undefined),
      threadReply: vi.fn(),
      react: vi.fn().mockResolvedValue({}),
      messageLink: vi.fn().mockResolvedValue('https://x/l'),
      message: vi.fn(),
      attachmentDrafts: vi.fn().mockResolvedValue([]),
    };
    const host: ThreadHost = {
      config: {
        i18n, endpoints: { page: '/chat/__uuid__', thread: '/t', messageLink: '/l', unread: '/u', pin: '/p' }, userUuid: 'me', locale: 'en', maxLength: 300, editWindowSeconds: 900, reactions: ['👍'], isAgent: false,
        prefs: { sound: 'pop', buzz: true, presence: true }, menu, ...configOver,
      } as unknown as ChatConfig,
      api: api as unknown as ChatApi,
      templates: templates(),
      minimise: vi.fn(), close: vi.fn(), saveDraft: vi.fn(), draft: vi.fn().mockReturnValue(''),
      messagesChanged: vi.fn(), read: vi.fn(), isMobile: vi.fn().mockReturnValue(false), conversationChanged: vi.fn(),
      replaceWith: vi.fn(), linkPreview: vi.fn().mockResolvedValue(null),
    };
    const view = new ThreadView(host, summary());
    document.body.append(view.element);
    return { view, host, api };
  }
  const log = (view: ThreadView): string[] => [...view.element.querySelectorAll<HTMLElement>('[data-part="log"] article[data-id]')].map((line) => line.dataset.id ?? '');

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

  it('shows a broadcast reply in the timeline with its context row, which opens the thread at the reply', async () => {
    const root = msg({ thread: { count: 1, lastReplyAt: null } });
    const reply = msg({ threadRootUuid: root.uuid, threadBroadcast: true, threadContext: { rootUuid: root.uuid, author: { name: 'Luis', publicId: 'p' }, excerpt: 'Deploy at 5?', deleted: false } });
    const ctx = setup([root, reply], root);
    await ctx.view.load();
    expect(log(ctx.view)).toEqual([String(root.id), String(reply.id)]);
    const context = ctx.view.element.querySelector<HTMLButtonElement>(`[data-part="log"] [data-id="${reply.id}"] [data-part="thread-broadcast-context"]`) as HTMLButtonElement;
    expect(context.tagName).toBe('BUTTON');
    expect(context.textContent).toBe('replied to a thread:Deploy at 5?');
    // It starts a new group even after the same author's line.
    expect(ctx.view.element.querySelector(`[data-part="log"] [data-id="${reply.id}"]`)?.classList.contains('nowo-chat-msg--group-start')).toBe(true);
    context.click();
    await vi.waitFor(() => expect(ctx.api.thread).toHaveBeenCalledWith('c1', root.uuid, {}));
    const pane = ctx.view.element.querySelector('[data-part="thread-panel"]') as HTMLElement;
    await vi.waitFor(() => expect(pane.querySelector(`[data-id="${reply.id}"] [data-part="thread-broadcast-marker"]`)?.textContent).toBe('Also sent to #ops'));
    expect(pane.querySelector('[data-part="thread-broadcast"]')).not.toBeNull();
  });

  it('says why there is no excerpt: a deleted root, a root not imported', async () => {
    const root = msg();
    const gone = msg({ threadRootUuid: root.uuid, threadBroadcast: true, threadContext: { rootUuid: root.uuid, author: null, excerpt: null, deleted: true } });
    const missing = msg({ threadRootUuid: root.uuid, threadBroadcast: true, threadContext: { rootUuid: root.uuid, author: null, excerpt: null, deleted: false, placeholder: true } });
    const ctx = setup([gone, missing], root);
    await ctx.view.load();
    const text = (line: ChatMessage): string | null | undefined => ctx.view.element.querySelector(`[data-id="${line.id}"] [data-part="thread-broadcast-context"]`)?.textContent;
    expect(text(gone)).toBe('replied to a thread:Original message deleted');
    expect(text(missing)).toBe('replied to a thread:Original message not imported');
  });

  it('ZPN-3: a deleted root clears the excerpt of its broadcast lines at once; an edited one repaints from the server copy', async () => {
    const root = msg({ html: '<p>Deploy at five?</p>' });
    const other = msg();
    const loud = msg({ threadRootUuid: root.uuid, threadBroadcast: true, threadContext: { rootUuid: root.uuid, author: { name: 'Ana', publicId: 'a' }, excerpt: 'Deploy at five?', deleted: false } });
    const elsewhere = msg({ threadRootUuid: other.uuid, threadBroadcast: true, threadContext: { rootUuid: other.uuid, author: null, excerpt: 'kept', deleted: false } });
    const ctx = setup([root, other, loud, elsewhere], root);
    await ctx.view.load();
    const text = (line: ChatMessage): string | null | undefined => ctx.view.element.querySelector(`[data-id="${line.id}"] [data-part="thread-broadcast-context"]`)?.textContent;
    // An edit: the server publishes the broadcast line again with the new excerpt.
    ctx.view.update({ ...loud, threadContext: { rootUuid: root.uuid, author: { name: 'Ana', publicId: 'a' }, excerpt: 'Deploy at six?', deleted: false } });
    expect(text(loud)).toBe('replied to a thread:Deploy at six?');
    ctx.view.update({ ...root, deleted: true, html: '' });
    expect(text(loud)).toBe('replied to a thread:Original message deleted');
    expect(text(elsewhere)).toBe('replied to a thread:kept');
  });

  it('realtime: a broadcast reply joins the timeline, a plain one does not, a deleted broadcast leaves it', async () => {
    const root = msg();
    const ctx = setup([root], root);
    await ctx.view.load();
    const plain = msg({ threadRootUuid: root.uuid });
    const loud = msg({ threadRootUuid: root.uuid, threadBroadcast: true, threadContext: { rootUuid: root.uuid, author: null, excerpt: 'x', deleted: false } });
    ctx.view.merge([plain, loud], true);
    expect(log(ctx.view)).toEqual([String(root.id), String(loud.id)]);
    ctx.view.update({ ...loud, deleted: true, html: '' });
    expect(log(ctx.view)).toEqual([String(root.id)]);
  });

  it('Q-026-2: the pane composer has the files button and tray; a reply of files only sends them, then empties the tray', async () => {
    const root = msg();
    const attachments = { upload: '/u', drafts: '/d', attachment: '/a', maxBytes: 1_000_000, maxPerMessage: 3, extensions: ['txt'] };
    const ctx = setup([root], root, { attachments } as unknown as Partial<ChatConfig>);
    const uploadAttachment = vi.fn().mockResolvedValue({ uuid: 'f-1', name: 'notes.txt', extension: 'txt', mediaType: 'text/plain', kind: 'document', size: 4, state: 'clean' });
    (ctx.api as unknown as Record<string, unknown>).uploadAttachment = uploadAttachment;
    ctx.api.threadReply.mockResolvedValue({ message: msg({ threadRootUuid: root.uuid, mine: true, authorUuid: 'me' }), root });
    await ctx.view.load();
    const line = ctx.view.element.querySelector<HTMLElement>(`[data-part="log"] [data-id="${root.id}"]`) as HTMLElement;
    (line.querySelector('[data-part="menu-thread"]') as HTMLElement).dispatchEvent(new MouseEvent('click', { bubbles: true }));
    await vi.waitFor(() => expect(ctx.view.element.querySelector('[data-part="thread-panel"]')).not.toBeNull());
    const pane = ctx.view.element.querySelector('[data-part="thread-panel"]') as HTMLElement;
    const button = pane.querySelector('[data-part="thread-attach-file"]') as HTMLButtonElement;
    expect(button.tagName).toBe('BUTTON');
    // The conversation's own tray is not the pane's.
    expect(ctx.view.element.querySelectorAll('[data-part="attach-file"]')).toHaveLength(1);
    const input = pane.querySelector('[data-part="thread-attach-input"]') as HTMLInputElement;
    Object.defineProperty(input, 'files', { value: [new File(['text'], 'notes.txt', { type: 'text/plain' })], configurable: true });
    input.dispatchEvent(new Event('change'));
    await vi.waitFor(() => expect(uploadAttachment).toHaveBeenCalledWith('c1', expect.any(File), expect.any(String)));
    const send = pane.querySelector('[data-part="thread-send"]') as HTMLButtonElement;
    await vi.waitFor(() => expect(send.disabled).toBe(false));
    send.click();
    await vi.waitFor(() => expect(ctx.api.threadReply).toHaveBeenCalledWith('c1', root.uuid, '', expect.any(String), { attachments: ['f-1'], broadcast: false }));
    await vi.waitFor(() => expect((pane.querySelector('[data-part="thread-attachtray"]') as HTMLElement).hidden).toBe(true));
  });

  it('the timeline copy of a broadcast reply offers no Pin', async () => {
    const root = msg();
    const loud = msg({ threadRootUuid: root.uuid, threadBroadcast: true, threadContext: { rootUuid: root.uuid, author: null, excerpt: 'x', deleted: false } });
    const ctx = setup([root, loud], root);
    await ctx.view.load();
    const pin = (line: ChatMessage): HTMLElement | null => ctx.view.element.querySelector<HTMLElement>(`[data-part="log"] [data-id="${line.id}"] [data-part="menu-pin"]`);
    expect(pin(loud)?.hidden ?? true).toBe(true);
  });
});
