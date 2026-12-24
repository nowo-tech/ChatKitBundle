import { afterEach, describe, expect, it, vi } from 'vitest';
import { ChatApiError } from '../src/api';
import { ThreadPanel, type ThreadApi } from '../src/thread-panel';
import type { ChatMessage, ThreadPage } from '../src/types';

const i18n = { thread_title: 'Thread', thread_older: 'Earlier', thread_replies: 'Replies', thread_reply_label: 'Reply', thread_one_reply: '1 reply', thread_replies_count: '%count% replies', send: 'Send', close: 'Close', edited: 'edited', deleted_message: 'Deleted', deleted_message_mine: 'You deleted', error: 'Error', too_long: 'Too long' };
const message = (id: number, over: Partial<ChatMessage> = {}): ChatMessage => ({
  id,
  uuid: `m-${id}`,
  authorUuid: 'u',
  authorName: 'Ana',
  authorInitials: 'A',
  mine: false,
  kind: 'text',
  html: `<p>text ${id}</p>`,
  createdAt: '2026-10-15T10:00:00Z',
  edited: false,
  deleted: false,
  moderated: false,
  ...over,
});
const root = message(1, { thread: { count: 2, lastReplyAt: '2026-10-15T10:05:00Z' } });
const page = (over: Partial<ThreadPage> = {}): ThreadPage => ({ root, replies: [message(5, { threadRootUuid: 'm-1' }), message(7, { threadRootUuid: 'm-1', edited: true })], hasMore: true, replyCount: 2, readUpTo: 5, following: true, ...over });

const api = (over: Partial<ThreadApi> = {}): ThreadApi => ({
  thread: vi.fn().mockResolvedValue(page()),
  threadReply: vi.fn().mockResolvedValue({ message: message(9, { threadRootUuid: 'm-1' }), root: { ...root, thread: { count: 3, lastReplyAt: null } } }),
  threadRead: vi.fn().mockResolvedValue(undefined),
  ...over,
});

const replies = (panel: ThreadPanel): string[] => [...panel.element.querySelectorAll('[data-part="thread-replies"] [data-part="thread-reply"]')].map((row) => (row as HTMLElement).dataset.id ?? '');

