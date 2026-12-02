# Variant: Symfony Object Mapper

Requirements: API Platform 4.2 or later, `symfony/object-mapper` 7.4 or later.
This variant has no provider and no processor. It also needs the two docblock
packages (step 1) and the `ArticleTranslationDto` class (step 2) from the main
file of this skill.

```bash
composer require symfony/object-mapper
```

On an update, API Platform maps the submitted DTO onto the managed entity. It
gives that entity to the transformer as `$target`, so one transformer service
can match the translations by locale.

## Step 1: create the resource class

The translated `title` maps only from the entity to the DTO. If it mapped
back, it would go through the virtual setter of the entity and write into one
locale.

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
use App\Entity\Article;
use App\State\ArticleTranslationsTransformer;
use Symfony\Component\ObjectMapper\Attribute\Map;

#[ApiResource(
    shortName: 'Article',
    stateOptions: new Options(entityClass: Article::class),
    operations: [
        new Get(),
        new GetCollection(),
        new Post(),
        new Patch(),
        new Delete(),
    ],
)]
#[Map(source: Article::class)]
final class ArticleResource
{
    public ?int $id = null;

    /**
     * Translated value in the requested (or fallback) locale. Mapped from the
     * entity only: mapped back, it would go through the entity's virtual
     * setter and write into a single locale. Writes go through `translations`.
     */
    #[Map(if: [self::class, 'onlyFromEntity'])]
    public ?string $title = null;

    /**
     * All translations, keyed by locale.
     *
     * @var array<string, ArticleTranslationDto>
     */
    #[Map(source: 'translations', transform: ArticleTranslationsTransformer::class)]
    public array $translations = [];

    public static function onlyFromEntity(mixed $value, object $source): bool
    {
        return $source instanceof Article;
    }
}
```

## Step 2: create the transformer

In the write direction, the transformer must return the existing translations
plus the submitted ones. The Object Mapper applies the returned list to the
entity, so a list with only the submitted locales removes all other locales:

```php
// src/State/ArticleTranslationsTransformer.php
namespace App\State;

use App\ApiResource\ArticleResource;
use App\ApiResource\ArticleTranslationDto;
use App\Entity\Article;
use App\Entity\ArticleTranslation;
use Locastic\ApiPlatformTranslationBundle\Model\AbstractTranslatable;
use Symfony\Component\ObjectMapper\TransformCallableInterface;

/**
 * Maps the `translations` property in both directions:
 *  - entity to resource: translation entities to DTOs keyed by locale;
 *  - resource to entity: matches the submitted locales to the existing
 *    translations of the entity (update in place, create only new locales).
 */
final class ArticleTranslationsTransformer implements TransformCallableInterface
{
    public function __invoke(mixed $value, object $source, ?object $target): mixed
    {
        if ($source instanceof Article) {
            return $this->toDtos($source);
        }

        \assert($source instanceof ArticleResource);

        return $this->toTranslations($value, $target);
    }

    /**
     * @return array<string, ArticleTranslationDto>
     */
    private function toDtos(Article $article): array
    {
        $dtos = [];

        foreach ($article->getTranslations() as $translation) {
            $dto = new ArticleTranslationDto();
            $dto->title = $translation->getTitle();
            $dto->locale = $translation->getLocale();
            $dtos[$dto->locale] = $dto;
        }

        return $dtos;
    }

    /**
     * Returns the complete set (existing plus submitted). The returned list
     * is applied to the entity through addTranslation()/removeTranslation(),
     * so a list with only the submitted locales would remove the others.
     *
     * @param array<string, ArticleTranslationDto> $value
     *
     * @return list<ArticleTranslation>
     */
    private function toTranslations(array $value, ?object $target): array
    {
        $existing = [];

        // On POST the target is a new entity that was created without its
        // constructor, so the translations collection is not initialized yet.
        if ($target instanceof Article && $this->isInitialized($target)) {
            foreach ($target->getTranslations() as $translation) {
                $existing[(string) $translation->getLocale()] = $translation;
            }
        }

        foreach ($value as $locale => $dto) {
            $translation = $existing[$locale] ?? null;

            if (null === $translation) {
                $translation = new ArticleTranslation();
                $translation->setLocale($locale);
                $existing[$locale] = $translation;
            }

            if (null !== $dto->title) {
                $translation->setTitle($dto->title);
            }
        }

        return array_values($existing);
    }

    private function isInitialized(Article $article): bool
    {
        return (new \ReflectionProperty(AbstractTranslatable::class, 'translations'))
            ->isInitialized($article);
    }
}
```

## Operations

GET, POST, PATCH and DELETE work with no other code. This variant has no PUT:
with `standard_put` on, the request fails, and with it off, this transformer
merges like PATCH and keeps the locales that are not in the payload. For a
full replace, use the provider and processor variant.
