<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Tests;

use Pcw\Iiif\Presentation\Annotation\Body\TextualBody;
use Pcw\Iiif\Presentation\Annotation\Motivation;
use Pcw\Iiif\Presentation\Mapping\HtmlSanitizer;
use Pcw\Iiif\Presentation\Model\Annotation;
use Pcw\Iiif\Presentation\Model\Canvas;
use Pcw\Iiif\Presentation\Model\Content\Image;
use Pcw\Iiif\Presentation\Model\Manifest;
use Pcw\Iiif\Presentation\Serializer\ContextRegistry;
use Pcw\Iiif\Presentation\Serializer\SerializationOptions;
use Pcw\Iiif\Presentation\Serializer\V3\Serializer;
use Pcw\Iiif\Presentation\Value\NavPlace;
use PHPUnit\Framework\TestCase;

final class SerializerAndModelTest extends TestCase
{
    public function testSchemaContextAddedOnlyWhenStatusIsSerializedAndDoesNotLeakAcrossCalls(): void
    {
        $serializer = new Serializer();

        $draft = Annotation::create('https://example.org/a/1', Motivation::Commenting)
            ->setBody(TextualBody::create('Pending note', 'en'))
            ->setTarget('https://example.org/c/1')
            ->setStatus('Draft');

        $draftJson = $serializer->normalize($draft);
        self::assertSame(
            [ContextRegistry::SCHEMA, ContextRegistry::PRESENTATION_3],
            $draftJson['@context'],
        );

        // Next call on the same Serializer instance must not retain schema context.
        $plain = Manifest::create('https://example.org/m/1', ['en' => 'Plain'])
            ->addItem(Canvas::forContent('https://example.org/c/1', Image::create('https://example.org/i.jpg', 'image/jpeg', 100, 100)));
        $plainJson = $serializer->normalize($plain, new SerializationOptions(strict: true));
        self::assertSame(ContextRegistry::PRESENTATION_3, $plainJson['@context']);

        // navPlace adds navPlace context before Presentation 3.
        $geo = Manifest::create('https://example.org/m/2', ['en' => 'Mapped'])
            ->setNavPlace(NavPlace::point(51.4816, -3.1791, ['en' => 'Cardiff']))
            ->addItem(Canvas::forContent('https://example.org/c/1', Image::create('https://example.org/i.jpg', 'image/jpeg', 100, 100)));
        $geoJson = $serializer->normalize($geo, new SerializationOptions(strict: true));
        self::assertSame([ContextRegistry::NAVPLACE, ContextRegistry::PRESENTATION_3], $geoJson['@context']);
    }

    public function testHtmlSanitizerPreservesUtf8AndDropsUnsafeMarkup(): void
    {
        $sanitizer = new HtmlSanitizer();

        $dirty = '<p>Cymraeg: ŵ ŷ — <script>alert(1)</script><a href="javascript:evil()">bad</a> <a href="https://example.org" onclick="x()">ok</a></p>';
        $clean = $sanitizer->sanitize($dirty);

        self::assertStringContainsString('Cymraeg: ŵ ŷ —', $clean);
        self::assertStringNotContainsString('script', $clean);
        self::assertStringNotContainsString('javascript:', $clean);
        self::assertStringNotContainsString('onclick', $clean);
        self::assertStringContainsString('<a href="https://example.org">ok</a>', $clean);
    }
}
