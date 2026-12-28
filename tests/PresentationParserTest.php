<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Tests;

use Pcw\Iiif\Presentation\Annotation\Agent as CreatorAgent;
use Pcw\Iiif\Presentation\Annotation\Body\TextualBody;
use Pcw\Iiif\Presentation\Annotation\Motivation;
use Pcw\Iiif\Presentation\Annotation\Selector\FragmentSelector;
use Pcw\Iiif\Presentation\Annotation\Selector\ImageApiSelector;
use Pcw\Iiif\Presentation\Annotation\Selector\PointSelector;
use Pcw\Iiif\Presentation\Annotation\Selector\SvgSelector;
use Pcw\Iiif\Presentation\Annotation\Selector\TextQuoteSelector;
use Pcw\Iiif\Presentation\Annotation\Software;
use Pcw\Iiif\Presentation\Annotation\Target\SpecificResource;
use Pcw\Iiif\Presentation\Exception\InvalidResourceException;
use Pcw\Iiif\Presentation\Model\Agent;
use Pcw\Iiif\Presentation\Model\Annotation;
use Pcw\Iiif\Presentation\Model\AnnotationPage;
use Pcw\Iiif\Presentation\Model\Canvas;
use Pcw\Iiif\Presentation\Model\Collection;
use Pcw\Iiif\Presentation\Model\Content\Choice;
use Pcw\Iiif\Presentation\Model\Content\Image;
use Pcw\Iiif\Presentation\Model\Content\Sound;
use Pcw\Iiif\Presentation\Model\Content\Text;
use Pcw\Iiif\Presentation\Model\Content\Video;
use Pcw\Iiif\Presentation\Model\Manifest;
use Pcw\Iiif\Presentation\Model\ManifestReference;
use Pcw\Iiif\Presentation\Model\Service\GenericService;
use Pcw\Iiif\Presentation\Model\Service\ImageService2;
use Pcw\Iiif\Presentation\Model\Service\ImageService3;
use Pcw\Iiif\Presentation\Parser\PresentationParser;
use Pcw\Iiif\Presentation\Serializer\SerializationOptions;
use Pcw\Iiif\Presentation\Serializer\V3\Serializer;
use Pcw\Iiif\Presentation\Value\Behavior;
use Pcw\Iiif\Presentation\Value\MetadataEntry;
use Pcw\Iiif\Presentation\Value\NavDate;
use Pcw\Iiif\Presentation\Value\NavPlace;
use Pcw\Iiif\Presentation\Value\RequiredStatement;
use Pcw\Iiif\Presentation\Value\Rights;
use Pcw\Iiif\Presentation\Value\TimeMode;
use Pcw\Iiif\Presentation\Value\ViewingDirection;
use PHPUnit\Framework\TestCase;

