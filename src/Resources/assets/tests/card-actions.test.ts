import { afterEach, describe, expect, it, vi } from 'vitest';
import { ChatApiError } from '../src/api';
import { cardActionError, wireCardRuns, type CardActionHost } from '../src/card-actions';

const i18n = { card_action_forbidden: 'Not allowed', card_action_invalid_value: 'Not an option', card_action_failed: 'Failed', card_action_no_options: 'No options', card_action_choose: 'Choose…' };

function card(): HTMLElement {
  const bubble = document.createElement('div');
  bubble.innerHTML =
    '<div class="nowo-chat-card" data-card-type="alert" data-card-id="a1">' +
    '<button type="button" data-card-action="resolve" data-card-run="post">Resolve</button>' +
    '<button type="button" data-card-action="assign" data-card-run="select" aria-expanded="false">Assign</button>' +
    '<button type="button" data-card-run="post">No key</button>' +
    '</div><div class="nowo-chat-card"><button type="button" data-card-action="x" data-card-run="post">Orphan</button></div>';
  document.body.append(bubble);
  return bubble;
}

function host(over: Partial<CardActionHost> = {}): CardActionHost & { notices: string[] } {
  const notices: string[] = [];
  return {
    cardActionOptions: vi.fn(async () => [
      { value: 'm-ana', label: 'Ana' },
      { value: 'm-luis', label: '<b>Luis</b>' },
    ]),
    runCardAction: vi.fn(async () => ({ notice: 'Done', replayed: false })),
    notify: (text: string) => notices.push(text),
    i18n,
    notices,
    ...over,
  };
}

const button = (bubble: HTMLElement, action: string): HTMLButtonElement => bubble.querySelector<HTMLButtonElement>(`[data-card-action="${action}"]`) as HTMLButtonElement;
const flush = async (): Promise<void> => {
  for (let i = 0; i < 5; i++) {
    await Promise.resolve();
  }
};

describe('card actions (2.16)', () => {
  afterEach(() => {
    document.body.replaceChildren();
  });

  it('maps refusals to the dock strings', () => {
    expect(cardActionError(new ChatApiError(403, 'card_action_forbidden'), i18n)).toBe('Not allowed');
    expect(cardActionError(new ChatApiError(422, 'card_action_invalid_value'), i18n)).toBe('Not an option');
    expect(cardActionError(new ChatApiError(404, 'not_found'), i18n)).toBe('Failed');
    expect(cardActionError(new Error('x'), i18n)).toBe('Failed');
  });

  it('posts once per click, with a fresh key, and is disabled meanwhile', async () => {
    const bubble = card();
    let release: (value: { notice: string; replayed: boolean }) => void = () => undefined;
    const pending = new Promise<{ notice: string; replayed: boolean }>((resolve) => {
      release = resolve;
    });
    const dock = host({ runCardAction: vi.fn(() => pending) });
    wireCardRuns(bubble, 'c', 'm', dock);
    const resolve = button(bubble, 'resolve');
    resolve.click();
    expect(resolve.disabled).toBe(true);
    expect(resolve.getAttribute('aria-busy')).toBe('true');
    resolve.click();
    expect(dock.runCardAction).toHaveBeenCalledTimes(1);
    const [target, value, key] = vi.mocked(dock.runCardAction).mock.calls[0] as [unknown, unknown, string];
    expect(target).toEqual({ conversation: 'c', message: 'm', type: 'alert', id: 'a1', action: 'resolve' });
    expect(value).toBeNull();
    expect(key.length).toBeGreaterThan(8);
    release({ notice: 'Resolved', replayed: false });
    await flush();
    expect(resolve.disabled).toBe(false);
    expect(resolve.hasAttribute('aria-busy')).toBe(false);
    expect(dock.notices).toEqual(['Resolved']);
    // A second click is a new request with a new key; an empty notice says nothing; a refusal is told.
    vi.mocked(dock.runCardAction).mockResolvedValueOnce({ notice: '', replayed: true }).mockRejectedValueOnce(new ChatApiError(403, 'card_action_forbidden'));
    resolve.click();
    await flush();
    resolve.click();
    await flush();
    expect(vi.mocked(dock.runCardAction).mock.calls[1]?.[2]).not.toBe(key);
    expect(dock.notices).toEqual(['Resolved', 'Not allowed']);
    // Buttons without an action or outside a typed card are left alone.
    expect(bubble.querySelector<HTMLButtonElement>('button:not([data-card-action])')?.click()).toBeUndefined();
    button(bubble, 'x').click();
    expect(dock.runCardAction).toHaveBeenCalledTimes(3);
  });

  it('shows the options in a native select and sends the chosen one', async () => {
    const bubble = card();
    const dock = host();
    wireCardRuns(bubble, 'c', 'm', dock);
    const assign = button(bubble, 'assign');
    assign.click();
    assign.click();
    await flush();
    expect(dock.cardActionOptions).toHaveBeenCalledTimes(1);
    const select = bubble.querySelector('select') as HTMLSelectElement;
    expect(assign.hidden).toBe(true);
    expect(assign.getAttribute('aria-expanded')).toBe('true');
    expect(select.required).toBe(true);
    expect(select.getAttribute('aria-label')).toBe('Assign');
    expect(document.activeElement).toBe(select);
    expect([...select.options].map((option) => [option.value, option.textContent, option.disabled])).toEqual([
      ['', 'Choose…', true],
      ['m-ana', 'Ana', false],
      ['m-luis', '<b>Luis</b>', false],
    ]);
    assign.click();
    expect(dock.cardActionOptions).toHaveBeenCalledTimes(1);
    select.value = 'm-luis';
    select.dispatchEvent(new Event('change'));
    await flush();
    expect(bubble.querySelector('select')).toBeNull();
    expect(assign.hidden).toBe(false);
    expect(assign.getAttribute('aria-expanded')).toBe('false');
    expect(vi.mocked(dock.runCardAction).mock.calls[0]?.[1]).toBe('m-luis');
    expect(dock.notices).toEqual(['Done']);
  });

  it('closes on Escape or blur without a choice, and tells when there is nothing to choose', async () => {
    const bubble = card();
    const dock = host();
    wireCardRuns(bubble, 'c', 'm', dock);
    const assign = button(bubble, 'assign');
    assign.click();
    await flush();
    let select = bubble.querySelector('select') as HTMLSelectElement;
    select.dispatchEvent(new KeyboardEvent('keydown', { key: 'a' }));
    expect(select.isConnected).toBe(true);
    select.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', cancelable: true }));
    expect(select.isConnected).toBe(false);
    expect(document.activeElement).toBe(assign);
    assign.click();
    await flush();
    select = bubble.querySelector('select') as HTMLSelectElement;
    select.dispatchEvent(new Event('blur'));
    expect(select.isConnected).toBe(false);
    // A change back to the placeholder sends nothing; a blur after it was closed does nothing.
    assign.click();
    await flush();
    select = bubble.querySelector('select') as HTMLSelectElement;
    select.value = '';
    select.dispatchEvent(new Event('change'));
    select.dispatchEvent(new Event('blur'));
    expect(dock.runCardAction).not.toHaveBeenCalled();

    vi.mocked(dock.cardActionOptions).mockResolvedValueOnce([]).mockRejectedValueOnce(new ChatApiError(403, 'card_action_forbidden'));
    assign.click();
    await flush();
    assign.click();
    await flush();
    expect(dock.notices).toEqual(['No options', 'Not allowed']);
    expect(assign.disabled).toBe(false);
    expect(bubble.querySelector('select')).toBeNull();
  });
});
