import { afterEach, beforeEach, describe, expect, it, type Mock, vi } from 'vitest';
import { ChatApiError, type ChatApi } from '../src/api';
import { ThreadView, isLine, isMuted, plain, type ThreadHost } from '../src/thread';
import type { ChatConfig, ChatMessage, ConversationSummary } from '../src/types';
import { Templates } from '../src/templates';
import { templates, templatesRoot } from './support';

const i18n: Record<string, string> = {
  conversation_label: 'Conversation with %name%', online: 'Online', support_resolved: 'Resolved', read_only: 'Read only',
  typing_one: '%name% is typing', typing_two: '%first% and %second% are typing', typing_many: 'Several typing',
  buzz_sent: '%name% sent a buzz', you: 'You', buzz_too_soon: 'Too soon', rate_limited: 'Slow down', too_long: 'Max %max%',
  error: 'Error', sending: 'Sending', retry: 'Retry', failed: 'Failed', seen_by: 'Seen by %names%', new_messages: 'New', jump_latest: 'Latest',
  deleted_message: 'Deleted', deleted_message_mine: 'You deleted', just_now: 'now', moderated_message: 'Moderated', edited: 'edited', loading: 'Loading', start_chat: 'Start', support_hint: 'Help',
  today: 'Today', unread: '%count% unread', minimise: 'Minimise', expand: 'Expand', seen: 'Seen', send: 'Send', emoji: 'Emoji', emoji_smileys: 'Smileys',
};

const summary = (over: Partial<ConversationSummary> = {}): ConversationSummary => ({
  uuid: 'c1', kind: 'direct', title: 'Luis', subtitle: 'luis@x', initials: 'LU', peerUuid: 'p', channelKey: null, supportStatus: null,
  canSend: true, peerOnline: false, unread: 0, lastMessageAt: null, lastMessage: null, ...over,
});
let nextId = 1;
const msg = (over: Partial<ChatMessage> = {}): ChatMessage => ({
  id: nextId++, uuid: 'u', authorUuid: 'p', authorName: 'Luis', authorInitials: 'LU', mine: false, kind: 'text', html: '<p>hola</p>',
  createdAt: '2026-10-15T10:00:00Z', edited: false, deleted: false, moderated: false, ...over,
});

type ApiMock = Record<'messages' | 'send' | 'typing' | 'buzz' | 'resolve' | 'edit' | 'remove' | 'react' | 'members' | 'references' | 'pins' | 'pin' | 'mute', Mock>;

function setup(over: Partial<ConversationSummary> = {}, apiOver: Partial<ApiMock> = {}, configOver: Partial<ChatConfig> = {}) {
  const api: ApiMock = {
    messages: vi.fn().mockResolvedValue({ messages: [], hasMore: false, readUpTo: null, readers: [] }),
    send: vi.fn(),
    typing: vi.fn().mockResolvedValue(undefined),
    buzz: vi.fn(),
    resolve: vi.fn().mockResolvedValue(summary({ kind: 'support', supportStatus: 'resolved' })),
    edit: vi.fn(),
    remove: vi.fn(),
    react: vi.fn(),
    members: vi.fn().mockResolvedValue([{ uuid: 'u-luis', name: 'Luis', initials: 'LU' }]),
    pins: vi.fn().mockResolvedValue({ pins: [], canPin: false }),
    pin: vi.fn(),
    mute: vi.fn(),
    references: vi.fn().mockImplementation(async (_uuid: string, type: string) =>
      type === ''
        ? { types: [{ key: 'task', label: 'Task', icon: 'task' }], references: [] }
        : { types: [], references: [{ type: 'task', id: '42', title: 'Deploy', url: '/t/42', subtitle: '', badge: '', tone: 'neutral' }] },
    ),
    ...apiOver,
  };
  const host: ThreadHost = {
    config: { i18n, endpoints: { page: '/chat/__uuid__' }, userUuid: 'me', locale: 'en', maxLength: 50, editWindowSeconds: 900, reactions: ['👍', '🎉'], isAgent: false, prefs: { sound: 'pop', buzz: true, presence: true }, ...configOver } as ChatConfig,
    api: api as unknown as ChatApi,
    templates: templates(),
    minimise: vi.fn(), close: vi.fn(), saveDraft: vi.fn(), draft: vi.fn().mockReturnValue('borrador'),
    messagesChanged: vi.fn(), read: vi.fn(), isMobile: vi.fn().mockReturnValue(false), conversationChanged: vi.fn(),
    replaceWith: vi.fn(), linkPreview: vi.fn().mockResolvedValue(null),
  };
  const view = new ThreadView(host, summary(over));
  document.body.append(view.element);
  const q = <T extends Element = HTMLElement>(selector: string) => view.element.querySelector<T>(selector) as T;
  return { view, host, api, q };
}

function setupWithDraft(draft: string) {
  const ctx = setup();
  ctx.view.element.remove();
  (ctx.host.draft as Mock).mockReturnValue(draft);
  const view = new ThreadView(ctx.host, summary());
  document.body.append(view.element);
  return { ...ctx, view, q: <T extends Element = HTMLElement>(selector: string) => view.element.querySelector<T>(selector) as T };
}

function scrolled(view: ThreadView, top: number, height = 1000, client = 300) {
  const body = view.element.querySelector('.nowo-chat-window__body') as HTMLElement;
  Object.defineProperty(body, 'scrollHeight', { configurable: true, value: height });
  Object.defineProperty(body, 'clientHeight', { configurable: true, value: client });
  body.scrollTop = top;
  return body;
}

