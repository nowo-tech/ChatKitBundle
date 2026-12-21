<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

/**
 * 2.29 (CK-CARD-PREVIEWS): optional part of a ChatCardProviderInterface whose type is a secret (isSecret() is true): the
 * generic line that stands for its cards outside the reader's own card (conversation list, push, digest, search,
 * notification previews, reply, quote and copy), instead of "🔑 Shared a secret" (`chat.card_secret`). Implement it on
 * the card provider itself; a provider without it, or whose type is not a secret, keeps the previous texts.
 *
 * - **Generic on purpose.** The line names the type ("🚨 Issue alert"), never a card: it reaches lock screens and e-mails.
 *   The method gets no card id, reader or conversation. Do not answer anything remembered from render() or canShare().
 * - **In the language asked.** Push, digest and notification previews are written in their recipient's language, which is
 *   not the language of the current request or worker: pass `$locale` to your translator.
 * - Plain text: never read as Markdown or HTML (Reply and Quote put a line that holds Markdown or an address in the message
 *   as inline code). Line breaks and repeated spaces become one space, control and bidirectional characters are removed,
 *   and at most ChatCards::PREVIEW_LINE_MAX characters are kept. An empty line, or one of blank characters only, and an
 *   exception (logged by class name only) fall back to `chat.card_secret`.
 *
 * Asked once per secret card shown as text: keep it cheap, and keep no per-request state (FrankenPHP worker mode).
 */
interface ChatCardPreviewLineInterface extends ChatCardProviderInterface
{
    /**
     * The generic line of the card type.
     *
     * @param string|null $locale The language to answer in; null for the current one (as Symfony's translator takes it)
     *
     * @return string The translated line, without any data of a card
     */
    public function previewLine(?string $locale = null): string;
}
