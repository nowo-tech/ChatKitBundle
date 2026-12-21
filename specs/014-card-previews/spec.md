# Feature specification: typed cards in link previews, generic card lines and the filter row (2.29.0)

**Package**: `nowo-tech/chat-kit-bundle`
**Status**: Implemented (2.29.0, unreleased)
**Design**: request CK-CARD-PREVIEWS (2026-12-21), from a host application in production.
**Builds on**: [`005-secret-cards-slots`](../005-secret-cards-slots/spec.md) (typed cards),
[`008-files-previews-unfurls`](../008-files-previews-unfurls/spec.md) (unfurls)
**Plan**: [`plan.md`](plan.md) · **Tasks**: [`tasks.md`](tasks.md) ·
**Reference**: [`docs/USAGE.md`](../../docs/USAGE.md#the-generic-line-of-a-secret-card-type-chatcardpreviewlineinterface-229)

## Summary

A host application posts bot messages with one card per alert, and marks the card type as a secret so that its title never
leaves the reader's own card. Two things went wrong: the dock previewed the card's own *Open* link under the card, so every
alert showed twice, and the conversation list said "🔑 Shared a secret", as if a person had shared one.

## User scenarios

- **US-01 (P1)**: a message whose only link is a card's action shows the card and no link preview.
- **US-02 (P1)**: a link typed next to a card is still previewed, and a card never uses up one of the three previews.
- **US-03 (P1)**: the conversation list, a push notification and the digest say "🚨 Issue alert", each recipient in their own
  language, and never the title of the alert.
- **US-04 (P1)**: a host application that does nothing sees the same texts as before.
- **US-05 (P2)**: a provider whose line is empty, broken, very long or full of markup never breaks a message or a page.

- **US-06 (P2)**: the "Close all read" button of the conversation list sits next to the *Show* select, not on a line of its own.

## Functional requirements

- **FR-CPV-001**: the dock asks for previews of the web links the author typed: not of a typed card's actions, a `#reference`
  chip, a link card or a `mailto:` link. The first three distinct ones count. The client API applies the same rule
  (`ChatMessageTokens::previewUrls()`), for thread replies too. Unfurls read the links of the message text, which holds a
  card only as `#[…](type:id)`, so no card link can reach them.
- **FR-CPV-002**: `ChatCardPreviewLineInterface` is an optional extension of `ChatCardProviderInterface` with
  `previewLine(?string $locale = null): string`. The method receives the language only: no card id, reader or conversation.
- **FR-CPV-003**: for a type whose `isSecret()` is `true`, the line replaces `chat.card_secret` wherever a card is shown as
  text: the web and client API conversation lists, push, digest, message search and its palette group, notification previews and
  the edit history, and in the dock *Reply*, *Quote*, *Copy text*, the live list preview, the
  pins bar and the screen-reader announcement. A type that is not a secret keeps `#Title`; its line is never asked.
- **FR-CPV-004**: push, digest and notification previews ask for the line in the recipient's locale; the others in the
  request's.
- **FR-CPV-005**: the line is plain text. It is never read as Markdown or HTML, whitespace collapses to one line, control and
  bidirectional characters are removed, and at most 80 characters are kept. HTML output escapes it. *Reply* and *Quote* write
  a line that holds Markdown or an address as inline code (its backticks as `'`); the rest of the quoted text is unchanged.
  A placeholder character typed in a message, or a link around the card, cannot remove, replace or repeat a line in the
  server's texts. A card typed inside the title of a `#reference` reads `#…` there, with or without the contract.
- **FR-CPV-006**: an empty or invisible line (blank characters such as U+3164 and U+2800 included), or an exception, falls
  back to `chat.card_secret`. The log holds the provider's and the exception's class names only. A card's title is never a fallback.
- **FR-CPV-007**: a reader who may not see the card reads "Content not visible", never the line.
- **FR-CPV-008**: with the select filter, "Close all read" is at the end of the select's row, or of the *Filters* button's row on
  phones, as tall as that control and at least 44 px on touch screens. Long labels shrink the select or are cut with an
  ellipsis; the button never wraps or overflows, in either writing direction. DOM order, accessible name and the chips
  layout do not change. A host rule on the same two classes, loaded after the bundle's, still wins.

## Out of scope

- Checking that a line is generic: ChatKit gives the method no card, but cannot stop a provider from remembering one.
- A new field in the client API: only the text of the existing previews changes.