describe('ThreadView', () => {
  beforeEach(() => {
    vi.useFakeTimers();
    Element.prototype.scrollTo = vi.fn();
    vi.stubGlobal('requestAnimationFrame', (cb: FrameRequestCallback) => {
      cb(0);
      return 1;
    });
  });
  afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
    document.body.replaceChildren();
    // @ts-expect-error test cleanup
    delete HTMLElement.prototype.animate;
  });

  it('renders the header, draft and summary states', () => {
    const { view, host, q } = setup({ peerOnline: true });
    expect(view.uuid).toBe('c1');
    expect(q('.nowo-chat-window__title').textContent).toBe('Luis');
    expect(q('.nowo-chat-window__subtitle').textContent).toBe('Online');
    expect(q<HTMLTextAreaElement>('.nowo-chat-composer__input').value).toBe('borrador');
    expect(view.element.getAttribute('aria-label')).toBe('Conversation with Luis');

    view.applySummary(summary({ peerOnline: false }));
    expect(q('.nowo-chat-window__subtitle').textContent).toBe('luis@x');
    view.applySummary(summary({ kind: 'support', supportStatus: 'resolved', subtitle: 's' }));
    expect(q('.nowo-chat-window__subtitle').textContent).toBe('Resolved');
    view.applySummary(summary({ kind: 'channel', subtitle: 'Channel', canSend: false }));
    expect(q('.nowo-chat-notice').textContent).toBe('Read only');
    expect(q<HTMLFormElement>('.nowo-chat-composer').hidden).toBe(true);
    expect(q<HTMLButtonElement>('.nowo-chat-window__buzz').hidden).toBe(true);
    view.focusComposer();
    view.applySummary(summary());
    view.focusComposer();
    expect(document.activeElement).toBe(q('.nowo-chat-composer__input'));

    q('.nowo-chat-window__identity').click();
    q<HTMLButtonElement>('[data-part="minimise"]').click();
    expect(host.minimise).toHaveBeenCalledWith('c1', true);
    view.element.dispatchEvent(new KeyboardEvent('keydown', { key: 'a' }));
    view.element.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
    expect(host.minimise).toHaveBeenCalledTimes(3);
    q<HTMLButtonElement>('.nowo-chat-window__actions .nowo-chat-icon-btn:last-child').click();
    q<HTMLButtonElement>('.nowo-chat-window__back').click();
    expect(host.close).toHaveBeenCalledTimes(2);
  });

  it('minimises with an unread badge and expands marking as read', () => {
    const { view, host, q } = setup({ unread: 120 });
    view.setMinimised(true);
    view.applySummary(summary({ unread: 120 }));
    expect(view.isMinimised).toBe(true);
    expect(q('.nowo-chat-badge [aria-hidden]').textContent).toBe('99+');
    view.merge([msg()], false);
    view.setMinimised(false);
    expect(q('.nowo-chat-badge').hidden).toBe(true);
    expect(host.read).toHaveBeenCalled();
  });

  it('hydrates from cache, loads, catches up and reports errors', async () => {
    const { view, api, host, q } = setup();
    view.hydrate(null);
    expect(q('.nowo-chat-thread').textContent).toBe('Loading');
    await view.catchUp();
    expect(api.messages).not.toHaveBeenCalled();

    const first = msg();
    api.messages.mockResolvedValueOnce({ messages: [first], hasMore: true, readUpTo: null, readers: [{ userUuid: 'p', name: 'Luis', messageId: first.id }] });
    await view.load();
    expect(view.lastId()).toBe(first.id);
    expect(host.messagesChanged).toHaveBeenCalledWith('c1', [first], true, []);

    // 1.26.1 (audit LN-I5): with messages shown, load() takes the server's newest page as the cursor's boundary.
    const second = msg();
    api.messages.mockResolvedValueOnce({ messages: [first, second], hasMore: false, readUpTo: 99, readers: [] });
    await view.load();
    expect(api.messages).toHaveBeenLastCalledWith('c1');
    expect(view.syncedId()).toBe(second.id);
    api.messages.mockResolvedValueOnce({ messages: [], hasMore: false, readUpTo: second.id, readers: [] });
    await view.catchUp();
    expect(api.messages).toHaveBeenLastCalledWith('c1', { after: second.id });

    // A cache painted before a gap: a newest page that does not overlap it replaces it.
    const cached = setup();
    const stale = msg();
    cached.view.hydrate({ messages: [stale], hasMore: false });
    expect(cached.q('.nowo-chat-msg')).not.toBeNull();
    expect(cached.view.syncedId()).toBe(0);
    msg();
    const fresh = [msg(), msg()];
    cached.api.messages.mockResolvedValueOnce({ messages: fresh, hasMore: true, readUpTo: null, readers: [] });
    await cached.view.load();
    expect([...cached.q('.nowo-chat-thread').querySelectorAll<HTMLElement>('.nowo-chat-msg[data-id]')].map((node) => Number(node.dataset.id))).toEqual(fresh.map((item) => item.id));
    expect(cached.view.syncedId()).toBe(fresh[1]?.id);
    // A cache the page overlaps is kept, and an empty conversation clears it.
    const overlapping = setup();
    const kept = msg();
    const newer = msg();
    overlapping.view.hydrate({ messages: [kept], hasMore: false });
    overlapping.api.messages.mockResolvedValueOnce({ messages: [kept, newer], hasMore: false, readUpTo: 5, readers: [] });
    await overlapping.view.load();
    expect(overlapping.view.lastId()).toBe(newer.id);
    const emptied = setup();
    emptied.view.hydrate({ messages: [msg()], hasMore: false });
    emptied.api.messages.mockResolvedValueOnce({ messages: [], hasMore: false, readUpTo: null, readers: [] });
    await emptied.view.load();
    expect(emptied.view.lastId()).toBe(0);
    // 1.26.2 (audit LN-D2-I1, probe P5): a cache holding a live message beyond a gap longer than one page. The newest
    // page reaches back past the cache's newest id but its first message is not cached: it replaces the cache, so no
    // hole stays in the middle.
    const holed = setup();
    holed.view.hydrate({ messages: [msg({ id: 1 }), msg({ id: 2 }), msg({ id: 3 }), msg({ id: 50 })], hasMore: false });
    holed.api.messages.mockResolvedValueOnce({ messages: [msg({ id: 48 }), msg({ id: 49 }), msg({ id: 50 })], hasMore: true, readUpTo: null, readers: [] });
    await holed.view.load();
    expect([...holed.q('.nowo-chat-thread').querySelectorAll<HTMLElement>('.nowo-chat-msg[data-id]')].map((node) => Number(node.dataset.id))).toEqual([48, 49, 50]);
    expect(holed.view.syncedId()).toBe(50);
    expect(holed.q('.nowo-chat-thread__more')).not.toBeNull();
    const failing = setup({}, { messages: vi.fn().mockRejectedValue(new Error('x')) });
    await failing.view.load();
    expect(failing.q('.nowo-chat-thread').textContent).toBe('Error');
  });

  it('renders days, groups, tombstones, buzz lines, receipts and the empty state', async () => {
    const { view, q } = setup();
    await view.load();
    expect(q('.nowo-chat-thread__empty').textContent).toContain('Start');
    const supportView = setup({ kind: 'support' });
    await supportView.view.load();
    expect(supportView.q('.nowo-chat-thread__empty').textContent).toContain('Help');

    const earlier = [
      msg({ createdAt: '2026-10-14T10:00:00Z' }),
      msg({ deleted: true }),
      msg({ deleted: true, moderated: true }),
      msg({ kind: 'buzz', html: '' }),
      msg({ kind: 'buzz', mine: true, html: '' }),
    ];
    const mine = msg({ mine: true, authorUuid: 'me', edited: true, html: '<p>mio</p>' });
    view.merge([...earlier, mine], false);
    expect(view.element.querySelectorAll('.nowo-chat-day')).toHaveLength(2);
    expect(q('.nowo-chat-bubble--deleted').textContent).toBe('Deleted');
    expect(view.element.querySelectorAll('.nowo-chat-bubble--deleted')[1]?.textContent).toBe('Moderated');
    expect(view.element.querySelectorAll('.nowo-chat-buzz-line')).toHaveLength(2);
    expect(q('.nowo-chat-buzz-line').textContent).toContain('Luis sent a buzz');
    expect(view.element.querySelector('.nowo-chat-msg__receipt')?.textContent).toBe(' ✓');
    view.readBy('p', 'Luis', mine.id);
    expect(q('.nowo-chat-msg__receipt.is-read')).not.toBeNull();
    view.readBy('p', 'Luis', 1);
    view.merge([msg({ kind: 'buzz', html: '' })], false);
    expect(q('.nowo-chat-buzz-line.is-new')).not.toBeNull();
  });

  it('1.29: shows the author badges of a message as text, also when realtime updates it', () => {
    const { view, q } = setup({ kind: 'channel' });
    const agent = msg({ uuid: 'b1', authorName: 'Deploy bot', authorBadges: [{ label: '<script>alert(1)</script>', variant: 'agent', title: '"><img src=x>' }] });
    view.merge([agent], false);
    const author = q('.nowo-chat-msg__author');
    expect(author.hidden).toBe(false);
    expect(author.textContent).toBe('Deploy bot <script>alert(1)</script>');
    expect(author.querySelector('script')).toBeNull();
    expect(author.querySelector('img')).toBeNull();
    expect(q('.nowo-chat-author-badge--agent').getAttribute('title')).toBe('"><img src=x>');

    // A message_updated event without the field: the badge goes.
    view.update({ ...agent, authorBadges: undefined, html: '<p>edited</p>' });
    expect(q('.nowo-chat-author-badge')).toBeNull();
    expect(q('.nowo-chat-msg__author').textContent).toBe('Deploy bot');

    // A malformed or unknown variant is dropped.
    view.merge([msg({ authorUuid: 'x', authorName: 'Eve', authorBadges: [{ label: 'Admin', variant: 'danger' as never, title: null }] })], false);
    expect(view.element.querySelectorAll('.nowo-chat-author-badge')).toHaveLength(0);
  });

  it('1.29: in a direct thread the name line appears only for an author with badges; never on own messages', () => {
    const { view } = setup();
    view.merge([msg({ uuid: 'd1' })], false);
    expect((view.element.querySelector('.nowo-chat-msg__author') as HTMLElement).hidden).toBe(true);
    view.merge([msg({ uuid: 'd2', authorUuid: 'bot', authorName: 'Deploy bot', authorBadges: [{ label: 'Agent', variant: 'agent', title: null }] })], false);
    const authors = [...view.element.querySelectorAll<HTMLElement>('.nowo-chat-msg__author')].filter((author) => !author.hidden);
    expect(authors.map((author) => author.textContent)).toEqual(['Deploy bot Agent']);

    view.merge([msg({ uuid: 'd3', mine: true, authorUuid: 'me', authorBadges: [{ label: 'Agent', variant: 'agent', title: null }] })], false);
    expect(view.element.querySelectorAll('.nowo-chat-msg--mine .nowo-chat-author-badge')).toHaveLength(0);
  });

  it('2.20: the "via agent" badge next to the name, or in the meta line when the name is hidden; also for the author', () => {
    const { view, q } = setup({ kind: 'channel' }, {}, { i18n: { ...i18n, 'origin.agent': 'via agent', 'origin.sr': 'By an agent (%label%)' }, originLabels: { import: 'Imported' } });
    const agent = msg({ uuid: 'o1', authorName: 'Ana', origin: 'mcp' });
    view.merge([agent], false);
    expect(q('.nowo-chat-msg__author').textContent).toBe('Ana via agentBy an agent (via agent)');
    expect(q('.nowo-chat-msg__author .nowo-chat-origin-badge').dataset.origin).toBe('mcp');
    view.update({ ...agent, origin: undefined, editedOrigin: 'import', html: '<p>edited</p>' });
    expect(view.element.querySelectorAll('.nowo-chat-origin-badge')).toHaveLength(1);
    expect(q('.nowo-chat-origin-badge [aria-hidden="true"]').textContent).toBe('Imported');
    view.update({ ...agent, deleted: true, html: '' });
    expect(q('.nowo-chat-origin-badge')).toBeNull();

    view.merge([msg({ uuid: 'o2', mine: true, authorUuid: 'me', origin: 'mcp' })], false);
    const mine = q('.nowo-chat-msg--mine');
    expect((mine.querySelector('.nowo-chat-msg__author') as HTMLElement).hidden).toBe(true);
    expect(mine.querySelector('.nowo-chat-origin-badge')).not.toBeNull();
    expect(mine.querySelector('.nowo-chat-origin-badge + time, .nowo-chat-origin-badge ~ time')).not.toBeNull();
    view.merge([msg({ uuid: 'o3', origin: 'Not A Slug' })], false);
    expect(view.element.querySelectorAll('.nowo-chat-origin-badge')).toHaveLength(1);
  });

  it('shows "Seen by" for the newest own message in channels', () => {
    const { view, q } = setup({ kind: 'channel' });
    const other = msg();
    view.merge([other], false);
    expect(q('.nowo-chat-msg__author').textContent).toBe('Luis');
    const own = msg({ mine: true });
    view.merge([own], false);
    expect(q('.nowo-chat-seen')).toBeNull();
    for (const name of ['A', 'B', 'C', 'D']) {
      view.readBy(name, name, own.id);
    }
    expect(q('.nowo-chat-seen').textContent).toBe('Seen by A, B, C +1');
    view.merge([msg()], false);
    expect(q('.nowo-chat-seen')).toBeNull();
  });

  it('drops the pending bubble when the HTTP confirmation lands before the realtime event', async () => {
    const { view, api, q } = setup();
    view.merge([msg({ html: '<p>earlier</p>' })], false);
    const input = q<HTMLTextAreaElement>('.nowo-chat-composer__input');
    api.send.mockResolvedValueOnce(msg({ mine: true, html: '<p>now</p>' }));
    input.value = 'now';
    input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter' }));
    await vi.runOnlyPendingTimersAsync();
    expect(view.element.querySelector('.nowo-chat-msg--pending')).toBeNull();
    expect(view.element.querySelectorAll('.nowo-chat-msg--mine')).toHaveLength(1);
  });

  describe('1.34.1: the realtime echo and the send response, in either order', () => {
    function deferred<T>() {
      let resolve!: (value: T) => void;
      let reject!: (reason: unknown) => void;
      const promise = new Promise<T>((ok, ko) => {
        resolve = ok;
        reject = ko;
      });
      return { promise, resolve, reject };
    }
    const pendingNodes = (view: ThreadView) => view.element.querySelectorAll('.nowo-chat-msg--pending');
    const sendText = async (q: ReturnType<typeof setup>['q'], text: string) => {
      const input = q<HTMLTextAreaElement>('.nowo-chat-composer__input');
      input.value = text;
      input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter' }));
      await vi.advanceTimersByTimeAsync(0);
    };

    it('an echo before the response: no "Sending" left and exactly one line for the message', async () => {
      const { view, api, q } = setup();
      view.merge([msg({ html: '<p>earlier</p>' })], false);
      const response = deferred<ChatMessage>();
      api.send.mockReturnValueOnce(response.promise);
      await sendText(q, 'now');
      expect(pendingNodes(view)).toHaveLength(1);
      const saved = msg({ mine: true, authorUuid: 'me', html: '<p>now</p>' });
      // The echo is viewer-neutral (no mentionsMe), the response is the viewer's copy: either way one line.
      view.merge([{ ...saved, mentionsMe: undefined }], true);
      response.resolve({ ...saved, mentionsMe: false });
      await vi.advanceTimersByTimeAsync(0);
      expect(pendingNodes(view)).toHaveLength(0);
      expect(view.element.textContent).not.toContain('Sending');
      expect(view.element.querySelectorAll(`.nowo-chat-msg[data-id="${saved.id}"]`)).toHaveLength(1);
    });

    it('an identical echo before the response (nothing to repaint) still drops the pending line', async () => {
      const { view, api, q } = setup();
      const response = deferred<ChatMessage>();
      api.send.mockReturnValueOnce(response.promise);
      await sendText(q, 'same');
      const saved = msg({ mine: true, authorUuid: 'me', html: '<p>same</p>' });
      view.merge([saved], true);
      expect(pendingNodes(view)).toHaveLength(1);
      response.resolve({ ...saved });
      await vi.advanceTimersByTimeAsync(0);
      expect(pendingNodes(view)).toHaveLength(0);
      expect(view.element.querySelectorAll(`.nowo-chat-msg[data-id="${saved.id}"]`)).toHaveLength(1);
    });

    it('an echo after the response renders no duplicate', async () => {
      const { view, api, q } = setup();
      const saved = msg({ mine: true, authorUuid: 'me', html: '<p>later</p>' });
      api.send.mockResolvedValueOnce(saved);
      await sendText(q, 'later');
      expect(pendingNodes(view)).toHaveLength(0);
      view.merge([{ ...saved }], true);
      // A reconnect / resync replaying it is the same id again.
      view.merge([{ ...saved }], false);
      expect(view.element.querySelectorAll(`.nowo-chat-msg[data-id="${saved.id}"]`)).toHaveLength(1);
      expect(view.element.querySelectorAll('.nowo-chat-msg--mine')).toHaveLength(1);
    });

    it('an echo, then a lost response (network error): delivered once, not failed', async () => {
      const { view, api, q } = setup();
      const response = deferred<ChatMessage>();
      api.send.mockReturnValueOnce(response.promise);
      await sendText(q, 'hola  **Ana**');
      const saved = msg({ mine: true, authorUuid: 'me', html: '<p>hola <strong>Ana</strong></p>' });
      // Someone else's message while ours is on its way is not ours.
      view.merge([msg({ html: '<p>hola Ana</p>' })], true);
      view.merge([saved], true);
      response.reject(new TypeError('Failed to fetch'));
      await vi.advanceTimersByTimeAsync(0);
      expect(pendingNodes(view)).toHaveLength(0);
      expect(view.element.querySelector('.nowo-chat-msg--failed')).toBeNull();
      expect(view.element.querySelectorAll(`.nowo-chat-msg[data-id="${saved.id}"]`)).toHaveLength(1);
    });

    it('an echo, then a refusal or an unmatched failure: the echo stays once and the pending line shows the error', async () => {
      const { view, api, q } = setup();
      const refused = deferred<ChatMessage>();
      api.send.mockReturnValueOnce(refused.promise);
      await sendText(q, 'uno');
      const echo = msg({ mine: true, authorUuid: 'me', html: '<p>uno</p>' });
      view.merge([echo], true);
      // A 4xx saved nothing: the echo is another tab's message, the send failed.
      refused.reject(new ChatApiError(429, 'rate_limited'));
      await vi.advanceTimersByTimeAsync(0);
      expect(view.element.querySelector('.nowo-chat-msg--failed')?.textContent).toContain('Slow down');
      expect(view.element.querySelectorAll(`.nowo-chat-msg[data-id="${echo.id}"]`)).toHaveLength(1);
      expect(view.element.textContent).not.toContain('Sending');

      // A network error whose text matches no echo stays failed too (never silently dropped).
      const lost = deferred<ChatMessage>();
      api.send.mockReturnValueOnce(lost.promise);
      await sendText(q, 'dos');
      view.merge([msg({ mine: true, authorUuid: 'me', html: '<p>otro</p>' })], true);
      lost.reject(new TypeError('Failed to fetch'));
      await vi.advanceTimersByTimeAsync(0);
      expect(view.element.querySelectorAll('.nowo-chat-msg--failed')).toHaveLength(2);
      expect(view.element.textContent).not.toContain('Sending');
    });

    it('two quick sends, echoes and responses interleaved: one line each, nothing pending', async () => {
      const { view, api, q } = setup();
      const first = deferred<ChatMessage>();
      const second = deferred<ChatMessage>();
      api.send.mockReturnValueOnce(first.promise).mockReturnValueOnce(second.promise);
      await sendText(q, 'a');
      await sendText(q, 'b');
      expect(pendingNodes(view)).toHaveLength(2);
      const a = msg({ mine: true, authorUuid: 'me', html: '<p>a</p>' });
      const b = msg({ mine: true, authorUuid: 'me', html: '<p>b</p>' });
      view.merge([a], true);
      view.merge([b], true);
      second.resolve({ ...b });
      await vi.advanceTimersByTimeAsync(0);
      expect(pendingNodes(view)).toHaveLength(1);
      expect(view.element.querySelector('.nowo-chat-msg--pending .nowo-chat-bubble')?.textContent).toBe('a');
      first.resolve({ ...a });
      await vi.advanceTimersByTimeAsync(0);
      expect(pendingNodes(view)).toHaveLength(0);
      expect([...view.element.querySelectorAll<HTMLElement>('.nowo-chat-msg--mine')].map((node) => Number(node.dataset.id))).toEqual([a.id, b.id]);
    });

    it('two quick sends with the same text: a lost response stays failed while the other is on its way', async () => {
      const { view, api, q } = setup();
      const first = deferred<ChatMessage>();
      const second = deferred<ChatMessage>();
      api.send.mockReturnValueOnce(first.promise).mockReturnValueOnce(second.promise);
      await sendText(q, 'ok');
      await sendText(q, 'ok');
      const echo = msg({ mine: true, authorUuid: 'me', html: '<p>ok</p>' });
      view.merge([echo], true);
      first.reject(new TypeError('Failed to fetch'));
      await vi.advanceTimersByTimeAsync(0);
      // Ambiguous (the echo may be the second send's): the first stays failed with its retry button.
      expect(view.element.querySelectorAll('.nowo-chat-msg--failed')).toHaveLength(1);
      second.resolve({ ...echo });
      await vi.advanceTimersByTimeAsync(0);
      expect(view.element.querySelectorAll('.nowo-chat-msg--sending, .nowo-chat-msg--pending:not(.nowo-chat-msg--failed)')).toHaveLength(0);
      expect(view.element.querySelectorAll(`.nowo-chat-msg[data-id="${echo.id}"]`)).toHaveLength(1);
    });
  });

  it('sends optimistically, confirms, and keeps failed messages with retry', async () => {
    const { view, api, host, q } = setup();
    const input = q<HTMLTextAreaElement>('.nowo-chat-composer__input');
    const confirmed = msg({ mine: true, html: '<p>hola</p>' });
    api.send.mockResolvedValueOnce(confirmed);
    input.value = '  hola  ';
    input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter' }));
    await vi.runOnlyPendingTimersAsync();
    expect(api.send).toHaveBeenCalledWith('c1', 'hola');
    expect(host.saveDraft).toHaveBeenCalledWith('c1', '');
    expect(view.element.querySelector('.nowo-chat-msg--pending')).toBeNull();

    for (const [code, text] of [['rate_limited', 'Slow down'], ['too_long', 'Max 50'], ['boom', 'Error']] as const) {
      api.send.mockRejectedValueOnce(new ChatApiError(400, code));
      input.value = 'otra';
      q<HTMLFormElement>('.nowo-chat-composer').dispatchEvent(new Event('submit', { cancelable: true }));
      await vi.runOnlyPendingTimersAsync();
      expect(view.element.querySelector('.nowo-chat-msg--failed')?.textContent).toContain(text);
      api.send.mockResolvedValueOnce(msg({ mine: true }));
      view.element.querySelector<HTMLButtonElement>('.nowo-chat-retry')?.click();
      await vi.runOnlyPendingTimersAsync();
    }
    api.send.mockRejectedValueOnce(new Error('network'));
    input.value = 'red';
    input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter' }));
    await vi.runOnlyPendingTimersAsync();
    expect(view.element.querySelector('.nowo-chat-msg--failed')?.textContent).toContain('Error');

    api.send.mockRejectedValueOnce(new ChatApiError(403, 'read_only'));
    input.value = 'ro';
    input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter' }));
    await vi.runOnlyPendingTimersAsync();
    expect(q<HTMLFormElement>('.nowo-chat-composer').hidden).toBe(true);

    // Nothing to send / read-only / too long / Shift+Enter.
    const fresh = setup();
    const freshInput = fresh.q<HTMLTextAreaElement>('.nowo-chat-composer__input');
    freshInput.value = '   ';
    freshInput.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter' }));
    freshInput.value = 'x'.repeat(60);
    freshInput.dispatchEvent(new Event('input'));
    expect(fresh.q('.nowo-chat-composer__counter').classList.contains('is-over')).toBe(true);
    freshInput.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter' }));
    freshInput.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', shiftKey: true }));
    expect(fresh.api.send).not.toHaveBeenCalled();
    const readOnly = setup({ canSend: false });
    readOnly.q<HTMLTextAreaElement>('.nowo-chat-composer__input').value = 'x';
    readOnly.q<HTMLFormElement>('.nowo-chat-composer').dispatchEvent(new Event('submit', { cancelable: true }));
    expect(readOnly.api.send).not.toHaveBeenCalled();
  });

  it('pings typing at most every 3 s and shows who is typing', async () => {
    const { view, api, q } = setup();
    const input = q<HTMLTextAreaElement>('.nowo-chat-composer__input');
    input.value = 'h';
    api.typing.mockRejectedValueOnce(new Error('offline'));
    input.dispatchEvent(new Event('input'));
    input.dispatchEvent(new Event('input'));
    await Promise.resolve();
    expect(api.typing).toHaveBeenCalledTimes(1);
    vi.advanceTimersByTime(3_100);
    input.dispatchEvent(new Event('input'));
    expect(api.typing).toHaveBeenCalledTimes(2);
    input.value = '';
    vi.advanceTimersByTime(3_100);
    input.dispatchEvent(new Event('input'));
    expect(api.typing).toHaveBeenCalledTimes(2);

    expect(view.typingLabel()).toBeNull();
    view.typingBy('p', 'Luis');
    expect(q('.nowo-chat-typing').textContent).toBe('Luis is typing');
    view.typingBy('p', 'Luis');
    view.typingBy('q', 'Ana');
    expect(view.typingLabel()).toBe('Luis and Ana are typing');
    view.typingBy('r', 'Eva');
    expect(view.typingLabel()).toBe('Several typing');
    view.merge([msg({ authorUuid: 'p' }), msg({ authorUuid: null })], false);
    expect(view.typingLabel()).toBe('Several typing'.replace('Several typing', 'Ana and Eva are typing'));
    vi.advanceTimersByTime(5_100);
    expect(q('.nowo-chat-typing').hidden).toBe(true);
  });

  it('buzzes with feedback, handles "too soon", and shakes on receipt', async () => {
    const animate = vi.fn();
    HTMLElement.prototype.animate = animate;
    const { view, api, q } = setup();
    api.buzz.mockResolvedValueOnce(msg({ kind: 'buzz', mine: true, html: '' }));
    q<HTMLButtonElement>('.nowo-chat-window__buzz').click();
    await vi.runOnlyPendingTimersAsync();
    expect(view.element.querySelector('.nowo-chat-buzz-line')).not.toBeNull();
    api.buzz.mockRejectedValueOnce(new ChatApiError(429, 'buzz_too_soon'));
    q<HTMLButtonElement>('.nowo-chat-window__buzz').click();
    await Promise.resolve();
    await Promise.resolve();
    expect(q('.nowo-chat-notice').textContent).toBe('Too soon');
    vi.advanceTimersByTime(3_100);
    expect(q('.nowo-chat-notice').hidden).toBe(true);
    api.buzz.mockRejectedValueOnce(new Error('other'));
    q<HTMLButtonElement>('.nowo-chat-window__buzz').click();
    await vi.runOnlyPendingTimersAsync();
    expect(q<HTMLButtonElement>('.nowo-chat-window__buzz').disabled).toBe(false);

    view.shake();
    expect(view.element.dataset.buzzedAt).toBeDefined();
    expect(animate.mock.calls.length).toBeGreaterThanOrEqual(4);
    vi.stubGlobal('matchMedia', () => ({ matches: true }));
    animate.mockClear();
    view.shake();
    expect(animate).toHaveBeenCalledTimes(2); // halo + bolt, no shake
    vi.unstubAllGlobals();
    // Without Web Animations: only the marker.
    // @ts-expect-error simulate an engine without element.animate
    delete HTMLElement.prototype.animate;
    view.shake();
    const readOnlyNotice = setup({ canSend: false });
    readOnlyNotice.api.buzz.mockRejectedValueOnce(new ChatApiError(429, 'buzz_too_soon'));
  });

  it('opens the emoji picker, inserts and closes on outside click or Escape', () => {
    const { q } = setup();
    const button = q<HTMLButtonElement>('.nowo-chat-composer__emoji');
    button.click();
    expect(q('.nowo-chat-emoji')).not.toBeNull();
    expect(button.getAttribute('aria-expanded')).toBe('true');
    q<HTMLButtonElement>('.nowo-chat-emoji__item').click();
    expect(q<HTMLTextAreaElement>('.nowo-chat-composer__input').value).toContain('😀');
    expect(q('.nowo-chat-emoji')).toBeNull();

    // Reopened after a pick: a click inside the panel keeps it open (no stale outside-click listener).
    button.click();
    q('.nowo-chat-emoji').click();
    expect(q('.nowo-chat-emoji')).not.toBeNull();
    document.body.click();
    expect(q('.nowo-chat-emoji')).toBeNull();

    button.click();
    q('.nowo-chat-emoji').dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
    expect(q('.nowo-chat-emoji')).toBeNull();
    button.click();
    button.click();
    expect(q('.nowo-chat-emoji')).toBeNull();
  });

  it('resolves support threads for admins', async () => {
    const { host, q } = setup({ kind: 'support', supportStatus: 'open' }, {}, { isAgent: true });
    const resolve = q<HTMLButtonElement>('.nowo-chat-window__resolve');
    expect(resolve.hidden).toBe(false);
    resolve.click();
    await vi.runOnlyPendingTimersAsync();
    expect(host.conversationChanged).toHaveBeenCalled();
    expect(resolve.disabled).toBe(false);
  });

  it('offers resolve on waiting tickets, renders the support panel and replaces the window with another ticket', async () => {
    const ticket = { uuid: 'c1', number: null, topic: null, topicLabel: 'No topic', status: 'open' as const, statusLabel: 'Open', requester: { uuid: 'me', name: 'Me' }, assignee: null, createdAt: '2026-10-15T10:00:00Z', lastMessageAt: '2026-10-15T10:00:00Z', resolvedAt: null, readOnly: false };
    const intake = { prompt: 'topic' as const, topics: [{ key: 'billing', label: 'Billing', icon: null }], resume: null, tickets: [ticket], resumeAfterDays: 7 };
    const conversation = vi.fn().mockResolvedValue(summary({ uuid: 'old', kind: 'support' }));
    const chooseTopic = vi.fn().mockResolvedValue({ conversation: summary({ kind: 'support', ticket: { ...ticket, number: 'SUP-000001' } }), messages: [msg({ kind: 'bot', authorName: 'Support assistant', html: '<p>Ticket opened</p>' })] });
    const { view, host, q } = setup({ kind: 'support', supportStatus: 'waiting', ticket, intake }, { conversation, chooseTopic } as unknown as Partial<ApiMock>, { isAgent: true });
    expect(q<HTMLButtonElement>('.nowo-chat-window__resolve').hidden).toBe(false);
    expect(q('.nowo-chat-support').hidden).toBe(false);
    q<HTMLButtonElement>('[data-topic="billing"]').click();
    await vi.runOnlyPendingTimersAsync();
    expect(host.conversationChanged).toHaveBeenCalled();
    expect(view.element.textContent).toContain('Ticket opened');
    q<HTMLButtonElement>('.nowo-chat-support__ticket-link').click();
    await vi.runOnlyPendingTimersAsync();
    expect(host.replaceWith).toHaveBeenCalledWith('c1', expect.objectContaining({ uuid: 'old' }));
    chooseTopic.mockRejectedValueOnce(new Error('x'));
    q<HTMLButtonElement>('[data-topic="billing"]').click();
    await vi.advanceTimersByTimeAsync(10);
    expect(q('.nowo-chat-notice').hidden).toBe(false);
  });

  it('keeps the reading position: new-messages divider, jump button, older pages', async () => {
    const { view, api, host, q } = setup();
    const first = msg();
    view.merge([first], false);
    scrolled(view, 100);
    const incoming = msg();
    view.merge([incoming], true);
    expect(q('.nowo-chat-unseen')).not.toBeNull();
    expect(q<HTMLButtonElement>('.nowo-chat-jump').hidden).toBe(false);
    expect(q('.nowo-chat-jump').textContent).toContain('New');
    expect(view.element.querySelector('.nowo-chat-window__live')?.textContent).toBe('Luis: hola');
    q<HTMLButtonElement>('.nowo-chat-jump').click();

    const body = scrolled(view, 700);
    body.dispatchEvent(new Event('scroll'));
    expect(host.read).toHaveBeenLastCalledWith('c1', incoming.id);

    // Older page on scroll near the top keeps the position.
    view.hydrate({ messages: [msg()], hasMore: true });
    api.messages.mockResolvedValueOnce({ messages: [msg({ id: 0 })], hasMore: false, readUpTo: null, readers: [] });
    scrolled(view, 10).dispatchEvent(new Event('scroll'));
    await vi.runOnlyPendingTimersAsync();
    expect(api.messages).toHaveBeenCalledWith('c1', { before: expect.any(Number) });
    api.messages.mockRejectedValueOnce(new Error('x'));
    view.hydrate({ messages: [msg()], hasMore: true });
    scrolled(view, 10).dispatchEvent(new Event('scroll'));
    await vi.runOnlyPendingTimersAsync();

    // Not near the bottom but no unseen: "Latest".
    scrolled(view, 0, 2000, 300);
    view.merge([msg({ mine: true })], false);
    scrolled(view, 0, 2000, 300).dispatchEvent(new Event('scroll'));
    view.merge([], false);
    const empty = setup({}, { messages: vi.fn().mockResolvedValue({ messages: [], hasMore: true, readUpTo: null, readers: [] }) });
    await empty.view.load();
    scrolled(empty.view, 0).dispatchEvent(new Event('scroll'));
    expect(empty.api.messages).toHaveBeenCalledTimes(1);

    // Hidden tab: no read receipts sent.
    Object.defineProperty(document, 'visibilityState', { configurable: true, value: 'hidden' });
    const hidden = setup();
    hidden.view.merge([msg()], false);
    expect(hidden.host.read).not.toHaveBeenCalled();
    Object.defineProperty(document, 'visibilityState', { configurable: true, value: 'visible' });
    view.markReadLocally(5);
  });

  it('patches receipts and the seen line in place, appends new lines and reports a failed resolve', async () => {
    const dm = setup();
    const own = msg({ mine: true });
    dm.view.merge([own], false);
    dm.view.readBy('p', 'Luis', own.id);
    expect(dm.q('.nowo-chat-msg__receipt.is-read')).not.toBeNull();
    dm.view.readBy('p', 'Luis', own.id - 1);
    // Full render with a known reader: receipts computed while building the bubbles.
    dm.view.hydrate({ messages: [own, msg({ mine: true })], hasMore: false });
    expect(dm.view.element.querySelectorAll('.nowo-chat-msg__receipt.is-read')).toHaveLength(1);

    const channel = setup({ kind: 'channel' });
    const first = msg({ mine: true });
    channel.view.merge([first], false);
    channel.view.readBy('a', 'Ana', first.id);
    expect(channel.q('.nowo-chat-seen').textContent).toBe('Seen by Ana');
    channel.view.readBy('b', 'Bea', first.id);
    expect(channel.q('.nowo-chat-seen').textContent).toBe('Seen by Ana, Bea');
    // Appending (fast path) keeps / recomputes the seen line; a newer own message without readers drops it.
    const second = msg({ mine: true, createdAt: '2026-10-15T10:01:00Z' });
    channel.view.merge([second], false);
    expect(channel.q('.nowo-chat-seen')).toBeNull();
    channel.view.readBy('a', 'Ana', second.id);
    expect(channel.q('.nowo-chat-seen').textContent).toBe('Seen by Ana');
    const third = msg({ mine: true, createdAt: '2026-10-15T10:02:00Z' });
    channel.view.readBy('a', 'Ana', third.id + 1);
    channel.view.merge([third], false);
    expect(channel.q('.nowo-chat-seen').textContent).toBe('Seen by Ana');
    // Seen line inserted before a pending message.
    channel.api.send.mockReturnValueOnce(new Promise(() => undefined));
    const input = channel.q<HTMLTextAreaElement>('.nowo-chat-composer__input');
    input.value = 'pendiente';
    input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter' }));
    await Promise.resolve();
    channel.q('.nowo-chat-seen').remove();
    channel.view.readBy('z', 'Zoe', third.id);
    expect(channel.q('.nowo-chat-seen').nextElementSibling?.classList.contains('nowo-chat-msg--pending')).toBe(true);

    const support = setup({ kind: 'support', supportStatus: 'open' }, { resolve: vi.fn().mockRejectedValue(new Error('x')) }, { isAgent: true });
    support.q<HTMLButtonElement>('.nowo-chat-window__resolve').click();
    for (let i = 0; i < 5; i += 1) {
      await Promise.resolve();
    }
    expect(support.q('.nowo-chat-notice').textContent).toBe('Error');
    support.view.focusHeader();
    expect(document.activeElement).toBe(support.q('.nowo-chat-window__identity'));
  });


  it('shows link previews the application returns, up to three per message', async () => {
    const links = '<p><a href="/issues/1">a</a> <a href="/issues/2">b</a> <a href="/issues/1">again</a> <a href="/x">c</a> <a href="/y">d</a></p>';
    const message = msg({ html: links });
    const gone = msg({ html: '', deleted: true });
    const { view, host, q } = setup({}, { messages: vi.fn().mockResolvedValue({ messages: [message, gone], hasMore: false, readUpTo: null, readers: [] }) }, { linkPreviews: true });
    (host.linkPreview as Mock).mockImplementation(async (url: string) => (url === '/issues/1' ? { title: 'Checkout crash', subtitle: 'Acme · error', badge: 'Open' } : null));
    await view.load();
    await Promise.resolve();
    await Promise.resolve();
    expect((host.linkPreview as Mock).mock.calls.map((call) => call[0])).toEqual(['/issues/1', '/issues/2', '/x']);
    const card = q<HTMLAnchorElement>('.nowo-chat-preview');
    expect(card.getAttribute('href')).toBe('/issues/1');
    expect(card.textContent).toContain('Checkout crash');
    expect(card.querySelector<HTMLElement>('[data-part="badge"]')?.textContent).toBe('Open');
    expect(view.element.querySelectorAll('.nowo-chat-preview')).toHaveLength(1);
    expect(view.element.querySelector<HTMLElement>(`[data-id="${gone.id}"] [data-part="previews"]`)?.hidden).toBe(true);
  });

  it('asks for no previews when the application has none', async () => {
    const { view, host } = setup({}, { messages: vi.fn().mockResolvedValue({ messages: [msg({ html: '<p><a href="/x">x</a></p>' })], hasMore: false, readUpTo: null, readers: [] }) });
    await view.load();
    expect(host.linkPreview).not.toHaveBeenCalled();
  });

  it('shows where a support request comes from', () => {
    const { q, view } = setup({ kind: 'support', supportStatus: 'open', supportContext: { url: '/projects/x/issues/9', label: 'Issue #9' } });
    const chip = q<HTMLAnchorElement>('.nowo-chat-window__context');
    expect(chip.hidden).toBe(false);
    expect(chip.textContent).toContain('Issue #9');
    expect(chip.getAttribute('href')).toBe('/projects/x/issues/9');
    view.applySummary(summary({ kind: 'support', supportStatus: 'open', supportContext: { label: 'Dashboard' } }));
    expect(chip.hasAttribute('href')).toBe(false);
    view.applySummary(summary({ kind: 'support', supportStatus: 'open', supportContext: { url: '/settings' } }));
    expect(chip.textContent).toContain('/settings');
    view.applySummary(summary({ kind: 'direct', supportContext: { label: 'ignored' } }));
    expect(chip.hidden).toBe(true);
    view.applySummary(summary({ kind: 'support', supportStatus: 'open' }));
    expect(chip.hidden).toBe(true);
  });

  it('fills a context chip that is not a link (custom template)', () => {
    const { q, view } = setup({ kind: 'support', supportStatus: 'open' });
    const anchor = q('.nowo-chat-window__context');
    const chip = document.createElement('span');
    chip.dataset.part = 'context';
    chip.append(...anchor.childNodes);
    anchor.replaceWith(chip);
    view.applySummary(summary({ kind: 'support', supportStatus: 'open', supportContext: { url: '/x', label: 'Issue #1' } }));
    expect(chip.hidden).toBe(false);
    expect(chip.textContent).toContain('Issue #1');
    expect(chip.hasAttribute('href')).toBe(false);
  });

  it('covers the rarer paths: known messages, halo over a shadow, read-only notice, older page loading, new day, tall and nearly full composer', async () => {
    const { view, api, q } = setup();
    // A message merged twice (another tab, then a poll) is replaced, not duplicated.
    const first = msg({ createdAt: '2026-10-15T10:00:00Z' });
    view.merge([first], false);
    view.merge([{ ...first, html: '<p>again</p>' }], false);
    expect(view.element.querySelectorAll('.nowo-chat-msg')).toHaveLength(1);
    expect(q('.nowo-chat-bubble').textContent).toBe('again');

    // A message on the next day is appended with its own day separator.
    view.merge([msg({ createdAt: '2026-10-16T10:00:00Z' })], false);
    expect(view.element.querySelectorAll('.nowo-chat-day')).toHaveLength(2);

    // The halo keeps the window's own shadow.
    const animate = vi.fn();
    HTMLElement.prototype.animate = animate;
    vi.spyOn(window, 'getComputedStyle').mockReturnValue({ getPropertyValue: () => '', boxShadow: '0 1px 2px red' } as unknown as CSSStyleDeclaration);
    view.shake();
    expect(JSON.stringify(animate.mock.calls)).toContain(', 0 1px 2px red');
    vi.mocked(window.getComputedStyle).mockRestore();

    // While an older page loads, a re-render shows the "Loading" row.
    api.messages.mockReturnValueOnce(new Promise(() => undefined));
    view.hydrate({ messages: [msg()], hasMore: true });
    scrolled(view, 10).dispatchEvent(new Event('scroll'));
    view.hydrate({ messages: [msg()], hasMore: true });
    expect(q('.nowo-chat-thread__more').textContent).toBe('Loading');

    // The composer grows up to its maximum, then scrolls; the counter announces the last 20 characters.
    const input = q<HTMLTextAreaElement>('.nowo-chat-composer__input');
    Object.defineProperty(input, 'scrollHeight', { configurable: true, value: 300 });
    input.value = 'x'.repeat(35);
    input.dispatchEvent(new Event('input'));
    expect(input.style.overflowY).toBe('auto');
    expect(q('[data-part="counter-announce"]').textContent).toBe('15');

    // A failed action on a read-only thread restores the read-only notice.
    const readOnly = setup({ kind: 'support', supportStatus: 'open', canSend: false }, { resolve: vi.fn().mockRejectedValue(new Error('x')) }, { isAgent: true });
    readOnly.q<HTMLButtonElement>('.nowo-chat-window__resolve').click();
    for (let i = 0; i < 5; i += 1) {
      await Promise.resolve();
    }
    expect(readOnly.q('.nowo-chat-notice').textContent).toBe('Error');
    vi.advanceTimersByTime(3_000);
    expect(readOnly.q('.nowo-chat-notice').textContent).toBe('Read only');
    expect(readOnly.q('.nowo-chat-notice').hidden).toBe(false);
  });

  it('mentions members: @ opens the list, Enter picks instead of sending, the token is sent and drafts keep it', async () => {
    const { view, api, host, q } = setup({ kind: 'channel' }, {}, {});
    (host.draft as Mock).mockReturnValue('');
    const input = q<HTMLTextAreaElement>('.nowo-chat-composer__input');
    input.value = 'hi @lu';
    input.setSelectionRange(6, 6);
    input.dispatchEvent(new Event('input'));
    await vi.advanceTimersByTimeAsync(200);
    expect(api.members).toHaveBeenCalledWith('c1', 'lu');
    input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', cancelable: true }));
    expect(api.send).not.toHaveBeenCalled();
    expect(input.value).toBe('hi @Luis ');
    await vi.advanceTimersByTimeAsync(600);
    expect(host.saveDraft).toHaveBeenLastCalledWith('c1', 'hi @[Luis](u-luis) ');

    api.send.mockReturnValueOnce(new Promise(() => undefined));
    input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', cancelable: true }));
    expect(api.send).toHaveBeenCalledWith('c1', 'hi @[Luis](u-luis)');
    expect(view.element.querySelector('.nowo-chat-msg--pending .nowo-chat-bubble')?.textContent).toBe('hi @Luis');

    // A restored draft shows names, not tokens.
    expect(setupWithDraft('@[Ana](u-ana) hola').q<HTMLTextAreaElement>('.nowo-chat-composer__input').value).toBe('@Ana hola');
  });

  it('sends with Ctrl/Cmd+Enter when the user chose it, and shows the peer status in the header (1.10)', async () => {
    const { view, api, host, q } = setup(
      { peerOnline: true, peerStatus: 'dnd', peerStatusText: 'Focus', peerStatusEmoji: '🎧' },
      { members: vi.fn().mockResolvedValue([{ uuid: 'u-luis', name: 'Luis', initials: 'LU', status: 'away', statusText: 'Lunch', statusEmoji: null }]) },
      { i18n: { ...i18n, status_dnd: 'Do not disturb', composer_hint_ctrl: 'Ctrl+Enter to send' }, prefs: { sound: 'pop', buzz: true, presence: true, sendKey: 'ctrl_enter' } },
    );
    expect(q('[data-part="subtitle"]').textContent).toBe('Do not disturb · 🎧 Focus');
    expect(view.element.dataset.peerStatus).toBe('dnd');
    expect(q('.nowo-chat-avatar.is-status-dnd')).not.toBeNull();
    expect(q('.nowo-chat-composer__hint').textContent).toBe('Ctrl+Enter to send');
    (host.draft as Mock).mockReturnValue('');
    const input = q<HTMLTextAreaElement>('.nowo-chat-composer__input');
    input.value = 'line one';
    input.dispatchEvent(new Event('input'));
    input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', cancelable: true }));
    expect(api.send).not.toHaveBeenCalled();
    api.send.mockReturnValueOnce(new Promise(() => undefined));
    input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', ctrlKey: true, cancelable: true }));
    expect(api.send).toHaveBeenCalledTimes(1);
    input.dispatchEvent(new KeyboardEvent('keydown', { key: 'a' }));

    // Back to Enter: the template's own hint returns; available reads "Online", offline with text shows the text.
    host.config.prefs.sendKey = 'enter';
    view.applySummary(summary({ peerOnline: true, peerStatus: 'available' }));
    expect(q('.nowo-chat-composer__hint').textContent).not.toBe('Ctrl+Enter to send');
    expect(q('[data-part="subtitle"]').textContent).toBe('Online');
    view.applySummary(summary({ peerStatus: 'offline', peerStatusText: 'On holiday', peerStatusEmoji: null }));
    expect(q('[data-part="subtitle"]').textContent).toBe('On holiday');
    view.applySummary(summary({ kind: 'channel', peerUuid: null }));
    q('.nowo-chat-composer__hint').remove();
    view.applySendKey();

    // The @mention list shows the members' statuses.
    input.value = '@lu';
    input.setSelectionRange(3, 3);
    input.dispatchEvent(new Event('input'));
    await vi.advanceTimersByTimeAsync(200);
    expect(view.element.querySelector('.nowo-chat-mention-option[data-status="away"] .nowo-chat-status-dot--away')).not.toBeNull();
    expect(view.element.querySelector('.nowo-chat-mention-option__status')?.textContent).toBe('Lunch');
  });

  it('pins: the bar shows the latest pin, jumps to it (loading older pages), lists all with Unpin; pinned lines (1.10)', async () => {
    const old = msg({ id: 5, uuid: 'old', html: '<p>deploy key in the vault</p>', pinned: true });
    const recent = msg({ id: 40, uuid: 'recent', html: '<p>release at 5</p>', pinned: true });
    const line = msg({ id: 41, uuid: 'line', kind: 'pin', html: '', pinnedMessage: 'recent', authorName: 'Luis' });
    const lost = msg({ id: 2, uuid: 'lost', html: '<p>gone</p>', pinned: true });
    const pinsI18n = { ...i18n, pin: 'Pin', unpin: 'Unpin', pinned_all: 'All pinned (%count%)', pinned_line: '%name% pinned a message', pinned_show: 'Show %text%', pinned_gone: 'Gone', too_many_pins: 'Too many' };
    const { view, api, q } = setup(
      { canPin: true },
      {
        messages: vi.fn().mockResolvedValueOnce({ messages: [recent, line], hasMore: true, readUpTo: null, readers: [] }).mockResolvedValueOnce({ messages: [old], hasMore: false, readUpTo: null, readers: [] }),
        pins: vi.fn().mockResolvedValue({ pins: [recent, old], canPin: true }),
      },
      { i18n: pinsI18n, endpoints: { page: '/chat/__uuid__', pins: '/pins/__uuid__' } as ChatConfig['endpoints'] },
    );
    Element.prototype.scrollIntoView = vi.fn();
    await view.load();
    await view.loadPins();
    const bar = q('[data-testid="nowo-chat-pins"]');
    expect(bar.hidden).toBe(false);
    // The visible excerpt is the accessible name (no aria-label that hides it, WCAG 2.5.3).
    expect(bar.querySelector('.nowo-chat-pins__latest')?.hasAttribute('aria-label')).toBe(false);
    expect(bar.querySelector('.nowo-chat-pins__text')?.textContent).toBe('Luis: release at 5');
    expect(q('.nowo-chat-pin-line').textContent).toContain('Luis pinned a message');
    q<HTMLElement>('.nowo-chat-pin-line').click();
    bar.querySelector<HTMLButtonElement>('.nowo-chat-pins__latest')?.click();
    bar.querySelector<HTMLButtonElement>('.nowo-chat-pins__all')?.click();
    expect(bar.querySelector('.nowo-chat-pins__list')?.hasAttribute('hidden')).toBe(false);
    bar.querySelector<HTMLButtonElement>('.nowo-chat-pins__all')?.click();
    // Jump to an older pin: the previous page loads first, then the message is highlighted.
    (bar.querySelectorAll<HTMLButtonElement>('.nowo-chat-pins__jump')[1] as HTMLButtonElement).click();
    await vi.waitFor(() => expect(view.element.querySelector('[data-id="5"].is-highlighted')).not.toBeNull());
    vi.advanceTimersByTime(2_100);
    await view.jumpTo(lost);
    expect(q('[data-part="notice"]').textContent).toBe('Gone');

    // The message action pins / unpins; the server's limit and errors become a notice.
    const pinAction = view.element.querySelector<HTMLButtonElement>('[data-id="40"] [data-part="pin"]') as HTMLButtonElement;
    expect(pinAction.hidden).toBe(false);
    expect(pinAction.getAttribute('aria-label')).toBe('Unpin');
    api.pin.mockResolvedValueOnce({ pins: [old], canPin: true });
    pinAction.click();
    await vi.waitFor(() => expect(api.pin).toHaveBeenCalledWith('c1', 'recent', false));
    api.pin.mockRejectedValueOnce(new ChatApiError(422, 'too_many_pins')).mockRejectedValueOnce(new Error('x'));
    view.element.querySelector<HTMLButtonElement>('[data-id="40"] [data-part="pin"]')?.click();
    await vi.waitFor(() => expect(q('[data-part="notice"]').textContent).toBe('Too many'));
    view.element.querySelector<HTMLButtonElement>('[data-id="40"] [data-part="pin"]')?.click();
    await vi.waitFor(() => expect(api.pin).toHaveBeenCalledTimes(3));
    bar.querySelector<HTMLButtonElement>('.nowo-chat-pins__unpin')?.click();

    // Without the right: no Unpin, no action; no pins: no bar; a failed load keeps it.
    api.pins.mockResolvedValueOnce({ pins: [old], canPin: false }).mockResolvedValueOnce({ pins: [], canPin: false }).mockRejectedValueOnce(new Error('x'));
    await view.loadPins();
    expect(bar.querySelector('.nowo-chat-pins__unpin')).toBeNull();
    expect(view.element.querySelector<HTMLButtonElement>('[data-id="40"] [data-part="pin"]')?.hidden).toBe(true);
    await view.loadPins();
    expect(bar.hidden).toBe(true);
    await view.loadPins();
    view.applySummary(summary({ canPin: true }));
  });

  it('composer tools, automatic replies and quick replies (1.11)', async () => {
    window.localStorage.removeItem('nowo-chat-format-toolbar');
    const quick = vi.fn().mockRejectedValueOnce(new Error('x')).mockResolvedValue([{ id: 1, title: 'Thanks', body: 'Thanks a lot' }]);
    const { view, q } = setup(
      {},
      { messages: vi.fn().mockResolvedValue({ messages: [msg({ id: 9, kind: 'auto', html: '<p>Away</p>' })], hasMore: false, readUpTo: null, readers: [] }) },
      { i18n: { ...i18n, auto_reply_marker: 'Automatic reply' }, endpoints: { page: '/chat/__uuid__', quickReplies: '/q' } as ChatConfig['endpoints'] },
    );
    (view as unknown as { host: { api: Record<string, unknown> } }).host.api.quickReplies = quick;
    await view.load();
    expect(q('.nowo-chat-msg--auto .nowo-chat-msg__auto').textContent).toBe('Automatic reply');
    expect(q('.nowo-chat-msg--auto [data-part="actions"]').hidden).toBe(true);

    const toggle = q<HTMLButtonElement>('[data-part="format-toggle"]');
    const toolbar = q('[data-part="format-toolbar"]');
    expect(toolbar.hidden).toBe(true);
    toggle.click();
    expect(toolbar.hidden).toBe(false);
    expect(window.localStorage.getItem('nowo-chat-format-toolbar')).toBe('1');
    const input = q<HTMLTextAreaElement>('.nowo-chat-composer__input');
    input.value = 'hi';
    input.setSelectionRange(0, 2);
    q<HTMLButtonElement>('[data-format="bold"]').click();
    expect(input.value).toBe('**hi**');
    input.dispatchEvent(new KeyboardEvent('keydown', { key: 'i', ctrlKey: true, cancelable: true }));
    expect(input.value).toBe('**_hi_**');
    q<HTMLButtonElement>('[data-format="help"]').click();
    expect(q('[data-part="format-help"]')).not.toBeNull();
    q<HTMLButtonElement>('[data-format="help"]').click();
    expect(q('[data-part="format-help"]')).toBeNull();
    toggle.click();
    expect(toolbar.hidden).toBe(true);

    q<HTMLButtonElement>('[data-part="quick-replies"]').click();
    await vi.waitFor(() => expect(q('[data-part="notice"]').hidden).toBe(false));
    q<HTMLButtonElement>('[data-part="quick-replies"]').click();
    q<HTMLButtonElement>('[data-part="quick-replies"]').click();
    await vi.waitFor(() => expect(q('.nowo-chat-quick__use')).not.toBeNull());
    input.value = '';
    q<HTMLButtonElement>('.nowo-chat-quick__use').click();
    expect(input.value).toBe('Thanks a lot');

    // A remembered toolbar opens at once; without the endpoint, no quick replies; no storage, no failure.
    window.localStorage.setItem('nowo-chat-format-toolbar', '1');
    const second = setup();
    expect(second.q('[data-part="format-toolbar"]').hidden).toBe(false);
    expect(second.q('[data-part="quick-replies"]')).toBeNull();
    const spy = vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => {
      throw new Error('blocked');
    });
    const setSpy = vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
      throw new Error('blocked');
    });
    const third = setup();
    third.q<HTMLButtonElement>('[data-part="format-toggle"]').click();
    expect(third.q('[data-part="format-toolbar"]').hidden).toBe(false);
    spy.mockRestore();
    setSpy.mockRestore();
    window.localStorage.removeItem('nowo-chat-format-toolbar');
  });

  it('references items: / opens the commands, a picked task is sent as a token and drafts keep it', async () => {
    const { view, api, host, q } = setup({ kind: 'channel' }, {}, { references: true });
    (host.draft as Mock).mockReturnValue('');
    const input = q<HTMLTextAreaElement>('.nowo-chat-composer__input');
    input.value = '/';
    input.setSelectionRange(1, 1);
    input.dispatchEvent(new Event('input'));
    await vi.advanceTimersByTimeAsync(200);
    expect(api.references).toHaveBeenCalledWith('c1', '', '');
    expect(view.element.querySelector('.nowo-chat-ref-list [data-command="task"] svg')).not.toBeNull();
    input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', cancelable: true }));
    expect(input.value).toBe('/task ');
    await vi.advanceTimersByTimeAsync(200);
    expect(api.references).toHaveBeenLastCalledWith('c1', 'task', '');
    input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', cancelable: true }));
    expect(api.send).not.toHaveBeenCalled();
    expect(input.value).toBe('#Deploy ');
    await vi.advanceTimersByTimeAsync(600);
    expect(host.saveDraft).toHaveBeenLastCalledWith('c1', '#[Deploy](task:42) ');

    api.send.mockReturnValueOnce(new Promise(() => undefined));
    input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', cancelable: true }));
    expect(api.send).toHaveBeenCalledWith('c1', '#[Deploy](task:42)');
    expect(view.element.querySelector('.nowo-chat-msg--pending .nowo-chat-bubble')?.textContent).toBe('#Deploy');

    // A restored draft shows titles, not tokens; without providers the picker is not bound.
    const restored = setupWithDraft('#[Deploy](task:42) hola');
    expect(restored.q<HTMLTextAreaElement>('.nowo-chat-composer__input').value).toBe('#[Deploy](task:42) hola');
    expect(restored.view.element.querySelector('.nowo-chat-ref-list')).toBeNull();
    const enabled = setup({}, {}, { references: true });
    enabled.view.element.remove();
    (enabled.host.draft as Mock).mockReturnValue('#[Deploy](task:42) hola');
    const view2 = new ThreadView(enabled.host, summary());
    expect(view2.element.querySelector<HTMLTextAreaElement>('.nowo-chat-composer__input')?.value).toBe('#Deploy hola');
  });

  it('renders the icons of reference cards in a message', async () => {
    const { view } = setup();
    view.merge([msg({ html: '<p><a class="nowo-chat-ref" href="/t/1"><span class="nowo-chat-ref__icon" data-icon="task" data-icon-size="14"></span><span class="nowo-chat-ref__title">Deploy</span></a></p>' })], false);
    expect(view.element.querySelector('.nowo-chat-ref__icon svg')?.getAttribute('width')).toBe('14');
  });

  it('highlights messages that mention the viewer and marks their chips', async () => {
    const chip = (uuid: string, name: string) => `<p><span class="nowo-chat-mention" data-mention="${uuid}">@${name}</span> hi</p>`;
    const forMe = msg({ html: chip('me', 'Me'), mentions: [{ uuid: 'me', name: 'Me' }] });
    const forOther = msg({ html: chip('x', 'X'), mentions: [{ uuid: 'x', name: 'X' }] });
    const mine = msg({ mine: true, authorUuid: 'me', html: chip('x', 'X'), mentions: [{ uuid: 'me', name: 'Me' }] });
    const { view } = setup({ kind: 'channel' }, { messages: vi.fn().mockResolvedValue({ messages: [forMe, forOther, mine], hasMore: false, readUpTo: null, readers: [] }) });
    await view.load();
    const line = (id: number) => view.element.querySelector<HTMLElement>(`[data-id="${id}"]`) as HTMLElement;
    expect(line(forMe.id).classList.contains('nowo-chat-msg--mentioned')).toBe(true);
    expect(line(forMe.id).querySelector('.nowo-chat-mention')?.classList.contains('is-me')).toBe(true);
    expect(line(forOther.id).classList.contains('nowo-chat-msg--mentioned')).toBe(false);
    expect(line(mine.id).classList.contains('nowo-chat-msg--mentioned')).toBe(false);
  });

    describe('edit, delete and reactions', () => {
    const now = new Date('2026-10-15T10:05:00Z');
    async function loaded(messages: ChatMessage[], over: Partial<ConversationSummary> = {}, configOver: Partial<ChatConfig> = {}) {
      vi.setSystemTime(now);
      const ctx = setup(over, { messages: vi.fn().mockResolvedValue({ messages, hasMore: false, readUpTo: null, readers: [] }) }, configOver);
      await ctx.view.load();
      const article = (id: number) => ctx.view.element.querySelector<HTMLElement>(`[data-id="${id}"]`) as HTMLElement;
      const action = (id: number, name: string) => article(id).querySelector<HTMLButtonElement>(`[data-part="${name}"]`) as HTMLButtonElement;
      return { ...ctx, article, action };
    }

    it('offers the actions that apply to each message', async () => {
      const mine = msg({ mine: true, authorUuid: 'me', uuid: 'mine' });
      const old = msg({ mine: true, authorUuid: 'me', createdAt: '2026-10-15T09:00:00Z' });
      const theirs = msg({ uuid: 'theirs' });
      const gone = msg({ deleted: true });
      const { action, article } = await loaded([old, mine, theirs, gone]);
      expect(action(mine.id, 'edit').hidden).toBe(false);
      expect(action(mine.id, 'delete').hidden).toBe(false);
      expect(action(old.id, 'edit').hidden).toBe(true);
      expect(action(old.id, 'delete').hidden).toBe(true);
      expect(action(theirs.id, 'edit').hidden).toBe(true);
      expect(action(theirs.id, 'react').hidden).toBe(false);
      expect(article(gone.id).querySelector<HTMLElement>('[data-part="actions"]')?.hidden).toBe(true);
    });

    it('never offers deleting someone else\'s message, not even to agents', async () => {
      const theirs = msg();
      const channel = await loaded([theirs], { kind: 'channel' }, { isAgent: true });
      expect(channel.action(theirs.id, 'delete').hidden).toBe(true);
      document.body.replaceChildren();
      const direct = await loaded([msg({ id: theirs.id + 100 })], {}, { isAgent: true, reactions: [] });
      expect(direct.action(theirs.id + 100, 'delete').hidden).toBe(true);
      expect(direct.action(theirs.id + 100, 'react').hidden).toBe(true);
    });

    describe('1.35: the richer message menu', () => {
      const menuConfig = {
        order: ['reply', 'quote', 'copy_text', 'copy_link', 'save', 'mark_unread', 'pin', 'info', 'edit', 'delete'],
        items: { reply: true, quote: true, copy_text: true, copy_link: true, save: true, mark_unread: true, pin: true, info: true, edit: true, delete: true },
        quick: ['👍', '❤️', '😂', '😮', '😢', '🙏'],
        picker: true,
        quoteMaxLength: 40,
        saveDockEntry: true,
      };
      const strings = { ...i18n, pin: 'Pin', unpin: 'Unpin', save_message: 'Save for later', unsave_message: 'Remove from saved', quote_wrote: '%name% wrote:', text_copied: 'Text copied', saved_done: 'Saved', unsaved_done: 'Unsaved', marked_unread: 'Marked unread', too_many_saved: 'Too many', not_savable: 'Not savable', info_title: 'Info', info_close: 'Close', info_read_count: '%read% of %total%', info_not_read: 'Not read', info_read: 'Read', info_read_at: 'Read %time%', info_edited: 'Edited %time%', info_times_hidden: 'Hidden times' };
      const endpoints = {
        page: '/chat/__uuid__',
        messageLink: '/l/__uuid__/__message__',
        save: '/s/__uuid__/__message__',
        unread: '/u/__uuid__/__message__',
        info: '/i/__uuid__/__message__',
      };
      const full = { i18n: strings, endpoints, menu: menuConfig } as unknown as Partial<ChatConfig>;
      const item = (article: HTMLElement, name: string) => article.querySelector<HTMLAnchorElement>(`[data-part="menu-${name}"]`) as HTMLAnchorElement;
      const names = ['reply', 'quote', 'copy-text', 'copy-link', 'save', 'mark-unread', 'pin', 'info', 'edit', 'delete'];
      const shown = (article: HTMLElement) => names.filter((name) => item(article, name) !== null && !item(article, name).hidden);
      const separators = (article: HTMLElement) => [...article.querySelectorAll<HTMLElement>('[data-part="menu-separator"]')].filter((sep) => !sep.hidden).length;

      it('offers the 1.35 items by configuration, endpoint and the viewer, with tidy separators', async () => {
        const mine = msg({ mine: true, authorUuid: 'me', uuid: 'mine' });
        const theirs = msg({ uuid: 'theirs' });
        const ctx = await loaded([mine, theirs], { canPin: true }, full);
        expect(shown(ctx.article(theirs.id))).toEqual(['reply', 'quote', 'copy-text', 'copy-link', 'save', 'mark-unread', 'pin']);
        // Own message: no "Mark unread", but info (own messages only) and edit / delete.
        expect(shown(ctx.article(mine.id))).toEqual(['reply', 'quote', 'copy-text', 'copy-link', 'save', 'pin', 'info', 'edit', 'delete']);
        expect(separators(ctx.article(mine.id))).toBe(4);
        expect(separators(ctx.article(theirs.id))).toBe(2);
        // Quick reactions: every configured emoji and "More…".
        const row = ctx.article(theirs.id).querySelector<HTMLElement>('[data-part="menu-reactions"]') as HTMLElement;
        expect(row.hidden).toBe(false);
        expect([...row.querySelectorAll<HTMLElement>('[data-part="menu-react"]')].filter((el) => !el.hidden)).toHaveLength(6);
        document.body.replaceChildren();
        // Read-only: no quote, no reactions; an agent sees the info of someone else's message.
        const ro = await loaded([msg({ uuid: 'ro' })], { canSend: false, kind: 'channel' }, { ...full, isAgent: true });
        const article = ro.view.element.querySelector<HTMLElement>('[data-part="menu"]')?.closest('article') as HTMLElement;
        expect(shown(article)).toEqual(['copy-text', 'copy-link', 'save', 'mark-unread', 'info']);
        expect((article.querySelector('[data-part="menu-reactions"]') as HTMLElement).hidden).toBe(true);
        document.body.replaceChildren();
        // Without the configuration or the endpoints, only the 1.33 items.
        const old = await loaded([msg({ uuid: 'old' })], {}, { i18n: strings, endpoints: { page: '/chat/__uuid__', messageLink: '/l' } } as unknown as Partial<ChatConfig>);
        const oldArticle = old.view.element.querySelector<HTMLElement>('article.nowo-chat-msg') as HTMLElement;
        expect(shown(oldArticle)).toEqual(['reply', 'copy-link']);
        expect((oldArticle.querySelector('[data-part="menu-react-more"]') as HTMLElement).hidden).toBe(true);
        document.body.replaceChildren();
        const noEndpoints = await loaded([msg({ uuid: 'ne' })], {}, { ...full, endpoints: { page: '/chat/__uuid__' } } as unknown as Partial<ChatConfig>);
        expect(shown(noEndpoints.view.element.querySelector<HTMLElement>('article.nowo-chat-msg') as HTMLElement)).toEqual(['reply', 'quote', 'copy-text']);
      });

      it('quick reactions toggle through the reaction endpoint; "More…" opens the picker', async () => {
        const theirs = msg({ uuid: 'theirs', reactions: { '👍': ['me'] } });
        const ctx = await loaded([theirs], {}, full);
        ctx.api.react.mockResolvedValue({ '❤️': ['me'] });
        const article = ctx.article(theirs.id);
        const up = article.querySelector<HTMLElement>('[data-part="menu-react"][data-emoji="👍"]') as HTMLElement;
        expect(up.classList.contains('is-current')).toBe(true);
        (article.querySelector('[data-part="menu-react"][data-emoji="❤️"]') as HTMLElement).click();
        await vi.waitFor(() => expect(ctx.api.react).toHaveBeenCalledWith('c1', 'theirs', '❤️'));
        (ctx.article(theirs.id).querySelector('[data-part="menu-react-more"]') as HTMLElement).click();
        const picker = ctx.view.element.querySelector<HTMLElement>('.nowo-chat-emoji--reactions') as HTMLElement;
        expect(picker).not.toBeNull();
        (picker.querySelector('.nowo-chat-emoji__item') as HTMLButtonElement).click();
        await vi.waitFor(() => expect(ctx.api.react).toHaveBeenCalledTimes(2));
        expect(ctx.view.element.querySelector('.nowo-chat-emoji--reactions')).toBeNull();
        // Escape in the picker closes it and focuses the kebab toggle.
        (ctx.article(theirs.id).querySelector('[data-part="menu-react-more"]') as HTMLElement).click();
        const again = ctx.view.element.querySelector<HTMLElement>('.nowo-chat-emoji--reactions') as HTMLElement;
        again.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
        expect(ctx.view.element.querySelector('.nowo-chat-emoji--reactions')).toBeNull();
      });

      it('quotes the whole text, copies the plain text', async () => {
        const writeText = vi.fn().mockResolvedValueOnce(undefined).mockRejectedValueOnce(new Error('denied'));
        vi.stubGlobal('navigator', { clipboard: { writeText } });
        const theirs = msg({ uuid: 'theirs', html: '<p>hola <a class="nowo-chat-mention">@Ana</a></p><ul><li>uno</li></ul>' });
        const empty = msg({ uuid: 'empty', html: '<p> </p>' });
        const ctx = await loaded([theirs, empty], {}, full);
        item(ctx.article(theirs.id), 'quote').click();
        expect(ctx.q<HTMLTextAreaElement>('textarea').value).toBe('> **Luis** wrote:\n> hola @Ana\n> - uno\n\nborrador');
        item(ctx.article(empty.id), 'quote').click();
        expect(ctx.q<HTMLTextAreaElement>('textarea').value.startsWith('> **Luis** wrote:')).toBe(true);
        item(ctx.article(theirs.id), 'copy-text').click();
        await vi.waitFor(() => expect(writeText).toHaveBeenCalledWith('hola @Ana\n- uno'));
        await vi.waitFor(() => expect(ctx.q('[data-part="notice"]').textContent).toBe('Text copied'));
      });

      it('saves and unsaves; the label follows, also from another tab; errors show a notice', async () => {
        const theirs = msg({ uuid: 'theirs' });
        const ctx = await loaded([theirs], {}, full);
        const setSaved = vi.fn().mockResolvedValueOnce(true).mockResolvedValueOnce(false).mockRejectedValueOnce(new ChatApiError(422, 'too_many_saved')).mockRejectedValueOnce(new Error('x'));
        Object.assign(ctx.host.api, { setSaved });
        expect(item(ctx.article(theirs.id), 'save').textContent).toBe('Save for later');
        item(ctx.article(theirs.id), 'save').click();
        await vi.waitFor(() => expect(item(ctx.article(theirs.id), 'save').textContent).toBe('Remove from saved'));
        expect(setSaved).toHaveBeenCalledWith('c1', 'theirs', true);
        item(ctx.article(theirs.id), 'save').click();
        await vi.waitFor(() => expect(item(ctx.article(theirs.id), 'save').textContent).toBe('Save for later'));
        item(ctx.article(theirs.id), 'save').click();
        await vi.waitFor(() => expect(ctx.q('[data-part="notice"]').textContent).toBe('Too many'));
        item(ctx.article(theirs.id), 'save').click();
        await vi.waitFor(() => expect(ctx.q('[data-part="notice"]').textContent).toBe('Error'));
        ctx.view.savedChanged('theirs', true);
        expect(item(ctx.article(theirs.id), 'save').textContent).toBe('Remove from saved');
        ctx.view.savedChanged('theirs', true);
        ctx.view.savedChanged('unknown', true);
        ctx.view.savedChanged('theirs', false);
        expect(item(ctx.article(theirs.id), 'save').textContent).toBe('Save for later');
      });

      it('knows the saved messages of a loaded page', async () => {
        vi.setSystemTime(now);
        const theirs = msg({ uuid: 'saved-one' });
        const ctx = setup({}, { messages: vi.fn().mockResolvedValue({ messages: [theirs], hasMore: false, readUpTo: null, readers: [], saved: ['saved-one'] }) }, full);
        await ctx.view.load();
        const article = ctx.view.element.querySelector<HTMLElement>(`[data-id="${theirs.id}"]`) as HTMLElement;
        expect(item(article, 'save').textContent).toBe('Remove from saved');
      });

      it('marks unread from here and holds the automatic read until the viewer acts', async () => {
        const theirs = msg({ uuid: 'theirs' });
        const later = msg({ uuid: 'later' });
        const ctx = await loaded([theirs, later], {}, full);
        const markUnread = vi.fn().mockResolvedValueOnce(null).mockRejectedValueOnce(new Error('x'));
        Object.assign(ctx.host.api, { markUnread });
        const unreadChanged = vi.fn();
        Object.assign(ctx.host, { unreadChanged });
        (ctx.host.read as Mock).mockClear();
        item(ctx.article(theirs.id), 'mark-unread').click();
        await vi.waitFor(() => expect(ctx.q('[data-part="notice"]').textContent).toBe('Marked unread'));
        expect(markUnread).toHaveBeenCalledWith('c1', 'theirs');
        // The list refresh that follows keeps the action's notice until its own timer resets it.
        ctx.view.applySummary(summary());
        expect(ctx.q('[data-part="notice"]').textContent).toBe('Marked unread');
        expect(unreadChanged).toHaveBeenCalledWith('c1');
        // A scroll by itself does not read it again; the viewer's wheel does.
        const body = scrolled(ctx.view, 700);
        body.dispatchEvent(new Event('scroll'));
        expect(ctx.host.read).not.toHaveBeenCalled();
        body.dispatchEvent(new Event('wheel'));
        expect(ctx.host.read).toHaveBeenCalledWith('c1', later.id);
        // From another tab: the hold again; typing releases it. A failure shows a notice.
        (ctx.host.read as Mock).mockClear();
        ctx.view.unreadFrom(theirs.id);
        ctx.view.unreadFrom(theirs.id);
        ctx.q<HTMLTextAreaElement>('textarea').dispatchEvent(new Event('input'));
        expect(ctx.host.read).toHaveBeenCalledTimes(1);
        item(ctx.article(theirs.id), 'mark-unread').click();
        await vi.waitFor(() => expect(ctx.q('[data-part="notice"]').textContent).toBe('Error'));
      });

      it('opens message info in a dialog; a failure shows a notice', async () => {
        const mine = msg({ mine: true, authorUuid: 'me', uuid: 'mine' });
        const ctx = await loaded([mine], {}, full);
        const messageInfo = vi
          .fn()
          .mockResolvedValueOnce({ mode: 'people', memberCount: 1, readCount: 1, readTimes: true, readers: [{ uuid: 'p', name: 'Luis', initials: 'LU', avatarUrl: null, read: true, readAt: '2026-10-15T10:01:00Z' }], editedAt: null })
          .mockRejectedValueOnce(new Error('x'));
        Object.assign(ctx.host.api, { messageInfo });
        item(ctx.article(mine.id), 'info').click();
        await vi.waitFor(() => expect(document.querySelector('dialog.nowo-chat-info')).not.toBeNull());
        (document.querySelector('[data-part="info-close"]') as HTMLButtonElement).click();
        expect(document.querySelector('dialog.nowo-chat-info')).toBeNull();
        item(ctx.article(mine.id), 'info').click();
        await vi.waitFor(() => expect(ctx.q('[data-part="notice"]').textContent).toBe('Error'));
      });

      it('a template without the quick reactions row still works', async () => {
        vi.setSystemTime(now);
        const root = templatesRoot();
        root.querySelector<HTMLTemplateElement>('template[data-nowo-chat-template="message"]')?.content.querySelector('[data-part="menu-reactions"]')?.remove();
        const theirs = msg({ uuid: 'theirs' });
        const ctx = setup({}, { messages: vi.fn().mockResolvedValue({ messages: [theirs], hasMore: false, readUpTo: null, readers: [] }) }, full);
        (ctx.host as { templates: Templates }).templates = new Templates(root);
        await ctx.view.load();
        const article = ctx.q(`[data-id="${theirs.id}"]`);
        expect(article.querySelector('[data-part="menu-react"]')).toBeNull();
        expect(item(article, 'reply').hidden).toBe(false);
      });
    });

    describe('1.36: forward, threads and edit history', () => {
      const menuConfig = {
        order: ['reply', 'thread', 'quote', 'forward', 'copy_text', 'copy_link', 'save', 'mark_unread', 'pin', 'info', 'edit', 'delete'],
        items: { reply: true, thread: true, quote: true, forward: true, copy_text: true, copy_link: true, save: false, mark_unread: false, pin: true, info: true, edit: true, delete: true },
        quick: [],
        picker: false,
        quoteMaxLength: 40,
        saveDockEntry: false,
        forwardMaxTargets: 3,
        editHistory: true,
      };
      const strings = {
        ...i18n, pin: 'Pin', unpin: 'Unpin', forwarded: 'Forwarded', forwarded_from_channel: 'From #%name%', forwarded_from_direct: 'From a DM', forwarded_one: 'Sent to 1', forwarded_many: 'Sent to %count%',
        thread_one_reply: '1 reply', thread_replies_count: '%count% replies', thread_last_reply: 'last %time%', thread_new_replies: 'new', thread_title: 'Thread', info_title: 'Info', info_close: 'Close', info_read_count: '%read% of %total%', info_edits: 'Edits', info_show_history: 'Show',
      };
      const endpoints = { page: '/chat/__uuid__', messageLink: '/l', thread: '/t/__uuid__/__message__', forward: '/f/__uuid__/__message__', forwardTargets: '/ft', info: '/i', revisions: '/r' };
      const full = { i18n: strings, endpoints, menu: menuConfig } as unknown as Partial<ChatConfig>;
      const item = (article: HTMLElement, name: string) => article.querySelector<HTMLAnchorElement>(`[data-part="menu-${name}"]`) as HTMLAnchorElement;
      const threadPage = (root: ChatMessage) => ({ root, replies: [], hasMore: false, replyCount: root.thread?.count ?? 0, readUpTo: null, following: true });

      it('offers Reply in thread and Forward, marks forwards and shows thread summaries', async () => {
        vi.setSystemTime(now);
        const root = msg({ uuid: 'root', thread: { count: 2, lastReplyAt: '2026-10-15T10:05:00Z' } });
        const single = msg({ uuid: 'single', thread: { count: 1, lastReplyAt: null } });
        const fromChannel = msg({ uuid: 'fc', forwarded: { from: 'channel', label: 'Acme' } });
        const fromDm = msg({ uuid: 'fd', forwarded: { from: 'direct', label: null } });
        const neutral = msg({ uuid: 'fn', forwarded: { from: null, label: null } });
        const threads = { root: { count: 2, lastReplyAt: '2026-10-15T10:05:00Z', unread: true, following: true, repliers: [{ uuid: 'p', name: 'Luis', initials: 'LU', avatarUrl: null }] } };
        const ctx = setup({}, { messages: vi.fn().mockResolvedValue({ messages: [root, single, fromChannel, fromDm, neutral], hasMore: false, readUpTo: null, readers: [], threads }) }, full);
        await ctx.view.load();
        const article = (id: number) => ctx.view.element.querySelector<HTMLElement>(`[data-id="${id}"]`) as HTMLElement;
        expect(item(article(root.id), 'thread').hidden).toBe(false);
        expect(item(article(root.id), 'forward').hidden).toBe(false);
        const summaryButton = article(root.id).querySelector<HTMLButtonElement>('[data-part="thread-summary"]') as HTMLButtonElement;
        expect(summaryButton.classList.contains('is-unread')).toBe(true);
        expect(summaryButton.getAttribute('aria-label')).toBe('2 replies, new');
        expect(summaryButton.querySelectorAll('.nowo-chat-avatar')).toHaveLength(1);
        expect(article(single.id).querySelector('[data-part="thread-summary"]')?.textContent).toBe('1 reply');
        expect(article(fromChannel.id).querySelector('[data-part="forwarded"]')?.textContent).toBe('From #Acme');
        expect(article(fromDm.id).querySelector('[data-part="forwarded"]')?.textContent).toBe('From a DM');
        expect(article(neutral.id).querySelector('[data-part="forwarded"]')?.textContent).toBe('Forwarded');

        // The summary opens the panel (and clears the mark); a realtime reply goes to the panel, not the timeline.
        const thread = vi.fn().mockResolvedValue(threadPage(root));
        const threadRead = vi.fn().mockResolvedValue(undefined);
        Object.assign(ctx.host.api, { thread, threadRead });
        summaryButton.click();
        await vi.waitFor(() => expect(thread).toHaveBeenCalledWith('c1', 'root', {}));
        expect(article(root.id).querySelector('[data-part="thread-summary"]')?.classList.contains('is-unread')).toBe(false);
        const reply = msg({ uuid: 'reply', threadRootUuid: 'root' });
        ctx.view.merge([reply], true);
        expect(ctx.view.element.querySelector(`[data-part="log"] [data-id="${reply.id}"]`)).toBeNull();
        expect(document.querySelector(`.nowo-chat-thread-panel [data-id="${reply.id}"]`)).not.toBeNull();
        ctx.view.update({ ...reply, edited: true });
        // A `thread` event while the panel is open keeps it read; the root's count follows.
        ctx.view.threadChanged('root', 3, '2026-10-15T10:06:00Z');
        expect(article(root.id).querySelector('[data-part="thread-summary"]')?.textContent).toContain('3 replies');
        expect(article(root.id).querySelector('[data-part="thread-summary"]')?.classList.contains('is-unread')).toBe(false);
        ctx.view.threadChanged('unknown', 1, null);
        // "Reply in thread" from the menu reopens it; closing it drops the panel.
        item(article(root.id), 'thread').click();
        await vi.waitFor(() => expect(document.querySelectorAll('aside.nowo-chat-thread-panel')).toHaveLength(1));
        // 2.41: a pane inside the window, not a modal dialog.
        expect(ctx.view.element.querySelector(':scope > aside.nowo-chat-thread-panel')).not.toBeNull();
        expect(ctx.view.element.classList.contains('has-thread-pane')).toBe(true);
        (document.querySelector('[data-part="thread-close"]') as HTMLButtonElement).click();
        expect(ctx.view.element.classList.contains('has-thread-pane')).toBe(false);
        // Focus goes back to the root's "N replies" button.
        expect(document.activeElement).toBe(article(root.id).querySelector('[data-part="thread-summary"]'));
        ctx.view.threadChanged('root', 4, null);
        expect(article(root.id).querySelector('[data-part="thread-summary"]')?.classList.contains('is-unread')).toBe(true);
        // The panel's reply repaints the root through rootChanged.
        item(article(root.id), 'thread').click();
        await vi.waitFor(() => expect(document.querySelector('aside.nowo-chat-thread-panel')).not.toBeNull());
        const threadReply = vi.fn().mockResolvedValue({ message: msg({ uuid: 'r2', threadRootUuid: 'root' }), root: { ...root, thread: { count: 5, lastReplyAt: null } } });
        Object.assign(ctx.host.api, { threadReply });
        const replyBox = document.querySelector('[data-part="thread-input"]') as HTMLTextAreaElement;
        replyBox.value = 'hi';
        replyBox.dispatchEvent(new Event('input'));
        (document.querySelector('[data-part="thread-send"]') as HTMLButtonElement).click();
        await vi.waitFor(() => expect(article(root.id).querySelector('[data-part="thread-summary"]')?.textContent).toContain('5 replies'));
      });

      it('hides the thread items on replies and without the configuration; forwards through the dialog', async () => {
        vi.setSystemTime(now);
        const plainOne = msg({ uuid: 'plain' });
        const replyRow = msg({ uuid: 'rr', threadRootUuid: 'x', thread: { count: 0, lastReplyAt: null } });
        const ctx = await loaded([plainOne], { canPin: true }, full);
        // A reply never shows in the timeline; a stray one in the page is dropped.
        ctx.view.merge([replyRow], true);
        expect(ctx.view.element.querySelector(`[data-id="${replyRow.id}"]`)).toBeNull();
        ctx.view.update(replyRow);
        const forwardTargets = vi.fn().mockResolvedValue([{ conversationUuid: 'c2', contactUuid: null, kind: 'channel', title: 'Acme', initials: 'A', avatarUrl: null }]);
        const forward = vi.fn().mockResolvedValueOnce([{ conversationUuid: 'c2', message: msg() }]).mockResolvedValueOnce([{ conversationUuid: 'c2', message: msg() }, { conversationUuid: 'c3', message: msg() }]);
        Object.assign(ctx.host.api, { forwardTargets, forward });
        for (const expected of ['Sent to 1', 'Sent to 2']) {
          item(ctx.article(plainOne.id), 'forward').click();
          const dialog = document.querySelector('dialog.nowo-chat-forward') as HTMLDialogElement;
          await vi.waitFor(() => expect(dialog.querySelector('[data-part="forward-target"]')).not.toBeNull());
          (dialog.querySelector('[data-part="forward-target"]') as HTMLInputElement).click();
          (dialog.querySelector('[data-part="forward-send"]') as HTMLButtonElement).click();
          await vi.waitFor(() => expect(ctx.q('[data-part="notice"]').textContent).toBe(expected));
        }
        document.body.replaceChildren();
        // Off by configuration (or without the endpoints): no items, no summary.
        const off = await loaded([msg({ uuid: 'off', thread: { count: 2, lastReplyAt: null } })], {}, { ...full, menu: { ...menuConfig, items: { ...menuConfig.items, thread: false, forward: false } } } as unknown as Partial<ChatConfig>);
        const offArticle = off.view.element.querySelector<HTMLElement>('article.nowo-chat-msg') as HTMLElement;
        expect(item(offArticle, 'thread').hidden).toBe(true);
        expect(item(offArticle, 'forward').hidden).toBe(true);
        expect(offArticle.querySelector('[data-part="thread-summary"]')).toBeNull();
        document.body.replaceChildren();
        const noEndpoints = await loaded([msg({ uuid: 'ne' })], {}, { ...full, endpoints: { page: '/chat/__uuid__' } } as unknown as Partial<ChatConfig>);
        const neArticle = noEndpoints.view.element.querySelector<HTMLElement>('article.nowo-chat-msg') as HTMLElement;
        expect(item(neArticle, 'thread').hidden).toBe(true);
        expect(item(neArticle, 'forward').hidden).toBe(true);
      });

      it('gives the info dialog the previous texts for the author only', async () => {
        const mine = msg({ mine: true, authorUuid: 'me', uuid: 'mine' });
        const ctx = await loaded([mine], {}, full);
        const messageInfo = vi.fn().mockResolvedValue({ mode: 'people', memberCount: 1, readCount: 0, readTimes: true, readers: [], editedAt: '2026-10-15T10:01:00Z', edits: [{ editedAt: '2026-10-15T10:01:00Z' }] });
        const revisions = vi.fn().mockResolvedValue([{ editedAt: '2026-10-15T10:01:00Z', text: 'old', html: '<p>old</p>' }]);
        Object.assign(ctx.host.api, { messageInfo, revisions });
        item(ctx.article(mine.id), 'info').click();
        await vi.waitFor(() => expect(document.querySelector('[data-part="info-history"]')).not.toBeNull());
        (document.querySelector('[data-part="info-history"]') as HTMLButtonElement).click();
        await vi.waitFor(() => expect(revisions).toHaveBeenCalledWith('c1', 'mine'));
        (document.querySelector('[data-part="info-close"]') as HTMLButtonElement).click();
        document.body.replaceChildren();
        // Edit history off: the edits list shows, no previous texts.
        const off = await loaded([mine], {}, { ...full, menu: { ...menuConfig, editHistory: false } } as unknown as Partial<ChatConfig>);
        Object.assign(off.host.api, { messageInfo });
        item(off.article(mine.id), 'info').click();
        await vi.waitFor(() => expect(document.querySelector('[data-part="info-edits"]')).not.toBeNull());
        expect(document.querySelector('[data-part="info-history"]')).toBeNull();
      });
    });

    describe('1.33: the "More actions" kebab and its context menu', () => {
      const names = ['reply', 'edit', 'copy-link', 'pin', 'delete'] as const;
      const withMenu = { i18n: { ...i18n, pin: 'Pin', unpin: 'Unpin', link_copied: 'Link copied' }, endpoints: { page: '/chat/__uuid__', messageLink: '/chat/api/conversations/__uuid__/messages/__message__/link' } } as unknown as Partial<ChatConfig>;
      const item = (article: HTMLElement, name: string) => article.querySelector<HTMLAnchorElement>(`[data-part="menu-${name}"]`) as HTMLAnchorElement;
      const shown = (article: HTMLElement) => names.filter((name) => !item(article, name).hidden);

      it('shows each item by the bundle rules: author, 15-minute window, pin rights, read-only, deleted', async () => {
        const mine = msg({ mine: true, authorUuid: 'me', uuid: 'mine' });
        const old = msg({ mine: true, authorUuid: 'me', createdAt: '2026-10-15T09:00:00Z', uuid: 'old' });
        const theirs = msg({ uuid: 'theirs', pinned: true });
        const gone = msg({ deleted: true });
        const { article } = await loaded([old, mine, theirs, gone], { canPin: true }, withMenu);
        expect(shown(article(mine.id))).toEqual(['reply', 'edit', 'copy-link', 'pin', 'delete']);
        expect(shown(article(old.id))).toEqual(['reply', 'copy-link', 'pin']);
        expect(shown(article(theirs.id))).toEqual(['reply', 'copy-link', 'pin']);
        expect(item(article(theirs.id), 'pin').textContent).toBe('Unpin');
        expect(item(article(mine.id), 'pin').textContent).toBe('Pin');
        expect(article(gone.id).querySelector<HTMLElement>('[data-part="menu"]')?.hidden).toBe(true);
        // The message is focusable and the scope of its kebab's context menu.
        expect(article(mine.id).getAttribute('tabindex')).toBe('0');
        expect(article(mine.id).hasAttribute('data-nowo-ui-context-menu-scope')).toBe(true);
      });

      it('hides what the viewer may not do: no pin rights, read-only, no link endpoint', async () => {
        const mine = msg({ mine: true, authorUuid: 'me', uuid: 'mine' });
        const ro = await loaded([mine], { canPin: false, canSend: false }, withMenu);
        expect(shown(ro.article(mine.id))).toEqual(['copy-link', 'delete']);
        document.body.replaceChildren();
        const other = msg({ uuid: 'x' });
        const noLink = await loaded([other], { canPin: false }, { i18n });
        expect(shown(noLink.article(other.id))).toEqual(['reply']);
      });

      it('runs each item: reply quotes, edit and delete open in place, pin toggles, copy link asks the server', async () => {
        const writeText = vi.fn().mockResolvedValue(undefined);
        vi.stubGlobal('navigator', { clipboard: { writeText } });
        const mine = msg({ mine: true, authorUuid: 'me', uuid: 'mine', html: '<p>mine</p>' });
        const theirs = msg({ uuid: 'theirs', html: '<p>hola   <strong>Ana</strong></p>' });
        const messageLink = vi.fn().mockResolvedValueOnce('http://localhost/chat/c1?message=theirs').mockRejectedValueOnce(new ChatApiError(404, 'not_found'));
        const pin = vi.fn().mockResolvedValue({ pins: [theirs], canPin: true });
        const ctx = await loaded([mine, theirs], { canPin: true }, withMenu);
        Object.assign(ctx.host.api, { messageLink, pin });
        const details = ctx.article(theirs.id).querySelector('details') as HTMLDetailsElement;
        details.open = true;

        item(ctx.article(theirs.id), 'reply').click();
        const input = ctx.q<HTMLTextAreaElement>('textarea');
        expect(input.value).toBe('> Luis: hola Ana\n\nborrador');
        expect(document.activeElement).toBe(input);
        expect(details.open).toBe(false);

        item(ctx.article(theirs.id), 'copy-link').click();
        await vi.waitFor(() => expect(writeText).toHaveBeenCalledWith('http://localhost/chat/c1?message=theirs'));
        expect(messageLink).toHaveBeenCalledWith('c1', 'theirs');
        await vi.waitFor(() => expect(ctx.q('[data-part="notice"]').textContent).toBe('Link copied'));
        item(ctx.article(theirs.id), 'copy-link').click();
        await vi.waitFor(() => expect(ctx.q('[data-part="notice"]').textContent).toBe('Error'));

        item(ctx.article(theirs.id), 'pin').click();
        expect(pin).toHaveBeenCalledWith('c1', 'theirs', true);

        item(ctx.article(mine.id), 'edit').click();
        expect(ctx.article(mine.id).querySelector('form')).not.toBeNull();
        document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
        item(ctx.article(mine.id), 'delete').click();
        expect(ctx.article(mine.id).querySelector('.nowo-chat-confirm')).not.toBeNull();
      });

      it('works with a host template that drops the menu or one of its items; an empty message is not quoted', async () => {
        vi.setSystemTime(now);
        const empty = msg({ uuid: 'empty', html: '<p> </p>' });
        for (const drop of ['[data-part="menu"]', '[data-part="menu-copy-link"]']) {
          const root = templatesRoot();
          root.querySelector<HTMLTemplateElement>('template[data-nowo-chat-template="message"]')?.content.querySelector(drop)?.remove();
          const ctx = setup({}, { messages: vi.fn().mockResolvedValue({ messages: [empty], hasMore: false, readUpTo: null, readers: [] }) }, withMenu);
          (ctx.host as { templates: Templates }).templates = new Templates(root);
          await ctx.view.load();
          const article = ctx.q(`[data-id="${empty.id}"]`);
          expect(article.querySelector('[data-part="menu-copy-link"]')).toBeNull();
          const reply = article.querySelector<HTMLElement>('[data-part="menu-reply"]');
          if (reply !== null) {
            reply.click();
            expect(ctx.q<HTMLTextAreaElement>('textarea').value).toBe('borrador');
          }
          document.body.replaceChildren();
        }
      });

      it('Escape closes the open kebab and gives focus back to its toggle', async () => {
        const theirs = msg({ uuid: 'theirs' });
        const ctx = await loaded([theirs], {}, withMenu);
        const details = ctx.article(theirs.id).querySelector('details') as HTMLDetailsElement;
        details.open = true;
        item(ctx.article(theirs.id), 'reply').focus();
        item(ctx.article(theirs.id), 'reply').dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
        expect(details.open).toBe(false);
        expect(document.activeElement).toBe(details.querySelector('summary'));
        // A tap on the kebab toggle does not fold the message's actions (touch screens).
        details.querySelector('summary')?.dispatchEvent(new MouseEvent('click', { bubbles: true }));
        expect(ctx.article(theirs.id).classList.contains('is-active')).toBe(false);
      });

      it('1.34.1: the line reconciled from an echo before the send response keeps its menu and strips UiKit attributes', async () => {
        const ctx = await loaded([], { canPin: true }, withMenu);
        let resolve!: (value: ChatMessage) => void;
        ctx.api.send.mockReturnValueOnce(new Promise<ChatMessage>((ok) => (resolve = ok)));
        const input = ctx.q<HTMLTextAreaElement>('.nowo-chat-composer__input');
        input.value = 'hi';
        input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter' }));
        await vi.advanceTimersByTimeAsync(0);
        const saved = msg({ mine: true, authorUuid: 'me', uuid: 'sent', createdAt: now.toISOString(), html: '<p data-nowo-ui-context-menu="x">hi</p>' });
        ctx.view.merge([saved], true);
        resolve({ ...saved });
        await vi.advanceTimersByTimeAsync(0);
        expect(ctx.view.element.querySelector('.nowo-chat-msg--pending')).toBeNull();
        expect(shown(ctx.article(saved.id))).toEqual(['reply', 'edit', 'copy-link', 'pin', 'delete']);
        expect((ctx.article(saved.id).querySelector('[data-part="bubble"]') as HTMLElement).innerHTML).toBe('<p>hi</p>');
      });

      it('never keeps UiKit context-menu or card attributes in a message body', async () => {
        const forged = msg({ html: '<p data-nowo-ui-context-menu="admin-menu" data-mention="x"><span data-nowo-ui-card data-nowo-ui-context-menu-source>hi</span></p>' });
        const { article } = await loaded([forged], {}, withMenu);
        const bubble = article(forged.id).querySelector('[data-part="bubble"]') as HTMLElement;
        expect(bubble.innerHTML).toBe('<p data-mention="x"><span>hi</span></p>');
      });

      it('shows a linked message once the first page is in (?message=)', async () => {
        Element.prototype.scrollIntoView = vi.fn();
        vi.setSystemTime(now);
        const target = msg({ uuid: 'target' });
        const elsewhere = msg({ uuid: 'elsewhere' });
        const ctx = setup({}, { messages: vi.fn().mockResolvedValue({ messages: [target], hasMore: false, readUpTo: null, readers: [] }) }, withMenu);
        ctx.view.jumpWhenLoaded('target');
        await ctx.view.load();
        await vi.waitFor(() => expect(ctx.q(`[data-id="${target.id}"]`).classList.contains('is-highlighted')).toBe(true));
        // Not loaded: the server's copy gives its id; a message the viewer cannot see says so.
        const message = vi.fn().mockResolvedValueOnce(elsewhere).mockRejectedValueOnce(new ChatApiError(404, 'not_found'));
        Object.assign(ctx.host.api, { message });
        ctx.view.jumpWhenLoaded('elsewhere');
        await vi.waitFor(() => expect(message).toHaveBeenCalledWith('c1', 'elsewhere'));
        ctx.view.jumpWhenLoaded('missing');
        await vi.waitFor(() => expect(ctx.q('[data-part="notice"]').textContent).toBe('pinned_gone'));
      });

      it('2.26.1: a line repainted while it is highlighted keeps the highlight until it ends', async () => {
        Element.prototype.scrollIntoView = vi.fn();
        vi.setSystemTime(now);
        const target = msg({ uuid: 'target', html: '<p>before</p>' });
        const other = msg({ uuid: 'other' });
        const ctx = await loaded([target, other]);
        await ctx.view.jumpTo(target);
        ctx.view.update({ ...target, html: '<p>after</p>' });
        expect(ctx.article(target.id).classList.contains('is-highlighted')).toBe(true);
        // A newer highlight replaces it; the first one's timer leaves the newer one alone.
        vi.advanceTimersByTime(500);
        await ctx.view.jumpTo(other);
        ctx.view.update({ ...target, html: '<p>again</p>' });
        ctx.view.update({ ...other, html: '<p>edited</p>' });
        expect(ctx.article(target.id).classList.contains('is-highlighted')).toBe(false);
        expect(ctx.article(other.id).classList.contains('is-highlighted')).toBe(true);
        vi.advanceTimersByTime(1_600);
        expect(ctx.article(other.id).classList.contains('is-highlighted')).toBe(true);
        vi.advanceTimersByTime(500);
        expect(ctx.article(other.id).classList.contains('is-highlighted')).toBe(false);
        ctx.view.update({ ...other, html: '<p>later</p>' });
        expect(ctx.article(other.id).classList.contains('is-highlighted')).toBe(false);
      });
    });

    it('reacts from the quick bar and toggles existing chips', async () => {
      const theirs = msg({ uuid: 'r1', reactions: { '🎉': ['p'] } });
      const { action, article, api, host, view } = await loaded([theirs]);
      expect(article(theirs.id).querySelector('.nowo-chat-reaction')?.getAttribute('aria-pressed')).toBe('false');
      api.react.mockResolvedValue({ '🎉': ['p'], '👍': ['me'] });
      action(theirs.id, 'react').click();
      const bar = view.element.querySelector('.nowo-chat-reaction-bar') as HTMLElement;
      expect([...bar.querySelectorAll('button')].map((b) => b.textContent)).toEqual(['👍', '🎉']);
      (bar.querySelector('button') as HTMLButtonElement).click();
      await Promise.resolve();
      await Promise.resolve();
      expect(api.react).toHaveBeenCalledWith('c1', 'r1', '👍');
      const chips = [...article(theirs.id).querySelectorAll<HTMLButtonElement>('.nowo-chat-reaction')];
      expect(chips.map((chip) => chip.getAttribute('aria-label'))).toEqual(['🎉 1', '👍 1']);
      expect(chips[1]?.classList.contains('is-mine')).toBe(true);
      expect(host.messagesChanged).toHaveBeenCalled();

      api.react.mockRejectedValueOnce(new Error('x'));
      chips[0]?.click();
      await Promise.resolve();
      await Promise.resolve();
      expect(view.element.querySelector('.nowo-chat-notice')?.textContent).toBe('Error');
    });

    it('closes the reaction bar with Escape, a second click or an outside click', async () => {
      const theirs = msg();
      const { action, view } = await loaded([theirs]);
      const bar = () => view.element.querySelector('.nowo-chat-reaction-bar');
      action(theirs.id, 'react').click();
      bar()?.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
      expect(bar()).toBeNull();
      expect(document.activeElement).toBe(action(theirs.id, 'react'));
      action(theirs.id, 'react').click();
      bar()?.dispatchEvent(new KeyboardEvent('keydown', { key: 'a', bubbles: true }));
      expect(bar()).not.toBeNull();
      action(theirs.id, 'react').click();
      expect(bar()).toBeNull();
      action(theirs.id, 'react').click();
      (bar() as HTMLElement).dispatchEvent(new MouseEvent('click', { bubbles: true }));
      expect(bar()).not.toBeNull();
      document.body.dispatchEvent(new MouseEvent('click', { bubbles: true }));
      expect(bar()).toBeNull();
    });

    it('edits in place: Enter saves, Escape and Cancel restore, errors restore with a notice', async () => {
      const mine = msg({ mine: true, authorUuid: 'me', uuid: 'e1', html: '<p>one<br>two</p><ul><li>three</li></ul>' });
      const { action, article, api, view } = await loaded([mine]);
      action(mine.id, 'edit').click();
      const input = () => article(mine.id).querySelector<HTMLTextAreaElement>('.nowo-chat-edit__input') as HTMLTextAreaElement;
      expect(input().value).toBe('one\ntwo\nthree');
      expect(document.activeElement).toBe(input());
      input().dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
      expect(article(mine.id).querySelector('.nowo-chat-edit')).toBeNull();

      action(mine.id, 'edit').click();
      (article(mine.id).querySelector('[data-part="cancel"]') as HTMLButtonElement).click();
      expect(article(mine.id).querySelector('.nowo-chat-bubble')?.innerHTML).toContain('one');

      action(mine.id, 'edit').click();
      input().value = '   ';
      input().dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
      expect(api.edit).not.toHaveBeenCalled();
      input().dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', shiftKey: true, bubbles: true }));
      input().dispatchEvent(new KeyboardEvent('keydown', { key: 'x', bubbles: true }));

      api.edit.mockResolvedValueOnce({ ...mine, html: '<p>uno</p>', edited: true });
      input().value = 'uno';
      input().dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
      await Promise.resolve();
      await Promise.resolve();
      expect(api.edit).toHaveBeenCalledWith('c1', 'e1', 'uno');
      expect(article(mine.id).querySelector('.nowo-chat-bubble')?.innerHTML).toBe('<p>uno</p>');
      expect(article(mine.id).querySelector<HTMLElement>('[data-part="edited"]')?.hidden).toBe(false);

      action(mine.id, 'edit').click();
      api.edit.mockRejectedValueOnce(new Error('too late'));
      input().value = 'dos';
      (article(mine.id).querySelector('form.nowo-chat-edit') as HTMLFormElement).dispatchEvent(new Event('submit', { cancelable: true }));
      await Promise.resolve();
      await Promise.resolve();
      expect(article(mine.id).querySelector('.nowo-chat-edit')).toBeNull();
      expect(view.element.querySelector('.nowo-chat-notice')?.textContent).toBe('Error');
    });

    it('keeps the mentions of an edited message as tokens and offers the list in the editor', async () => {
      const mine = msg({ mine: true, authorUuid: 'me', uuid: 'm1', html: '<p>hola <span class="nowo-chat-mention" data-mention="u-luis">@Luis</span></p>', mentions: [{ uuid: 'u-luis', name: 'Luis' }] });
      const { action, article, api } = await loaded([mine]);
      action(mine.id, 'edit').click();
      const input = article(mine.id).querySelector<HTMLTextAreaElement>('.nowo-chat-edit__input') as HTMLTextAreaElement;
      expect(input.value).toBe('hola @Luis');
      expect(input.getAttribute('aria-autocomplete')).toBe('list');
      api.edit.mockReturnValueOnce(new Promise(() => undefined));
      input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
      expect(api.edit).toHaveBeenCalledWith('c1', 'm1', 'hola @[Luis](u-luis)');

      const other = msg({ mine: true, authorUuid: 'me', uuid: 'm2' });
      const second = await loaded([other]);
      second.action(other.id, 'edit').click();
      const box = second.article(other.id).querySelector<HTMLTextAreaElement>('.nowo-chat-edit__input') as HTMLTextAreaElement;
      box.value = '@lu';
      box.setSelectionRange(3, 3);
      box.dispatchEvent(new Event('input'));
      await vi.advanceTimersByTimeAsync(200);
      expect(second.api.members).toHaveBeenCalledWith('c1', 'lu');
      box.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }));
      expect(second.article(other.id).querySelector('.nowo-chat-edit')).not.toBeNull();
    });

    it('keeps the readable references of an edited message as tokens; a restricted chip stays text', async () => {
      const card = '<a class="nowo-chat-ref" href="/t/42"><span class="nowo-chat-ref__type">Task</span><span class="nowo-chat-ref__title">Deploy</span></a>';
      const hidden = '<span class="nowo-chat-ref nowo-chat-ref--restricted"><span class="nowo-chat-ref__title">Hidden</span></span>';
      const mine = msg({ mine: true, authorUuid: 'me', uuid: 'r1', html: `<p>see ${card} ${hidden}</p>`, references: [{ type: 'task', id: '42', title: 'Deploy', url: '/t/42', subtitle: '', badge: '', tone: 'neutral' }] });
      const plainOne = msg({ mine: true, authorUuid: 'me', uuid: 'r2', html: '<p>x</p>' });
      const { action, article, api } = await loaded([mine, plainOne], {}, { references: true });
      action(mine.id, 'edit').click();
      const input = article(mine.id).querySelector<HTMLTextAreaElement>('.nowo-chat-edit__input') as HTMLTextAreaElement;
      expect(input.value).toBe('see #Deploy [Hidden]');
      api.edit.mockReturnValueOnce(new Promise(() => undefined));
      input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
      expect(api.edit).toHaveBeenCalledWith('c1', 'r1', 'see #[Deploy](task:42) [Hidden]');

      action(plainOne.id, 'edit').click();
      const box = article(plainOne.id).querySelector<HTMLTextAreaElement>('.nowo-chat-edit__input') as HTMLTextAreaElement;
      expect(box.value).toBe('x');
    });

    it('cancels an edit whose message left the thread (cache repaint) with the original text', async () => {
      const mine = msg({ mine: true, authorUuid: 'me', uuid: 'e2', html: '<p>original</p>' });
      const { action, article, view } = await loaded([mine]);
      const editing = article(mine.id);
      action(mine.id, 'edit').click();
      view.hydrate({ messages: [msg()], hasMore: false });
      const log = view.element.querySelector('[data-part="log"]') as HTMLElement;
      log.append(editing);
      (editing.querySelector('[data-part="cancel"]') as HTMLButtonElement).click();
      expect(log.querySelector('.nowo-chat-edit')).toBeNull();
      expect(log.lastElementChild?.querySelector('.nowo-chat-bubble')?.textContent).toBe('original');
    });

    describe('1.26.2 (audit LP-L1): a re-read never undoes a newer state shown', () => {
      const pg = (messages: ChatMessage[], hasMore = false) => ({ messages, hasMore, readUpTo: null, readers: [] });
      const bubble = (view: ThreadView, id: number) => view.element.querySelector(`[data-id="${id}"] .nowo-chat-bubble`)?.textContent ?? null;
      /** Resync whose re-read (newest page) answers only when released. */
      async function inFlight(view: ThreadView, api: ApiMock) {
        let release: (page: unknown) => void = () => undefined;
        api.messages.mockResolvedValueOnce(pg([])).mockReturnValueOnce(new Promise((resolve) => (release = resolve)));
        const run = view.resync();
        for (let i = 0; i < 4; i += 1) {
          await Promise.resolve();
        }
        expect(api.messages).toHaveBeenLastCalledWith('c1');
        return { run, release };
      }

      it('LP-1: a live deletion during the re-read stays deleted', async () => {
        const a = msg({ html: '<p>keep</p>' });
        const b = msg({ html: '<p>secret text</p>' });
        const { view, api } = setup();
        api.messages.mockResolvedValueOnce(pg([a, b]));
        await view.load();
        const { run, release } = await inFlight(view, api);
        view.update({ ...b, html: '', deleted: true });
        release(pg([a, b]));
        await run;
        expect(bubble(view, b.id)).toBe('Deleted');
        expect(view.element.textContent).not.toContain('secret text');
      });

      it('LP-2: a live edit during the re-read is not reverted', async () => {
        const a = msg({ html: '<p>v1</p>' });
        const { view, api } = setup();
        api.messages.mockResolvedValueOnce(pg([a]));
        await view.load();
        const { run, release } = await inFlight(view, api);
        view.update({ ...a, html: '<p>v2 redacted</p>', edited: true });
        release(pg([a]));
        await run;
        expect(bubble(view, a.id)).toContain('v2 redacted');
      });

      it('keeps a live merge, the viewer\'s own reaction and pin, and a deletion shown before the re-read', async () => {
        const reacted = msg({ uuid: 'r', html: '<p>react</p>' });
        const pinned = msg({ uuid: 'p', html: '<p>pin</p>' });
        const merged = msg({ html: '<p>first</p>' });
        const gone = msg({ html: '', deleted: true });
        const other = msg({ html: '<p>old</p>' });
        const { view, api } = setup({}, { react: vi.fn().mockResolvedValue({ '👍': ['me'] }), pin: vi.fn().mockResolvedValue(undefined) });
        api.messages.mockResolvedValueOnce(pg([reacted, pinned, merged, gone, other]));
        await view.load();
        const { run, release } = await inFlight(view, api);
        // Own reaction and own pin (both through update()), a merge from another tab.
        view.update({ ...reacted, reactions: { '👍': ['me'] } });
        view.update({ ...pinned, pinned: true } as ChatMessage);
        view.merge([{ ...merged, html: '<p>second</p>', edited: true }], false);
        // The page predates all of them; it still says the deleted line had text, and edits another line.
        release(pg([reacted, pinned, merged, { ...gone, html: '<p>resurrected</p>', deleted: false }, { ...other, html: '<p>new</p>', edited: true }]));
        await run;
        expect(view.element.querySelector(`[data-id="${reacted.id}"] .nowo-chat-reaction`)).not.toBeNull();
        expect((view as unknown as { messages: ChatMessage[] }).messages.find((item) => item.id === pinned.id)?.pinned).toBe(true);
        expect(bubble(view, merged.id)).toContain('second');
        expect(view.element.textContent).not.toContain('resurrected');
        // A line nobody touched still takes the page's change.
        expect(bubble(view, other.id)).toContain('new');
        // Outside a re-read, live changes are recorded nowhere.
        view.update({ ...other, html: '<p>later</p>', edited: true });
        expect(bubble(view, other.id)).toContain('later');
      });

      it('LP-I3: waits 30 s after a re-read before the next one; a failed one does not count', async () => {
        const a = msg();
        const { view, api } = setup();
        api.messages.mockResolvedValueOnce(pg([a]));
        await view.load();
        api.messages.mockResolvedValue(pg([a]));
        api.messages.mockClear();
        await view.resync();
        expect(api.messages).toHaveBeenCalledTimes(2);
        api.messages.mockClear();
        await view.resync();
        expect(api.messages.mock.calls.map(([, cursor]) => cursor)).toEqual([{ after: a.id }]);
        vi.advanceTimersByTime(30_000);
        api.messages.mockClear();
        api.messages.mockResolvedValueOnce(pg([])).mockRejectedValueOnce(new Error('offline'));
        await expect(view.resync()).rejects.toThrow('offline');
        api.messages.mockClear();
        await view.resync();
        expect(api.messages).toHaveBeenCalledTimes(2);
      });
    });

    it('1.26.2 (audit LN-D2-I2): a full repaint ends the edit of a line deleted in the same merge', async () => {
      const older = msg();
      const mine = msg({ mine: true, authorUuid: 'me', uuid: 'e3', html: '<p>mine</p>' });
      const theirs = msg();
      const { action, article, view, host } = await loaded([mine, theirs]);
      action(mine.id, 'edit').click();
      expect(article(mine.id).querySelector('.nowo-chat-edit')).not.toBeNull();
      // A message older than the last one cannot be appended: the merge renders the whole thread.
      view.merge([{ ...mine, html: '', deleted: true }, older], true);
      expect(article(older.id)).not.toBeNull();
      expect(article(mine.id).querySelector('.nowo-chat-edit')).toBeNull();
      expect(article(mine.id).querySelector('.nowo-chat-bubble--deleted')).not.toBeNull();
      // The edit is over: a later change of the line is painted at once.
      view.update({ ...mine, html: '', deleted: true, moderated: true });
      expect(article(mine.id).textContent).toContain('Moderated');
      expect(host.messagesChanged).toHaveBeenCalled();
      // A line still being edited and not deleted keeps its editor through a full repaint.
      const other = msg({ mine: true, authorUuid: 'me', uuid: 'e4', html: '<p>other</p>' });
      view.merge([other], true);
      action(other.id, 'edit').click();
      view.merge([msg({ id: older.id - 1 } as Partial<ChatMessage>)], true);
      expect(article(other.id).querySelector('.nowo-chat-edit')).not.toBeNull();
    });

    it('deletes after confirming; cancel and errors restore the actions', async () => {
      const mine = msg({ mine: true, authorUuid: 'me', uuid: 'd1' });
      const { action, article, api, view } = await loaded([mine]);
      action(mine.id, 'delete').click();
      const confirm = () => article(mine.id).querySelector('.nowo-chat-confirm') as HTMLElement;
      expect(document.activeElement).toBe(confirm().querySelector('[data-part="cancel"]'));
      (confirm().querySelector('[data-part="cancel"]') as HTMLButtonElement).click();
      expect(confirm()).toBeNull();
      expect(article(mine.id).querySelector<HTMLElement>('[data-part="actions"]')?.hidden).toBe(false);

      api.remove.mockRejectedValueOnce(new Error('x'));
      action(mine.id, 'delete').click();
      (confirm().querySelector('[data-part="confirm"]') as HTMLButtonElement).click();
      await Promise.resolve();
      await Promise.resolve();
      expect(confirm()).toBeNull();
      expect(view.element.querySelector('.nowo-chat-notice')?.textContent).toBe('Error');

      api.remove.mockResolvedValueOnce({ ...mine, deleted: true, html: '' });
      action(mine.id, 'delete').click();
      (confirm().querySelector('[data-part="confirm"]') as HTMLButtonElement).click();
      await Promise.resolve();
      await Promise.resolve();
      const tombstone = article(mine.id).querySelector('.nowo-chat-bubble--deleted');
      expect(tombstone?.textContent).toBe('You deleted');
      expect(tombstone?.querySelector('svg')).not.toBeNull();
      expect(article(mine.id).classList.contains('is-confirming')).toBe(false);
    });

    it('tapping a message shows its actions, one message at a time', async () => {
      const first = msg({ html: '<p>uno <a href="https://x.test">link</a></p>' });
      const second = msg();
      const { article } = await loaded([first, second]);
      (article(first.id).querySelector('.nowo-chat-bubble') as HTMLElement).click();
      expect(article(first.id).classList.contains('is-active')).toBe(true);
      (article(second.id).querySelector('.nowo-chat-bubble') as HTMLElement).click();
      expect(article(first.id).classList.contains('is-active')).toBe(false);
      expect(article(second.id).classList.contains('is-active')).toBe(true);
      (article(second.id).querySelector('.nowo-chat-bubble') as HTMLElement).click();
      expect(article(second.id).classList.contains('is-active')).toBe(false);
      (article(first.id).querySelector('a') as HTMLAnchorElement).dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
      // Links keep their own behaviour.
      expect(article(first.id).classList.contains('is-active')).toBe(false);
    });

        it('applies updates from elsewhere, but not over an open editor; unknown ids are ignored', async () => {
      const mine = msg({ mine: true, authorUuid: 'me' });
      const { action, article, view, host } = await loaded([mine]);
      view.update({ ...mine, id: 99_999 });
      view.update({ ...mine, html: '<p>edited elsewhere</p>', mine: false });
      expect(article(mine.id).querySelector('.nowo-chat-bubble')?.textContent).toBe('edited elsewhere');
      expect(article(mine.id).classList.contains('nowo-chat-msg--mine')).toBe(true);
      action(mine.id, 'edit').click();
      view.update({ ...mine, html: '<p>again</p>' });
      expect(article(mine.id).querySelector('.nowo-chat-edit')).not.toBeNull();
      view.update({ ...mine, deleted: true, html: '' });
      expect(article(mine.id).querySelector('.nowo-chat-edit')).toBeNull();
      expect(host.messagesChanged).toHaveBeenCalled();
    });
  });
});

