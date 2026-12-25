import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';

/*
 * 2.39.1: WCAG contrast of the default message colours (code, inline code, mentions, links) in the light, dark and
 * more-contrast schemes. jsdom cannot cascade the stylesheet, so the test reads the token blocks of nowo-chat.css and
 * the declarations of the rules that paint those parts, resolves var() with its fallbacks (the UiKit --nowo-ui-*
 * tokens are unset) and color-mix(in srgb, …), and composites translucent backgrounds over the bubble they sit on.
 * Every bubble renders its body the same way (dock, full page, threads, message info), so the bubble backgrounds are
 * the two backdrops: surface-muted and the accent of your own messages.
 */
const CSS = readFileSync('src/Resources/public/css/nowo-chat.css', 'utf8');

type Rgba = [number, number, number, number];
type Tokens = Record<string, string>;

function must<T>(value: T | undefined, what: string): T {
  if (value === undefined) throw new Error(`missing ${what}`);

  return value;
}

/** The text between the `{` of `header` and its matching `}`. */
function body(header: string, from = 0): string {
  const start = CSS.indexOf(header, from);
  expect(start, header).toBeGreaterThanOrEqual(0);
  const open = start + header.lastIndexOf('{');
  let depth = 0;
  for (let i = open; i < CSS.length; i++) {
    if (CSS[i] === '{') depth++;
    if (CSS[i] === '}' && --depth === 0) return CSS.slice(open + 1, i);
  }
  throw new Error(`unclosed: ${header}`);
}

