# Plan: typed cards in link previews and generic card lines (2.29.0)

## Units

- `ChatCardPreviewLineInterface` (new, optional host port).
- `ChatCards::previewLine()`: asks the provider, cleans the line and isolates failures.
- `ChatReferences::plainText()`: the one place every server-side text goes through; `cardHtml()` writes `data-card-line`.
- `ChatMarkdownRenderer::cut()`: the existing cut, shared.
- `nowo-chat.css`: the row of `.nowo-chat-filters--select`; no markup or script change.
- `thread.ts` `typedLinks()` and `message-menu.ts` `cardText()`.

## Decisions

- The method takes the locale. Without it a provider would translate for the current request, and push or digest recipients
  would read the sender's language.
- The contract extends the provider contract, as `ChatCardActionBatchHandlerInterface` does, so no new service tag or
  registration is needed.
- The line is put in after the Markdown markers are removed. Before, a line such as `snake_case` would lose characters on the
  server and keep them in the dock.
- A placeholder character typed in a message, or held by a title, is taken out before the lines are put in (audit ZOC-L1).
- Messages have no backslash escape, and adding one would change how existing texts read. *Reply* and *Quote* therefore use
  inline code, the one form every reader already shows literally, and only for a line that needs it (audit ZOC-L2).
- The dock reads the line from the rendered card, already in the reader's language, and needs no new configuration.
- References are left out of the dock's previews as well: the client API never previewed them, and a chip already shows its
  item.
- The filter row is a wrapping flex row whose main control has a zero basis: it shrinks before anything wraps, and a control a
  host added takes the next line only when the row is full.
- No cache: a line is one translation, and a cached one would have to be kept per locale in a worker.
