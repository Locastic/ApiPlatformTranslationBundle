## locastic/api-platform-translation-bundle

Entity translations for API Platform and Doctrine ORM: one translation row for
each locale, with the locale resolved from each request. This extension has no
Mate tools. Its skills hold the complete setup, payloads and checks, so load
the skill for your task:

| Task | Skill |
|---|---|
| Make an entity translatable, or add a translated field | `api-translation-resource` |
| Search or sort a collection by a translated field | `api-translation-filters` |
| Send, edit or replace translations through the API (POST, PATCH, PUT) | `api-translation-writes` |
| Use a DTO class as the API resource of a translatable entity | `api-translation-dto` |

Installed skill names start with `mate-`.

### Rules

- Virtual getters on the translatable delegate to getTranslation(), which resolves the current locale and falls back to the fallback locale; virtual setters delegate to getOrCreateTranslation(), which targets the exact locale and creates the translation when missing.
- Set auto_create_translations: false so reads never write to the database; the default (true) keeps the legacy behavior where getTranslation() attaches an empty translation for a missing locale, which cascade persist can insert on the next flush. The default flips to false in 3.0.
- Prefer PATCH (application/merge-patch+json) for editing translations: it updates only the submitted locales. PUT is a full replace and removes locales absent from the payload.
- With a DTO as the API resource (stateOptions: new Options(entityClass: ...)), reads need nothing extra, but the bundle does not match submitted translations to their existing rows: in your state processor, call getOrCreateTranslation($locale) on the managed entity for each submitted locale (or match by locale in an Object Mapper transformer). The 'translation.groups' filter and the 'translations' group do not apply to a DTO; expose the translations as a DTO property keyed by locale.
