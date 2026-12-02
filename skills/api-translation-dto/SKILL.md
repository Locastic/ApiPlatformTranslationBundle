---
name: api-translation-dto
description: Expose a translatable Doctrine entity of locastic/api-platform-translation-bundle through a DTO class as the API Platform resource (stateOptions with entityClass, a state provider and processor, or the Symfony Object Mapper). Use when the API resource is not the entity itself and it must read and write translations by locale without duplicate or lost translation rows.
---

# DTO as the API resource of a translatable entity

In this setup, a plain class (the DTO) has `#[ApiResource]`, and the state
layer maps between the DTO and the Doctrine entity. The entity stays as the
skill `api-translation-resource` (`mate-api-translation-resource` when Mate
installed it) shows, but without `#[ApiResource]` and without serialization
groups.

What changes against an entity resource:

- **Reads need nothing extra.** The bundle sets the current and fallback
  locale on each translatable entity when Doctrine loads it. The translated
  getters return the request locale when you map the entity to the DTO.
- **Writes need your own match by locale.** The bundle matches submitted
  translations to their rows only when the resource is the entity. With a DTO,
  your code must do it. Otherwise each write creates new translation rows or
  loses the existing ones.
- The translation filters and `eager_load_translations` work. Put the
  `#[ApiFilter]` attributes on the DTO class.
- The `translation.groups` filter and the `translations` serialization group
  do not apply. The DTO has a `translations` property instead.

## Variant selection

| Variant | Use when |
|---|---|
| State provider and processor (this file) | any supported API Platform version, or you need PUT as a full replace |
| Symfony Object Mapper ([references/object-mapper.md](references/object-mapper.md)) | API Platform 4.2 or later with `symfony/object-mapper` 7.4 or later, and PATCH is enough |

## Procedure: state provider and processor

### Step 1: install the docblock packages

The serializer reads the `array<string, ArticleTranslationDto>` type from the
docblock only with these two packages. Without them, the entries reach your
code as plain arrays:

```bash
composer require phpstan/phpdoc-parser phpdocumentor/type-resolver
```

### Step 2: create the DTO for one translation

```php
// src/ApiResource/ArticleTranslationDto.php
namespace App\ApiResource;

final class ArticleTranslationDto
{
    public ?string $title = null;
    public ?string $locale = null;
}
```

### Step 3: create the resource class

`stateOptions` tells API Platform's Doctrine services which entity is behind
the resource:

```php
// src/ApiResource/ArticleResource.php
namespace App\ApiResource;

use ApiPlatform\Doctrine\Orm\State\Options;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use App\Entity\Article;
use App\State\ArticleResourceProcessor;
use App\State\ArticleResourceProvider;

#[ApiResource(
    shortName: 'Article',
    // The entity behind this resource, for API Platform's Doctrine services.
    stateOptions: new Options(entityClass: Article::class),
    operations: [
        new Get(),
        new GetCollection(),
        new Post(),
        new Patch(),
        // PUT needs standard_put off, see the note below.
        new Put(extraProperties: ['standard_put' => false]),
        new Delete(),
    ],
    provider: ArticleResourceProvider::class,
    processor: ArticleResourceProcessor::class,
)]
final class ArticleResource
{
    public ?int $id = null;

    /**
     * Translated value in the requested (or fallback) locale. The processor
     * does not write it: writes go through `translations`.
     */
    public ?string $title = null;

    /**
     * All translations, keyed by locale.
     *
     * @var array<string, ArticleTranslationDto>
     */
    public array $translations = [];

    public static function fromEntity(Article $article): self
    {
        $resource = new self();
        $resource->id = $article->getId();
        $resource->title = $article->getTitle();

        foreach ($article->getTranslations() as $translation) {
            $dto = new ArticleTranslationDto();
            $dto->title = $translation->getTitle();
            $dto->locale = $translation->getLocale();
            $resource->translations[$dto->locale] = $dto;
        }

        return $resource;
    }
}
```

### Step 4: create the provider

The provider calls API Platform's Doctrine providers, so pagination and
filters keep working. Then it maps each entity to the DTO:

