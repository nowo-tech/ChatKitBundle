import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';

/**
 * 2.50.1 (CK-UNANCHORED-HAS): the 1.21 full-height rule had `[class*="nowo-ui-host-page--"]` inside a `:has()` whose
 * subject was bare. An attribute substring test makes every change of that attribute anywhere in the page re-run the
 * `:has()`, and with a bare subject each layout read then restyled much more than the changed element (a host measured
 * 80–90 ms per key). Rules for the shipped stylesheets:
 *   1. no attribute substring or prefix test (`*=`, `^=`, `$=`, `~=`, `|=`) inside `:has()`, and no test of the
 *      `class` or `style` attribute there at all (`[class]` re-runs the `:has()` on every class change too);
 *   2. a `:has()` subject without an anchor of its own (a class, an id, a specific type, `:root`, `&`) is allowed only
 *      when every `:has()` argument is built from classes, ids, attribute presence tests, combinators and
 *      `:is()` / `:where()` / `:not()` of those. `html`, `body`, `div`, `span` and `*` are no anchor.
 */

/** Stylesheets the bundle ships (Vitest runs from the bundle root). */
const SHIPPED = ['src/Resources/public/css/nowo-chat.css'];

/** Types that match too much of a page to anchor a `:has()` subject. */
const BROAD_TYPES = new Set(['html', 'body', 'div', 'span']);

/** Splits `text` at `separator` outside parentheses, brackets and strings. */
function splitTopLevel(text: string, separator: (ch: string) => boolean): string[] {
  const parts: string[] = [];
  let depth = 0;
  let quote = '';
  let current = '';
  for (const ch of text) {
    if (quote) {
      current += ch;
      if (ch === quote) quote = '';
      continue;
    }
    if (ch === '"' || ch === "'") quote = ch;
    else if (ch === '(' || ch === '[') depth++;
    else if (ch === ')' || ch === ']') depth--;
    if (depth === 0 && separator(ch)) {
      parts.push(current);
      current = '';
      continue;
    }
    current += ch;
  }
  parts.push(current);
  return parts;
}

/** The subject compound of one complex selector: what follows its last top-level combinator. */
function subjectCompound(complex: string): string {
  const parts = splitTopLevel(complex.trim().replace(/\s*([>+~])\s*/g, '$1'), (ch) => /[\s>+~]/.test(ch));
  return parts.filter((p) => p !== '').pop() ?? '';
}

interface Pseudo {
  name: string;
  arg: string;
  start: number;
  end: number;
}

