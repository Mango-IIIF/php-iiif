<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Tests;

use Pcw\Iiif\Presentation\Annotation\Body\TextualBody;
use Pcw\Iiif\Presentation\Exception\IncompleteResourceException;
use Pcw\Iiif\Presentation\Exception\InvalidArgumentException;
use Pcw\Iiif\Presentation\Model\Canvas;
use Pcw\Iiif\Presentation\Model\CanvasSegment;
use Pcw\Iiif\Presentation\Model\Content\Choice;
use Pcw\Iiif\Presentation\Model\Content\Dataset;
use Pcw\Iiif\Presentation\Model\Content\Image;
use Pcw\Iiif\Presentation\Model\Content\Model3d;
use Pcw\Iiif\Presentation\Model\Content\Sound;
use Pcw\Iiif\Presentation\Model\Content\UnsizedImage;
use Pcw\Iiif\Presentation\Model\Content\UnsizedVideo;
use Pcw\Iiif\Presentation\Model\Content\Video;
use Pcw\Iiif\Presentation\Model\Service\AutoCompleteService2;
use Pcw\Iiif\Presentation\Model\Service\GenericService;
use Pcw\Iiif\Presentation\Model\Service\ImageService2;
use Pcw\Iiif\Presentation\Model\Service\ImageService3;
use Pcw\Iiif\Presentation\Model\Service\SearchService2;
use Pcw\Iiif\Presentation\Serializer\V3\Serializer;
use PHPUnit\Framework\TestCase;

final class ServiceAndContentModelsTest extends TestCase
{
    public function testImageServicesAndOtherServices(): void
    {
        $img3 = ImageService3::create('https://example.org/iiif/img1/', 'level2')
            ->setDimensions(4000, 3000)
            ->addSize(400, 300)
            ->addTile(512, [1, 2, 4], 512)
            ->setMaxWidth(2000)
            ->setMaxHeight(2000)
            ->setMaxArea(4000000)
            ->addExtraFeature('rotationArbitrary')
            ->addExtraFeature('rotationArbitrary')
            ->addExtraFormat('webp')
            ->addExtraFormat('webp')
            ->addExtraQuality('gray')
            ->addExtraQuality('gray')
            ->setProtocol('http://iiif.io/api/image');

        self::assertSame('https://example.org/iiif/img1', $img3->getId());
        self::assertSame('ImageService3', $img3->getType());
        self::assertSame('level2', $img3->getProfile());
        self::assertSame(4000, $img3->getWidth());
        self::assertSame(3000, $img3->getHeight());
        self::assertCount(1, $img3->getSizes());
        self::assertCount(1, $img3->getTiles());
        self::assertSame(2000, $img3->getMaxWidth());
        self::assertSame(2000, $img3->getMaxHeight());
        self::assertSame(4000000, $img3->getMaxArea());
        self::assertSame(['rotationArbitrary'], $img3->getExtraFeatures());
        self::assertSame(['webp'], $img3->getExtraFormats());
        self::assertSame(['gray'], $img3->getExtraQualities());
        self::assertSame('http://iiif.io/api/image', $img3->getProtocol());

        $img2 = ImageService2::create('https://example.org/iiif2/img1', 'level1');
        self::assertSame('ImageService2', $img2->getType());
        self::assertSame('http://iiif.io/api/image/2/level1.json', $img2->getProfileUri());

        $ac = AutoCompleteService2::create('https://example.org/autocomplete');
        self::assertSame('AutoCompleteService2', $ac->getType());

        $search = SearchService2::create('https://example.org/search')->addService($ac);
        self::assertSame('SearchService2', $search->getType());
        self::assertCount(1, $search->getServices());

        $generic = GenericService::create('https://example.org/custom', 'CustomService', 'https://example.org/profile')
            ->setExtra('customProp', 'value');
        self::assertSame('CustomService', $generic->getType());
        self::assertSame('https://example.org/profile', $generic->getProfile());
        self::assertSame(['customProp' => 'value'], $generic->getExtra());
    }

