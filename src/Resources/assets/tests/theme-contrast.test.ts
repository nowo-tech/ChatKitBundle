import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';

/*
 * 2.39.1: WCAG contrast of the default message tokens (code, inline code, mentions, links) in the light, dark and
 * more-contrast schemes. jsdom cannot cascade the stylesheet, so the test reads the token blocks of nowo-chat.css,
 * resolves var() (the UiKit --nowo-ui-* tokens are unset: their fallbacks apply) and color-mix(in srgb, …), and
 * composites translucent backgrounds over the bubble they sit on. Every bubble renders its body the same way (dock,
 * full page, threads, message info), so the bubble backgrounds are the two backdrops: surface-muted and the accent of
 * your own messages.
 */
const CSS = readFileSync('src/Resources/public/css/nowo-chat.css', 'utf8');

type Rgba = [number, number, number, number];
type Tokens = Record<string, string>;

function must<T>(value: T | undefined, what: string): T {
  if (value === undefined) throw new Error(`missing ${what}`);

  return value;
}

/** The declarations of the first block that starts with `header` (no nested blocks inside a token block). */
function block(header: string): Tokens {
  const start = CSS.indexOf(header);
  expect(start, header).toBeGreaterThanOrEqual(0);
  const open = start + header.indexOf('{');
  const body = CSS.slice(open + 1, CSS.indexOf('}', open));
  const tokens: Tokens = {};
  for (const m of body.replace(/\/\*[\s\S]*?\*\//g, '').matchAll(/(--[\w-]+)\s*:\s*([^;]+);/g)) {
    tokens[must(m[1], 'name')] = must(m[2], 'value').trim();
  }

  return tokens;
}

const BASE = block(':where(:root) {\n  --nowo-chat-accent');
const CONTRAST_LIGHT = block('@media (prefers-contrast: more) {\n  :where(:root) {');
const DARK = block('\n:where(:root[data-theme="dark"]) {');
const DARK_SYSTEM = block('@media (prefers-color-scheme: dark) {\n  :where(:root:not([data-theme="light"])) {');
const CONTRAST_DARK = block('@media (prefers-contrast: more) {\n  :where(:root[data-theme="dark"]) {');
const CONTRAST_DARK_SYSTEM = block('@media (prefers-contrast: more) and (prefers-color-scheme: dark) {\n  :where(:root:not([data-theme="light"])) {');

const THEMES: Record<string, Tokens> = {
  light: BASE,
  'light contrast': { ...BASE, ...CONTRAST_LIGHT },
  dark: { ...BASE, ...CONTRAST_LIGHT, ...DARK },
  'dark contrast': { ...BASE, ...CONTRAST_LIGHT, ...DARK, ...CONTRAST_DARK },
};

/** Splits `a, b, c` at the top level (not inside parentheses). */
function args(text: string): string[] {
  const out: string[] = [];
  let depth = 0;
  let current = '';
  for (const char of text) {
    if (char === '(') depth++;
    if (char === ')') depth--;
    if (char === ',' && depth === 0) {
      out.push(current.trim());
      current = '';
    } else {
      current += char;
    }
  }
  out.push(current.trim());

  return out;
}

/** The inside of the call that starts at `text` (`name(` … matching `)`). */
function inner(text: string): string {
  let depth = 0;
  for (let i = text.indexOf('('); i < text.length; i++) {
    if (text[i] === '(') depth++;
    if (text[i] === ')' && --depth === 0) return text.slice(text.indexOf('(') + 1, i);
  }
  throw new Error(`unbalanced: ${text}`);
}

function color(value: string, tokens: Tokens, seen: string[] = []): Rgba {
  const v = value.trim();
  if (v.startsWith('var(')) {
    const [ref, fallback] = args(inner(v));
    const name = must(ref, v);
    if (seen.includes(name)) throw new Error(`cycle: ${[...seen, name].join(' > ')}`);
    const value = tokens[name];
    if (value !== undefined) return color(value, tokens, [...seen, name]);
    if (fallback === undefined) throw new Error(`unset ${name}`);

    return color(fallback, tokens, seen);
  }
  if (v === 'transparent') return [0, 0, 0, 0];
  const hex = /^#([0-9a-f]{3}|[0-9a-f]{6})$/i.exec(v);
  if (hex) {
    const digits = must(hex[1], v);
    const h = digits.length === 3 ? [...digits].map((c) => c + c).join('') : digits;
    const byte = (i: number): number => parseInt(h.slice(i, i + 2), 16);

    return [byte(0), byte(2), byte(4), 1];
  }
  if (v.startsWith('color-mix(')) {
    const [space, first, second] = args(inner(v));
    expect(space).toBe('in srgb');
    const part = (text: string): [Rgba, number | null] => {
      const m = /^(.*?)(?:\s+(\d+(?:\.\d+)?)%)?$/.exec(text) as RegExpExecArray;

      return [color(must(m[1], text), tokens, seen), m[2] === undefined ? null : Number(m[2]) / 100];
    };
    const [a, pa] = part(must(first, v));
    const [b, pb] = part(must(second, v));
    const p = pa ?? (pb === null ? 0.5 : 1 - pb);
    // Premultiplied srgb interpolation (CSS Color 5).
    const alpha = a[3] * p + b[3] * (1 - p);
    if (alpha === 0) return [0, 0, 0, 0];
    const channel = (i: 0 | 1 | 2): number => (a[i] * a[3] * p + b[i] * b[3] * (1 - p)) / alpha;

    return [channel(0), channel(1), channel(2), alpha];
  }
  throw new Error(`unsupported colour: ${v}`);
}

function over(top: Rgba, bottom: Rgba): Rgba {
  expect(bottom[3]).toBe(1);

  const channel = (i: 0 | 1 | 2): number => top[i] * top[3] + bottom[i] * (1 - top[3]);

  return [channel(0), channel(1), channel(2), 1];
}

function luminance([r, g, b]: Rgba): number {
  const channel = (c: number): number => {
    const s = c / 255;

    return s <= 0.03928 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4;
  };

  return 0.2126 * channel(r) + 0.7152 * channel(g) + 0.0722 * channel(b);
}

function ratio(a: Rgba, b: Rgba): number {
  const hi = Math.max(luminance(a), luminance(b));
  const lo = Math.min(luminance(a), luminance(b));

  return (hi + 0.05) / (lo + 0.05);
}

describe('message theme tokens (2.39.1)', () => {
  it('declares every token the more-contrast light block sets again in the dark blocks, so it never leaks into dark', () => {
    for (const name of Object.keys(CONTRAST_LIGHT)) {
      expect(DARK, name).toHaveProperty([name]);
    }
    expect(DARK_SYSTEM).toEqual(DARK);
    expect(CONTRAST_DARK_SYSTEM).toEqual(CONTRAST_DARK);
  });

  it.each(Object.entries(THEMES))('keeps code, inline code, mentions and links at 4.5:1 or more (%s)', (_name, tokens) => {
    const c = (name: string): Rgba => color(`var(${name})`, tokens);
    const bubble = c('--nowo-chat-surface-muted');
    const mine = c('--nowo-chat-accent');
    expect(bubble[3]).toBe(1);
    expect(mine[3]).toBe(1);

    // Code panels and chips are opaque: the bubble colour never shows through.
    for (const name of ['--nowo-chat-code-bg', '--nowo-chat-mention-bg', '--nowo-chat-mention-mine-bg', '--nowo-chat-mention-me-bg']) {
      expect(c(name)[3], name).toBe(1);
    }

    const pairs: Array<[string, Rgba, Rgba]> = [
      ['code text', c('--nowo-chat-code-text'), c('--nowo-chat-code-bg')],
      ['inline code', c('--nowo-chat-code-inline-text'), c('--nowo-chat-code-bg')],
      ['mention', c('--nowo-chat-mention-text'), c('--nowo-chat-mention-bg')],
      ['mention on your own bubble', c('--nowo-chat-mention-mine-text'), c('--nowo-chat-mention-mine-bg')],
      ['mention of the viewer', c('--nowo-chat-mention-me-text'), c('--nowo-chat-mention-me-bg')],
      ['link', c('--nowo-chat-link-text'), over(c('--nowo-chat-link-bg'), bubble)],
      ['link on your own bubble', c('--nowo-chat-link-mine-text'), mine],
    ];
    for (const [label, text, background] of pairs) {
      expect(text[3], label).toBe(1);
      expect(ratio(text, background), label).toBeGreaterThanOrEqual(4.5);
    }
  });

  it('styles code the same in every bubble and drops the overlay of your own bubble', () => {
    expect(CSS).not.toMatch(/\.nowo-chat-msg--mine \.nowo-chat-bubble (code|pre)\b/);
    expect(CSS).not.toMatch(/rgba\(255, 255, 255, 0\.16\)/);
    const rule = (selector: string): string => new RegExp(`(?:^|\\n)${selector.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')} \\{([^}]*)\\}`).exec(CSS)?.[1] ?? '';
    expect(rule('.nowo-chat-bubble code')).toMatch(/background: var\(--nowo-chat-code-bg\);[\s\S]*color: var\(--nowo-chat-code-inline-text\);/);
    expect(rule('.nowo-chat-bubble pre')).toMatch(/border: 1px solid var\(--nowo-chat-code-border\);[\s\S]*color: var\(--nowo-chat-code-text\);[\s\S]*line-height: var\(--nowo-chat-code-line-height\);[\s\S]*overflow-x: auto;/);
    expect(rule('.nowo-chat-msg--mine .nowo-chat-mention')).toMatch(/background: var\(--nowo-chat-mention-mine-bg\);/);
    expect(BASE['--nowo-chat-code-font-size']).toBe('0.875em');
    expect(BASE['--nowo-chat-code-line-height']).toBe('1.5');
  });

  it('falls back to system colours in forced-colors mode', () => {
    expect(CSS).toMatch(/@media \(forced-colors: active\) \{\s*\.nowo-chat-bubble code,\s*\.nowo-chat-bubble pre \{\s*border-color: CanvasText;\s*background: Canvas;\s*color: CanvasText;/);
    expect(CSS).toMatch(/\.nowo-chat-mention\.is-me,\s*\.nowo-chat-msg--mine \.nowo-chat-mention\.is-me \{\s*forced-color-adjust: none;\s*border-color: HighlightText;\s*background: Highlight;\s*color: HighlightText;/);
  });
});
