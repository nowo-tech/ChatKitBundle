import { afterEach, describe, expect, it, vi } from 'vitest';
import { ChatApiError } from '../src/api';
import { channelError, channelUrl, membersBody, memberPicker, openChannelSettings, openCreateChannelDialog, type ChannelsHost } from '../src/channels';
import type { ChannelEndpoints, ChannelView } from '../src/types';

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
    vi.spyOn(window, 'confirm').mockReturnValue(true);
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
    await vi.waitFor(() => expect(writes[4]?.[1]).toBe('/api/channels/ch-1/archive'));
    vi.mocked(host.api.channelWrite).mockRejectedValueOnce(new ChatApiError(409, 'last_admin'));
    part(dialog, 'channel-leave').click();
    await vi.waitFor(() => expect(part(dialog, 'channel-status').textContent).toBe('Oops'));
    part(dialog, 'channel-leave').click();
    await vi.waitFor(() => expect(changed).toHaveBeenCalled());
  });

  it('survives failing pickers, refused actions and a cancelled leave or archive', async () => {
    const { host } = fakeHost();
    const read = vi.mocked(host.api.channelRead);
    const picker = memberPicker({ ...host, api: { ...host.api, channelRead: vi.fn().mockRejectedValue(new Error('down')) as never } }, { channel: 'ch-1' }, 'x');
    await vi.waitFor(() => expect(picker.element.querySelectorAll('li')).toHaveLength(0));
    const dialog = await openChannelSettings(host, 'ch-1', null, vi.fn());
    vi.mocked(host.api.channelWrite).mockRejectedValueOnce(new ChatApiError(409, 'channel_conflict'));
    (dialog.querySelector('[data-part="channel-details"]') as HTMLFormElement).dispatchEvent(new Event('submit', { cancelable: true }));
    await vi.waitFor(() => expect(part(dialog, 'channel-status').textContent).toBe('Oops'));
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false);
    const before = vi.mocked(host.api.channelWrite).mock.calls.length;
    part(dialog, 'channel-leave').click();
    part(dialog, 'channel-archive').click();
    expect(vi.mocked(host.api.channelWrite).mock.calls.length).toBe(before);
    expect(confirm).toHaveBeenCalledTimes(2);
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
});
