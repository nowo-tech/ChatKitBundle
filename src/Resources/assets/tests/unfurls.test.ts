import { describe, expect, it, vi } from 'vitest';
import { isWebUrl, renderUnfurls, UnfurlBatcher } from '../src/unfurls';
import type { LinkUnfurl } from '../src/types';

const i18n: Record<string, string> = { 'unfurl.remove': 'Remove preview' };
const card = (over: Partial<LinkUnfurl> = {}): LinkUnfurl => ({ url: 'https://news.example/a', title: '<img src=x onerror=alert(1)>', description: 'Desc', siteName: 'News', image: { url: '/proxy/a.png', width: 120, height: 60 }, ...over });
const sync = (flush: () => void): void => flush();

describe('link unfurls (2.12)', () => {
  it('follows http(s) links only', () => {
    expect(isWebUrl('https://a.example/')).toBe(true);
    expect(isWebUrl('http://a.example/')).toBe(true);
    expect(isWebUrl('javascript:alert(1)')).toBe(false);
    expect(isWebUrl('data:text/html,x')).toBe(false);
    expect(isWebUrl('not a url')).toBe(false);
  });

  it('batches messages per conversation', async () => {
    const api = { unfurls: vi.fn().mockImplementation(async (conversation: string) => (conversation === 'c1' ? { m1: [card()] } : {})), removeUnfurls: vi.fn() };
    const flushes: (() => void)[] = [];
    const batcher = new UnfurlBatcher(api, (flush) => flushes.push(flush));
    const one = batcher.cards('c1', 'm1');
    const two = batcher.cards('c1', 'm1');
    const other = batcher.cards('c2', 'm9');
    expect(flushes).toHaveLength(1);
    flushes[0]?.();
    expect(await one).toEqual([card()]);
    expect(await two).toEqual([card()]);
    expect(await other).toEqual([]);
    expect(api.unfurls).toHaveBeenCalledWith('c1', ['m1']);
    expect(api.unfurls).toHaveBeenCalledWith('c2', ['m9']);
  });

  it('a failed call is no card, and the default scheduler is a microtask', async () => {
    const failing = new UnfurlBatcher({ unfurls: vi.fn().mockRejectedValue(new Error('down')), removeUnfurls: vi.fn() }, sync);
    expect(await failing.cards('c', 'm')).toEqual([]);
    const later = new UnfurlBatcher({ unfurls: vi.fn().mockResolvedValue({ m: [card()] }), removeUnfurls: vi.fn() });
    expect(await later.cards('c', 'm')).toHaveLength(1);
  });

  it('renders text only, a host image and safe links', () => {
    const holder = renderUnfurls([card(), card({ url: 'javascript:alert(1)' }), card({ title: '' }), card({ url: 'https://b.example/', image: { url: 'https://tracker.example/p.png', width: null, height: null }, description: null, siteName: null })], i18n, null);
    expect(holder).not.toBeNull();
    const links = holder?.querySelectorAll('a') ?? [];
    expect(links).toHaveLength(2);
    expect(links[0]?.getAttribute('rel')).toBe('noopener noreferrer nofollow');
    expect(links[0]?.getAttribute('target')).toBe('_blank');
    expect(holder?.querySelector('.nowo-chat-unfurl__title')?.textContent).toBe('<img src=x onerror=alert(1)>');
    expect(holder?.querySelectorAll('img')).toHaveLength(1);
    expect(holder?.querySelector('img')?.getAttribute('referrerpolicy')).toBe('no-referrer');
    expect(holder?.querySelector('.nowo-chat-unfurls__remove')).toBeNull();
    expect(renderUnfurls([card({ url: 'ftp://x' })], i18n, null)).toBeNull();
  });

  it('the author removes the cards; a failed removal keeps them', async () => {
    let fail = true;
    const remove = vi.fn().mockImplementation(async () => {
      if (fail) {
        throw new Error('no');
      }
    });
    const holder = renderUnfurls([card()], i18n, remove) as HTMLElement;
    document.body.append(holder);
    const button = holder.querySelector<HTMLButtonElement>('.nowo-chat-unfurls__remove') as HTMLButtonElement;
    button.click();
    expect(button.disabled).toBe(true);
    await vi.waitFor(() => expect(button.disabled).toBe(false));
    expect(holder.isConnected).toBe(true);
    fail = false;
    button.click();
    await vi.waitFor(() => expect(holder.isConnected).toBe(false));
  });
});
