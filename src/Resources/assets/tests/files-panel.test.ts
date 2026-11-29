import { afterEach, describe, expect, it, vi } from 'vitest';
import { addFilesPanel, FILE_KINDS, type FilesApi, type FilesHost } from '../src/files-panel';
import type { ChatConfig, LinksPage, SharedFile, SharedLink } from '../src/types';

const i18n: Record<string, string> = { files_panel: 'Files and links', files_filter_all: 'All files', files_filter_links: 'Links', files_empty: 'Nothing yet', close: 'Close', error: 'Error', links_load_more: 'More', 'attachment.download': 'Download', links_open: 'Open' };
const shared = (uuid: string): SharedFile => ({ uuid, name: `${uuid}.txt`, extension: 'txt', mediaType: 'text/plain', kind: 'text', size: 2048, state: 'clean', messageUuid: 'm1', createdAt: '2026-11-29T10:00:00+00:00' });
const linksPage = (over: Partial<LinksPage> = {}): LinksPage => ({ pinned: [], links: [{ id: 3, url: 'https://a.example/', title: null, label: 'a.example', host: 'a.example', provider: null, kind: 'link', messageId: 1, messageUuid: 'm1', author: null, createdAt: '2026-11-29T10:00:00+00:00' }], hasMore: false, next: null, providers: [], canManage: false, ...over }) as LinksPage;

function host(api: Partial<FilesApi> = {}, config: Partial<ChatConfig> = {}): { host: FilesHost; api: FilesApi; notice: ReturnType<typeof vi.fn> } {
  const element = document.createElement('section');
  element.innerHTML = '<div class="nowo-chat-window__actions"><button data-part="popout"></button></div><div class="nowo-chat-window__main"></div>';
  document.body.append(element);
  const calls: FilesApi = {
    sharedFiles: vi.fn().mockResolvedValue({ files: [shared('f1')], nextCursor: 'c2' }),
    links: vi.fn().mockResolvedValue(linksPage()),
    uploadAttachment: vi.fn(),
    attachmentDrafts: vi.fn(),
    attachment: vi.fn().mockResolvedValue({ attachment: shared('f1'), url: null }),
    removeAttachment: vi.fn(),
    ...api,
  };
  const notice = vi.fn();
  const icon = (name: string): Element => Object.assign(document.createElement('span'), { textContent: name });
  return {
    host: { config: { i18n, locale: 'en', endpoints: { links: '/l' }, attachments: { files: '/f/__uuid__' }, ...config } as unknown as ChatConfig, api: calls, element, icon, uuid: () => 'c1', notice },
    api: calls,
    notice,
  };
}

