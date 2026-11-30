# Query search

`GET /api/v1/queries?search_term=<text>` lists the user's queries whose name or any concept name in the definition contains the text, ignoring case. The web app's Query History search box uses it.

## Why not `name[]` or `definition[]`

- A query's `name` is often just a UUID, so searching it alone is not useful. The text users read ("People who were diagnosed with Type 2 diabetes mellitus") is built by the web app from the concept names in `definition`; the API never stores that sentence.
- `definition[]` through `laravel-search-and-filter` is a plain `LIKE` over the JSON text. The `definition` column has a binary collation, so that match is case-sensitive, and it also matches JSON keys and other values (`category`, `Condition`, concept ids), returning almost every query.

## How it works

`Query::scopeSearchNameOrConcepts` (called from `QueryController@index`) adds one grouped condition:

```sql
name LIKE '%term%'
OR JSON_SEARCH(LOWER(definition), 'one', '%term%', NULL, '$**.name') IS NOT NULL
```

- The term is lowercased in PHP; `LOWER(definition)` makes the JSON side case-insensitive. `name` already has a case-insensitive collation.
- The `$**.name` path searches only string values under a `name` key, at any depth, so nested rule groups match and keys, categories and ids do not.
- The OR is kept in its own group so it never escapes the `user_id` condition.
- `search_term` is validated as `nullable|string|max:255` (`Query::getValidationRules('index')`). An empty term adds no condition.
- `JSON_SEARCH` is MySQL-specific, like the rest of the app's database code.

`name[]` still works as before for any other caller. `download` does not take `search_term`.
