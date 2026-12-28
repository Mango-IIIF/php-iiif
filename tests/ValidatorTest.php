<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Tests;

use Pcw\Iiif\Presentation\Annotation\Body\TextualBody;
use Pcw\Iiif\Presentation\Annotation\Motivation;
use Pcw\Iiif\Presentation\Annotation\Target\SpecificResource;
use Pcw\Iiif\Presentation\Model\Agent;
use Pcw\Iiif\Presentation\Model\Annotation;
use Pcw\Iiif\Presentation\Model\AnnotationPage;
use Pcw\Iiif\Presentation\Model\Canvas;
use Pcw\Iiif\Presentation\Model\Content\Image;
use Pcw\Iiif\Presentation\Model\Content\Sound;
use Pcw\Iiif\Presentation\Model\Content\UnsizedImage;
use Pcw\Iiif\Presentation\Model\Manifest;
use Pcw\Iiif\Presentation\Model\Range;
use Pcw\Iiif\Presentation\Model\Service\ImageService3;
use Pcw\Iiif\Presentation\Validation\Validator;
use Pcw\Iiif\Presentation\Validation\Violation;
use Pcw\Iiif\Presentation\Value\Behavior;
use PHPUnit\Framework\TestCase;

final class ValidatorTest extends TestCase
{
    public function testPaintingAndNonPaintingMotivationRules(): void
    {
        $canvas = Canvas::create('https://example.org/c/1', 1000, 800);
        // Wrong: commenting inside Canvas.items
        $canvas->addPaintingAnnotation(
            Annotation::create('https://example.org/a/1', Motivation::Commenting)
                ->setBody(TextualBody::create('Not painting'))
                ->setTarget($canvas),
        );
        // Wrong: painting inside Canvas.annotations
        $canvas->addAnnotationPage(
            AnnotationPage::create('https://example.org/p/1')->addItem(
                Annotation::create('https://example.org/a/2', Motivation::Painting)
                    ->setBody(Image::create('https://example.org/img.jpg', 'image/jpeg', 1000, 800))
                    ->setTarget($canvas),
            ),
        );

        $rules = $this->errorRules((new Validator())->validate($canvas));
        self::assertContains('painting-motivation', $rules);
        self::assertContains('non-painting-motivation', $rules);
    }

    public function testBehaviorApplicabilityAndDisjointRules(): void
    {
        $canvas = Canvas::forContent(
            'https://example.org/c/1',
            Image::create('https://example.org/i.jpg', 'image/jpeg', 1000, 800),
        )
            ->addBehavior(Behavior::Paged) // invalid on Canvas
            ->addBehavior(Behavior::FacingPages)
            ->addBehavior(Behavior::NonPaged); // mutually exclusive with facing-pages

        $manifest = Manifest::create('https://example.org/m/1', ['en' => 'Book'])
            ->addBehavior(Behavior::Paged)
            ->addBehavior(Behavior::Continuous) // mutually exclusive with paged
            ->addBehavior(Behavior::ThumbnailNav) // invalid on Manifest (Range only)
            ->addItem($canvas);

        $violations = (new Validator())->validate($manifest);
        $rules = $this->errorRules($violations);

        self::assertContains('behavior-target', $rules);
        self::assertContains('behavior-disjoint', $rules);
        self::assertCount(4, array_filter($violations, static fn (Violation $v): bool => in_array($v->rule, ['behavior-target', 'behavior-disjoint'], true)));
    }

    public function testDuplicateCanvasAndRangeIdsAreDetected(): void
    {
        $img = Image::create('https://example.org/i.jpg', 'image/jpeg', 800, 600);
        $c1 = Canvas::forContent('https://example.org/c/dup', $img);
        $c2 = Canvas::forContent('https://example.org/c/dup', $img);

        $r1 = Range::create('https://example.org/r/dup', ['en' => 'Top'])->addCanvas($c1);
        $r2 = Range::create('https://example.org/r/dup', ['en' => 'Child'])->addCanvas($c1);
        $r1->addItem($r2);

        $manifest = Manifest::create('https://example.org/m/1', ['en' => 'Test'])
            ->addItem($c1)
            ->addItem($c2)
            ->addStructure($r1);

        $rules = $this->errorRules((new Validator())->validate($manifest));
        self::assertContains('duplicate-canvas-id', $rules);
        self::assertContains('duplicate-range-id', $rules);
    }

    public function testSpecificResourcePaintedContentIsChecked(): void
    {
        // Audio-only canvas painted with a cropped Image SpecificResource (missing width/height on canvas).
        $canvas = Canvas::forContent(
            'https://example.org/c/audio',
            Sound::create('https://example.org/s.mp3', 'audio/mpeg', 60.0),
        )->paint(
            SpecificResource::create(UnsizedImage::create('https://example.org/i.jpg', 'image/jpeg')),
        );

        $rules = $this->errorRules((new Validator())->validate($canvas));
        self::assertContains('painted-image-size', $rules);
    }

    public function testProviderServiceAndStrictUriValidation(): void
    {
        $img = Image::create('https://example.org/i.jpg', 'image/jpeg', 800, 600)
            ->addService(ImageService3::create('not-a-uri'));
        $canvas = Canvas::forContent('https://example.org/c/1', $img);

        $manifest = Manifest::create('https://example.org/m/<script>', ['en' => 'Bad URI'])
            ->addProvider(Agent::create('ftp://bad.example.org/org', ['en' => 'Org']))
            ->addItem($canvas);

        $rules = $this->errorRules((new Validator())->validate($manifest));
        self::assertContains('id-uri', $rules);
        self::assertContains('provider-uri', $rules);
        self::assertContains('service-uri', $rules);
    }

    public function testValidatorIsReentrantAcrossCalls(): void
    {
        $validator = new Validator();
        $invalid = Manifest::create('not-a-uri');
        $valid = Manifest::create('https://example.org/m/1', ['en' => 'Valid'])
            ->addItem(Canvas::forContent('https://example.org/c/1', Image::create('https://example.org/i.jpg', 'image/jpeg', 100, 100)));

        self::assertFalse($validator->isValid($invalid));
        self::assertTrue($validator->isValid($valid));
        self::assertSame([], $validator->validate($valid));
    }

    /**
     * @param list<Violation> $violations
     *
     * @return list<string>
     */
    private function errorRules(array $violations): array
    {
        return array_values(array_map(
            static fn (Violation $v): string => $v->rule,
            array_filter($violations, static fn (Violation $v): bool => $v->isError()),
        ));
    }
}
