<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Support\Attachment;

use Closure;
use Nowo\ChatKitBundle\Contract\ChatAttachmentPreviewProviderInterface;
use Nowo\ChatKitBundle\Enum\ChatAttachmentKind;
use Nowo\ChatKitBundle\Model\ChatAttachmentPreview;
use Nowo\ChatKitBundle\Model\ChatAttachmentPreviewSubject;
use Nowo\ChatKitBundle\Model\ChatFileStream;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use RuntimeException;
use stdClass;
use Symfony\Component\HttpFoundation\Response;

use function array_map;
use function assert;
use function htmlspecialchars;
use function in_array;

/**
 * 2.12: the test preview provider. PDF and text files get a framed page (text drawn escaped from the stored bytes);
 * images an image preview with dimensions. Records every batch; `fail*` flags make it throw, `status` answers a render
 * status, `junk` adds a wrong answer.
 */
final class TestPreviewProvider implements ChatAttachmentPreviewProviderInterface
{
    /** @var list<list<string>> uuids per previews() call */
    public array $batches = [];

    /** @var list<ChatAttachmentPreviewSubject> */
    public array $rendered = [];

    public bool $failPreviews = false;

    public bool $failRender = false;

    public bool $junk = false;

    public int $status = 200;

    public function previews(ChatUserInterface $viewer, array $subjects): array
    {
        if ($this->failPreviews) {
            throw new RuntimeException('previews down');
        }
        $this->batches[] = array_map(static fn (ChatAttachmentPreviewSubject $subject): string => $subject->uuid, $subjects);
        $out             = [];
        foreach ($subjects as $subject) {
            if (in_array($subject->kind, [ChatAttachmentKind::Pdf, ChatAttachmentKind::Text], true)) {
                $out[$subject->uuid] = new ChatAttachmentPreview(ChatAttachmentPreview::FRAME, 320, 240);
            } elseif ($subject->kind === ChatAttachmentKind::Image && $subject->name !== 'builtin.png') {
                $out[$subject->uuid] = new ChatAttachmentPreview(ChatAttachmentPreview::IMAGE, 64, 48);
            }
        }
        if ($this->junk) {
            // A host answer that is not a preview: ChatKit leaves it out.
            return $out + ['not-a-preview' => new stdClass()]; // @phpstan-ignore return.type
        }

        return $out;
    }

    public function render(ChatAttachmentPreviewSubject $subject, Closure $open): Response
    {
        $this->rendered[] = $subject;
        if ($this->failRender) {
            throw new RuntimeException('render down');
        }
        $stream = $open();
        assert($stream instanceof ChatFileStream);
        $bytes = '';
        while (!$stream->eof()) {
            $bytes .= $stream->read(8192);
        }
        // Opening twice closes the first stream.
        $open();

        return new Response('<pre>' . htmlspecialchars($bytes) . '</pre>', $this->status, ['Content-Type' => 'text/html; charset=UTF-8', 'Content-Security-Policy' => 'host-policy']);
    }
}
