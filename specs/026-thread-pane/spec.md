# Feature specification: the thread pane (2.41.0)

**Package**: `nowo-tech/chat-kit-bundle`
**Status**: Implemented (2.41.0, unreleased)
**Request**: owner, 2026-12-23: «revisa la maquetación de los hilos en el chat, mejora la UX» (UX first). **Builds on**:
1.36 threads (`docs/USAGE.md`, *Forward, threads and edit history*), [spec 025](../025-channel-delete/spec.md) (the
2.40.0 front end it is stacked on). **Tasks**: [`tasks.md`](tasks.md) · **Reference**:
[`docs/USAGE.md`](../../docs/USAGE.md#thread-pane-241)

## Table of contents

- [Summary](#summary)
- [Problems seen in production](#problems-seen-in-production)
- [User scenarios](#user-scenarios)
- [Contract](#contract)
- [Functional requirements](#functional-requirements)
- [Out of scope](#out-of-scope)
- [Questions and decisions](#questions-and-decisions)
- [Tests plan](#tests-plan)

## Summary

Until 2.40 a thread opened in a modal `<dialog>` appended to `<body>`: it dimmed the page, covered the channel and
trapped focus. 2.41.0 replaces it with a **non-modal thread pane**, close to Slack's: in the full-page chat it docks next
to the conversation, which narrows and stays readable, scrollable and usable; in the floating dock and on narrow screens
it slides over the conversation window with a back arrow. The root and the replies are drawn by the same code as the
channel's messages, and the reply box is a copy of the channel's composer. No server, schema or configuration change.

## Problems seen in production

Full-page chat, dark theme, `body > dialog.nowo-chat-thread-panel`:

| # | Problem | 2.41 |
| --- | --- | --- |
| P1 | A modal overlay dims the page and covers the channel; the open message is cut off. | A docked, non-modal pane inside the conversation window; the conversation narrows next to it. |
| P2 | The header says only "Thread", with a tiny ×. | "Thread" + "#channel" (a link back), a labelled close button (32 px target). |
| P3 | The root is a small bubble, then "2 replies". | The root in full (avatar, bold name, time, reactions, files, actions), then a "N replies" line across the pane. |
| P4 | Replies have no avatars, tiny "Name · time", no grouping. | The channel's message lines: avatar, name, time, grouping, hover actions, menu, reactions, files, code and mentions. |
| P5 | A bare textarea and a separate "Send" pill. | The channel's composer: format toolbar, quick replies, emoji, @mentions, #references, send key and hint, counter. |
| P6 | Empty space. | Replies from the top, the composer pinned at the bottom, opened on the latest reply. |
| P7 | Width and focus. | `min(440px, 40vw)`, resizable and remembered; focus to the reply box on open, back to "N replies" on close. |

## User scenarios

- **US-01 (P1)**: Ana reads `#ops` in the full-page chat and clicks "2 replies" under a message. The pane opens on the
  right (440 px on her 1440 px screen); `#ops` narrows to the rest and she can still scroll it and type in its composer.
  The caret is in the reply box; the pane shows the latest reply. She replies with Enter.
- **US-02 (P1)**: She presses Escape: the pane closes, `#ops` takes the whole width again and focus is back on
  "3 replies".
- **US-03 (P2)**: She drags the divider to make the pane wider (or focuses it and presses ←). After a reload the pane
  opens with that width.
- **US-04 (P1)**: Luis uses the floating dock on another page. "Reply in thread" slides the pane over his small window;
  the back arrow ("Back to #ops") returns to the conversation.
- **US-05 (P1)**: On a phone the pane covers the whole conversation, with the back arrow.
- **US-06 (P2)**: Bea pastes the link of a reply (`?message=<reply uuid>`, from **Copy link**): the conversation opens,
  the pane opens on the reply's thread and the reply is shown and highlighted.
- **US-07 (P2)**: In the pane Ana reacts to a reply, edits her own reply in place, quotes a reply into the reply box and
  copies a reply's link — the same actions as in the channel.

## Contract

- **Markup**: `aside.nowo-chat-thread-panel[data-part="thread-panel"]` inside the conversation window
  (`.nowo-chat-window`, which gets `has-thread-pane` while it is open), with `aria-label` "Thread in #channel"
  (`chat.thread_in`). Parts: `thread-resizer` (`role="separator"`, `aria-valuenow/min/max`), `thread-back`,
  `thread-channel`, `thread-close`, `thread-body`, `thread-root`, `thread-divider` / `thread-count`, `thread-older`,
  `thread-replies` / `thread-reply` (`li`, holding an `article.nowo-chat-msg` with `data-thread-role="reply"`; the root's
  line has `data-thread-role="root"` and `nowo-chat-msg--thread-root`), `thread-status`, `thread-composer` (a copy of the
  `window` template's composer; its `input`, `send`, `emoji-toggle`, `counter`, `counter-announce` parts are renamed
  `thread-*`).
- **Layout**: by default the pane covers the window (`position: absolute; inset: 0`) with the back arrow. In the
  full-page chat the conversation column is a size container (`container: nowo-chat-conversation / inline-size`); from
  580 px of container width the pane docks: `width` and the window's `padding-right` are
  `clamp(--nowo-chat-thread-pane-min-width, --nowo-chat-thread-pane-width, 100cqw − --nowo-chat-thread-pane-channel-min-width)`,
  the divider shows and the close button replaces the back arrow.
- **Tokens** (new, on `:root`): `--nowo-chat-thread-pane-width` (`min(440px, 40vw)`), `-min-width` (`300px`),
  `-channel-min-width` (`280px`), `-divider` (`var(--nowo-chat-border)`), `-divider-active` (`var(--nowo-chat-accent)`),
  `-divider-hit` (`8px`).
- **Storage**: `localStorage['nowo-chat-thread-pane-width']` (px), like the format toolbar's key; the divider sets
  `--nowo-chat-thread-pane-width` on the window element (CSSOM, no inline style attribute).
- **Translations** (seven languages): `chat.thread_in`, `thread_close`, `thread_back`, `thread_resize`,
  `thread_show_in`, `thread_reply_placeholder`. The "N replies" line uses the existing `thread_one_reply` /
  `thread_replies_count`.
- **Server**: unchanged. The pane uses `GET/POST …/messages/{m}/thread`, `POST …/thread/read`, and the usual message
  endpoints for reactions, edit, delete, link, save, info.

## Functional requirements

- **FR-001** The pane is non-modal: no `showModal()`, no backdrop, no focus trap; the conversation stays usable.
- **FR-002** Full-page chat, container ≥ 580 px: docked at the right edge; the conversation narrows (padding) and keeps
  scrolling; narrower, and in the floating dock: over the window with a back arrow.
- **FR-003** The divider resizes with the pointer (pointer capture) and the keyboard (← widens, → narrows, Shift ×4,
  Home / End); limits from the tokens and the window width; the width is kept in `localStorage`.
- **FR-004** Header: "Thread", the conversation name (`#name` for a channel, the person's name in a direct
  conversation) as a button that shows the root in the conversation (docked: the pane stays; over: the pane closes
  first), a close button labelled "Close thread" (docked) or a back arrow "Back to #name" (over), both ≥ 32 px.
- **FR-005** The root: the channel's line with avatar and name always (own messages too, left-aligned), no "N replies"
  button, no Reply in thread nor Pin in its menu; then the "N replies" line.
- **FR-006** Replies: the channel's lines (`renderMessage`), grouped by author like the channel (`startsGroup`);
  actions and menu as in the channel minus Pin (replies are never pinned), Reply in thread and Mark unread (the channel's
  read marker). Reply and Quote write into the pane's reply box. A line being edited keeps its editor through repaints.
- **FR-007** Composer: a copy of the channel's composer (template `window`): format toolbar and Ctrl/⌘+B/I/K, quick
  replies, emoji, @mentions, #references, the viewer's send key and its hint, the counter. Not the files button, cards
  or composer actions (Q-026-2, Q-026-5). The application's extra form fields are left out.
- **FR-008** Opening focuses the reply box (the close button when the viewer may not write) and scrolls to the latest
  reply; an own reply lands on it; others' replies keep the scroll unless it was at the bottom; older replies keep the
  visible position.
- **FR-009** Escape closes the pane unless an inner control used it (mention list, emoji picker, editor, menu) and never
  reaches the window (which would minimise). Focus returns to the root's "N replies" button, else its line, else the
  composer.
- **FR-010** `?message=<reply uuid>` opens the conversation, then the pane at the reply, highlighted for 2 s.
- **FR-011** `prefers-reduced-motion` (and `html[data-motion]`): the slide-in only with `no-preference` (or `full`);
  the docked pane never animates. Forced colours keep the divider and the "N replies" line.
- **FR-012** Light, dark and more-contrast themes through the existing tokens; the divider uses
  `--nowo-chat-thread-pane-divider`.

## Out of scope

- "Also send to #channel" (Q-026-1) and files in thread replies (Q-026-2): both need server changes.
- A draft for the thread reply box (it is not kept, as before).
- A server-side preference for the pane width.

## Questions and decisions

| # | Question | Recommendation (built) |
| --- | --- | --- |
| Q-026-1 | Slack's "Also send to #channel" checkbox? | **Not built.** The message model has no broadcast of a thread reply into the channel, and the request rules out server-side model changes. Follow-up for the owner: a `broadcast` flag on the reply (one message, also listed in the timeline with "replied to a thread"), rather than a second copied message. |
| Q-026-2 | Attach files from the thread composer? | **Not built.** `POST …/thread` takes `{body}` only. Follow-up: accept `attachments` there through the existing upload pipeline (scan, quota, previews), then add the files button. |
| Q-026-3 | `&reply=<uuid>` deep links? | They do not exist. **Copy link** of a reply already gives `?message=<reply uuid>`; that link now opens the pane at the reply. No new parameter. |
| Q-026-4 | Where is the pane width kept? | `localStorage` in this browser (`nowo-chat-thread-pane-width`), like the format toolbar; not in the server preferences. |
| Q-026-5 | Cards, composer actions and `/` actions in the thread composer? | Left out: the pane posts text replies; the before-send and secret hand-off checks still run. |
| Q-026-6 | What does the "#channel" link do? | Shows the root in the conversation (scrolls to it, highlights it, focuses it). Docked, the pane stays open; over the conversation, it closes first. |
| Q-026-7 | How does one's own root look? | Like the others: avatar and bold name, on the left (Slack's thread header), with the own bubble colour. |
| Q-026-8 | Which menu items in the pane? | The channel's, minus Reply in thread and Pin (root and replies) and Mark unread. |
| Q-026-9 | When does it dock? | From 580 px of conversation-column width (300 px pane + 280 px conversation), measured with a container query, so the grouped sidebar's column counts: the demo's 1280 px layout (a ≈ 600 px column) docks. A host that raises the minimum tokens keeps the 580 px switch (container conditions take no custom properties); the pane then keeps its minimum and the conversation gives way. |
| Q-026-10 | Landmark or non-modal dialog? | A complementary landmark (`<aside aria-label="Thread in #channel">`): it is part of the layout, not an overlay; the dock's window keeps its own role. |
| Q-026-11 | Is the old `ThreadPanel.dialog` kept? | No: the internal class exposes `element` (an `<aside>`). It is not part of the public `NowoChat` exports. |

## Tests plan

- `src/Resources/assets/tests/thread-pane.test.ts`: landmark and label, mount and `has-thread-pane`, grouping, Escape
  (and an inner control's Escape), focus return, back and close buttons, the "#channel" link docked and over, the
  divider (keys, pointer, limits, storage, no storage), the window composer, a line kept while edited, scrolling, the
  deep-linked reply, older replies, the floating fallback.
- `src/Resources/assets/tests/thread-pane-view.test.ts`: the window's lines in the pane (root in full, menus, grouping,
  tap actions, reactions), Quote and Reply into the pane, an edit in the pane, the copied composer (send key, format,
  emoji, counter, hint), a reply link, Escape not minimising the window.
- `thread-panel.test.ts`, `thread.test.ts`, `thread-cards.test.ts`, `thread-attachments.test.ts` updated for the pane.
- Playwright (`demo/symfony8/e2e`): `thread-pane-241.spec.ts` (docked pane next to a usable conversation, grouping,
  code, divider and kept width, Escape and focus; dock slide-over and back), `message-menu-136.spec.ts` (complementary
  landmark, focus back to "1 reply"), `message-menu-136-phone.spec.ts` (the pane covers the conversation, back arrow).
