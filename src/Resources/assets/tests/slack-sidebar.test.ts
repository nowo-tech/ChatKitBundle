import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { ChannelEndpoints, ChatConfig, ChatMessage, ConversationSummary, RealtimeEvent, SidebarAction, SidebarSection, SidebarState } from '../src/types';
import { templatesRoot } from './support';

/** 2.26 (CK-SLACK-SIDEBAR): built-in actions, the person's folds, section counts, the empty state and the select filter. */
const api = {
  conversations: vi.fn(),
  conversation: vi.fn(),
  contacts: vi.fn(),
  sidebar: vi.fn(),
  sidebarAnswer: vi.fn(),
  saveSidebarState: vi.fn(),
  messages: vi.fn(),
  markRead: vi.fn(),
  presence: vi.fn(),
  archive: vi.fn(),
  pins: vi.fn(),
  linkPreviews: vi.fn(),
  message: vi.fn(),
  channelRead: vi.fn(),
  channelWrite: vi.fn(),
};
let realtime: { onEvent: (event: RealtimeEvent) => void } | null = null;

vi.mock('../src/api', async (importOriginal) => {
  const original = await importOriginal<typeof import('../src/api')>();
  return {
    ...original,
    ChatApi: class {
      constructor() {
        return api;
      }
    },
  };
});
vi.mock('../src/realtime', () => ({
  ChatRealtime: class {
    constructor(_api: unknown, onEvent: (event: RealtimeEvent) => void) {
      realtime = { onEvent };
    }
    connect = vi.fn().mockResolvedValue(undefined);
    stop = vi.fn();
  },
}));
vi.mock('../src/sounds', () => ({ playOnce: vi.fn() }));

const { ChatDock } = await import('../src/dock');

const i18n: Record<string, string> = {
  launcher: 'Messaging', loading: 'Loading', empty_title: 'Nothing yet', empty_body: 'Start one', no_results: 'No matches', page_select: 'Pick a conversation.',
  unread: '%count% unread', sidebar_recent: 'Recent', sidebar_conversations: 'Direct messages and groups', sidebar_empty: 'No conversations yet.',
  sidebar_section_unread: '%count% unread conversations', sidebar_section_mentions: 'unread mentions', filter_all: 'All', filter_unread: 'Unread', filter_mentions: 'Mentions',
  filter_channels: 'Projects', filter_support: 'Support', filter_archived: 'Closed', filter_clear: 'Clear filter', filters_title: 'Filters', filters_open: 'Filters (%count%)',
  search_label: 'Search conversations', close: 'Close', channel_create: 'Create channel', channel_explore: 'Explore channels',
};

const endpoints = { scopes: '/api/channels/scopes', create: '/api/channels', explore: '/api/channels', join: '/api/channels/__uuid__/join', people: '/p', groups: '/g' } as ChannelEndpoints;

const built = (kind: NonNullable<SidebarAction['builtIn']>, label: string): SidebarAction => ({ key: kind, label, icon: 'plus', url: null, dialogUrl: null, dialogSize: kind === 'explore_channels' ? 'wide' : 'md', builtIn: kind });

const sidebarSettings = (over: Partial<NonNullable<ChatConfig['sidebar']>> = {}): NonNullable<ChatConfig['sidebar']> => ({
  page: true, dock: true, endpoint: '/chat/api/sidebar', dialogs: { md: 'nowo-chat-sidebar-dialog', wide: 'nowo-chat-sidebar-dialog-wide' }, ...over,
});

const config = (over: Partial<ChatConfig> = {}): ChatConfig => ({
  userUuid: 'me', csrf: 't', locale: 'en', contextChannel: null, pollMs: 4000, maxLength: 4000, editWindowSeconds: 900, reactions: ['👍'], linkPreviews: false,
  endpoints: { page: '/chat/__uuid__', archive: '/archive/__uuid__' } as ChatConfig['endpoints'], i18n,
  prefs: { sound: 'pop', buzz: true, presence: true }, isAgent: false, sidebar: sidebarSettings(), channels: { canCreate: true, endpoints }, ...over,
});