describe('ThreadView 1.24 channels', () => {
  const future = '9999-12-31T23:59:59+00:00';

  it('mutes and unmutes from the header, and hides the button without the endpoint', async () => {
    const { view, host, api, q } = setup({}, { mute: vi.fn().mockResolvedValueOnce(future).mockResolvedValueOnce(null).mockRejectedValueOnce(new Error('down')) }, { endpoints: { page: '/chat/__uuid__', mute: '/m/__uuid__' } as ChatConfig['endpoints'], i18n: { ...i18n, mute: 'Mute', unmute: 'Unmute' } });
    const button = q<HTMLButtonElement>('[data-part="mute"]');
    expect(button.hidden).toBe(false);
    expect(button.getAttribute('aria-pressed')).toBe('false');
    expect(button.title).toBe('Mute');

    button.click();
    await vi.waitFor(() => expect(host.conversationChanged).toHaveBeenCalledWith(expect.objectContaining({ uuid: 'c1', mutedUntil: future })));
    expect(api.mute).toHaveBeenLastCalledWith('c1', true);
    view.applySummary(summary({ mutedUntil: future }));
    expect(view.isMuted).toBe(true);
    expect(button.getAttribute('aria-pressed')).toBe('true');
    expect(button.getAttribute('aria-label')).toBe('Unmute');
    expect(view.element.classList.contains('is-muted')).toBe(true);

    button.click();
    await vi.waitFor(() => expect(api.mute).toHaveBeenLastCalledWith('c1', false));
    await vi.waitFor(() => expect(button.disabled).toBe(false));
    button.click();
    await vi.waitFor(() => expect(q('.nowo-chat-notice').textContent).toBe('Error'));

    const without = setup();
    expect(without.q<HTMLButtonElement>('[data-part="mute"]').hidden).toBe(true);
  });

  it('works with a window template without the mute button', () => {
    const { host } = setup();
    const root = templatesRoot();
    root.querySelector<HTMLTemplateElement>('template[data-nowo-chat-template="window"]')?.content.querySelector('[data-part="mute"]')?.remove();
    const view = new ThreadView({ ...host, templates: new Templates(root) }, summary());
    expect(view.element.querySelector('[data-part="mute"]')).toBeNull();
    view.applySummary(summary({ mutedUntil: future }));
    expect(view.isMuted).toBe(true);
  });

  it('says a channel is read only, tags the window for header actions and renders system lines as text', async () => {
    const { view, api, q } = setup({ kind: 'channel', channelKey: 'room:a', canSend: false }, {}, { i18n: { ...i18n, channel_read_only: 'This channel is read only.' } });
    expect(q('.nowo-chat-notice').textContent).toBe('This channel is read only.');
    expect(view.element.dataset.kind).toBe('channel');
    expect(view.element.dataset.channelKey).toBe('room:a');

    api.messages.mockResolvedValueOnce({
      messages: [msg({ kind: 'system', authorUuid: null, authorName: '', html: '<p>Ana renamed &lt;b&gt;the channel&lt;/b&gt;</p>' }), msg(), msg()],
      hasMore: false, readUpTo: null, readers: [],
    });
    await view.load();
    const line = q('.nowo-chat-system-line');
    expect(line.textContent).toContain('Ana renamed <b>the channel</b>');
    expect(line.querySelector('b, svg')).toBeNull();
    view.merge([msg({ kind: 'system', html: '<p>Later</p>' })], true);
    expect(view.element.querySelectorAll('.nowo-chat-system-line')).toHaveLength(2);
  });

  it('knows lines and mutes', () => {
    expect(isLine(msg({ kind: 'system' }))).toBe(true);
    expect(isLine(msg({ kind: 'pin' }))).toBe(true);
    expect(isLine(msg())).toBe(false);
    expect(isMuted(summary())).toBe(false);
    expect(isMuted(summary({ mutedUntil: '2000-01-01T00:00:00Z' }))).toBe(false);
    expect(isMuted(summary({ mutedUntil: future }))).toBe(true);
  });
});

