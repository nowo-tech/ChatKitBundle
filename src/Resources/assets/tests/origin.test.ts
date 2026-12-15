import { describe, expect, it } from 'vitest';
import { messageOrigin, originBadge } from '../src/origin';

const i18n = { 'origin.agent': 'via agent', 'origin.sr': 'Written through an agent (%label%)' };

describe('messageOrigin (2.20)', () => {
  it('prefers the origin of the message, then the one of its latest edit', () => {
    expect(messageOrigin({ origin: 'mcp', editedOrigin: 'import' })).toBe('mcp');
    expect(messageOrigin({ editedOrigin: 'mcp' })).toBe('mcp');
    expect(messageOrigin({})).toBeNull();
  });

  it('ignores anything that is not a slug (an older or a misbehaving server)', () => {
    for (const bad of ['MCP', '', ' mcp', 'mcp agent', '1mcp', `m${'x'.repeat(32)}`, '<b>x</b>', 7, null, { a: 1 }]) {
      expect(messageOrigin({ origin: bad, editedOrigin: bad })).toBeNull();
    }
    expect(messageOrigin({ origin: `m${'x'.repeat(31)}` })).toBe(`m${'x'.repeat(31)}`);
  });
});

describe('originBadge (2.20)', () => {
  it('shows the default label and a sentence for screen readers', () => {
    const badge = originBadge('mcp', i18n, undefined);
    expect(badge.className).toBe('nowo-chat-origin-badge');
    expect(badge.dataset.origin).toBe('mcp');
    expect(badge.dataset.part).toBe('origin');
    expect(badge.querySelector('[aria-hidden="true"]')?.textContent).toBe('via agent');
    expect(badge.querySelector('.nowo-chat-sr-only')?.textContent).toBe('Written through an agent (via agent)');
  });

  it('uses the host label as text only, and never an inherited or blank one', () => {
    const script = '<img src=x onerror=alert(1)>';
    const badge = originBadge('mcp', i18n, { mcp: script });
    expect(badge.querySelector('img')).toBeNull();
    expect(badge.querySelector('[aria-hidden="true"]')?.textContent).toBe(script);
    expect(originBadge('constructor', i18n, {}).textContent).toContain('via agent');
    expect(originBadge('mcp', i18n, { mcp: '  ' }).querySelector('[aria-hidden="true"]')?.textContent).toBe('via agent');
    expect(originBadge('api', i18n, { mcp: 'Assistant' }).querySelector('[aria-hidden="true"]')?.textContent).toBe('via agent');
  });
});
