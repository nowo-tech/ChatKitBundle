import { describe, expect, it } from 'vitest';
import { choose, t } from '../src/format';

describe('choice strings (2.27)', () => {
  it('picks the simple two-form pipe like Symfony', () => {
    const text = '%count% unread in another account|%count% unread in other accounts';
    expect(choose(text, 1)).toBe('%count% unread in another account');
    expect(choose(text, 0)).toBe('%count% unread in other accounts');
    expect(choose(text, 5)).toBe('%count% unread in other accounts');
    expect(choose(' one | many ', 2)).toBe('many');
  });

  it('honours explicit sets and intervals first', () => {
    const text = '{0}Nothing|{1}One|[2,4]A few: %count%|]4,Inf[Many: %count%';
    expect(choose(text, 0)).toBe('Nothing');
    expect(choose(text, 1)).toBe('One');
    expect(choose(text, 2)).toBe('A few: %count%');
    expect(choose(text, 4)).toBe('A few: %count%');
    expect(choose(text, 5)).toBe('Many: %count%');
    expect(choose('[-Inf,0[Below|{1, 2}Small|Other', -3)).toBe('Below');
    expect(choose('[-Inf,0[Below|{1, 2}Small|Other', 2)).toBe('Small');
    expect(choose('[-Inf,0[Below|{1, 2}Small|Other', 7)).toBe('Other');
    expect(choose('{0}None|Some', 9)).toBe('Some');
    expect(choose('[1,+Inf]Any|{0}Zero', 3)).toBe('Any');
  });

  it('falls back to the last form when none applies and keeps literal pipes', () => {
    expect(choose('{0}None|{1}One', 7)).toBe('One');
    expect(choose('a || b', 3)).toBe('a | b');
    expect(choose('|', 3)).toBe('|');
    expect(choose('x||y|z||w', 1)).toBe('x|y');
    expect(choose('x||y|z||w', 2)).toBe('z|w');
  });

  it('reduces a choice string in t() only with a numeric count', () => {
    const i18n = { line: 'Unread in %name%: %count%|Unread in %name%: %count% (many)', plain: 'A | B: %count%' };
    expect(t(i18n, 'line', { count: 1, name: 'Acme' })).toBe('Unread in Acme: 1');
    expect(t(i18n, 'line', { count: 3, name: 'Acme' })).toBe('Unread in Acme: 3 (many)');
    expect(t(i18n, 'line', { name: 'Acme' })).toBe('Unread in Acme: %count%|Unread in Acme: %count% (many)');
    expect(t(i18n, 'line', { count: '2' })).toContain('|');
    expect(t({ unread: 'Unread messages: %count%' }, 'unread', { count: 4 })).toBe('Unread messages: 4');
  });
});
