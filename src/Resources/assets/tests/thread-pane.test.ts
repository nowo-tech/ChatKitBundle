import { afterEach, describe, expect, it, vi } from 'vitest';
import { PANE_WIDTH_KEY, ThreadPanel, type ThreadApi, type ThreadComposer } from '../src/thread-panel';
import type { ChatMessage, ThreadPage } from '../src/types';

/** 2.41 (spec 026): the non-modal thread pane — mount, header, divider line, grouping, keyboard, resize, deep links. */
const i18n = {
  thread_title: 'Thread', thread_older: 'Earlier', thread_replies: 'Replies', thread_reply_label: 'Reply', thread_one_reply: '1 reply', thread_replies_count: '%count% replies',
  send: 'Send', close: 'Close', error: 'Error', thread_in: 'Thread in %name%', thread_close: 'Close thread', thread_back: 'Back to %name%', thread_resize: 'Resize', thread_show_in: 'Show in %name%',
};
const message = (id: number, over: Partial<ChatMessage> = {}): ChatMessage => ({
  id, uuid: `m-${id}`, authorUuid: 'u', authorName: 'Ana', authorInitials: 'A', mine: false, kind: 'text', html: `<p>text ${id}</p>`,
  createdAt: '2026-10-15T10:00:00Z', edited: false, deleted: false, moderated: false, ...over,
});
const root = message(1, { thread: { count: 3, lastReplyAt: null } });
const replies = [message(5, { threadRootUuid: 'm-1' }), message(6, { threadRootUuid: 'm-1' }), message(7, { threadRootUuid: 'm-1', authorUuid: 'v', authorName: 'Bea' })];
const page = (over: Partial<ThreadPage> = {}): ThreadPage => ({ root, replies, hasMore: false, replyCount: 3, readUpTo: 7, following: true, ...over });
const api = (over: Partial<ThreadApi> = {}): ThreadApi => ({
  thread: vi.fn().mockResolvedValue(page()),
  threadReply: vi.fn().mockResolvedValue({ message: message(9, { threadRootUuid: 'm-1' }), root: { ...root, thread: { count: 4, lastReplyAt: null } } }),
  threadRead: vi.fn().mockResolvedValue(undefined),
  ...over,
});
/** A line as the window draws it: `data-group` says whether it starts a group. */
const render = vi.fn((line: ChatMessage, groupStart: boolean, role: 'root' | 'reply') => {
  const article = document.createElement('article');
  article.className = 'nowo-chat-msg';
  article.dataset.id = String(line.id);
  article.dataset.group = groupStart ? '1' : '0';
  article.dataset.role = role;
  article.textContent = line.html;
  return article;
});
const base = (over: Record<string, unknown> = {}) => ({ api: api(), i18n, locale: 'en', conversationUuid: 'c', message: root, canSend: true, maxLength: 100, returnTo: null, ...over });

function windowEl(): HTMLElement {
  const element = document.createElement('section');
  element.className = 'nowo-chat-window nowo-chat-window--page';
  document.body.append(element);
  return element;
}