```php
// src/State/ArticleResourceProvider.php
namespace App\State;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\PaginatorInterface;
use ApiPlatform\State\Pagination\TraversablePaginator;
use ApiPlatform\State\ProviderInterface;
use App\ApiResource\ArticleResource;
use App\Entity\Article;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class ArticleResourceProvider implements ProviderInterface
{
    public function __construct(
        #[Autowire(service: 'api_platform.doctrine.orm.state.item_provider')]
        private ProviderInterface $itemProvider,
        #[Autowire(service: 'api_platform.doctrine.orm.state.collection_provider')]
        private ProviderInterface $collectionProvider,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array|null
    {
        if ($operation instanceof CollectionOperationInterface) {
            $articles = $this->collectionProvider->provide($operation, $uriVariables, $context);

            $resources = [];
            foreach ($articles as $article) {
                $resources[] = ArticleResource::fromEntity($article);
            }

            if ($articles instanceof PaginatorInterface) {
                return new TraversablePaginator(
                    new \ArrayIterator($resources),
                    $articles->getCurrentPage(),
                    $articles->getItemsPerPage(),
                    $articles->getTotalItems(),
                );
            }

            return $resources;
        }

        $article = $this->itemProvider->provide($operation, $uriVariables, $context);

        return $article instanceof Article ? ArticleResource::fromEntity($article) : null;
    }
}
```

### Step 5: create the processor

For each submitted locale, the processor calls
`getOrCreateTranslation($locale)` on the managed entity. That method returns
the translation of exactly that locale, or creates and attaches a new one.
For PUT, the processor removes the locales that are not in the payload:

```php
// src/State/ArticleResourceProcessor.php
namespace App\State;

use ApiPlatform\Metadata\DeleteOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\State\ProviderInterface;
use App\ApiResource\ArticleResource;
use App\Entity\Article;
use App\Entity\ArticleTranslation;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class ArticleResourceProcessor implements ProcessorInterface
{
    public function __construct(
        #[Autowire(service: 'api_platform.doctrine.orm.state.item_provider')]
        private ProviderInterface $itemProvider,
        #[Autowire(service: 'api_platform.doctrine.orm.state.persist_processor')]
        private ProcessorInterface $persistProcessor,
        #[Autowire(service: 'api_platform.doctrine.orm.state.remove_processor')]
        private ProcessorInterface $removeProcessor,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ?ArticleResource
    {
        if ($operation instanceof DeleteOperationInterface) {
            $article = $this->itemProvider->provide($operation, $uriVariables, $context);
            $this->removeProcessor->process($article, $operation, $uriVariables, $context);

            return null;
        }

        \assert($data instanceof ArticleResource);

        // A new entity for POST, the managed one for PATCH and PUT.
        $article = [] === $uriVariables
            ? new Article()
            : $this->itemProvider->provide($operation, $uriVariables, $context);

        foreach ($data->translations as $locale => $translationDto) {
            // Exact locale, no fallback: the existing row, or a new one.
            $translation = $article->getOrCreateTranslation($locale);
            \assert($translation instanceof ArticleTranslation);

            if (null !== $translationDto->title) {
                $translation->setTitle($translationDto->title);
            }
        }

        // PUT is a full replace: remove the locales absent from the payload.
        if ('PUT' === $operation->getMethod()) {
            foreach ($article->getTranslationLocales() as $existingLocale) {
                if (!isset($data->translations[$existingLocale])) {
                    $article->removeTranslationWithLocale($existingLocale);
                }
            }
        }

        $article = $this->persistProcessor->process($article, $operation, $uriVariables, $context);

        return ArticleResource::fromEntity($article);
    }
}
```

### Step 6: verify

Do the checks in "Verify" below.

## Rules

- In the processor, always load the managed entity for PATCH and PUT, and
  match translations by locale with `getOrCreateTranslation($locale)`. Never
  build new translation entities for locales that already exist.
- Never write translations through the translated setter of the entity (for
  example `setTitle()`). It writes into the request locale, not into the
  submitted locale.
- PUT needs `extraProperties: ['standard_put' => false]` in this setup too.
  With `standard_put` on, the request fails with "Given object is not an
  instance of the class this property was declared in".

## Verify

The paths below assume the resource at `/articles`. Add the API prefix of
the project, for example `/api/articles`.

1. POST a resource with `en` and `de` translations. The response must contain
   both under `translations`.
2. `GET /articles/{id}?locale=de` must return the `de` title. A locale without
   a translation must return the fallback title.
3. PATCH only `de`. The `de` translation row must keep its id (check it in the
   database), and `en` must stay unchanged.
4. PUT only `en` (provider and processor variant). The `de` row must be gone.
5. `GET /articles` must return pages as before, and the translation filters
   must work on the DTO class.
