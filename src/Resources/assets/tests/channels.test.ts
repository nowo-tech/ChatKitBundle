import { afterEach, describe, expect, it, vi } from 'vitest';
import { ChatApiError } from '../src/api';
import { channelError, channelUrl, MAX_HOST_LINKS, membersBody, memberPicker, openChannelSettings, openCreateChannelDialog, openDeletedChannels, openExploreChannels, renderHostLinks, type ChannelsHost } from '../src/channels';
import type { ChannelEndpoints, ChannelView, ExploreChannel, TrashedChannel } from '../src/types';

const endpoints: ChannelEndpoints = {
  scopes: '/api/channels/scopes',
  create: '/api/channels',
  people: '/api/channels/people',
  groups: '/api/channels/groups',
  channel: '/api/channels/__uuid__',
  archive: '/api/channels/__uuid__/archive',
  leave: '/api/channels/__uuid__/leave',
  members: '/api/channels/__uuid__/members',
  member: '/api/channels/__uuid__/members/__rule__',
  role: '/api/channels/__uuid__/members/__rule__/role',
  explore: '/api/channels',
  join: '/api/channels/__uuid__/join',
};
const i18n: Record<string, string> = { channel_error_unknown: 'Oops', channel_error_name_taken: 'Taken', channel_error_invalid_name: 'Bad name', channel_create: 'Create channel', channel_archive: 'Archive', channel_unarchive: 'Unarchive', close: 'Close' };

const view = (over: Partial<ChannelView> = {}): ChannelView => ({
  uuid: 'ch-1',
  key: 'chatkit:ch-1',
  conversationUuid: 'c-1',
  name: 'Design',
  description: null,
  visibility: 'public',
  archived: false,
  archivedAt: null,
  archivedBy: null,
  scope: 'org:acme',
  version: 1,
  membersCount: 2,
  myRole: 'admin',
  permissions: { manage: true, archive: true, leave: true, addMembers: true },
  ...over,
});

/** A fake API answering by URL. */
function fakeHost(channel: ChannelView = view()): { host: ChannelsHost; writes: unknown[][] } {
  const writes: unknown[][] = [];
  const read = vi.fn(async (url: string): Promise<unknown> => {
    if (url.startsWith('/api/channels/scopes')) {
      return { scopes: [{ key: 'org:acme', default: true, canCreate: true }] };
    }
    if (url.startsWith('/api/channels/people')) {
      return { people: [{ uuid: 'u-2', name: 'Luis', initials: 'L', avatarUrl: null }] };
    }
    if (url.startsWith('/api/channels/groups')) {
      return url.includes('parentType=project')
        ? { groups: [{ type: 'project_role', id: 'atlas:dev', label: 'Developers', memberCount: 2, icon: null, hasChildren: false, assignable: true }] }
        : { groups: [{ type: 'project', id: 'atlas', label: 'Atlas', memberCount: null, icon: null, hasChildren: true, assignable: false }] };
    }
    if (url.endsWith('/members')) {
      return { rules: [{ ruleId: 'r-1', kind: 'user', role: 'admin', addedAt: '', user: { uuid: 'u-1', name: 'Ana', initials: 'A', avatarUrl: null } }, { ruleId: 'r-2', kind: 'group', role: 'member', addedAt: '', group: { type: 'user_group', id: 'design', label: null, memberCount: null } }], next: null };
    }
    return { channel };
  });
  const write = vi.fn(async (...args: unknown[]): Promise<unknown> => {
    writes.push(args);
    return { channel };
  });
  return { host: { api: { channelRead: read as never, channelWrite: write as never }, endpoints, i18n }, writes };
}

const part = (root: ParentNode, name: string): HTMLElement => {
  const element = root.querySelector<HTMLElement>(`[data-part="${name}"]`);
  if (element === null) {
    throw new Error(`missing ${name}`);
  }
  return element;
};

/** 2.39: answers the open confirmation modal (accept or cancel); fails when none is open. */
const answer = async (accept: boolean): Promise<void> => {
  await vi.waitFor(() => expect(document.querySelector('[data-part="confirm-dialog"]')).not.toBeNull());
  const modal = document.querySelector('[data-part="confirm-dialog"]') as HTMLElement;
  part(modal, accept ? 'confirm-accept' : 'dialog-cancel').click();
};