describe('plain', () => {
  it('keeps one line for previews and paragraphs for the editor', () => {
    const html = '<p>It supports:</p><ul><li>dms</li><li>channels<br>and more</li></ul>';
    expect(plain(html)).toBe('It supports: dms channels and more');
    expect(plain(html, true)).toBe('It supports:\ndms\nchannels\nand more');
    expect(plain('<p><span class="nowo-chat-deco" aria-hidden="true">🎫</span>Ticket opened</p>')).toBe('Ticket opened');
    expect(plain('<p>see <a class="nowo-chat-ref"><span>Task</span><span class="nowo-chat-ref__title">Deploy</span></a>, <span class="nowo-chat-ref nowo-chat-ref--restricted"><span class="nowo-chat-ref__title">Hidden</span></span> <span class="nowo-chat-ref"></span></p>')).toBe('see #Deploy, [Hidden] #');
  });
});

/** The search modal as `GET /chat/search/dialog` answers it (trimmed). */
const SEARCH_DIALOG = `<dialog data-testid="chat-search-dialog" aria-labelledby="t"><header><h2 id="t">Search</h2></header>
  <form id="f" data-part="search-form"><input type="search" name="q" id="q"></form>
  <div data-part="search-results" data-loading="…" data-failed="x"></div>
  <footer><button type="button" data-part="search-close">Close</button><button type="submit" form="f" data-part="search-submit">Search</button></footer></dialog>`;

