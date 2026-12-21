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
- The dock reads the line from the rendered card, already in the reader's language, and needs no new configuration.
- References are left out of the dock's previews as well: the client API never previewed them, and a chip already shows its
  item.
- The filter row is a wrapping flex row whose main control has a zero basis: it shrinks before anything wraps, and a control a
  host added takes the next line only when the row is full.
- No cache: a line is one translation, and a cached one would have to be kept per locale in a worker.
