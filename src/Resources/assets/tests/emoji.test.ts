import { beforeEach, describe, expect, it, vi } from 'vitest';
import { SKIN_TONES, emojiPicker, insertAtCaret, withTone } from '../src/emoji';

const i18n = { emoji: 'Emoji', emoji_recent: 'Recent', emoji_smileys: 'Smileys' };

describe('chat emoji picker', () => {
  beforeEach(() => window.localStorage.clear());

  it('lists categories, remembers recent picks and closes on Escape', () => {
    const picked = vi.fn();
    const closed = vi.fn();
    const panel = emojiPicker(i18n, picked, closed);
    expect(panel.querySelector('.nowo-chat-emoji__heading')?.textContent).toBe('Smileys');
    const thumbs = [...panel.querySelectorAll<HTMLButtonElement>('.nowo-chat-emoji__item')].find((b) => b.textContent === '👍');
    thumbs?.click();
    expect(picked).toHaveBeenCalledWith('👍');
    expect(JSON.parse(window.localStorage.getItem('nowo-chat-emoji-recent') ?? '[]')).toEqual(['👍']);

    const again = emojiPicker(i18n, picked, closed);
    expect(again.querySelector('.nowo-chat-emoji__heading')?.textContent).toBe('Recent');
    [...again.querySelectorAll<HTMLButtonElement>('.nowo-chat-emoji__item')].find((b) => b.textContent === '🔥')?.click();
    expect(JSON.parse(window.localStorage.getItem('nowo-chat-emoji-recent') ?? '[]')).toEqual(['🔥', '👍']);
    again.dispatchEvent(new KeyboardEvent('keydown', { key: 'a' }));
    again.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
    expect(closed).toHaveBeenCalledTimes(1);
  });

  it('survives broken or unavailable storage', () => {
    window.localStorage.setItem('nowo-chat-emoji-recent', '{"x":1}');
    expect(emojiPicker(i18n, vi.fn(), vi.fn()).querySelector('.nowo-chat-emoji__heading')?.textContent).toBe('Smileys');
    window.localStorage.setItem('nowo-chat-emoji-recent', 'not json');
    expect(emojiPicker(i18n, vi.fn(), vi.fn()).querySelector('.nowo-chat-emoji__heading')?.textContent).toBe('Smileys');
    const spy = vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
      throw new Error('quota');
    });
    emojiPicker(i18n, vi.fn(), vi.fn()).querySelector<HTMLButtonElement>('.nowo-chat-emoji__item')?.click();
    spy.mockRestore();
  });

  it('inserts at the caret and keeps the caret after the emoji', () => {
    const input = document.createElement('textarea');
    document.body.append(input);
    const onInput = vi.fn();
    input.addEventListener('input', onInput);
    input.value = 'ab';
    input.setSelectionRange(1, 1);
    insertAtCaret(input, '😀');
    expect(input.value).toBe('a😀b');
    expect(input.selectionStart).toBe(3);
    expect(onInput).toHaveBeenCalled();
    input.remove();
  });

  it('moves with arrow keys inside one tab stop and closes when focus leaves', () => {
    const closed = vi.fn();
    const host = document.createElement('div');
    const toggle = document.createElement('button');
    toggle.setAttribute('data-nowo-chat-emoji-toggle', '');
    toggle.className = 'nowo-chat-composer__emoji';
    const outside = document.createElement('button');
    document.body.append(host, outside);
    host.append(toggle);
    const panel = emojiPicker(i18n, vi.fn(), closed);
    host.append(panel);
    const items = [...panel.querySelectorAll<HTMLButtonElement>('.nowo-chat-emoji__item')];
    expect(items.filter((item) => item.tabIndex === 0)).toHaveLength(1);
    items[0]?.focus();
    const key = (k: string) => panel.dispatchEvent(new KeyboardEvent('keydown', { key: k, bubbles: true }));
    key('ArrowRight');
    expect(document.activeElement).toBe(items[1]);
    key('ArrowDown');
    expect(document.activeElement).toBe(items[9]);
    key('ArrowUp');
    key('ArrowLeft');
    expect(document.activeElement).toBe(items[0]);
    key('End');
    expect(document.activeElement).toBe(items.at(-1));
    key('Home');
    expect(document.activeElement).toBe(items[0]);
    key('ArrowLeft');
    expect(document.activeElement).toBe(items[0]);
    key('a');
    panel.dispatchEvent(new FocusEvent('focusout', { relatedTarget: items[1] }));
    panel.dispatchEvent(new FocusEvent('focusout', { relatedTarget: toggle }));
    panel.dispatchEvent(new FocusEvent('focusout', { relatedTarget: null }));
    expect(closed).not.toHaveBeenCalled();
    panel.dispatchEvent(new FocusEvent('focusout', { relatedTarget: outside }));
    expect(closed).toHaveBeenCalledTimes(1);
    // Keys while focus is outside the grid are ignored.
    outside.focus();
    key('ArrowRight');
    host.remove();
    outside.remove();
  });

  it('2.50: offers a skin tone, remembers it and picks the toned sequence', () => {
    const picked = vi.fn();
    const closed = vi.fn();
    expect(emojiPicker(i18n, picked, closed).querySelector('.nowo-chat-emoji__tones')).toBeNull();
    const panel = emojiPicker(i18n, picked, closed, { tones: true });
    document.body.append(panel);
    const tones = [...panel.querySelectorAll<HTMLButtonElement>('.nowo-chat-emoji__tone')];
    expect(tones).toHaveLength(6);
    expect(tones.map((b) => b.getAttribute('aria-pressed'))).toEqual(['true', 'false', 'false', 'false', 'false', 'false']);
    expect(tones[0]?.tabIndex).toBe(0);
    // Arrows move inside the group (wrapping), one tab stop.
    tones[0]?.focus();
    tones[0]?.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowLeft', bubbles: true }));
    expect(document.activeElement).toBe(tones[5]);
    tones[5]?.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true }));
    expect(document.activeElement).toBe(tones[0]);
    tones[0]?.dispatchEvent(new KeyboardEvent('keydown', { key: 'End', bubbles: true }));
    expect(document.activeElement).toBe(tones[5]);
    tones[5]?.dispatchEvent(new KeyboardEvent('keydown', { key: 'Home', bubbles: true }));
    expect(document.activeElement).toBe(tones[0]);
    expect(tones.map((b) => b.tabIndex)).toEqual([0, -1, -1, -1, -1, -1]);
    tones[0]?.dispatchEvent(new KeyboardEvent('keydown', { key: 'a', bubbles: true }));
    tones[3]?.click();
    expect(tones[3]?.getAttribute('aria-pressed')).toBe('true');
    expect(tones[0]?.tabIndex).toBe(-1);
    expect(window.localStorage.getItem('nowo-chat-emoji-tone')).toBe(SKIN_TONES[2]);
    const items = [...panel.querySelectorAll<HTMLButtonElement>('.nowo-chat-emoji__item')];
    const victory = items.find((b) => b.dataset.emoji === '✌️');
    expect(victory?.textContent).toBe(`✌${SKIN_TONES[2]}`);
    expect(items.find((b) => b.dataset.emoji === '🚀')?.textContent).toBe('🚀');
    victory?.click();
    expect(picked).toHaveBeenCalledWith(`✌${SKIN_TONES[2]}`);
    // The base is remembered; the tone is applied when shown.
    expect(JSON.parse(window.localStorage.getItem('nowo-chat-emoji-recent') ?? '[]')).toEqual(['✌️']);
    const again = emojiPicker(i18n, picked, closed, { tones: true });
    expect(again.querySelector('.nowo-chat-emoji__tone[aria-pressed="true"]')?.getAttribute('data-tone')).toBe(SKIN_TONES[2]);
    // Back to the default tone forgets it.
    again.querySelector<HTMLButtonElement>('.nowo-chat-emoji__tone')?.click();
    expect(window.localStorage.getItem('nowo-chat-emoji-tone')).toBeNull();
    expect(again.querySelector<HTMLButtonElement>('[data-emoji="👍"]')?.textContent).toBe('👍');
    panel.remove();
  });

  it('2.50: a tone only for emoji that take one; storage failures are ignored', () => {
    expect(withTone('👍', '')).toBe('👍');
    expect(withTone('🚀', SKIN_TONES[0] as string)).toBe('🚀');
    expect(withTone('👍', SKIN_TONES[4] as string)).toBe(`👍${SKIN_TONES[4]}`);
    window.localStorage.setItem('nowo-chat-emoji-tone', 'x');
    expect(emojiPicker(i18n, vi.fn(), vi.fn(), { tones: true }).querySelector('.nowo-chat-emoji__tone[aria-pressed="true"]')?.getAttribute('data-tone')).toBe('');
    const get = vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => {
      throw new Error('denied');
    });
    const set = vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
      throw new Error('quota');
    });
    const remove = vi.spyOn(Storage.prototype, 'removeItem').mockImplementation(() => {
      throw new Error('denied');
    });
    const panel = emojiPicker(i18n, vi.fn(), vi.fn(), { tones: true });
    const tones = [...panel.querySelectorAll<HTMLButtonElement>('.nowo-chat-emoji__tone')];
    tones[1]?.click();
    tones[0]?.click();
    expect(tones[0]?.getAttribute('aria-pressed')).toBe('true');
    get.mockRestore();
    set.mockRestore();
    remove.mockRestore();
  });
});
