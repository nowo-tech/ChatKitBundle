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
const rule = (selector: string, last = false): Tokens => declarations(body(`\n${selector} {`, last ? CSS.lastIndexOf(`\n${selector} {`) : 0));
/** A rule inside the first `@media (prefers-contrast: more)` block that has it. */
const contrastRule = (selector: string): Tokens => {
  for (const m of CSS.matchAll(/\n@media \(prefers-contrast: more\) \{/g)) {
    const media = body(m[0], m.index);
    const at = media.indexOf(`\n  ${selector} {`);
    if (at >= 0) return declarations(media.slice(at, media.indexOf('}', at)).split('{')[1] ?? '');
  }
  throw new Error(`no contrast rule for ${selector}`);
};

const RELATIVE = '@supports (color: rgb(from red …))';
/** A rule inside the top-level `@supports (color: rgb(from …))` block that has it (browsers with relative colours). */
const supportsRule = (selector: string, last = false): Tokens => {
  for (const m of CSS.matchAll(/\n@supports \(color: (?:rgb|color)\(from red [^\n]*\)\) \{/g)) {
    const block = body(m[0], m.index);
    const header = `\n  ${selector.replaceAll('\n', '\n  ')} {`;
    const at = last ? block.lastIndexOf(header) : block.indexOf(header);
    if (at >= 0) return declarations(block.slice(at, block.indexOf('}', at)).split('{')[1] ?? '');
  }
  throw new Error(`no ${RELATIVE} rule for ${selector}`);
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

const SRGB_TO_XYZ = [
  [0.4123907992659595, 0.357584339383878, 0.1804807884018343],
  [0.21263900587151036, 0.715168678767756, 0.07219231536073371],
  [0.01933081871559185, 0.11919477979462599, 0.9505321522496606],
] as const;
const XYZ_TO_SRGB = [
  [3.2409699419045226, -1.537383177570094, -0.4986107602930034],
  [-0.9692436362808796, 1.8759675015077202, 0.04155505740717559],
  [0.05563007969699366, -0.20397695888897652, 1.0569715142428786],
] as const;

/** sRGB (0-255) to XYZ D65: y is the WCAG relative luminance. */
function toXyz([r, g, b]: Rgba): [number, number, number] {
  const linear = [r, g, b].map((c) => {
    const s = c / 255;

    return s <= 0.04045 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4;
  });
  const row = (m: readonly number[]): number => (m[0] as number) * (linear[0] as number) + (m[1] as number) * (linear[1] as number) + (m[2] as number) * (linear[2] as number);

  return [row(SRGB_TO_XYZ[0]), row(SRGB_TO_XYZ[1]), row(SRGB_TO_XYZ[2])];
}

/** XYZ D65 to sRGB (0-255), clipped to the gamut. */
function fromXyz([x, y, z]: [number, number, number]): [number, number, number] {
  const encode = (l: number): number => {
    const c = Math.min(Math.max(l, 0), 1);

    return 255 * (c <= 0.0031308 ? 12.92 * c : 1.055 * c ** (1 / 2.4) - 0.055);
  };
  const row = (m: readonly number[]): number => encode((m[0] as number) * x + (m[1] as number) * y + (m[2] as number) * z);

  return [row(XYZ_TO_SRGB[0]), row(XYZ_TO_SRGB[1]), row(XYZ_TO_SRGB[2])];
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
  if (v.startsWith('color(from ')) {
    // color(from <colour> xyz-d65 <x> <y> <z> / <alpha>): the origin in XYZ (D65), channels as calc()/clamp() expressions of x, y, z.
    const rest = v.slice('color(from '.length, -1).trim();
    let end = 0;
    if (/^[a-z-]+\(/.test(rest)) {
      let depth = 0;
      for (; end < rest.length; end++) {
        if (rest[end] === '(') depth++;
        if (rest[end] === ')' && --depth === 0) {
          end++;
          break;
        }
      }
    } else {
      end = rest.search(/\s/);
    }
    const [x, y, z] = toXyz(parse(rest.slice(0, end)));
    const tokens: string[] = [];
    let depth = 0;
    let current = '';
    for (const char of rest.slice(end).trim()) {
      if (char === '(') depth++;
      if (char === ')') depth--;
      if (/\s/.test(char) && depth === 0) {
        if (current !== '') tokens.push(current);
        current = '';
      } else {
        current += char;
      }
    }
    if (current !== '') tokens.push(current);
    expect(tokens[0], v).toBe('xyz-d65');
    expect(tokens[4], v).toBe('/');
    expect(tokens, v).toHaveLength(6);
    const calc = (n: number): number => n;
    const clamp = (low: number, value: number, high: number): number => Math.min(Math.max(value, low), high);
    const evaluate = (expression: string): number => {
      expect(expression, 'channel expression').toMatch(/^[\d\s.+\-*/(),xyzcalmpe]+$/);

      return new Function('x', 'y', 'z', 'calc', 'clamp', `return ${expression};`)(x, y, z, calc, clamp) as number;
    };
    const [r, g, b] = fromXyz([evaluate(must(tokens[1], v)), evaluate(must(tokens[2], v)), evaluate(must(tokens[3], v))]);

    return [r, g, b, evaluate(must(tokens[5], v))];
  }
  if (v.startsWith('rgb(from ')) {
    // rgb(from <colour> <r> <g> <b>) with r, g, b or calc(255 - r|g|b) channels.
    const rest = v.slice('rgb(from '.length, -1).trim();
    let end = 0;
    if (/^[a-z-]+\(/.test(rest)) {
      let depth = 0;
      for (; end < rest.length; end++) {
        if (rest[end] === '(') depth++;
        if (rest[end] === ')' && --depth === 0) {
          end++;
          break;
        }
      }
    } else {
      end = rest.search(/\s/);
    }
    const origin = parse(rest.slice(0, end));
    // Channel expressions (r, g, b, calc(), clamp(), + - * /) split at the top level and evaluated with r, g, b bound.
    const channels: string[] = [];
    let depth = 0;
    let current = '';
    for (const char of rest.slice(end).trim()) {
      if (char === '(') depth++;
      if (char === ')') depth--;
      if (/\s/.test(char) && depth === 0) {
        if (current !== '') channels.push(current);
        current = '';
      } else {
        current += char;
      }
    }
    if (current !== '') channels.push(current);
    expect(channels, v).toHaveLength(3);
    const [r, g, b] = origin;
    const out = channels.map((channel) => {
      expect(channel, 'channel expression').toMatch(/^[\d\s.+\-*/(),rgbcalmp]+$/);
      const calc = (x: number): number => x;
      const clamp = (low: number, value: number, high: number): number => Math.min(Math.max(value, low), high);

      return new Function('r', 'g', 'b', 'calc', 'clamp', `return ${channel};`)(r, g, b, calc, clamp) as number;
    });

    return [out[0] as number, out[1] as number, out[2] as number, origin[3]];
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
const MENTION_ME = '.nowo-chat-mention.is-me,\n.nowo-chat-msg--mine .nowo-chat-mention.is-me';
const MENTION_ME_MINE = '.nowo-chat-msg--mine .nowo-chat-mention.is-me';
const CODE_MINE = '.nowo-chat-msg--mine .nowo-chat-bubble code,\n.nowo-chat-msg--mine .nowo-chat-bubble pre';
const CODE_MINE_INLINE = '.nowo-chat-msg--mine .nowo-chat-bubble code';
const CODE_MINE_BLOCK = '.nowo-chat-msg--mine .nowo-chat-bubble pre';
const LINK = '.nowo-chat-bubble a:not([class])';
const LINK_MINE = '.nowo-chat-msg--mine .nowo-chat-bubble a:not([class])';
const DERIVED = ['mention', 'mention-text', 'mention-bg', 'mention-mine-text', 'mention-mine-bg', 'mention-me-text', 'mention-me-bg', 'mentioned-bg', 'mentioned-edge', 'mention-me-mine-text', 'mention-me-mine-bg', 'code-mine-bg', 'code-mine-text', 'code-mine-block-text', 'code-mine-border', 'link-text', 'link-bg', 'link-mine-text'].map((n) => `--nowo-chat-${n}`);

/**
 * The colour pairs as the browser paints them with `tokens` in effect on the element. `modern` is a browser with
 * relative colour syntax (the own-bubble defaults mix with the inverse of the text on the accent); without it the own
 * bubble keeps the neutral code panel and the chip of every other bubble.
 */
/** The chip colours with its local `--_…` property (set by the rule itself) resolved like the cascade does. */
function chipPair(chip: Tokens, tokens: Tokens): [Rgba, Rgba] {
  const local = Object.fromEntries(Object.entries(chip).filter(([name]) => name.startsWith('--_')).map(([name, value]) => [name, substitute(value, tokens)]));
  const withLocal = { ...tokens, ...local };

  // The chip may be translucent: the text is judged against the chip composited over your own (accent) bubble.
  return [color(must(chip.color, 'color'), withLocal), over(color(must(chip.background, 'background'), withLocal), color('var(--nowo-chat-accent)', tokens))];
}

function pairs(tokens: Tokens, contrast: boolean, modern = true): Array<[string, Rgba, Rgba]> {
  const paint = (selector: string, prop: string, overridden = false): Rgba =>
    color(must((overridden ? contrastRule(selector) : rule(selector))[prop], `${selector} ${prop}`), tokens);
  const mineRule = (selector: string, last = false): Tokens => (modern ? supportsRule(selector, last) : rule(selector, last));
  const mineColor = (decl: Tokens, prop: string): Rgba => color(must(decl[prop], prop), tokens);
  const bubble = color('var(--nowo-chat-surface-muted)', tokens);
  const mine = color('var(--nowo-chat-accent)', tokens);
  const box = mineRule(CODE_MINE);
  const chip = mineRule(MENTION_ME_MINE, true);

  return [
    ['code text', paint('.nowo-chat-bubble pre', 'color'), paint('.nowo-chat-bubble pre', 'background')],
    ['inline code', paint('.nowo-chat-bubble code', 'color'), paint('.nowo-chat-bubble code', 'background')],
    ['mention', paint(MENTION, 'color', contrast), paint(MENTION, 'background')],
    ['mention on your own bubble', paint(MENTION_MINE, 'color', contrast), paint(MENTION_MINE, 'background')],
    ['mention of the viewer', paint(MENTION_ME, 'color'), paint(MENTION_ME, 'background')],
    ['mention of the viewer on your own bubble', ...chipPair(chip, tokens)],
    ['inline code on your own bubble', mineColor(mineRule(CODE_MINE_INLINE), 'color'), mineColor(box, 'background')],
    ['code block on your own bubble', mineColor(mineRule(CODE_MINE_BLOCK, true), 'color'), mineColor(box, 'background')],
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

  const check = (tokens: Tokens, contrast: boolean, modern: boolean): void => {
    for (const [label, text, background] of pairs(tokens, contrast, modern)) {
      expect(text[3], label).toBe(1);
      // Code panels and chips are opaque: the bubble colour never shows through.
      if (!label.startsWith('link')) expect(background[3], label).toBe(1);
      expect(ratio(text, background), label).toBeGreaterThanOrEqual(4.5);
    }
  };

  it.each(Object.entries(THEMES))('keeps code, inline code, mentions and links at 4.5:1 or more (%s)', (_name, [tokens, contrast]) => {
    check(tokens, contrast, true);
  });

  it.each(Object.entries(THEMES))('keeps the same 4.5:1 without relative colours (%s): the neutral panel and chip of every bubble', (_name, [tokens, contrast]) => {
    check(tokens, contrast, false);
  });

  // 2.44 audit M1: host themes whose text and text-on-accent have the SAME lightness (a dark page with a dark accent
  // and white text on it, a light page with a light accent and dark text on it). The defaults mix with the inverse of
  // the text on the accent, never with the page text, so both stay readable.
  const HOSTS: Record<string, Tokens> = {
    'dark page, dark accent #1264a3, white on it, light text': { ...THEMES.dark![0], '--nowo-chat-accent': '#1264a3', '--nowo-chat-on-accent': '#ffffff', '--nowo-chat-text': '#e6ece9', '--nowo-chat-surface': '#0f1115', '--nowo-chat-surface-muted': '#1b1e24' },
    'light page, light accent #9ad1f5, dark on it, dark text': { ...BASE, '--nowo-chat-accent': '#9ad1f5', '--nowo-chat-on-accent': '#0f1a14', '--nowo-chat-text': '#1d2521' },
    'light page, dark accent #1264a3, white on it, dark text': { ...BASE, '--nowo-chat-accent': '#1264a3', '--nowo-chat-on-accent': '#ffffff', '--nowo-chat-text': '#1d2521' },
    'dark page, light accent #9ad1f5, dark on it, light text': { ...THEMES.dark![0], '--nowo-chat-accent': '#9ad1f5', '--nowo-chat-on-accent': '#0f1a14', '--nowo-chat-text': '#e6ece9' },
  };

  it.each(Object.entries(HOSTS))('keeps own-bubble code and the viewer chip at 4.5:1 on a host theme (%s)', (_name, tokens) => {
    for (const [label, text, background] of pairs(tokens, false, true).filter(([label]) => /^(inline code|code block|mention of the viewer) on your own bubble$/.test(label))) {
      expect(background[3], label).toBe(1);
      expect(ratio(text, background), label).toBeGreaterThanOrEqual(4.5);
    }
  });

  // ZPWV-L2: a host that sets only an opaque -me-bg (no -me-text) keeps a readable chip: the default text follows the
  // background in effect (black or white), not the inverse of the text on the accent.
  it.each([
    ['#4a3a10', 'dark page, white on a dark accent'],
    ['#f5e6b0', 'the same host with a light chip'],
    ['#808080', 'a mid grey chip'],
  ])('keeps the viewer chip readable when the host sets only --nowo-chat-mention-me-bg %s (%s)', (bg) => {
    const host = { ...(HOSTS['dark page, dark accent #1264a3, white on it, light text'] as Tokens), '--nowo-chat-mention-me-bg': bg };
    const [text, background] = chipPair(supportsRule(MENTION_ME_MINE, true), host);
    expect(background).toEqual(color(bg, host));
    expect(ratio(text, background)).toBeGreaterThanOrEqual(4.5);
    // An explicit -me-text still wins.
    expect(chipPair(supportsRule(MENTION_ME_MINE, true), { ...host, '--nowo-chat-mention-me-text': '#123456' })[0]).toEqual([0x12, 0x34, 0x56, 1]);
  });

  // ZPWV2-M1: the text is opaque white or black chosen on the chip colour (alpha ignored), never translucent.
  it.each([
    ['dark host #1264a3, warn #f0b429', { ...(HOSTS['dark page, dark accent #1264a3, white on it, light text'] as Tokens), '--nowo-chat-warn': '#f0b429' }],
    ['dark theme, accent #5fb38a', THEMES.dark![0]],
  ])('keeps a translucent host chip (color-mix 32 percent of warn over transparent) opaque and readable over the own bubble (%s)', (_name, base) => {
    const host = { ...base, '--nowo-chat-mention-me-bg': 'color-mix(in srgb, var(--nowo-chat-warn) 32%, transparent)' };
    const chip = supportsRule(MENTION_ME_MINE, true);
    const [text, composited] = chipPair(chip, host);
    expect(text[3]).toBe(1);
    expect(color(must(chip.background, 'background'), { ...host, '--_nowo-chat-chip-bg': substitute(must(chip['--_nowo-chat-chip-bg'], 'chip'), host) })[3]).toBeCloseTo(0.32, 5);
    expect(ratio(text, composited)).toBeGreaterThanOrEqual(4.5);
  });

  // Known bound: the text is judged on the chip colour alone, so a translucent chip over a mid-tone bubble can fall just
  // under 4.5:1 (the amber chip reads as black text, but over the dark green accent bubble the mix is a mid tone). Hosts
  // should set an opaque --nowo-chat-mention-me-mine-bg.
  it('documents the translucent bound on the light default palette: opaque text, a little under 4.5:1', () => {
    const host = { ...BASE, '--nowo-chat-mention-me-bg': 'color-mix(in srgb, var(--nowo-chat-warn) 32%, transparent)' };
    const [text, composited] = chipPair(supportsRule(MENTION_ME_MINE, true), host);
    expect(text[3]).toBe(1);
    expect(ratio(text, composited)).toBeGreaterThanOrEqual(4.3);
    expect(ratio(text, composited)).toBeLessThan(4.5);
  });

  const luminanceOf = (rgb: Rgba): number => luminance(rgb);
  const textOn = (bg: string): [Rgba, Rgba] => {
    const host = { ...BASE, '--nowo-chat-mention-me-bg': bg };
    const [text, background] = chipPair(supportsRule(MENTION_ME_MINE, true), host);

    return [text, background];
  };

  it.each(['#3a7bd5', '#d63384', 'rgb(216,84,159)', '#757575', '#767676', '#747474', '#777777', '#e0291a', '#00a000', '#0000ff', '#808000'])('picks white or black at 4.58:1 or more on the chip colour %s', (bg) => {
    const hex = bg.startsWith('rgb(') ? `#${(bg.match(/\d+/g) ?? []).map((n) => Number(n).toString(16).padStart(2, '0')).join('')}` : bg;
    const [text, background] = textOn(hex);
    expect(text[3]).toBe(1);
    expect(ratio(text, background)).toBeGreaterThanOrEqual(4.57);
  });

  it('switches on the exact relative luminance 0.179 over a grid of colours', () => {
    let worst = 100;
    for (let r = 0; r <= 255; r += 51) {
      for (let g = 0; g <= 255; g += 51) {
        for (let b = 0; b <= 255; b += 51) {
          const hex = `#${[r, g, b].map((n) => n.toString(16).padStart(2, '0')).join('')}`;
          const [text, background] = textOn(hex);
          worst = Math.min(worst, ratio(text, background));
          expect(text[3], hex).toBe(1);
          // White below the threshold, black above it.
          expect(luminanceOf(text) > 0.5, hex).toBe(luminanceOf(background) < 0.179);
        }
      }
    }
    expect(worst).toBeGreaterThanOrEqual(4.57);
  });

  it('explains the audit case: mixing with the page text would not have read', () => {
    const tokens = HOSTS['dark page, dark accent #1264a3, white on it, light text'] as Tokens;
    const old = color('color-mix(in srgb, var(--nowo-chat-text) 30%, var(--nowo-chat-accent))', tokens);
    expect(ratio(color('var(--nowo-chat-on-accent)', tokens), old)).toBeLessThan(4.5);
  });

  it('derives the own-bubble code and viewer-mention defaults from the bubble colours (2.44)', () => {
    // Literal :root values would not follow a themed subtree: the defaults are var() fallbacks with color-mix().
    for (const block of [BASE, CONTRAST_LIGHT, DARK, CONTRAST_DARK]) {
      for (const name of ['mention-me-mine-bg', 'mention-me-mine-text', 'code-mine-bg', 'code-mine-text', 'code-mine-block-text', 'code-mine-border']) {
        expect(block, name).not.toHaveProperty([`--nowo-chat-${name}`]);
      }
    }
    const inverse = 'rgb(from var(--nowo-chat-on-accent) calc(255 - r) calc(255 - g) calc(255 - b))';
    const box = supportsRule(CODE_MINE);
    expect(box.background).toBe(`var(--nowo-chat-code-mine-bg, color-mix(in srgb, ${inverse} 30%, var(--nowo-chat-accent)))`);
    expect(box['border-color']).toBe(`var(--nowo-chat-code-mine-border, color-mix(in srgb, ${inverse} 50%, var(--nowo-chat-accent)))`);
    expect(supportsRule(CODE_MINE_INLINE).color).toBe('var(--nowo-chat-code-mine-text, var(--nowo-chat-on-accent))');
    expect(supportsRule(CODE_MINE_BLOCK, true).color).toBe('var(--nowo-chat-code-mine-block-text, var(--nowo-chat-code-mine-text, var(--nowo-chat-on-accent)))');
    const chip = supportsRule(MENTION_ME_MINE, true);
    expect(chip['--_nowo-chat-chip-bg']).toMatch(/^var\(--nowo-chat-mention-me-mine-bg, var\(--nowo-chat-mention-me-bg, color-mix\(in srgb, var\(--nowo-chat-warn\)/);
    expect(chip.background).toBe('var(--_nowo-chat-chip-bg)');
    expect(chip.color).toMatch(/^var\(--nowo-chat-mention-me-mine-text, var\(--nowo-chat-mention-me-text, color\(from var\(--_nowo-chat-chip-bg\) xyz-d65 calc\(clamp\(0, calc\(\(0\.179 - y\) \* 1e6\), 1\)/);
    // The @supports probe tests the exact expression the rule uses (with `red` as the origin).
    const probe = /\n@supports \(color: (color\(from red xyz-d65 [^\n]*\))\) \{/.exec(CSS)?.[1];
    expect(probe).toBeDefined();
    expect(chip.color).toContain((probe as string).replace('from red', 'from var(--_nowo-chat-chip-bg)'));
    // Every relative-colour @supports probe is the expression its block uses (code panel and thumb: rgb inverse; chip: xyz).
    expect([...CSS.matchAll(/\n *@supports \(color: (rgb|color)\(from red /g)].map((m) => m[1]).sort()).toEqual(['color', 'rgb', 'rgb', 'rgb']);
    // Without relative colours the own bubble keeps the neutral panel and the 2.43 chip.
    expect(rule(CODE_MINE_INLINE).color).toBe('var(--nowo-chat-code-mine-text, var(--nowo-chat-code-inline-text))');
    expect(rule(CODE_MINE_BLOCK, true).color).toBe('var(--nowo-chat-code-mine-block-text, var(--nowo-chat-code-mine-text, var(--nowo-chat-code-text)))');
    expect(rule(CODE_MINE).background).toBe('var(--nowo-chat-code-mine-bg, var(--nowo-chat-code-bg))');
    expect(rule(MENTION_ME_MINE, true).color).toBe('var(--nowo-chat-mention-me-mine-text, var(--nowo-chat-mention-me-text, var(--nowo-chat-text)))');
    // An override wins over the derived default, and the block text over the shared one.
    expect(color(box.background as string, { ...BASE, '--nowo-chat-code-mine-bg': '#102030' })).toEqual([0x10, 0x20, 0x30, 1]);
    expect(chipPair(chip, { ...BASE, '--nowo-chat-mention-me-mine-text': '#010203' })[0]).toEqual([1, 2, 3, 1]);
    expect(chipPair(chip, { ...BASE, '--nowo-chat-mention-me-text': '#040506' })[0]).toEqual([4, 5, 6, 1]);
    const block = supportsRule(CODE_MINE_BLOCK, true).color as string;
    expect(color(block, { ...BASE, '--nowo-chat-code-mine-text': '#111111', '--nowo-chat-code-mine-block-text': '#222222' })).toEqual([0x22, 0x22, 0x22, 1]);
    expect(color(block, { ...BASE, '--nowo-chat-code-mine-text': '#111111' })).toEqual([0x11, 0x11, 0x11, 1]);
    // The thumb of the scrollbar of an own-bubble code block follows the border token.
    expect(CSS).toMatch(/\.nowo-chat-msg--mine \.nowo-chat-bubble pre::-webkit-scrollbar-thumb \{\s*background: var\(--nowo-chat-code-mine-border,/);
    expect(CSS).toMatch(/\.nowo-chat-msg--mine \.nowo-chat-bubble pre \{\s*scrollbar-color: var\(--nowo-chat-code-mine-border,/);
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
