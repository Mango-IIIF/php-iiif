# pcw/iiif-presentation

Build valid [IIIF Presentation API 3.0](https://iiif.io/api/presentation/3.0/) manifests, collections and annotations in PHP.

- A fluent, strictly typed model: Manifest, Canvas, annotations, images, audio, video and more.
- Required properties are part of the type signatures. A `Video` can't be created without width, height and duration, and PHPStan or your IDE flags a missing one as you write the code.
- Spec-compliant JSON: `@context` handling, language maps, empty values left out.
- A validator with clear, located errors (`items[0].items[0].items[0].body: A Canvas painted with Video must have a duration`).
- Strict JSON ingestion for collection listings and structures, with located validation errors and plain-text sanitization. See [USAGE.md](USAGE.md#accepting-untrusted-collection-and-structures-json) for the supported input profile.
- No runtime dependencies and no framework coupling. Optional config-driven mapping from Drupal entity arrays is planned.

> **Status: in development.** Phase 1 (core model, v3 serialiser, validator) is implemented. Annotations beyond painting, collections, mapping and Content Search follow. See [PLAN.md](PLAN.md).

## Install

```bash
composer require pcw/iiif-presentation
```

Requires PHP 8.3+.

## Example

```php
use Pcw\Iiif\Presentation\Model\{Manifest, Canvas};
use Pcw\Iiif\Presentation\Model\Content\Image;
use Pcw\Iiif\Presentation\Serializer\V3\Serializer;

$manifest = Manifest::create('https://example.org/iiif/manifest/42', ['en' => 'Harbour at dawn', 'cy' => 'Harbwr ar doriad gwawr'])
    ->addItem(Canvas::forContent(
        'https://example.org/iiif/manifest/42/canvas/101',
        Image::create('https://example.org/files/harbour.jpg', 'image/jpeg', 4000, 3000),
    ));

echo (new Serializer())->serialize($manifest);
```

## Demos

See [demos/README.md](demos/README.md) for progressive PHP examples, Drupal item parsing, cookbook structures, and a sample-data search interface returning AnnotationPage.

## Documentation

- [USAGE.md](USAGE.md): how to use the library, with examples
- [API.md](API.md): every class and method
- [wiki/](wiki/Home.md): adopter guides (People's Collection Wales)

## Development

```bash
composer install
composer test               # PHPUnit
composer stan               # PHPStan, level max
composer stan:required-args # checks that incomplete Video/Sound/Image calls are flagged by PHPStan
composer cs                 # coding standard (PER-CS 2.0); composer cs:fix to apply
composer fetch-cookbook     # download official IIIF Cookbook JSON for the conformance tests
composer check              # all of the above except fetch-cookbook
```

## Licence

MIT. See [LICENSE](LICENSE).