describe('thread pane (2.41)', () => {
  afterEach(() => {
    document.body.replaceChildren();
    window.localStorage.clear();
    vi.useRealTimers();
  });

  it('is a labelled complementary landmark inside the window, with the window lines grouped by author', async () => {
    const mount = windowEl();
    const panel = new ThreadPanel(base({ mount, channelLabel: '#general', renderMessage: render }));
    expect(panel.element.tagName).toBe('ASIDE');
    expect(panel.element.getAttribute('aria-label')).toBe('Thread in #general');
    expect(panel.element.parentElement).toBe(mount);
    expect(mount.classList.contains('has-thread-pane')).toBe(true);
    expect(panel.element.querySelector('[data-part="thread-close"]')?.getAttribute('aria-label')).toBe('Close thread');
    expect(panel.element.querySelector('[data-part="thread-back"]')?.getAttribute('aria-label')).toBe('Back to #general');
    // Without showInChannel the name is text.
    expect(panel.element.querySelector('[data-part="thread-channel"]')?.tagName).toBe('SPAN');
    expect(panel.element.querySelector('[data-part="thread-resizer"]')?.getAttribute('role')).toBe('separator');
    await vi.waitFor(() => expect(panel.element.querySelectorAll('[data-part="thread-reply"]')).toHaveLength(3));
    expect(panel.element.querySelector('[data-part="thread-root"] article')?.getAttribute('data-role')).toBe('root');
    expect(panel.element.querySelector('[data-part="thread-count"]')?.textContent).toBe('3 replies');
    const groups = [...panel.element.querySelectorAll<HTMLElement>('[data-part="thread-replies"] article')].map((line) => line.dataset.group);
    expect(groups).toEqual(['1', '0', '1']);
    expect(panel.find(1)?.uuid).toBe('m-1');
    expect(panel.find(6)?.uuid).toBe('m-6');
    expect(panel.find(99)).toBeUndefined();
    expect(panel.contains(panel.element.querySelector('article'))).toBe(true);
    expect(panel.contains(null)).toBe(false);
    panel.notify('Copied');
    expect(panel.element.querySelector('[data-part="thread-status"]')?.textContent).toBe('Copied');
    // The input box is the plain one (no composer given), and is focused.
    expect(document.activeElement).toBe(panel.replyBox());
  });

  it('closes on Escape (not when an inner control used it) and gives focus back; the back and close buttons too', async () => {
    const mount = windowEl();
    const opener = document.createElement('button');
    mount.append(opener);
    const onWindow = vi.fn();
    mount.addEventListener('keydown', onWindow);
    const closed = vi.fn();
    const panel = new ThreadPanel(base({ mount, renderMessage: render, returnTo: () => opener, closed }));
    await vi.waitFor(() => expect(panel.element.querySelectorAll('[data-part="thread-reply"]')).toHaveLength(3));
    // A mention list or an editor handles its own Escape first (defaultPrevented): the pane stays.
    const used = new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true });
    used.preventDefault();
    panel.replyBox()?.dispatchEvent(used);
    expect(panel.element.isConnected).toBe(true);
    panel.replyBox()?.dispatchEvent(new KeyboardEvent('keydown', { key: 'a', bubbles: true }));
    panel.replyBox()?.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }));
    expect(panel.element.isConnected).toBe(false);
    // The window never sees it (it would minimise).
    expect(onWindow.mock.calls.filter(([event]) => (event as KeyboardEvent).key === 'Escape')).toHaveLength(0);
    expect(mount.classList.contains('has-thread-pane')).toBe(false);
    expect(document.activeElement).toBe(opener);
    expect(closed).toHaveBeenCalledTimes(1);
    panel.close();
    expect(closed).toHaveBeenCalledTimes(1);

    for (const button of ['thread-back', 'thread-close']) {
      const again = new ThreadPanel(base({ mount, renderMessage: render, returnTo: opener }));
      (again.element.querySelector(`[data-part="${button}"]`) as HTMLButtonElement).click();
      expect(again.element.isConnected).toBe(false);
      expect(document.activeElement).toBe(opener);
    }
    // Focus elsewhere at close time stays where it is.
    const elsewhere = document.createElement('input');
    document.body.append(elsewhere);
    const third = new ThreadPanel(base({ mount, renderMessage: render, returnTo: opener }));
    elsewhere.focus();
    third.close();
    expect(document.activeElement).toBe(elsewhere);
  });

  it('the #channel link shows the root in the channel; over the channel it closes the pane first', async () => {
    const mount = windowEl();
    const showInChannel = vi.fn();
    const panel = new ThreadPanel(base({ mount, channelLabel: '#general', showInChannel, renderMessage: render, returnTo: () => null }));
    const link = panel.element.querySelector('[data-part="thread-channel"]') as HTMLButtonElement;
    expect(link.tagName).toBe('BUTTON');
    expect(link.title).toBe('Show in #general');
    await vi.waitFor(() => expect(panel.element.querySelectorAll('[data-part="thread-reply"]')).toHaveLength(3));
    // Docked: the pane starts right of the window's left edge and stays open.
    vi.spyOn(panel.element, 'getBoundingClientRect').mockReturnValue({ left: 600, width: 400 } as DOMRect);
    vi.spyOn(mount, 'getBoundingClientRect').mockReturnValue({ left: 0, width: 1000 } as DOMRect);
    link.click();
    expect(showInChannel).toHaveBeenLastCalledWith(expect.objectContaining({ uuid: 'm-1' }));
    expect(panel.element.isConnected).toBe(true);
    // Over the channel (jsdom has no layout): it gives way.
    vi.mocked(panel.element.getBoundingClientRect).mockReturnValue({ left: 0, width: 400 } as DOMRect);
    link.click();
    expect(panel.element.isConnected).toBe(false);
    expect(showInChannel).toHaveBeenCalledTimes(2);
  });

  it('resizes with the arrow keys, Home, End and the pointer, and remembers the width', async () => {
    const mount = windowEl();
    window.localStorage.setItem(PANE_WIDTH_KEY, '500');
    const panel = new ThreadPanel(base({ mount, renderMessage: render }));
    expect(mount.style.getPropertyValue('--nowo-chat-thread-pane-width')).toBe('500px');
    let width = 400;
    vi.spyOn(panel.element, 'getBoundingClientRect').mockImplementation(() => ({ left: 600, width }) as DOMRect);
    vi.spyOn(mount, 'getBoundingClientRect').mockReturnValue({ left: 0, width: 1200 } as DOMRect);
    const resizer = panel.element.querySelector('[data-part="thread-resizer"]') as HTMLElement;
    resizer.dispatchEvent(new FocusEvent('focus'));
    expect(resizer.getAttribute('aria-valuemin')).toBe('300');
    expect(resizer.getAttribute('aria-valuemax')).toBe('920');
    expect(resizer.getAttribute('aria-valuenow')).toBe('400');
    const key = (name: string, shiftKey = false) => resizer.dispatchEvent(new KeyboardEvent('keydown', { key: name, shiftKey, cancelable: true }));
    key('ArrowLeft');
    expect(mount.style.getPropertyValue('--nowo-chat-thread-pane-width')).toBe('416px');
    key('ArrowRight', true);
    expect(mount.style.getPropertyValue('--nowo-chat-thread-pane-width')).toBe('336px');
    key('Home');
    expect(mount.style.getPropertyValue('--nowo-chat-thread-pane-width')).toBe('300px');
    key('End');
    expect(mount.style.getPropertyValue('--nowo-chat-thread-pane-width')).toBe('920px');
    expect(window.localStorage.getItem(PANE_WIDTH_KEY)).toBe('920');
    key('Tab');
    // Pointer: dragging 100px to the left widens it by 100px.
    width = 400;
    resizer.dispatchEvent(Object.assign(new MouseEvent('pointerdown', { button: 2, clientX: 600 }), { pointerId: 1 }));
    expect(resizer.classList.contains('is-dragging')).toBe(false);
    resizer.dispatchEvent(Object.assign(new MouseEvent('pointerdown', { button: 0, clientX: 600, cancelable: true }), { pointerId: 1 }));
    expect(resizer.classList.contains('is-dragging')).toBe(true);
    resizer.dispatchEvent(new MouseEvent('pointermove', { clientX: 500 }));
    expect(mount.style.getPropertyValue('--nowo-chat-thread-pane-width')).toBe('500px');
    resizer.dispatchEvent(new MouseEvent('pointerup'));
    expect(resizer.classList.contains('is-dragging')).toBe(false);
    resizer.dispatchEvent(new MouseEvent('pointermove', { clientX: 0 }));
    expect(mount.style.getPropertyValue('--nowo-chat-thread-pane-width')).toBe('500px');
    panel.close();
  });

  it('keeps working without storage', () => {
    const mount = windowEl();
    const get = vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => {
      throw new Error('blocked');
    });
    vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
      throw new Error('blocked');
    });
    const panel = new ThreadPanel(base({ mount, renderMessage: render }));
    expect(get).toHaveBeenCalled();
    expect(mount.style.getPropertyValue('--nowo-chat-thread-pane-width')).toBe('');
    const resizer = panel.element.querySelector('[data-part="thread-resizer"]') as HTMLElement;
    resizer.dispatchEvent(new KeyboardEvent('keydown', { key: 'Home', cancelable: true }));
    expect(mount.style.getPropertyValue('--nowo-chat-thread-pane-width')).toBe('300px');
  });

  it('uses the window composer, keeps a line being edited and scrolls to the latest reply', async () => {
    const mount = windowEl();
    const form = document.createElement('form');
    const input = document.createElement('textarea');
    const send = document.createElement('button');
    form.append(input, send);
    let submit = (): void => undefined;
    const composer: ThreadComposer = {
      element: form, input, send,
      encode: vi.fn(() => `${input.value} <@u>`),
      clear: vi.fn(() => {
        input.value = '';
      }),
      onSubmit: (run) => {
        submit = run;
      },
      changed: vi.fn(),
    };
    let editing = 0;
    const client = api();
    const panel = new ThreadPanel(base({ api: client, mount, renderMessage: render, composer, isEditing: (id: number) => id === editing }));
    expect(form.classList.contains('nowo-chat-thread-panel__composer')).toBe(true);
    expect(document.activeElement).toBe(input);
    const body = panel.element.querySelector('[data-part="thread-body"]') as HTMLElement;
    Object.defineProperty(body, 'scrollHeight', { configurable: true, value: 900 });
    Object.defineProperty(body, 'clientHeight', { configurable: true, value: 300 });
    await vi.waitFor(() => expect(panel.element.querySelectorAll('[data-part="thread-reply"]')).toHaveLength(3));
    expect(body.scrollTop).toBe(900);
    // A line being edited keeps its node through a repaint (the typed text survives); the root too.
    const editedRow = panel.element.querySelector('[data-id="6"]') as HTMLElement;
    const rootLine = panel.element.querySelector('[data-part="thread-root"] article') as HTMLElement;
    editing = 6;
    panel.receive({ ...(replies[1] as ChatMessage), html: '<p>changed</p>' });
    expect(panel.element.querySelector('[data-id="6"]')).toBe(editedRow);
    editing = 1;
    panel.updateRoot({ ...root, html: '<p>root changed</p>' });
    expect(panel.element.querySelector('[data-part="thread-root"] article')).toBe(rootLine);
    editing = 0;
    // Scrolled up: someone else's reply does not move the pane; one's own does.
    body.scrollTop = 0;
    panel.receive(message(8, { threadRootUuid: 'm-1' }));
    expect(body.scrollTop).toBe(0);
    input.value = 'hi';
    submit();
    await vi.waitFor(() => expect(client.threadReply).toHaveBeenCalledWith('c', 'm-1', 'hi <@u>', expect.any(String), { attachments: [], broadcast: false }));
    await vi.waitFor(() => expect(composer.clear).toHaveBeenCalled());
    expect(composer.changed).toHaveBeenCalled();
    expect(body.scrollTop).toBe(900);
    // A realtime copy of an own reply stays own.
    panel.receive({ ...message(9, { threadRootUuid: 'm-1' }), mine: false, edited: true });
    expect(panel.find(9)?.mine).toBe(true);
    panel.focusComposer();
    expect(document.activeElement).toBe(input);
  });

  it('opens at a deep-linked reply, highlighted; older replies keep the scroll position', async () => {
    vi.useFakeTimers({ toFake: ['setTimeout'] });
    const mount = windowEl();
    const scrollIntoView = vi.fn();
    Element.prototype.scrollIntoView = scrollIntoView;
    const client = api({ thread: vi.fn().mockResolvedValue(page({ hasMore: true })) });
    const wrapped = vi.fn((line: ChatMessage, groupStart: boolean, role: 'root' | 'reply') => {
      const outer = document.createElement('div');
      outer.append(render(line, groupStart, role));
      return outer;
    });
    const panel = new ThreadPanel(base({ api: client, mount, renderMessage: wrapped, highlight: 'm-6', canSend: false }));
    // Read-only: the close button gets focus, the reply box is not offered.
    expect(document.activeElement).toBe(panel.element.querySelector('[data-part="thread-close"]'));
    expect(panel.replyBox()).toBeNull();
    panel.focusComposer();
    await vi.waitFor(() => expect(panel.element.querySelector('[data-id="6"] .nowo-chat-msg')?.classList.contains('is-highlighted')).toBe(true));
    expect(scrollIntoView).toHaveBeenCalledWith({ block: 'center' });
    vi.advanceTimersByTime(2_000);
    expect(panel.element.querySelector('[data-id="6"] .nowo-chat-msg')?.classList.contains('is-highlighted')).toBe(false);
    const body = panel.element.querySelector('[data-part="thread-body"]') as HTMLElement;
    let height = 600;
    Object.defineProperty(body, 'scrollHeight', { configurable: true, get: () => height });
    body.scrollTop = 40;
    vi.mocked(client.thread).mockImplementationOnce(async () => {
      height = 800;
      return page({ replies: [message(3, { threadRootUuid: 'm-1' })], hasMore: false });
    });
    (panel.element.querySelector('[data-part="thread-older"]') as HTMLButtonElement).click();
    await vi.waitFor(() => expect(panel.element.querySelectorAll('[data-part="thread-reply"]')).toHaveLength(4));
    // jsdom: scrollHeight is read before and after the older page went in.
    expect(body.scrollTop).toBeGreaterThanOrEqual(40);
    // A deep link to a reply that is not on the page does nothing.
    const missing = new ThreadPanel(base({ api: api(), mount, renderMessage: render, highlight: 'gone' }));
    await vi.waitFor(() => expect(missing.element.querySelectorAll('[data-part="thread-reply"]')).toHaveLength(3));
    expect(missing.element.querySelector('.is-highlighted')).toBeNull();
  });

  it('floats at the page edge when no window hosts it', () => {
    const panel = new ThreadPanel(base({}));
    expect(panel.element.parentElement).toBe(document.body);
    expect(panel.element.classList.contains('nowo-chat-thread-panel--floating')).toBe(true);
    expect(panel.element.getAttribute('aria-label')).toBe('Thread');
    expect(panel.element.querySelector('[data-part="thread-resizer"]')).toBeNull();
    expect(panel.element.querySelector('[data-part="thread-back"]')?.getAttribute('aria-label')).toBe('Close thread');
    panel.close();
  });
});
