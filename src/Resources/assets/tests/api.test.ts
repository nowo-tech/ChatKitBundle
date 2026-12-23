import { afterEach, describe, expect, it, vi } from 'vitest';
import { ChatApi, ChatApiError, channelDeniedReason } from '../src/api';
import type { ChatConfig } from '../src/types';

const config = {
  csrf: 'tok',
  endpoints: {
    conversations: '/c',
    contacts: '/contacts',
    direct: '/direct',
    channel: '/channel',
    message: '/conv/__uuid__/messages/__message__',
    reactions: '/conv/__uuid__/messages/__message__/reactions',
    linkPreviews: '/previews',
    page: '/chat/__uuid__',
    support: '/support',
    conversation: '/conv/__uuid__',
    messages: '/conv/__uuid__/messages',
    members: '/conv/__uuid__/members',
    references: '/conv/__uuid__/references',
    read: '/conv/__uuid__/read',
    typing: '/conv/__uuid__/typing',
    buzz: '/conv/__uuid__/buzz',
    resolve: '/conv/__uuid__/resolve',
    realtime: '/rt',
    presence: '/presence',
    status: '/status',
    settings: '/settings',
    supportTickets: '/support/tickets',
    supportTopic: '/support/__uuid__/topic',
    supportResume: '/support/__uuid__/resume',
    supportStatus: '/support/__uuid__/status',
    supportAssign: '/support/__uuid__/assign',
  },
} as unknown as ChatConfig;

function respond(body: unknown, ok = true, status = 200) {
  return vi.fn().mockResolvedValue({ ok, status, json: () => (body instanceof Error ? Promise.reject(body) : Promise.resolve(body)) });
}

