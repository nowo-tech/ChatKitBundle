import { describe, expect, it, vi } from 'vitest';
import type { ChatApi } from '../src/api';
import { ThreadView, type ThreadHost } from '../src/thread';
import type { ChatConfig, ConversationSummary, WebContextSwitchDetail } from '../src/types';
import { WEB_CONTEXT_SWITCH_EVENT } from '../src/web-context';
import { templates } from './support';

const i18n: Record<string, string> = { conversation_label: 'Conversation with %name%', web_context_switch: 'Show', web_context_outside: 'This conversation is in %name%.' };

const summary = (over: Partial<ConversationSummary> = {}): ConversationSummary => ({
  uuid: 'c1', kind: 'channel', title: 'Room', subtitle: 'Channel', initials: 'RO', peerUuid: null, channelKey: 'room', supportStatus: null,
  canSend: true, peerOnline: false, unread: 0, lastMessageAt: null, lastMessage: null, ...over,
});

function view(over: Partial<ConversationSummary> = {}): ThreadView {
  const api = { messages: vi.fn().mockResolvedValue({ messages: [], hasMore: false, readUpTo: null, readers: [] }), pins: vi.fn().mockResolvedValue({ pins: [], canPin: false }) };
  const host: ThreadHost = {
    config: { i18n, endpoints: { page: '/chat/__uuid__' }, userUuid: 'me', locale: 'en', maxLength: 50, editWindowSeconds: 900, reactions: ['👍'], isAgent: false, prefs: { sound: 'pop', buzz: true, presence: true } } as ChatConfig,
    api: api as unknown as ChatApi,
    templates: templates(),
    minimise: vi.fn(), close: vi.fn(), saveDraft: vi.fn(), draft: vi.fn().mockReturnValue(''),
    messagesChanged: vi.fn(), read: vi.fn(), isMobile: vi.fn().mockReturnValue(false), conversationChanged: vi.fn(),
    replaceWith: vi.fn(), linkPreview: vi.fn().mockResolvedValue(null),
  };
  const thread = new ThreadView(host, summary(over));
  document.body.append(thread.element);
  return thread;
}

const notice = (thread: ThreadView) => thread.element.querySelector<HTMLElement>('[data-part="outside-context"]');

describe('ThreadView outside the web context (2.27)', () => {
  it('shows no notice without outsideContext', () => {
    const thread = view();
    expect(notice(thread)).toBeNull();
    thread.applySummary(summary({ outsideContext: null }));
    expect(notice(thread)).toBeNull();
  });

  it('names the context under the header, keeps it while unchanged and asks the host to switch', () => {
    const thread = view({ outsideContext: { key: 'org:acme', name: 'Acme' } });
    const shown = notice(thread) as HTMLElement;
    expect(shown.textContent).toContain('This conversation is in Acme.');
    expect(shown.previousElementSibling?.getAttribute('data-part')).toBe('context');

    const asked: (string | null)[] = [];
    document.addEventListener(WEB_CONTEXT_SWITCH_EVENT, (event) => asked.push((event as CustomEvent<WebContextSwitchDetail>).detail.context), { once: true });
    (shown.querySelector('button') as HTMLButtonElement).click();
    expect(asked).toEqual(['org:acme']);

    thread.applySummary(summary({ outsideContext: { key: 'org:acme', name: 'Acme' } }));
    expect(notice(thread)).toBe(shown);
    thread.applySummary(summary({ outsideContext: { key: 'org:beta', name: 'Beta' } }));
    expect(notice(thread)?.textContent).toContain('Beta');
    expect(notice(thread)?.dataset.context).toBe('org:beta');
    thread.applySummary(summary({ outsideContext: { key: 'org:beta', name: 'Beta 2' } }));
    expect(notice(thread)?.textContent).toContain('Beta 2');
    thread.applySummary(summary());
    expect(notice(thread)).toBeNull();
    thread.element.remove();
  });
});
