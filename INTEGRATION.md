# Integrating `pcw/iiif-presentation` with your application or CMS

`pcw/iiif-presentation` is a standalone, zero-runtime-dependency PHP library focused on IIIF Presentation API 3.0 modeling, parsing, validation, serialisation, and Content Search 2.0 responses. It makes no assumptions about your database schema, framework, or CMS.

This guide shows how to connect an application or CMS (Laravel, Symfony, Drupal, or plain PHP) to the package cleanly.

## 1. Responsibility split

| Owned by `pcw/iiif-presentation` | Owned by your application / CMS |
|---|---|
| Typed IIIF models (`Manifest`, `Collection`, `Canvas`, `Range`, `Annotation`, `AnnotationPage`, `Content\*`, `Service\*`) | Querying your database, ORM, or CMS entities |
| Value objects & IIIF HTML allowlist (`LanguageMap`, `Rights`, `NavDate`, `NavPlace`, `HtmlSanitizer`) | Generating permanent HTTP(S) URIs from your routing layer |
| Full JSON-LD parsing (`PresentationParser`) and strict untrusted input (`PresentationInput`) | Access control, moderation workflows, and persistence |
| Spec validation (`Validator`) and JSON-LD serialisation (`Serializer`) | HTTP responses, caching headers, and CORS |
| Content Search 2.0 response formatting (`SearchResponse`) | Executing search queries (SQL, Solr, Elasticsearch, Meilisearch) |

## 2. Writing a Manifest adapter

Write a small adapter class in your own codebase that translates your domain model or CMS entity into a `Manifest` (or `Collection`). Keeping the translation in your own app gives you full type safety over your fields without wrestling with generic field-config arrays.

```php
<?php

declare(strict_types=1);

namespace App\Iiif;

use Pcw\Iiif\Presentation\Model\Canvas;
use Pcw\Iiif\Presentation\Model\Content\Image;
use Pcw\Iiif\Presentation\Model\Content\Sound;
use Pcw\Iiif\Presentation\Model\Content\Text;
use Pcw\Iiif\Presentation\Model\Manifest;
use Pcw\Iiif\Presentation\Model\Service\ImageService3;
use Pcw\Iiif\Presentation\Value\HtmlSanitizer;
use Pcw\Iiif\Presentation\Value\LanguageMap;
use Pcw\Iiif\Presentation\Value\MetadataEntry;
use Pcw\Iiif\Presentation\Value\NavDate;
use Pcw\Iiif\Presentation\Value\NavPlace;
use Pcw\Iiif\Presentation\Value\RequiredStatement;
use Pcw\Iiif\Presentation\Value\Rights;

final readonly class ManifestBuilder
{
    public function __construct(
        private string $baseUrl,
        private HtmlSanitizer $html = new HtmlSanitizer(),
    ) {
    }

    /**
     * @param array{
     *     id: int|string,
     *     titles: array<string, string>,
     *     summary_html?: array<string, string>,
     *     creator?: string,
     *     date?: string,
     *     lat?: float,
     *     lon?: float,
     *     rights_uri?: string,
     *     credit?: string,
     *     files: list<array{
     *         id: int|string,
     *         kind: 'image'|'audio',
     *         url: string,
     *         mime: string,
     *         width?: int,
     *         height?: int,
     *         duration?: float,
     *         iiif_service?: string,
     *         label?: array<string, string>,
     *         transcripts?: list<array{url: string, language: string, label: string}>,
     *     }>,
     * } $record
     */
    public function build(array $record): Manifest
    {
        $base = rtrim($this->baseUrl, '/');
        $manifestId = "{$base}/iiif/manifest/{$record['id']}";

        $manifest = Manifest::create($manifestId, LanguageMap::from($record['titles']))
            ->addHomepage("{$base}/items/{$record['id']}", ['en' => 'View item page']);

        if (!empty($record['summary_html'])) {
            $summary = LanguageMap::from($record['summary_html'])
                ->map(fn (string $value): string => $this->html->sanitize($value));
            if (!$summary->isEmpty()) {
                $manifest->setSummary($summary);
            }
        }

        if (!empty($record['creator'])) {
            $manifest->addMetadata(MetadataEntry::create(
                ['en' => 'Creator'],
                LanguageMap::none($record['creator']),
            ));
        }

        if (!empty($record['date'])) {
            $manifest->setNavDate(NavDate::fromString($record['date']));
        }

        if (isset($record['lat'], $record['lon'])) {
            $manifest->setNavPlace(NavPlace::point($record['lat'], $record['lon']));
        }

        if (!empty($record['rights_uri']) && Rights::isAllowed($record['rights_uri'])) {
            $manifest->setRights($record['rights_uri']);
        }

        if (!empty($record['credit'])) {
            $manifest->setRequiredStatement(RequiredStatement::create(
                ['en' => 'Attribution'],
                LanguageMap::none($this->html->sanitizeIfMarkup($record['credit'])),
            ));
        }

        foreach ($record['files'] as $file) {
            $canvasId = "{$manifestId}/canvas/{$file['id']}";

            if ($file['kind'] === 'image') {
                $image = Image::create($file['url'], $file['mime'], $file['width'] ?? 1, $file['height'] ?? 1);
                if (!empty($file['iiif_service'])) {
                    $image->addService(ImageService3::create($file['iiif_service'], 'level2'));
                }
                $canvas = Canvas::forContent($canvasId, $image);
            } else {
                $sound = Sound::create($file['url'], $file['mime'], $file['duration'] ?? 1.0);
                $canvas = Canvas::forContent($canvasId, $sound);

                if (!empty($file['transcripts'])) {
                    $tracks = array_map(
                        static fn (array $t): Text => Text::create($t['url'], 'text/vtt')
                            ->addLanguage($t['language'])
                            ->setLabel([$t['language'] => $t['label']]),
                        $file['transcripts'],
                    );
                    $canvas->addTranscript($tracks);
                }
            }

            if (!empty($file['label'])) {
                $canvas->setLabel(LanguageMap::from($file['label']));
            }

            $manifest->addItem($canvas);
        }

        return $manifest;
    }
}
```

