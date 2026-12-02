---
name: api-translation-filters
description: Add search and sort by translated fields to an API Platform collection with TranslationSearchFilter and TranslationOrderFilter from locastic/api-platform-translation-bundle. Use when clients must filter or order a translatable resource by a field of its translation entity in the requested locale, for example ?title=cat or ?order[title]=asc, or when a filter on translations.title returns matches from other locales.
---

# Search and sort by translated fields

The translated values are on the translation entity, not on the resource. The
bundle has two Doctrine ORM filters that use only the locale of the request
(`?locale=` or `Accept-Language`):

- `TranslationSearchFilter` filters by a translated field.
- `TranslationOrderFilter` sorts by a translated field.

Both filters are experimental. Do not use API Platform's core `SearchFilter`
or `OrderFilter` on `translations.title`: they match the values of every
locale.

## Before you start

The resource must be mapped as the skill `api-translation-resource` shows
(`mate-api-translation-resource` when Mate installed it):

- `translations` is a `OneToMany` with `mappedBy: 'translatable'` and
  `indexBy: 'locale'`.
- The translation entity has a `ManyToOne` `$translatable` with
  `inversedBy: 'translations'`.
- The translation entity has a unique constraint on (`translatable_id`,
  `locale`).

The filters rely on one translation for each resource and locale. Without the
bidirectional mapping, the filters still work, but they use a slower join on
the `translations` association.

## Procedure

1. Add the filters to the resource class. Give the fields of the translation
   entity by their bare name: `title`, not `translations.title`.

   ```php
   use ApiPlatform\Metadata\ApiFilter;
   use Locastic\ApiPlatformTranslationBundle\Doctrine\Orm\Filter\TranslationOrderFilter;
   use Locastic\ApiPlatformTranslationBundle\Doctrine\Orm\Filter\TranslationSearchFilter;

   #[ApiResource]
   #[ApiFilter(TranslationSearchFilter::class, properties: ['title' => 'ipartial'])]
   #[ApiFilter(TranslationOrderFilter::class, properties: ['title'])]
   class Article extends AbstractTranslatable
   {
       // ...
   }
   ```

   If the API resource is a DTO class, put the `#[ApiFilter]` attributes on
   the DTO class.

2. Select the search strategy for each field:

   | Strategy | Matches |
   |---|---|
   | `exact` (the default) | the whole value. Several values (`?title[]=a&title[]=b`) become an `IN` clause. |
   | `partial` | the value anywhere in the field |
   | `start` | the start of the field |
   | `end` | the end of the field |
   | `word_start` | the start of any word in the field |

   Add the prefix `i` (for example `ipartial`) for a match that ignores case.
   The filter matches `%` and `_` in a searched value as literal characters.

3. For the order filter, give a default direction in `properties` if the
   collection must be sorted when the request has no `order` parameter, for
   example `properties: ['title' => 'DESC']`. To change the parameter name,
   add `arguments: ['orderParameterName' => 'sort']`.

4. Add indexes to the translation entity for large collections:

   ```php
   #[ORM\Entity]
   #[ORM\UniqueConstraint(columns: ['translatable_id', 'locale'])]
   #[ORM\Index(columns: ['locale', 'title'])]
   class ArticleTranslation extends AbstractTranslation
   ```

   - The index on (`locale`, field) serves `exact` and `start`.
   - `partial`, `end`, `word_start` and every `i` strategy cannot use a plain
     index. On PostgreSQL, use a `pg_trgm` index on `LOWER(title)`.

5. Create the database migration the way the project does it.
6. Do the checks in "Verify" below.

If you omit `properties`, the filter enables every field of the translation
entity, except its id and `locale`. Give the list of fields explicitly.

## Service declaration

To declare a filter in YAML or PHP service configuration instead of the
attribute, define a child service of one of these abstract services, pass
`$properties`, and tag it `api_platform.filter`:

- `locastic_api_platform_translation.doctrine.orm.filter.translation_search`
- `locastic_api_platform_translation.doctrine.orm.filter.translation_order`

Then add the service ID to the `filters` of the resource.

## What the filters do not do

- They do not use the fallback locale. A resource that has no `de`
  translation does not match a `de` search by its fallback value.
- The order filter keeps resources that have no translation in the request
  locale. The database puts them first or last (its null ordering).
- Sorting joins the translation of every resource in the filtered collection
  before the page is cut. The cost grows with the size of the collection.
  Measure it on real data before you allow sorting on a very large collection
  without other filters.

## Verify

The paths below assume the resource at `/articles`. Add the API prefix of
the project, for example `/api/articles`.

Create resources with `en` and `de` translations whose titles differ, for
example `Cat` / `Katze` and `Dog` / `Hund`. Then:

1. `GET /articles?locale=de&title=katz` must return only the resource with
   `Katze`.
2. `GET /articles?locale=en&title=katz` must return no resource.
3. `GET /articles?locale=de&order[title]=asc` must return `Hund` before
   `Katze`.
4. `GET /articles?locale=de&title=katz&groups[]=translations` must return the
   resource with all its translations, not only `de`.
