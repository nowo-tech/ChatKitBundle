import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { ChatConfig, ChatMessage, Contact, ConversationSummary, OwnStatus, RealtimeEvent } from '../src/types';
import { templatesRoot } from './support';

const api = {
  conversations: vi.fn(),
  conversation: vi.fn(),
  contacts: vi.fn(),
  openDirect: vi.fn(),
  openChannel: vi.fn(),
  openSupport: vi.fn(),
  messages: vi.fn(),
  send: vi.fn(),
  markRead: vi.fn(),
  typing: vi.fn(),
  buzz: vi.fn(),
  resolve: vi.fn(),
  realtime: vi.fn(),
  presence: vi.fn(),
  setStatus: vi.fn(),
  archive: vi.fn(),
  archiveRead: vi.fn(),
  pins: vi.fn(),
  pin: vi.fn(),
  pinnedLinks: vi.fn(),
  linkPreviews: vi.fn(),
  message: vi.fn(),
};
let realtimeHandlers: { onEvent: (event: RealtimeEvent) => void; onState: (connected: boolean) => void; onResumed: (() => void) | null } | null = null;
let apiHooks: { onCsrfRejected?: () => void } = {};
const playOnce = vi.fn();

vi.mock('../src/api', async (importOriginal) => {
  const original = await importOriginal<typeof import('../src/api')>();
  return {
    ...original,
    ChatApi: class {
      constructor(_config: unknown, hooks: { onCsrfRejected?: () => void } = {}) {
        apiHooks = hooks;
        return api;
      }
    },
  };
});
vi.mock('../src/realtime', () => ({
  ChatRealtime: class {
    constructor(_api: unknown, onEvent: (event: RealtimeEvent) => void, onState: (connected: boolean) => void, onResumed: (() => void) | null = null) {
      realtimeHandlers = { onEvent, onState, onResumed };
    }
    connect = vi.fn().mockResolvedValue(undefined);
    stop = vi.fn();
  },
}));
vi.mock('../src/sounds', () => ({ playOnce: (...args: unknown[]) => playOnce(...args) }));
const openCreateChannelDialog = vi.fn();
const openChannelSettings = vi.fn();
const openExploreChannels = vi.fn();
vi.mock('../src/channels', () => ({
  openCreateChannelDialog: (...args: unknown[]) => openCreateChannelDialog(...args),
  openExploreChannels: (...args: unknown[]) => openExploreChannels(...args),
  openChannelSettings: (...args: unknown[]) => openChannelSettings(...args),
}));

const { ChatDock } = await import('../src/dock');

const i18n: Record<string, string> = {
  launcher: 'Messaging', loading: 'Loading', empty_title: 'Nothing yet', empty_body: 'Start one', no_results: 'No matches', start_chat: 'Start',
  you: 'You', buzz_sent: '%name% buzzed', deleted_message: 'Deleted', moderated_message: 'Removed by a moderator', typing_many: 'Several typing', typing_one: '%name% typing',
  support_title: 'Administrators', support_hint: 'Help', channel: 'Channel', people_group: 'Groups', people_project: 'Projects',
  people_search: 'People', via_group: 'Group · %name%', via_project: 'Project · %name%', no_people: 'Nobody', more_tabs: '+%count%',
  filter_support: 'Support', unread: '%count% unread',
};

const config = (over: Partial<ChatConfig> = {}): ChatConfig => ({
  userUuid: 'me', csrf: 't', locale: 'en', contextChannel: null, pollMs: 4000, maxLength: 4000, editWindowSeconds: 900, reactions: ['👍'], linkPreviews: false,
  endpoints: { page: '/chat/__uuid__' } as ChatConfig['endpoints'], i18n, prefs: { sound: 'pop', buzz: true, presence: true }, isAgent: false, ...over,
});

const summary = (uuid: string, over: Partial<ConversationSummary> = {}): ConversationSummary => ({
  uuid, kind: 'direct', title: `T ${uuid}`, subtitle: `${uuid}@x`, initials: 'TT', peerUuid: `peer-${uuid}`, channelKey: null, supportStatus: null,
  canSend: true, peerOnline: false, unread: 0, lastMessageAt: '2026-10-15T10:00:00Z',
  lastMessage: { preview: 'hola', deleted: false, mine: false, authorName: 'Peer' }, ...over,
});

let ids = 100;
const message = (over: Partial<ChatMessage> = {}): ChatMessage => ({
  id: ids++, uuid: 'm', authorUuid: 'peer', authorName: 'Peer', authorInitials: 'PE', mine: false, kind: 'text', html: '<p>nuevo</p>',
  createdAt: '2026-10-15T11:00:00Z', edited: false, deleted: false, moderated: false, ...over,
});

/** Every dock a test mounted: destroyed after the test so no document listener outlives it. */
const mounted: { destroy(): void }[] = [];

function mount(conversations: ConversationSummary[], cfg: Partial<ChatConfig> = {}) {
  api.conversations.mockResolvedValue({ conversations, unreadTotal: 0 });
  const root = templatesRoot();
  document.body.append(root);
  const dock = new ChatDock(root, config(cfg));
  mounted.push(dock);
  const q = <T extends Element = HTMLElement>(selector: string) => root.querySelector<T>(selector) as T;
  const all = (selector: string) => [...root.querySelectorAll<HTMLElement>(selector)];
  return { dock, root, q, all };
}

async function flush(): Promise<void> {
  for (let i = 0; i < 6; i += 1) {
    await Promise.resolve();
  }
}

