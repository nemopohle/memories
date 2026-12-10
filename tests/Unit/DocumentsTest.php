<?php

declare(strict_types=1);

namespace OCA\Memories\Tests\Unit;

use OCA\Memories\Service\Documents;
use OCA\Memories\Tests\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * @internal
 */
#[CoversClass(Documents::class)]
final class DocumentsTest extends TestCase
{
    public function testFolderName(): void
    {
        self::assertSame('Dokumente', Documents::folderName());
        self::assertTrue(Documents::isFolderName('Dokumente'));
        self::assertFalse(Documents::isFolderName('dokumente'));
        self::assertFalse(Documents::isFolderName('Dokumente 2'));
    }

    public function testIsInDocumentFolder(): void
    {
        // Inside a document folder, at any depth
        self::assertTrue(Documents::isInDocumentFolder('/u/files/Kernfamilie/Dokumente/Postkarten/karte.jpg'));
        self::assertTrue(Documents::isInDocumentFolder('/u/files/Kernfamilie/Dokumente/Tagebuecher/1943'));

        // The document folder itself, with and without trailing slash
        self::assertTrue(Documents::isInDocumentFolder('/u/files/Kernfamilie/Dokumente/'));
        self::assertTrue(Documents::isInDocumentFolder('/u/files/Kernfamilie/Dokumente'));

        // Regular timeline content
        self::assertFalse(Documents::isInDocumentFolder('/u/files/Kernfamilie/2026/Urlaub/IMG123.jpg'));

        // Similar names must not match
        self::assertFalse(Documents::isInDocumentFolder('/u/files/Dokumente alt/karte.jpg'));
        self::assertFalse(Documents::isInDocumentFolder('/u/files/Meine Dokumente/karte.jpg'));
    }

    public function testMimetypes(): void
    {
        $mimes = Documents::mimetypes();
        self::assertContains('application/pdf', $mimes);
        self::assertContains('image/jpeg', $mimes);
    }

    public function testIsValidCategory(): void
    {
        self::assertTrue(Documents::isValidCategory('Postkarten'));
        self::assertTrue(Documents::isValidCategory('Familie - mütterlicherseits'));

        self::assertFalse(Documents::isValidCategory(''));
        self::assertFalse(Documents::isValidCategory('.'));
        self::assertFalse(Documents::isValidCategory('..'));
        self::assertFalse(Documents::isValidCategory('../for-default'));
        self::assertFalse(Documents::isValidCategory('Briefe/1943'));
        self::assertFalse(Documents::isValidCategory('Briefe\1943'));
    }

    public function testDropNested(): void
    {
        // A document folder inside another one is listed only once
        self::assertSame(
            ['/Kernfamilie/Dokumente'],
            Documents::dropNested(['/Kernfamilie/Dokumente', '/Kernfamilie/Dokumente/Alt/Dokumente']),
        );

        // Sibling folders are all kept, in a stable order
        self::assertSame(
            ['/Familie/Dokumente', '/Kernfamilie/Dokumente'],
            Documents::dropNested(['/Kernfamilie/Dokumente', '/Familie/Dokumente']),
        );

        // A shared path prefix is not a parent
        self::assertSame(
            ['/Kernfamilie/Dokumente', '/Kernfamilie2/Dokumente'],
            Documents::dropNested(['/Kernfamilie/Dokumente', '/Kernfamilie2/Dokumente']),
        );

        self::assertSame([], Documents::dropNested([]));
    }

    public function testTranscriptionNames(): void
    {
        self::assertSame('Brief_1943_Text.pdf', Documents::textNameFor('Brief_1943_Original.pdf'));
        self::assertSame('Brief_1943_Original.pdf', Documents::originalNameFor('Brief_1943_Text.pdf'));

        // Files that do not follow the convention have no partner
        self::assertNull(Documents::textNameFor('Brief_1943.pdf'));
        self::assertNull(Documents::textNameFor('Brief_1943_Text.pdf'));
        self::assertNull(Documents::originalNameFor('Brief_1943_Original.pdf'));
        self::assertNull(Documents::originalNameFor('Kontext.pdf'));
    }
}