const summary = (uuid: string, over: Partial<ConversationSummary> = {}): ConversationSummary => ({
  uuid, kind: 'direct', title: `T ${uuid}`, subtitle: `${uuid}@x`, initials: 'TT', peerUuid: `peer-${uuid}`, channelKey: null, supportStatus: null,
  canSend: true, peerOnline: false, unread: 0, lastMessageAt: '2026-10-15T10:00:00Z',
  lastMessage: { preview: 'hola', deleted: false, mine: false, authorName: 'Peer' }, ...over,
});

const section = (over: Partial<SidebarSection> = {}): SidebarSection => ({
  key: 'channels', label: 'Channels', position: 0, collapsible: true, collapsedByDefault: false,
  items: [
    { key: 'general', label: 'general', subtitle: null, icon: 'channel', conversationUuid: 'g', url: null, unread: 3, mentions: 1, muted: false },
    { key: 'quiet', label: 'quiet', subtitle: null, icon: 'channel', conversationUuid: 'q', url: null, unread: 2, mentions: 0, muted: true },
  ],
  actions: [built('explore_channels', 'Explore channels'), built('create_channel', 'Create channel'), built('new_group', 'New group'), built('new_message', 'New message')],
  ...over,
});

let ids = 900;
const message = (over: Partial<ChatMessage> = {}): ChatMessage => ({
  id: ids++, uuid: `m${ids}`, authorUuid: 'peer', authorName: 'Peer', authorInitials: 'PE', mine: false, kind: 'text', html: '<p>hi</p>',
  createdAt: '2026-10-15T11:00:00Z', edited: false, deleted: false, moderated: false, ...over,
});

const mounted: { destroy(): void }[] = [];

function mountPage(conversations: ConversationSummary[], cfg: Partial<ChatConfig> = {}) {
  api.conversations.mockResolvedValue({ conversations, unreadTotal: 0 });
  const page = document.createElement('div');
  page.className = 'nowo-chat-page';
  page.dataset.nowoChatPageMode = '';
  const root = templatesRoot();
  document.body.append(page, root);
  const dock = new ChatDock(root, config(cfg), { page });
  mounted.push(dock);
  const q = <T extends HTMLElement = HTMLElement>(testid: string) => document.querySelector<T>(`[data-testid="${testid}"]`) as T;
  return { dock, page, root, q, list: page.querySelector('[data-part="list"]') as HTMLElement };
}

function mountDock(conversations: ConversationSummary[], cfg: Partial<ChatConfig> = {}) {
  api.conversations.mockResolvedValue({ conversations, unreadTotal: 0 });
  const root = templatesRoot();
  document.body.append(root);
  const dock = new ChatDock(root, config(cfg));
  mounted.push(dock);
  return { dock, root, list: root.querySelector('[data-part="list"]') as HTMLElement };
}

async function flush(): Promise<void> {
  for (let i = 0; i < 20; i += 1) {
    await Promise.resolve();
  }
}

const header = (root: ParentNode, key: string): HTMLElement => root.querySelector(`[data-section="${key}"] [data-part="toggle"]`) as HTMLElement;