describe('ChatDock', () => {
  beforeEach(() => {
    vi.useFakeTimers();
    window.localStorage.clear();
    window.sessionStorage.clear();
    Element.prototype.scrollTo = vi.fn();
    vi.stubGlobal('requestAnimationFrame', (cb: FrameRequestCallback) => {
      cb(0);
      return 1;
    });
    for (const fn of Object.values(api)) {
      fn.mockReset();
    }
    api.messages.mockResolvedValue({ messages: [], hasMore: false, readUpTo: null, readers: [] });
    api.markRead.mockResolvedValue(undefined);
    api.presence.mockResolvedValue({ online: [], statuses: {}, me: null });
    api.contacts.mockResolvedValue([]);
    api.conversation.mockRejectedValue(new Error('unknown'));
    api.openDirect.mockResolvedValue(summary('d'));
    api.openChannel.mockResolvedValue(summary('p', { kind: 'channel' }));
    api.openSupport.mockResolvedValue(summary('s', { kind: 'support' }));
    playOnce.mockReset();
    Object.defineProperty(window, 'innerWidth', { configurable: true, value: 1440 });
  });
  afterEach(() => {
    mounted.splice(0).forEach((dock) => dock.destroy());
    vi.useRealTimers();
    vi.unstubAllGlobals();
    document.body.replaceChildren();
    window.history.replaceState(null, '', '/');
  });

  it('2.19: offers Create channel, opens it from ?new=channel, and the channel settings of an owned channel', async () => {
    const channels = { canCreate: true, endpoints: { scopes: '/s', create: '/c', people: '/p', groups: '/g', channel: '/ch/__uuid__', archive: '/a', leave: '/l', members: '/m', member: '/m/__rule__', role: '/r', explore: '/e', join: '/j/__uuid__' } };
    openCreateChannelDialog.mockImplementation(async (_host: unknown, _returnTo: unknown, done: (channel: { conversationUuid: string }) => void) => {
      done({ conversationUuid: 'own' });
      return document.createElement('dialog');
    });
    openChannelSettings.mockResolvedValue(document.createElement('dialog'));
    api.conversation.mockResolvedValue(summary('own', { kind: 'channel', channelKey: 'chatkit:1', channel: { uuid: 'ch-1', visibility: 'public', archived: false, myRole: 'admin' } }));
    window.history.replaceState(null, '', '/?new=channel');
    const { dock, q, all } = mount([], { channels });
    await dock.start();
    await flush();
    expect(openCreateChannelDialog).toHaveBeenCalledTimes(1);
    expect(window.location.search).toBe('');
    q<HTMLButtonElement>('[data-part="create-channel"]').click();
    expect(openCreateChannelDialog).toHaveBeenCalledTimes(2);
    await flush();
    await flush();
    const settings = all('[data-part="channel-settings"]');
    expect(settings.length).toBeGreaterThan(0);
    settings[0]?.click();
    all('[data-part="channel-add"]')[0]?.click();
    expect(openChannelSettings).toHaveBeenCalledTimes(2);
    expect(openChannelSettings.mock.calls[1]?.[4]).toBe(true);
    openCreateChannelDialog.mockReset();
    openChannelSettings.mockReset();
  });

  it('2.21: offers Explore channels and opens it from ?browse=channels', async () => {
    openExploreChannels.mockImplementation((_host: unknown, _returnTo: unknown, open: (conversationUuid: string) => void) => {
      open('own');
      return document.createElement('dialog');
    });
    api.conversation.mockResolvedValue(summary('own', { kind: 'channel', channelKey: 'chatkit:1' }));
    window.history.replaceState(null, '', '/?browse=channels&x=1');
    const { dock, q } = mount([], { channels: { canCreate: false, endpoints: {} as never } });
    await dock.start();
    await flush();
    expect(openExploreChannels).toHaveBeenCalledTimes(1);
    expect(window.location.search).toBe('?x=1');
    q<HTMLButtonElement>('[data-part="explore-channels"]').click();
    expect(openExploreChannels).toHaveBeenCalledTimes(2);
    expect(api.conversation).toHaveBeenCalledWith('own');
    openExploreChannels.mockReset();
  });

  it('2.21: no Explore channels while channels are off', async () => {
    window.history.replaceState(null, '', '/?browse=channels');
    const { dock, q } = mount([], {});
    await dock.start();
    await flush();
    expect(q('[data-part="explore-channels"]')).toBeNull();
    expect(openExploreChannels).not.toHaveBeenCalled();
  });

  it('2.19: no Create channel without the right', async () => {
    const { dock, q } = mount([], { channels: { canCreate: false, endpoints: {} as never } });
    await dock.start();
    await flush();
    expect(q('[data-part="create-channel"]')).toBeNull();
  });

  it('renders the launcher, list, filters, search and unread badge', async () => {
    const { dock, q, all } = mount([
      summary('a', { unread: 120 }),
      summary('b', { kind: 'channel', title: '#Acme', lastMessage: { preview: 'x', deleted: false, mine: false, authorName: 'Ana' } }),
      summary('c', { kind: 'support', title: 'Administrators', lastMessage: { preview: '', deleted: false, buzz: true, mine: true, authorName: null } }),
      summary('d', { lastMessage: { preview: '', deleted: true, mine: false, authorName: null } }),
      summary('m', { lastMessage: { preview: '', deleted: true, moderated: true, mine: false, authorName: 'Ana' } }),
      summary('e', { lastMessage: { preview: 'mio', deleted: false, mine: true, authorName: 'Me' } }),
      summary('f', { kind: 'support', lastMessage: { preview: '', deleted: false, buzz: true, mine: false, authorName: null } }),
      summary('empty', { lastMessage: null }),
      summary('ch', { kind: 'channel', lastMessage: null, lastMessageAt: null }),
    ]);
    expect(q('.nowo-chat-list').textContent).toBe('');
    (dock as unknown as { renderList: () => void }).renderList();
    expect(q('.nowo-chat-list .nowo-chat-list__empty-title').textContent).toBe('Loading');
    await dock.start();
    expect(q('.nowo-chat-launcher__label').textContent).toBe('Messaging');
    expect(q('.nowo-chat-launcher .nowo-chat-badge [aria-hidden]').textContent).toBe('99+');
    expect(q('.nowo-chat-launcher .nowo-chat-badge .nowo-chat-sr-only').textContent).toBe('120 unread');
    expect(all('.nowo-chat-list .nowo-chat-row')).toHaveLength(8);
    expect(q('.nowo-chat-list').textContent).toContain('Ana: x');
    expect(q('.nowo-chat-list').textContent).toContain('You buzzed');
    expect(q('.nowo-chat-list').textContent).toContain('T f buzzed');
    expect(q('.nowo-chat-list').textContent).toContain('Deleted');
    // 1.15.3 (DP-L4): a moderator's removal reads as such in the list, not as the author's deletion.
    expect(q('.nowo-chat-list').textContent).toContain('Removed by a moderator');
    expect(q('.nowo-chat-list').textContent).toContain('You: mio');
    expect(q('.nowo-chat-row__tag').textContent).toBe('Support');

    q('.nowo-chat-launcher').click();
    expect(q('.nowo-chat-panel').classList.contains('is-open')).toBe(true);
    const chip = (filter: string) => q<HTMLButtonElement>(`.nowo-chat-chip[data-filter="${filter}"]`);
    chip('unread').click();
    expect(all('.nowo-chat-list .nowo-chat-row')).toHaveLength(1);
    chip('channel').click();
    expect(all('.nowo-chat-list .nowo-chat-row')).toHaveLength(2);
    chip('support').click();
    expect(all('.nowo-chat-list .nowo-chat-row')).toHaveLength(2);
    chip('all').click();
    const search = q<HTMLInputElement>('.nowo-chat-panel__list .nowo-chat-search');
    search.value = 'zzz';
    search.dispatchEvent(new Event('input'));
    expect(q('.nowo-chat-list__empty-title').textContent).toBe('No matches');
    search.value = 'a@x';
    search.dispatchEvent(new Event('input'));
    expect(all('.nowo-chat-list .nowo-chat-row')).toHaveLength(1);

    // Escape closes the list and returns focus to the launcher.
    q('.nowo-chat-panel').dispatchEvent(new KeyboardEvent('keydown', { key: 'Tab' }));
    q('.nowo-chat-panel').dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
    expect(q('.nowo-chat-panel').classList.contains('is-open')).toBe(false);
    vi.advanceTimersByTime(300);
  });

  it('shows the empty state with a start button, and the offline state', async () => {
    const { dock, q, root } = mount([]);
    await dock.start();
    expect(q('.nowo-chat-list__empty-title').textContent).toBe('Nothing yet');
    api.contacts.mockResolvedValue([]);
    q<HTMLButtonElement>('.nowo-chat-list__start').click();
    await flush();
    expect(q<HTMLElement>('.nowo-chat-picker').hidden).toBe(false);
    expect(q('.nowo-chat-picker__results').textContent).toContain('Nobody');

    api.conversations.mockRejectedValue(new Error('offline'));
    document.dispatchEvent(new Event('visibilitychange'));
    await flush();
    expect(root.classList.contains('is-offline')).toBe(true);
    api.conversations.mockReset();
  });

  it('opens windows from the list, minimises, closes and keeps them across reloads', async () => {
    const { dock, q, all, root } = mount([summary('a'), summary('b')]);
    await dock.start();
    q('.nowo-chat-launcher').click();
    all('.nowo-chat-list .nowo-chat-row')[0]?.click();
    await flush();
    expect(all('.nowo-chat-window')).toHaveLength(1);
    expect(q('.nowo-chat-window').classList.contains('is-entering')).toBe(true);
    expect(q<HTMLAnchorElement>('.nowo-chat-window__popout').getAttribute('href')).toBe('/chat/a');
    vi.advanceTimersByTime(300);

    dock.minimise('a', true);
    expect(q('.nowo-chat-window').classList.contains('is-minimised')).toBe(true);
    dock.minimise('zzz', true);
    dock.saveDraft('a', 'hola');
    expect(dock.draft('a')).toBe('hola');
    dock.saveDraft('a', '  ');
    expect(dock.draft('a')).toBe('');

    // A new dock (next page) restores the window without entry motion.
    const again = new ChatDock(templatesRoot(), config());
    mounted.push(again);
    document.body.append((again as unknown as { root: HTMLElement }).root);
    await again.start();
    expect((again as unknown as { root: HTMLElement }).root.querySelector('.nowo-chat-window.is-entering')).toBeNull();
    expect((again as unknown as { root: HTMLElement }).root.querySelectorAll('.nowo-chat-window')).toHaveLength(1);

    // With a transition the window fades first, inert, and the list panel's body does too.
    const closing = again as unknown as { root: HTMLElement; panelBody: HTMLElement };
    const style = vi.spyOn(window, 'getComputedStyle').mockReturnValue({ transitionDuration: '150ms', transitionDelay: '0s' } as CSSStyleDeclaration);
    const fading = closing.root.querySelector<HTMLElement>('.nowo-chat-window') as HTMLElement;
    again.close('a');
    expect(fading.isConnected).toBe(true);
    expect(fading.hasAttribute('inert')).toBe(true);
    expect(fading.hasAttribute('data-nowo-chat-closing')).toBe(true);
    fading.dispatchEvent(new Event('transitionend'));
    expect(fading.isConnected).toBe(false);
    style.mockRestore();

    dock.close('a');
    expect(root.querySelectorAll('.nowo-chat-window')).toHaveLength(0);
  });

  it('tucks the whole dock into an edge tab and brings it back as it was', async () => {
    const { dock, q, all, root } = mount([summary('a', { unread: 2 }), summary('b')]);
    await dock.start();
    const edge = q<HTMLButtonElement>('.nowo-chat-edge');
    expect(edge.hidden).toBe(true);
    expect(edge.getAttribute('aria-label')).toBeTruthy();
    q('.nowo-chat-launcher').click();
    all('.nowo-chat-list .nowo-chat-row')[0]?.click();
    await flush();
    expect(all('.nowo-chat-window')).toHaveLength(1);

    // Tuck: list and windows leave the screen (inert), the edge tab shows the unread count and takes focus.
    q<HTMLButtonElement>('.nowo-chat-panel__tuck').click();
    expect(root.classList.contains('is-tucked')).toBe(true);
    expect(q<HTMLElement>('.nowo-chat-dock').inert).toBe(true);
    expect(edge.hidden).toBe(false);
    expect(document.activeElement).toBe(edge);
    expect(q('.nowo-chat-edge .nowo-chat-badge').hidden).toBe(false);
    expect(q('.nowo-chat-edge .nowo-chat-badge').textContent).toContain('2');
    dock.setTucked(true);
    expect(edge.hidden).toBe(false);

    // The next page keeps it tucked, with the same layout behind it.
    const again = new ChatDock(templatesRoot(), config());
    mounted.push(again);
    const againRoot = (again as unknown as { root: HTMLElement }).root;
    document.body.append(againRoot);
    await again.start();
    expect(againRoot.classList.contains('is-tucked')).toBe(true);
    expect(againRoot.querySelectorAll('.nowo-chat-window')).toHaveLength(1);

    // Back: same list and window, focus on the launcher.
    edge.click();
    expect(root.classList.contains('is-tucked')).toBe(false);
    expect(q<HTMLElement>('.nowo-chat-dock').inert).toBe(false);
    expect(edge.hidden).toBe(true);
    expect(document.activeElement).toBe(q('.nowo-chat-launcher'));
    expect(q('.nowo-chat-panel').classList.contains('is-open')).toBe(true);
    expect(all('.nowo-chat-window')).toHaveLength(1);

    // Opening a conversation (link, push, list) while tucked shows the dock again.
    dock.setTucked(true);
    await dock.open(summary('b'));
    expect(root.classList.contains('is-tucked')).toBe(false);

    dock.destroy();
    expect(root.querySelector('.nowo-chat-edge')).toBeNull();
  });

  it('puts windows that do not fit into the "+N" menu', async () => {
    Object.defineProperty(window, 'innerWidth', { configurable: true, value: 800 });
    const { dock, q, all } = mount([summary('a'), summary('b'), summary('c')]);
    await dock.start();
    for (const uuid of ['a', 'b', 'c']) {
      await dock.open(summary(uuid));
    }
    expect(all('.nowo-chat-window:not([hidden])')).toHaveLength(1);
    expect(q<HTMLElement>('.nowo-chat-overflow').hidden).toBe(false);
    expect(q('.nowo-chat-overflow__btn').textContent).toBe('+2');
    q('.nowo-chat-overflow__btn').click();
    expect(q<HTMLElement>('.nowo-chat-overflow__menu').hidden).toBe(false);
    q('.nowo-chat-overflow__btn').click();
    q('.nowo-chat-overflow__btn').click();
    document.body.click();
    expect(q<HTMLElement>('.nowo-chat-overflow__menu').hidden).toBe(true);
    q('.nowo-chat-overflow__btn').click();
    q('.nowo-chat-overflow__item').click();
    await flush();
    expect(q<HTMLElement>('.nowo-chat-overflow__menu').hidden).toBe(true);
    window.dispatchEvent(new Event('resize'));

    // A stored tab whose summary is unknown (not in the list).
    const store = JSON.parse(window.localStorage.getItem('nowo-chat:me') ?? '{}');
    store.tabs.push({ uuid: 'ghost', minimised: false });
    window.localStorage.setItem('nowo-chat:me', JSON.stringify(store));
    api.conversation.mockRejectedValueOnce(new Error('gone'));
    const other = mount([summary('a')]);
    await other.dock.start();
    await flush();
    const after = JSON.parse(window.localStorage.getItem('nowo-chat:me') ?? '{}');
    expect(after.tabs.some((tab: { uuid: string }) => tab.uuid === 'ghost')).toBe(false);
  });

  it('loads a stored tab that is not in the list', async () => {
    window.localStorage.setItem('nowo-chat:me', JSON.stringify({ listOpen: false, tabs: [{ uuid: 'late', minimised: false }], drafts: {} }));
    api.conversation.mockResolvedValueOnce(summary('late'));
    const { dock, all } = mount([]);
    await dock.start();
    await flush();
    expect(all('.nowo-chat-window')).toHaveLength(1);
  });

  describe('a channel the host refuses to open (1.21)', () => {
    const denied = async () => {
      const { ChatApiError } = await import('../src/api');
      return new ChatApiError(403, 'channel_denied', '<img src=x onerror=alert(1)> Your plan allows 3 channels.');
    };

    it('says why in the people picker, as text', async () => {
      const { q, all } = mount([], { contextChannel: { key: 'project:x', label: 'Acme' } });
      await flush();
      q('.nowo-chat-launcher, [data-part="launcher"]')?.click();
      q('.nowo-chat-panel__compose').click();
      await flush();
      api.openChannel.mockRejectedValueOnce(await denied());
      all('.nowo-chat-picker .nowo-chat-row').find((row) => row.textContent?.includes('#Acme'))?.click();
      await flush();

      const alert = q('.nowo-chat-picker__results [role="alert"]');
      expect(alert.textContent).toContain('<img src=x onerror=alert(1)> Your plan allows 3 channels.');
      expect(alert.querySelector('img')).toBeNull();
      expect(q<HTMLElement>('.nowo-chat-picker').hidden).toBe(false);
    });

    it('says why after a link outside the dock, with the list open, and keeps the generic error for the rest', async () => {
      const { q } = mount([]);
      await flush();
      const link = document.createElement('a');
      link.dataset.nowoChatOpen = 'channel:project:x';
      document.body.append(link);

      api.openChannel.mockRejectedValueOnce(await denied());
      link.click();
      await flush();
      const toast = q('[data-testid="nowo-chat-toast"]');
      expect(toast.hidden).toBe(false);
      expect(toast.textContent).toBe('<img src=x onerror=alert(1)> Your plan allows 3 channels.');
      expect(toast.querySelector('img')).toBeNull();
      expect(q<HTMLElement>('[data-part="panel-body"]').closest<HTMLElement>('[hidden]')).toBeNull();

      vi.advanceTimersByTime(6_000);
      api.openChannel.mockRejectedValueOnce(await denied());
      link.click();
      await flush();
      expect(toast.hidden).toBe(false);

      vi.advanceTimersByTime(6_000);
      api.openChannel.mockRejectedValueOnce(new Error('network'));
      link.click();
      await flush();
      expect(toast.hidden).toBe(true);
      expect(q('.nowo-chat-status').textContent).toBe('error');
    });
  });

  it('uses the people picker: pinned rows, sections, search debounce and errors', async () => {
    const contacts: Contact[] = [
      { uuid: 'u1', name: 'Lucía', email: 'l@x', initials: 'LU', source: 'group', via: 'Backend' },
      { uuid: 'u2', name: 'Carlos', email: 'c@x', initials: 'CA', source: 'project', via: 'Acme' },
      { uuid: 'u3', name: 'Eve', email: 'e@x', initials: 'EV', source: 'admin', via: '' },
    ];
    api.contacts.mockResolvedValue(contacts);
    const { dock, q, all } = mount([], { contextChannel: { key: 'project:p1', label: 'Acme' } });
    await dock.start();
    q('.nowo-chat-panel__compose').click();
    await flush();
    expect(q('.nowo-chat-picker__results').textContent).toContain('Administrators');
    expect(q('.nowo-chat-picker__results').textContent).toContain('#Acme');
    expect(q('.nowo-chat-picker__results').textContent).toContain('Group · Backend');
    expect(q('.nowo-chat-picker__results').textContent).toContain('Project · Acme');
    expect(q('.nowo-chat-picker__results').textContent).toContain('e@x');

    const input = q<HTMLInputElement>('.nowo-chat-picker .nowo-chat-search');
    input.value = 'zz';
    input.dispatchEvent(new Event('input'));
    input.dispatchEvent(new Event('input'));
    api.contacts.mockResolvedValueOnce([]);
    vi.advanceTimersByTime(250);
    await flush();
    expect(q('.nowo-chat-picker__results').textContent?.trim()).toBe('Nobody');

    // A slow answer for an old query is ignored.
    let resolveOld: (value: Contact[]) => void = () => undefined;
    api.contacts.mockImplementationOnce(() => new Promise<Contact[]>((r) => (resolveOld = r)));
    input.value = 'old';
    input.dispatchEvent(new Event('input'));
    vi.advanceTimersByTime(250);
    api.contacts.mockResolvedValueOnce([contacts[0] as Contact]);
    input.value = 'luc';
    input.dispatchEvent(new Event('input'));
    vi.advanceTimersByTime(250);
    await flush();
    resolveOld([]);
    await flush();
    expect(q('.nowo-chat-picker__results').textContent).toContain('Lucía');

    api.contacts.mockRejectedValueOnce(new Error('x'));
    input.value = 'adm';
    input.dispatchEvent(new Event('input'));
    vi.advanceTimersByTime(250);
    await flush();
    expect(q('.nowo-chat-picker__results [role="alert"]').textContent).toBe('error');

    // Pick: direct, project, support, and a failing pick.
    api.contacts.mockResolvedValue(contacts);
    q('.nowo-chat-picker__back').click();
    q('.nowo-chat-panel__compose').click();
    await flush();
    api.openDirect.mockResolvedValueOnce(summary('d1'));
    all('.nowo-chat-picker .nowo-chat-row').find((row) => row.textContent?.includes('Lucía'))?.click();
    await flush();
    expect(q<HTMLElement>('.nowo-chat-picker').hidden).toBe(true);
    q('.nowo-chat-panel__compose').click();
    await flush();
    api.openChannel.mockResolvedValueOnce(summary('p', { kind: 'channel' }));
    all('.nowo-chat-picker .nowo-chat-row').find((row) => row.textContent?.includes('#Acme'))?.click();
    await flush();
    q('.nowo-chat-panel__compose').click();
    await flush();
    api.openSupport.mockResolvedValueOnce(summary('s', { kind: 'support' }));
    all('.nowo-chat-picker .nowo-chat-row').find((row) => row.textContent?.includes('Administrators'))?.click();
    await flush();
    q('.nowo-chat-panel__compose').click();
    await flush();
    api.openDirect.mockRejectedValueOnce(new Error('denied'));
    const carlos = all('.nowo-chat-picker .nowo-chat-row').find((row) => row.textContent?.includes('Carlos')) as HTMLButtonElement;
    carlos.click();
    await flush();
    expect(carlos.classList.contains('is-error')).toBe(true);
    expect(carlos.disabled).toBe(false);

    q('.nowo-chat-panel').dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
    expect(q<HTMLElement>('.nowo-chat-picker').hidden).toBe(true);
  });

  it('1.24: muted conversations leave the total badge and ring nothing; system lines ring nothing', async () => {
    const future = '9999-12-31T23:59:59+00:00';
    const { dock, q } = mount([summary('a', { unread: 2 }), summary('m', { unread: 5, mutedUntil: future })]);
    await dock.start();
    expect(q('.nowo-chat-launcher .nowo-chat-badge [aria-hidden]').textContent).toBe('2');
    const rt = realtimeHandlers as NonNullable<typeof realtimeHandlers>;
    vi.spyOn(document, 'hasFocus').mockReturnValue(false);
    rt.onEvent({ type: 'message', conversationUuid: 'm', message: message() });
    rt.onEvent({ type: 'message', conversationUuid: 'm', message: message({ kind: 'buzz', html: '' }) });
    rt.onEvent({ type: 'message', conversationUuid: 'a', message: message({ kind: 'system', authorUuid: null, html: '<p>Renamed</p>' }) });
    expect(playOnce).not.toHaveBeenCalled();
    expect(q('.nowo-chat-launcher .nowo-chat-badge [aria-hidden]').textContent).toBe('3');
    rt.onEvent({ type: 'message', conversationUuid: 'a', message: message() });
    expect(playOnce).toHaveBeenCalledTimes(1);
  });

  it('reacts to realtime events: messages, reads, typing, conversation changes, buzz and sounds', async () => {
    const { dock, q, root } = mount([summary('a'), summary('b'), summary('sup', { kind: 'support' })]);
    await dock.start();
    const rt = realtimeHandlers as NonNullable<typeof realtimeHandlers>;
    rt.onState(true);
    expect(root.classList.contains('is-live')).toBe(true);
    rt.onState(true);
    rt.onState(false);

    // List-only conversation: preview, unread and a sound.
    vi.spyOn(document, 'hasFocus').mockReturnValue(true);
    rt.onEvent({ type: 'message', conversationUuid: 'b', message: message() });
    expect(q('.nowo-chat-list').textContent).toContain('nuevo');
    expect(playOnce).toHaveBeenCalledWith(expect.stringMatching(/^msg-/), 'pop', 100);
    rt.onEvent({ type: 'message', conversationUuid: 'b', message: message({ authorUuid: 'me' }) });
    api.conversations.mockResolvedValueOnce({ conversations: [summary('a'), summary('b'), summary('new')], unreadTotal: 0 });
    rt.onEvent({ type: 'message', conversationUuid: 'new', message: message() });
    await flush();

    // Open window in front: no sound.
    await dock.open(summary('a'));
    playOnce.mockClear();
    rt.onEvent({ type: 'message', conversationUuid: 'a', message: message() });
    expect(playOnce).not.toHaveBeenCalled();

    rt.onEvent({ type: 'typing', conversationUuid: 'a', userUuid: 'peer', userName: 'Peer' });
    rt.onEvent({ type: 'typing', conversationUuid: 'a', userUuid: 'peer', userName: 'Peer' });
    rt.onEvent({ type: 'typing', conversationUuid: 'b', userUuid: 'peer', userName: 'Peer' });
    expect(q('.nowo-chat-row.is-typing')).not.toBeNull();
    vi.advanceTimersByTime(5_100);
    expect(q('.nowo-chat-row.is-typing')).toBeNull();

    rt.onEvent({ type: 'read', conversationUuid: 'a', userUuid: 'peer', userName: 'Peer', messageId: 999 });
    rt.onEvent({ type: 'read', conversationUuid: 'b', userUuid: 'me', userName: 'Me', messageId: 999 });
    rt.onEvent({ type: 'read', conversationUuid: 'zz', userUuid: 'me', userName: 'Me', messageId: 1 });

    api.conversation.mockResolvedValueOnce(summary('sup', { kind: 'support', supportStatus: 'resolved' }));
    rt.onEvent({ type: 'conversation', conversationUuid: 'sup' });
    api.conversation.mockRejectedValueOnce(new Error('x'));
    rt.onEvent({ type: 'conversation', conversationUuid: 'sup' });
    await flush();

    // Buzz: opens a minimised / closed window, shakes once and plays the buzz sound.
    dock.minimise('a', true);
    rt.onEvent({ type: 'message', conversationUuid: 'a', message: message({ kind: 'buzz', html: '' }) });
    vi.advanceTimersByTime(200);
    expect(q('.nowo-chat-window[data-buzzed-at]')).not.toBeNull();
    expect(playOnce).toHaveBeenCalledWith(expect.stringMatching(/^buzz-/), 'buzz', 100);
    rt.onEvent({ type: 'message', conversationUuid: 'unknown-buzz', message: message({ kind: 'buzz', html: '' }) });
    await flush();

    // Hidden tab: sound plays even with the window open.
    playOnce.mockClear();
    Object.defineProperty(document, 'visibilityState', { configurable: true, value: 'hidden' });
    rt.onEvent({ type: 'message', conversationUuid: 'a', message: message() });
    expect(playOnce).toHaveBeenCalled();
    Object.defineProperty(document, 'visibilityState', { configurable: true, value: 'visible' });
  });

  it('shows a channel line in the list without an author prefix (2.39, spec 024)', async () => {
    const { dock, q } = mount([
      summary('b', { kind: 'channel', title: '#ops', lastMessage: { preview: 'A moderator made the channel private', deleted: false, system: true, mine: false, authorName: null } }),
      summary('c', { kind: 'channel', title: '#dev', lastMessage: { preview: 'Ana renamed the channel', deleted: false, system: true, mine: true, authorName: null } }),
    ]);
    await dock.start();
    expect(q('.nowo-chat-list').textContent).toContain('A moderator made the channel private');
    expect(q('.nowo-chat-list').textContent).not.toContain(': A moderator');
    expect(q('.nowo-chat-list').textContent).not.toContain('You: Ana renamed');
    // Live: a system line of the realtime feed keeps no author either (never "Deleted user: …").
    realtimeHandlers?.onEvent({ type: 'message', conversationUuid: 'b', message: message({ kind: 'system', authorUuid: null, authorName: null, html: '<p>A moderator archived the channel</p>' }) });
    expect(q('.nowo-chat-list').textContent).toContain('A moderator archived the channel');
    expect(q('.nowo-chat-list').textContent).not.toContain(': A moderator archived');
  });

  it('ignores buzzes when the user turned them off', async () => {
    const { dock } = mount([summary('a')], { prefs: { sound: 'none', buzz: false, presence: true } });
    await dock.start();
    realtimeHandlers?.onEvent({ type: 'message', conversationUuid: 'a', message: message({ kind: 'buzz', html: '' }) });
    expect(playOnce).not.toHaveBeenCalled();
  });

  it('applies message updates (edit, delete, reactions) to an open window only', async () => {
    const original = message({ html: '<p>before</p>' });
    api.messages.mockResolvedValue({ messages: [original], hasMore: false, readUpTo: null, readers: [] });
    const { dock, q } = mount([summary('a')]);
    await dock.start();
    await dock.open(summary('a'));
    await flush();
    realtimeHandlers?.onEvent({ type: 'message_updated', conversationUuid: 'a', message: { ...original, html: '<p>after</p>', edited: true } });
    expect(q(`[data-id="${original.id}"] .nowo-chat-bubble`).textContent).toBe('after');
    realtimeHandlers?.onEvent({ type: 'message_updated', conversationUuid: 'closed', message: original });
    expect(playOnce).not.toHaveBeenCalled();
  });

  it('fetches the viewer\'s cards of a realtime message whose references are pending', async () => {
    const original = message({ html: '<p>before</p>' });
    api.messages.mockResolvedValue({ messages: [original], hasMore: false, readUpTo: null, readers: [] });
    const { dock, q } = mount([summary('a')]);
    await dock.start();
    await dock.open(summary('a'));
    await flush();
    const pending = { ...original, html: '<p><span class="nowo-chat-ref-slot"></span></p>', refsPending: true };
    api.message.mockResolvedValueOnce({ ...original, html: '<p><span class="nowo-chat-ref nowo-chat-ref--restricted"><span class="nowo-chat-ref__title">Hidden</span></span></p>' });
    realtimeHandlers?.onEvent({ type: 'message_updated', conversationUuid: 'a', message: pending });
    await flush();
    expect(api.message).toHaveBeenCalledWith('a', original.uuid);
    expect(q(`[data-id="${original.id}"] .nowo-chat-ref__title`).textContent).toBe('Hidden');

    // A failed fetch keeps the empty slot; a closed window is not repainted.
    api.message.mockRejectedValueOnce(new Error('offline'));
    realtimeHandlers?.onEvent({ type: 'message_updated', conversationUuid: 'a', message: pending });
    await flush();
    expect(q(`[data-id="${original.id}"] .nowo-chat-ref-slot`)).not.toBeNull();
    api.message.mockResolvedValueOnce(original);
    realtimeHandlers?.onEvent({ type: 'message', conversationUuid: 'closed', message: { ...message(), refsPending: true } });
    await flush();
  });

  it('2.4: fetches the message of an ids-only realtime event, then applies it; a failed fetch refreshes the list', async () => {
    const original = message({ html: '<p>before</p>' });
    api.messages.mockResolvedValue({ messages: [original], hasMore: false, readUpTo: null, readers: [] });
    const { dock, q } = mount([summary('a')]);
    await dock.start();
    await dock.open(summary('a'));
    await flush();
    api.message.mockResolvedValueOnce({ ...original, html: '<p>after</p>' });
    realtimeHandlers?.onEvent({ type: 'message_updated', conversationUuid: 'a', messageUuid: original.uuid, messageId: original.id, deleted: false });
    await flush();
    expect(api.message).toHaveBeenCalledWith('a', original.uuid);
    expect(q(`[data-id="${original.id}"]`).textContent).toContain('after');

    // A new message that cannot be fetched (deleted, not visible any more): the list is read again.
    api.conversations.mockClear();
    api.message.mockRejectedValueOnce(new Error('not_found'));
    realtimeHandlers?.onEvent({ type: 'message', conversationUuid: 'a', messageUuid: 'gone', messageId: 99, deleted: false });
    await flush();
    expect(api.conversations).toHaveBeenCalled();

    // A changed message that cannot be fetched: nothing else happens.
    api.conversations.mockClear();
    api.message.mockRejectedValueOnce(new Error('not_found'));
    realtimeHandlers?.onEvent({ type: 'message_updated', conversationUuid: 'a', messageUuid: 'gone', messageId: 99, deleted: true });
    await flush();
    expect(api.conversations).not.toHaveBeenCalled();
  });

  it('2.4: names the people of ids-only typing and read events from what the window knows; a status without text reloads the list', async () => {
    const original = message({ authorUuid: 'author-x', authorName: 'Xavi' });
    api.messages.mockResolvedValue({ messages: [original], hasMore: false, readUpTo: null, readers: [{ userUuid: 'reader-r', name: 'Rosa', messageId: 1 }] });
    const { dock } = mount([summary('a')]);
    await dock.start();
    await dock.open(summary('a'));
    await flush();
    const thread = (dock as unknown as { windows: Map<string, { nameOf(uuid: string): string; typingLabel(): string | null }> }).windows.get('a') as { nameOf(uuid: string): string; typingLabel(): string | null };
    expect(thread.nameOf('reader-r')).toBe('Rosa');
    expect(thread.nameOf('author-x')).toBe('Xavi');
    expect(thread.nameOf('peer-a')).toBe('T a');
    expect(thread.nameOf('stranger')).toBe('');
    realtimeHandlers?.onEvent({ type: 'typing', conversationUuid: 'a', userUuid: 'peer-a' });
    realtimeHandlers?.onEvent({ type: 'read', conversationUuid: 'a', userUuid: 'peer-a', messageId: original.id });
    realtimeHandlers?.onEvent({ type: 'typing', conversationUuid: 'closed', userUuid: 'peer-a' });
    realtimeHandlers?.onEvent({ type: 'read', conversationUuid: 'closed', userUuid: 'peer-a', messageId: 1 });
    expect(thread.typingLabel()).toBe('T a typing');
    api.conversations.mockClear();
    realtimeHandlers?.onEvent({ type: 'status', userUuid: 'peer-a', status: 'away' });
    // 2.4.1 (audit ZBWv-I3): a burst of status changes reloads the list once, after the window.
    realtimeHandlers?.onEvent({ type: 'status', userUuid: 'peer-b', status: 'dnd' });
    realtimeHandlers?.onEvent({ type: 'status', userUuid: 'peer-c', status: 'dnd' });
    await flush();
    expect(api.conversations).not.toHaveBeenCalled();
    await vi.advanceTimersByTimeAsync(1500);
    await flush();
    expect(api.conversations).toHaveBeenCalledTimes(1);
    // The next burst gets its own reload.
    realtimeHandlers?.onEvent({ type: 'status', userUuid: 'peer-a', status: 'dnd' });
    await vi.advanceTimersByTimeAsync(1500);
    await flush();
    expect(api.conversations).toHaveBeenCalledTimes(2);
    // A pending reload is dropped with the dock.
    realtimeHandlers?.onEvent({ type: 'status', userUuid: 'peer-a', status: 'away' });
    dock.destroy();
    await vi.advanceTimersByTimeAsync(1500);
    expect(api.conversations).toHaveBeenCalledTimes(2);
  });

  it('opens conversations from data-nowo-chat-open links (support with context, people, channels)', async () => {
    const { dock, all, q } = mount([]);
    await dock.start();
    const link = (attrs: Record<string, string>): HTMLAnchorElement => {
      const element = document.createElement('a');
      element.href = '#report';
      for (const [name, value] of Object.entries(attrs)) {
        element.setAttribute(name, value);
      }
      element.append(document.createElement('span'));
      document.body.append(element);
      return element;
    };
    const report = link({ 'data-nowo-chat-open': 'support', 'data-nowo-chat-context-url': '/projects/x/issues/9', 'data-nowo-chat-context-label': 'Issue #9' });
    const click = new MouseEvent('click', { bubbles: true, cancelable: true });
    (report.firstElementChild as HTMLElement).dispatchEvent(click);
    expect(click.defaultPrevented).toBe(true);
    await flush();
    expect(api.openSupport).toHaveBeenCalledWith({ url: '/projects/x/issues/9', label: 'Issue #9' });
    expect(all('.nowo-chat-window')).toHaveLength(1);

    link({ 'data-nowo-chat-open': 'support' }).click();
    await flush();
    expect(api.openSupport).toHaveBeenLastCalledWith(undefined);
    link({ 'data-nowo-chat-open': 'user:peer-1' }).click();
    await flush();
    expect(api.openDirect).toHaveBeenCalledWith('peer-1');
    link({ 'data-nowo-chat-open': 'channel:project:1' }).click();
    await flush();
    expect(api.openChannel).toHaveBeenCalledWith('project:1');
    api.conversation.mockResolvedValueOnce(summary('c-42'));
    link({ 'data-nowo-chat-open': 'conversation:c-42' }).click();
    await flush();
    expect(api.conversation).toHaveBeenCalledWith('c-42');
    link({ 'data-nowo-chat-open': 'nothing' }).click();
    link({ 'data-nowo-chat-open': 'support', 'data-nowo-chat-context-label': 'Only a label' }).click();
    await flush();
    expect(api.openSupport).toHaveBeenLastCalledWith({ label: 'Only a label' });

    // A failure shows the status line for a few seconds; ordinary clicks are ignored.
    api.openDirect.mockRejectedValueOnce(new Error('denied'));
    link({ 'data-nowo-chat-open': 'user:x' }).click();
    await flush();
    await flush();
    expect(q('.nowo-chat-status').hidden).toBe(false);
    vi.advanceTimersByTime(4_000);
    expect(q('.nowo-chat-status').hidden).toBe(true);
    document.body.dispatchEvent(new MouseEvent('click', { bubbles: true }));
    dock.destroy();
  });

  it('receives the other tabs over BroadcastChannel until destroyed', async () => {
    vi.useRealTimers();
    const { dock, q } = mount([summary('a', { unread: 3 })]);
    await dock.start();
    expect(q('.nowo-chat-launcher .nowo-chat-badge [aria-hidden]').textContent).toBe('3');
    const otherTab = new BroadcastChannel('nowo-chat:me');
    otherTab.postMessage({ type: 'read', uuid: 'a', messageId: 1 });
    await vi.waitFor(() => expect(q('.nowo-chat-launcher .nowo-chat-badge').hidden).toBe(true));
    dock.destroy();
    otherTab.close();
  });

  it('batches link previews per tick, ten links per request, cached, failures as none', async () => {
    const { dock } = mount([]);
    api.linkPreviews.mockImplementation(async (urls: string[]) => Object.fromEntries(urls.filter((url) => url.endsWith('ok')).map((url) => [url, { title: url, subtitle: '', badge: '' }])));
    const urls = Array.from({ length: 12 }, (_, i) => `/i/${i}${i < 2 ? '/ok' : ''}`);
    const results = await Promise.all(urls.map((url) => dock.linkPreview(url)));
    expect(api.linkPreviews).toHaveBeenCalledTimes(2);
    expect(api.linkPreviews.mock.calls[0]?.[0]).toHaveLength(10);
    expect(results[0]).toEqual({ title: '/i/0/ok', subtitle: '', badge: '' });
    expect(results[5]).toBeNull();
    // Cached: no new request.
    expect(await dock.linkPreview('/i/0/ok')).toEqual({ title: '/i/0/ok', subtitle: '', badge: '' });
    expect(api.linkPreviews).toHaveBeenCalledTimes(2);
    api.linkPreviews.mockRejectedValueOnce(new Error('down'));
    expect(await dock.linkPreview('/other')).toBeNull();
  });

  it('stops the heartbeat and asks for a reload when the server refuses the CSRF token (1.22.1)', async () => {
    const { dock, q } = mount([summary('a')]);
    await dock.start();
    await flush();
    expect(api.presence).toHaveBeenCalledTimes(1);
    vi.advanceTimersByTime(30_000);
    await flush();
    expect(api.presence).toHaveBeenCalledTimes(2);

    apiHooks.onCsrfRejected?.();
    const status = q<HTMLElement>('.nowo-chat-status');
    expect(status.hidden).toBe(false);
    expect(status.textContent).toBe('session_stale');

    // No beat any more: neither the timer nor a tab coming back sends one.
    vi.advanceTimersByTime(120_000);
    document.dispatchEvent(new Event('visibilitychange'));
    await flush();
    expect(api.presence).toHaveBeenCalledTimes(2);

    // The notice stays: no timer hides it and no other status replaces it.
    realtimeHandlers?.onState(false);
    realtimeHandlers?.onState(true);
    vi.advanceTimersByTime(10_000);
    expect(status.hidden).toBe(false);
    expect(status.textContent).toBe('session_stale');
  });

  it('marks online peers from the presence heartbeat', async () => {
    const online = { online: ['peer-a'], statuses: {}, me: null };
    api.presence.mockResolvedValueOnce(online).mockResolvedValueOnce(online).mockRejectedValueOnce(new Error('x'));
    const { dock, q } = mount([summary('a'), summary('p', { kind: 'channel', peerUuid: null })]);
    await dock.start();
    await dock.open(summary('a'));
    await flush();
    expect(q('.nowo-chat-list .nowo-chat-avatar.is-online')).not.toBeNull();
    vi.advanceTimersByTime(30_000);
    await flush();
    document.dispatchEvent(new Event('visibilitychange'));
    await flush();
    Object.defineProperty(document, 'visibilityState', { configurable: true, value: 'hidden' });
    document.dispatchEvent(new Event('visibilitychange'));
    Object.defineProperty(document, 'visibilityState', { configurable: true, value: 'visible' });
  });

  // Many fake-timer ticks: allow for a loaded CI / coverage run.
  it('mirrors other browser tabs and polls when realtime is down', { timeout: 20_000 }, async () => {
    const { dock, q } = mount([summary('a'), summary('b')]);
    await dock.start();
    await dock.open(summary('a'));
    dock.minimise('a', true);
    const sync = (event: unknown) => (dock as unknown as { onSync: (e: unknown) => void }).onSync(event);
    sync({ type: 'messages', uuid: 'a', messages: [message()] });
    sync({ type: 'messages', uuid: 'b', messages: [message({ mine: true })] });
    sync({ type: 'messages', uuid: 'b', messages: [] });
    api.conversations.mockResolvedValueOnce({ conversations: [summary('a'), summary('b'), summary('zz')], unreadTotal: 0 });
    sync({ type: 'messages', uuid: 'zz', messages: [message()] });
    sync({ type: 'read', uuid: 'a', messageId: 5 });
    sync({ type: 'read', uuid: 'nope', messageId: 5 });
    sync({ type: 'state', state: { listOpen: true, tabs: [], drafts: {} } });
    await flush();

    // Window catch-up on poll ticks, list refresh every 4th tick; a changed list entry triggers catch-up.
    await dock.open(summary('a'));
    api.messages.mockResolvedValue({ messages: [], hasMore: false, readUpTo: null, readers: [] });
    for (let i = 0; i < 4; i += 1) {
      await vi.advanceTimersByTimeAsync(4_000);
    }
    api.messages.mockRejectedValueOnce(new Error('x'));
    await vi.advanceTimersByTimeAsync(4_000);
    api.conversations.mockResolvedValueOnce({ conversations: [summary('a', { lastMessageAt: '2026-10-16T00:00:00Z' })], unreadTotal: 0 });
    await vi.advanceTimersByTimeAsync(12_000);
    Object.defineProperty(document, 'visibilityState', { configurable: true, value: 'hidden' });
    await vi.advanceTimersByTimeAsync(30_000);
    Object.defineProperty(document, 'visibilityState', { configurable: true, value: 'visible' });
    realtimeHandlers?.onState(true);
    await vi.advanceTimersByTimeAsync(60_000);
    expect(q('.nowo-chat-dock')).not.toBeNull();

    // Direct: a failing catch-up marks the dock offline; a changed list entry whose catch-up fails is ignored.
    const internals = dock as unknown as { live: boolean; tick: number; poll: (force: boolean) => Promise<void>; refreshList: () => Promise<void>; root: HTMLElement };
    internals.live = false;
    internals.tick = 0;
    api.messages.mockReset();
    api.messages.mockResolvedValue({ messages: [], hasMore: false, readUpTo: null, readers: [] });
    await dock.open(summary('a'));
    await flush();
    api.messages.mockRejectedValue(new Error('x'));
    await internals.poll(false);
    expect(internals.root.classList.contains('is-offline')).toBe(true);
    api.conversations.mockResolvedValueOnce({ conversations: [summary('a', { lastMessageAt: '2026-10-17T00:00:00Z' })], unreadTotal: 0 });
    await internals.refreshList();
    await flush();
    api.messages.mockResolvedValue({ messages: [], hasMore: false, readUpTo: null, readers: [] });
  });

  it('applies messages from the thread to the list, cache and other tabs', async () => {
    const { dock, q } = mount([summary('a')]);
    await dock.start();
    dock.messagesChanged('zz', [], false, []);
    dock.messagesChanged('a', [message({ html: '<p>cache</p>' })], false, []);
    expect(q('.nowo-chat-list').textContent).toContain('cache');
    dock.messagesChanged('a', [message({ html: '', deleted: true, moderated: true })], false, []);
    expect(q('.nowo-chat-list').textContent).toContain('Removed by a moderator');
    dock.messagesChanged('a', [message({ html: '', deleted: true })], false, []);
    expect(q('.nowo-chat-list').textContent).toContain('Deleted');
    expect(q('.nowo-chat-list').textContent).not.toContain('Removed by a moderator');
    await dock.open(summary('a'));
    dock.minimise('a', true);
    dock.messagesChanged('a', [message()], false, [message(), message({ mine: true })]);
    expect(q('.nowo-chat-launcher .nowo-chat-badge [aria-hidden]').textContent).toBe('1');
    dock.read('a', 10);
    dock.read('nope', 10);
    api.markRead.mockRejectedValueOnce(new Error('x'));
    dock.read('a', 11);
    await flush();
    dock.conversationChanged(summary('a', { title: 'Renamed' }));
    expect(q('.nowo-chat-list').textContent).toContain('Renamed');
  });

  it('replaces a support draft window with the ticket it continues', async () => {
    const { dock, all } = mount([]);
    await dock.start();
    await dock.open(summary('draft', { kind: 'support' }));
    dock.replaceWith('draft', summary('ticket', { kind: 'support' }));
    await flush();
    const uuids = () => all('.nowo-chat-window').filter((element) => !element.hidden).map((element) => element.dataset.uuid);
    expect(uuids()).toEqual(['ticket']);
  });

  it('after continuing a ticket, drops the cached threads, reloads an open ticket window and the draft row', async () => {
    const stale = message({ html: '<p>stale</p>' });
    const moved = message({ html: '<p>moved draft text</p>' });
    const { dock, all, q } = mount([summary('draft', { kind: 'support', title: 'Draft row' }), summary('ticket', { kind: 'support' })]);
    await dock.start();
    api.messages.mockResolvedValue({ messages: [stale], hasMore: false, readUpTo: null, readers: [] });
    await dock.open(summary('ticket', { kind: 'support' }));
    await dock.open(summary('draft', { kind: 'support' }));
    await flush();
    dock.messagesChanged('draft', [moved], false, []);
    api.messages.mockClear();
    api.messages.mockResolvedValue({ messages: [stale, moved], hasMore: false, readUpTo: null, readers: [] });
    api.conversations.mockResolvedValue({ conversations: [summary('ticket', { kind: 'support' })], unreadTotal: 0 });
    dock.replaceWith('draft', summary('ticket', { kind: 'support' }));
    await flush();
    // A full page, not a catch-up after the cached newest message.
    expect(api.messages).toHaveBeenCalledWith('ticket');
    expect(q('.nowo-chat-window[data-uuid="ticket"] .nowo-chat-thread').textContent).toContain('moved draft text');
    expect(all('.nowo-chat-window').filter((element) => !element.hidden).map((element) => element.dataset.uuid)).toEqual(['ticket']);
    expect(q('.nowo-chat-list').textContent).not.toContain('Draft row');
  });

  it('replaces the phone thread with another ticket', async () => {
    vi.stubGlobal('matchMedia', () => ({ matches: true, addEventListener: () => undefined }));
    const { dock, root } = mount([]);
    await dock.start();
    await dock.open(summary('draft', { kind: 'support' }));
    dock.replaceWith('draft', summary('older', { kind: 'support' }));
    await flush();
    expect(root.classList.contains('has-mobile-thread')).toBe(true);
  });

  it('opens the conversation of a push notification (?chat=)', async () => {
    window.history.replaceState(null, '', '/dashboard?chat=11111111-1111-1111-1111-111111111111&x=1');
    const { dock, all } = mount([summary('11111111-1111-1111-1111-111111111111')]);
    await dock.start();
    await flush();
    expect(window.location.search).toBe('?x=1');
    expect(all('.nowo-chat-window')).toHaveLength(1);

    window.history.replaceState(null, '', '/dashboard?chat=22222222-2222-2222-2222-222222222222');
    window.localStorage.clear();
    api.conversation.mockResolvedValueOnce(summary('22222222-2222-2222-2222-222222222222'));
    const second = mount([]);
    await second.dock.start();
    await flush();
    expect(second.all('.nowo-chat-window').length).toBeGreaterThan(0);

    window.history.replaceState(null, '', '/dashboard?chat=33333333-3333-3333-3333-333333333333');
    api.conversation.mockRejectedValueOnce(new Error('denied'));
    await mount([]).dock.start();
    await flush();
    window.history.replaceState(null, '', '/dashboard?chat=not-a-uuid');
    await mount([]).dock.start();
    expect(window.location.search).toBe('?chat=not-a-uuid');
  });

  it('1.33: a copied message link (?chat=…&message=…) opens the conversation on that message', async () => {
    Element.prototype.scrollIntoView = vi.fn();
    const conv = '11111111-1111-1111-1111-111111111111';
    const target = message({ uuid: '22222222-2222-2222-2222-222222222222' });
    api.messages.mockResolvedValue({ messages: [target], hasMore: false, readUpTo: null, readers: [] });
    window.history.replaceState(null, '', `/dashboard?chat=${conv}&message=${target.uuid}`);
    const first = mount([summary(conv)]);
    await first.dock.start();
    await vi.waitFor(() => expect(first.q(`[data-id="${target.id}"]`)?.classList.contains('is-highlighted')).toBe(true));
    expect(window.location.search).toBe('');
    first.dock.destroy();
    document.body.replaceChildren();

    // The window is open already (restored tab): the jump goes to it at once.
    window.history.replaceState(null, '', `/dashboard?chat=${conv}&message=${target.uuid}`);
    const second = mount([summary(conv)]);
    await second.dock.start();
    await vi.waitFor(() => expect(second.q(`[data-id="${target.id}"]`)?.classList.contains('is-highlighted')).toBe(true));
  });

  it('1.33: loads UiKit\'s context-menu runtime when web_ui.message_context_menu is true', async () => {
    const { dock } = mount([], { contextMenuRuntime: '/bundles/nowouikit/js/nowo-ui-context-menu.js' });
    await dock.start();
    expect(document.head.querySelector('script[data-nowo-chat-context-menu-runtime]')?.getAttribute('src')).toBe('/bundles/nowouikit/js/nowo-ui-context-menu.js');
    document.head.querySelector('script[data-nowo-chat-context-menu-runtime]')?.remove();
  });

  it('stays above the Symfony toolbar at its real height (collapsed, one row, two rows, gone)', async () => {
    const { dock, root } = mount([]);
    await dock.start();
    const offset = (): string => root.style.getPropertyValue('--nowo-chat-toolbar-offset');
    expect(offset()).toBe('0px');

    // The web debug toolbar arrives after the page (AJAX), collapsed.
    const toolbar = document.createElement('div');
    toolbar.className = 'sf-toolbar';
    const mini = document.createElement('div');
    mini.className = 'sf-minitoolbar';
    const bar = document.createElement('div');
    bar.className = 'sf-toolbarreset';
    toolbar.append(mini, bar);
    const rect = (top: number, height: number) => ({ top, height, width: height > 0 ? 40 : 0, bottom: top + height, left: 0, right: 40, x: 0, y: top, toJSON: () => ({}) });
    let miniRect = rect(window.innerHeight - 36, 36);
    let barRect = rect(0, 0);
    mini.getBoundingClientRect = () => miniRect as DOMRect;
    bar.getBoundingClientRect = () => barRect as DOMRect;
    document.body.append(toolbar);
    await flush();
    expect(offset()).toBe('36px');

    // Opened on one row, then wrapped on two rows (narrow window).
    miniRect = rect(0, 0);
    barRect = rect(window.innerHeight - 36, 36);
    bar.setAttribute('style', 'display: block');
    await flush();
    expect(offset()).toBe('36px');
    barRect = rect(window.innerHeight - 72, 72);
    window.dispatchEvent(new Event('resize'));
    expect(offset()).toBe('72px');

    // A static application footer scrolled into view (marked data-nowo-chat-avoid): the dock rests just above it.
    toolbar.remove();
    await flush();
    const footer = document.createElement('footer');
    footer.setAttribute('data-nowo-chat-avoid', '');
    let footerRect = rect(window.innerHeight + 200, 48);
    footer.getBoundingClientRect = () => footerRect as DOMRect;
    document.body.append(footer);
    await flush();
    expect(offset(), 'footer below the fold: flush with the bottom').toBe('0px');
    footerRect = rect(window.innerHeight - 30, 48);
    window.dispatchEvent(new Event('scroll'));
    vi.advanceTimersByTime(20);
    expect(offset(), 'partly scrolled into view').toBe('30px');
    footer.remove();
    document.body.append(toolbar);
    await flush();

    // Closed for good.
    toolbar.remove();
    await flush();
    expect(offset()).toBe('0px');
    dock.destroy();
    document.body.append(toolbar);
    await flush();
    expect(offset(), 'observers stop with the dock').toBe('0px');
  });

  it('lifts off a static footer scrolled inside an inner scroller, not the document (1.27.1)', async () => {
    // The host (Symfony Beacon) scrolls its main column under a fixed header: the scroll events are fired on that
    // element and never bubble, so only a capturing listener on `window` sees them.
    const scroller = document.createElement('div');
    scroller.className = 'app-main';
    const page = document.createElement('div');
    const footer = document.createElement('footer');
    footer.setAttribute('data-nowo-chat-avoid', '');
    scroller.append(page, footer);
    document.body.append(scroller);
    const { dock, root } = mount([]);
    await dock.start();
    const offset = (): string => root.style.getPropertyValue('--nowo-chat-toolbar-offset');
    const rect = (top: number, height: number) => ({ top, height, width: 600, bottom: top + height, left: 0, right: 600, x: 0, y: top, toJSON: () => ({}) });
    // The footer sits below the fold while the column is at the top.
    let footerRect = rect(window.innerHeight + 120, 64);
    footer.getBoundingClientRect = () => footerRect as DOMRect;
    await flush();
    expect(offset(), 'footer out of view: the dock is flush with the bottom edge').toBe('0px');

    // The column scrolls (not the document): the footer comes in by 40px of its 64.
    footerRect = rect(window.innerHeight - 40, 64);
    scroller.dispatchEvent(new Event('scroll', { bubbles: false }));
    vi.advanceTimersByTime(20);
    expect(offset(), 'the dock lifts by the footer height that is visible').toBe('40px');

    // Fully in view: the dock rests on the whole footer, never covering it.
    footerRect = rect(window.innerHeight - 64, 64);
    scroller.dispatchEvent(new Event('scroll', { bubbles: false }));
    vi.advanceTimersByTime(20);
    expect(offset()).toBe('64px');

    // Scrolled back out.
    footerRect = rect(window.innerHeight + 10, 64);
    scroller.dispatchEvent(new Event('scroll', { bubbles: false }));
    vi.advanceTimersByTime(20);
    expect(offset()).toBe('0px');
    dock.destroy();
    scroller.remove();
  });

  it('keeps the dock lift over an avoided footer out of the reserve, so a footer in the scroller does not loop', async () => {
    const reserve = (): string => document.documentElement.style.getPropertyValue('--nowo-chat-dock-reserve');
    const scroller = document.createElement('div');
    const footer = document.createElement('footer');
    footer.setAttribute('data-nowo-chat-avoid', '');
    scroller.append(footer);
    document.body.append(scroller);
    const { dock, root, q } = mount([summary('a')]);
    await dock.start();
    const rect = (top: number, height: number) => ({ top, height, width: 600, bottom: top + height, left: 0, right: 600, x: 0, y: top, toJSON: () => ({}) });
    const innerHeight = window.innerHeight;
    // The folded dock is 60px tall and rests on the bottom edge.
    const panel = q('.nowo-chat-panel');
    const panelRect = vi.spyOn(panel, 'getBoundingClientRect').mockReturnValue(rect(innerHeight - 60, 60) as DOMRect);
    footer.getBoundingClientRect = () => rect(innerHeight + 100, 48) as DOMRect;
    window.dispatchEvent(new Event('resize'));
    expect(reserve()).toBe('68px');

    // The footer comes into view: the dock rises by 48px (its top moves with it), but the reserve stays 60 + gap.
    footer.getBoundingClientRect = () => rect(innerHeight - 48, 48) as DOMRect;
    panelRect.mockReturnValue(rect(innerHeight - 48 - 60, 60) as DOMRect);
    scroller.dispatchEvent(new Event('scroll', { bubbles: false }));
    vi.advanceTimersByTime(20);
    expect(root.style.getPropertyValue('--nowo-chat-toolbar-offset')).toBe('48px');
    expect(reserve(), 'the lift is not part of the reserve').toBe('68px');
    dock.destroy();
    scroller.remove();
  });

  it('ignores scrolls of elements that hold no avoided bar (a sidebar), and still follows the ones that do', async () => {
    const sidebar = document.createElement('aside');
    const scroller = document.createElement('div');
    const footer = document.createElement('footer');
    footer.setAttribute('data-nowo-chat-avoid', '');
    scroller.append(footer);
    document.body.append(sidebar, scroller);
    const { dock, root } = mount([]);
    await dock.start();
    const offset = (): string => root.style.getPropertyValue('--nowo-chat-toolbar-offset');
    const rect = (top: number, height: number) => ({ top, height, width: 600, bottom: top + height, left: 0, right: 600, x: 0, y: top, toJSON: () => ({}) });
    const measured = vi.fn((top: number) => rect(top, 40) as DOMRect);
    let top = window.innerHeight + 50;
    footer.getBoundingClientRect = () => measured(top);
    await flush();
    measured.mockClear();
    top = window.innerHeight - 40;
    sidebar.dispatchEvent(new Event('scroll', { bubbles: false }));
    vi.advanceTimersByTime(50);
    expect(measured, 'the sidebar scroll did not measure').not.toHaveBeenCalled();
    expect(offset()).toBe('0px');
    scroller.dispatchEvent(new Event('scroll', { bubbles: false }));
    vi.advanceTimersByTime(50);
    expect(offset()).toBe('40px');
    dock.destroy();
    scroller.remove();
    sidebar.remove();
  });

  it('re-measures when an avoided bar moves without a scroll or resize, and disconnects its observers on destroy', async () => {
    const resizeCallbacks: Array<() => void> = [];
    const disconnected = { resize: 0, intersection: 0 };
    const observed: Element[] = [];
    class FakeResizeObserver {
      constructor(callback: () => void) {
        resizeCallbacks.push(callback);
      }
      observe(element: Element): void {
        observed.push(element);
      }
      unobserve(): void {}
      disconnect(): void {
        disconnected.resize += 1;
      }
    }
    const intersectionCallbacks: Array<() => void> = [];
    class FakeIntersectionObserver {
      constructor(callback: () => void) {
        intersectionCallbacks.push(callback);
      }
      observe(): void {}
      unobserve(): void {}
      disconnect(): void {
        disconnected.intersection += 1;
      }
    }
    vi.stubGlobal('ResizeObserver', FakeResizeObserver);
    vi.stubGlobal('IntersectionObserver', FakeIntersectionObserver);
    try {
      const footer = document.createElement('footer');
      footer.setAttribute('data-nowo-chat-avoid', '');
      document.body.append(footer);
      const rect = (top: number, height: number) => ({ top, height, width: 600, bottom: top + height, left: 0, right: 600, x: 0, y: top, toJSON: () => ({}) });
      let top = window.innerHeight + 200;
      footer.getBoundingClientRect = () => rect(top, 48) as DOMRect;
      const { dock, root } = mount([]);
      await dock.start();
      const offset = (): string => root.style.getPropertyValue('--nowo-chat-toolbar-offset');
      expect(offset()).toBe('0px');
      expect(observed, 'the bar itself is watched').toContain(footer);

      // Content above grows: the footer slides into view with no scroll and no resize.
      top = window.innerHeight - 48;
      resizeCallbacks[resizeCallbacks.length - 1]?.();
      vi.advanceTimersByTime(20);
      expect(offset(), 'ResizeObserver').toBe('48px');

      // Then it slides out again (visibility change).
      top = window.innerHeight + 200;
      intersectionCallbacks[intersectionCallbacks.length - 1]?.();
      vi.advanceTimersByTime(20);
      expect(offset(), 'IntersectionObserver').toBe('0px');

      const before = { ...disconnected };
      dock.destroy();
      expect(disconnected.resize).toBeGreaterThan(before.resize);
      expect(disconnected.intersection).toBeGreaterThan(before.intersection);
      footer.remove();
    } finally {
      vi.unstubAllGlobals();
    }
  });

  it('reserves the folded dock space for the host while it is shown (1.23, MUX-02)', async () => {
    const reserve = () => document.documentElement.style.getPropertyValue('--nowo-chat-dock-reserve');
    const shown = () => document.body.classList.contains('nowo-chat-dock-shown');
    const { dock, root, q } = mount([summary('a')]);
    await dock.start();
    // Not measurable yet (jsdom has no layout): the desktop fallback, 53px tab + 8px gap.
    expect(shown()).toBe(true);
    expect(reserve()).toBe('61px');
    // Measured from the folded panel: viewport bottom minus its top, plus the gap.
    const panel = q('.nowo-chat-panel');
    const height = window.innerHeight;
    Object.defineProperty(window, 'innerHeight', { configurable: true, value: 800 });
    const rect = vi.spyOn(panel, 'getBoundingClientRect').mockReturnValue({ top: 740, bottom: 800, height: 60, left: 0, right: 0, width: 312, x: 0, y: 740, toJSON: () => ({}) } as DOMRect);
    window.dispatchEvent(new Event('resize'));
    expect(reserve()).toBe('68px');
    // The open list keeps the folded value (no page jump).
    rect.mockReturnValue({ top: 200, bottom: 800, height: 600, left: 0, right: 0, width: 312, x: 0, y: 200, toJSON: () => ({}) } as DOMRect);
    q<HTMLButtonElement>('.nowo-chat-launcher').click();
    window.dispatchEvent(new Event('resize'));
    expect(reserve()).toBe('68px');
    // Tucked: nothing covers the bottom any more.
    dock.setTucked(true);
    expect(shown()).toBe(false);
    expect(reserve()).toBe('');
    dock.setTucked(false);
    expect(shown()).toBe(true);
    // Unmounted: the marks go.
    dock.destroy();
    expect(shown()).toBe(false);
    expect(reserve()).toBe('');
    // A late closing-effect callback after destroy() leaves the page alone.
    (dock as unknown as { syncReserve(): void }).syncReserve();
    expect(shown()).toBe(false);
    expect(root.isConnected).toBe(true);
    Object.defineProperty(window, 'innerHeight', { configurable: true, value: height });
  });

  it('phones: the open sheet rises above the host, the reserve falls back to the round launcher, a dropped connection marks the root (1.23)', async () => {
    vi.stubGlobal('matchMedia', () => ({ matches: true, addEventListener: () => undefined }));
    const { dock, root, q, all } = mount([summary('a')]);
    await dock.start();
    expect(document.documentElement.style.getPropertyValue('--nowo-chat-dock-reserve')).toBe('68px');
    expect(root.classList.contains('is-sheet-open')).toBe(false);
    const launcher = q<HTMLButtonElement>('.nowo-chat-launcher');
    launcher.click();
    expect(root.classList.contains('is-sheet-open')).toBe(true);
    // The sheet's own close button folds it and gives the focus back to the launcher.
    q<HTMLButtonElement>('.nowo-chat-panel__close').click();
    expect(root.classList.contains('is-sheet-open')).toBe(false);
    expect(document.activeElement).toBe(launcher);
    launcher.click();
    all('.nowo-chat-list .nowo-chat-row')[0]?.click();
    await flush();
    q<HTMLButtonElement>('.nowo-chat-panel__close').click();
    // A conversation alone keeps the sheet up.
    expect(root.classList.contains('has-mobile-thread')).toBe(true);
    expect(root.classList.contains('is-sheet-open')).toBe(true);
    dock.minimise('a', true);
    expect(root.classList.contains('is-sheet-open')).toBe(false);

    const rt = realtimeHandlers as NonNullable<typeof realtimeHandlers>;
    rt.onState(false);
    expect(root.classList.contains('is-reconnecting'), 'never connected: no reconnecting mark').toBe(false);
    rt.onState(true);
    rt.onState(false);
    expect(root.classList.contains('is-reconnecting')).toBe(true);
    expect(q<HTMLElement>('.nowo-chat-status').hidden).toBe(false);
    rt.onState(true);
    expect(root.classList.contains('is-reconnecting')).toBe(false);
  });

  it('switches to the full-screen sheet on phones', async () => {
    let listener: (() => void) | null = null;
    let matches = true;
    vi.stubGlobal('matchMedia', () => ({ get matches() { return matches; }, addEventListener: (_: string, cb: () => void) => (listener = cb) }));
    const { dock, root, q, all } = mount([summary('a')]);
    await dock.start();
    expect(dock.isMobile()).toBe(true);
    expect(root.classList.contains('is-mobile')).toBe(true);
    q('.nowo-chat-launcher').click();
    all('.nowo-chat-list .nowo-chat-row')[0]?.click();
    await flush();
    expect(root.classList.contains('has-mobile-thread')).toBe(true);
    dock.minimise('a', false);
    dock.minimise('a', true);
    expect(root.classList.contains('has-mobile-thread')).toBe(false);
    await dock.open(summary('a'), false);
    dock.close('a');
    expect(all('.nowo-chat-window')).toHaveLength(0);
    q('.nowo-chat-panel__close').click();
    matches = false;
    (listener as unknown as () => void)();
    expect(root.classList.contains('is-mobile')).toBe(false);
  });
  it('keyboard: Alt+arrows between windows, "/" to search, Esc closes the +N list; focus after closing', async () => {
    const { dock, q, all, root } = mount([summary('a'), summary('b')]);
    await dock.start();
    await dock.open(summary('a'));
    await dock.open(summary('b'));
    const windows = all('.nowo-chat-window');
    const focusedUuid = (): string | null | undefined => document.activeElement?.parentElement?.parentElement?.getAttribute('data-uuid');
    windows[0]?.querySelector<HTMLButtonElement>('.nowo-chat-window__identity')?.focus();
    const first = focusedUuid();
    root.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowUp', altKey: true, bubbles: true }));
    expect(focusedUuid()).not.toBe(first);
    root.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowDown', altKey: true, bubbles: true }));
    root.dispatchEvent(new KeyboardEvent('keydown', { key: 'x', bubbles: true }));

    // "/" from the panel (not a text field) opens the list and focuses search.
    q('.nowo-chat-launcher').focus();
    q('.nowo-chat-launcher').dispatchEvent(new KeyboardEvent('keydown', { key: '/', bubbles: true }));
    expect(document.activeElement).toBe(q('.nowo-chat-panel__list .nowo-chat-search'));
    q('.nowo-chat-panel__list .nowo-chat-search').dispatchEvent(new KeyboardEvent('keydown', { key: '/', bubbles: true }));

    // Closing the focused window moves focus to the next one, then to the launcher.
    q<HTMLButtonElement>('[data-uuid="b"] .nowo-chat-window__identity').focus();
    dock.close('b');
    expect(focusedUuid()).toBe('a');
    dock.close('a');
    expect(document.activeElement).toBe(q('.nowo-chat-launcher'));
    const empty = mount([]);
    await empty.dock.start();
    empty.root.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowUp', altKey: true, bubbles: true }));

    // +N list: Esc closes it and returns focus.
    Object.defineProperty(window, 'innerWidth', { configurable: true, value: 700 });
    await dock.open(summary('a'));
    await dock.open(summary('b'));
    q('.nowo-chat-overflow__btn').click();
    q('.nowo-chat-overflow__item').focus();
    q('.nowo-chat-overflow').dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    expect(q<HTMLElement>('.nowo-chat-overflow__menu').hidden).toBe(true);
    q('.nowo-chat-overflow').dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
  });

  it('loads the list once on start: the first realtime connection is no reconnection and re-arms the slow poll', async () => {
    const { dock } = mount([summary('a')]);
    await dock.start();
    expect(api.conversations).toHaveBeenCalledTimes(1);

    realtimeHandlers?.onState(true);
    await flush();
    expect(api.conversations).toHaveBeenCalledTimes(1);
    // The pollMs tick scheduled before the connection is replaced by the live cadence (60 s).
    vi.advanceTimersByTime(4_000);
    await flush();
    expect(api.conversations).toHaveBeenCalledTimes(1);
    vi.advanceTimersByTime(56_000);
    await flush();
    expect(api.conversations).toHaveBeenCalledTimes(2);

    // A drop goes back to pollMs; a real reconnection catches up at once.
    realtimeHandlers?.onState(false);
    realtimeHandlers?.onState(true);
    await flush();
    expect(api.conversations).toHaveBeenCalledTimes(3);
    dock.destroy();
  });

  it('forgets chat storage on logout, shows connection status, recent people, leader and destroy', async () => {
    window.localStorage.setItem('nowo-chat-drafts:me', '{"a":"x"}');
    vi.stubGlobal('navigator', { ...navigator, locks: { request: (_: string, cb: () => Promise<void>) => cb() } });
    const viewport = new EventTarget() as EventTarget & { height: number };
    viewport.height = 500;
    Object.defineProperty(window, 'visualViewport', { configurable: true, value: viewport });
    const { dock, q, root } = mount([summary('a', { lastMessageAt: '2026-10-15T09:00:00Z' }), summary('b', { lastMessageAt: '2026-10-15T10:00:00Z' })]);
    await dock.start();
    viewport.dispatchEvent(new Event('resize'));
    expect(root.style.getPropertyValue('--nowo-chat-vvh')).toBe('500px');
    const link = document.createElement('a');
    link.href = '/logout';
    document.body.append(link);
    link.click();
    expect(window.localStorage.getItem('nowo-chat-drafts:me')).toBeNull();
    window.localStorage.setItem('nowo-chat-drafts:me', '{}');
    const form = document.createElement('form');
    form.action = '/logout';
    document.body.append(form);
    form.dispatchEvent(new Event('submit', { bubbles: true }));
    expect(window.localStorage.getItem('nowo-chat-drafts:me')).toBeNull();
    const other = document.createElement('form');
    other.action = '/search';
    document.body.append(other);
    other.dispatchEvent(new Event('submit', { bubbles: true }));

    realtimeHandlers?.onState(true);
    realtimeHandlers?.onState(false);
    expect(q('.nowo-chat-status').textContent).toBe('reconnecting');
    realtimeHandlers?.onState(true);
    expect(q('.nowo-chat-status').textContent).toBe('reconnected');
    vi.advanceTimersByTime(2_600);
    expect(q<HTMLElement>('.nowo-chat-status').hidden).toBe(true);

    q('.nowo-chat-panel__compose').click();
    await flush();
    expect(q('.nowo-chat-picker__results').textContent).toContain('T b');
    [...root.querySelectorAll<HTMLElement>('.nowo-chat-picker .nowo-chat-row')].find((row) => row.textContent?.includes('T a'))?.click();
    await flush();

    dock.destroy();
    expect(root.querySelector('.nowo-chat-dock')).toBeNull();
    Object.defineProperty(window, 'visualViewport', { configurable: true, value: undefined });

    // A follower tab (lock held elsewhere) skips the heartbeat while hidden.
    vi.stubGlobal('navigator', { ...navigator, locks: { request: () => new Promise(() => undefined) } });
    api.presence.mockClear();
    Object.defineProperty(document, 'visibilityState', { configurable: true, value: 'hidden' });
    const follower = mount([]);
    await follower.dock.start();
    expect(api.presence).not.toHaveBeenCalled();
    Object.defineProperty(document, 'visibilityState', { configurable: true, value: 'visible' });
    follower.dock.destroy();
  });

  it('handles the edge cases: list already open, viewport without height, undated rows, contacts without e-mail, sync into an open window', async () => {
    const viewport = new EventTarget();
    Object.defineProperty(window, 'visualViewport', { configurable: true, value: viewport });
    api.contacts.mockResolvedValue([{ uuid: 'u9', name: 'Nadia', email: null, initials: 'NA', source: 'search', via: '' }]);
    const { dock, q, all, root } = mount([
      summary('c1', { kind: 'channel', lastMessageAt: null }),
      summary('a', { lastMessageAt: '2026-10-15T09:00:00Z' }),
      summary('c2', { kind: 'channel', lastMessageAt: null }),
      summary('r1', { lastMessageAt: null }),
      summary('b', { lastMessageAt: '2026-10-15T10:00:00Z' }),
      summary('r2', { lastMessageAt: null }),
    ]);
    await dock.start();

    // A viewport that reports no height falls back to the window height.
    viewport.dispatchEvent(new Event('resize'));
    expect(root.style.getPropertyValue('--nowo-chat-vvh')).toBe(`${window.innerHeight}px`);
    Object.defineProperty(window, 'visualViewport', { configurable: true, value: undefined });

    // Undated rows sort after the dated ones.
    const titles = all('.nowo-chat-list .nowo-chat-row .nowo-chat-row__title').map((title) => title.textContent);
    expect(titles.slice(0, 2)).toEqual(['T b', 'T a']);
    expect(titles).toHaveLength(6);

    // "/" while the list is already open only focuses the search.
    q('.nowo-chat-launcher').click();
    q('.nowo-chat-launcher').focus();
    q('.nowo-chat-launcher').dispatchEvent(new KeyboardEvent('keydown', { key: '/', bubbles: true }));
    expect(q('.nowo-chat-panel').classList.contains('is-open')).toBe(true);
    expect(document.activeElement).toBe(q('.nowo-chat-panel__list .nowo-chat-search'));

    // Recent people (undated ones last) and a contact with neither e-mail nor "via".
    q('.nowo-chat-panel__compose').click();
    await flush();
    const results = q('.nowo-chat-picker__results').textContent ?? '';
    expect(results.indexOf('T b')).toBeLessThan(results.indexOf('T r1'));
    expect(results).toContain('Nadia');

    // Messages from another tab for a window that is open (not minimised) add no unread count.
    await dock.open(summary('a', { lastMessageAt: '2026-10-15T09:00:00Z' }));
    (dock as unknown as { onSync: (e: unknown) => void }).onSync({ type: 'messages', uuid: 'a', messages: [message()] });
    expect(q('.nowo-chat-launcher .nowo-chat-badge').hidden).toBe(true);
  });

  describe('chat status and preferences (1.10)', () => {
    const own = (over: Partial<OwnStatus> = {}): OwnStatus => ({ status: 'available', text: null, emoji: null, expiresAt: null, ...over });
    const withStatus = (over: Partial<ChatConfig> = {}): Partial<ChatConfig> => ({
      status: own(),
      me: { name: 'Me', initials: 'ME' },
      autoAwayMinutes: 10,
      endpoints: { page: '/chat/__uuid__', status: '/status', settings: '/settings' } as ChatConfig['endpoints'],
      ...over,
    });

    it('offers no status menu without the 1.10 configuration or template', () => {
      const { q } = mount([summary('a')]);
      expect(q<HTMLButtonElement>('[data-part="me"]').hidden).toBe(true);
      const root = templatesRoot();
      root.querySelector('template[data-nowo-chat-template="status-menu"]')?.remove();
      document.body.append(root);
      const dock = new ChatDock(root, config(withStatus()));
      mounted.push(dock);
      expect(root.querySelector<HTMLButtonElement>('[data-part="me"]')?.hidden).toBe(true);
      dock.openStatusMenu();
      expect(dock.isDoNotDisturb()).toBe(false);
    });

    it('sets the own status from the dock and the chat page button; other tabs and expiry follow', async () => {
      api.setStatus.mockResolvedValueOnce(own({ status: 'busy', text: 'Lunch', emoji: '🍝' }));
      const { dock, q, all } = mount([summary('a')], withStatus());
      await dock.start();
      const trigger = q<HTMLButtonElement>('[data-part="me"]');
      expect(trigger.hidden).toBe(false);
      expect(q('[data-part="me-avatar"]').textContent).toBe('ME');

      // A status button elsewhere on the page opens the menu, bringing a tucked dock back.
      dock.setTucked(true);
      const pageButton = document.createElement('button');
      pageButton.dataset.nowoChatStatusOpen = '';
      document.body.append(pageButton);
      pageButton.click();
      expect(q('.nowo-chat-status-menu').hidden).toBe(false);
      q<HTMLInputElement>('[data-part="status-text"]').value = 'Lunch';
      q<HTMLInputElement>('[data-part="status-emoji"]').value = '🍝';
      all('[data-status]').find((option) => option.dataset.status === 'busy')?.click();
      await flush();
      expect(api.setStatus).toHaveBeenCalledWith({ status: 'busy', text: 'Lunch', emoji: '🍝', clearAfter: 'never' });
      expect(trigger.dataset.status).toBe('busy');

      // Another tab picked "do not disturb"; the heartbeat says it expired.
      realtimeHandlers?.onEvent({ type: 'my_status', status: own({ status: 'dnd' }) });
      expect(dock.isDoNotDisturb()).toBe(true);
      api.presence.mockResolvedValueOnce({ online: [], statuses: {}, me: own() });
      vi.advanceTimersByTime(30_000);
      await flush();
      expect(dock.isDoNotDisturb()).toBe(false);
      pageButton.remove();
    });

    it('shows what contacts picked: list rows, window header, realtime changes and reciprocal presence', async () => {
      api.presence.mockResolvedValue({ online: ['peer-a'], statuses: { 'peer-a': { status: 'busy', text: 'Focus', emoji: '🎧' } }, me: null });
      const { dock, q } = mount([summary('a'), summary('b'), summary('c', { kind: 'channel', peerUuid: null })], withStatus());
      await dock.start();
      await flush();
      const row = q<HTMLElement>('.nowo-chat-list [data-peer-status="busy"]');
      expect(row.querySelector('.nowo-chat-row__status')?.textContent).toBe('🎧 Focus');
      expect(row.querySelector('.nowo-chat-avatar.is-status-busy')).not.toBeNull();
      await dock.open(summary('a', { peerOnline: true, peerStatus: 'busy', peerStatusText: 'Focus', peerStatusEmoji: '🎧' }));
      expect(q('.nowo-chat-window').dataset.peerStatus).toBe('busy');

      // Live: b goes away; an event about someone else changes nothing.
      realtimeHandlers?.onEvent({ type: 'status', userUuid: 'peer-b', status: 'away', text: null, emoji: null });
      expect(q('.nowo-chat-list [data-peer-status="away"]')).not.toBeNull();
      realtimeHandlers?.onEvent({ type: 'status', userUuid: 'peer-b', status: 'away', text: null, emoji: null });
      realtimeHandlers?.onEvent({ type: 'status', userUuid: 'nobody', status: 'dnd', text: null, emoji: null });
      // Only an emoji: the row says what it is (1.10.1).
      realtimeHandlers?.onEvent({ type: 'status', userUuid: 'peer-b', status: 'away', text: null, emoji: '🌴' });
      expect(q('.nowo-chat-list [data-peer-status="away"] .nowo-chat-row__status')?.getAttribute('aria-label')).not.toBeNull();

      // Someone who hides their own presence sees no dots, only the text.
      const hidden = mount([summary('h')], withStatus({ prefs: { sound: 'pop', buzz: true, presence: false } }));
      await hidden.dock.start();
      realtimeHandlers?.onEvent({ type: 'status', userUuid: 'peer-h', status: 'dnd', text: 'Away from keyboard', emoji: null });
      expect(hidden.root.querySelector('[data-peer-status="offline"] .nowo-chat-row__status')?.textContent).toBe('Away from keyboard');
    });

    it('reports idle to the heartbeat after the auto-away delay', async () => {
      const { dock } = mount([summary('a')], withStatus({ autoAwayMinutes: 1 }));
      await dock.start();
      expect(api.presence).toHaveBeenLastCalledWith(true, false);
      vi.advanceTimersByTime(90_000);
      expect(api.presence).toHaveBeenLastCalledWith(true, true);
      document.dispatchEvent(new KeyboardEvent('keydown'));
      vi.advanceTimersByTime(30_000);
      expect(api.presence).toHaveBeenLastCalledWith(true, false);
    });

    it('follows the sound, buzz and opening preferences, and stays quiet in do not disturb', async () => {
      const prefs = { sound: 'pop' as const, buzz: true, presence: true, sounds: { message: 'chime' as const, mention: 'bell' as const, buzz: 'knock' as const, support: 'ding' as const }, volume: 40, openOnMessage: true, buzzOpenWindow: false, backgroundOnly: false };
      const { dock, q } = mount([summary('a'), summary('b'), summary('sup', { kind: 'support' })], withStatus({ prefs }));
      await dock.start();
      vi.spyOn(document, 'hasFocus').mockReturnValue(true);
      const rt = realtimeHandlers as NonNullable<typeof realtimeHandlers>;

      rt.onEvent({ type: 'message', conversationUuid: 'b', message: message() });
      expect(playOnce).toHaveBeenLastCalledWith(expect.stringMatching(/^msg-/), 'chime', 40);
      await flush();
      expect(q('.nowo-chat-window')).not.toBeNull();
      rt.onEvent({ type: 'message', conversationUuid: 'a', message: message({ mentionsMe: true }) });
      expect(playOnce).toHaveBeenLastCalledWith(expect.stringMatching(/^msg-/), 'bell', 40);
      rt.onEvent({ type: 'message', conversationUuid: 'sup', message: message() });
      expect(playOnce).toHaveBeenLastCalledWith(expect.stringMatching(/^msg-/), 'ding', 40);

      // A buzz without "open the window": it rings, the closed window stays closed.
      rt.onEvent({ type: 'message', conversationUuid: 'zz', message: message({ kind: 'buzz', html: '' }) });
      expect(playOnce).toHaveBeenLastCalledWith(expect.stringMatching(/^buzz-/), 'knock', 40);

      // Sounds only in the background (the application's settings form tells the dock).
      document.dispatchEvent(new CustomEvent('nowo-chat:prefs', { detail: { ...prefs, backgroundOnly: true, sendKey: 'ctrl_enter' } }));
      expect(q('.nowo-chat-composer__hint').textContent).not.toBe('');
      playOnce.mockClear();
      rt.onEvent({ type: 'message', conversationUuid: 'zz', message: message({ kind: 'buzz', html: '' }) });
      expect(playOnce).not.toHaveBeenCalled();
      rt.onEvent({ type: 'prefs', prefs: { ...prefs, backgroundOnly: false } });

      // Do not disturb: badge only.
      rt.onEvent({ type: 'my_status', status: own({ status: 'dnd' }) });
      playOnce.mockClear();
      rt.onEvent({ type: 'message', conversationUuid: 'zz', message: message() });
      rt.onEvent({ type: 'message', conversationUuid: 'a', message: message({ kind: 'buzz', html: '' }) });
      expect(playOnce).not.toHaveBeenCalled();
    });

    it('falls back to the single 1.x sound and the stored status without a menu', async () => {
      const { dock } = mount([summary('a')], { status: own({ status: 'dnd', expiresAt: '2000-01-01T00:00:00Z' }) });
      await dock.start();
      expect(dock.isDoNotDisturb()).toBe(false);
      Object.defineProperty(document, 'visibilityState', { configurable: true, value: 'hidden' });
      realtimeHandlers?.onEvent({ type: 'message', conversationUuid: 'a', message: message() });
      expect(playOnce).toHaveBeenLastCalledWith(expect.stringMatching(/^msg-/), 'pop', 100);
      Object.defineProperty(document, 'visibilityState', { configurable: true, value: 'visible' });
    });
  });

  describe('closing conversations and pins (1.10)', () => {
    const endpoints = { page: '/chat/__uuid__', archive: '/c/__uuid__/archive', archiveRead: '/c/archive-read', pins: '/c/__uuid__/pins', pin: '/p' } as ChatConfig['endpoints'];
    const i18nPlus = { ...i18n, archived_one: 'Closed.', unarchived_one: 'Reopened.', archived_many: '%count% closed', undo: 'Undo', archived_empty: 'None closed', close_conversation: 'Close %name%', reopen_conversation: 'Reopen %name%', pinned_line: '%name% pinned a message' };

    it('closes a conversation with Undo, the Delete key, the Closed filter with Reopen, and "close all read"', async () => {
      api.archive.mockResolvedValue(undefined);
      const { dock, q, all } = mount([summary('a'), summary('b')], { endpoints, i18n: i18nPlus });
      await dock.start();
      await dock.open(summary('a'));
      const close = all('.nowo-chat-list [data-part="row-archive"]')[0] as HTMLButtonElement;
      expect(close.getAttribute('aria-label')).toBe('Close T a');
      close.click();
      await flush();
      expect(api.archive).toHaveBeenLastCalledWith('a', true);
      expect(q('.nowo-chat-list').textContent).not.toContain('T a');
      expect(q('.nowo-chat-window[data-uuid="a"]')).toBeNull();
      const toast = q('[data-testid="nowo-chat-toast"]');
      expect(toast.hidden).toBe(false);
      toast.querySelector<HTMLButtonElement>('button')?.click();
      await flush();
      expect(api.archive).toHaveBeenLastCalledWith('a', false);
      expect(q('.nowo-chat-list').textContent).toContain('T a');
      vi.advanceTimersByTime(6_100);
      expect(toast.hidden).toBe(true);

      all('.nowo-chat-list .nowo-chat-row')[1]?.dispatchEvent(new KeyboardEvent('keydown', { key: 'Delete', bubbles: true }));
      all('.nowo-chat-list .nowo-chat-row')[0]?.dispatchEvent(new KeyboardEvent('keydown', { key: 'a', bubbles: true }));
      await flush();
      expect(api.archive).toHaveBeenCalledTimes(3);

      // Closed filter: the closed ones, each with Reopen; an empty answer says so.
      api.conversations.mockResolvedValueOnce({ conversations: [summary('z', { archived: true })], unreadTotal: 0 });
      q<HTMLButtonElement>('[data-filter="archived"]').click();
      await flush();
      const reopen = q<HTMLButtonElement>('.nowo-chat-list [data-part="row-archive"]');
      expect(reopen.getAttribute('aria-label')).toBe('Reopen T z');
      reopen.dispatchEvent(new KeyboardEvent('keydown', { key: 'Delete', bubbles: true }));
      reopen.click();
      await flush();
      expect(api.archive).toHaveBeenLastCalledWith('z', false);
      expect(q('.nowo-chat-list').textContent).toContain('None closed');
      api.conversations.mockRejectedValueOnce(new Error('x')).mockRejectedValueOnce(new Error('x'));
      realtimeHandlers?.onEvent({ type: 'list' });
      await flush();
      q<HTMLButtonElement>('[data-filter="all"]').click();

      api.archiveRead.mockResolvedValueOnce(2).mockRejectedValueOnce(new Error('x'));
      api.conversations.mockResolvedValueOnce({ conversations: [summary('b')], unreadTotal: 0 });
      q<HTMLButtonElement>('[data-part="archive-read"]').click();
      await flush();
      expect(toast.textContent).toContain('2 closed');
      q<HTMLButtonElement>('[data-part="archive-read"]').click();
      await flush();
      api.archive.mockRejectedValueOnce(new Error('x'));
      q<HTMLButtonElement>('.nowo-chat-list [data-part="row-archive"]').click();
      await flush();
    });

    it('drops the row button without the 1.10 endpoint, and serves the chat page buttons', async () => {
      api.archive.mockResolvedValueOnce(undefined).mockRejectedValueOnce(new Error('x'));
      const { dock, q } = mount([summary('a')]);
      await dock.start();
      expect(q('.nowo-chat-list [data-part="row-archive"]')).toBeNull();
      document.body.insertAdjacentHTML('beforeend', '<ul id="page"><li><button data-nowo-chat-archive="a">Close</button></li><li><button data-nowo-chat-unarchive="b">Reopen</button></li></ul>');
      document.querySelector<HTMLButtonElement>('[data-nowo-chat-archive]')?.click();
      await flush();
      expect(api.archive).toHaveBeenLastCalledWith('a', true);
      expect(document.querySelector('[data-nowo-chat-archive]')).toBeNull();
      document.querySelector<HTMLButtonElement>('[data-nowo-chat-unarchive]')?.click();
      await flush();
      expect(api.archive).toHaveBeenLastCalledWith('b', false);
      document.getElementById('page')?.click();
    });

    it('fills the icon slot of the icon-only Close and Reopen buttons of the chat page (2.44)', async () => {
      document.body.insertAdjacentHTML(
        'beforeend',
        '<ul id="icons"><li><button class="nowo-chat-page__row-archive" data-nowo-chat-archive="a" aria-label="Close"><span data-icon="close" data-icon-size="16" aria-hidden="true"></span></button></li>' +
          '<li><button class="nowo-chat-page__row-archive" data-nowo-chat-unarchive="b" aria-label="Reopen"><span data-icon="unarchive" data-icon-size="16" aria-hidden="true"></span></button></li></ul>',
      );
      const { dock } = mount([summary('a')]);
      await dock.start();
      const slots = [...document.querySelectorAll<HTMLElement>('#icons [data-icon]')];
      expect(slots).toHaveLength(2);
      slots.forEach((slot) => expect(slot.querySelector('svg')).not.toBeNull());
      document.getElementById('icons')?.remove();
    });

    it('uses the UX Icons template for an empty page slot and leaves a server-rendered SVG alone (2.44)', async () => {
      document.body.insertAdjacentHTML(
        'beforeend',
        '<ul id="ux"><li><button class="nowo-chat-page__row-archive" data-nowo-chat-archive="a" aria-label="Close"><span id="empty" data-icon="close" data-icon-size="16" aria-hidden="true"></span></button></li>' +
          '<li><button class="nowo-chat-page__row-archive" data-nowo-chat-unarchive="b" aria-label="Reopen"><span id="served" data-icon="unarchive" data-icon-size="16" aria-hidden="true"><svg data-served="1"></svg></span></button></li></ul>',
      );
      api.conversations.mockResolvedValue({ conversations: [summary('a')], unreadTotal: 0 });
      const root = templatesRoot();
      root.querySelectorAll('template[data-nowo-chat-icon="close"]').forEach((template) => template.remove());
      root.insertAdjacentHTML('beforeend', '<template data-nowo-chat-icon="close"><svg data-ux="1"></svg></template>');
      document.body.append(root);
      const dock = new ChatDock(root, config());
      mounted.push(dock);
      await dock.start();
      const filled = document.querySelector('#empty > svg');
      expect(filled?.getAttribute('data-ux')).toBe('1');
      expect(filled?.getAttribute('width')).toBe('16');
      expect(document.querySelectorAll('#served > svg')).toHaveLength(1);
      expect(document.querySelector('#served > svg')?.getAttribute('data-served')).toBe('1');
      document.getElementById('ux')?.remove();
    });

    it('reloads the pinned links of the open window on a links event (1.19)', async () => {
      api.pinnedLinks.mockResolvedValue({ links: [], canManage: true, max: 5 });
      const links = { enabled: true, allowHttp: false, maxPinned: 5, titleMaxLength: 120, urlMaxLength: 2048, providers: [] };
      const { dock, q } = mount([summary('a')], { endpoints: { ...endpoints, pinnedLinks: '/c/__uuid__/pinned-links' }, i18n: i18nPlus, links });
      await dock.start();
      await dock.open(summary('a'));
      await flush();
      expect(q('[data-testid="nowo-chat-links-bar"]').hidden).toBe(false);
      api.pinnedLinks.mockClear();
      realtimeHandlers?.onEvent({ type: 'links', conversationUuid: 'a' });
      realtimeHandlers?.onEvent({ type: 'links', conversationUuid: 'closed' });
      expect(api.pinnedLinks).toHaveBeenCalledTimes(1);
    });

    it('2.7: an attachment event reaches the open window only', async () => {
      const { dock } = mount([summary('a')], { endpoints, i18n: i18nPlus });
      await dock.start();
      await dock.open(summary('a'));
      const window = (dock as unknown as { windows: Map<string, { attachmentState: (uuid: string, state: string) => void }> }).windows.get('a');
      const changed = vi.spyOn(window as { attachmentState: (uuid: string, state: string) => void }, 'attachmentState');
      realtimeHandlers?.onEvent({ type: 'attachment', conversationUuid: 'a', attachmentUuid: 'f1', state: 'clean' });
      realtimeHandlers?.onEvent({ type: 'attachment', conversationUuid: 'closed', attachmentUuid: 'f2', state: 'blocked' });
      expect(changed).toHaveBeenCalledTimes(1);
      expect(changed).toHaveBeenCalledWith('f1', 'clean');
    });

    it('1.35: unread and saved events reach the open window; a window\'s mark unread reloads the list', async () => {
      const { dock } = mount([summary('a')], { endpoints, i18n: i18nPlus });
      await dock.start();
      await dock.open(summary('a'));
      const window = (dock as unknown as { windows: Map<string, { unreadFrom: (id: number | null) => void; savedChanged: (uuid: string, saved: boolean) => void }> }).windows.get('a');
      const unreadFrom = vi.spyOn(window as { unreadFrom: (id: number | null) => void }, 'unreadFrom');
      const savedChanged = vi.spyOn(window as { savedChanged: (uuid: string, saved: boolean) => void }, 'savedChanged');
      realtimeHandlers?.onEvent({ type: 'unread', conversationUuid: 'a', readUpTo: 3 });
      realtimeHandlers?.onEvent({ type: 'unread', conversationUuid: 'closed', readUpTo: 3 });
      realtimeHandlers?.onEvent({ type: 'saved', conversationUuid: 'a', messageUuid: 'm', saved: true });
      realtimeHandlers?.onEvent({ type: 'saved', conversationUuid: 'closed', messageUuid: 'm', saved: true });
      expect(unreadFrom).toHaveBeenCalledWith(3);
      expect(savedChanged).toHaveBeenCalledWith('m', true);
      api.conversations.mockClear();
      dock.unreadChanged();
      await flush();
      expect(api.conversations).toHaveBeenCalled();
    });

    it('1.36: thread replies stay out of the list and the badge; thread events reach the open window', async () => {
      const { dock } = mount([summary('a')], { endpoints, i18n: i18nPlus });
      await dock.start();
      await dock.open(summary('a'));
      const window = (dock as unknown as { windows: Map<string, { merge: (m: unknown[], n: boolean) => void; threadChanged: (r: string, c: number, l: string | null) => void }> }).windows.get('a');
      const merge = vi.spyOn(window as { merge: (m: unknown[], n: boolean) => void }, 'merge');
      const threadChanged = vi.spyOn(window as { threadChanged: (r: string, c: number, l: string | null) => void }, 'threadChanged');
      api.conversations.mockClear();
      const reply = { id: 99, uuid: 'r', authorUuid: 'x', authorName: 'X', authorInitials: 'X', kind: 'text', html: '<p>r</p>', createdAt: '2026-10-15T10:00:00Z', edited: false, deleted: false, moderated: false, threadRootUuid: 'root' };
      realtimeHandlers?.onEvent({ type: 'message', conversationUuid: 'a', message: reply as never });
      realtimeHandlers?.onEvent({ type: 'message', conversationUuid: 'closed', message: reply as never });
      expect(merge).toHaveBeenCalledWith([expect.objectContaining({ uuid: 'r', mine: false })], false);
      expect(api.conversations).not.toHaveBeenCalled();
      realtimeHandlers?.onEvent({ type: 'thread', conversationUuid: 'a', rootUuid: 'root', replyCount: 2, lastReplyAt: null });
      realtimeHandlers?.onEvent({ type: 'thread', conversationUuid: 'closed', rootUuid: 'root', replyCount: 2, lastReplyAt: null });
      expect(threadChanged).toHaveBeenCalledWith('root', 2, null);
    });

    it('reloads the pinned bar on a pins event, never rings for a pinned line, and previews it in the list', async () => {
      api.pins.mockResolvedValue({ pins: [], canPin: true });
      const { dock, q } = mount([summary('a'), summary('b')], { endpoints, i18n: i18nPlus });
      await dock.start();
      await dock.open(summary('a'));
      api.pins.mockClear();
      realtimeHandlers?.onEvent({ type: 'pins', conversationUuid: 'a' });
      realtimeHandlers?.onEvent({ type: 'pins', conversationUuid: 'closed' });
      expect(api.pins).toHaveBeenCalledTimes(1);
      Object.defineProperty(document, 'visibilityState', { configurable: true, value: 'hidden' });
      realtimeHandlers?.onEvent({ type: 'message', conversationUuid: 'b', message: message({ kind: 'pin', html: '', pinnedMessage: 'x' }) });
      Object.defineProperty(document, 'visibilityState', { configurable: true, value: 'visible' });
      expect(playOnce).not.toHaveBeenCalled();
      expect(q('.nowo-chat-list').textContent).toContain('Peer pinned a message');
      // An automatic reply rings nothing either (1.11).
      realtimeHandlers?.onEvent({ type: 'message', conversationUuid: 'b', message: message({ kind: 'auto', html: '<p>away</p>' }) });
      expect(playOnce).not.toHaveBeenCalled();
    });
  });

  describe('modal overlays (1.17)', () => {
    const overlay = (type: 'open' | 'close', depth: number | undefined): void => {
      document.dispatchEvent(new CustomEvent(`nowo:overlay-${type}`, { detail: depth === undefined ? null : { depth, kind: 'drawer', owner: document.body } }));
    };
    afterEach(() => {
      document.documentElement.removeAttribute('data-nowo-overlay');
    });

    it('hides the dock while an overlay is open (default mode) and brings it back after the last one', async () => {
      const { dock, root, q } = mount([summary('a')]);
      await dock.start();
      overlay('open', 1);
      expect(root.getAttribute('data-overlay')).toBe('hidden');
      expect(root.hasAttribute('inert')).toBe(true);
      expect(q<HTMLElement>('.nowo-chat-dock').inert).toBe(true);
      overlay('open', 2);
      overlay('close', 1);
      expect(root.getAttribute('data-overlay')).toBe('hidden');
      overlay('close', 0);
      expect(root.hasAttribute('data-overlay')).toBe(false);
      expect(root.hasAttribute('inert')).toBe(false);
      expect(q<HTMLElement>('.nowo-chat-dock').inert).toBe(false);
    });

    it('steps aside for a host drawer that acquires an overlay (1.18, acquireOverlay)', async () => {
      const { acquireOverlay } = await import('../src/overlay');
      const { dock, root } = mount([summary('a')]);
      await dock.start();
      const drawer = document.createElement('aside');
      const handle = acquireOverlay(drawer);
      expect(root.getAttribute('data-overlay')).toBe('hidden');
      handle.release();
      expect(root.hasAttribute('data-overlay')).toBe(false);
    });

    it('reads the html marker without a depth and at mount time', () => {
      document.documentElement.setAttribute('data-nowo-overlay', '1');
      const { root } = mount([]);
      expect(root.getAttribute('data-overlay')).toBe('hidden');
      document.documentElement.removeAttribute('data-nowo-overlay');
      overlay('close', undefined);
      expect(root.hasAttribute('data-overlay')).toBe(false);
      overlay('open', undefined);
      expect(root.getAttribute('data-overlay')).toBe('hidden');
      document.documentElement.setAttribute('data-nowo-overlay', '0');
      overlay('close', undefined);
      expect(root.hasAttribute('data-overlay')).toBe(false);
    });

    it('only stops answering in inert mode and does nothing in none mode', () => {
      const inert = mount([], { dock: { overlay: 'inert' } });
      const none = mount([], { dock: { overlay: 'none' } });
      overlay('open', 1);
      expect(inert.root.getAttribute('data-overlay')).toBe('inert');
      expect(inert.root.hasAttribute('inert')).toBe(true);
      expect(none.root.hasAttribute('data-overlay')).toBe(false);
      expect(none.root.hasAttribute('inert')).toBe(false);
    });

    it('keeps the tuck state independent of the overlay, both ways', async () => {
      const { dock, root, q } = mount([summary('a')]);
      await dock.start();
      const panel = q<HTMLElement>('.nowo-chat-dock');
      dock.setTucked(true);
      overlay('open', 1);
      overlay('close', 0);
      expect(root.classList.contains('is-tucked')).toBe(true);
      expect(panel.inert).toBe(true);
      overlay('open', 1);
      dock.setTucked(false);
      expect(panel.inert).toBe(true);
      overlay('close', 0);
      expect(panel.inert).toBe(false);
      expect(root.classList.contains('is-tucked')).toBe(false);
    });

    it('never lifts an inert the host set on the root', () => {
      const { root } = mount([]);
      root.setAttribute('inert', '');
      overlay('open', 1);
      overlay('close', 0);
      expect(root.hasAttribute('inert')).toBe(true);
    });

    it('stops listening and clears its marker once destroyed', () => {
      const { dock, root } = mount([]);
      overlay('open', 1);
      dock.destroy();
      expect(root.hasAttribute('data-overlay')).toBe(false);
      expect(root.hasAttribute('inert')).toBe(false);
      overlay('open', 1);
      expect(root.hasAttribute('data-overlay')).toBe(false);
    });

    it('watches modal elements outside the dock when watchAriaModal is on', async () => {
      const { root } = mount([], { dock: { watchAriaModal: true } });
      const inside = document.createElement('div');
      inside.setAttribute('aria-modal', 'true');
      root.append(inside);
      const hidden = document.createElement('div');
      hidden.setAttribute('aria-modal', 'true');
      hidden.hidden = true;
      const plain = document.createElement('dialog');
      plain.setAttribute('open', '');
      document.body.append(hidden, plain);
      await flush();
      expect(root.hasAttribute('data-overlay')).toBe(false);

      const modal = document.createElement('div');
      modal.setAttribute('aria-modal', 'true');
      document.body.append(modal);
      await flush();
      expect(root.getAttribute('data-overlay')).toBe('hidden');
      modal.hidden = true;
      await flush();
      expect(root.hasAttribute('data-overlay')).toBe(false);

      const dialog = document.createElement('dialog');
      dialog.setAttribute('aria-modal', 'true');
      dialog.setAttribute('open', '');
      document.body.append(dialog);
      await flush();
      expect(root.getAttribute('data-overlay')).toBe('hidden');
      dialog.remove();
      await flush();
      expect(root.hasAttribute('data-overlay')).toBe(false);
    });

    it('treats an open dialog as modal through :modal when the browser knows it', () => {
      const { root, dock } = mount([], { dock: { watchAriaModal: true } });
      const dialog = document.createElement('dialog');
      dialog.setAttribute('open', '');
      document.body.append(dialog);
      const matches = vi.spyOn(dialog, 'matches').mockReturnValue(true);
      expect((dock as unknown as { modalOutside(): boolean }).modalOutside()).toBe(true);
      matches.mockImplementation(() => {
        throw new SyntaxError(':modal');
      });
      expect((dock as unknown as { modalOutside(): boolean }).modalOutside()).toBe(false);
      expect(root.hasAttribute('data-overlay')).toBe(false);
    });
  });
  describe('1.26.1: open windows catch up after a dropped live connection', () => {
    const page = (messages: ChatMessage[], hasMore = false) => ({ messages, hasMore, readUpTo: null, readers: [] });
    /** Lines of message `id` in the windows (never more than one). */
    const shown = (root: HTMLElement, id: number) => root.querySelectorAll(`.nowo-chat-window [data-id="${id}"]`).length;
    /** Lets every pending promise chain (list, sections, catch-up pages) settle. */
    const settle = async (): Promise<void> => {
      for (let i = 0; i < 40; i += 1) {
        await Promise.resolve();
      }
    };
    /** `?after=` answers per conversation: what arrived after the given id. */
    const server = (threads: Record<string, ChatMessage[]>) =>
      api.messages.mockImplementation((uuid: string, cursor: { after?: number } = {}) =>
        Promise.resolve(page((threads[uuid] ?? []).filter((item) => item.id > (cursor.after ?? 0)))),
      );
    const afterCalls = (uuid: string) => api.messages.mock.calls.filter(([id, cursor]) => id === uuid && cursor?.after !== undefined);

    it('shows the message a window missed while the connection was down, exactly once, and reads it', async () => {
      // Same second as the message shown: the list time does not change (DATE_ATOM), only the message id does.
      const first = message({ createdAt: '2026-10-15T10:00:00Z' });
      const threads: Record<string, ChatMessage[]> = { a: [first] };
      server(threads);
      const { dock, root, q } = mount([summary('a', { lastMessageId: first.id })]);
      await dock.start();
      await dock.open(summary('a', { lastMessageId: first.id }));
      await settle();
      expect(shown(root, first.id)).toBe(1);
      realtimeHandlers?.onState(true);
      realtimeHandlers?.onState(false);
      expect(q('.nowo-chat-status').textContent).toBe('reconnecting');

      const missed = message({ createdAt: '2026-10-15T10:00:00Z', html: '<p>missed</p>' });
      threads.a = [first, missed];
      api.conversations.mockResolvedValue({ conversations: [summary('a', { unread: 1, lastMessageId: missed.id })], unreadTotal: 1 });
      api.markRead.mockClear();
      realtimeHandlers?.onState(true);
      await settle();
      expect(q('.nowo-chat-status').textContent).toBe('reconnected');
      expect(api.messages).toHaveBeenCalledWith('a', { after: first.id });
      expect(shown(root, missed.id)).toBe(1);
      expect(q(`.nowo-chat-window [data-id="${missed.id}"]`).textContent).toContain('missed');
      // Seen at the bottom of a visible window: read, as a live message would be.
      expect(api.markRead).toHaveBeenLastCalledWith('a', missed.id);

      // The late realtime event and the next ticks never add it twice.
      realtimeHandlers?.onEvent({ type: 'message', conversationUuid: 'a', message: missed });
      await vi.advanceTimersByTimeAsync(60_000);
      await settle();
      expect(shown(root, missed.id)).toBe(1);
      expect(root.querySelectorAll('.nowo-chat-window .nowo-chat-msg[data-id]')).toHaveLength(2);
    });

    it('catches up every open window (minimised included) without counting a missed message twice', async () => {
      const a1 = message();
      const b1 = message();
      const c1 = message();
      const threads: Record<string, ChatMessage[]> = { a: [a1], b: [b1], c: [c1] };
      server(threads);
      const { dock, root } = mount([summary('a'), summary('b'), summary('c')]);
      await dock.start();
      await dock.open(summary('a'));
      await dock.open(summary('b'));
      await dock.open(summary('c'));
      await settle();
      dock.minimise('b', true);
      realtimeHandlers?.onState(true);
      realtimeHandlers?.onState(false);

      const a2 = message({ html: '<p>to a</p>' });
      const a3 = message({ html: '<p>again a</p>' });
      const b2 = message({ html: '<p>to b</p>' });
      threads.a = [a1, a2, a3];
      threads.b = [b1, b2];
      // An older server: no lastMessageId and an unchanged list time. Reconnecting catches up anyway.
      api.conversations.mockResolvedValue({ conversations: [summary('a', { unread: 2 }), summary('b', { unread: 1, lastMessageId: b2.id }), summary('c')], unreadTotal: 3 });
      realtimeHandlers?.onState(true);
      await settle();
      for (const id of [a1.id, a2.id, a3.id, b1.id, b2.id, c1.id]) {
        expect(shown(root, id), `message ${id}`).toBe(1);
      }
      expect(afterCalls('a')).toHaveLength(1);
      expect(afterCalls('b')).toHaveLength(1);
      expect(afterCalls('c')).toHaveLength(1);
      // The minimised window keeps the server count (it already includes b2): one unread, not two.
      const internals = dock as unknown as { conversations: Map<string, ConversationSummary> };
      expect(internals.conversations.get('b')?.unread).toBe(1);
      // A live message after the catch-up still counts.
      const b3 = message();
      realtimeHandlers?.onEvent({ type: 'message', conversationUuid: 'b', message: b3 });
      expect(internals.conversations.get('b')?.unread).toBe(2);
      expect(shown(root, b3.id)).toBe(1);
    });

    it('catches up a window when the live safety-net tick finds a newer message id than the one shown', async () => {
      const first = message();
      const threads: Record<string, ChatMessage[]> = { a: [first] };
      server(threads);
      const { dock, root } = mount([summary('a', { lastMessageId: first.id })]);
      await dock.start();
      await dock.open(summary('a', { lastMessageId: first.id }));
      await settle();
      realtimeHandlers?.onState(true);

      // Nothing new: the tick refreshes the list only.
      await vi.advanceTimersByTimeAsync(60_000);
      await settle();
      expect(afterCalls('a')).toHaveLength(0);

      // An event lost while "live" (no drop seen): the next tick sees the id, same second as before.
      const lost = message({ html: '<p>lost</p>' });
      threads.a = [first, lost];
      api.conversations.mockResolvedValue({ conversations: [summary('a', { unread: 1, lastMessageId: lost.id })], unreadTotal: 1 });
      await vi.advanceTimersByTimeAsync(60_000);
      await settle();
      expect(afterCalls('a')).toHaveLength(1);
      expect(shown(root, lost.id)).toBe(1);
      await vi.advanceTimersByTimeAsync(60_000);
      await settle();
      expect(afterCalls('a'), 'caught up: no further request').toHaveLength(1);
      expect(shown(root, lost.id)).toBe(1);
    });

    it('catches up when the connection was replaced (token refresh) and pages through a long gap in one chain', async () => {
      const first = message();
      const threads: Record<string, ChatMessage[]> = { a: [first] };
      server(threads);
      const { dock, root } = mount([summary('a')]);
      await dock.start();
      await dock.open(summary('a'));
      await settle();
      realtimeHandlers?.onState(true);

      const gap = Array.from({ length: 5 }, () => message());
      threads.a = [first, ...gap];
      // The server answers two messages per page here (30 in production).
      api.messages.mockImplementation((uuid: string, cursor: { after?: number } = {}) => {
        const newer = (threads[uuid] ?? []).filter((item) => item.id > (cursor.after ?? 0));
        return Promise.resolve(page(newer.slice(0, 2), newer.length > 2));
      });
      realtimeHandlers?.onResumed?.();
      await settle();
      expect(afterCalls('a').map(([, cursor]) => cursor.after)).toEqual([first.id, gap[1]?.id, gap[3]?.id]);
      for (const item of gap) {
        expect(shown(root, item.id)).toBe(1);
      }
    });

    it('runs one catch-up chain per window: a call made meanwhile waits for it and asks once more', async () => {
      const first = message();
      const { dock, root } = mount([summary('a')]);
      api.messages.mockResolvedValue(page([first]));
      await dock.start();
      await dock.open(summary('a'));
      await settle();

      let release: () => void = () => undefined;
      const late = message();
      api.messages.mockReset();
      api.messages
        .mockImplementationOnce(() => new Promise((resolve) => (release = () => resolve(page([late])))))
        .mockResolvedValue(page([]));
      const internals = dock as unknown as { windows: Map<string, { catchUp(): Promise<void>; resync(): Promise<void> }> };
      const view = internals.windows.get('a');
      const one = view?.catchUp();
      const two = view?.resync();
      const three = view?.catchUp();
      expect(api.messages).toHaveBeenCalledTimes(1);
      release();
      await Promise.all([one, two, three]);
      // The request on its way, then one more after it (it may have left before the newest message existed).
      // 1.26.2 (audit LN-I1): then the resync reads the lines shown again (newest page, no cursor).
      expect(api.messages.mock.calls.map(([, cursor]) => cursor?.after)).toEqual([first.id, late.id, undefined]);
      expect(shown(root, late.id)).toBe(1);

      // A failed chain is not stuck: the next call sends again.
      api.messages.mockRejectedValueOnce(new Error('offline'));
      await expect(view?.catchUp()).rejects.toThrow('offline');
      await view?.catchUp();
      expect(api.messages).toHaveBeenCalledTimes(5);
    });

    it('loads again a window whose first load failed, and leaves one still loading alone', async () => {
      api.messages.mockRejectedValueOnce(new Error('offline'));
      const { dock, root } = mount([summary('a')]);
      await dock.start();
      await dock.open(summary('a'));
      await settle();
      expect(root.querySelector('.nowo-chat-window')?.textContent).toContain('error');
      realtimeHandlers?.onState(true);
      realtimeHandlers?.onState(false);

      const arrived = message();
      api.messages.mockResolvedValue(page([arrived]));
      realtimeHandlers?.onState(true);
      await settle();
      expect(shown(root, arrived.id)).toBe(1);

      // A load on its way is not doubled by a resync.
      let release: () => void = () => undefined;
      api.messages.mockReset();
      api.messages.mockImplementationOnce(() => new Promise((resolve) => (release = () => resolve(page([arrived])))));
      const view = (dock as unknown as { windows: Map<string, { reload(): Promise<void>; resync(): Promise<void> }> }).windows.get('a');
      const reloading = view?.reload();
      await view?.resync();
      expect(api.messages).toHaveBeenCalledTimes(1);
      release();
      await reloading;
      expect(shown(root, arrived.id)).toBe(1);
    });

    it('catches up the open windows even when the list fails to load on reconnect', async () => {
      const first = message();
      const threads: Record<string, ChatMessage[]> = { a: [first] };
      server(threads);
      const { dock, root } = mount([summary('a')]);
      await dock.start();
      await dock.open(summary('a'));
      await settle();
      realtimeHandlers?.onState(true);
      realtimeHandlers?.onState(false);
      const missed = message();
      threads.a = [first, missed];
      api.conversations.mockRejectedValue(new Error('list down'));
      realtimeHandlers?.onState(true);
      await settle();
      expect(root.classList.contains('is-offline')).toBe(true);
      expect(shown(root, missed.id)).toBe(1);
    });
    it('LN-1 (audit): a live message during the reconnect list request does not hide the missed one', async () => {
      const first = message();
      const threads: Record<string, ChatMessage[]> = { a: [first] };
      server(threads);
      const { dock, root } = mount([summary('a')]);
      await dock.start();
      await dock.open(summary('a'));
      await settle();
      realtimeHandlers?.onState(true);
      realtimeHandlers?.onState(false);
      const missed = message({ html: '<p>missed</p>' });
      const live = message({ html: '<p>live</p>' });
      threads.a = [first, missed, live];
      let releaseList: () => void = () => undefined;
      api.conversations.mockImplementation(
        () => new Promise((resolve) => (releaseList = () => resolve({ conversations: [summary('a', { lastMessageId: live.id })], unreadTotal: 0 }))),
      );
      realtimeHandlers?.onState(true);
      await settle();
      // The live connection is open again: the next event arrives before the list answers.
      realtimeHandlers?.onEvent({ type: 'message', conversationUuid: 'a', message: live });
      expect(shown(root, live.id)).toBe(1);
      releaseList();
      await settle();
      expect(afterCalls('a').map(([, cursor]) => cursor.after)).toEqual([first.id]);
      expect(shown(root, missed.id)).toBe(1);
      expect(shown(root, live.id)).toBe(1);
      const ids = [...root.querySelectorAll<HTMLElement>('.nowo-chat-window .nowo-chat-msg[data-id]')].map((node) => Number(node.dataset.id));
      expect(ids).toEqual([first.id, missed.id, live.id]);
    });

    it('LN-1 (audit): the live tick repairs a gap a live message hid while connected', async () => {
      const first = message();
      const threads: Record<string, ChatMessage[]> = { a: [first] };
      server(threads);
      const { dock, root } = mount([summary('a', { lastMessageId: first.id })]);
      await dock.start();
      await dock.open(summary('a', { lastMessageId: first.id }));
      await settle();
      realtimeHandlers?.onState(true);
      // One event lost while "live", the next one delivered: the newest id shown equals the list's lastMessageId.
      const lost = message();
      const live = message();
      threads.a = [first, lost, live];
      realtimeHandlers?.onEvent({ type: 'message', conversationUuid: 'a', message: live });
      api.conversations.mockResolvedValue({ conversations: [summary('a', { lastMessageId: live.id })], unreadTotal: 0 });
      await vi.advanceTimersByTimeAsync(60_000);
      await settle();
      expect(afterCalls('a').map(([, cursor]) => cursor.after)).toEqual([first.id]);
      expect(shown(root, lost.id)).toBe(1);
      expect(shown(root, live.id)).toBe(1);
      // Held in full now: the next tick asks nothing.
      await vi.advanceTimersByTimeAsync(60_000);
      await settle();
      expect(afterCalls('a')).toHaveLength(1);
    });

    it('LN-2 (audit): a live message between two catch-up pages does not skip the rest of the gap', async () => {
      const first = message();
      const threads: Record<string, ChatMessage[]> = { a: [first] };
      server(threads);
      const { dock, root } = mount([summary('a')]);
      await dock.start();
      await dock.open(summary('a'));
      await settle();
      realtimeHandlers?.onState(true);
      const gap = Array.from({ length: 4 }, () => message());
      const live = message();
      threads.a = [first, ...gap, live];
      let calls = 0;
      api.messages.mockImplementation((uuid: string, cursor: { after?: number } = {}) => {
        calls += 1;
        const newer = (threads[uuid] ?? []).filter((item) => item.id > (cursor.after ?? 0));
        if (calls === 1) {
          // Delivered while the first catch-up page is on its way.
          queueMicrotask(() => realtimeHandlers?.onEvent({ type: 'message', conversationUuid: 'a', message: live }));
        }
        return Promise.resolve(page(newer.slice(0, 2), newer.length > 2));
      });
      realtimeHandlers?.onResumed?.();
      await settle();
      expect(afterCalls('a').map(([, cursor]) => cursor.after)).toEqual([first.id, gap[1]?.id, gap[3]?.id]);
      for (const item of [...gap, live]) {
        expect(shown(root, item.id), `message ${item.id}`).toBe(1);
      }
    });

    it('LN-I2: waits for Retry-After after a 429 before catching up again', async () => {
      const first = message();
      const threads: Record<string, ChatMessage[]> = { a: [first] };
      server(threads);
      const { dock, root } = mount([summary('a')]);
      await dock.start();
      await dock.open(summary('a'));
      await settle();
      const view = (dock as unknown as { windows: Map<string, { catchUp(): Promise<void> }> }).windows.get('a');
      const { ChatApiError } = await import('../src/api');
      api.messages.mockRejectedValueOnce(new ChatApiError(429, 'rate_limited', '', 20));
      await expect(view?.catchUp()).rejects.toThrow('rate_limited');
      const sent = api.messages.mock.calls.length;
      const later = message();
      threads.a = [first, later];
      await view?.catchUp();
      expect(api.messages.mock.calls.length, 'paused').toBe(sent);
      vi.advanceTimersByTime(20_000);
      await view?.catchUp();
      expect(api.messages.mock.calls.length).toBe(sent + 1);
      expect(shown(root, later.id)).toBe(1);

      // Without a Retry-After: 30 s.
      api.messages.mockRejectedValueOnce(new ChatApiError(429, 'rate_limited'));
      await expect(view?.catchUp()).rejects.toThrow('rate_limited');
      await view?.catchUp();
      expect(api.messages.mock.calls.length).toBe(sent + 2);
      vi.advanceTimersByTime(30_000);
      await view?.catchUp();
      expect(api.messages.mock.calls.length).toBe(sent + 3);
    });

    it('LN-I3: a call made as soon as a chain ends starts a new one; a chain failing at once is not kept', async () => {
      const first = message();
      const threads: Record<string, ChatMessage[]> = { a: [first] };
      server(threads);
      const { dock, root } = mount([summary('a')]);
      await dock.start();
      await dock.open(summary('a'));
      await settle();
      const view = (dock as unknown as { windows: Map<string, { catchUp(): Promise<void> }> }).windows.get('a');
      const late = message();
      const before = api.messages.mock.calls.length;
      const chain = view?.catchUp();
      // The first reaction to the chain's end already gets a request of its own.
      const followUp = chain?.then(() => {
        threads.a = [first, late];
        return view?.catchUp();
      });
      await followUp;
      expect(api.messages.mock.calls.length).toBe(before + 2);
      expect(shown(root, late.id)).toBe(1);

      api.messages.mockImplementationOnce(() => {
        throw new Error('sync');
      });
      await expect(view?.catchUp()).rejects.toThrow('sync');
      const after = api.messages.mock.calls.length;
      await view?.catchUp();
      expect(api.messages.mock.calls.length).toBe(after + 1);
    });
    it('LN-DL1 (audit LN-4): a catch-up of lines already shown keeps the inline editor and its text', async () => {
      const mine = message({ mine: true, authorUuid: 'me', createdAt: new Date().toISOString(), html: '<p>mine</p>' });
      const thread: ChatMessage[] = [mine];
      server({ a: thread });
      const { dock, root } = mount([summary('a', { lastMessageId: mine.id })]);
      api.conversations.mockImplementation(() => Promise.resolve({ conversations: [summary('a', { lastMessageId: thread.at(-1)?.id })], unreadTotal: 0 }));
      await dock.start();
      await dock.open(summary('a', { lastMessageId: mine.id }));
      await settle();
      realtimeHandlers?.onState(true);
      // A live message, with its keys in another order than the page will give them.
      const live = message({ html: '<p>live</p>' });
      thread.push(live);
      const { id, ...rest } = live;
      realtimeHandlers?.onEvent({ type: 'message', conversationUuid: 'a', message: { ...rest, id } as ChatMessage });
      await settle();
      const article = () => root.querySelector<HTMLElement>(`.nowo-chat-window [data-id="${mine.id}"]`) as HTMLElement;
      const liveNode = root.querySelector(`.nowo-chat-window [data-id="${live.id}"]`);
      article().querySelector<HTMLButtonElement>('[data-part="edit"]')?.click();
      const input = article().querySelector<HTMLTextAreaElement>('.nowo-chat-edit textarea, .nowo-chat-edit [data-part="input"]') as HTMLTextAreaElement;
      expect(input).not.toBeNull();
      input.value = 'typed, not saved';

      // The tick re-fetches the live line (the cursor stopped before it): nothing changed, nothing repaints.
      await vi.advanceTimersByTimeAsync(60_000);
      await settle();
      expect(afterCalls('a').map(([, cursor]) => cursor.after)).toEqual([mine.id]);
      expect(root.querySelector(`.nowo-chat-window [data-id="${live.id}"]`)).toBe(liveNode);
      expect(article().querySelector('.nowo-chat-edit')).not.toBeNull();
      expect(article().querySelector<HTMLTextAreaElement>('textarea')?.value).toBe('typed, not saved');

      // A change to the edited line waits for the editor; another line changes in place.
      realtimeHandlers?.onEvent({ type: 'message_updated', conversationUuid: 'a', message: { ...mine, html: '<p>elsewhere</p>', edited: true } });
      expect(article().querySelector<HTMLTextAreaElement>('textarea')?.value).toBe('typed, not saved');
      const view = (dock as unknown as { windows: Map<string, { merge(m: ChatMessage[], n: boolean): void }> }).windows.get('a');
      view?.merge([{ ...live, html: '<p>live, edited</p>', edited: true }], true);
      expect(root.querySelector(`.nowo-chat-window [data-id="${live.id}"]`)?.textContent).toContain('live, edited');
      expect(article().querySelector<HTMLTextAreaElement>('textarea')?.value).toBe('typed, not saved');

      // A full repaint (a message inserted before the last one) keeps the editor node too.
      const older = message({ id: mine.id + 0.5 } as Partial<ChatMessage>);
      view?.merge([older], true);
      expect(article().querySelector<HTMLTextAreaElement>('textarea')?.value).toBe('typed, not saved');

      // Escape ends the edit and repaints the line from the newest copy; a later update repaints it again.
      article().querySelector('textarea')?.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
      expect(article().querySelector('.nowo-chat-edit')).toBeNull();
      expect(article().textContent).toContain('elsewhere');
      realtimeHandlers?.onEvent({ type: 'message_updated', conversationUuid: 'a', message: { ...mine, html: '<p>third</p>', edited: true } });
      expect(article().textContent).toContain('third');

      // Deleted elsewhere while being edited: the editor goes and the line shows the deletion.
      article().querySelector<HTMLButtonElement>('[data-part="edit"]')?.click();
      expect(article().querySelector('.nowo-chat-edit')).not.toBeNull();
      view?.merge([{ ...mine, html: '', deleted: true }], true);
      expect(article().querySelector('.nowo-chat-edit')).toBeNull();
    });

    describe('1.26.2 (audit LN-I1): edits, deletions and reactions made while the connection was down', () => {
      /** A server with pages of `size` messages: newest page, `?after=` and `?before=` like the bundle's API. */
      const paged = (threads: Record<string, ChatMessage[]>, size: number) =>
        api.messages.mockImplementation((uuid: string, cursor: { after?: number; before?: number } = {}) => {
          const all = threads[uuid] ?? [];
          if (cursor.after !== undefined) {
            const newer = all.filter((item) => item.id > (cursor.after as number));
            return Promise.resolve(page(newer.slice(0, size), newer.length > size));
          }
          const older = cursor.before === undefined ? all : all.filter((item) => item.id < (cursor.before as number));
          return Promise.resolve(page(older.slice(-size), older.length > size));
        });
      const node = (root: HTMLElement, id: number) => root.querySelector<HTMLElement>(`.nowo-chat-window [data-id="${id}"]`) as HTMLElement;

      it('are shown after the reconnection, with the missed message, each line once', async () => {
        const edited = message({ html: '<p>before</p>' });
        const deleted = message({ html: '<p>to delete</p>' });
        const reacted = message({ html: '<p>react to me</p>' });
        const untouched = message({ html: '<p>same</p>' });
        const threads: Record<string, ChatMessage[]> = { a: [edited, deleted, reacted, untouched] };
        paged(threads, 30);
        const { dock, root } = mount([summary('a', { lastMessageId: untouched.id })]);
        await dock.start();
        await dock.open(summary('a', { lastMessageId: untouched.id }));
        await settle();
        realtimeHandlers?.onState(true);
        realtimeHandlers?.onState(false);
        const untouchedNode = node(root, untouched.id);

        // Meanwhile (no event reaches this tab): one edit, one deletion, one reaction and a new message.
        const missed = message({ html: '<p>missed</p>' });
        threads.a = [
          { ...edited, html: '<p>after</p>', edited: true },
          { ...deleted, html: '', deleted: true },
          { ...reacted, reactions: { '👍': ['peer'] } },
          untouched,
          missed,
        ];
        api.conversations.mockResolvedValue({ conversations: [summary('a', { unread: 1, lastMessageId: missed.id })], unreadTotal: 1 });
        api.messages.mockClear();
        realtimeHandlers?.onState(true);
        await settle();
        expect(api.messages.mock.calls.map(([, cursor]) => cursor)).toEqual([{ after: untouched.id }, undefined]);
        expect(node(root, edited.id).textContent).toContain('after');
        expect(node(root, deleted.id).querySelector('.nowo-chat-bubble--deleted')).not.toBeNull();
        expect(node(root, deleted.id).textContent).not.toContain('to delete');
        expect(node(root, reacted.id).querySelector('.nowo-chat-reaction')).not.toBeNull();
        // An unchanged line is not repainted.
        expect(node(root, untouched.id)).toBe(untouchedNode);
        for (const item of [edited, deleted, reacted, untouched, missed]) {
          expect(shown(root, item.id), `message ${item.id}`).toBe(1);
        }

        // The 60 s ticks do not read the shown pages again (only a resync does).
        api.messages.mockClear();
        await vi.advanceTimersByTimeAsync(60_000);
        await settle();
        expect(api.messages).not.toHaveBeenCalled();
      });

      it('reads the older pages shown too, stops at the oldest line shown and never adds a line', async () => {
        const thread = Array.from({ length: 7 }, () => message());
        const threads: Record<string, ChatMessage[]> = { a: thread };
        paged(threads, 2);
        const { dock, root } = mount([summary('a')]);
        await dock.start();
        await dock.open(summary('a'));
        await settle();
        // The window shows the newest page and one older page (thread[3..6]); thread[0..2] were never loaded.
        const view = (dock as unknown as { windows: Map<string, { merge(m: ChatMessage[], n: boolean): void; resync(): Promise<void> }> }).windows.get('a');
        view?.merge([thread[3] as ChatMessage, thread[4] as ChatMessage], false);
        expect(root.querySelectorAll('.nowo-chat-window .nowo-chat-msg[data-id]')).toHaveLength(4);

        threads.a = thread.map((item) => ({ ...item, html: `<p>edited ${item.id}</p>`, edited: true }));
        api.messages.mockClear();
        await view?.resync();
        // The catch-up (nothing newer), then the newest page and the older page shown; never the pages before it.
        expect(api.messages.mock.calls.map(([, cursor]) => cursor)).toEqual([{ after: thread[6]?.id }, undefined, { before: thread[5]?.id }]);
        for (const item of thread.slice(3)) {
          expect(node(root, item.id).textContent).toContain(`edited ${item.id}`);
        }
        expect(root.querySelectorAll('.nowo-chat-window .nowo-chat-msg[data-id]')).toHaveLength(4);
      });

      it('stops after ten pages, runs once per window, and waits for Retry-After after a 429', async () => {
        const thread = Array.from({ length: 30 }, () => message());
        const threads: Record<string, ChatMessage[]> = { a: thread };
        paged(threads, 30);
        const { dock } = mount([summary('a')]);
        await dock.start();
        await dock.open(summary('a'));
        await settle();
        const view = (dock as unknown as { windows: Map<string, { resync(): Promise<void> }> }).windows.get('a');
        // A server with one-message pages: the window shows 30 lines, the re-read reads ten pages at most.
        paged(threads, 1);
        api.messages.mockClear();
        await view?.resync();
        const reread = api.messages.mock.calls.filter(([, cursor]) => cursor?.after === undefined);
        expect(reread).toHaveLength(10);

        // Two resyncs at once share one re-read (after the 30 s cooldown, audit LP-I3).
        paged(threads, 30);
        vi.advanceTimersByTime(30_000);
        api.messages.mockClear();
        await Promise.all([view?.resync(), view?.resync()]);
        expect(api.messages.mock.calls.filter(([, cursor]) => cursor === undefined)).toHaveLength(1);

        // A 429 on the re-read pauses both the re-read and the catch-up.
        const { ChatApiError } = await import('../src/api');
        vi.advanceTimersByTime(30_000);
        api.messages.mockClear();
        api.messages
          .mockResolvedValueOnce(page([]))
          .mockRejectedValueOnce(new ChatApiError(429, 'rate_limited', '', 20));
        await expect(view?.resync()).rejects.toThrow('rate_limited');
        api.messages.mockClear();
        await view?.resync();
        expect(api.messages).not.toHaveBeenCalled();
        vi.advanceTimersByTime(20_000);
        await view?.resync();
        expect(api.messages).toHaveBeenCalledTimes(2);
        // Another failure is passed on as it is.
        vi.advanceTimersByTime(30_000);
        api.messages.mockResolvedValueOnce(page([])).mockRejectedValueOnce(new Error('offline'));
        await expect(view?.resync()).rejects.toThrow('offline');
      });
    });
  });

  describe('2.27 unread in other web contexts', () => {
    const badge = (q: <T extends Element = HTMLElement>(selector: string) => T) => q('.nowo-chat-launcher .nowo-chat-badge .nowo-chat-sr-only').textContent;
    const strings = { web_context_hidden_unread: 'Elsewhere: %count%', web_context_hidden_unread_named: 'In %name%: %count%', web_context_switch: 'Show', web_context_outside: 'In %name%.' };

    it('draws nothing without a web context', async () => {
      const { dock, q } = mount([summary('a', { unread: 2 })], { i18n: { ...i18n, ...strings } });
      await dock.start();
      expect(q('[data-testid="nowo-chat-hidden-unread"]')).toBeNull();
      expect(badge(q)).toBe('2 unread');
    });

    it('adds the hidden unread messages to the badges, draws the line and asks the host to switch', async () => {
      const { dock, q, root } = mount([summary('a', { unread: 2 })], { i18n: { ...i18n, ...strings } });
      api.conversations.mockResolvedValue({ conversations: [summary('a', { unread: 2 })], unreadTotal: 2, hiddenUnread: 1, hiddenUnreadMessages: 3, hiddenUnreadContexts: [{ key: 'org:acme', name: 'Acme', unread: 3 }] });
      await dock.start();
      expect(badge(q)).toBe('5 unread');
      expect(q('.nowo-chat-edge .nowo-chat-badge .nowo-chat-sr-only').textContent).toBe('5 unread');
      const line = q('[data-testid="nowo-chat-hidden-unread"]');
      expect(line.textContent).toContain('In Acme: 3');
      expect(line.nextElementSibling).toBe(q('.nowo-chat-list'));

      const asked: (string | null)[] = [];
      root.addEventListener('nowo-chat:web-context-switch', (event) => asked.push((event as CustomEvent<{ context: string | null }>).detail.context));
      (line.querySelector('button') as HTMLButtonElement).click();
      expect(asked).toEqual(['org:acme']);

      // A repaint keeps the same line; a changed count replaces it; none left removes it.
      realtimeHandlers?.onEvent({ type: 'typing', conversationUuid: 'a', userUuid: 'peer', userName: 'Peer' });
      expect(q('[data-testid="nowo-chat-hidden-unread"]')).toBe(line);
      api.conversations.mockResolvedValue({ conversations: [summary('a')], unreadTotal: 0, hiddenUnread: 2, hiddenUnreadMessages: 4, hiddenUnreadContexts: [{ key: 'a', name: 'A', unread: 1 }, { key: 'b', name: 'B', unread: 3 }] });
      realtimeHandlers?.onEvent({ type: 'list' });
      await flush();
      const replaced = q('[data-testid="nowo-chat-hidden-unread"]');
      expect(replaced).not.toBe(line);
      expect(replaced.textContent).toContain('Elsewhere: 4');
      expect(badge(q)).toBe('4 unread');

      // Read in another context: the counts are fetched again.
      api.conversations.mockResolvedValue({ conversations: [summary('a')], unreadTotal: 0, hiddenUnread: 0, hiddenUnreadMessages: 0, hiddenUnreadContexts: [] });
      const calls = api.conversations.mock.calls.length;
      realtimeHandlers?.onEvent({ type: 'read', conversationUuid: 'elsewhere', userUuid: 'me', userName: 'Me', messageId: 1 });
      await flush();
      expect(api.conversations.mock.calls.length).toBe(calls + 1);
      expect(q('[data-testid="nowo-chat-hidden-unread"]')).toBeNull();
      expect(root.classList.contains('has-unread')).toBe(false);

      // Nothing hidden is unread any more: a read elsewhere fetches nothing.
      realtimeHandlers?.onEvent({ type: 'read', conversationUuid: 'elsewhere', userUuid: 'me', userName: 'Me', messageId: 2 });
      await flush();
      expect(api.conversations.mock.calls.length).toBe(calls + 1);
    });

    it('rebuilds a line the list lost and leaves a conversation opened from another context out of the badge', async () => {
      const { dock, q } = mount([], { i18n: { ...i18n, ...strings } });
      api.conversations.mockResolvedValue({ conversations: [summary('a', { unread: 1 })], unreadTotal: 1, hiddenUnread: 1, hiddenUnreadMessages: 2, hiddenUnreadContexts: [{ key: 'org:acme', name: 'Acme', unread: 2 }] });
      await dock.start();
      q('[data-testid="nowo-chat-hidden-unread"]').remove();
      await dock.open(summary('x', { unread: 2, outsideContext: { key: 'org:acme', name: 'Acme' } }));
      realtimeHandlers?.onEvent({ type: 'typing', conversationUuid: 'a', userUuid: 'peer', userName: 'Peer' });
      expect(q('[data-testid="nowo-chat-hidden-unread"]')).not.toBeNull();
      expect(badge(q)).toBe('3 unread');
    });
  });
});
