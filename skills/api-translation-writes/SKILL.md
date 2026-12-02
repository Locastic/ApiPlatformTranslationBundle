---
name: api-translation-writes
description: Send translations of a translatable API Platform resource through HTTP with locastic/api-platform-translation-bundle - create with POST, edit some locales with PATCH, replace all with PUT - and read one or all locales. Use when you write client code, API tests, HTTP fixtures or API documentation for a translatable resource, or when a PUT fails, removes translations or creates duplicate translation rows.
---

# Write and read translations through the API

The resource embeds its translations as an object keyed by locale. The bundle
matches each submitted locale to the existing translation row of that locale
and updates the row in place. The row keeps its `id`.

The examples assume the resource at `/articles`. Add the API prefix of the
project, for example `/api/articles`.

## Payload shape

`translations` is an object keyed by locale. The key sets the locale of each
entry, so an entry needs no `locale` field. If an entry has one, the key wins:

```json
{
    "translations": {
        "en": {"title": "Cat"},
        "de": {"title": "Katze"}
    }
}
```

- Do not send `translations` as a list of IRIs or mix IRIs and objects. The
  bundle matches only embedded objects. API Platform handles other shapes,
  without the match by locale.
- Fields that are the same in all locales go next to `translations`, at the
  top level.

## Create: POST

```http
POST /articles
Content-Type: application/ld+json

{"translations": {"en": {"title": "Cat"}, "de": {"title": "Katze"}}}
```

## Edit some locales: PATCH (recommended)

PATCH updates the submitted locales and keeps all other locales unchanged. It
needs no `id`.

```http
PATCH /articles/1
Content-Type: application/merge-patch+json

{"translations": {"de": {"title": "Kater"}}}
```

- A locale that the resource does not have yet is created.
- Use the content type `application/merge-patch+json`.

## Replace all: PUT

PUT is a full replace. The bundle removes every locale that is not in the
payload. It matches the other locales to their rows, so the rows keep their
ids, and the payload needs no `id`:

```http
PUT /articles/1
Content-Type: application/ld+json

{"translations": {"en": {"title": "Cat"}, "de": {"title": "Kater"}}}
```

PUT works only when API Platform's `standard_put` is off for the operation:

```php
new Put(extraProperties: ['standard_put' => false])
```

or for the whole API:

```yaml
api_platform:
    defaults:
        extra_properties:
            standard_put: false
```

With `standard_put` on, the request fails with HTTP 500. The bundle throws a
`LogicException` whose message starts with "PUT operations on translatable
resources require standard_put to be disabled" (the response shows it in
debug mode). Turn `standard_put` off, or use PATCH.

To remove one locale, send a PUT without that locale.

## Read

- One locale: `GET /articles/1?locale=de`, or the header
  `Accept-Language: de`. The translated fields show the `de` values. When the
  resource has no `de` translation, they show the values of the fallback
  locale.
- All locales: `GET /articles/1?groups[]=translations`. This needs
  `filters: ['translation.groups']` on the resource.
- If the project sets `enabled_locales` (in `framework` or in
  `api_platform_translation`), a locale that is not in the list falls back to
  the default locale.
- A write returns all translations only when the operation has
  `'groups' => ['translations']` in its `normalizationContext`.

## Rules

- Prefer PATCH for edits. Use PUT only when the client sends the complete
  resource and wants the missing locales removed.
- Never send a PUT with only the changed locale. PUT removes all other
  locales.

## Verify

After a write, read the resource with `?groups[]=translations` and check:

1. Every submitted locale has the submitted values.
2. An updated locale keeps its `id`.
3. After PATCH, the locales that were not in the payload are unchanged.
4. After PUT, only the locales in the payload remain.
