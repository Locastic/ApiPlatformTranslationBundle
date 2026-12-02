---
name: api-translation-resource
description: Create a translatable Doctrine entity for API Platform with locastic/api-platform-translation-bundle, or add a translated field to an existing one. Use when a resource needs text in more than one language, when a new field must have a different value for each locale, or when a translatable entity does not save or return its translations.
---

# Translatable resource

A translatable resource is two Doctrine entities:

- The **translatable** entity (for example `Article`) is the API resource. It
  holds the fields that are the same in all locales, plus a `translations`
  collection.
- The **translation** entity (for example `ArticleTranslation`) holds the
  translated fields and a `locale`. The database has one row for each locale.

The bundle resolves the locale of each request (`?locale=de` or
`Accept-Language`). The translatable entity shows the translated fields in that
locale through virtual getters.

## Procedure: new translatable resource

1. Make sure that `config/packages/api_platform_translation.yaml` exists and
   sets `auto_create_translations: false`. Without this option, a read of a
   missing locale attaches an empty translation, and the next flush can insert
   it. To restrict locales, `framework.enabled_locales` is enough: the bundle
   uses it when its own `enabled_locales` is empty. Set
   `api_platform_translation.enabled_locales` only when the API must accept a
   different list.

   ```yaml
   api_platform_translation:
       auto_create_translations: false
   ```

2. Create the translation entity. Name it after the translatable entity plus
   `Translation`. Extend `AbstractTranslation`. The base class defines the
   `$translatable` and `$locale` properties. Declare them again only to add
   the mapping attributes, and keep their names and `protected` visibility.
   Select the column type of each translated field: `#[ORM\Column]` on a
   string is `VARCHAR(255)`. For long text, use
   `#[ORM\Column(type: Types::TEXT)]` (`Doctrine\DBAL\Types\Types`).

   ```php
   use Doctrine\ORM\Mapping as ORM;
   use Locastic\ApiPlatformTranslationBundle\Model\AbstractTranslation;
   use Locastic\ApiPlatformTranslationBundle\Model\TranslatableInterface;
   use Symfony\Component\Serializer\Attribute\Groups;

   #[ORM\Entity]
   #[ORM\UniqueConstraint(columns: ['translatable_id', 'locale'])]
   class ArticleTranslation extends AbstractTranslation
   {
       #[ORM\Id]
       #[ORM\GeneratedValue]
       #[ORM\Column]
       #[Groups(['translations'])]
       private ?int $id = null;

       #[ORM\ManyToOne(targetEntity: Article::class, inversedBy: 'translations')]
       protected ?TranslatableInterface $translatable = null;

       #[ORM\Column]
       #[Groups(['article_read', 'article_write', 'translations'])]
       private ?string $title = null;

       #[ORM\Column]
       #[Groups(['article_write', 'translations'])]
       protected ?string $locale = null;

       public function getId(): ?int
       {
           return $this->id;
       }

       public function getTitle(): ?string
       {
           return $this->title;
       }

       public function setTitle(string $title): void
       {
           $this->title = $title;
       }
   }
   ```

3. Create the translatable entity, or change the existing entity. Extend
   `AbstractTranslatable`. Map `translations` exactly as shown:
   `mappedBy: 'translatable'`, `indexBy: 'locale'`, `cascade: ['persist']`,
   `orphanRemoval: true`. Implement `createTranslation()`.

   ```php
   use ApiPlatform\Metadata\ApiResource;
   use ApiPlatform\Metadata\Get;
   use ApiPlatform\Metadata\GetCollection;
   use ApiPlatform\Metadata\Patch;
   use ApiPlatform\Metadata\Post;
   use ApiPlatform\Metadata\Put;
   use Doctrine\Common\Collections\Collection;
   use Doctrine\ORM\Mapping as ORM;
   use Locastic\ApiPlatformTranslationBundle\Model\AbstractTranslatable;
   use Locastic\ApiPlatformTranslationBundle\Model\TranslationInterface;
   use Symfony\Component\Serializer\Attribute\Groups;

   #[ORM\Entity]
   #[ApiResource(
       operations: [
           new Get(),
           new GetCollection(),
           new Post(normalizationContext: ['groups' => ['translations']]),
           new Patch(normalizationContext: ['groups' => ['translations']]),
           new Put(
               normalizationContext: ['groups' => ['translations']],
               extraProperties: ['standard_put' => false],
           ),
       ],
       normalizationContext: ['groups' => ['article_read']],
       denormalizationContext: ['groups' => ['article_write']],
       filters: ['translation.groups'],
   )]
   class Article extends AbstractTranslatable
   {
       #[ORM\Id]
       #[ORM\GeneratedValue]
       #[ORM\Column]
       private ?int $id = null;

       #[ORM\OneToMany(
           targetEntity: ArticleTranslation::class,
           mappedBy: 'translatable',
           fetch: 'EXTRA_LAZY',
           indexBy: 'locale',
           cascade: ['persist'],
           orphanRemoval: true,
       )]
       #[Groups(['article_write', 'translations'])]
       protected Collection $translations;

       public function getId(): ?int
       {
           return $this->id;
       }

       #[Groups(['article_read'])]
       public function getTitle(): ?string
       {
           return $this->getTranslation()->getTitle();
       }

       public function setTitle(string $title): void
       {
           $this->getOrCreateTranslation()->setTitle($title);
       }

       protected function createTranslation(): TranslationInterface
       {
           return new ArticleTranslation();
       }
   }
   ```