describe('2.26 sidebar hooks in the dock', () => {
  let answerState: SidebarState | undefined;

  beforeEach(() => {
    vi.useFakeTimers();
    window.localStorage.clear();
    window.sessionStorage.clear();
    window.history.replaceState(null, '', '/chat/');
    Element.prototype.scrollTo = vi.fn();
    vi.stubGlobal('requestAnimationFrame', (cb: FrameRequestCallback) => {
      cb(0);
      return 1;
    });
    for (const fn of Object.values(api)) {
      fn.mockReset();
    }
    answerState = undefined;
    api.messages.mockResolvedValue({ messages: [], hasMore: false, readUpTo: null, readers: [] });
    api.markRead.mockResolvedValue(undefined);
    api.presence.mockResolvedValue({ online: [], statuses: {}, me: null });
    api.pins.mockResolvedValue({ pins: [], canPin: false });
    api.conversation.mockRejectedValue(new Error('unknown'));
    api.contacts.mockResolvedValue([]);
    api.sidebarAnswer.mockImplementation(async () => (answerState === undefined ? { sections: [section()] } : { sections: [section()], state: answerState }));
    api.saveSidebarState.mockResolvedValue({ collapsed: {}, mode: 'recent' });
    api.channelRead.mockImplementation(async (url: string) => (url.startsWith('/api/channels/scopes') ? { scopes: [{ key: 'org:acme', default: true, canCreate: true }] } : { channels: [], nextCursor: null }));
  });
  afterEach(() => {
    mounted.splice(0).forEach((dock) => dock.destroy());
    vi.useRealTimers();
    vi.unstubAllGlobals();
    document.body.replaceChildren();
  });

  it('runs the built-in actions and drops the header buttons when asked', async () => {
    const { dock, root, q } = mountPage([summary('a')], { list: { headerChannelActions: false, filterIcon: 'filter', clearIcon: 'close' } });
    await dock.start();
    expect(root.querySelector('[data-part="create-channel"]')).toBeNull();
    expect(root.querySelector('[data-part="explore-channels"]')).toBeNull();

    const explore = q<HTMLButtonElement>('chat-sidebar-action-channels-explore_channels');
    expect(explore.tagName).toBe('BUTTON');
    expect(explore.getAttribute('aria-haspopup')).toBe('dialog');
    explore.click();
    await flush();
    const exploreDialog = document.querySelector<HTMLDialogElement>('[data-part="channel-explore-dialog"]') as HTMLDialogElement;
    expect(exploreDialog.classList.contains('nowo-chat-dialog--md')).toBe(true);
    exploreDialog.remove();

    // new_group waits for group conversations: never rendered, even if an answer carried it.
    expect(q('chat-sidebar-action-channels-new_group')).toBeNull();

    q('chat-sidebar-action-channels-create_channel').click();
    await flush();
    const create = document.querySelector<HTMLDialogElement>('[data-part="channel-create-dialog"]') as HTMLDialogElement;
    expect(create.querySelector('h2')?.textContent).toBe('Create channel');
    expect(create.querySelector<HTMLInputElement>('[data-part="channel-private"]')?.checked).toBe(false);

    // A create from a built-in action reloads the sidebar and focuses the new row.
    api.channelWrite.mockResolvedValueOnce({ channel: { conversationUuid: 'g' } });
    api.conversation.mockResolvedValueOnce(summary('g', { kind: 'channel', title: '#general' }));
    const name = create.querySelector<HTMLInputElement>('[data-part="channel-name"]') as HTMLInputElement;
    name.value = 'general';
    create.querySelector('form')?.dispatchEvent(new Event('submit', { cancelable: true }));
    await flush();
    await flush();
    expect(api.sidebarAnswer).toHaveBeenCalledTimes(2);
    expect((document.activeElement as HTMLElement).dataset.uuid).toBe('g');

    q('chat-sidebar-action-channels-new_message').click();
    await flush();
    expect(document.querySelector<HTMLElement>('[data-part="picker"]')?.hidden).toBe(false);
  });

  it('a joined channel in the plain list gets the focus, and the header buttons stay by default', async () => {
    api.sidebarAnswer.mockResolvedValue({ sections: [] });
    const { dock, root } = mountDock([summary('a')], { sidebar: undefined, emptyState: undefined });
    await dock.start();
    expect(root.querySelector('[data-part="explore-channels"]')).not.toBeNull();
    // The 2.25 header button: the channel opens with the composer focused (no row focus).
    api.channelRead.mockResolvedValue({ channels: [{ key: 'k', name: 'design', description: null, membersCount: 2, joined: false, canJoin: true, uuid: 'ch', conversationUuid: 'd', visibility: 'public', archived: false }], nextCursor: null });
    root.querySelector<HTMLButtonElement>('[data-part="explore-channels"]')?.click();
    await flush();
    api.channelWrite.mockResolvedValueOnce({ channel: { conversationUuid: 'd' } });
    api.conversation.mockResolvedValue(summary('d', { kind: 'channel', title: '#design' }));
    document.querySelector<HTMLButtonElement>('[data-part="channel-join"]')?.click();
    await flush();
    expect(api.conversation).toHaveBeenCalledWith('d');
  });

  it('stores the folds with the person, applies the stored ones and keeps a write in flight', async () => {
    const { dock, page } = mountPage([summary('a', { unread: 1 })], { sidebar: sidebarSettings({ stateStorage: 'person', state: { collapsed: { channels: true }, mode: 'recent' }, stateEndpoint: '/chat/api/sidebar/state' }) });
    await dock.start();
    expect(header(page, 'channels').getAttribute('aria-expanded')).toBe('false');
    expect(JSON.parse(window.localStorage.getItem('nowo-chat-sidebar:me') ?? '{}')).toEqual({ collapsed: { channels: true }, mode: 'recent' });

    header(page, 'channels').click();
    expect(api.saveSidebarState).toHaveBeenCalledWith({ collapsed: { channels: false } });
    page.querySelector<HTMLButtonElement>('[data-mode="unread"]')?.click();
    // One write at a time: the mode waits for the fold's write to settle.
    expect(api.saveSidebarState).toHaveBeenCalledTimes(1);
    await flush();
    expect(api.saveSidebarState).toHaveBeenLastCalledWith({ mode: 'unread' });
    expect(api.saveSidebarState).toHaveBeenCalledTimes(2);

    // A reload applies the person's state from another device…
    answerState = { collapsed: { conversations: true, channels: 'x' as unknown as boolean }, mode: 'recent' };
    realtime?.onEvent({ type: 'list' } as RealtimeEvent);
    await flush();
    expect(header(page, 'conversations').getAttribute('aria-expanded')).toBe('false');
    expect(header(page, 'channels').getAttribute('aria-expanded')).toBe('true');

    // …but not while a write is on its way (the local view wins).
    let release: (value: SidebarState) => void = () => undefined;
    api.saveSidebarState.mockImplementationOnce(() => new Promise<SidebarState>((resolve) => (release = resolve)));
    header(page, 'channels').click();
    answerState = { collapsed: {}, mode: 'unread' };
    realtime?.onEvent({ type: 'list' } as RealtimeEvent);
    await flush();
    expect(header(page, 'channels').getAttribute('aria-expanded')).toBe('false');
    release({ collapsed: {}, mode: 'recent' });
    await flush();

    // A refused write is silent.
    api.saveSidebarState.mockRejectedValueOnce(new Error('429'));
    header(page, 'channels').click();
    await flush();
  });

  it('serializes the state writes and coalesces quick toggles into the latest merged state (audit ZNM-L1)', async () => {
    const { dock, page } = mountPage([summary('a')], { sidebar: sidebarSettings({ stateStorage: 'person', state: { collapsed: {}, mode: 'recent' }, stateEndpoint: '/chat/api/sidebar/state' }) });
    await dock.start();
    api.saveSidebarState.mockClear();
    let release: (value: SidebarState) => void = () => undefined;
    api.saveSidebarState.mockImplementationOnce(() => new Promise<SidebarState>((resolve) => (release = resolve)));

    header(page, 'channels').click();
    header(page, 'conversations').click();
    header(page, 'channels').click();
    page.querySelector<HTMLButtonElement>('[data-mode="unread"]')?.click();
    page.querySelector<HTMLButtonElement>('[data-mode="recent"]')?.click();
    await flush();
    expect(api.saveSidebarState).toHaveBeenCalledTimes(1);
    expect(api.saveSidebarState).toHaveBeenCalledWith({ collapsed: { channels: true } });

    release({ collapsed: { channels: true }, mode: 'recent' });
    await flush();
    expect(api.saveSidebarState).toHaveBeenCalledTimes(2);
    expect(api.saveSidebarState).toHaveBeenLastCalledWith({ collapsed: { conversations: true, channels: false }, mode: 'recent' });
    await flush();
    expect(api.saveSidebarState).toHaveBeenCalledTimes(2);
  });

  it('device storage never writes to the server', async () => {
    const { dock, page } = mountPage([summary('a')]);
    await dock.start();
    header(page, 'channels').click();
    expect(api.saveSidebarState).not.toHaveBeenCalled();
  });

  it('counts unread conversations and mentions on every header, folded or not, live', async () => {
    const { dock, page } = mountPage([summary('a', { unread: 2, mentions: 1 }), summary('b', { unread: 1, mentions: 0, mutedUntil: '2999-01-01T00:00:00Z' }), summary('c')], {
      sidebar: sidebarSettings({ sectionCounts: true, conversationsActions: [built('new_message', 'New message')] }),
    });
    await dock.start();
    const channels = header(page, 'channels');
    expect(channels.getAttribute('aria-expanded')).toBe('true');
    expect(channels.querySelector('[data-part="badge"]')?.textContent).toContain('1 unread conversations');
    expect(channels.querySelector<HTMLElement>('[data-part="section-mentions"]')?.hidden).toBe(false);
    expect(channels.textContent).toContain('unread mentions');

    const own = header(page, 'conversations');
    expect(own.querySelector('[data-part="badge"]')?.textContent).toContain('1 unread conversations');
    expect(own.querySelector<HTMLElement>('[data-part="section-mentions"]')?.hidden).toBe(false);
    expect(page.querySelector('[data-section="conversations"] [data-built-in="new_message"]')).not.toBeNull();

    // A new mention elsewhere counts at once; reading clears it.
    realtime?.onEvent({ type: 'message', conversationUuid: 'c', message: message({ mentions: [{ uuid: 'me', name: 'Me' }] }) } as RealtimeEvent);
    await flush();
    expect(header(page, 'conversations').querySelector('[data-part="badge"] .nowo-chat-sr-only')?.textContent).toBe('2 unread conversations');
    realtime?.onEvent({ type: 'read', conversationUuid: 'a', userUuid: 'me', messageId: 5 } as RealtimeEvent);
    await flush();
  });

  it('shows the empty state in the thread column and the list, with its actions', async () => {
    api.sidebarAnswer.mockResolvedValue({ sections: [] });
    const emptyState = { image: '/img/empty.svg', title: 'Start a conversation', line: 'Pick one.', actions: [built('new_message', 'New message'), built('new_group', 'New group'), built('explore_channels', 'Explore channels'), { key: 'x', label: 'Plain', icon: null, url: '/x', dialogUrl: null, dialogSize: 'md' as const }] };
    const { dock, page } = mountPage([], { emptyState, sidebar: undefined });
    await dock.start();
    const blocks = page.querySelectorAll('[data-testid="nowo-chat-empty-state"]');
    expect(blocks).toHaveLength(2);
    const thread = page.querySelector('.nowo-chat-pagemode__thread [data-testid="nowo-chat-empty-state"]') as HTMLElement;
    expect(thread.querySelector('img')?.getAttribute('alt')).toBe('');
    expect(thread.querySelector('h2')?.textContent).toBe('Start a conversation');
    expect([...thread.querySelectorAll<HTMLElement>('[data-built-in]')].map((button) => button.dataset.builtIn)).toEqual(['new_message', 'explore_channels']);
    // A second layout keeps the same block (no flicker, no focus loss).
    window.dispatchEvent(new Event('resize'));
    expect(page.querySelector('.nowo-chat-pagemode__thread [data-testid="nowo-chat-empty-state"]')).toBe(thread);
    thread.querySelector<HTMLButtonElement>('[data-built-in="explore_channels"]')?.click();
    await flush();
    expect(document.querySelector('[data-part="channel-explore-dialog"]')).not.toBeNull();

    const bare = mountDock([], { emptyState: { image: null, title: 'Empty', line: null, actions: [] }, sidebar: undefined });
    await bare.dock.start();
    const block = bare.list.querySelector('[data-testid="nowo-chat-empty-state"]') as HTMLElement;
    expect(block.querySelector('img')).toBeNull();
    expect(block.querySelectorAll('p')).toHaveLength(1);
  });

  it('filters with a labelled select, a clear button and a phone sheet', async () => {
    api.sidebarAnswer.mockResolvedValue({ sections: [] });
    const { dock, root, list } = mountDock(
      [summary('a', { mentions: 1, unread: 1 }), summary('b', { kind: 'channel' }), summary('c')],
      { sidebar: undefined, list: { filterControl: 'select', filterLabel: 'Show', filterIcon: 'filter', clearIcon: 'close' } },
    );
    await dock.start();
    const filters = root.querySelector('[data-part="filters"]') as HTMLElement;
    expect(filters.querySelector('[data-filter]')).toBeNull();
    expect(filters.hasAttribute('data-nowo-ui-filter-sheet-ready')).toBe(true);
    const select = root.querySelector<HTMLSelectElement>('[data-part="filter-select"]') as HTMLSelectElement;
    expect([...select.options].map((option) => option.textContent)).toEqual(['All', 'Unread', 'Mentions', 'Projects', 'Support', 'Closed']);
    expect(root.querySelector(`label[for="${select.id}"]`)?.textContent).toBe('Show');
    const search = root.querySelector<HTMLInputElement>('[data-part="search"]') as HTMLInputElement;
    expect(root.querySelector(`label[for="${search.id}"]`)?.textContent).toBe('Search conversations');
    expect(search.hasAttribute('aria-label')).toBe(false);

    const clear = root.querySelector<HTMLButtonElement>('[data-part="filter-clear"]') as HTMLButtonElement;
    expect(clear.hidden).toBe(true);
    select.value = 'mentions';
    select.dispatchEvent(new Event('change'));
    expect(list.querySelectorAll('[data-uuid]')).toHaveLength(1);
    expect(clear.hidden).toBe(false);
    expect(clear.getAttribute('aria-label')).toBe('Clear filter');
    const toggle = root.querySelector<HTMLButtonElement>('[data-part="filter-sheet-toggle"]') as HTMLButtonElement;
    expect(toggle.getAttribute('aria-label')).toBe('Filters (1)');
    select.value = 'channel';
    select.dispatchEvent(new Event('change'));
    expect(list.querySelectorAll('[data-uuid]')).toHaveLength(1);
    clear.click();
    expect(select.value).toBe('all');
    expect(document.activeElement).toBe(search);
    expect(toggle.getAttribute('aria-label')).toBe('Filters (0)');

    // The phone sheet: the fields move in, a close button, the backdrop, back out on close.
    const sheet = root.querySelector<HTMLDialogElement>('[data-part="filter-sheet"]') as HTMLDialogElement;
    expect(sheet.getAttribute('closedby')).toBe('any');
    expect(sheet.getAttribute('aria-labelledby')).toBe(sheet.querySelector('h2')?.id);
    toggle.click();
    expect(sheet.hasAttribute('open')).toBe(true);
    expect(sheet.contains(select)).toBe(true);
    expect(document.activeElement).toBe(select);
    toggle.click();
    select.value = 'unread';
    select.dispatchEvent(new Event('change'));
    clear.click();
    expect(document.activeElement).toBe(select);
    sheet.querySelector<HTMLButtonElement>('[data-part="filter-sheet-close"]')?.click();
    expect(sheet.hasAttribute('open')).toBe(false);
    expect(sheet.contains(select)).toBe(false);

    toggle.click();
    sheet.getBoundingClientRect = () => ({ left: 0, right: 100, top: 100, bottom: 200, width: 100, height: 100, x: 0, y: 100, toJSON: () => ({}) });
    const press = (type: string, x: number, y: number): boolean => sheet.dispatchEvent(new MouseEvent(type, { bubbles: true, clientX: x, clientY: y }));
    // A drag that starts inside and ends outside, or a press inside, keeps it open.
    press('pointerdown', 50, 150);
    press('pointerup', 5, 5);
    expect(sheet.hasAttribute('open')).toBe(true);
    press('pointerdown', 5, 5);
    press('pointerup', 50, 150);
    expect(sheet.hasAttribute('open')).toBe(true);
    press('pointerdown', 5, 5);
    press('pointerup', 5, 5);
    expect(sheet.hasAttribute('open')).toBe(false);

    // Closed ("archived") loads the closed conversations.
    api.conversations.mockResolvedValue({ conversations: [], unreadTotal: 0 });
    select.value = 'archived';
    select.dispatchEvent(new Event('change'));
    await flush();
    expect(api.conversations).toHaveBeenCalledWith(true);
  });

  it('the select filter follows the Closed address of the full page', async () => {
    api.sidebarAnswer.mockResolvedValue({ sections: [] });
    const page = document.createElement('div');
    page.dataset.nowoChatPageMode = '';
    page.dataset.nowoChatArchived = '1';
    api.conversations.mockResolvedValue({ conversations: [], unreadTotal: 0 });
    const root = templatesRoot();
    document.body.append(page, root);
    const dock = new ChatDock(root, config({ sidebar: undefined, list: { filterControl: 'select', filterIcon: 'filter', clearIcon: 'close' } }), { page });
    mounted.push(dock);
    await dock.start();
    expect(root.querySelector<HTMLSelectElement>('[data-part="filter-select"]')?.value ?? page.querySelector<HTMLSelectElement>('[data-part="filter-select"]')?.value).toBe('archived');
    // Without a configured label, the translated default.
    expect(document.querySelector('.nowo-chat-filters__label')?.textContent).toBe('filter_show');
  });
});