describe('2.26 Explore filter bar', () => {
  afterEach(() => {
    document.body.replaceChildren();
    vi.restoreAllMocks();
  });

  const row = (over: Partial<ExploreChannel> = {}): ExploreChannel => ({ key: 'k', name: 'design', description: null, membersCount: 2, joined: false, canJoin: true, uuid: 'ch', conversationUuid: 'c', visibility: 'public', archived: false, ...over });

  it('filters by account and archived, clears, pages of 25, icon-only buttons', async () => {
    const urls: string[] = [];
    const read = vi.fn(async (url: string): Promise<unknown> => {
      urls.push(url);
      return url.includes('facets=1') ? { channels: [row()], nextCursor: 'n', scopes: [{ key: 'org:acme', label: 'Acme' }, { key: 'org:beta', label: 'Beta' }] } : { channels: [row({ key: 'k2', name: 'ops' })], nextCursor: null };
    });
    const icon = vi.fn((_name: string, _size?: number): Element => document.createElementNS('http://www.w3.org/2000/svg', 'svg'));
    const host: ChannelsHost = { api: { channelRead: read as never, channelWrite: vi.fn() as never }, endpoints, i18n: { ...i18n, channel_explore_all_accounts: 'All accounts', channel_explore_filter: 'Filter', channel_explore_clear: 'Clear' }, icon };
    const dialog = openExploreChannels(host, null, vi.fn(), { filterBar: true, filterIcon: 'funnel', clearIcon: 'x' });
    expect(dialog.classList.contains('nowo-chat-dialog--wide')).toBe(true);
    await vi.waitFor(() => expect(dialog.querySelectorAll('[data-part="channel-explore-row"]')).toHaveLength(1));
    expect(urls[0]).toBe('/api/channels?archived=0&limit=25&facets=1');
    expect(icon).toHaveBeenCalledWith('funnel', 16);
    expect(icon).toHaveBeenCalledWith('x', 16);
    const account = part(dialog, 'channel-explore-account') as HTMLSelectElement;
    expect(part(dialog, 'channel-explore-account-field').hidden).toBe(false);
    expect([...account.options].map((option) => option.textContent)).toEqual(['All accounts', 'Acme', 'Beta']);
    expect(part(dialog, 'channel-explore-filter').getAttribute('aria-label')).toBe('Filter');
    expect(part(dialog, 'channel-explore-clear').getAttribute('aria-label')).toBe('Clear');

    // The next page sends no facets again.
    part(dialog, 'channel-explore-more').click();
    await vi.waitFor(() => expect(urls).toHaveLength(2));
    expect(urls[1]).toBe('/api/channels?cursor=n&archived=0&limit=25');

    account.value = 'org:beta';
    account.dispatchEvent(new Event('change'));
    await vi.waitFor(() => expect(urls).toHaveLength(3));
    expect(urls[2]).toBe('/api/channels?scope=org%3Abeta&archived=0&limit=25');
    const archived = part(dialog, 'channel-explore-archived') as HTMLInputElement;
    archived.checked = true;
    archived.dispatchEvent(new Event('change'));
    await vi.waitFor(() => expect(urls).toHaveLength(4));
    expect(urls[3]).toContain('archived=1');
    (part(dialog, 'channel-explore-search') as HTMLInputElement).value = 'ops';
    part(dialog, 'channel-explore-filters').dispatchEvent(new Event('submit', { cancelable: true }));
    await vi.waitFor(() => expect(urls).toHaveLength(5));
    expect(urls[4]).toBe('/api/channels?q=ops&scope=org%3Abeta&archived=1&limit=25');
    part(dialog, 'channel-explore-clear').click();
    await vi.waitFor(() => expect(urls).toHaveLength(6));
    expect(urls[5]).toBe('/api/channels?archived=0&limit=25');
    expect(document.activeElement).toBe(part(dialog, 'channel-explore-search'));
  });

  it('hides the Account select with one scope and falls back to glyphs without icons', async () => {
    const read = vi.fn(async (): Promise<unknown> => ({ channels: [], nextCursor: null, scopes: [{ key: 'org:acme', label: 'Acme' }] }));
    const dialog = openExploreChannels({ api: { channelRead: read as never, channelWrite: vi.fn() as never }, endpoints, i18n }, null, vi.fn(), { filterBar: true });
    await vi.waitFor(() => expect(read).toHaveBeenCalled());
    await vi.waitFor(() => expect(part(dialog, 'channel-explore-account-field').hidden).toBe(true));
    expect(part(dialog, 'channel-explore-filter').textContent).toBe('⏎');
    expect(part(dialog, 'channel-explore-clear').textContent).toBe('×');
  });

});