/** The outermost functional pseudo-classes of a selector, in order. */
function functionalPseudos(selector: string): Pseudo[] {
  const found: Pseudo[] = [];
  let i = 0;
  while (i < selector.length) {
    const fn = /^:([a-zA-Z-]+)\(/.exec(selector.slice(i));
    if (fn === null) {
      i++;
      continue;
    }
    let depth = 0;
    let j = i + fn[0].length - 1;
    for (; j < selector.length; j++) {
      if (selector[j] === '(') depth++;
      else if (selector[j] === ')' && --depth === 0) break;
    }
    found.push({ name: fn[1] ?? '', arg: selector.slice(i + fn[0].length, j), start: i, end: j + 1 });
    i = j + 1;
  }
  return found;
}

/** The `:has()` arguments of a selector, also inside `:is()` / `:where()` / `:not()` (outermost `:has()` only). */
function hasArguments(selector: string): string[] {
  const args: string[] = [];
  let from = selector.indexOf(':has(');
  while (from !== -1) {
    let depth = 0;
    let j = from + 4;
    for (; j < selector.length; j++) {
      if (selector[j] === '(') depth++;
      else if (selector[j] === ')' && --depth === 0) break;
    }
    args.push(selector.slice(from + 5, j));
    from = selector.indexOf(':has(', j);
  }
  return args;
}

/**
 * Whether a compound carries an anchor of its own: a class, an id, a type other than a broad one, `:root` or `&`
 * (directly, or in every argument of an `:is()` / `:where()`).
 */
function isAnchored(compound: string): boolean {
  let rest = compound;
  let anchoredByList = false;
  for (const p of functionalPseudos(compound).reverse()) {
    if ((p.name === 'is' || p.name === 'where')
      && splitTopLevel(p.arg, (ch) => ch === ',').every((arg) => isAnchored(subjectCompound(arg)))) {
      anchoredByList = true;
    }
    rest = rest.slice(0, p.start) + rest.slice(p.end);
  }
  if (anchoredByList || rest.includes('&') || /:root\b/.test(rest)) return true;
  // Attribute selectors and plain pseudo-classes do not anchor; `*` is no type.
  rest = rest.replace(/\[[^\]]*\]/g, '').replace(/::?[a-zA-Z-]+/g, '');
  if (/(^|[^\\])[.#][a-zA-Z_-]/.test(rest)) return true;
  const type = /^[a-zA-Z][a-zA-Z0-9-]*/.exec(rest)?.[0].toLowerCase();
  return type !== undefined && !BROAD_TYPES.has(type);
}

/** Whether a `:has()` argument is built from classes, ids, attribute presence tests and combinators only. */
function isSimpleArgument(arg: string): boolean {
  const flat = arg.replace(/:(is|where|not)\(/g, '(').replace(/[()]/g, ' ');
  return /^(\s|[>+~,]|[.#][\w-]+|\[\s*[\w-]+\s*\])*$/.test(flat);
}

/** Every selector list (style rules only, at any `@media` / `@supports` / `@container` / `@layer` depth). */
function selectorLists(css: string): string[] {
  const source = css.replace(/\/\*[\s\S]*?\*\//g, '');
  const lists: string[] = [];
  let prelude = '';
  for (const ch of source) {
    if (ch === '{') {
      const head = prelude.trim();
      // An at-rule prelude (@media, @supports…) is no selector.
      if (!head.startsWith('@')) lists.push(head);
      prelude = '';
    } else if (ch === '}' || ch === ';') {
      prelude = '';
    } else {
      prelude += ch;
    }
  }
  return lists;
}

/** Each complex selector of a stylesheet. */
function complexSelectors(css: string): string[] {
  return selectorLists(css).flatMap((list) => splitTopLevel(list, (ch) => ch === ',').map((c) => c.trim()));
}

/** The selectors whose `:has()` subject has no anchor while one of its arguments is not simple. */
function unanchoredHas(css: string): string[] {
  return complexSelectors(css).filter((complex) => {
    const subject = subjectCompound(complex);
    return subject.includes(':has(') && !isAnchored(subject) && !hasArguments(subject).every(isSimpleArgument);
  });
}

/** The selectors with an attribute substring or prefix test, or any `class` / `style` attribute test, in a `:has()`. */
function attributeTestsInHas(css: string): string[] {
  return complexSelectors(css).filter((complex) => hasArguments(complex)
    .some((arg) => /\[[^\]]*[*^$~|]=/.test(arg) || /\[\s*(class|style)\s*([*^$~|]?=|\])/i.test(arg)));
}

describe('expensive :has() selectors (2.50.1, CK-UNANCHORED-HAS)', () => {
  it('flags an unanchored :has() subject with a non-simple argument', () => {
    const css = `
      :has(> .a:hover), * :has(div), .b > :not(.c):has(.c:checked) { x: 1 }
      div:has(> .a:focus), body:has(:checked), :is(:has(p)), :where(.a, :has(.b)):has(span) { x: 1 }
      @media (min-width: 1px) { @supports (display: grid) { [data-x]:has(.a:empty) { x: 1 } } }
      /* .ignored:has(p) { } */
      :has(> .a.b), :has(> :is(.c, [d]:where(:not(#e))) > .f), .g > :not(.h):has(.h) { x: 1 }
      .a:has(> p:hover), main:has(> b), :where(main, .c):has(p), :root:has(dialog[open]), &:has(> p) { x: 1 }
      .d > li:has(:checked), .f:not(.g):has(p), section:has(> .i) { x: 1 }
    `;
    expect(unanchoredHas(css)).toEqual([
      ':has(> .a:hover)',
      '* :has(div)',
      '.b > :not(.c):has(.c:checked)',
      'div:has(> .a:focus)',
      'body:has(:checked)',
      ':is(:has(p))',
      ':where(.a, :has(.b)):has(span)',
      '[data-x]:has(.a:empty)',
    ]);
  });

  it('flags an attribute substring or prefix test inside :has()', () => {
    const css = `
      main:has(> [class*="x--"] > .a), .b:has([c^=d]), .e:has(.f [ g$=h ]), .i:has(:is([j~=k])), .l:has([m|=n]) { x: 1 }
      .o:has([p]), .q[r*=s]:has(.t), .u:has([v="w"]), .x:has(> .y) { x: 1 }
    `;
    expect(attributeTestsInHas(css)).toEqual([
      'main:has(> [class*="x--"] > .a)',
      '.b:has([c^=d])',
      '.e:has(.f [ g$=h ])',
      '.i:has(:is([j~=k]))',
      '.l:has([m|=n])',
    ]);
  });

  it('flags any class or style attribute test inside :has(), presence tests included', () => {
    const css = `
      :has(> [class] > .a), .b:has([ CLASS ]), .c:has([style]), .d:has(:not([style="x"])), .e:has([class=f]) { x: 1 }
      .g:has([data-class]), .h:has([classname]), .i[class]:has(.j), .k:has([data-style]) { x: 1 }
    `;
    expect(attributeTestsInHas(css)).toEqual([
      ':has(> [class] > .a)',
      '.b:has([ CLASS ])',
      '.c:has([style])',
      '.d:has(:not([style="x"]))',
      '.e:has([class=f])',
    ]);
    // The bare :has() subject with a [class] presence argument is caught by this rule, not by the subject rule.
    expect(unanchoredHas(':has(> [class] > .a) { x: 1 }')).toEqual([]);
  });

  it('still flags the 2.50.0 full-height rule', () => {
    const css = `:has(> [class*="nowo-ui-host-page--"] > .nowo-chat-page.nowo-chat-page--fill),
      :has(> .nowo-chat-page.nowo-chat-page--fill) { display: flex; }`;
    expect(attributeTestsInHas(css)).toEqual([
      ':has(> [class*="nowo-ui-host-page--"] > .nowo-chat-page.nowo-chat-page--fill)',
    ]);
  });

  it.each(SHIPPED)('%s has none', (path) => {
    const css = readFileSync(path, 'utf8');
    expect(unanchoredHas(css)).toEqual([]);
    expect(attributeTestsInHas(css)).toEqual([]);
  });
});