4. Check the serialization groups. They decide what the API reads and writes:

   | Where | Groups |
   |---|---|
   | `translations` collection | the write group, `translations` |
   | each translated field on the translation entity | the read group, the write group, `translations` |
   | `locale` on the translation entity | the write group, `translations` |
   | `id` on the translation entity | `translations` |
   | virtual getter on the translatable entity | the read group |
   | field on the translatable entity that is the same in all locales (for example `name`) | the read group, the write group, `translations` |

5. Add `'groups' => ['translations']` to the `normalizationContext` of POST,
   PUT and PATCH. Then a write returns all translations. A field that has
   only the read group does not appear in write responses. For this reason,
   the table above gives the `translations` group to the fields that are the
   same in all locales.
6. Add validation. Put `#[Assert\Valid]` on the `translations` collection,
   and constraints such as `#[Assert\NotBlank]` on the translated fields.
   Without `#[Assert\Valid]`, API Platform does not validate the
   translations, and a missing value fails in the database with HTTP 500, not
   with HTTP 422.
7. Keep `filters: ['translation.groups']` on the resource. Then a client can
   request all translations with `?groups[]=translations`.
8. Keep `extraProperties: ['standard_put' => false]` on PUT, or remove the PUT
   operation. With `standard_put` on, a PUT fails with a `LogicException`.
9. Create the database migration the way the project does it (for example
   `bin/console make:migration`). Do the next step only after the schema is
   up to date.
10. Do the checks in "Verify" below.

## Procedure: add a translated field

A translated field needs five members in two classes:

1. On the translation entity: the property with `#[ORM\Column]` (select the
   column type as in step 2), the groups from step 4, the validation from
   step 6, a getter, and a setter.
2. On the translatable entity: a virtual getter with the read group, which
   calls `$this->getTranslation()->getX()`.
3. On the translatable entity: a virtual setter, which calls
   `$this->getOrCreateTranslation()->setX($value)`.
4. Create the database migration. A new column on existing rows must be
   nullable or have a default.
5. Do the checks in "Verify" below.

To move an existing field into the translations, write the migration in
this order: add the column to the translation table, write the old values
into the translation of the default locale (insert that row where a resource
has none), then remove the old column.

## Rules

- Getters call `getTranslation()`. It returns the translation of the request
  locale, or of the fallback locale when the request locale has none. The
  fallback locale is `api_platform_translation.fallback_locale`, or
  `framework.default_locale` when that option is empty.
- Setters call `getOrCreateTranslation()`. It returns the translation of the
  exact locale and creates it when it is missing. Never call
  `getTranslation()` in a setter: it can return the fallback translation, and
  the setter then changes the wrong locale.
- Use PHP attributes. Do not use Doctrine annotations.
- Keep the translations embedded in the resource. Do not make the translation
  entity a separate API resource: the bundle matches submitted translations
  to their rows by locale only when they are embedded objects, not IRIs.
- The unique constraint on (`translatable_id`, `locale`) keeps one
  translation for each resource and locale. The translation filters rely on
  it.

## Verify

The paths below assume the resource at `/articles`. Add the API prefix of
the project, for example `/api/articles`.

1. Run `bin/console doctrine:schema:validate`. The mapping section must be
   correct.
2. Create a resource with two locales:

   ```http
   POST /articles
   Content-Type: application/ld+json

   {"translations": {"en": {"title": "Cat", "locale": "en"}, "de": {"title": "Katze", "locale": "de"}}}
   ```

   The response must contain both entries under `translations`, each with an
   `id`.
3. `GET /articles/{id}?locale=de` must return `"title": "Katze"`.
4. Select a locale that the project accepts but that the resource has no
   translation for, for example `fr`. If `enabled_locales` is set, the locale
   must be in that list: the bundle replaces a locale outside the list with
   the default locale, and the fallback is then not tested.
   `GET /articles/{id}?locale=fr` must return the title of the fallback
   locale, and the database must still have two translation rows for the
   resource.
5. `GET /articles/{id}?groups[]=translations` must return all translations.
6. Edit one locale:

   ```http
   PATCH /articles/{id}
   Content-Type: application/merge-patch+json

   {"translations": {"de": {"title": "Kater", "locale": "de"}}}
   ```

   The `de` translation must keep its `id`, and the `en` translation must stay
   unchanged.

For more about POST, PATCH and PUT payloads, load the skill
`api-translation-writes`. To search or sort by a translated field, load the
skill `api-translation-filters`. When Mate installed the skills, their names
start with `mate-`, for example `mate-api-translation-writes`.