describe('ChatKit-owned channels (2.19)', () => {
  afterEach(() => {
    document.body.replaceChildren();
    vi.restoreAllMocks();
  });

  it('fills URLs, bodies and errors', () => {
    expect(channelUrl(endpoints.role, 'a b', 'r/1')).toBe('/api/channels/a%20b/members/r%2F1/role');
    expect(membersBody([{ key: 'u:1', label: 'A', person: '1' }, { key: 'g', label: 'G', group: { type: 't', id: 'i' } }])).toEqual({ people: [{ uuid: '1' }], groups: [{ type: 't', id: 'i' }] });
    expect(channelError(i18n, new ChatApiError(409, 'name_taken'))).toBe('Taken');
    expect(channelError(i18n, new ChatApiError(409, 'other'))).toBe('Oops');
    expect(channelError(i18n, new Error('x'))).toBe('Oops');
  });

  it('picks people and groups in two levels', async () => {
    const { host } = fakeHost();
    const picker = memberPicker(host, { scope: 'org:acme' }, 'p');
    document.body.append(picker.element);
    await vi.waitFor(() => expect(picker.element.querySelectorAll('[data-part="channel-person"]')).toHaveLength(1));
    part(picker.element, 'channel-person').click();
    await vi.waitFor(() => expect(picker.element.querySelectorAll('[data-part="channel-group-open"]')).toHaveLength(1));
    expect(picker.element.querySelector('[data-part="channel-group-add"]')).toBeNull();
    part(picker.element, 'channel-group-open').click();
    await vi.waitFor(() => expect(picker.element.querySelectorAll('[data-part="channel-group-add"]')).toHaveLength(1));
    part(picker.element, 'channel-group-add').click();
    expect(picker.picked().map((item) => item.label)).toEqual(['Luis', 'Developers']);
    (picker.element.querySelector('.nowo-chat-channel__chip-remove') as HTMLButtonElement).click();
    expect(picker.picked()).toHaveLength(1);
    part(picker.element, 'channel-group-back').click();
    picker.clear();
    expect(picker.picked()).toHaveLength(0);
    vi.useFakeTimers();
    const search = part(picker.element, 'channel-member-search') as HTMLInputElement;
    search.value = 'lu';
    search.dispatchEvent(new Event('input'));
    vi.advanceTimersByTime(300);
    vi.useRealTimers();
    expect(host.api.channelRead).toHaveBeenCalledWith('/api/channels/people?scope=org%3Aacme&q=lu');
  });

  it('creates a channel with one key and reports refusals', async () => {
    const { host, writes } = fakeHost();
    const done = vi.fn();
    const dialog = await openCreateChannelDialog(host, null, done);
    const form = dialog.querySelector('form') as HTMLFormElement;
    form.dispatchEvent(new Event('submit', { cancelable: true }));
    expect(part(dialog, 'channel-status').textContent).toBe('Bad name');
    (part(dialog, 'channel-name') as HTMLInputElement).value = 'Design';
    (part(dialog, 'channel-private') as HTMLInputElement).checked = true;
    vi.mocked(host.api.channelWrite).mockRejectedValueOnce(new ChatApiError(409, 'name_taken'));
    form.dispatchEvent(new Event('submit', { cancelable: true }));
    await vi.waitFor(() => expect(part(dialog, 'channel-status').textContent).toBe('Taken'));
    form.dispatchEvent(new Event('submit', { cancelable: true }));
    await vi.waitFor(() => expect(done).toHaveBeenCalledOnce());
    const calls = vi.mocked(host.api.channelWrite).mock.calls;
    expect(writes).toHaveLength(1);
    expect(calls[1]?.[2]).toMatchObject({ name: 'Design', visibility: 'private', scope: 'org:acme', members: { people: [], groups: [] } });
    expect(calls[1]?.[3]).toBe(calls[0]?.[3]);
  });

  it('manages a channel: save, members, role, remove, archive and leave', async () => {
    const { host, writes } = fakeHost();
    const changed = vi.fn();
    const native = vi.spyOn(window, 'confirm');
    const dialog = await openChannelSettings(host, 'ch-1', null, changed, true);
    expect(dialog.querySelectorAll('[data-part="channel-member"]')).toHaveLength(2);
    (dialog.querySelector('[data-part="channel-details"]') as HTMLFormElement).dispatchEvent(new Event('submit', { cancelable: true }));
    await vi.waitFor(() => expect(writes[0]?.[0]).toBe('PATCH'));
    part(dialog, 'channel-role').click();
    await vi.waitFor(() => expect(writes[1]?.[2]).toEqual({ role: 'member' }));
    (dialog.querySelectorAll<HTMLButtonElement>('[data-part="channel-remove"]')[1] as HTMLButtonElement).click();
    await vi.waitFor(() => expect(writes[2]?.[1]).toBe('/api/channels/ch-1/members/r-2'));
    part(dialog, 'channel-add-members').click();
    expect(writes).toHaveLength(3);
    await vi.waitFor(() => expect(dialog.querySelectorAll('[data-part="channel-person"]')).toHaveLength(1));
    part(dialog, 'channel-person').click();
    part(dialog, 'channel-add-members').click();
    await vi.waitFor(() => expect(writes[3]?.[0]).toBe('POST'));
    part(dialog, 'channel-archive').click();
    await answer(true);
    await vi.waitFor(() => expect(writes[4]?.[1]).toBe('/api/channels/ch-1/archive'));
    vi.mocked(host.api.channelWrite).mockRejectedValueOnce(new ChatApiError(409, 'last_admin'));
    part(dialog, 'channel-leave').click();
    await answer(true);
    await vi.waitFor(() => expect(part(dialog, 'channel-status').textContent).toBe('Oops'));
    part(dialog, 'channel-leave').click();
    await answer(true);
    await vi.waitFor(() => expect(changed).toHaveBeenCalled());
    expect(native).not.toHaveBeenCalled();
  });

  it('unarchives without asking (2.39)', async () => {
    const { host, writes } = fakeHost(view({ archived: true }));
    const dialog = await openChannelSettings(host, 'ch-1', null, vi.fn());
    part(dialog, 'channel-archive').click();
    await vi.waitFor(() => expect(writes[0]).toEqual(['DELETE', '/api/channels/ch-1/archive', {}]));
    expect(document.querySelector('[data-part="confirm-dialog"]')).toBeNull();
  });

  it('shows a refused save on its field and keeps the typed text (2.39, spec 024)', async () => {
    const { host } = fakeHost();
    host.i18n = { ...i18n, channel_error_name_taken_archived: 'Archived holds it', channel_error_description_length: 'Too long', channel_error_visibility_forbidden: 'No public', channel_error_channel_conflict: 'Changed' };
    const changed = vi.fn();
    const dialog = await openChannelSettings(host, 'ch-1', null, changed);
    const name = part(dialog, 'channel-name') as HTMLInputElement;
    const form = dialog.querySelector('[data-part="channel-details"]') as HTMLFormElement;
    const write = vi.mocked(host.api.channelWrite);
    name.value = 'old-name';
    write.mockRejectedValueOnce(new ChatApiError(409, 'name_taken', '', null, null, { similarTo: 'old-name', archived: true }));
    form.dispatchEvent(new Event('submit', { cancelable: true }));
    await vi.waitFor(() => expect(part(dialog, 'channel-name-error').textContent).toBe('Archived holds it'));
    expect(part(dialog, 'channel-name-error').hidden).toBe(false);
    expect(name.getAttribute('aria-invalid')).toBe('true');
    expect(name.getAttribute('aria-describedby')).toBe(part(dialog, 'channel-name-error').id);
    expect(document.activeElement).toBe(name);
    expect(name.value).toBe('old-name');
    expect(changed).not.toHaveBeenCalled();

    // Without `archived` (the holder is not visible): the generic sentence.
    write.mockRejectedValueOnce(new ChatApiError(409, 'name_taken'));
    form.dispatchEvent(new Event('submit', { cancelable: true }));
    await vi.waitFor(() => expect(part(dialog, 'channel-name-error').textContent).toBe('Taken'));

    const cases: [string, string, string][] = [
      ['invalid_name', 'channel-name-error', 'Bad name'],
      ['description_length', 'channel-description-error', 'Too long'],
      ['visibility_forbidden', 'channel-private-error', 'No public'],
      ['channel_conflict', 'channel-details-error', 'Changed'],
    ];
    for (const [code, where, text] of cases) {
      write.mockRejectedValueOnce(new ChatApiError(code === 'channel_conflict' ? 409 : 422, code));
      form.dispatchEvent(new Event('submit', { cancelable: true }));
      await vi.waitFor(() => expect(part(dialog, where).textContent).toBe(text));
      expect(dialog.querySelectorAll('.nowo-chat-channel__field-error:not([hidden])')).toHaveLength(1);
    }
    expect((part(dialog, 'channel-save') as HTMLButtonElement).disabled).toBe(false);

    // A save that passes clears the errors and refreshes.
    form.dispatchEvent(new Event('submit', { cancelable: true }));
    await vi.waitFor(() => expect(changed).toHaveBeenCalledOnce());
    expect(dialog.querySelectorAll('.nowo-chat-channel__field-error:not([hidden])')).toHaveLength(0);
    expect(name.getAttribute('aria-invalid')).toBe('false');
  });

  it('survives failing pickers, refused actions and a cancelled leave or archive', async () => {
    const { host } = fakeHost();
    const read = vi.mocked(host.api.channelRead);
    const picker = memberPicker({ ...host, api: { ...host.api, channelRead: vi.fn().mockRejectedValue(new Error('down')) as never } }, { channel: 'ch-1' }, 'x');
    await vi.waitFor(() => expect(picker.element.querySelectorAll('li')).toHaveLength(0));
    const dialog = await openChannelSettings(host, 'ch-1', null, vi.fn());
    vi.mocked(host.api.channelWrite).mockRejectedValueOnce(new ChatApiError(409, 'channel_conflict'));
    (dialog.querySelector('[data-part="channel-details"]') as HTMLFormElement).dispatchEvent(new Event('submit', { cancelable: true }));
    await vi.waitFor(() => expect(part(dialog, 'channel-details-error').textContent).toBe('Oops'));
    vi.mocked(host.api.channelWrite).mockRejectedValueOnce(new ChatApiError(409, 'last_admin'));
    part(dialog, 'channel-role').click();
    await vi.waitFor(() => expect(part(dialog, 'channel-status').textContent).toBe('Oops'));
    const confirm = vi.spyOn(window, 'confirm');
    const before = vi.mocked(host.api.channelWrite).mock.calls.length;
    part(dialog, 'channel-leave').click();
    await answer(false);
    part(dialog, 'channel-archive').click();
    await answer(false);
    await vi.waitFor(() => expect(document.querySelector('[data-part="confirm-dialog"]')).toBeNull());
    expect(vi.mocked(host.api.channelWrite).mock.calls.length).toBe(before);
    expect(confirm).not.toHaveBeenCalled();
    expect(read).toHaveBeenCalled();
  });

  it('shows a read-only view to a member and the archived banner', async () => {
    const { host } = fakeHost(view({ myRole: 'member', archived: true, description: 'About', permissions: { manage: false, archive: false, leave: true, addMembers: false } }));
    const dialog = await openChannelSettings(host, 'ch-1', null, vi.fn());
    expect((part(dialog, 'channel-name') as HTMLInputElement).disabled).toBe(true);
    expect(part(dialog, 'channel-archived').hidden).toBe(false);
    expect(part(dialog, 'channel-adding').hidden).toBe(true);
    expect(part(dialog, 'channel-archive').hidden).toBe(true);
    expect(dialog.querySelector('[data-part="channel-remove"]')).toBeNull();
  });

  it('keeps an archived channel read only for an admin until it is unarchived (2.19.1)', async () => {
    const { host } = fakeHost(view({ archived: true }));
    const dialog = await openChannelSettings(host, 'ch-1', null, vi.fn());
    expect((part(dialog, 'channel-name') as HTMLInputElement).disabled).toBe(true);
    expect((part(dialog, 'channel-save') as HTMLButtonElement).disabled).toBe(true);
    expect(part(dialog, 'channel-archive').textContent).not.toBe('');
  });

  it('creates only private channels where the host allows no public one, and keeps them private (2.22)', async () => {
    const { host } = fakeHost(view({ visibility: 'private', permissions: { manage: true, archive: true, leave: true, addMembers: true, makePublic: false } }));
    vi.mocked(host.api.channelRead).mockResolvedValueOnce({ scopes: [{ key: 'org:acme', default: true, canCreate: true, canCreatePublic: false }] });
    const created = await openCreateChannelDialog({ ...host, i18n: { ...i18n, channel_private_required: 'Private only' } }, null, vi.fn());
    const isPrivate = part(created, 'channel-private') as HTMLInputElement;
    expect([isPrivate.checked, isPrivate.disabled]).toEqual([true, true]);
    expect(part(created, 'channel-private-hint').textContent).toBe('Private only');
    created.remove();
    const settings = await openChannelSettings(host, 'ch-1', null, vi.fn());
    await vi.waitFor(() => expect((part(settings, 'channel-private') as HTMLInputElement).disabled).toBe(true));
    expect((part(settings, 'channel-name') as HTMLInputElement).disabled).toBe(false);
  });

  it('lets an admin make a private channel public when allowed (2.22)', async () => {
    const { host } = fakeHost(view({ visibility: 'private', permissions: { manage: true, archive: true, leave: true, addMembers: true, makePublic: true } }));
    const created = await openCreateChannelDialog(host, null, vi.fn());
    expect((part(created, 'channel-private') as HTMLInputElement).disabled).toBe(false);
    created.remove();
    const settings = await openChannelSettings(host, 'ch-1', null, vi.fn());
    await vi.waitFor(() => expect((part(settings, 'channel-private') as HTMLInputElement).checked).toBe(true));
    expect((part(settings, 'channel-private') as HTMLInputElement).disabled).toBe(false);
  });

  describe('Explore channels (2.21)', () => {
    const row = (over: Partial<ExploreChannel> = {}): ExploreChannel => ({
      key: 'chatkit:ch-1',
      name: 'Design',
      description: null,
      membersCount: 3,
      joined: false,
      canJoin: true,
      uuid: 'ch-1',
      conversationUuid: 'c-1',
      visibility: 'public',
      archived: false,
      ...over,
    });
    const exploreHost = (pages: Record<string, unknown>, write: (...args: unknown[]) => Promise<unknown>): ChannelsHost => ({
      api: {
        channelRead: vi.fn(async (url: string): Promise<unknown> => {
          const page = pages[url];
          if (page === undefined) {
            throw new ChatApiError(400, 'invalid_cursor');
          }
          return page;
        }) as never,
        channelWrite: vi.fn(write) as never,
      },
      endpoints,
      i18n: { ...i18n, channel_explore_empty: 'Nothing', channel_members_count: '%count% members', channel_join: 'Join', channel_open: 'Open' },
    });

    it('lists, pages, joins and opens channels', async () => {
      const pages = {
        '/api/channels': { channels: [row(), row({ name: 'Board', uuid: 'ch-2', conversationUuid: 'c-2', joined: true, canJoin: false, visibility: 'private', archived: true, description: 'Secret' })], nextCursor: 'n1' },
        '/api/channels?cursor=n1': { channels: [row({ name: 'Host', uuid: null, conversationUuid: null, canJoin: false, visibility: null, membersCount: 1000, membersCountCapped: true })], nextCursor: null },
      };
      const host = exploreHost(pages, async () => ({ channel: view({ conversationUuid: 'c-1' }) }));
      const open = vi.fn();
      const dialog = openExploreChannels(host, null, open);
      expect(dialog.getAttribute('closedby')).toBe('any');
      await vi.waitFor(() => expect(dialog.querySelectorAll('[data-part="channel-explore-row"]')).toHaveLength(2));
      expect(part(dialog, 'channel-badge-private').textContent).not.toBe('');
      expect(part(dialog, 'channel-badge-archived').textContent).not.toBe('');
      expect(dialog.textContent).toContain('3 members');
      expect(dialog.textContent).toContain('Secret');
      const more = part(dialog, 'channel-explore-more');
      expect(more.hidden).toBe(false);
      more.click();
      await vi.waitFor(() => expect(dialog.querySelectorAll('[data-part="channel-explore-row"]')).toHaveLength(3));
      expect(more.hidden).toBe(true);
      expect(dialog.textContent).toContain('1000+ members');
      // A host row (no uuid) offers neither Join nor Open.
      expect(dialog.querySelectorAll('[data-part="channel-join"]')).toHaveLength(1);
      expect(dialog.querySelectorAll('[data-part="channel-open"]')).toHaveLength(1);
      part(dialog, 'channel-join').click();
      await vi.waitFor(() => expect(open).toHaveBeenCalledWith('c-1'));
      expect(vi.mocked(host.api.channelWrite).mock.calls[0]?.slice(0, 3)).toEqual(['POST', '/api/channels/ch-1/join', {}]);
    });

    it('opens a joined channel, searches, shows the empty state and refusals', async () => {
      const pages = {
        '/api/channels': { channels: [row({ joined: true, canJoin: false })], nextCursor: null },
        '/api/channels?q=zz': { channels: [], nextCursor: null },
      };
      const host = exploreHost(pages, async () => {
        throw new ChatApiError(404, 'not_found');
      });
      const open = vi.fn();
      const dialog = openExploreChannels(host, null, open);
      await vi.waitFor(() => expect(dialog.querySelector('[data-part="channel-open"]')).not.toBeNull());
      part(dialog, 'channel-open').click();
      expect(open).toHaveBeenCalledWith('c-1');

      const second = openExploreChannels(exploreHost({ '/api/channels': { channels: [row()], nextCursor: null }, '/api/channels?q=zz': { channels: [], nextCursor: null } }, async () => {
        throw new ChatApiError(404, 'not_found');
      }), null, open);
      await vi.waitFor(() => expect(second.querySelector('[data-part="channel-join"]')).not.toBeNull());
      const join = part(second, 'channel-join') as HTMLButtonElement;
      join.click();
      await vi.waitFor(() => expect(join.disabled).toBe(false));
      expect(part(second, 'channel-status').textContent).toBe('Oops');

      vi.useFakeTimers();
      const search = part(second, 'channel-explore-search') as HTMLInputElement;
      search.value = 'zz';
      search.dispatchEvent(new Event('input'));
      search.dispatchEvent(new Event('input'));
      vi.advanceTimersByTime(300);
      vi.useRealTimers();
      await vi.waitFor(() => expect(part(second, 'channel-status').textContent).toBe('Nothing'));
      expect(second.querySelectorAll('[data-part="channel-explore-row"]')).toHaveLength(0);

      search.value = 'broken';
      vi.useFakeTimers();
      search.dispatchEvent(new Event('input'));
      vi.advanceTimersByTime(300);
      vi.useRealTimers();
      await vi.waitFor(() => expect(part(second, 'channel-status').textContent).toBe('Oops'));
    });

    it('drops the answer of an older search', async () => {
      let release: (value: unknown) => void = () => undefined;
      const slow = new Promise((resolve) => {
        release = resolve;
      });
      const host: ChannelsHost = {
        api: {
          channelRead: vi.fn(async (url: string): Promise<unknown> => (url === '/api/channels' ? slow : { channels: [row({ name: 'Fresh' })], nextCursor: null })) as never,
          channelWrite: vi.fn() as never,
        },
        endpoints,
        i18n,
      };
      const dialog = openExploreChannels(host, null, vi.fn());
      vi.useFakeTimers();
      const search = part(dialog, 'channel-explore-search') as HTMLInputElement;
      search.value = 'fresh';
      search.dispatchEvent(new Event('input'));
      vi.advanceTimersByTime(300);
      vi.useRealTimers();
      await vi.waitFor(() => expect(dialog.textContent).toContain('#Fresh'));
      release({ channels: [row({ name: 'Stale' })], nextCursor: null });
      await new Promise((resolve) => setTimeout(resolve, 0));
      expect(dialog.textContent).not.toContain('#Stale');
    });
  });
});