describe('chat api client', () => {
  afterEach(() => vi.unstubAllGlobals());

  it('uploads, lists, reads and removes attachments; a send names its files (2.7)', async () => {
    const files = { ...config, attachments: { upload: '/u/__uuid__', drafts: '/d/__uuid__', attachment: '/a/__uuid__', maxBytes: 9, maxPerMessage: 2, extensions: ['md'] } } as unknown as ChatConfig;
    const api = new ChatApi(files);
    const draft = { uuid: 'f1', name: 'a.md', extension: 'md', mediaType: 'text/markdown', kind: 'markdown', size: 3, state: 'uploaded' };
    const fetchMock = respond({ attachment: draft, attachments: [draft], url: '/x', message: { id: 1 } });
    vi.stubGlobal('fetch', fetchMock);
    expect(await api.uploadAttachment('c 1', new File(['abc'], 'a.md'), 'k1')).toEqual(draft);
    const [url, init] = fetchMock.mock.calls[0] as [string, RequestInit & { headers: Record<string, string> }];
    expect(url).toBe('/u/c%201');
    expect(init.body).toBeInstanceOf(FormData);
    expect(init.headers['Idempotency-Key']).toBe('k1');
    expect(init.headers['X-CSRF-TOKEN']).toBe('tok');
    expect(init.headers['Content-Type']).toBeUndefined();
    expect(await api.attachmentDrafts('c')).toEqual([draft]);
    expect(fetchMock.mock.calls[1]?.[0]).toBe('/d/c');
    expect((await api.attachment('f1')).url).toBe('/x');
    await api.removeAttachment('f1');
    expect(fetchMock.mock.calls[3]?.[0]).toBe('/a/f1');
    expect((fetchMock.mock.calls[3]?.[1] as RequestInit).method).toBe('DELETE');
    await api.send('c', '', ['f1']);
    expect(JSON.parse(String((fetchMock.mock.calls[4]?.[1] as RequestInit).body))).toEqual({ body: '', attachments: ['f1'] });
    await api.send('c', 'hi');
    expect(JSON.parse(String((fetchMock.mock.calls[5]?.[1] as RequestInit).body))).toEqual({ body: 'hi' });
    // Off: no endpoint.
    vi.stubGlobal('fetch', respond({ attachments: [] }));
    await new ChatApi(config).attachmentDrafts('c');
  });

  it('reads previews, shared files and link cards, and removes cards (2.12)', async () => {
    const on = { ...config, attachments: { upload: '', drafts: '', attachment: '', maxBytes: 1, maxPerMessage: 1, extensions: [], previews: '/p', files: '/f/__uuid__' }, unfurls: { cards: '/u/__uuid__', remove: '/u/__uuid__/__message__' } } as unknown as ChatConfig;
    const api = new ChatApi(on);
    const fetchMock = respond({ previews: { a: { mode: 'image' } }, files: [], nextCursor: null, unfurls: { m: [] } });
    vi.stubGlobal('fetch', fetchMock);
    expect(await api.attachmentPreviews(['a', 'b c'])).toEqual({ a: { mode: 'image' } });
    expect(fetchMock.mock.calls[0]?.[0]).toBe('/p?uuids=a,b%20c');
    expect(await api.attachmentPreviews([])).toEqual({});
    await api.sharedFiles('c 1');
    expect(fetchMock.mock.calls[1]?.[0]).toBe('/f/c%201');
    await api.sharedFiles('c', { kind: 'image', cursor: 'x y' });
    expect(fetchMock.mock.calls[2]?.[0]).toBe('/f/c?kind=image&cursor=x+y');
    expect(await api.unfurls('c', ['m'])).toEqual({ m: [] });
    expect(fetchMock.mock.calls[3]?.[0]).toBe('/u/c?messages=m');
    expect(await api.unfurls('c', [])).toEqual({});
    await api.removeUnfurls('c', 'm 1');
    expect(fetchMock.mock.calls[4]?.[0]).toBe('/u/c/m%201');
    expect((fetchMock.mock.calls[4]?.[1] as RequestInit).method).toBe('DELETE');
    // Off: no call.
    const off = new ChatApi(config);
    expect(await off.attachmentPreviews(['a'])).toEqual({});
    expect(await off.unfurls('c', ['m'])).toEqual({});
    expect(fetchMock).toHaveBeenCalledTimes(5);
  });

  it('reads the slots of a conversation and one card (2.6)', async () => {
    const off = new ChatApi(config);
    vi.stubGlobal('fetch', vi.fn());
    expect(await off.slots('c 1')).toEqual({ cardTypes: [], composerActions: [], menuSlots: [] });
    expect(await off.card('c', 'note', 'n1')).toBeNull();

    const slotted = { ...config, slots: { endpoint: '/s/__uuid__', card: '/k/__uuid__/__type__/__id__', dialog: 'd' } } as unknown as ChatConfig;
    const answer = { cardTypes: [], composerActions: [], menuSlots: [] };
    let fetchMock = respond(answer);
    vi.stubGlobal('fetch', fetchMock);
    const api = new ChatApi(slotted);
    expect(await api.slots('c 1')).toEqual(answer);
    expect(fetchMock).toHaveBeenCalledWith('/s/c%201', expect.anything());

    fetchMock = respond({ card: { type: 'note', id: 'n1', title: 'T' } });
    vi.stubGlobal('fetch', fetchMock);
    expect((await api.card('c', 'note', 'n 1'))?.title).toBe('T');
    expect(fetchMock).toHaveBeenCalledWith('/k/c/note/n%201', expect.anything());
    vi.stubGlobal('fetch', respond({ error: 'not_found' }, false, 404));
    expect(await api.card('c', 'note', 'n1')).toBeNull();
    vi.stubGlobal('fetch', respond({ error: 'rate_limited' }, false, 429));
    await expect(api.card('c', 'note', 'n1')).rejects.toMatchObject({ status: 429 });
  });

  it('reports a refused CSRF token once and sends no later write (1.22.1)', async () => {
    const fetchMock = respond({ error: 'invalid_csrf' }, false, 403);
    vi.stubGlobal('fetch', fetchMock);
    const onCsrfRejected = vi.fn();
    const api = new ChatApi(config, { onCsrfRejected });

    await expect(api.presence(true)).rejects.toMatchObject({ status: 403, code: 'invalid_csrf' });
    expect(onCsrfRejected).toHaveBeenCalledTimes(1);
    expect(fetchMock).toHaveBeenCalledTimes(1);

    // Every later write fails at once: no heartbeat, send or read cursor bound to fail reaches the server.
    await expect(api.presence(true)).rejects.toMatchObject({ status: 403, code: 'invalid_csrf' });
    await expect(api.send('c', 'hello')).rejects.toBeInstanceOf(ChatApiError);
    expect(fetchMock).toHaveBeenCalledTimes(1);
    expect(onCsrfRejected).toHaveBeenCalledTimes(1);

    // Reading goes on.
    fetchMock.mockResolvedValue({ ok: true, status: 200, json: () => Promise.resolve({ conversations: [], unreadTotal: 0 }) });
    expect(await api.conversations()).toEqual({ conversations: [], unreadTotal: 0 });
  });

  describe('stale CSRF token (1.26)', () => {
    const refused = { ok: false, status: 403, json: () => Promise.resolve({ ok: false, error: 'invalid_csrf' }) };
    const ok = (body: unknown) => ({ ok: true, status: 200, json: () => Promise.resolve(body) });
    const fresh = () => ({ ...config, csrf: 'old', userUuid: 'me', endpoints: { ...config.endpoints, csrf: '/csrf' } }) as ChatConfig;
    const tokenOf = (call: unknown[]): string | undefined => ((call[1] as RequestInit | undefined)?.headers as Record<string, string> | undefined)?.['X-CSRF-TOKEN'];

    it('takes the session\'s current token once and sends the write again', async () => {
      const fetchMock = vi.fn().mockResolvedValueOnce(refused).mockResolvedValueOnce(ok({ csrf: 'new', userUuid: 'me' })).mockResolvedValueOnce(ok({ online: [], statuses: {}, me: null }));
      vi.stubGlobal('fetch', fetchMock);
      const onCsrfRejected = vi.fn();
      const cfg = fresh();
      const api = new ChatApi(cfg, { onCsrfRejected });

      expect(await api.presence(true)).toEqual({ online: [], statuses: {}, me: null });
      expect(fetchMock.mock.calls.map((call) => call[0])).toEqual(['/presence', '/csrf', '/presence']);
      expect(fetchMock.mock.calls.map(tokenOf)).toEqual(['old', undefined, 'new']);
      expect(cfg.csrf).toBe('new');
      expect(onCsrfRejected).not.toHaveBeenCalled();
    });

    it('shares one refresh between writes refused together, and retries at once a write refused with a replaced token', async () => {
      let answer: (value: unknown) => void = () => undefined;
      const fetchMock = vi.fn((url: string, init?: RequestInit) => {
        if (url === '/csrf') {
          return new Promise((resolve) => (answer = resolve));
        }
        return Promise.resolve((init?.headers as Record<string, string>)['X-CSRF-TOKEN'] === 'new' ? ok({ ok: true }) : refused);
      });
      vi.stubGlobal('fetch', fetchMock);
      const api = new ChatApi(fresh());
      const first = api.typing('c');
      const second = api.typing('d');
      await vi.waitFor(() => expect(fetchMock.mock.calls.filter((call) => call[0] === '/csrf')).toHaveLength(1));
      answer(ok({ csrf: 'new', userUuid: 'me' }));
      await Promise.all([first, second]);
      expect(fetchMock.mock.calls.filter((call) => call[0] === '/csrf')).toHaveLength(1);
    });

    it.each([
      ['another person signed in', ok({ csrf: 'new', userUuid: 'someone-else' })],
      ['the same token', ok({ csrf: 'old', userUuid: 'me' })],
      ['no token', ok({ userUuid: 'me' })],
      ['an empty answer', ok(null)],
      ['a failed request', { ok: false, status: 500, json: () => Promise.resolve({}) }],
    ])('stops the writes and asks for a reload on %s', async (_case, answer) => {
      const fetchMock = vi.fn().mockResolvedValueOnce(refused).mockResolvedValueOnce(answer);
      vi.stubGlobal('fetch', fetchMock);
      const onCsrfRejected = vi.fn();
      const cfg = fresh();
      const api = new ChatApi(cfg, { onCsrfRejected });

      await expect(api.presence(true)).rejects.toMatchObject({ status: 403, code: 'invalid_csrf' });
      expect(onCsrfRejected).toHaveBeenCalledTimes(1);
      expect(cfg.csrf).toBe('old');
      // No later write reaches the server.
      await expect(api.presence(true)).rejects.toMatchObject({ code: 'invalid_csrf' });
      expect(fetchMock).toHaveBeenCalledTimes(2);
    });

    it('gives up when the refreshed token is refused too', async () => {
      const fetchMock = vi.fn().mockResolvedValueOnce(refused).mockResolvedValueOnce(ok({ csrf: 'new', userUuid: 'me' })).mockResolvedValueOnce(refused);
      vi.stubGlobal('fetch', fetchMock);
      const onCsrfRejected = vi.fn();
      const api = new ChatApi(fresh(), { onCsrfRejected });
      await expect(api.presence(true)).rejects.toMatchObject({ code: 'invalid_csrf' });
      expect(fetchMock).toHaveBeenCalledTimes(3);
      expect(onCsrfRejected).toHaveBeenCalledTimes(1);
    });

    it('passes on another error of the retried write', async () => {
      const fetchMock = vi.fn().mockResolvedValueOnce(refused).mockResolvedValueOnce(ok({ csrf: 'new', userUuid: 'me' })).mockResolvedValueOnce({ ok: false, status: 429, json: () => Promise.resolve({ error: 'rate_limited' }) });
      vi.stubGlobal('fetch', fetchMock);
      const onCsrfRejected = vi.fn();
      const api = new ChatApi(fresh(), { onCsrfRejected });
      await expect(api.presence(true)).rejects.toMatchObject({ status: 429, code: 'rate_limited' });
      expect(onCsrfRejected).not.toHaveBeenCalled();
    });
  });

  it('keeps the other fields of an error body as details (2.39)', async () => {
    vi.stubGlobal('fetch', respond({ ok: false, error: 'name_taken', message: 'Taken', similarTo: 'ops', archived: true }, false, 409));
    const api = new ChatApi(config);
    await expect(api.presence(true)).rejects.toMatchObject({ status: 409, code: 'name_taken', reason: 'Taken', details: { similarTo: 'ops', archived: true } });
    vi.stubGlobal('fetch', respond(null, false, 500));
    await expect(api.presence(true)).rejects.toMatchObject({ status: 500, code: 'error', details: {} });
  });

  it('treats any other 403 as an ordinary error (1.22.1)', async () => {
    const fetchMock = respond({ error: 'forbidden' }, false, 403);
    vi.stubGlobal('fetch', fetchMock);
    const onCsrfRejected = vi.fn();
    const api = new ChatApi(config, { onCsrfRejected });

    await expect(api.presence(true)).rejects.toMatchObject({ status: 403, code: 'forbidden' });
    await expect(api.presence(true)).rejects.toMatchObject({ status: 403, code: 'forbidden' });
    expect(fetchMock).toHaveBeenCalledTimes(2);
    expect(onCsrfRejected).not.toHaveBeenCalled();
    // Without hooks a refused token still throws.
    vi.stubGlobal('fetch', respond({ error: 'invalid_csrf' }, false, 403));
    await expect(new ChatApi(config).typing('c')).rejects.toMatchObject({ code: 'invalid_csrf' });
  });

  it('asks for the address of a message with a POST and the CSRF header (1.33)', async () => {
    const fetchMock = respond({ path: '/chat/c?message=m' });
    vi.stubGlobal('fetch', fetchMock);
    const api = new ChatApi({ ...config, endpoints: { ...config.endpoints, messageLink: '/conv/__uuid__/messages/__message__/link' } });
    expect(await api.messageLink('c', 'm/1')).toBe(`${window.location.origin}/chat/c?message=m`);
    expect(fetchMock).toHaveBeenLastCalledWith('/conv/c/messages/m%2F1/link', expect.objectContaining({ method: 'POST', headers: expect.objectContaining({ 'X-CSRF-TOKEN': 'tok' }) }));
    // Audit SQ-I1: only a root-relative path is accepted (never another host).
    for (const path of ['//evil.example/x', 'https://evil.example/x', '/\\evil.example', 42, undefined]) {
      vi.stubGlobal('fetch', respond({ path }));
      await expect(api.messageLink('c', 'm')).rejects.toMatchObject({ code: 'invalid_response' });
    }
  });

  it('1.35: mark unread, save / unsave and message info', async () => {
    const fetchMock = respond({ readUpTo: 4, saved: true, mode: 'people' });
    vi.stubGlobal('fetch', fetchMock);
    const api = new ChatApi({ ...config, endpoints: { ...config.endpoints, unread: '/u/__uuid__/__message__', save: '/s/__uuid__/__message__', info: '/i/__uuid__/__message__' } });
    expect(await api.markUnread('c', 'm')).toBe(4);
    expect(fetchMock).toHaveBeenLastCalledWith('/u/c/m', expect.objectContaining({ method: 'POST' }));
    expect(await api.setSaved('c', 'm', true)).toBe(true);
    expect(fetchMock).toHaveBeenLastCalledWith('/s/c/m', expect.objectContaining({ method: 'PUT' }));
    await api.setSaved('c', 'm', false);
    expect(fetchMock).toHaveBeenLastCalledWith('/s/c/m', expect.objectContaining({ method: 'DELETE' }));
    expect((await api.messageInfo('c', 'm')).mode).toBe('people');
    expect(fetchMock.mock.lastCall?.[0]).toBe('/i/c/m');
    // Without the endpoints (older servers) the URL is empty.
    const old = new ChatApi(config);
    await old.markUnread('c', 'm');
    expect(fetchMock.mock.lastCall?.[0]).toBe('');
  });

  it('2.16: card action options and runs, with the Idempotency-Key', async () => {
    const fetchMock = respond({ options: [{ value: 'm-ana', label: 'Ana' }], ok: true, notice: 'Done', replayed: false });
    vi.stubGlobal('fetch', fetchMock);
    const api = new ChatApi({ ...config, cardActions: { run: '/r/__uuid__/__message__/__type__/__id__/__action__', options: '/o/__uuid__/__message__/__type__/__id__/__action__' } } as ChatConfig);
    const target = { conversation: 'c 1', message: 'm', type: 'alert', id: 'a/1', action: 'assign' };
    expect(await api.cardActionOptions(target)).toEqual([{ value: 'm-ana', label: 'Ana' }]);
    expect(fetchMock.mock.lastCall?.[0]).toBe('/o/c%201/m/alert/a%2F1/assign');
    expect((await api.runCardAction(target, 'm-ana', 'key-1')).notice).toBe('Done');
    expect(fetchMock).toHaveBeenLastCalledWith('/r/c%201/m/alert/a%2F1/assign', expect.objectContaining({ method: 'POST', body: JSON.stringify({ value: 'm-ana' }), headers: expect.objectContaining({ 'Idempotency-Key': 'key-1', 'X-CSRF-TOKEN': 'tok' }) }));
    await api.runCardAction(target, null, 'key-2');
    expect(fetchMock.mock.lastCall?.[1]?.body).toBe('{}');
    // Without the setting (older servers) the URL is empty.
    await new ChatApi(config).cardActionOptions(target);
    expect(fetchMock.mock.lastCall?.[0]).toBe('');
  });

  it('1.36: forward targets, forward, thread, thread replies and reads, revisions', async () => {
    const fetchMock = respond({ targets: [{ title: 'Acme' }], messages: [{ conversationUuid: 'x' }], root: { uuid: 'r' }, replies: [], message: { uuid: 'm' }, revisions: [{ text: 'old' }] });
    vi.stubGlobal('fetch', fetchMock);
    const api = new ChatApi({
      ...config,
      endpoints: { ...config.endpoints, forwardTargets: '/ft', forward: '/f/__uuid__/__message__', thread: '/t/__uuid__/__message__', threadRead: '/tr/__uuid__/__message__', revisions: '/r/__uuid__/__message__' },
    });
    expect((await api.forwardTargets('  ')).map((row) => row.title)).toEqual(['Acme']);
    expect(fetchMock.mock.lastCall?.[0]).toBe('/ft');
    await api.forwardTargets('ac me');
    expect(fetchMock.mock.lastCall?.[0]).toBe('/ft?q=ac+me');
    expect(await api.forward('c', 'm', [{ conversationUuid: 'x' }], ' ', 'key-1')).toEqual([{ conversationUuid: 'x' }]);
    expect(fetchMock).toHaveBeenLastCalledWith('/f/c/m', expect.objectContaining({ method: 'POST', body: JSON.stringify({ targets: [{ conversationUuid: 'x' }] }), headers: expect.objectContaining({ 'Idempotency-Key': 'key-1', 'X-CSRF-TOKEN': 'tok' }) }));
    await api.forward('c', 'm', [{ contactUuid: 'u' }], 'look', 'key-2');
    expect(fetchMock.mock.lastCall?.[1]?.body).toBe(JSON.stringify({ targets: [{ contactUuid: 'u' }], comment: 'look' }));
    expect((await api.thread('c', 'm')).root.uuid).toBe('r');
    expect(fetchMock.mock.lastCall?.[0]).toBe('/t/c/m');
    await api.thread('c', 'm', { before: 5, after: 9 });
    expect(fetchMock.mock.lastCall?.[0]).toBe('/t/c/m?before=5&after=9');
    expect((await api.threadReply('c', 'm', 'hi', 'key-3')).message.uuid).toBe('m');
    expect(fetchMock).toHaveBeenLastCalledWith('/t/c/m', expect.objectContaining({ method: 'POST', headers: expect.objectContaining({ 'Idempotency-Key': 'key-3' }) }));
    await api.threadRead('c', 'm', 7);
    expect(fetchMock).toHaveBeenLastCalledWith('/tr/c/m', expect.objectContaining({ body: JSON.stringify({ messageId: 7 }) }));
    expect((await api.revisions('c', 'm'))[0]?.text).toBe('old');
    expect(fetchMock.mock.lastCall?.[0]).toBe('/r/c/m');
    // Without the endpoints (older servers) the URL is empty.
    await new ChatApi(config).forwardTargets('');
    expect(fetchMock.mock.lastCall?.[0]).toBe('');
  });

  it('1.36: a refused forward says which target', async () => {
    vi.stubGlobal('fetch', respond({ error: 'forward_forbidden', target: 2 }, false, 403));
    await expect(new ChatApi(config).forward('c', 'm', [], '', 'k')).rejects.toMatchObject({ code: 'forward_forbidden', target: 2 });
    vi.stubGlobal('fetch', respond({ error: 'forward_forbidden', target: 'x' }, false, 403));
    await expect(new ChatApi(config).forward('c', 'm', [], '', 'k')).rejects.toMatchObject({ target: null });
  });

  it('calls the pinned links and links panel endpoints (1.19)', async () => {
    const fetchMock = respond({ links: [], canManage: true, max: 10 });
    vi.stubGlobal('fetch', fetchMock);
    const api = new ChatApi({ ...config, endpoints: { ...config.endpoints, pinnedLinks: '/conv/__uuid__/pinned-links', pinnedLink: '/conv/__uuid__/pinned-links/__link__', links: '/conv/__uuid__/links' } });

    expect(await api.pinnedLinks('c 1')).toEqual({ links: [], canManage: true, max: 10 });
    expect(fetchMock.mock.lastCall?.[0]).toBe('/conv/c%201/pinned-links');
    await api.addPinnedLink('c', 'https://x.com/', 'Daily');
    expect(fetchMock).toHaveBeenLastCalledWith('/conv/c/pinned-links', expect.objectContaining({ method: 'POST', body: '{"url":"https://x.com/","title":"Daily"}' }));
    await api.addPinnedLink('c', 'https://x.com/', '');
    expect(fetchMock.mock.lastCall?.[1]).toMatchObject({ body: '{"url":"https://x.com/","title":null}' });
    await api.updatePinnedLink('c', 'l/1', 'https://y.com/', null);
    expect(fetchMock).toHaveBeenLastCalledWith('/conv/c/pinned-links/l%2F1', expect.objectContaining({ method: 'PATCH', body: '{"url":"https://y.com/","title":null}' }));
    await api.updatePinnedLink('c', 'l', 'https://y.com/', 'T');
    expect(fetchMock.mock.lastCall?.[1]).toMatchObject({ body: '{"url":"https://y.com/","title":"T"}' });
    await api.removePinnedLink('c', 'l');
    expect(fetchMock).toHaveBeenLastCalledWith('/conv/c/pinned-links/l', expect.objectContaining({ method: 'DELETE' }));
    await api.links('c');
    expect(fetchMock.mock.lastCall?.[0]).toBe('/conv/c/links');
    await api.links('c', { q: '  ', provider: '', before: null });
    expect(fetchMock.mock.lastCall?.[0]).toBe('/conv/c/links');
    await api.links('c', { q: ' daily ', provider: 'teams', before: 42 });
    expect(fetchMock.mock.lastCall?.[0]).toBe('/conv/c/links?q=daily&provider=teams&before=42');

    vi.stubGlobal('fetch', respond({ error: 'too_many_links' }, false, 422));
    await expect(api.addPinnedLink('c', 'https://x.com/', null)).rejects.toMatchObject({ status: 422, code: 'too_many_links' });
    // Without the endpoints configured the URLs are empty (the UI never calls them then).
    const bare = new ChatApi(config);
    vi.stubGlobal('fetch', fetchMock);
    await bare.removePinnedLink('c', 'l');
    expect(fetchMock.mock.lastCall?.[0]).toBe('');
  });

  it('calls the support ticket endpoints', async () => {
    const fetchMock = respond({ tickets: [{ uuid: 't' }], conversation: { uuid: 'x' }, messages: [{ id: 1 }] });
    vi.stubGlobal('fetch', fetchMock);
    const api = new ChatApi(config);

    expect(await api.supportTickets()).toEqual([{ uuid: 't' }]);
    expect(fetchMock.mock.lastCall?.[0]).toBe('/support/tickets');
    expect(await api.chooseTopic('d 1', 'billing')).toEqual({ tickets: [{ uuid: 't' }], conversation: { uuid: 'x' }, messages: [{ id: 1 }] });
    expect(fetchMock).toHaveBeenLastCalledWith('/support/d%201/topic', expect.objectContaining({ method: 'POST', body: '{"topic":"billing"}' }));
    expect(await api.resumeTicket('t', 'd')).toEqual({ uuid: 'x' });
    expect(fetchMock).toHaveBeenLastCalledWith('/support/t/resume', expect.objectContaining({ body: '{"draft":"d"}' }));
    await api.resumeTicket('t', null);
    expect(fetchMock.mock.lastCall?.[1]).toMatchObject({ body: '{}' });
    expect(await api.setTicketStatus('t', 'open')).toEqual({ uuid: 'x' });
    expect(fetchMock).toHaveBeenLastCalledWith('/support/t/status', expect.objectContaining({ body: '{"status":"open"}' }));
    expect(await api.assignTicket('t', null)).toEqual({ uuid: 'x' });
    expect(fetchMock).toHaveBeenLastCalledWith('/support/t/assign', expect.objectContaining({ body: '{"assignee":null}' }));
  });

  it('calls every endpoint with CSRF on writes and unwraps payloads', async () => {
    const fetchMock = respond({ conversations: [], unreadTotal: 0, conversation: { uuid: 'x' }, contacts: [1], message: { id: 1 }, online: ['u'], messages: [], reactions: { '👍': ['me'] } });
    vi.stubGlobal('fetch', fetchMock);
    const api = new ChatApi(config);

    expect(await api.conversations()).toMatchObject({ unreadTotal: 0 });
    expect(await api.conversation('a b')).toEqual({ uuid: 'x' });
    expect(fetchMock).toHaveBeenLastCalledWith('/conv/a%20b', expect.objectContaining({ credentials: 'same-origin' }));
    expect(await api.contacts('lu cía')).toEqual([1]);
    expect(fetchMock).toHaveBeenLastCalledWith('/contacts?q=lu%20c%C3%ADa', expect.anything());
    fetchMock.mockResolvedValueOnce({ ok: true, status: 200, json: () => Promise.resolve({ members: [{ uuid: 'u' }] }) });
    expect(await api.members('c 1', 'lu')).toEqual([{ uuid: 'u' }]);
    expect(fetchMock).toHaveBeenLastCalledWith('/conv/c%201/members?q=lu', expect.anything());
    fetchMock.mockResolvedValueOnce({ ok: true, status: 200, json: () => Promise.resolve({ types: [], references: [{ id: '1' }] }) });
    expect(await api.references('c 1', 'task', 'de ploy')).toEqual({ types: [], references: [{ id: '1' }] });
    expect(fetchMock).toHaveBeenLastCalledWith('/conv/c%201/references?type=task&q=de%20ploy', expect.anything());
    fetchMock.mockResolvedValueOnce({ ok: true, status: 200, json: () => Promise.resolve({ message: { id: 7 } }) });
    expect(await api.message('c1', 'm 1')).toEqual({ id: 7 });
    expect(fetchMock).toHaveBeenLastCalledWith('/conv/c1/messages/m%201', expect.anything());
    expect(await api.openDirect('u')).toEqual({ uuid: 'x' });
    expect(fetchMock.mock.lastCall?.[1]).toMatchObject({ method: 'POST', body: '{"userUuid":"u"}', headers: expect.objectContaining({ 'X-CSRF-TOKEN': 'tok' }) });
    expect(await api.openChannel('project:p')).toEqual({ uuid: 'x' });
    expect(fetchMock.mock.lastCall?.[1]).toMatchObject({ body: '{"channelKey":"project:p"}' });
    expect(await api.edit('c', 'm 1', 'new')).toEqual({ id: 1 });
    expect(fetchMock).toHaveBeenLastCalledWith('/conv/c/messages/m%201', expect.objectContaining({ method: 'PATCH', body: '{"body":"new"}' }));
    expect(await api.remove('c', 'm')).toEqual({ id: 1 });
    expect(fetchMock.mock.lastCall?.[1]).toMatchObject({ method: 'DELETE' });
    expect(await api.react('c', 'm', '👍')).toEqual({ '👍': ['me'] });
    expect(fetchMock.mock.lastCall?.[0]).toBe('/conv/c/messages/m/reactions');
    expect(await api.openSupport()).toEqual({ uuid: 'x' });
    expect(fetchMock.mock.lastCall?.[1]).toMatchObject({ body: '{}' });
    await api.openSupport({ url: '/x', label: 'X' });
    expect(fetchMock.mock.lastCall?.[1]).toMatchObject({ body: '{"context":{"url":"/x","label":"X"}}' });
    await api.messages('c');
    expect(fetchMock).toHaveBeenLastCalledWith('/conv/c/messages', expect.anything());
    await api.messages('c', { before: 5, after: 2 });
    expect(fetchMock).toHaveBeenLastCalledWith('/conv/c/messages?before=5&after=2', expect.anything());
    expect(await api.send('c', 'hola')).toEqual({ id: 1 });
    await api.markRead('c', 3);
    await api.typing('c');
    expect(await api.buzz('c')).toEqual({ id: 1 });
    expect(await api.resolve('c')).toEqual({ uuid: 'x' });
    await api.realtime();
    // A server before 1.10 answers only `online`.
    expect(await api.presence(true)).toEqual({ online: ['u'], statuses: {}, me: null });
    const own = { status: 'busy', text: 'Lunch', emoji: '🍝', expiresAt: null };
    vi.stubGlobal('fetch', respond({ online: [], statuses: { p: { status: 'away', text: null, emoji: null } }, me: own, status: own, prefs: { sound: 'bell' } }));
    expect(await api.presence(false, true)).toEqual({ online: [], statuses: { p: { status: 'away', text: null, emoji: null } }, me: own });
    expect(JSON.parse(String((vi.mocked(fetch).mock.calls.at(-1)?.[1] as RequestInit).body))).toEqual({ visible: false, idle: true });
    expect(await api.setStatus({ status: 'busy', text: 'Lunch', emoji: '🍝', clearAfter: '1h' })).toEqual(own);
    expect(vi.mocked(fetch)).toHaveBeenLastCalledWith('/status', expect.objectContaining({ method: 'POST' }));
    expect(await api.saveSetting('soundBuzz', 'bell')).toEqual({ sound: 'bell' });
    expect(vi.mocked(fetch)).toHaveBeenLastCalledWith('/settings', expect.objectContaining({ method: 'POST' }));
    // Without the 1.10 endpoints the calls go nowhere useful (the dock never offers them then).
    const old = new ChatApi({ ...config, endpoints: { ...config.endpoints, status: undefined, settings: undefined } } as unknown as ChatConfig);
    await old.setStatus({ status: 'available' });
    await old.saveSetting('volume', 5);
    expect(vi.mocked(fetch)).toHaveBeenLastCalledWith('', expect.anything());

    // 1.25: the host sections of the sidebar (none without an endpoint, no request).
    vi.stubGlobal('fetch', respond({ sections: [{ key: 'channels' }] }));
    expect(await old.sidebar()).toEqual([]);
    expect(vi.mocked(fetch)).not.toHaveBeenCalled();
    const sided = new ChatApi({ ...config, sidebar: { page: true, dock: false, endpoint: '/chat/api/sidebar', dialogs: { md: 'a', wide: 'b' } } } as unknown as ChatConfig);
    expect(await sided.sidebar()).toEqual([{ key: 'channels' }]);
    expect(vi.mocked(fetch)).toHaveBeenLastCalledWith('/chat/api/sidebar', expect.objectContaining({ credentials: 'same-origin' }));
    // 2.26: the whole answer, and the person's state written with the CSRF header.
    vi.stubGlobal('fetch', respond({ sections: [], state: { collapsed: { channels: true }, mode: 'unread' } }));
    expect(await sided.sidebarAnswer()).toEqual({ sections: [], state: { collapsed: { channels: true }, mode: 'unread' } });
    expect(await old.sidebarAnswer()).toEqual({ sections: [] });
    await expect(sided.saveSidebarState({ mode: 'unread' })).rejects.toThrow();
    const stored = new ChatApi({ ...config, sidebar: { page: true, dock: false, endpoint: '/chat/api/sidebar', stateEndpoint: '/chat/api/sidebar/state', dialogs: { md: 'a', wide: 'b' } } } as unknown as ChatConfig);
    expect(await stored.saveSidebarState({ collapsed: { channels: true } })).toEqual({ collapsed: { channels: true }, mode: 'unread' });
    expect(vi.mocked(fetch)).toHaveBeenLastCalledWith('/chat/api/sidebar/state', expect.objectContaining({ method: 'PATCH', body: '{"collapsed":{"channels":true}}' }));

    // Closing conversations and pins (1.10).
    const full = new ChatApi({ ...config, endpoints: { ...config.endpoints, archive: '/c/__uuid__/archive', archiveRead: '/c/archive-read', pins: '/c/__uuid__/pins', pin: '/c/__uuid__/m/__message__/pin' } } as unknown as ChatConfig);
    vi.stubGlobal('fetch', respond({ conversations: [], unreadTotal: 0, archived: 3, pins: [], canPin: true }));
    await full.conversations(true);
    expect(vi.mocked(fetch)).toHaveBeenLastCalledWith('/c?archived=1', expect.anything());
    await full.archive('x', true);
    expect(vi.mocked(fetch)).toHaveBeenLastCalledWith('/c/x/archive', expect.objectContaining({ method: 'POST' }));
    await full.archive('x', false);
    expect(vi.mocked(fetch)).toHaveBeenLastCalledWith('/c/x/archive', expect.objectContaining({ method: 'DELETE' }));
    expect(await full.archiveRead()).toBe(3);
    expect(await full.pins('x')).toMatchObject({ canPin: true });
    expect(vi.mocked(fetch)).toHaveBeenLastCalledWith('/c/x/pins', expect.anything());
    await full.pin('x', 'm', true);
    expect(vi.mocked(fetch)).toHaveBeenLastCalledWith('/c/x/m/m/pin', expect.objectContaining({ method: 'POST' }));
    await full.pin('x', 'm', false);
    expect(vi.mocked(fetch)).toHaveBeenLastCalledWith('/c/x/m/m/pin', expect.objectContaining({ method: 'DELETE' }));

    // Mute (1.24).
    const muting = new ChatApi({ ...config, endpoints: { ...config.endpoints, mute: '/c/__uuid__/mute' } } as unknown as ChatConfig);
    vi.stubGlobal('fetch', respond({ mutedUntil: '9999-12-31T23:59:59+00:00' }));
    expect(await muting.mute('x', true)).toBe('9999-12-31T23:59:59+00:00');
    expect(vi.mocked(fetch)).toHaveBeenLastCalledWith('/c/x/mute', expect.objectContaining({ method: 'POST' }));
    vi.stubGlobal('fetch', respond({ mutedUntil: null }));
    expect(await muting.mute('x', false)).toBeNull();
    expect(vi.mocked(fetch)).toHaveBeenLastCalledWith('/c/x/mute', expect.objectContaining({ method: 'DELETE' }));
    await old.archiveRead();
    await old.pins('x');

    // Automatic reply and quick replies (1.11).
    const reply = { enabled: true, text: 'Away', when: 'status' as const, from: null, until: null, mentions: false };
    vi.stubGlobal('fetch', respond({ autoReply: reply, quickReplies: [], quickReply: { id: 3, title: 't', body: 'b' } }));
    const withReplies = new ChatApi({ ...config, endpoints: { ...config.endpoints, autoReply: '/auto', quickReplies: '/quick' } } as unknown as ChatConfig);
    expect(await withReplies.saveAutoReply(reply)).toEqual(reply);
    expect(await withReplies.quickReplies()).toEqual([]);
    expect(await withReplies.createQuickReply('t', 'b')).toEqual({ id: 3, title: 't', body: 'b' });
    expect(await withReplies.updateQuickReply(3, 't', 'b')).toEqual({ id: 3, title: 't', body: 'b' });
    expect(vi.mocked(fetch)).toHaveBeenLastCalledWith('/quick/3', expect.objectContaining({ method: 'PATCH' }));
    await withReplies.deleteQuickReply(3);
    expect(vi.mocked(fetch)).toHaveBeenLastCalledWith('/quick/3', expect.objectContaining({ method: 'DELETE' }));
    await old.saveAutoReply(reply);
    await old.quickReplies();
    await old.createQuickReply('t', 'b');
    await old.updateQuickReply(1, 't', 'b');
    await old.deleteQuickReply(1);
    vi.stubGlobal('fetch', respond({ previews: { '/a b': { title: 'A', subtitle: '', badge: '' } } }));
    expect(await api.linkPreviews(['/a b', '/c'])).toEqual({ '/a b': { title: 'A', subtitle: '', badge: '' } });
    vi.stubGlobal('fetch', respond({ previews: [] }));
    expect(await api.linkPreviews(['/z'])).toEqual({});
  });

  it('keeps the text of a refusal, for a refused channel only (1.21)', async () => {
    vi.stubGlobal('fetch', respond({ ok: false, error: 'channel_denied', message: 'Your plan allows 3 channels.' }, false, 403));
    const error = await new ChatApi(config).openChannel('project:x').catch((e: unknown) => e);
    expect(error).toMatchObject({ status: 403, code: 'channel_denied', reason: 'Your plan allows 3 channels.' });
    expect(channelDeniedReason(error)).toBe('Your plan allows 3 channels.');

    expect(channelDeniedReason(new ChatApiError(403, 'channel_denied'))).toBeNull();
    expect(channelDeniedReason(new ChatApiError(403, 'read_only', 'not for the person'))).toBeNull();
    expect(channelDeniedReason(new Error('channel_denied'))).toBeNull();

    vi.stubGlobal('fetch', respond({ error: 'channel_denied', message: 42 }, false, 403));
    await expect(new ChatApi(config).openChannel('project:x')).rejects.toMatchObject({ code: 'channel_denied', reason: '' });
  });

  it('raises a typed error with the server code, or "error" without a body', async () => {
    vi.stubGlobal('fetch', respond({ error: 'rate_limited' }, false, 429));
    await expect(new ChatApi(config).send('c', 'x')).rejects.toMatchObject({ status: 429, code: 'rate_limited', retryAfter: null });
    // 1.26.1: Retry-After in seconds is kept for the catch-up backoff; an HTTP date or garbage is not.
    const limited = (value: string) => vi.fn().mockResolvedValue({ ok: false, status: 429, headers: new Headers({ 'Retry-After': value }), json: () => Promise.resolve({ error: 'rate_limited' }) });
    vi.stubGlobal('fetch', limited('12'));
    await expect(new ChatApi(config).messages('c', { after: 3 })).rejects.toMatchObject({ status: 429, retryAfter: 12 });
    vi.stubGlobal('fetch', limited('Wed, 21 Oct 2026 07:28:00 GMT'));
    await expect(new ChatApi(config).messages('c', { after: 3 })).rejects.toMatchObject({ status: 429, retryAfter: null });
    vi.stubGlobal('fetch', respond(new Error('no json'), false, 500));
    const error = await new ChatApi(config).conversations().catch((e: unknown) => e);
    expect(error).toBeInstanceOf(ChatApiError);
    expect(error).toMatchObject({ status: 500, code: 'error' });

    // An expired session clears the chat data of this browser.
    window.localStorage.setItem('nowo-chat.draft', 'secret draft');
    window.localStorage.setItem('other-app', 'kept');
    vi.stubGlobal('fetch', respond({ error: 'unauthorized' }, false, 401));
    await expect(new ChatApi(config).conversations()).rejects.toMatchObject({ status: 401 });
    expect(window.localStorage.getItem('nowo-chat.draft')).toBeNull();
    expect(window.localStorage.getItem('other-app')).toBe('kept');
    window.localStorage.removeItem('other-app');

    // A login redirect (firewall entry point) counts as an expired session.
    window.localStorage.setItem('nowo-chat.layout', 'x');
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ ok: true, status: 200, redirected: true, json: () => Promise.reject(new Error('html')) }));
    await expect(new ChatApi(config).conversations()).rejects.toMatchObject({ status: 401, code: 'unauthorized' });
    expect(window.localStorage.getItem('nowo-chat.layout')).toBeNull();
    vi.stubGlobal('fetch', respond(['list'], false, 400));
    await expect(new ChatApi(config).conversations()).rejects.toMatchObject({ code: 'error' });
  });
});
