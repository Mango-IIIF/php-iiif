# Using pcw/iiif-presentation

> **Status.** The library builds, parses, validates, and serialises IIIF Presentation API 3.0 manifests, collections, annotations, and Content Search 2.0 responses with zero framework or CMS coupling. For framework/CMS integration patterns (Laravel, Symfony, Drupal), see [INTEGRATION.md](INTEGRATION.md).

`pcw/iiif-presentation` builds and parses valid IIIF Presentation API 3.0 JSON (with annotations and Content Search responses) in PHP. It has no framework dependency: you build typed PHP models directly from your own data (or parse existing IIIF JSON) and serialise them to spec-compliant JSON-LD.

The examples here use a made-up collection at `https://example.org`.

## Contents

1. [Installation](#1-installation)
2. [Core ideas](#2-core-ideas)
3. [Language maps](#3-language-maps)
4. [Building manifests by hand](#4-building-manifests-by-hand)
5. [Integrating with your CMS or framework](#5-integrating-with-your-cms-or-framework)
6. [Collections](#6-collections)
7. [Annotations](#7-annotations)
8. [Formatting annotation search results](#8-formatting-annotation-search-results)
9. [Validation and errors](#9-validation-and-errors)
10. [Parsing and round-tripping IIIF 3.0 JSON](#10-parsing-and-round-tripping-iiif-30-json)
11. [Accepting untrusted collection and structures JSON](#accepting-untrusted-collection-and-structures-json)

---

## 1. Installation

```bash
composer require pcw/iiif-presentation
```

Requires PHP 8.5+ and the `json`, `dom` and `mbstring` extensions. There are no other runtime dependencies.

---

## 2. Core ideas

| Concept | What it means for you |
|---|---|
| **Model** (`Model\…`) | Mutable objects such as `Manifest`, `Canvas`, `Collection`, `Annotation` and `AnnotationPage`. You build a tree of them. |
| **Values** (`Value\…`) | Small validated objects such as `LanguageMap`, `MetadataEntry`, `RequiredStatement`, `Rights`, `NavDate` and `NavPlace`. |
| **Serializer** (`Serializer\V3\Serializer`) | Turns any resource into JSON. Whatever you pass in becomes the top-level resource and gets `@context`. |
| **Parser** (`Parser\PresentationParser`) | Deserialises full IIIF Presentation 3.0 JSON-LD into the typed model hierarchy. |
| **Untrusted input** (`Input\PresentationInput`) | Strictly validates untrusted `Collection`, `Range`, and `structures` JSON with plain-text sanitisation. |
| **Search** (`Search\SearchResponse`) | Formats IIIF Content Search 2.0 responses with `TextQuoteSelector` match hits and paging. |

The basic flow is always: **build or map → (validate) → serialise**.

```php
use Pcw\Iiif\Presentation\Serializer\V3\Serializer;
use Pcw\Iiif\Presentation\Serializer\SerializationOptions;

$serializer = new Serializer();
$json = $serializer->serialize($resource, new SerializationOptions(pretty: true));   // $resource: a Manifest, Collection, Canvas, …
```

Each example below lists every class it uses. Values that come from your own data (e.g. `$images`) or from an earlier example are noted in a comment.

### 2.1 IDs and URIs

IIIF doesn't require any particular URI pattern. IDs must be unique, permanent HTTP(S) URIs, and some of them must return JSON. The library uses the patterns below for the IDs it generates itself (painting pages and annotations, supplementing pages, table-of-contents ranges), and they work well for your own:

| Resource | Default template | Must return JSON? |
|---|---|---|
| Manifest | `{base}/manifest/{item}` | **Yes** |
| Canvas | `{base}/manifest/{item}/canvas/{key}` | Recommended |
| Painting page / annotation | `{canvas}/page/painting`, `{canvas}/annotation/painting` | No (always embedded) |
| Annotation | `{base}/manifest/{item}/annotation/{key}` | Recommended |
| AnnotationPage | `{base}/manifest/{item}/page/{name}` | **Yes**, when referenced rather than embedded |
| AnnotationCollection | `{base}/manifest/{item}/annotations` | **Yes** |
| Content Search | `{base}/manifest/{item}/search`, `…/autocomplete` | **Yes** |
| Range | `{base}/manifest/{item}/range/{name}` | No |
| Collection | `{base}/collection/{item}` | **Yes** |

Build these URIs using your framework's router or a small helper class in your application (see [INTEGRATION.md](INTEGRATION.md)). The examples below write IDs directly as strings (e.g. `"$manifestId/canvas/101"`).

Rules worth following:
- **Use stable keys, never positions.** Annotations point at canvas IDs, so `…/canvas/3` (the third image) breaks as soon as images are reordered. Use a file or media ID instead.
- **No API version in the path.** The same canvas URI should identify the same canvas in v3 and v4, or annotations break when you upgrade. Serve both versions from one URL instead (e.g. by `Accept` header profile).
- **One host, whatever the language.** Language is carried by language maps, not by the URL.
- **Never change a published ID.** Other people's annotations may point at it.

---

## 3. Language maps

Every human-readable string in IIIF v3 is a **language map**.

```php
use Pcw\Iiif\Presentation\Value\LanguageMap;

$label = LanguageMap::from(['en' => 'Harbour at dawn', 'cy' => "Yr harbwr gyda'r wawr"]);
// {"en": ["Harbour at dawn"], "cy": ["Yr harbwr gyda'r wawr"]}

// Language-neutral values such as names, references and dates:
$creator = LanguageMap::none('Smith, Jane');
// {"none": ["Smith, Jane"]}

// Missing or empty values are dropped:
LanguageMap::from(['en' => 'Title', 'cy' => null]);
// {"en": ["Title"]}

// Several values for one language:
LanguageMap::from(['en' => ['Harbour', 'Boats']]);
```

HTML is allowed in `summary`, in metadata values and in `requiredStatement`, but only the IIIF-permitted tags (`a b br i img p small span sub sup`). The library writes HTML exactly as you give it, so clean HTML from a CMS before adding it.

Use `HtmlSanitizer` to clean descriptive HTML. The entity mappers use it for fields configured with `html: true`.

```php
use Pcw\Iiif\Presentation\Value\HtmlSanitizer;

$html = new HtmlSanitizer();
$html->sanitize('<div><p>Taken by <b>Jane Smith</b>.</p><script>…</script></div>'); // "<p>Taken by <b>Jane Smith</b>.</p>"
$html->toPlainText('<p>Taken by <b>Jane Smith</b>.</p>');                          // "Taken by Jane Smith."
```

---

## 4. Building manifests by hand

### 4.1 A single image

```php
use Pcw\Iiif\Presentation\Model\{Manifest, Canvas};
use Pcw\Iiif\Presentation\Model\Content\Image;
use Pcw\Iiif\Presentation\Model\Service\ImageService3;
use Pcw\Iiif\Presentation\Value\{LanguageMap, MetadataEntry, RequiredStatement, Rights, NavDate, NavPlace};
use Pcw\Iiif\Presentation\Serializer\V3\Serializer;
use Pcw\Iiif\Presentation\Serializer\SerializationOptions;

$manifestId = 'https://example.org/iiif/manifest/42';

$manifest = Manifest::create($manifestId, LanguageMap::from(['en' => 'Harbour at dawn', 'cy' => "Yr harbwr gyda'r wawr"]))
    ->setSummary(LanguageMap::from(['en' => '<p>Fishing boats leaving the harbour.</p>']))
    ->addMetadata(MetadataEntry::create(LanguageMap::from(['en' => 'Creator', 'cy' => 'Crëwr']), LanguageMap::none('Smith, Jane')))
    ->addMetadata(MetadataEntry::create(LanguageMap::from(['en' => 'Date', 'cy' => 'Dyddiad']), LanguageMap::none('1956-10-04')))
    ->setRights(Rights::uri('http://creativecommons.org/licenses/by/4.0/'))
    // v3 allows exactly ONE requiredStatement
    ->setRequiredStatement(RequiredStatement::create(
        LanguageMap::from(['en' => 'Attribution']),
        LanguageMap::from(['en' => 'Example Museum']),
    ))
    ->setNavDate(NavDate::fromDate(1956, 10, 4))                 // "1956-10-04T00:00:00Z"
    ->setNavPlace(NavPlace::point(lat: 51.48, lon: -3.18, label: ['en' => 'Cardiff Bay']))
    ->addHomepage('https://example.org/objects/42', LanguageMap::from(['en' => 'View on Example Museum']), language: 'en')
    ->addSeeAlso('https://example.org/api/objects/42', format: 'application/json');

$image = Image::create('https://example.org/files/harbour.jpg', format: 'image/jpeg', width: 4000, height: 3000);
// With an IIIF Image API server, add its service to the image:
// $image->addService(ImageService3::create('https://images.example.org/iiif/3/harbour', profile: 'level1'));

// The canvas ID uses the file ID (101), not the image's position.
$canvas = Canvas::create("$manifestId/canvas/101", width: 4000, height: 3000)->paint($image);

$manifest->addItem($canvas)
    ->addThumbnail(Image::create('https://example.org/files/harbour-thumb.jpg', format: 'image/jpeg', width: 200, height: 150));

echo (new Serializer())->serialize($manifest, new SerializationOptions(pretty: true));
```

Abridged: `summary`, `metadata`, `requiredStatement`, `thumbnail`, `homepage` and `seeAlso` are also written.

```json
{
  "@context": [
    "http://iiif.io/api/extension/navplace/context.json",
    "http://iiif.io/api/presentation/3/context.json"
  ],
  "id": "https://example.org/iiif/manifest/42",
  "type": "Manifest",
  "label": { "en": ["Harbour at dawn"], "cy": ["Yr harbwr gyda'r wawr"] },
  "rights": "http://creativecommons.org/licenses/by/4.0/",
  "navDate": "1956-10-04T00:00:00Z",
  "navPlace": {
    "type": "FeatureCollection",
    "features": [{
      "type": "Feature",
      "properties": { "label": { "en": ["Cardiff Bay"] } },
      "geometry": { "type": "Point", "coordinates": [-3.18, 51.48] }
    }]
  },
  "items": [{
    "id": "https://example.org/iiif/manifest/42/canvas/101",
    "type": "Canvas",
    "width": 4000,
    "height": 3000,
    "items": [{
      "id": "https://example.org/iiif/manifest/42/canvas/101/page/painting",
      "type": "AnnotationPage",
      "items": [{
        "id": "https://example.org/iiif/manifest/42/canvas/101/annotation/painting",
        "type": "Annotation",
        "motivation": "painting",
        "body": { "id": "https://example.org/files/harbour.jpg", "type": "Image", "format": "image/jpeg", "width": 4000, "height": 3000 },
        "target": "https://example.org/iiif/manifest/42/canvas/101"
      }]
    }]
  }]
}
```

The navPlace context was added automatically because `navPlace` is used, and the presentation context is always last. Coordinates are written in GeoJSON order, longitude first. To give the FeatureCollection and its features IDs, build it with `NavPlace::create($id)->addFeature(Feature::point(…)->setId($featureId))`. The painting page and annotation IDs are generated from the canvas ID unless you set them yourself.

### 4.2 Building step by step

Chaining is optional. Every setter and `add…` method changes the object **and** returns it, so you can build in separate statements and decide at each step whether to add something:

```php
use Pcw\Iiif\Presentation\Model\{Manifest, Canvas};
use Pcw\Iiif\Presentation\Model\Content\Image;
use Pcw\Iiif\Presentation\Value\{LanguageMap, NavPlace};

// From your data: $itemId, $title, $welshTitle, $description, $lat, $lon, and $images
// (objects with fileId, url, mime, width and height).

// Only the id is needed up front. The label is required, but it's only checked
// when you validate or serialise, so it can be set later.
$manifest = Manifest::create("https://example.org/iiif/manifest/$itemId");

if ($title) {
    $manifest->setLabel(LanguageMap::from(['en' => $title, 'cy' => $welshTitle]));
}

if ($description) {
    $manifest->setSummary(LanguageMap::from(['en' => $description]));   // clean CMS HTML first (see 3)
}

if ($lat !== null && $lon !== null) {
    $manifest->setNavPlace(NavPlace::point(lat: $lat, lon: $lon));
}

foreach ($images as $img) {
    $canvas = Canvas::create($manifest->getId() . "/canvas/{$img->fileId}", width: $img->width, height: $img->height)
        ->paint(Image::create($img->url, format: $img->mime, width: $img->width, height: $img->height));
    $manifest->addItem($canvas);
}
```

**Empty values are ignored**, which often makes the `if` unnecessary:
- `LanguageMap::from()` drops `null` and `''`, and an empty LanguageMap is left out of the output.
- Setters accept `null`, which unsets the property.

The order of calls doesn't matter, because nothing is checked until you validate or serialise.

> **IIIF names:** a "title" is `label` and a "description" is `summary`, so the methods are `setLabel()` and `setSummary()`.

### 4.3 Several images

```php
use Pcw\Iiif\Presentation\Model\{Manifest, Canvas};
use Pcw\Iiif\Presentation\Model\Content\Image;
use Pcw\Iiif\Presentation\Value\{LanguageMap, Behavior};

// From your data: $images (objects with fileId, url, width and height).
$manifestId = 'https://example.org/iiif/manifest/42';
$manifest = Manifest::create($manifestId, ['en' => 'Harbour at dawn']);

foreach ($images as $n => $img) {
    // forContent() copies the content's width/height (and duration) to the canvas and paints it.
    $canvas = Canvas::forContent(
        "$manifestId/canvas/{$img->fileId}",
        Image::create($img->url, format: 'image/jpeg', width: $img->width, height: $img->height),
    )->setLabel(LanguageMap::from(['en' => 'Image ' . ($n + 1)]));

    $manifest->addItem($canvas);
}

$manifest->addBehavior(Behavior::Paged);              // optional: pages of one object (a letter, a booklet)
$manifest->setStart($manifest->getItems()[1] ?? null); // optional: open on the second image
```

### 4.4 Audio, with a cover image

A sound Canvas has a `duration` (in seconds) and no width or height.

Following the IIIF Cookbook, a cover image for audio is an **`accompanyingCanvas`**: an image shown *while the audio plays* ([recipe 0014](https://iiif.io/api/cookbook/recipe/0014-accompanyingcanvas/)). `setAccompanyingImage()` builds that Canvas for you (ID `{canvas}/accompanying`, sized to the image).

```php
use Pcw\Iiif\Presentation\Model\{Manifest, Canvas};
use Pcw\Iiif\Presentation\Model\Content\{Image, Sound};
use Pcw\Iiif\Presentation\Value\LanguageMap;

$manifestId = 'https://example.org/iiif/manifest/43';

$canvas = Canvas::forContent(
    "$manifestId/canvas/201",
    Sound::create('https://example.org/files/interview.mp3', format: 'audio/mpeg', duration: 183.5),
);

$cover = Image::create('https://example.org/files/speaker.jpg', format: 'image/jpeg', width: 1000, height: 1000);
$canvas->setAccompanyingImage($cover, label: LanguageMap::from(['en' => 'Cover image']));
// $canvas->setPlaceholderImage($cover);   // optional: also show it before playback starts

$manifest = Manifest::create($manifestId, ['en' => 'Interview with the harbour master'])
    ->addItem($canvas)
    ->addThumbnail($cover)              // for listings
    ->addRendering('https://example.org/files/interview.txt', LanguageMap::from(['en' => 'Transcript']), format: 'text/plain');
```

The Canvas:

```json
{
  "id": "https://example.org/iiif/manifest/43/canvas/201",
  "type": "Canvas",
  "duration": 183.5,
  "accompanyingCanvas": {
    "id": "https://example.org/iiif/manifest/43/canvas/201/accompanying",
    "type": "Canvas",
    "label": { "en": ["Cover image"] },
    "width": 1000,
    "height": 1000,
    "items": [{
      "id": "https://example.org/iiif/manifest/43/canvas/201/accompanying/page/painting",
      "type": "AnnotationPage",
      "items": [{
        "id": "https://example.org/iiif/manifest/43/canvas/201/accompanying/annotation/painting",
        "type": "Annotation",
        "motivation": "painting",
        "body": { "id": "https://example.org/files/speaker.jpg", "type": "Image", "format": "image/jpeg", "width": 1000, "height": 1000 },
        "target": "https://example.org/iiif/manifest/43/canvas/201/accompanying"
      }]
    }]
  },
  "items": [{
    "id": "https://example.org/iiif/manifest/43/canvas/201/page/painting",
    "type": "AnnotationPage",
    "items": [{
      "id": "https://example.org/iiif/manifest/43/canvas/201/annotation/painting",
      "type": "Annotation",
      "motivation": "painting",
      "body": { "id": "https://example.org/files/interview.mp3", "type": "Sound", "format": "audio/mpeg", "duration": 183.5 },
      "target": "https://example.org/iiif/manifest/43/canvas/201"
    }]
  }]
}
```

### 4.5 Video, with a poster image

Following the IIIF Cookbook, a video poster is a **`placeholderCanvas`**: an image shown *before playback starts* ([recipe 0013](https://iiif.io/api/cookbook/recipe/0013-placeholderCanvas/)). `setPlaceholderImage()` builds it (ID `{canvas}/placeholder`).

```php
use Pcw\Iiif\Presentation\Model\Canvas;
use Pcw\Iiif\Presentation\Model\Content\{Image, Video, Text, Choice};

$manifestId = 'https://example.org/iiif/manifest/44';

// Streaming (HLS) video. Width, height and duration come from your video host or metadata.
$stream = Video::create('https://video.example.org/harbour/master.m3u8',
    format: 'application/vnd.apple.mpegurl', width: 1920, height: 1080, duration: 64.0);

$poster = Image::create('https://video.example.org/harbour/poster.jpg', format: 'image/jpeg', width: 640, height: 360);

$canvas = Canvas::forContent("$manifestId/canvas/301", $stream)
    ->setPlaceholderImage($poster)
    ->addThumbnail($poster);

// Optional: offer alternatives with a Choice, e.g. HLS plus an MP4 fallback.
$canvas = Canvas::create("$manifestId/canvas/301", width: 1920, height: 1080, duration: 64.0)
    ->paint(Choice::create()
        ->addItem($stream)
        ->addItem(Video::create('https://video.example.org/harbour/1080p.mp4', format: 'video/mp4', width: 1920, height: 1080, duration: 64.0)));

// Optional: captions, as a "supplementing" annotation (see 4.8 for several languages).
$canvas->addTranscript(Text::create('https://video.example.org/harbour/en.vtt', format: 'text/vtt')->addLanguage('en'));
```

The first Canvas, with its poster:

```json
{
  "id": "https://example.org/iiif/manifest/44/canvas/301",
  "type": "Canvas",
  "width": 1920,
  "height": 1080,
  "duration": 64.0,
  "thumbnail": [{ "id": "https://video.example.org/harbour/poster.jpg", "type": "Image", "format": "image/jpeg", "width": 640, "height": 360 }],
  "placeholderCanvas": {
    "id": "https://example.org/iiif/manifest/44/canvas/301/placeholder",
    "type": "Canvas",
    "width": 640,
    "height": 360,
    "items": [{
      "id": "https://example.org/iiif/manifest/44/canvas/301/placeholder/page/painting",
      "type": "AnnotationPage",
      "items": [{
        "id": "https://example.org/iiif/manifest/44/canvas/301/placeholder/annotation/painting",
        "type": "Annotation",
        "motivation": "painting",
        "body": { "id": "https://video.example.org/harbour/poster.jpg", "type": "Image", "format": "image/jpeg", "width": 640, "height": 360 },
        "target": "https://example.org/iiif/manifest/44/canvas/301/placeholder"
      }]
    }]
  },
  "items": ["…"]
}
```

| | Audio | Video |
|---|---|---|
| Cover shown **during** playback | `setAccompanyingImage()` (recipe 0014) | — (the video itself is shown) |
| Cover shown **before** playback | `setPlaceholderImage()` (optional) | `setPlaceholderImage()` (recipe 0013) |
| Image for listings | `addThumbnail()` | `addThumbnail()` |

Cover canvases must be plain image canvases. They can't have their own placeholder or accompanying canvas, and the validator checks this. To build them yourself, use `setAccompanyingCanvas()` and `setPlaceholderCanvas()`.

### 4.6 A PDF document

IIIF has no special type for PDFs: a PDF is a `Text` resource with `format: application/pdf`.
- A Manifest must have at least one Canvas, and a Canvas needs dimensions. Use the first page's size, a preview image's size, or an A4 ratio.
- Painting a PDF is valid, but there is no official cookbook recipe for it. So also add the PDF as a `rendering`, which is the widely understood "download this" link.

```php
use Pcw\Iiif\Presentation\Model\{Manifest, Canvas};
use Pcw\Iiif\Presentation\Model\Content\Text;
use Pcw\Iiif\Presentation\Value\LanguageMap;

$manifestId = 'https://example.org/iiif/manifest/45';
$pdfUrl = 'https://example.org/files/parish-records.pdf';

$canvas = Canvas::create("$manifestId/canvas/401", width: 1240, height: 1754)   // A4 at 150 dpi
    ->paint(Text::create($pdfUrl, format: 'application/pdf'));

$manifest = Manifest::create($manifestId, ['en' => 'Parish records'])
    ->addItem($canvas)
    ->addRendering($pdfUrl, LanguageMap::from(['en' => 'Download PDF']), format: 'application/pdf');
```

`addRendering()` adds a download link to *any* manifest, for example a PDF that accompanies a set of images.

### 4.7 Required properties are checked as you write

Content classes **require** the properties they need, using non-nullable parameters. A Video needs a width, height and duration, so you can't create one without them:

```php
use Pcw\Iiif\Presentation\Model\Content\Video;

$url = 'https://video.example.org/a.m3u8';
$mime = 'application/vnd.apple.mpegurl';
$w = 1920;

Video::create($url, format: $mime, width: 1920, height: 1080);
//    ^ IDE / PHPStan: "Missing parameter $duration"
//      Runtime:       ArgumentCountError

Video::create($url, format: $mime, width: $w, height: null, duration: 64.0);
//    ^ PHPStan: "Parameter $height expects int, null given"
//      Runtime: TypeError

Video::create($url, format: $mime, width: 0, height: 1080, duration: 64.0);
//      Runtime: InvalidArgumentException: Video width must be greater than 0, 0 given
```

| Class | Required |
|---|---|
| `Image` | `id`, `format`, `width`, `height` (or `Image::withoutDimensions($id, $format)` for thumbnails, logos and annotation bodies of unknown size; the format may be left out too) |
| `Sound` | `id`, `format`, `duration` |
| `Video` | `id`, `format`, `width`, `height`, `duration` (or `Video::withoutDimensions($id, $format, $duration)` for a Canvas with only a duration) |
| `Text`, `Dataset`, `Model3d` | `id`, `format` |

The interfaces `Spatial` (width/height) and `Temporal` (duration) express this in types. You can use them in your own code:

```php
use Pcw\Iiif\Presentation\Model\Content\{Spatial, Temporal};

function describe(Spatial&Temporal $av): string {
    return sprintf('%dx%d, %.1fs', $av->getWidth(), $av->getHeight(), $av->getDuration());
}
```

**Data that might be incomplete.** When values come from a database and can be `null`, `fromNullable()` takes nullable arguments and throws a single `IncompleteResourceException` listing everything that's missing:

```php
use Pcw\Iiif\Presentation\Exception\IncompleteResourceException;
use Pcw\Iiif\Presentation\Model\Content\Video;

$url = 'https://video.example.org/a.m3u8';
$mime = 'application/vnd.apple.mpegurl';
$row = ['width' => 1920, 'height' => null, 'duration' => null];   // e.g. a database row

try {
    $video = Video::fromNullable($url, format: $mime, width: $row['width'], height: $row['height'], duration: $row['duration']);
} catch (IncompleteResourceException $e) {
    $e->getMessage();   // "Video https://video.example.org/a.m3u8 is missing: height, duration"
    $e->missing();      // ['height', 'duration']
}
```

The mapper handles this for you (see [5.3](#53-map-an-entity)).

### 4.8 Captions and transcripts

There are two kinds of transcript, and IIIF handles them differently:

| You have | Use | Cookbook |
|---|---|---|
| Timed text (WebVTT) that the player shows in sync with playback | `addTranscript()`: a `supplementing` annotation on the Canvas | [0219](https://iiif.io/api/cookbook/recipe/0219-using-caption-file/), [0074](https://iiif.io/api/cookbook/recipe/0074-multiple-language-captions/) |
| A plain-text or PDF transcript to read or download | `addRendering()` on the Canvas | [0017](https://iiif.io/api/cookbook/recipe/0017-transcription-av/) |

Give `addTranscript()` one file per language. A single file becomes the annotation body. Several files become a `Choice`, so the viewer can offer a language menu. Give each file a language and a label in that language; the validator warns about a file with no language.

```php
use Pcw\Iiif\Presentation\Model\Canvas;
use Pcw\Iiif\Presentation\Model\Content\{Video, Text};

$manifestId = 'https://example.org/iiif/manifest/44';
$stream = Video::create('https://video.example.org/harbour/master.m3u8',
    format: 'application/vnd.apple.mpegurl', width: 1920, height: 1080, duration: 64.0);

$canvas = Canvas::forContent("$manifestId/canvas/301", $stream)
    ->addTranscript([
        Text::create('https://video.example.org/harbour/en.vtt', format: 'text/vtt')
            ->addLanguage('en')->setLabel(['en' => 'English']),
        Text::create('https://video.example.org/harbour/cy.vtt', format: 'text/vtt')
            ->addLanguage('cy')->setLabel(['cy' => 'Cymraeg']),
    ])
    // A downloadable transcript, one per language.
    ->addRendering('https://example.org/files/harbour-en.txt', ['en' => 'Transcript'], 'text/plain', language: 'en')
    ->addRendering('https://example.org/files/harbour-cy.txt', ['cy' => 'Trawsgrifiad'], 'text/plain', language: 'cy');
```

```json
"annotations": [{
  "id": "https://example.org/iiif/manifest/44/canvas/301/page/supplementing",
  "type": "AnnotationPage",
  "items": [{
    "id": "https://example.org/iiif/manifest/44/canvas/301/annotation/transcript",
    "type": "Annotation",
    "motivation": "supplementing",
    "body": {
      "type": "Choice",
      "items": [
        { "id": "https://video.example.org/harbour/en.vtt", "type": "Text", "format": "text/vtt", "label": { "en": ["English"] }, "language": "en" },
        { "id": "https://video.example.org/harbour/cy.vtt", "type": "Text", "format": "text/vtt", "label": { "cy": ["Cymraeg"] }, "language": "cy" }
      ]
    },
    "target": "https://example.org/iiif/manifest/44/canvas/301"
  }]
}]
```

The page goes in the Canvas's `annotations`. Nothing serves it at its own URL, so it is always embedded, whatever `embedAnnotations` says (see [7.3](#73-attaching-annotations-embedded-or-referenced)). If you pass your own `pageId:` and serve the page there, it follows `embedAnnotations` instead. For full control, build the `Annotation` yourself and add it with `addSupplement()`.

### 4.9 Chapters for audio and video

A table of contents is a tree of `Range`s in the Manifest's `structures` ([recipe 0026](https://iiif.io/api/cookbook/recipe/0026-toc-opera/)). `addTableOfContents()` starts one and returns its top Range. `addChapter()` adds a chapter and **returns the new chapter**, so you can add chapters inside it. Give a chapter a Canvas and a start and end time in seconds to point it at that part of the recording. Leave the end out to run to the end of the recording, or leave the Canvas out for a chapter that only groups other chapters.

Ranges are numbered in the order you add them: the table of contents is `{manifest}/range/1`, and each chapter takes the next number. Pass a base as the second argument to number them somewhere else.

```php
use Pcw\Iiif\Presentation\Model\{Manifest, Canvas};
use Pcw\Iiif\Presentation\Model\Content\Video;

$manifestId = 'https://example.org/iiif/manifest/46';
$canvas = Canvas::forContent("$manifestId/canvas/501",
    Video::create('https://example.org/files/elixir.mp4', format: 'video/mp4', width: 640, height: 360, duration: 7278.0));

$manifest = Manifest::create($manifestId, ['en' => 'The Elixir of Love'])->addItem($canvas);

$toc  = $manifest->addTableOfContents(['en' => 'The Elixir of Love']);   // …/range/1
$act1 = $toc->addChapter(['en' => 'Act One']);                           // …/range/2
$act1->addChapter(['en' => 'Prelude and opening chorus'], $canvas, 0, 302.05);   // …/range/3
$act1->addChapter(['en' => 'Remainder of Act One'], $canvas, 302.05, 3971.24);   // …/range/4
$toc->addChapter(['en' => 'Act Two'], $canvas, 3971.24);                 // …/range/5
```

```json
"structures": [{
  "id": "https://example.org/iiif/manifest/46/range/1",
  "type": "Range",
  "label": { "en": ["The Elixir of Love"] },
  "items": [
    {
      "id": "https://example.org/iiif/manifest/46/range/2",
      "type": "Range",
      "label": { "en": ["Act One"] },
      "items": [
        { "id": "…/range/3", "type": "Range", "label": { "en": ["Prelude and opening chorus"] }, "items": [{ "id": "…/canvas/501#t=0,302.05", "type": "Canvas" }] },
        { "id": "…/range/4", "type": "Range", "label": { "en": ["Remainder of Act One"] }, "items": [{ "id": "…/canvas/501#t=302.05,3971.24", "type": "Canvas" }] }
      ]
    },
    { "id": "…/range/5", "type": "Range", "label": { "en": ["Act Two"] }, "items": [{ "id": "…/canvas/501#t=3971.24", "type": "Canvas" }] }
  ]
}]
```

Because the numbers follow the order you add chapters, adding a chapter in the middle renumbers the ones after it. That's fine for a table of contents. If something else refers to a Range by ID, build it with `Range::create()` and your own ID, and add it with `addItem()`. The validator rejects references to canvases absent from the owning Manifest and warns about time segments past the end of a recording.

---

## 5. Integrating with your CMS or framework

`pcw/iiif-presentation` deliberately avoids CMS- or ORM-specific field mappers. Instead, write a small adapter in your own application that reads your database records or CMS entities and builds `Manifest`, `Collection`, `Canvas`, and `Annotation` objects using the fluent APIs shown in sections 4, 6, and 7.

Use `Pcw\Iiif\Presentation\Value\HtmlSanitizer` to clean CMS-authored HTML fields against the IIIF Presentation 3.0 HTML allowlist:

```php
use Pcw\Iiif\Presentation\Value\HtmlSanitizer;
use Pcw\Iiif\Presentation\Value\LanguageMap;

$sanitizer = new HtmlSanitizer();
$summary = LanguageMap::from(['en' => $cmsHtml])
    ->map(fn (string $v): string => $sanitizer->sanitize($v));
```

See [INTEGRATION.md](INTEGRATION.md) for a complete adapter example, Laravel/Symfony/Drupal controller wiring, and handling incoming annotation/structures JSON.

---

## 6. Collections

A IIIF Collection lists Manifests (and other Collections) **by reference**: each member is written with only `id`, `type`, `label`, and `thumbnail`, `navDate` and `navPlace` if it has them.

```php
use Pcw\Iiif\Presentation\Model\{Collection, ManifestReference};
use Pcw\Iiif\Presentation\Model\Content\Image;
use Pcw\Iiif\Presentation\Value\LanguageMap;

// $manifest: a full Manifest, e.g. from 4.1.
$thumb = Image::withoutDimensions('https://example.org/files/harbour-thumb.jpg', format: 'image/jpeg');

$collection = Collection::create('https://example.org/iiif/collection/5', LanguageMap::from(['en' => 'Harbours']))
    ->setSummary(LanguageMap::from(['en' => 'Photographs of harbours along the coast.']))
    ->addItem(ManifestReference::create('https://example.org/iiif/manifest/42', LanguageMap::from(['en' => 'Harbour at dawn']))->addThumbnail($thumb))
    ->addItem(ManifestReference::create('https://other.example.net/iiif/abc/manifest', LanguageMap::from(['en' => 'Harbour wall'])))  // external
    ->addItem($manifest);   // a full Manifest is written in reduced form automatically
```

Use `ManifestReference::create($id, $label, type: 'Collection')` for a sub-collection.

---

## 7. Annotations

In IIIF v3, annotations sit in **AnnotationPages**, which are attached to a Canvas or a Manifest through its `annotations` property. Each annotation has a **motivation**, one or more **bodies** (what is said) and a **target** (what it is about, optionally narrowed by a **selector**).

### 7.1 A comment on a region of an image

```php
use DateTimeImmutable;
use Pcw\Iiif\Presentation\Model\Annotation;
use Pcw\Iiif\Presentation\Annotation\Motivation;
use Pcw\Iiif\Presentation\Annotation\Body\TextualBody;
use Pcw\Iiif\Presentation\Annotation\Target\SpecificResource;
use Pcw\Iiif\Presentation\Annotation\Selector\FragmentSelector;

$manifestId = 'https://example.org/iiif/manifest/42';
$canvasId = "$manifestId/canvas/101";

$comment = Annotation::create("$manifestId/annotation/7", Motivation::Commenting)
    ->addBody(TextualBody::create('The lighthouse before it was rebuilt', language: 'en'))
    ->addBody(TextualBody::create('Y goleudy cyn ei ailadeiladu', language: 'cy'))
    ->setTarget(
        SpecificResource::forCanvas($canvasId, partOf: $manifestId)
            ->setSelector(FragmentSelector::xywh(310, 120, 240, 300))
    )
    ->setCreator('https://example.org/users/15')
    ->setCreated(new DateTimeImmutable('2026-10-01T12:00:00Z'));

// A simple region can also be a plain string target:
// ->setTarget("$canvasId#xywh=310,120,240,300")
```

```json
{
  "id": "https://example.org/iiif/manifest/42/annotation/7",
  "type": "Annotation",
  "motivation": "commenting",
  "created": "2026-10-01T12:00:00Z",
  "creator": "https://example.org/users/15",
  "body": [
    { "type": "TextualBody", "language": "en", "format": "text/plain", "value": "The lighthouse before it was rebuilt" },
    { "type": "TextualBody", "language": "cy", "format": "text/plain", "value": "Y goleudy cyn ei ailadeiladu" }
  ],
  "target": {
    "type": "SpecificResource",
    "source": {
      "id": "https://example.org/iiif/manifest/42/canvas/101",
      "type": "Canvas",
      "partOf": [{ "id": "https://example.org/iiif/manifest/42", "type": "Manifest" }]
    },
    "selector": {
      "type": "FragmentSelector",
      "conformsTo": "http://www.w3.org/TR/media-frags/",
      "value": "xywh=310,120,240,300"
    }
  }
}
```

### 7.2 Other motivations and selectors

```php
use Pcw\Iiif\Presentation\Model\Annotation;
use Pcw\Iiif\Presentation\Annotation\Motivation;
use Pcw\Iiif\Presentation\Annotation\Body\TextualBody;
use Pcw\Iiif\Presentation\Annotation\Target\SpecificResource;
use Pcw\Iiif\Presentation\Annotation\Selector\{FragmentSelector, SvgSelector, PointSelector};

$manifestId = 'https://example.org/iiif/manifest/42';
$canvasId = "$manifestId/canvas/101";
$id = "$manifestId/annotation/8";
$audioCanvasId = 'https://example.org/iiif/manifest/43/canvas/201';

// Tagging the whole canvas
$tag = Annotation::create($id, Motivation::Tagging)
    ->addBody(TextualBody::create('Lighthouse', language: 'en'))
    ->setTarget($canvasId);

// A non-rectangular region
$outline = Annotation::create($id, Motivation::Commenting)
    ->addBody(TextualBody::create('The harbour wall', language: 'en'))
    ->setTarget(SpecificResource::forCanvas($canvasId)
        ->setSelector(SvgSelector::create('<svg xmlns="http://www.w3.org/2000/svg"><path d="M100,100 L300,90 L310,180 Z"/></svg>')));

// A single point
$pin = Annotation::create($id, Motivation::Commenting)
    ->addBody(TextualBody::create('Harbour master\'s office', language: 'en'))
    ->setTarget(SpecificResource::forCanvas($canvasId)->setSelector(PointSelector::xy(812, 240)));

// A time range on audio or video
$clip = Annotation::create($id, Motivation::Commenting)
    ->addBody(TextualBody::create('Interview begins', language: 'en'))
    ->setTarget(SpecificResource::forCanvas($audioCanvasId)->setSelector(FragmentSelector::time(32.0, 75.5)));   // t=32,75.5

// Chaining selectors with refinedBy (e.g. a polygon on a video during a time span)
$videoShape = SvgSelector::create('<svg xmlns="http://www.w3.org/2000/svg"><rect x="40" y="60" width="200" height="120"/></svg>')
    ->withRefinedBy(FragmentSelector::time(10.0, 25.0));

// TextPositionSelector, CssSelector, and RangeSelector
use Pcw\Iiif\Presentation\Annotation\Selector\{TextPositionSelector, CssSelector, RangeSelector, TextQuoteSelector};

$span = TextPositionSelector::create(12, 48);
$domNode = CssSelector::create('article > p.lead');
$rangeSel = RangeSelector::create(CssSelector::create('#part-1'), TextQuoteSelector::create('Conclusion'));

// Provenance and plain-text bodyValue on Annotation
$copied = Annotation::create($id, Motivation::Commenting)
    ->setCanonical('https://canonical.example.org/annotations/8')
    ->addVia('https://source.example.org/annotations/8')
    ->setBodyValue('Copied plain-text note')
    ->setTarget($canvasId);

// An HTML body (written as given; clean CMS HTML first, see 3)
TextualBody::create('<p>See <a href="https://example.org/stories/9">the full story</a></p>', language: 'en', format: 'text/html');

// A tag among several bodies, with no format
TextualBody::create('lighthouse', format: null)->setPurpose(Motivation::Tagging);
```

Annotation bodies can also be images or other content resources, a `Choice` of TextualBodies (one per language), a `SpecificResource` (part of an image, or a link to another canvas), or a GeoJSON `Feature`. A target can also be a `Reference::canvas($canvasId, partOf: $manifestId)` when no selector is needed.

### 7.3 Attaching annotations: embedded or referenced

```php
use Pcw\Iiif\Presentation\Model\AnnotationPage;
use Pcw\Iiif\Presentation\Value\LanguageMap;

// $comment from 7.1 and $pin from 7.2; $canvas and $manifest are the Canvas and Manifest they belong to (e.g. from 4.1).
$page = AnnotationPage::create('https://example.org/iiif/manifest/42/page/comments')
    ->setLabel(LanguageMap::from(['en' => 'Comments']))
    ->addItem($comment)
    ->addItem($pin);

$canvas->addAnnotationPage($page);          // about this image
// or $manifest->addAnnotationPage($page);  // about the object as a whole
```

How the page appears is decided **when you serialise**, not when you build:

```php
use Pcw\Iiif\Presentation\Serializer\V3\Serializer;
use Pcw\Iiif\Presentation\Serializer\SerializationOptions;

// $manifest and $page from above.
$serializer = new Serializer();

// Embedded: the whole page, with every annotation, inside the manifest.
$serializer->serialize($manifest, new SerializationOptions(embedAnnotations: true));

// Referenced (the default): the manifest holds only a pointer…
$serializer->serialize($manifest, new SerializationOptions(embedAnnotations: false));
//   "annotations": [{ "id": "https://example.org/iiif/manifest/42/page/comments", "type": "AnnotationPage" }]

// …and you serve the page itself at that URL. It becomes top-level, so it gets its own @context.
$serializer->serialize($page);
```

Referenced pages keep manifests small and can be cached separately. Embedded pages save the client a request.

A manifest often needs both: an item's annotations served at their own URL, and a transcript's page that has none. Decide per page, and the option only applies to pages that haven't decided:

```php
// $manifest and $serializer from above.
$manifest->addAnnotationPage(
    AnnotationPage::create('https://example.org/iiif/manifest/42/annotations')->referenced(),   // always {id, type}
);
$page->embedded();   // always in full

$serializer->serialize($manifest);   // each page as it says; embedAnnotations no longer matters for these two
```

`addTranscript()` makes its own page embedded (see 4.8). An AnnotationPage is always written with `items`, `[]` when it has none, as the specification requires.

### 7.4 Saving and reading annotations in your application

To accept annotations from an editor (such as Lychee or Mirador) and persist them in your own database, parse the incoming JSON with `PresentationParser::parseAnnotation($json, strict: true)` and extract its typed targets, selectors, motivations, and bodies. See [INTEGRATION.md](INTEGRATION.md#4-accepting-incoming-iiif-json) for a full example.

### 7.5 Raw JSON annotations

> **Not built yet (Phase 2).**

An annotation (or a whole AnnotationPage) that already exists as JSON, for example one saved by an annotation tool, can be attached as-is:

```php
use Pcw\Iiif\Presentation\Model\RawResource;

// $page from 7.3 and $canvas from 4.1; $json is a JSON string and $pageArray a decoded page.
$page->addItem(RawResource::fromJson($json));                    // anywhere an Annotation is accepted
$canvas->addAnnotationPage(RawResource::fromArray($pageArray));  // or anywhere an AnnotationPage is accepted
```

Raw resources are written out unchanged, except that a nested `@context` is removed. Checks are light: the `type` must fit where it's placed, and Annotations must have a `target`. Invalid JSON, or JSON with no `type`, throws `InvalidRawResourceException`.

### 7.6 Annotations about someone else's manifest

You can publish your own annotations about a manifest you don't host. For a canvas target, supply the external canvas URI and its manifest. For the whole external manifest, use a target object with its URI as `id` and `type: "Manifest"`. With entity mapping, `targetManifest()` stores that URI and the canvas fields stay empty.

```php
use Pcw\Iiif\Presentation\Model\{Annotation, AnnotationPage};
use Pcw\Iiif\Presentation\Annotation\Motivation;
use Pcw\Iiif\Presentation\Annotation\Body\TextualBody;
use Pcw\Iiif\Presentation\Annotation\Target\SpecificResource;
use Pcw\Iiif\Presentation\Annotation\Selector\FragmentSelector;
use Pcw\Iiif\Presentation\Serializer\V3\Serializer;

$serializer = new Serializer();

$note = Annotation::create('https://example.org/iiif/manifest/46/annotation/8', Motivation::Commenting)
    ->addBody(TextualBody::create('Our volunteers identified this building as the old chapel', language: 'en'))
    ->setTarget(
        SpecificResource::forCanvas('https://other.example.net/iiif/abc/canvas/1', partOf: 'https://other.example.net/iiif/abc/manifest')
            ->setSelector(FragmentSelector::xywh(0, 0, 800, 600))
    );

echo $serializer->serialize(AnnotationPage::create('https://example.org/iiif/manifest/46/page/notes')->addItem($note));   // a standalone page
```

`ExternalAnnotationPageMapper` (not built yet, Phase 4) will do the same from entities, using `externalManifest()` from the item's `MappingConfig`.

### 7.7 Large sets: paged AnnotationCollection

```php
use Pcw\Iiif\Presentation\Model\AnnotationCollection;
use Pcw\Iiif\Presentation\Value\LanguageMap;

// From your data: $annotationsForPage3, a list of Annotation objects.
$manifestId = 'https://example.org/iiif/manifest/42';

$collection = AnnotationCollection::paged(
    id: "$manifestId/annotations",
    label: LanguageMap::from(['en' => 'Visitor comments']),
    total: 1250,
    pageSize: 100,
    pageId: fn (int $n) => "$manifestId/page/comments-$n",
);
// Writes "total", "first" and "last". Each page gets "partOf", "next", "prev" and "startIndex":
$page = $collection->page(3)->addItems($annotationsForPage3);
```

Page 3, without its items:

```json
{
  "@context": "http://iiif.io/api/presentation/3/context.json",
  "id": "https://example.org/iiif/manifest/42/page/comments-3",
  "type": "AnnotationPage",
  "partOf": [{
    "id": "https://example.org/iiif/manifest/42/annotations",
    "type": "AnnotationCollection",
    "label": { "en": ["Visitor comments"] },
    "total": 1250,
    "first": "https://example.org/iiif/manifest/42/page/comments-1",
    "last": "https://example.org/iiif/manifest/42/page/comments-13"
  }],
  "startIndex": 200,
  "next": "https://example.org/iiif/manifest/42/page/comments-4",
  "prev": "https://example.org/iiif/manifest/42/page/comments-2"
}
```

---

## 8. Formatting annotation search results

A search over annotations ("which comments mention *lighthouse*?") should return an **IIIF Content Search API 2.0** response. This is an `AnnotationPage` of the matching annotations, plus optional *contextualizing* annotations that show where each match falls in the text, with paging. The library formats the response; running the search itself (Solr, SQL, Search API…) is up to you.

### 8.1 Advertise search on a manifest

Search is **off by default**. There are three ways to turn it on:

```php
use Pcw\Iiif\Presentation\Model\Service\{SearchService2, AutoCompleteService2};

// $config from 5.1, $ids from 2.1, and $manifest a Manifest.

// 1. With the mapper: a boolean, with optional URL overrides ({item} is filled in for each manifest).
$config->search(true);                                     // {base}/manifest/{item}/search and …/autocomplete
$config->search(true, autocomplete: false);                // search only
$config->search(true, url: 'https://search.example.org/iiif/{item}', autocompleteUrl: 'https://search.example.org/iiif/{item}/complete');

// 2. By hand, one call. null removes it again.
$manifest->setSearchService($ids->search(42), autocompleteUrl: $ids->autocomplete(42));

// 3. By hand, full control.
$manifest->addService(SearchService2::create($ids->search(42))->addService(AutoCompleteService2::create($ids->autocomplete(42))));
```

```json
"service": [{
  "id": "https://example.org/iiif/manifest/42/search",
  "type": "SearchService2",
  "service": [{ "id": "https://example.org/iiif/manifest/42/autocomplete", "type": "AutoCompleteService2" }]
}]
```

The search URL you advertise must actually answer queries with a response like the one below.

### 8.2 Build the response

```php
use Pcw\Iiif\Presentation\Search\SearchResponse;
use Pcw\Iiif\Presentation\Annotation\Selector\TextQuoteSelector;
use Pcw\Iiif\Presentation\Serializer\V3\Serializer;

// $request is the Symfony request, $mySearch your search backend, $annotationMapper from 7.4 and $ids from 2.1.
$q       = $request->query->get('q');              // "lighthouse"
$page    = (int) $request->query->get('page', 0);
$results = $mySearch->find($q, offset: $page * 20, limit: 20);   // ['total' => 23, 'records' => […]]

$response = SearchResponse::create(requestUrl: $request->getUri())
    ->setPaging(
        total: $results['total'],
        pageSize: 20,
        page: $page,
        pageUrl: fn (int $n) => $ids->search(42) . '?' . http_build_query(['q' => $q, 'page' => $n]),
    );

foreach ($results['records'] as $record) {
    $response->addResult(
        $annotationMapper->map($record),                                  // the matching annotation
        TextQuoteSelector::fromMatch($record['body'][0]['value'], $q, context: 30),   // optional highlight
    );
}

$json = (new Serializer())->serialize($response);
```

```json
{
  "@context": "http://iiif.io/api/search/2/context.json",
  "id": "https://example.org/iiif/manifest/42/search?q=lighthouse&page=0",
  "type": "AnnotationPage",
  "startIndex": 0,
  "partOf": {
    "id": "https://example.org/iiif/manifest/42/search?q=lighthouse",
    "type": "AnnotationCollection",
    "total": 23,
    "first": { "id": "https://example.org/iiif/manifest/42/search?q=lighthouse&page=0", "type": "AnnotationPage" },
    "last":  { "id": "https://example.org/iiif/manifest/42/search?q=lighthouse&page=1", "type": "AnnotationPage" }
  },
  "next": { "id": "https://example.org/iiif/manifest/42/search?q=lighthouse&page=1", "type": "AnnotationPage" },
  "items": [{
    "id": "https://example.org/iiif/manifest/42/annotation/7",
    "type": "Annotation",
    "motivation": "commenting",
    "body": { "type": "TextualBody", "language": "en", "value": "The lighthouse before it was rebuilt" },
    "target": "https://example.org/iiif/manifest/42/canvas/101#xywh=310,120,240,300"
  }],
  "annotations": [{
    "type": "AnnotationPage",
    "items": [{
      "id": "https://example.org/iiif/manifest/42/search?q=lighthouse&page=0#match-1",
      "type": "Annotation",
      "motivation": "contextualizing",
      "target": {
        "type": "SpecificResource",
        "source": "https://example.org/iiif/manifest/42/annotation/7",
        "selector": [{ "type": "TextQuoteSelector", "prefix": "The ", "exact": "lighthouse", "suffix": " before it was rebuilt" }]
      }
    }]
  }]
}
```

Notes:
- The response uses the Content Search 2.0 context, not the Presentation context.
- `next` and `prev` are left out automatically on the last and first pages.
- For a search across many manifests, give each result a `SpecificResource` target with `partOf` (as in 7.1), so clients know which manifest each hit belongs to.
- An empty result set is still a valid response, with `total: 0` and `items: []`.
- The shape follows the Content Search 2.0 specification: `partOf` is the embedded collection, and each match's `selector` is an array, even with one selector.

---

## 9. Validation and errors

```php
use Pcw\Iiif\Presentation\Model\{Manifest, Canvas};
use Pcw\Iiif\Presentation\Model\Content\Image;
use Pcw\Iiif\Presentation\Validation\Validator;
use Pcw\Iiif\Presentation\Exception\InvalidResourceException;
use Pcw\Iiif\Presentation\Serializer\V3\Serializer;
use Pcw\Iiif\Presentation\Serializer\SerializationOptions;

$serializer = new Serializer();

// A manifest with no label, and a canvas with no size painted with an image:
$manifest = Manifest::create('https://example.org/iiif/manifest/42')
    ->addItem(Canvas::create('https://example.org/iiif/manifest/42/canvas/101')
        ->paint(Image::create('https://example.org/files/harbour.jpg', format: 'image/jpeg', width: 4000, height: 3000)));

foreach ((new Validator())->validate($manifest) as $v) {
    printf("[%s] %s: %s\n", $v->severity->name, $v->path, $v->message);
    // [Error] label: Manifest must have a label
    // [Error] items[0]: Canvas must have width and height, or a duration (or both)
    // [Error] items[0].items[0].items[0].body: A Canvas painted with Image must have width and height
}

// Strict mode validates before serialising and throws on any error:
try {
    $json = $serializer->serialize($manifest, new SerializationOptions(strict: true));
} catch (InvalidResourceException $e) {
    $e->getMessage();   // "Resource is invalid (3 errors). First: label: Manifest must have a label"
    $e->violations();   // all three
}
```

Strict mode rejects invalid canvas references in a Manifest's contents. Use `Validator::validate()` to inspect advisory warnings such as caption files with no language or time segments past the end of a recording.

Some mistakes are caught immediately, because they can never be valid:

```php
use Pcw\Iiif\Presentation\Value\{Rights, NavDate, LanguageMap};

Rights::uri('https://example.org/my-licence');   // InvalidArgumentException: "…" is not a Creative Commons or RightsStatements.org URI …
NavDate::fromString('19561004');                 // InvalidArgumentException: "19561004" is not an xsd:dateTime with a timezone …; use NavDate::fromDate() for plain dates
LanguageMap::from(['english' => 'x']);           // InvalidArgumentException: "english" is not a valid BCP 47 language code …
```

---

## 10. Parsing and round-tripping IIIF 3.0 JSON

Use `Pcw\Iiif\Presentation\Parser\PresentationParser` to parse full IIIF Presentation 3.0 JSON-LD documents into the typed PHP model hierarchy for inspection, modification, validation, and re-serialisation:

```php
use Pcw\Iiif\Presentation\Model\Range;
use Pcw\Iiif\Presentation\Parser\PresentationParser;
use Pcw\Iiif\Presentation\Serializer\SerializationOptions;
use Pcw\Iiif\Presentation\Serializer\V3\Serializer;
use Pcw\Iiif\Presentation\Validation\Validator;
use Pcw\Iiif\Presentation\Value\{LanguageMap, MetadataEntry, NavDate, ViewingDirection};

$parser = new PresentationParser();
$serializer = new Serializer();

// Parse any Presentation 3.0 resource (Manifest, Collection, Range, Canvas, AnnotationPage, Annotation)
// Pass strict: true to also run Validator and throw InvalidResourceException on any error.
$manifest = $parser->parseManifest($manifestJson, strict: true);

// Inspect or modify the typed model
$manifest->addMetadata(MetadataEntry::create(
    LanguageMap::from(['en' => 'Imported']),
    LanguageMap::none('2026-12-29'),
));

// Ranges support navigation properties, viewingDirection, start, supplementary, and cover canvases
$firstCanvas = $manifest->getItems()[0];
$chapter = Range::create($manifest->getId() . '/range/ch1', LanguageMap::from(['en' => 'Chapter 1']))
    ->setNavDate(NavDate::fromDate(1912, 4, 15))
    ->setViewingDirection(ViewingDirection::LeftToRight)
    ->setStart($firstCanvas)
    ->setSupplementary($manifest->getId() . '/annotations/ch1-notes')
    ->addCanvas($firstCanvas);
$manifest->addStructure($chapter);

// Validate and re-serialise back to Presentation 3.0 JSON-LD
$violations = (new Validator())->validate($manifest);
$updatedJson = $serializer->serialize($manifest, new SerializationOptions(pretty: true, strict: true));
```

Type-specific helpers (`parseManifest()`, `parseCollection()`, `parseRange()`, `parseCanvas()`, `parseAnnotationPage()`, `parseAnnotation()`) verify the expected `type`, while `parse()` dispatches automatically. Unknown or extension JSON-LD properties on resources and services are preserved via `setExtra()`, so custom fields survive round-trips.

> **Choosing between `PresentationParser` and `PresentationInput`:** use `PresentationParser` for full IIIF 3.0 documents (manifests, collections, canvases, annotations, services, `navPlace`, selectors) where extension properties and HTML should be preserved. Use `PresentationInput` (below) at untrusted editor/API boundaries where you want a strict property allowlist, plain-text HTML stripping, and non-throwing `InputResult` reporting.

## Accepting untrusted collection and structures JSON

Use `Pcw\Iiif\Presentation\Input\PresentationInput` at the input boundary. It accepts JSON strings, decoded associative arrays, or decoded `stdClass` objects. It validates shapes before constructing models, removes markup from text, checks HTTP(S) URLs, and runs the existing model validator.

```php
use Pcw\Iiif\Presentation\Input\PresentationInput;

$input = new PresentationInput();
$result = $input->collection($requestBody);

// Alternatives:
// $result = $input->range($rangeJson);
// $result = $input->structures($structuresJson, $existingManifest);

if (!$result->isValid()) {
    // Each violation has severity, path, message and rule.
    // Return violations in a JSON error response; do not save this input.
    foreach ($result->violations as $violation) {
        // Example path: items[0].id or structures[0].items[1].id
    }
} else {
    $cleanedJson = $result->toJson();
    $cleanedData = $result->data;
    $model = $result->resource;
    // Save cleaned data. Inspect warnings to report removed markup.
}
```

`structures()` takes the **array value** of a manifest's `structures` property, not an entire Manifest or a wrapper object. Its successful resource is a list of Range models and its JSON output is an array without top-level contexts. An empty structures array is accepted. `range()` takes a single Range. Both methods accept an optional existing Manifest as the second argument: this checks canvas membership and time segments without changing that Manifest. Without it, membership and canvas duration cannot be checked.

The initial ingestion profile deliberately supports a subset of Presentation 3:

| Input | Supported properties |
| --- | --- |
| Collection or Range | `@context`, `id`, `type`, `label`, `summary`, `metadata`, `requiredStatement`, `rights`, `behavior`, `items` |
| Collection members | Manifest or Collection **references**, with `id`, `type`, optional `label` |
| Range members | Nested Range objects or Canvas references with `id` and `type` |
| Range thumbnails | An array of Image objects with `id`, `type`, optional `format`, `label` and paired `width` and `height` |
| Canvas time segments | Numeric `#t=start` or `#t=start,end` fragments |
| Language maps | Objects mapping language codes to arrays of strings |
| Metadata / required statement | Objects containing `label` and `value` language maps |

The sole accepted context is `http://iiif.io/api/presentation/3/context.json` and may be omitted. Unknown fields, extension contexts, embedded manifests/collections, SpecificResource selectors, SVG, services and other unsupported properties are rejected with a located error. Existing fluent builders cover a wider range of IIIF properties.

Shape validation stops at the first malformed field. Model validation can return multiple violations. Warnings, including `input-sanitized`, do not make the result invalid. With a Manifest supplied, a Range reference to a missing Canvas is an error with rule `range-canvas`. On any error, both `data` and `resource` are null, and `toJson()` throws. Inspect `isValid()` before saving.

### Text policy and rendering

The ingestion API uses a deliberately plain-text policy for **all** accepted language-map values, including summaries, metadata and required statements. It decodes HTML entities, strips tags, removes remaining angle brackets and control characters, and reports changed values. Formatting and links are lost; text inside removed elements may remain as inert text. Values empty after cleaning are rejected. Excessively nested entity encoding is rejected. This policy does not affect existing builders, `PresentationParser`, or `Serializer`.

IIIF allows consumers to remove all HTML tags: see the [Presentation 3 HTML rules](https://iiif.io/api/presentation/3.0/#html-markup-in-property-values). If preserving rich HTML is required, this plain-text profile is not suitable.

Cleaned JSON is **not** a universally safe HTML/JavaScript fragment. Serve it as JSON, use text rendering (`textContent`) for values, and apply context-appropriate escaping in server-rendered templates. Do not interpolate JSON into scripts or attributes, or interpret returned plain text as HTML. Violation paths and messages can contain untrusted input and need the same safe rendering. URL validation rejects non-HTTP(S) schemes; it does not authorize remote fetching or prevent SSRF.

Defaults are 1 MiB of JSON and a JSON nesting limit of 64. Configure them with `new PresentationInput(maxBytes: 524288, maxDepth: 32)`. To limit how deeply Ranges nest, e.g. chapters with sections and nothing below, add `maxRangeLevels: 2`. For PHP arrays/objects the byte limit applies after JSON encoding; an HTTP endpoint should also enforce its own request size limit. Nothing is fetched over the network, and no storage or HTTP handling is performed.
