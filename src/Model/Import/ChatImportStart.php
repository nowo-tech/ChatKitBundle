<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model\Import;

use Nowo\ChatKitBundle\Import\ChatImportException;
use Nowo\ChatKitBundle\Import\ChatImportRules;
use Nowo\ChatKitBundle\Model\ChatChannelKey;
use Nowo\ChatKitBundle\Model\ChatUserInterface;

/**
 * 2.25 (spec 011): what starts (or resumes) an import run: ChatImportInterface::begin().
 */
final readonly class ChatImportStart
{
    /** The label kept: plain text, at most 120 characters. */
    public ?string $label;

    /**
     * @param string $scopeKey The host scope the history goes into (the channel key rule)
     * @param string $source The source system, a slug (`other_chat`)
     * @param string $runKey The host's resume key (the channel key rule): the same key resumes the same run
     * @param ChatUserInterface|null $actor The host admin who runs it; null for a console job (audited as system)
     * @param string|null $label An optional label of the run
     *
     * @throws ChatImportException `invalid_external_id` for a scope, source or run key outside its rule
     */
    public function __construct(
        public string $scopeKey,
        public string $source,
        public string $runKey,
        public ?ChatUserInterface $actor = null,
        ?string $label = null,
    ) {
        if (!ChatChannelKey::isValid($scopeKey) || !ChatImportRules::isSource($source) || !ChatChannelKey::isValid($runKey)) {
            throw new ChatImportException(ChatImportException::INVALID_EXTERNAL_ID);
        }
        $this->label = ChatImportRules::plain($label, 120);
    }
}