## 3. Validating and serving IIIF JSON-LD

Always serve Presentation 3.0 responses with the JSON-LD profile media type and CORS headers so external IIIF viewers can fetch them:

```php
use Pcw\Iiif\Presentation\Exception\InvalidResourceException;
use Pcw\Iiif\Presentation\Serializer\SerializationOptions;
use Pcw\Iiif\Presentation\Serializer\V3\Serializer;

$serializer = new Serializer();

try {
    $json = $serializer->serialize($manifest, new SerializationOptions(strict: true));
} catch (InvalidResourceException $e) {
    // Log $e->violations() and return a 500 or 422 response
}
```

Recommended HTTP headers:

```text
Content-Type: application/ld+json;profile="http://iiif.io/api/presentation/3/context.json"
Access-Control-Allow-Origin: *
```

### Framework controller examples

#### Laravel

```php
use Illuminate\Http\Response;
use Pcw\Iiif\Presentation\Serializer\SerializationOptions;
use Pcw\Iiif\Presentation\Serializer\V3\Serializer;

final class IiifController
{
    public function __construct(
        private readonly ManifestBuilder $builder,
        private readonly Serializer $serializer,
    ) {
    }

    public function manifest(Item $item): Response
    {
        $manifest = $this->builder->build($item->toIiifRecord());
        $json = $this->serializer->serialize($manifest, new SerializationOptions(strict: true));

        return response($json, 200, [
            'Content-Type' => 'application/ld+json;profile="http://iiif.io/api/presentation/3/context.json"',
            'Access-Control-Allow-Origin' => '*',
        ]);
    }
}
```

#### Symfony