    public function testImageServiceRejectsInvalidProfile(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ImageService3::create('https://example.org/iiif/img1', 'level99');
    }

    public function testContentResourcesAndChoice(): void
    {
        $dataset = Dataset::create('https://example.org/data.json', 'application/json');
        self::assertSame('Dataset', $dataset->getType());

        $model = Model3d::create('https://example.org/vase.glb', 'model/gltf-binary');
        self::assertSame('Model', $model->getType());

        $sound = Sound::create('https://example.org/audio.mp3', 'audio/mpeg', 42.5)->setDuration(50.0);
        self::assertSame('Sound', $sound->getType());
        self::assertSame(50.0, $sound->getDuration());

        $soundFromNullable = Sound::fromNullable('https://example.org/audio.mp3', 'audio/mpeg', 12.0);
        self::assertSame(12.0, $soundFromNullable->getDuration());

        $video = Video::create('https://example.org/video.mp4', 'video/mp4', 1920, 1080, 120.0)
            ->setDimensions(1280, 720)
            ->setDuration(90.5);
        self::assertSame('Video', $video->getType());
        self::assertSame(1280, $video->getWidth());
        self::assertSame(720, $video->getHeight());
        self::assertSame(90.5, $video->getDuration());

        $unsizedVideo = Video::withoutDimensions('https://example.org/video.mp4', 'video/mp4', 30.0)->setDuration(35.0);
        self::assertInstanceOf(UnsizedVideo::class, $unsizedVideo);
        self::assertSame('Video', $unsizedVideo->getType());
        self::assertSame(35.0, $unsizedVideo->getDuration());

        $unsizedImage = Image::withoutDimensions('https://example.org/thumb.jpg');
        self::assertInstanceOf(UnsizedImage::class, $unsizedImage);
        self::assertSame('Image', $unsizedImage->getType());

        $choice = Choice::create()
            ->addItem(Image::create('https://example.org/natural.jpg', 'image/jpeg', 1000, 800))
            ->addItem(TextualBody::create('Alt text'));
        self::assertSame('Choice', $choice->getType());
        self::assertCount(2, $choice->getItems());

        // Serializes cleanly inside a Canvas
        $canvas = Canvas::create('https://example.org/canvas/1')->setDimensions(1000, 800)->paint($choice);
        $data = (new Serializer())->normalize($canvas);
        self::assertSame('Choice', $data['items'][0]['items'][0]['body']['type']);
    }

    public function testSoundFromNullableThrowsIncompleteResourceException(): void
    {
        $this->expectException(IncompleteResourceException::class);
        Sound::fromNullable('https://example.org/audio.mp3', null, null);
    }

    public function testVideoFromNullableThrowsIncompleteResourceException(): void
    {
        $this->expectException(IncompleteResourceException::class);
        Video::fromNullable('https://example.org/video.mp4', 'video/mp4', 1920, null, null);
    }

    public function testCanvasSegmentWholeStartAndRange(): void
    {
        $canvas = Canvas::create('https://example.org/canvas/1')->setDuration(100.0);

        self::assertSame('https://example.org/canvas/1', CanvasSegment::create($canvas)->getId());
        self::assertSame('https://example.org/canvas/1#t=10', CanvasSegment::create($canvas, 10.0)->getId());
        self::assertSame('https://example.org/canvas/1#t=0,30.5', CanvasSegment::create('https://example.org/canvas/1', 0.0, 30.5)->getId());
        self::assertSame('https://example.org/canvas/1#t=0,15', CanvasSegment::create('https://example.org/canvas/1', null, 15.0)->getId());
    }

    public function testCanvasSegmentRejectsNegativeStart(): void
    {
        $this->expectException(InvalidArgumentException::class);
        CanvasSegment::create('https://example.org/canvas/1', -1.0);
    }

    public function testCanvasSegmentRejectsEndBeforeOrEqualToStart(): void
    {
        $this->expectException(InvalidArgumentException::class);
        CanvasSegment::create('https://example.org/canvas/1', 10.0, 10.0);
    }
}