final class PresentationParserTest extends TestCase
{
    public function testRichManifestRoundTripsCleanly(): void
    {
        $image = Image::create('https://example.org/img/1/full/max/0/default.jpg', 'image/jpeg', 4000, 3000)
            ->addService(
                ImageService3::create('https://example.org/img/1', 'level2')
                    ->setDimensions(4000, 3000)
                    ->addSize(400, 300)
                    ->addTile(512, [1, 2, 4])
                    ->addExtraFormat('webp'),
            );

        $canvas1 = Canvas::forContent('https://example.org/manifest/1/canvas/1', $image)
            ->setLabel(['en' => 'Page 1', 'cy' => 'Tudalen 1'])
            ->addBehavior(Behavior::NonPaged)
            ->setNavDate(NavDate::fromDate(1912, 6, 15))
            ->setNavPlace(NavPlace::point(52.4153, -4.0829, ['en' => 'Aberystwyth']));

        $comment = Annotation::create('https://example.org/manifest/1/ann/1', Motivation::Commenting)
            ->setBody(
                TextualBody::create('Harbour wall', 'en', 'text/plain')
                    ->setPurpose(Motivation::Commenting)
                    ->setGenerator(Software::create('Lychee', 'https://mango-iiif.org/lychee')),
            )
            ->setTarget(
                SpecificResource::forCanvas($canvas1, 'https://example.org/manifest/1')
                    ->addSelector(FragmentSelector::xywh(10, 20, 300, 200))
                    ->addSelector(SvgSelector::create('<svg><rect x="10" y="20" width="300" height="200"/></svg>')),
            )
            ->setCreator(CreatorAgent::person('https://example.org/users/7', 'Aled'))
            ->setCreated(new \DateTimeImmutable('2026-06-01T10:00:00Z'))
            ->setModified(new \DateTimeImmutable('2026-06-02T12:30:00Z'))
            ->setStatus('Draft');

        $canvas1->addAnnotationPage(
            AnnotationPage::create('https://example.org/manifest/1/canvas/1/page/comments')
                ->embedded()
                ->addItem($comment),
        );

        $canvas1->addAnnotationPage(
            AnnotationPage::create('https://example.org/manifest/1/canvas/1/page/external')
                ->referenced(),
        );

        $audio = Sound::create('https://example.org/audio/1.mp3', 'audio/mpeg', 180.5);
        $poster = Image::create('https://example.org/img/cover.jpg', 'image/jpeg', 800, 600);
        $canvas2 = Canvas::forContent('https://example.org/manifest/1/canvas/2', $audio)
            ->setLabel(['en' => 'Oral history'])
            ->setPlaceholderImage($poster, ['en' => 'Cover'])
            ->setAccompanyingImage($poster, ['en' => 'Companion'])
            ->addTranscript([
                Text::create('https://example.org/vtt/1-en.vtt', 'text/vtt')->addLanguage('en')->setLabel(['en' => 'English']),
                Text::create('https://example.org/vtt/1-cy.vtt', 'text/vtt')->addLanguage('cy')->setLabel(['cy' => 'Cymraeg']),
            ]);

        $provider = Agent::create('https://example.org/org/pcw', ['en' => 'People\'s Collection Wales'])
            ->addHomepage('https://www.peoplescollection.wales/', ['en' => 'Homepage'], 'en')
            ->addLogo(Image::create('https://example.org/logo.png', 'image/png', 200, 60));

        $manifest = Manifest::create('https://example.org/manifest/1', ['en' => 'Harbour Archive', 'cy' => 'Archif yr Harbwr'])
            ->setSummary(['en' => 'Photos and recording'])
            ->addMetadata(MetadataEntry::create(['en' => 'Date'], ['none' => '1912']))
            ->setRequiredStatement(RequiredStatement::create(['en' => 'Attribution'], ['en' => 'PCW']))
            ->setRights(Rights::uri('http://creativecommons.org/licenses/by/4.0/'))
            ->addProvider($provider)
            ->setViewingDirection(ViewingDirection::LeftToRight)
            ->addBehavior(Behavior::Paged)
            ->setNavDate(NavDate::fromDate(1912))
            ->setNavPlace(NavPlace::point(52.4153, -4.0829, ['en' => 'Aberystwyth']))
            ->setStart(SpecificResource::forCanvas($canvas2)->setSelector(PointSelector::t(12.5)))
            ->setSearchService('https://example.org/manifest/1/search', 'https://example.org/manifest/1/autocomplete')
            ->addTopLevelService(GenericService::create('https://example.org/auth', 'AuthAccessService2', 'active'))
            ->addHomepage('https://example.org/item/1', ['en' => 'View item'], 'en')
            ->addSeeAlso('https://example.org/item/1.xml', 'application/xml', 'https://example.org/profile', ['en' => 'METS'])
            ->addRendering('https://example.org/item/1.pdf', ['en' => 'Download PDF'], 'application/pdf')
            ->addItem($canvas1)
            ->addItem($canvas2)
            ->setExtra('customExtension', ['version' => 2]);

        $toc = $manifest->addTableOfContents(['en' => 'Contents'])
            ->setViewingDirection(ViewingDirection::LeftToRight)
            ->setNavDate(NavDate::fromDate(1912))
            ->setStart($canvas1)
            ->setSupplementary('https://example.org/manifest/1/supp/toc');
        $toc->addChapter(['en' => 'Photo'], $canvas1);
        $toc->addChapter(['en' => 'Interview opening'], $canvas2, 0.0, 45.0);

        $serializer = new Serializer();
        $parser = new PresentationParser();

        $originalJson = $serializer->serialize($manifest, new SerializationOptions(strict: true));
        $parsed = $parser->parseManifest($originalJson, strict: true);

        self::assertSame($manifest->getId(), $parsed->getId());
        self::assertSame('Harbour Archive', $parsed->getLabel()?->first('en'));
        self::assertSame('Archif yr Harbwr', $parsed->getLabel()?->first('cy'));
        self::assertCount(2, $parsed->getItems());
        self::assertSame(['version' => 2], $parsed->getExtra()['customExtension']);
        self::assertSame('https://example.org/manifest/1/supp/toc', $parsed->getStructures()[0]->getSupplementary()?->getId());
        self::assertSame(ViewingDirection::LeftToRight, $parsed->getStructures()[0]->getViewingDirection());
        self::assertSame('https://example.org/manifest/1/canvas/1', $parsed->getStructures()[0]->getStart());

        // Serialising the parsed model produces identical IIIF JSON-LD.
        $roundTripped = $serializer->normalize($parsed, new SerializationOptions(strict: true));
        self::assertSame($serializer->normalize($manifest, new SerializationOptions(strict: true)), $roundTripped);
    }