```php
use Pcw\Iiif\Presentation\Serializer\SerializationOptions;
use Pcw\Iiif\Presentation\Serializer\V3\Serializer;
use Symfony\Component\HttpFoundation\Response;

final class IiifController
{
    public function __construct(
        private readonly ManifestBuilder $builder,
        private readonly Serializer $serializer,
    ) {
    }

    public function manifest(Item $item): Response
    {
        $manifest = $this->builder->build($item->toIiifRecord());

        return new Response(
            $this->serializer->serialize($manifest, new SerializationOptions(strict: true)),
            Response::HTTP_OK,
            [
                'Content-Type' => 'application/ld+json;profile="http://iiif.io/api/presentation/3/context.json"',
                'Access-Control-Allow-Origin' => '*',
            ],
        );
    }
}
```

#### Drupal

```php
use Drupal\Core\Cache\CacheableResponse;
use Drupal\Core\Cache\CacheableResponseInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\node\NodeInterface;
use Pcw\Iiif\Presentation\Serializer\SerializationOptions;
use Pcw\Iiif\Presentation\Serializer\V3\Serializer;

final class IiifController extends ControllerBase
{
    public function __construct(
        private readonly ManifestBuilder $builder,
        private readonly Serializer $serializer,
    ) {
    }

    public function manifest(NodeInterface $node): CacheableResponseInterface
    {
        $manifest = $this->builder->build($this->extractNodeData($node));

        $response = new CacheableResponse(
            $this->serializer->serialize($manifest, new SerializationOptions(strict: true)),
            200,
            [
                'Content-Type' => 'application/ld+json;profile="http://iiif.io/api/presentation/3/context.json"',
                'Access-Control-Allow-Origin' => '*',
            ],
        );
        $response->addCacheableDependency($node);

        return $response;
    }
}
```

## 4. Accepting incoming IIIF JSON

The package provides two stateless, reentrant parsers depending on your trust boundary:

### Untrusted client/editor submissions (`PresentationInput`)

Use `PresentationInput` when accepting `Collection` listings, `Range` objects, or `structures` arrays from browser editors or API clients. It enforces byte/depth/nesting limits, rejects unknown properties, strips all HTML to plain text, and returns an `InputResult` with located violations:

```php
use Pcw\Iiif\Presentation\Input\PresentationInput;

$input = new PresentationInput(maxBytes: 524_288, maxDepth: 32, maxRangeLevels: 3);
$result = $input->structures($requestBody, $existingManifest);

if (!$result->isValid()) {
    // Return 422 with $result->violations
}

$cleanedJson = $result->toJson();
```

### Full IIIF Presentation 3.0 ingestion (`PresentationParser`)

Use `PresentationParser` when importing, proxying, modifying, or persisting full Presentation 3.0 documents (Manifests, Collections, Canvases, Ranges, AnnotationPages, or individual Annotations from an annotation editor):

```php
use Pcw\Iiif\Presentation\Annotation\Body\TextualBody;
use Pcw\Iiif\Presentation\Annotation\Target\SpecificResource;
use Pcw\Iiif\Presentation\Parser\PresentationParser;

$parser = new PresentationParser();
$annotation = $parser->parseAnnotation($requestBody, strict: true);

// Inspect typed targets, selectors, and bodies to persist into your own tables:
$target = $annotation->getTargets()[0];
$canvasId = $target instanceof SpecificResource ? $target->getSourceId() : (is_string($target) ? $target : null);
$selectors = $target instanceof SpecificResource ? $target->getSelectors() : [];
$textBodies = array_filter($annotation->getBodies(), static fn ($b): bool => $b instanceof TextualBody);
```

## 5. Notes on upgrading from earlier versions

The legacy Drupal-specific `Pcw\Iiif\Presentation\Mapping\*` namespace (`FieldReader`, `MappingConfig`, `ManifestMapper`, `CollectionMapper`, `AnnotationMapper`, `AnnotationParser`, and resolvers) has been removed so the core package stays CMS-agnostic.

- `HtmlSanitizer` remains in the package under `Pcw\Iiif\Presentation\Value\HtmlSanitizer`.
- Replace `ManifestMapper`/`CollectionMapper` with a thin application adapter like `ManifestBuilder` above.
- Replace `AnnotationParser` with `PresentationParser::parseAnnotation()` (or `parseAnnotationPage()`) and persist the typed model directly into your storage layer.