describe('files and links tab (2.12)', () => {
  afterEach(() => document.body.replaceChildren());

  it('is absent while the tab is off', () => {
    expect(addFilesPanel(host({}, { attachments: { files: '' } } as unknown as Partial<ChatConfig>).host)).toBeNull();
    const bare = host().host;
    bare.element.replaceChildren();
    expect(addFilesPanel(bare)).toBeNull();
  });

  it('lists files, pages, filters by kind and switches to links', async () => {
    const { host: h, api } = host();
    const panel = addFilesPanel(h);
    expect(panel).not.toBeNull();
    const button = h.element.querySelector<HTMLButtonElement>('[data-part="files"]') as HTMLButtonElement;
    const select = panel?.element.querySelector('select') as HTMLSelectElement;
    expect([...select.options].map((option) => option.value)).toEqual(['', ...FILE_KINDS, 'links']);
    button.click();
    await vi.waitFor(() => expect(panel?.element.querySelectorAll('li')).toHaveLength(1));
    expect(button.getAttribute('aria-expanded')).toBe('true');
    expect(panel?.element.querySelector('.nowo-chat-links__label')?.textContent).toBe('f1.txt');
    const more = panel?.element.querySelector<HTMLButtonElement>('[data-part="files-more"]') as HTMLButtonElement;
    expect(more.hidden).toBe(false);
    vi.mocked(api.sharedFiles).mockResolvedValueOnce({ files: [shared('f2')], nextCursor: null });
    more.click();
    await vi.waitFor(() => expect(panel?.element.querySelectorAll('li')).toHaveLength(2));
    expect(api.sharedFiles).toHaveBeenLastCalledWith('c1', { kind: '', cursor: 'c2' });
    expect(more.hidden).toBe(true);
    select.value = 'image';
    select.dispatchEvent(new Event('change'));
    await vi.waitFor(() => expect(api.sharedFiles).toHaveBeenLastCalledWith('c1', { kind: 'image', cursor: null }));
    select.value = 'links';
    select.dispatchEvent(new Event('change'));
    await vi.waitFor(() => expect(panel?.element.querySelector('a')?.getAttribute('href')).toBe('https://a.example/'));
    expect(panel?.element.querySelector('a')?.getAttribute('rel')).toBe('noopener noreferrer');
    vi.mocked(api.links).mockResolvedValueOnce(linksPage({ hasMore: true, next: 3 }));
    select.dispatchEvent(new Event('change'));
    await vi.waitFor(() => expect(more.hidden).toBe(false));
    more.click();
    await vi.waitFor(() => expect(api.links).toHaveBeenLastCalledWith('c1', { before: 3 }));
    panel?.element.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
    expect(panel?.isOpen).toBe(false);
    expect(button.getAttribute('aria-expanded')).toBe('false');
    panel?.element.dispatchEvent(new KeyboardEvent('keydown', { key: 'a' }));
    button.click();
    expect(panel?.isOpen).toBe(true);
    button.click();
    expect(panel?.isOpen).toBe(false);
  });

  it('shows the empty line, errors, and a failed download notice; no links filter without links', async () => {
    const { host: h, api, notice } = host({ sharedFiles: vi.fn().mockResolvedValue({ files: [], nextCursor: null }) }, { endpoints: {} } as unknown as Partial<ChatConfig>);
    const panel = addFilesPanel(h);
    const select = panel?.element.querySelector('select') as HTMLSelectElement;
    expect([...select.options].map((option) => option.value)).not.toContain('links');
    await panel?.open();
    expect(panel?.element.querySelector('[data-part="files-state"]')?.textContent).toBe('Nothing yet');
    vi.mocked(api.sharedFiles).mockRejectedValueOnce(new Error('down'));
    await panel?.refresh();
    expect(panel?.element.querySelector('[data-part="files-state"]')?.textContent).toBe('Error');
    vi.mocked(api.sharedFiles).mockResolvedValueOnce({ files: [shared('f9')], nextCursor: null });
    await panel?.refresh();
    vi.mocked(api.attachment).mockRejectedValueOnce(new Error('gone'));
    panel?.element.querySelector<HTMLButtonElement>('[data-part="file-download"]')?.click();
    await vi.waitFor(() => expect(notice).toHaveBeenCalledWith('Error'));
    panel?.element.querySelector<HTMLButtonElement>('[data-part="files-close"]')?.click();
    expect(panel?.isOpen).toBe(false);
  });

  it('never renders a link that is not http(s)', async () => {
    const { host: h, api } = host();
    const panel = addFilesPanel(h);
    const base = linksPage().links[0] as SharedLink;
    vi.mocked(api.links).mockResolvedValue(linksPage({ links: [{ ...base, url: 'javascript:alert(1)' }, { ...base, id: 4, url: 'https://b.example/' }] }));
    const select = panel?.element.querySelector('select') as HTMLSelectElement;
    select.value = 'links';
    select.dispatchEvent(new Event('change'));
    await vi.waitFor(() => expect(panel?.element.querySelectorAll('a')).toHaveLength(1));
    expect(panel?.element.querySelector('a')?.getAttribute('href')).toBe('https://b.example/');
  });

  it('drops a stale answer', async () => {
    let release: (value: { files: SharedFile[]; nextCursor: null }) => void = () => undefined;
    const slow = new Promise<{ files: SharedFile[]; nextCursor: null }>((resolve) => {
      release = resolve;
    });
    const { host: h, api } = host();
    vi.mocked(api.sharedFiles).mockReturnValueOnce(slow).mockResolvedValueOnce({ files: [shared('new')], nextCursor: null });
    const panel = addFilesPanel(h);
    const first = panel?.refresh();
    await panel?.refresh();
    release({ files: [shared('old')], nextCursor: null });
    await first;
    expect(panel?.element.querySelector('.nowo-chat-links__label')?.textContent).toBe('new.txt');
    vi.mocked(api.links).mockReturnValueOnce(new Promise(() => undefined));
  });
});
