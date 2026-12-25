/** text helpers for the chat dock (i18n interpolation, times, day separators). */

/** An explicit form of a choice string: `{0}`, `{1,2}`, `[1,19]`, `]1,Inf[`, `[-Inf,0]` … then its text. */
const INTERVAL = /^\s*(?:\{\s*(-?\d+(?:\s*,\s*-?\d+)*)\s*\}|([[\]])\s*(-Inf|-?\d+)\s*,\s*(\+?Inf|-?\d+)\s*([[\]]))\s*([\s\S]*)$/;

/**
 * Whether a number is in an explicit form's set or interval.
 *
 * @param match The INTERVAL match.
 * @param count The number.
 * @returns True when the form applies.
 */
function inInterval(match: RegExpExecArray, count: number): boolean {
  if (match[1] !== undefined) {
    return match[1].split(',').some((value) => Number(value) === count);
  }
  const low = match[3] === '-Inf' ? -Infinity : Number(match[3]);
  const high = /Inf$/.test(match[4] as string) ? Infinity : Number(match[4]);
  return (match[2] === '[' ? count >= low : count > low) && (match[5] === ']' ? count <= high : count < high);
}

/**
 * 2.27: a Symfony choice string (`one|many`, with optional `{0}`, `{1,2}`, `[a,b]` / `]a,Inf[` forms) for a count.
 * The dock receives the strings untranslated, so it picks the form itself: the first explicit form that holds the
 * count, else the standard forms — the first one for 1, the second one otherwise (`||` is a literal pipe).
 *
 * @param text The string.
 * @param count The count.
 * @returns The form for the count (the string itself without a pipe).
 */
export function choose(text: string, count: number): string {
  const parts = text.match(/(?:\|\||[^|])+/g) ?? [text];
  if (parts.length < 2) {
    return text.split('||').join('|');
  }
  const standard: string[] = [];
  for (const part of parts) {
    const match = INTERVAL.exec(part);
    if (match === null) {
      standard.push(part.trim());
    } else if (inInterval(match, count)) {
      return (match[6] as string).split('||').join('|');
    }
  }
  const form = standard[count === 1 ? 0 : Math.min(1, standard.length - 1)] ?? (parts[parts.length - 1] as string).replace(INTERVAL, '$6');
  return form.split('||').join('|');
}

/**
 * Translation lookup with `%name%` placeholders. 2.27: with a `count` parameter, a Symfony choice string (`|`) is
 * reduced to its form for that count first (choose()).
 *
 * @param i18n Translated strings.
 * @param key Message key (returned as is when missing).
 * @param params Values for the `%name%` placeholders.
 * @returns The translated text.
 */
export function t(i18n: Record<string, string>, key: string, params: Record<string, string | number> = {}): string {
  let text = i18n[key] ?? key;
  if (typeof params.count === 'number' && text.includes('|')) {
    text = choose(text, params.count);
  }
  for (const [name, value] of Object.entries(params)) {
    text = text.split(`%${name}%`).join(String(value));
  }
  return text;
}

/**
 * Whether two dates fall on the same local calendar day.
 *
 * @param a First date.
 * @param b Second date.
 * @returns True on the same day.
 */
function sameDay(a: Date, b: Date): boolean {
  return a.getFullYear() === b.getFullYear() && a.getMonth() === b.getMonth() && a.getDate() === b.getDate();
}

/**
 * "Today" / "Yesterday" / a localised date, for the day separators of a thread.
 *
 * @param iso ISO 8601 date of the message.
 * @param i18n Translated strings (`today`, `yesterday`).
 * @param locale Locale for the date.
 * @param now Reference date (tests).
 * @returns The label (the year only when it is not the current one).
 */