function declarations(text: string): Tokens {
  const out: Tokens = {};
  for (const m of text.replace(/\/\*[\s\S]*?\*\//g, '').matchAll(/([\w-]+)\s*:\s*([^;{}]+);/g)) {
    out[must(m[1], 'name')] = must(m[2], 'value').trim();
  }

  return out;
}

const BASE = declarations(body(':where(:root) {\n  --nowo-chat-accent'));
const CONTRAST_LIGHT = declarations(body('@media (prefers-contrast: more) {\n  :where(:root) {'));
const DARK = declarations(body('\n:where(:root[data-theme="dark"]) {'));
const DARK_SYSTEM = declarations(body('@media (prefers-color-scheme: dark) {\n  :where(:root:not([data-theme="light"])) {'));
const CONTRAST_DARK = declarations(body('@media (prefers-contrast: more) {\n  :where(:root[data-theme="dark"]) {'));
const CONTRAST_DARK_SYSTEM = declarations(body('@media (prefers-contrast: more) and (prefers-color-scheme: dark) {\n  :where(:root:not([data-theme="light"])) {'));

/** A top-level rule (`selector {` at the start of a line). */
const rule = (selector: string): Tokens => declarations(body(`\n${selector} {`));
/** A rule inside the first `@media (prefers-contrast: more)` block that has it. */
const contrastRule = (selector: string): Tokens => {
  for (const m of CSS.matchAll(/\n@media \(prefers-contrast: more\) \{/g)) {
    const media = body(m[0], m.index);
    const at = media.indexOf(`\n  ${selector} {`);
    if (at >= 0) return declarations(media.slice(at, media.indexOf('}', at)).split('{')[1] ?? '');
  }
  throw new Error(`no contrast rule for ${selector}`);
};

const THEMES: Record<string, [Tokens, boolean]> = {
  light: [BASE, false],
  'light contrast': [{ ...BASE, ...CONTRAST_LIGHT }, true],
  dark: [{ ...BASE, ...CONTRAST_LIGHT, ...DARK }, false],
  'dark contrast': [{ ...BASE, ...CONTRAST_LIGHT, ...DARK, ...CONTRAST_DARK }, true],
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

/** Substitutes every var() like the cascade does: the token's value when set, else the fallback. */
function substitute(value: string, tokens: Tokens): string {
  let v = value;
  for (let guard = 0; v.includes('var('); guard++) {
    if (guard > 50) throw new Error(`cycle in ${value}`);
    const at = v.lastIndexOf('var(');
    const call = `var(${inner(v.slice(at))})`;
    const [name, fallback] = args(inner(call));
    const set = tokens[must(name, call)];
    v = v.slice(0, at) + must(set ?? fallback, `${name} (unset, no fallback)`) + v.slice(at + call.length);
  }

  return v;
}

function parse(value: string): Rgba {
  const v = value.trim();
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

      return [parse(must(m[1], text)), m[2] === undefined ? null : Number(m[2]) / 100];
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

const color = (value: string, tokens: Tokens): Rgba => parse(substitute(value, tokens));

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

const MENTION = '.nowo-chat-mention';
const MENTION_MINE = '.nowo-chat-msg--mine .nowo-chat-mention';
const MENTION_ME = '.nowo-chat-mention.is-me';
const MENTION_ME_MINE = '.nowo-chat-msg--mine .nowo-chat-mention.is-me';
const CODE_MINE = '.nowo-chat-msg--mine .nowo-chat-bubble code,\n.nowo-chat-msg--mine .nowo-chat-bubble pre';
const LINK = '.nowo-chat-bubble a:not([class])';
const LINK_MINE = '.nowo-chat-msg--mine .nowo-chat-bubble a:not([class])';
const DERIVED = ['mention', 'mention-text', 'mention-bg', 'mention-mine-text', 'mention-mine-bg', 'mention-me-text', 'mention-me-bg', 'mentioned-bg', 'mentioned-edge', 'mention-me-mine-text', 'mention-me-mine-bg', 'code-mine-bg', 'code-mine-text', 'code-mine-border', 'link-text', 'link-bg', 'link-mine-text'].map((n) => `--nowo-chat-${n}`);

/** The colour pairs as the browser paints them with `tokens` in effect on the element. */
function pairs(tokens: Tokens, contrast: boolean): Array<[string, Rgba, Rgba]> {
  const paint = (selector: string, prop: string, overridden = false): Rgba =>
    color(must((overridden ? contrastRule(selector) : rule(selector))[prop], `${selector} ${prop}`), tokens);
  const bubble = color('var(--nowo-chat-surface-muted)', tokens);
  const mine = color('var(--nowo-chat-accent)', tokens);

  return [
    ['code text', paint('.nowo-chat-bubble pre', 'color'), paint('.nowo-chat-bubble pre', 'background')],
    ['inline code', paint('.nowo-chat-bubble code', 'color'), paint('.nowo-chat-bubble code', 'background')],
    ['mention', paint(MENTION, 'color', contrast), paint(MENTION, 'background')],
    ['mention on your own bubble', paint(MENTION_MINE, 'color', contrast), paint(MENTION_MINE, 'background')],
    ['mention of the viewer', paint(MENTION_ME, 'color'), paint(MENTION_ME, 'background')],
    ['mention of the viewer on your own bubble', paint(MENTION_ME_MINE, 'color'), paint(MENTION_ME_MINE, 'background')],
    ['code on your own bubble', paint(CODE_MINE, 'color'), paint(CODE_MINE, 'background')],
    ['link', paint(LINK, 'color', contrast), over(paint(LINK, 'background'), bubble)],
    ['link on your own bubble', paint(LINK_MINE, 'color'), mine],
  ];
}

describe('message theme tokens (2.39.1)', () => {
  it('declares every token the more-contrast light block sets again in the dark blocks, so it never leaks into dark', () => {
    for (const name of Object.keys(CONTRAST_LIGHT)) {
      expect(DARK, name).toHaveProperty([name]);
    }
    expect(DARK_SYSTEM).toEqual(DARK);
    expect(CONTRAST_DARK_SYSTEM).toEqual(CONTRAST_DARK);
  });

  it('declares only literal values on :root, so a host theming a subtree gets matching chips and links', () => {
    for (const block of [BASE, CONTRAST_LIGHT, DARK, CONTRAST_DARK]) {
      for (const name of DERIVED) {
        expect(block, name).not.toHaveProperty([name]);
      }
    }
    // A subtree with its own accent and surface (Beacon maps them on .nowo-chat / .nowo-chat-page / dialogs).
    const host = { ...BASE, '--nowo-chat-accent': '#1264a3', '--nowo-chat-surface': '#0f1115' };
    const chip = color(must(rule(MENTION).background, 'background'), host);
    const surface = [0x0f, 0x11, 0x15];
    expect(chip.map(Math.round)).toEqual([...[0x12, 0x64, 0xa3].map((c, i) => Math.round(c * 0.14 + must(surface[i], 'channel') * 0.86)), 1]);
    expect(color(must(rule(MENTION).color, 'color'), host).map(Math.round)).toEqual([0x12, 0x64, 0xa3, 1]);
    // An explicit override of a derived token still wins, and the mine chip follows it.
    const overridden = { ...host, '--nowo-chat-mention-bg': '#ffeeaa' };
    expect(color(must(rule(MENTION_MINE).background, 'background'), overridden)).toEqual([0xff, 0xee, 0xaa, 1]);
  });

  it.each(Object.entries(THEMES))('keeps code, inline code, mentions and links at 4.5:1 or more (%s)', (_name, [tokens, contrast]) => {
    for (const [label, text, background] of pairs(tokens, contrast)) {
      expect(text[3], label).toBe(1);
      // Code panels and chips are opaque: the bubble colour never shows through.
      if (!label.startsWith('link')) expect(background[3], label).toBe(1);
      expect(ratio(text, background), label).toBeGreaterThanOrEqual(4.5);
    }
  });

  it('derives the own-bubble code and viewer-mention defaults from the bubble colours (2.44)', () => {
    // Literal :root values would not follow a themed subtree: the defaults are var() fallbacks with color-mix().
    for (const block of [BASE, CONTRAST_LIGHT, DARK, CONTRAST_DARK]) {
      for (const name of ['mention-me-mine-bg', 'mention-me-mine-text', 'code-mine-bg', 'code-mine-text', 'code-mine-border']) {
        expect(block, name).not.toHaveProperty([`--nowo-chat-${name}`]);
      }
    }
    const code = rule(CODE_MINE);
    expect(code.background).toMatch(/^var\(--nowo-chat-code-mine-bg, color-mix\(in srgb,/);
    expect(code.color).toBe('var(--nowo-chat-code-mine-text, var(--nowo-chat-on-accent))');
    expect(code['border-color']).toMatch(/^var\(--nowo-chat-code-mine-border, color-mix\(in srgb,/);
    const chip = rule(MENTION_ME_MINE);
    expect(chip.background).toMatch(/^var\(--nowo-chat-mention-me-mine-bg, var\(--nowo-chat-mention-me-bg, color-mix\(in srgb,/);
    expect(chip.color).toMatch(/^var\(--nowo-chat-mention-me-mine-text, var\(--nowo-chat-mention-me-text,/);
    // An override wins over the derived default.
    expect(color(code.background as string, { ...BASE, '--nowo-chat-code-mine-bg': '#102030' })).toEqual([0x10, 0x20, 0x30, 1]);
    expect(color(chip.color as string, { ...BASE, '--nowo-chat-mention-me-mine-text': '#010203' })).toEqual([1, 2, 3, 1]);
  });

  it('keeps a long code line inside the bubble and the clone of inline code fragments (2.44)', () => {
    expect(rule('.nowo-chat-bubble')).toMatchObject({ 'max-inline-size': '100%' });
    expect(rule('.nowo-chat-bubble code')).toMatchObject({ 'box-decoration-break': 'clone', '-webkit-box-decoration-break': 'clone' });
    expect(rule('.nowo-chat-bubble pre')['overflow-x']).toBe('auto');
  });

  it('styles code the same in every bubble but the colours of your own bubble, without the old overlay', () => {
    expect(CSS).not.toMatch(/rgba\(255, 255, 255, 0\.16\)/);
    expect(rule('.nowo-chat-bubble code')).toMatchObject({ background: 'var(--nowo-chat-code-bg)', color: 'var(--nowo-chat-code-inline-text)' });
    expect(rule('.nowo-chat-bubble pre')).toMatchObject({
      border: '1px solid var(--nowo-chat-code-border)',
      color: 'var(--nowo-chat-code-text)',
      'line-height': 'var(--nowo-chat-code-line-height)',
      'overflow-x': 'auto',
    });
    expect(BASE['--nowo-chat-code-font-size']).toBe('0.875em');
    expect(BASE['--nowo-chat-code-line-height']).toBe('1.5');
  });

  it('falls back to system colours in forced-colors mode', () => {
    expect(CSS).toMatch(/@media \(forced-colors: active\) \{\s*\.nowo-chat-bubble code,\s*\.nowo-chat-bubble pre,\s*\.nowo-chat-msg--mine \.nowo-chat-bubble code,\s*\.nowo-chat-msg--mine \.nowo-chat-bubble pre \{\s*border-color: CanvasText;\s*background: Canvas;\s*color: CanvasText;/);
    expect(CSS).toMatch(/\.nowo-chat-mention\.is-me,\s*\.nowo-chat-msg--mine \.nowo-chat-mention\.is-me \{\s*forced-color-adjust: none;\s*border-color: HighlightText;\s*background: Highlight;\s*color: HighlightText;/);
  });
});