describe('Delete channel and Deleted channels (2.40, spec 025)', () => {
  afterEach(() => {
    document.body.replaceChildren();
    vi.restoreAllMocks();
  });

  const typeName = async (name: string): Promise<void> => {
    await vi.waitFor(() => expect(document.querySelector('[data-part="confirm-type"]')).not.toBeNull());
    const field = document.querySelector('[data-part="confirm-type"]') as HTMLInputElement;
    field.value = name;
    field.dispatchEvent(new Event('input'));
  };

  it('shows Delete only with the right, asks for the name and closes the window after the delete', async () => {
    const hidden = fakeHost(view());
    const plain = await openChannelSettings(hidden.host, 'ch-1', null, vi.fn());
    expect(part(plain, 'channel-delete').hidden).toBe(true);
    plain.remove();

    const { host, writes } = fakeHost(view({ permissions: { manage: true, archive: true, leave: true, addMembers: true, delete: true } }));
    const changed = vi.fn();
    const deleted = vi.fn();
    const dialog = await openChannelSettings({ ...host, trashDays: 14, i18n: { ...i18n, channel_delete_confirm: 'Restorable for %days% days', channel_delete_title: 'Delete #%name%?' } }, 'ch-1', null, changed, false, deleted);
    const button = part(dialog, 'channel-delete');
    expect(button.hidden).toBe(false);

    // Cancel: nothing is written.
    button.click();
    await answer(false);
    expect(writes).toEqual([]);

    button.click();
    await vi.waitFor(() => expect(document.querySelector('[data-part="confirm-dialog"] h2')?.textContent).toBe('Delete #Design?'));
    expect(document.querySelector('[data-part="confirm-dialog"] p')?.textContent).toBe('Restorable for 14 days');
    await typeName('Design');
    await answer(true);
    await vi.waitFor(() => expect(deleted).toHaveBeenCalled());
    expect(writes[0]?.slice(0, 3)).toEqual(['DELETE', '/api/channels/ch-1', { name: 'Design' }]);
    expect(changed).toHaveBeenCalled();
    expect(document.querySelector('[data-part="channel-delete"]')).toBeNull();
  });

  it('says why a delete was refused and keeps the dialog open', async () => {
    const { host } = fakeHost(view({ permissions: { manage: true, archive: true, leave: true, addMembers: true, delete: true } }));
    vi.mocked(host.api.channelWrite).mockRejectedValueOnce(new ChatApiError(409, 'channel_undeletable'));
    const dialog = await openChannelSettings({ ...host, i18n: { ...i18n, channel_error_channel_undeletable: 'Cannot be deleted' } }, 'ch-1', null, vi.fn());
    part(dialog, 'channel-delete').click();
    await typeName('Design');
    await answer(true);
    await vi.waitFor(() => expect(part(dialog, 'channel-status').textContent).toBe('Cannot be deleted'));
    expect(dialog.isConnected).toBe(true);
  });

  const trashed = (over: Partial<TrashedChannel> = {}): TrashedChannel => ({ uuid: 'ch-9', name: 'Old', visibility: 'private', scope: 'org:acme', deletedAt: '2026-12-01T10:00:00+00:00', purgeAt: '2026-12-31T10:00:00+00:00', ...over });

  const trashHost = (channels: TrashedChannel[], write: (...args: unknown[]) => Promise<unknown>): ChannelsHost => ({
    api: { channelRead: vi.fn(async () => ({ channels })) as never, channelWrite: vi.fn(write) as never },
    endpoints: { ...endpoints, trash: '/api/channels/trash', restore: '/api/channels/__uuid__/restore' },
    i18n: { ...i18n, channel_trash: 'Deleted channels', channel_trash_empty: 'Nothing to restore', channel_trash_until: 'Until %date%', channel_restore: 'Restore', channel_restore_label: 'Restore #%name%', channel_restored: '#%name% is back', channel_restored_renamed: 'Back as #%name%', channel_private_badge: 'Private' },
    locale: 'en',
  });

  it('lists the restorable channels and restores one, saying its new name when it changed', async () => {
    const restored = vi.fn();
    const host = trashHost([trashed(), trashed({ uuid: 'ch-8', name: 'Ops', visibility: 'public' })], async () => ({ channel: view({ name: 'Old-2' }), renamed: true }));
    const dialog = await openDeletedChannels(host, null, restored);
    expect(dialog.getAttribute('aria-labelledby')).toBe(dialog.querySelector('h2')?.id);
    const rows = dialog.querySelectorAll('[data-part="channel-trash-row"]');
    expect(rows).toHaveLength(2);
    expect(rows[0]?.querySelector('[data-part="channel-badge-private"]')).not.toBeNull();
    expect(rows[1]?.querySelector('[data-part="channel-badge-private"]')).toBeNull();
    expect(rows[0]?.textContent).toContain('Until');
    const restore = rows[0]?.querySelector<HTMLButtonElement>('[data-part="channel-restore"]');
    expect(restore?.getAttribute('aria-label')).toBe('Restore #Old');
    restore?.click();
    await vi.waitFor(() => expect(restored).toHaveBeenCalled());
    expect(vi.mocked(host.api.channelWrite).mock.calls[0]?.slice(0, 3)).toEqual(['POST', '/api/channels/ch-9/restore', {}]);
    expect(part(dialog, 'channel-status').textContent).toBe('Back as #Old-2');
    expect(dialog.querySelectorAll('[data-part="channel-trash-row"]')).toHaveLength(1);
  });

  it('says when nothing can be restored, and why a restore failed', async () => {
    const empty = await openDeletedChannels(trashHost([], async () => ({})), null);
    expect(part(empty, 'channel-trash-empty').textContent).toBe('Nothing to restore');
    empty.remove();

    const host = trashHost([trashed()], async () => {
      throw new ChatApiError(404, 'not_found');
    });
    const dialog = await openDeletedChannels({ ...host, i18n: { ...host.i18n, channel_error_not_found: 'Gone' } }, null);
    const restore = part(dialog, 'channel-restore') as HTMLButtonElement;
    restore.click();
    await vi.waitFor(() => expect(part(dialog, 'channel-status').textContent).toBe('Gone'));
    expect(restore.disabled).toBe(false);
  });

  it('shows the read error, the plain success line and does nothing without a restore route', async () => {
    const failing: ChannelsHost = { ...trashHost([], async () => ({})), api: { channelRead: vi.fn(async () => { throw new ChatApiError(500, 'unknown'); }) as never, channelWrite: vi.fn() as never } };
    const broken = await openDeletedChannels(failing, null);
    expect(part(broken, 'channel-status').textContent).toBe('Oops');
    broken.remove();

    const host = trashHost([trashed()], async () => ({ channel: view({ name: 'Old' }), renamed: false }));
    const dialog = await openDeletedChannels(host, null);
    part(dialog, 'channel-restore').click();
    await vi.waitFor(() => expect(part(dialog, 'channel-status').textContent).toBe('#Old is back'));
    dialog.remove();

    const noRoute = trashHost([trashed()], async () => ({}));
    const without = await openDeletedChannels({ ...noRoute, endpoints: { ...noRoute.endpoints, restore: undefined } }, null);
    part(without, 'channel-restore').click();
    expect(vi.mocked(noRoute.api.channelWrite)).not.toHaveBeenCalled();
  });

  it('opens Deleted channels from Explore only when the route exists', async () => {
    const explore = trashHost([], async () => ({}));
    vi.mocked(explore.api.channelRead).mockImplementation(async (url: string) => (url.startsWith('/api/channels/trash') ? { channels: [] } : { channels: [], next: null }) as never);
    const dialog = openExploreChannels(explore, null, vi.fn());
    const open = part(dialog, 'channel-trash-open');
    expect(open.hidden).toBe(false);
    open.click();
    await vi.waitFor(() => expect(document.querySelector('[data-part="channel-trash-dialog"]')).not.toBeNull());
    dialog.remove();
    const plain = openExploreChannels({ ...explore, endpoints }, null, vi.fn());
    expect(part(plain, 'channel-trash-open').hidden).toBe(true);
  });
});