export function dayLabel(iso: string, i18n: Record<string, string>, locale: string, now: Date = new Date()): string {
  const date = new Date(iso);
  if (sameDay(date, now)) {
    return t(i18n, 'today');
  }
  const yesterday = new Date(now);
  yesterday.setDate(now.getDate() - 1);
  if (sameDay(date, yesterday)) {
    return t(i18n, 'yesterday');
  }
  return date.toLocaleDateString(locale, {
    day: 'numeric',
    month: 'long',
    year: date.getFullYear() === now.getFullYear() ? undefined : 'numeric',
  });
}

/**
 * Localised time of a message (hours and minutes).
 *
 * @param iso ISO 8601 date.
 * @param locale Locale for the time.
 * @returns The time label.
 */
export function timeLabel(iso: string, locale: string): string {
  return new Date(iso).toLocaleTimeString(locale, { hour: 'numeric', minute: '2-digit' });
}

/**
 * Today's messages: "now" under a minute, then "5 min ago" / "2 hours ago" (Intl.RelativeTimeFormat); null for older
 * days (the clock time is shown instead).
 *
 * @param iso ISO 8601 date of the message.
 * @param i18n Translated strings (`just_now`).
 * @param locale Locale for the label.
 * @param now Reference date (tests).
 * @returns The relative label, or null when the message is not from today.
 */
export function relativeTimeLabel(iso: string, i18n: Record<string, string>, locale: string, now: Date = new Date()): string | null {
  const date = new Date(iso);
  if (!sameDay(date, now)) {
    return null;
  }
  const minutes = Math.floor((now.getTime() - date.getTime()) / 60_000);
  if (minutes < 1) {
    return t(i18n, 'just_now');
  }
  const format = new Intl.RelativeTimeFormat(locale, { numeric: 'always', style: 'short' });
  return minutes < 60 ? format.format(-minutes, 'minute') : format.format(-Math.floor(minutes / 60), 'hour');
}

/**
 * Exact date and time of a message, for the tooltip of its time.
 *
 * @param iso ISO 8601 date.
 * @param locale Locale for the label.
 * @returns e.g. "Thursday, 16 October 2026, 14:05:09".
 */
export function exactTimeLabel(iso: string, locale: string): string {
  return new Date(iso).toLocaleString(locale, { dateStyle: 'full', timeStyle: 'medium' });
}

/**
 * Paints a message time: relative today (kept fresh by refreshRelativeTimes), the clock time on older days, and the
 * exact date and time as its tooltip.
 *
 * @param time The <time> element.
 * @param iso ISO 8601 date.
 * @param i18n Translated strings.
 * @param locale Locale.
 * @param now Reference date (tests).
 */
export function paintMessageTime(time: HTMLElement, iso: string, i18n: Record<string, string>, locale: string, now: Date = new Date()): void {
  const relative = relativeTimeLabel(iso, i18n, locale, now);
  time.setAttribute('datetime', iso);
  time.textContent = relative ?? timeLabel(iso, locale);
  time.title = exactTimeLabel(iso, locale);
  if (relative === null) {
    delete time.dataset.relative;
  } else {
    // What the shared ticker needs to re-paint it without the thread (locale, "now" label).
    time.dataset.relative = '';
    time.dataset.locale = locale;
    time.dataset.justNow = t(i18n, 'just_now');
  }
  startRelativeTicker();
}

/**
 * Re-paints every relative message time on the page ("5 min ago" → "6 min ago"; yesterday's turn into clock times).
 *
 * @param scope Root to look in.
 * @param now Reference date (tests).
 */
export function refreshRelativeTimes(scope: ParentNode = document, now: Date = new Date()): void {
  scope.querySelectorAll<HTMLElement>('time[data-relative]').forEach((time) => {
    const iso = time.getAttribute('datetime');
    if (iso !== null) {
      paintMessageTime(time, iso, { just_now: time.dataset.justNow ?? '' }, time.dataset.locale ?? 'en', now);
    }
  });
}

let ticker: number | undefined;