    public function testCollectionAndAllSelectorTypesRoundTrip(): void
    {
        $collection = Collection::create('https://example.org/collection/1', ['en' => 'Exhibitions'])
            ->addBehavior(Behavior::MultiPart)
            ->setViewingDirection(ViewingDirection::LeftToRight)
            ->addItem(
                ManifestReference::create('https://example.org/manifest/1', ['en' => 'First'])
                    ->addThumbnail(Image::create('https://example.org/t1.jpg', 'image/jpeg', 200, 150))
                    ->setNavDate(NavDate::fromDate(1950)),
            )
            ->addItem(ManifestReference::create('https://example.org/collection/2', ['en' => 'Subcollection'], 'Collection'));

        $serializer = new Serializer();
        $parser = new PresentationParser();

        $json = $serializer->serialize($collection, new SerializationOptions(strict: true));
        $parsed = $parser->parse($json, strict: true);
        self::assertInstanceOf(Collection::class, $parsed);
        self::assertSame($serializer->normalize($collection), $serializer->normalize($parsed));

        // ImageService2 + Choice + ImageApiSelector + TextQuoteSelector + timeMode + inline stylesheet
        $video = Video::create('https://example.org/v.mp4', 'video/mp4', 1920, 1080, 60.0);
        $altImg = Image::create('https://example.org/i.jpg', 'image/jpeg', 1920, 1080)
            ->addService(ImageService2::create('https://example.org/iiif2/i', 'level1'));
        $ann = Annotation::create('https://example.org/ann/selectors', Motivation::Painting)
            ->setTimeMode(TimeMode::Scale)
            ->setInlineStylesheet('.highlight { color: red; }')
            ->setBody(Choice::create()->addItem($video)->addItem($altImg))
            ->setTarget(
                SpecificResource::create('https://example.org/canvas/1')
                    ->setStyleClass('highlight')
                    ->addSelector(ImageApiSelector::create(region: '10,20,100,100', rotation: '90'))
                    ->addSelector(TextQuoteSelector::create('harbour', 'the ', ' wall')),
            );

        $parsedAnn = $parser->parseAnnotation($serializer->serialize($ann));
        self::assertSame($serializer->normalize($ann), $serializer->normalize($parsedAnn));
    }

    public function testParserRejectsInvalidJsonAndStrictViolations(): void
    {
        $parser = new PresentationParser();

        try {
            $parser->parseManifest('{not-json');
            self::fail('Expected InvalidResourceException');
        } catch (InvalidResourceException $e) {
            self::assertSame('parse-json', $e->violations()[0]->rule);
        }

        try {
            $parser->parseManifest(['id' => 'https://example.org/c/1', 'type' => 'Collection']);
            self::fail('Expected InvalidResourceException');
        } catch (InvalidResourceException $e) {
            self::assertSame('type', $e->violations()[0]->path);
        }

        // Strict mode catches IIIF validation errors (missing label & canvases).
        try {
            $parser->parseManifest(['id' => 'https://example.org/m/1', 'type' => 'Manifest'], strict: true);
            self::fail('Expected InvalidResourceException');
        } catch (InvalidResourceException $e) {
            $rules = array_map(static fn ($v): string => $v->rule, $e->violations());
            self::assertContains('manifest-label', $rules);
            self::assertContains('manifest-items', $rules);
        }
    }
}