describe('search button of the header (1.40)', () => {
  afterEach(() => {
    document.body.querySelectorAll('dialog').forEach((dialog) => dialog.remove());
  });

  it('goes away without the search endpoints', () => {
    const { q } = setup();
    expect(q('[data-part="message-search"]')).toBeNull();
  });

  it('links to the search page and opens the modal; a pick here jumps, elsewhere navigates', async () => {
    const assign = vi.fn();
    vi.stubGlobal('location', { ...window.location, assign });
    const fetcher = vi.spyOn(window, 'fetch').mockImplementation(async (url) => (String(url) === '/chat/search/dialog'
      ? new Response(SEARCH_DIALOG, { status: 200, headers: { 'X-Nowo-Chat-Fragment': 'search-dialog' } })
      : new Response(
        '<ol><li><a href="/chat/c1?message=m1" data-nowo-chat-search-hit data-conversation="c1" data-message="m1">here</a></li><li><a href="/chat/c9?message=m9" data-nowo-chat-search-hit data-conversation="c9" data-message="m9">there</a></li></ol>',
        { status: 200, headers: { 'X-Nowo-Chat-Fragment': 'search-results' } },
      )));
    const { view, q } = setup({}, {}, { endpoints: { page: '/chat/__uuid__', searchResults: '/chat/search/results', searchPage: '/chat/search', searchDialog: '/chat/search/dialog' } } as Partial<ChatConfig>);
    const jump = vi.spyOn(view, 'jumpWhenLoaded').mockImplementation(() => undefined);
    const link = q<HTMLAnchorElement>('[data-part="message-search"]');
    expect(link.getAttribute('href')).toBe('/chat/search?conversation=c1');

    const modified = new MouseEvent('click', { bubbles: true, cancelable: true, metaKey: true });
    link.dispatchEvent(modified);
    expect(modified.defaultPrevented).toBe(false);
    expect(document.querySelector('[data-testid="chat-search-dialog"]')).toBeNull();

    link.click();
    await vi.waitFor(() => expect(document.querySelector('[data-testid="chat-search-dialog"]')).not.toBeNull());
    const dialog = document.querySelector<HTMLDialogElement>('[data-testid="chat-search-dialog"]');
    (dialog!.querySelector('input[type="search"]') as HTMLInputElement).value = 'here';
    dialog!.querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }));
    await vi.waitFor(() => expect(dialog!.querySelectorAll('[data-nowo-chat-search-hit]')).toHaveLength(2));
    expect(String(fetcher.mock.calls[0]?.[0])).toBe('/chat/search/dialog');
    expect(String(fetcher.mock.calls[1]?.[0])).toContain('conversation=c1');
    (dialog!.querySelector('[data-message="m1"]') as HTMLAnchorElement).click();
    expect(jump).toHaveBeenCalledWith('m1');
    expect(document.activeElement).toBe(link);

    link.click();
    await vi.waitFor(() => expect(document.querySelector('[data-testid="chat-search-dialog"]')).not.toBeNull());
    const again = document.querySelector<HTMLDialogElement>('[data-testid="chat-search-dialog"]')!;
    (again.querySelector('input[type="search"]') as HTMLInputElement).value = 'there';
    again.querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }));
    await vi.waitFor(() => expect(again.querySelectorAll('[data-nowo-chat-search-hit]')).toHaveLength(2));
    (again.querySelector('[data-message="m9"]') as HTMLAnchorElement).click();
    expect(assign).toHaveBeenCalledWith(expect.stringContaining('/chat/c9?message=m9'));
    vi.unstubAllGlobals();
  });

  it('falls back to the page when the modal cannot be loaded', async () => {
    const assign = vi.fn();
    vi.stubGlobal('location', { ...window.location, assign });
    vi.spyOn(window, 'fetch').mockResolvedValue(new Response('', { status: 401 }));
    const { q } = setup({}, {}, { endpoints: { page: '/chat/__uuid__', searchResults: '/chat/search/results', searchPage: '/chat/search', searchDialog: '/chat/search/dialog' } } as Partial<ChatConfig>);
    q<HTMLAnchorElement>('[data-part="message-search"]').click();
    await vi.waitFor(() => expect(assign).toHaveBeenCalledWith(expect.stringContaining('/chat/search?conversation=c1')));
    vi.unstubAllGlobals();
  });
});