/** One page-wide 30 s ticker for every open thread (started by the first relative time painted). */
export function startRelativeTicker(): void {
  if (ticker === undefined) {
    ticker = window.setInterval(() => refreshRelativeTimes(), 30_000);
  }
}

/** Stops the shared ticker (tests). */
export function stopRelativeTicker(): void {
  window.clearInterval(ticker);
  ticker = undefined;
}

/**
 * Compact time for the conversation list: time today, weekday this week, else a short date.
 *
 * @param iso ISO 8601 date of the last message, or null.
 * @param locale Locale for the label.
 * @param now Reference date (tests).
 * @returns The label ("" without a date).
 */
export function listTimeLabel(iso: string | null, locale: string, now: Date = new Date()): string {
  if (iso === null) {
    return '';
  }
  const date = new Date(iso);
  if (sameDay(date, now)) {
    return timeLabel(iso, locale);
  }
  const days = (now.getTime() - date.getTime()) / 86_400_000;
  if (days < 6) {
    return date.toLocaleDateString(locale, { weekday: 'short' });
  }
  return date.toLocaleDateString(locale, { day: 'numeric', month: 'short' });
}

/** What startsGroup() reads of a message. */
export interface GroupedMessage {
  authorUuid: string | null;
  createdAt: string;
  authorBot?: string;
  /** 2.42: a broadcast reply in the timeline (it carries a context row and starts its own group). */
  threadBroadcast?: true;
  /** 2.25: an imported guest author (no uuid). */
  authorGuest?: { id: string; source: string };
  authorName?: string | null;
}

/**
 * Messages of the same author within 5 minutes share one header (avatar + name).
 *
 * @param previous Previous message, if any.
 * @param current Message being rendered.
 * @returns True when the current message starts a new group.
 */
/**
 * 2.45: timeline order of two messages, `(sortKey, id)` ascending; id order when either has no sort key (an older
 * server).
 *
 * @param a A message.
 * @param b Another message.
 * @returns Negative, zero or positive, as Array.prototype.sort() expects.
 */
export function timelineOrder(a: { id: number; sortKey?: number }, b: { id: number; sortKey?: number }): number {
  if (a.sortKey !== undefined && b.sortKey !== undefined && a.sortKey !== b.sortKey) {
    return a.sortKey - b.sortKey;
  }
  return a.id - b.id;
}

/**
 * 2.45: whether a message counts as an arrival (unread, "New messages", the list preview): history rows never do.
 *
 * @param message A message.
 * @returns False for a history row.
 */
export function isArrival(message: { history?: boolean }): boolean {
  return message.history !== true;
}

export function startsGroup(
  previous: GroupedMessage | undefined,
  current: GroupedMessage,
): boolean {
  // 2.16: a bot card never joins another author's group (nor a deleted user's, who has no uuid either).
  // 2.42 (spec 027, Q-027-14): a broadcast reply always starts a new group (its context row heads it).
  if (previous === undefined || current.threadBroadcast === true || previous.authorUuid !== current.authorUuid || previous.authorBot !== current.authorBot) {
    return true;
  }
  // 2.25 (audit ZMP-M2): imported guests have no uuid either: two guests (or a guest and a deleted user) are two groups.
  if (previous.authorGuest?.id !== current.authorGuest?.id || (current.authorUuid === null && previous.authorName !== current.authorName)) {
    return true;
  }
  const gap = new Date(current.createdAt).getTime() - new Date(previous.createdAt).getTime();
  return gap > 5 * 60_000 || !sameDay(new Date(previous.createdAt), new Date(current.createdAt));
}

/**
 * Whether a message needs a day separator before it.
 *
 * @param previous Previous message, if any.
 * @param current Message being rendered.
 * @returns True for the first message or a different day than the previous one.
 */
export function isNewDay(previous: { createdAt: string } | undefined, current: { createdAt: string }): boolean {
  return previous === undefined || !sameDay(new Date(previous.createdAt), new Date(current.createdAt));
}
