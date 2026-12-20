import { describe, expect, it, vi } from 'vitest';
import { hiddenUnreadLine, outsideContextNotice, requestContextSwitch, WEB_CONTEXT_SWITCH_EVENT } from '../src/web-context';
import type { WebContextSwitchDetail } from '../src/types';

const i18n: Record<string, string> = {
  web_context_hidden_unread: 'Unread in other accounts: %count%',
  web_context_hidden_unread_named: 'Unread in %name%: %count%',
  web_context_switch: 'Show',
  web_context_outside: 'This conversation is in %name%.',
};

describe('web context (2.27)', () => {
  it('draws no line while nothing hidden is unread', () => {
    expect(hiddenUnreadLine(i18n, 0, [])).toBeNull();
  });

  it('names the one context and asks for it', () => {
    const line = hiddenUnreadLine(i18n, 3, [{ key: 'org:acme', name: 'Acme', unread: 3 }]) as HTMLElement;
    document.body.append(line);
    const text = line.querySelector('[data-part="web-context-text"]') as HTMLElement;
    const button = line.querySelector<HTMLButtonElement>('[data-part="web-context-switch"]') as HTMLButtonElement;
    expect(text.textContent).toBe('Unread in Acme: 3');
    expect(button.textContent).toBe('Show');
    expect(button.type).toBe('button');
    expect(button.getAttribute('aria-describedby')).toBe(text.id);
    expect(line.dataset.context).toBe('org:acme');
    expect(line.dataset.testid).toBe('nowo-chat-hidden-unread');

    const seen: (WebContextSwitchDetail & { cancelable: boolean; bubbles: boolean })[] = [];
    const listener = (event: Event): void => {
      const custom = event as CustomEvent<WebContextSwitchDetail>;
      seen.push({ ...custom.detail, cancelable: custom.cancelable, bubbles: custom.bubbles });
    };
    document.addEventListener(WEB_CONTEXT_SWITCH_EVENT, listener);
    button.click();
    document.removeEventListener(WEB_CONTEXT_SWITCH_EVENT, listener);
    expect(seen).toEqual([{ context: 'org:acme', cancelable: true, bubbles: true }]);
    line.remove();
  });

  it('asks with a null context when several contexts hold the hidden unread messages', () => {
    const line = hiddenUnreadLine(i18n, 5, [{ key: 'a', name: 'A', unread: 2 }, { key: 'b', name: 'B', unread: 3 }]) as HTMLElement;
    expect(line.textContent).toContain('Unread in other accounts: 5');
    expect(line.dataset.context).toBeUndefined();
    const listener = vi.fn((event: Event) => (event as CustomEvent<WebContextSwitchDetail>).detail.context);
    line.addEventListener(WEB_CONTEXT_SWITCH_EVENT, listener);
    (line.querySelector('button') as HTMLButtonElement).click();
    expect(listener).toHaveReturnedWith(null);
  });

  it('says whether the host prevented the default', () => {
    const element = document.createElement('div');
    expect(requestContextSwitch(element, 'x')).toBe(true);
    element.addEventListener(WEB_CONTEXT_SWITCH_EVENT, (event) => event.preventDefault());
    expect(requestContextSwitch(element, 'x')).toBe(false);
  });

  it('builds the outside-context notice', () => {
    const notice = outsideContextNotice(i18n, { key: 'org:acme', name: '<b>Acme</b>' });
    expect(notice.dataset.part).toBe('outside-context');
    expect(notice.dataset.testid).toBe('nowo-chat-outside-context');
    expect(notice.querySelector('[data-part="web-context-text"]')?.textContent).toBe('This conversation is in <b>Acme</b>.');
    expect(notice.querySelector('b')).toBeNull();
  });
});