describe('thread panel (1.36)', () => {
  afterEach(() => {
    document.body.replaceChildren();
  });

  it('2.20: shows "via agent" next to the author of a reply written through an agent', async () => {
    const client = api({ thread: vi.fn().mockResolvedValue(page({ replies: [message(5, { threadRootUuid: 'm-1', origin: 'mcp' }), message(7, { threadRootUuid: 'm-1', editedOrigin: 'mcp', deleted: true }), message(8, { threadRootUuid: 'm-1' })], hasMore: false })) });
    const panel = new ThreadPanel({ api: client, i18n: { ...i18n, 'origin.agent': 'via agent', 'origin.sr': 'By an agent (%label%)' }, locale: 'en', conversationUuid: 'c', message: root, canSend: true, maxLength: 100, returnTo: document.body, closed: vi.fn(), originLabels: { mcp: 'Assistant' } });
    await vi.waitFor(() => expect(replies(panel)).toEqual(['5', '7', '8']));
    const badges = panel.element.querySelectorAll<HTMLElement>('.nowo-chat-origin-badge');
    expect(badges).toHaveLength(1);
    expect(badges[0]?.closest('[data-id]')?.getAttribute('data-id')).toBe('5');
    expect(badges[0]?.parentElement?.classList.contains('nowo-chat-thread-panel__author')).toBe(true);
    expect(badges[0]?.textContent).toBe('AssistantBy an agent (Assistant)');
    panel.close();
  });

  it('loads the thread, marks it read, loads older replies and closes', async () => {
    const client = api();
    const closed = vi.fn();
    const opener = document.createElement('button');
    document.body.append(opener);
    const panel = new ThreadPanel({ api: client, i18n, locale: 'en', conversationUuid: 'c', message: root, canSend: true, maxLength: 100, returnTo: opener, closed });
    await vi.waitFor(() => expect(replies(panel)).toEqual(['5', '7']));
    expect(panel.element.querySelector('[data-part="thread-count"]')?.textContent).toBe('2 replies');
    expect(client.threadRead).toHaveBeenCalledWith('c', 'm-1', 7);
    expect(panel.element.querySelector('[data-part="thread-replies"]')?.textContent).toContain('edited');
    const older = panel.element.querySelector('[data-part="thread-older"]') as HTMLButtonElement;
    expect(older.hidden).toBe(false);
    vi.mocked(client.thread).mockResolvedValueOnce(page({ replies: [message(3, { threadRootUuid: 'm-1', deleted: true, mine: true })], hasMore: false, root: { ...root, thread: { count: 1, lastReplyAt: null } } }));
    older.click();
    await vi.waitFor(() => expect(replies(panel)).toEqual(['3', '5', '7']));
    expect(older.hidden).toBe(true);
    expect(panel.element.querySelector('[data-part="thread-count"]')?.textContent).toBe('1 reply');
    expect(panel.element.querySelector('[data-id="3"]')?.textContent).toContain('You deleted');
    expect(client.thread).toHaveBeenLastCalledWith('c', 'm-1', { before: 5 });
    panel.close();
    expect(closed).toHaveBeenCalled();
    expect(document.activeElement).toBe(opener);
  });

  it('opens the root thread of a reply, takes realtime replies of its thread only, and repaints the root', async () => {
    const client = api({ thread: vi.fn().mockResolvedValue(page({ replies: [], hasMore: false, readUpTo: null })) });
    const panel = new ThreadPanel({ api: client, i18n, locale: 'en', conversationUuid: 'c', message: message(5, { threadRootUuid: 'm-1', deleted: true }), canSend: false, maxLength: 100, returnTo: null });
    expect(panel.rootUuid).toBe('m-1');
    await vi.waitFor(() => expect(client.thread).toHaveBeenCalledWith('c', 'm-1', {}));
    expect(client.threadRead).not.toHaveBeenCalled();
    panel.receive(message(8, { threadRootUuid: 'other' }));
    expect(replies(panel)).toEqual([]);
    panel.receive(message(8, { threadRootUuid: 'm-1' }));
    expect(replies(panel)).toEqual(['8']);
    expect(client.threadRead).toHaveBeenCalledWith('c', 'm-1', 8);
    panel.updateRoot({ ...root, uuid: 'other' });
    panel.updateRoot({ ...root, html: '<p>edited root</p>' });
    expect(panel.element.querySelector('[data-part="thread-root"]')?.textContent).toContain('edited root');
    expect((panel.element.querySelector('.nowo-chat-thread-panel__composer') as HTMLElement).hidden).toBe(true);
  });

  it('sends a reply once per text (the key survives a failed try)', async () => {
    const reply = vi
      .fn()
      .mockRejectedValueOnce(new ChatApiError(422, 'too_long'))
      .mockRejectedValueOnce(new Error('offline'))
      .mockResolvedValue({ message: message(9, { threadRootUuid: 'm-1' }), root: { ...root, thread: { count: 3, lastReplyAt: null } } });
    const rootChanged = vi.fn();
    const panel = new ThreadPanel({ api: api({ threadReply: reply }), i18n, locale: 'en', conversationUuid: 'c', message: root, canSend: true, maxLength: 100, returnTo: null, rootChanged });
    await vi.waitFor(() => expect(replies(panel)).toEqual(['5', '7']));
    const input = panel.element.querySelector('[data-part="thread-input"]') as HTMLTextAreaElement;
    const send = panel.element.querySelector('[data-part="thread-send"]') as HTMLButtonElement;
    const status = panel.element.querySelector('[data-part="thread-status"]') as HTMLElement;
    send.click();
    expect(reply).not.toHaveBeenCalled();
    input.value = 'hi';
    send.click();
    await vi.waitFor(() => expect(status.textContent).toBe('Too long'));
    input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', ctrlKey: true }));
    await vi.waitFor(() => expect(status.textContent).toBe('Error'));
    input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter' }));
    expect(reply).toHaveBeenCalledTimes(2);
    send.click();
    await vi.waitFor(() => expect(replies(panel)).toEqual(['5', '7', '9']));
    expect(input.value).toBe('');
    expect(rootChanged).toHaveBeenCalled();
    expect(new Set(reply.mock.calls.map((call) => call[3])).size).toBe(1);
    // Another text, another key.
    input.value = 'second';
    send.click();
    await vi.waitFor(() => expect(reply).toHaveBeenCalledTimes(4));
    expect(reply.mock.calls[3]?.[3]).not.toBe(reply.mock.calls[0]?.[3]);
  });

  it('counts a root without replies and ignores a failed read', async () => {
    const threadRead = vi.fn().mockRejectedValue(new Error('x'));
    const bare = message(1);
    const panel = new ThreadPanel({ api: api({ threadRead, thread: vi.fn().mockResolvedValue(page({ root: bare })) }), i18n, locale: 'en', conversationUuid: 'c', message: bare, canSend: true, maxLength: 100, returnTo: null });
    await vi.waitFor(() => expect(threadRead).toHaveBeenCalled());
    expect(panel.element.querySelector('[data-part="thread-count"]')?.textContent).toBe('0 replies');
  });

  it('says when the thread cannot load', async () => {
    const panel = new ThreadPanel({ api: api({ thread: vi.fn().mockRejectedValue(new Error('x')) }), i18n, locale: 'en', conversationUuid: 'c', message: root, canSend: true, maxLength: 100, returnTo: null });
    await vi.waitFor(() => expect(panel.element.querySelector('[data-part="thread-status"]')?.textContent).toBe('Error'));
  });

  it('renders files through the host and keeps a files-only reply free of an empty bubble (2.15)', async () => {
    const stub = { uuid: 'f', name: 'f.pdf', extension: 'pdf', mediaType: 'application/pdf', kind: 'pdf', size: 10, state: 'clean' as const };
    const reply = message(5, { threadRootUuid: 'm-1', html: '', attachments: [stub] });
    const renderFiles = vi.fn((files: unknown[]) => Object.assign(document.createElement('ul'), { className: 'files', textContent: String(files.length) }));
    const panel = new ThreadPanel({ api: api({ thread: vi.fn().mockResolvedValue(page({ replies: [reply], hasMore: false })) }), i18n, locale: 'en', conversationUuid: 'c', message: root, canSend: false, maxLength: 100, returnTo: null, renderFiles });
    await vi.waitFor(() => expect(replies(panel)).toEqual(['5']));
    const row = panel.element.querySelector('[data-part="thread-replies"] [data-id="5"]') as HTMLElement;
    expect(row.querySelector('ul.files')?.textContent).toBe('1');
    expect((row.querySelector('[data-part="bubble"]') as HTMLElement).hidden).toBe(true);
    expect(renderFiles).toHaveBeenCalledTimes(1);
    panel.close();

    // Without a renderer the files are not shown and the bubble stays.
    const bare = new ThreadPanel({ api: api({ thread: vi.fn().mockResolvedValue(page({ replies: [reply], hasMore: false })) }), i18n, locale: 'en', conversationUuid: 'c', message: root, canSend: false, maxLength: 100, returnTo: null });
    await vi.waitFor(() => expect(replies(bare)).toEqual(['5']));
    expect((bare.element.querySelector('[data-id="5"] [data-part="bubble"]') as HTMLElement).hidden).toBe(false);
    bare.close();
  });

  it('runs the card actions of the root and the replies, telling what happened in its status line (2.18, ZJS-I3)', async () => {
    const cardHtml = '<span class="nowo-chat-card" data-card-type="alert" data-card-id="a1"><span class="nowo-chat-card__actions"><button type="button" data-card-run="post" data-card-action="resolve">Resolve</button></span></span>';
    const reply = message(5, { threadRootUuid: 'm-1', html: cardHtml });
    const cardRoot = { ...root, html: cardHtml };
    const runCardAction = vi.fn().mockResolvedValueOnce({ notice: 'Resolved', replayed: false }).mockRejectedValueOnce(new ChatApiError(403, 'card_action_forbidden'));
    const cardActionOptions = vi.fn().mockResolvedValue([]);
    const panel = new ThreadPanel({ api: api({ thread: vi.fn().mockResolvedValue(page({ root: cardRoot, replies: [reply], hasMore: false })) }), i18n: { ...i18n, card_action_forbidden: 'Not allowed' }, locale: 'en', conversationUuid: 'c', message: cardRoot, canSend: false, maxLength: 100, returnTo: null, cardActions: { runCardAction, cardActionOptions } });
    await vi.waitFor(() => expect(replies(panel)).toEqual(['5']));
    const status = panel.element.querySelector('[data-part="thread-status"]') as HTMLElement;
    (panel.element.querySelector('[data-id="5"] [data-card-run]') as HTMLButtonElement).click();
    await vi.waitFor(() => expect(status.textContent).toBe('Resolved'));
    expect(runCardAction.mock.calls[0]?.[0]).toEqual({ conversation: 'c', message: 'm-5', type: 'alert', id: 'a1', action: 'resolve' });
    (panel.element.querySelector('[data-part="thread-root"] [data-card-run]') as HTMLButtonElement).click();
    await vi.waitFor(() => expect(status.textContent).toBe('Not allowed'));
    expect(runCardAction.mock.calls[1]?.[0]).toEqual({ conversation: 'c', message: 'm-1', type: 'alert', id: 'a1', action: 'resolve' });
    panel.close();

    // Without the host's card actions the buttons stay unwired (as before 2.18).
    const bare = new ThreadPanel({ api: api({ thread: vi.fn().mockResolvedValue(page({ root: cardRoot, replies: [reply], hasMore: false })) }), i18n, locale: 'en', conversationUuid: 'c', message: cardRoot, canSend: false, maxLength: 100, returnTo: null });
    await vi.waitFor(() => expect(replies(bare)).toEqual(['5']));
    (bare.element.querySelector('[data-id="5"] [data-card-run]') as HTMLButtonElement).click();
    expect(runCardAction).toHaveBeenCalledTimes(2);
    bare.close();
  });
});
