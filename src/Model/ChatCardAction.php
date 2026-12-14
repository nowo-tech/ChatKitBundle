<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model;

use InvalidArgumentException;
use Nowo\ChatKitBundle\Enum\ChatCardActionKind;

/**
 * 2.6 (spec 259): one action of a card: a same-origin link of the host, or (`dialog`) a host page the dock opens in its
 * UiKit dialog. The URL is a reference to the host's own page; it must never carry a secret or a key (the host checks
 * the viewer again when the page is opened).
 *
 * 2.16 (Beacon spec 275): post() and select() build the actions the dock sends to ChatKit's card action route, run by
 * the host's ChatCardActionHandlerInterface (no URL: `url` is empty, `dialog` false).
 */
final readonly class ChatCardAction
{
    /** Longest label (characters). */
    public const int LABEL_MAX = 40;

    public string $key;

    public string $label;

    public string $url;

    public bool $dialog;

    /**
     * @param string $key Action key (reference key grammar)
     * @param string $label Translated label
     * @param ChatCardActionKind $kind What it does
     * @param string $url Same-origin path of the host page (2.16: ignored, and empty, for `post` and `select`)
     * @param bool $dialog Open the page in the dock's dialog instead of following the link (2.16: false for `post` and `select`)
     *
     * @throws InvalidArgumentException When the key, the label or the URL is not valid
     */
    public function __construct(string $key, string $label, public ChatCardActionKind $kind, string $url, bool $dialog = false)
    {
        $this->key    = ChatCardText::key($key, 'A card action');
        $this->label  = ChatCardText::required($label, self::LABEL_MAX, 'A card action');
        $this->url    = $kind->isHandled() ? '' : ChatCardText::path($url, 'A card action');
        $this->dialog = $dialog && !$kind->isHandled();
    }

    /**
     * 2.16: a button that runs the host's action handler for this key (ChatCardActionHandlerInterface::handle(), no value).
     *
     * @param string $key Action key (reference key grammar)
     * @param string $label Translated label
     *
     * @throws InvalidArgumentException When the key or the label is not valid
     */
    public static function post(string $key, string $label): self
    {
        return new self($key, $label, ChatCardActionKind::Post, '');
    }

    /**
     * 2.16: a drop-down: its options come from ChatCardActionHandlerInterface::options() when the person opens it, and the
     * chosen value (checked against those options again on the server) runs the handler.
     *
     * @param string $key Action key (reference key grammar)
     * @param string $label Translated label
     *
     * @throws InvalidArgumentException When the key or the label is not valid
     */
    public static function select(string $key, string $label): self
    {
        return new self($key, $label, ChatCardActionKind::Select, '');
    }

    /**
     * @return array{key: string, label: string, kind: string, url: string, dialog: bool}
     */
    public function toArray(): array
    {
        return ['key' => $this->key, 'label' => $this->label, 'kind' => $this->kind->value, 'url' => $this->url, 'dialog' => $this->dialog];
    }
}
