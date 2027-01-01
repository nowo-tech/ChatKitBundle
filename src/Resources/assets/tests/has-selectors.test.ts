import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';

/**
 * 2.50.1 (CK-UNANCHORED-HAS): a selector whose subject is only `:has(…)` (`*:has`, `:not(…):has`, `:is(:has(…))`) is
 * tested on every element of the page after every DOM change, so each forced layout read restyles the whole document
 * (the 1.21 full-height rule cost a host 80–90 ms per key). Every `:has()` subject of the shipped stylesheets must carry
 * a type or a class of its own (directly or in each argument of an `:is()` / `:where()`), and no `:has()` argument tests
 * the `class` attribute (`[class*=…]`): that makes every class change anywhere in the page re-run the `:has()`, which was
 * most of the 1.21 rule's cost.
 */

/** Stylesheets the bundle ships (Vitest runs from the bundle root). */
const SHIPPED = ['src/Resources/public/css/nowo-chat.css'];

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

/**
 * Whether a compound selector carries a type, class or id of its own: functional pseudo-classes are removed first,
 * except an `:is()` / `:where()` whose every argument is anchored itself.
 */
function isAnchored(compound: string): boolean {
  let rest = '';
  let anchoredByList = false;
  let i = 0;
  while (i < compound.length) {
    const fn = /^::?([a-zA-Z-]+)\(/.exec(compound.slice(i));
    if (fn) {
      let depth = 0;
      let j = i + fn[0].length - 1;
      for (; j < compound.length; j++) {
        if (compound[j] === '(') depth++;
        else if (compound[j] === ')' && --depth === 0) break;
      }
      const inner = compound.slice(i + fn[0].length, j);
      if (fn[1] === 'is' || fn[1] === 'where') {
        const args = splitTopLevel(inner, (ch) => ch === ',');
        if (args.every((arg) => isAnchored(subjectCompound(arg)))) anchoredByList = true;
      }
      i = j + 1;
      continue;
    }
    rest += compound[i];
    i++;
  }
  // Attribute selectors and plain pseudo-classes do not anchor; `*` is no type.
  rest = rest.replace(/\[[^\]]*\]/g, '').replace(/::?[a-zA-Z-]+/g, '');
  return anchoredByList || /(^|[^\\])[.#][a-zA-Z_-]|^[a-zA-Z][a-zA-Z0-9-]*/.test(rest);
}

/** Every selector list (style rules only, at any `@media` / `@supports` / `@container` / `@layer` depth). */
function selectorLists(css: string): string[] {
  const source = css.replace(/\/\*[\s\S]*?\*\//g, '');
  const lists: string[] = [];
  let prelude = '';
  for (const ch of source) {
    if (ch === '{') {
      const head = prelude.trim();
      // An at-rule prelude (@media, @supports…) is no selector; a style rule's body only holds declarations.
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

/** The unanchored `:has()` subjects of a stylesheet (one entry per complex selector). */
function unanchoredHas(css: string): string[] {
  const found: string[] = [];
  for (const list of selectorLists(css)) {
    for (const complex of splitTopLevel(list, (ch) => ch === ',')) {
      const subject = subjectCompound(complex);
      if (subject.includes(':has(') && !isAnchored(subject)) found.push(complex.trim());
    }
  }
  return found;
}

/** The `:has()` arguments of a selector (outermost ones, with what they nest). */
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

/** The selectors whose `:has()` argument tests the `class` attribute. */
function classAttributeInHas(css: string): string[] {
  const found: string[] = [];
  for (const list of selectorLists(css)) {
    for (const complex of splitTopLevel(list, (ch) => ch === ',')) {
      if (hasArguments(complex).some((arg) => /\[\s*class\s*([~|^$*]?=|\])/i.test(arg))) found.push(complex.trim());
    }
  }
  return found;
}

describe('unanchored :has() subjects (2.50.1, CK-UNANCHORED-HAS)', () => {
  it('flags a bare or pseudo-only :has() subject and accepts an anchored one', () => {
    const css = `
      :has(> .a) { x: 1 }
      * :has(.a), .b > :not(.c):has(.c) { x: 1 }
      :is(:has(.a)), :where(.a, :has(.b)):has(.c) { x: 1 }
      @media (min-width: 1px) { @supports (display: grid) { [data-x]:has(.a) { x: 1 } } }
      /* .ignored:has(.a) { } */
      .a:has(> .b), main:has(> .b), :where(main, .c):has(.d), :is(.a .b):has(.c), .a :has(.b) p { x: 1 }
      .d > li:has(.e), .f:not(.g):has(.h), p:has(> .i) { x: 1 }
    `;
    expect(unanchoredHas(css)).toEqual([
      ':has(> .a)',
      '* :has(.a)',
      '.b > :not(.c):has(.c)',
      ':is(:has(.a))',
      ':where(.a, :has(.b)):has(.c)',
      '[data-x]:has(.a)',
    ]);
  });

  it('flags a class attribute test inside :has()', () => {
    const css = `
      main:has(> [class*="x--"] > .a), .b:has([class]), .c:has(.d [ class^=e ]), .f:has(:is([class~=g])) { x: 1 }
      .h:has([data-class*=i]), .j[class*=k]:has(.l), .m:has(> .n) { x: 1 }
    `;
    expect(classAttributeInHas(css)).toEqual([
      'main:has(> [class*="x--"] > .a)',
      '.b:has([class])',
      '.c:has(.d [ class^=e ])',
      '.f:has(:is([class~=g]))',
    ]);
  });

  it.each(SHIPPED)('%s has none', (path) => {
    const css = readFileSync(path, 'utf8');
    expect(unanchoredHas(css)).toEqual([]);
    expect(classAttributeInHas(css)).toEqual([]);
  });
});