describe('2.46 host links of Channel settings', () => {
  afterEach(() => {
    document.body.replaceChildren();
    vi.restoreAllMocks();
  });

  /** A host whose settings answer carries `links` (one list per read, the last one repeated). */
  const linksHost = (...answers: unknown[]): ChannelsHost => {
    const { host } = fakeHost();
    const base = host.api.channelRead as unknown as (url: string) => Promise<unknown>;
    let read = 0;
    const icon = vi.fn((name: string): Element => {
      const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
      svg.setAttribute('data-icon-name', name);
      return svg;
    });
    return {
      ...host,
      i18n: { ...i18n, channel_links: 'Related pages' },
      icon,
      api: {
        ...host.api,
        channelRead: vi.fn(async (url: string): Promise<unknown> => {
          if (url !== '/api/channels/ch-1') {
            return base(url);
          }
          const links = answers[Math.min(read, answers.length - 1)];
          read += 1;
          return links === undefined ? { channel: view() } : { channel: view(), links };
        }) as never,
      },
    };
  };

  it('draws the links as plain links in a named navigation region, the label as text', async () => {
    const label = '<img src=x onerror="alert(1)">History';
    const host = linksHost([{ label, url: '/projects/7/chat-history?x=1', icon: 'history' }, { label: 'Board', url: '/b', icon: 'layout-board' }]);
    const dialog = await openChannelSettings(host, 'ch-1', null, vi.fn());
    const nav = part(dialog, 'channel-links');
    expect(nav.tagName).toBe('NAV');
    expect(nav.hidden).toBe(false);
    const title = nav.querySelector('h3') as HTMLElement;
    expect(title.textContent).toBe('Related pages');
    expect(nav.getAttribute('aria-labelledby')).toBe(title.id);
    expect(part(dialog, 'channel-links-list').getAttribute('role')).toBe('list');
    const anchors = dialog.querySelectorAll<HTMLAnchorElement>('[data-part="channel-link"]');
    expect(anchors).toHaveLength(2);
    const first = anchors[0] as HTMLAnchorElement;
    expect(first.getAttribute('href')).toBe('/projects/7/chat-history?x=1');
    expect(first.textContent).toBe(label);
    expect(first.querySelector('img')).toBeNull();
    expect(first.getAttribute('target')).toBeNull();
    const glyph = first.querySelector('.nowo-chat-channel__link-icon') as HTMLElement;
    expect(glyph.getAttribute('aria-hidden')).toBe('true');
    expect(glyph.querySelector('svg')?.getAttribute('data-icon-name')).toBe('history');
    expect(host.icon).toHaveBeenCalledWith('history', 16);
  });

  it('shows no region without links, and redraws them on every read', async () => {
    const host = linksHost(undefined, [{ label: 'Later', url: '/later', icon: 'link' }]);
    const dialog = await openChannelSettings(host, 'ch-1', null, vi.fn());
    // The dialog reads the settings twice when it opens; the second answer has a link.
    expect(dialog.querySelectorAll('[data-part="channel-link"]')).toHaveLength(1);
    const empty = linksHost(undefined);
    const plain = await openChannelSettings(empty, 'ch-1', null, vi.fn());
    expect(part(plain, 'channel-links').hidden).toBe(true);
    expect(plain.querySelectorAll('[data-part="channel-link"]')).toHaveLength(0);
  });

  it('skips unsafe or malformed links and caps the list', () => {
    const unsafe = ['//evil.example', '/\\evil', 'https://evil.example/', 'javascript:alert(1)', '/a b', '/a\nb', '/caf\u00e9', '', 'relative'];
    const items = renderHostLinks([
      ...unsafe.map((url) => ({ label: 'Bad', url, icon: 'link' })),
      { label: 'Bad icon', url: '/ok', icon: 'Bad Icon' },
      { label: '   ', url: '/ok', icon: 'link' },
      { label: 3, url: '/ok', icon: 'link' },
      null,
      'text',
      { label: 'Good', url: '/good', icon: 'link' },
    ]);
    expect(items.map((item) => item.querySelector('a')?.getAttribute('href'))).toEqual(['/good']);
    expect(renderHostLinks('nope')).toEqual([]);
    expect(renderHostLinks(undefined)).toEqual([]);
    const many = renderHostLinks(Array.from({ length: MAX_HOST_LINKS + 5 }, (_, index) => ({ label: `L${index}`, url: `/l/${index}`, icon: 'link' })));
    expect(many).toHaveLength(MAX_HOST_LINKS);
    // Without the dock's icons: links without an icon.
    expect(many[0]?.querySelector('.nowo-chat-channel__link-icon')).toBeNull();
  });
});
