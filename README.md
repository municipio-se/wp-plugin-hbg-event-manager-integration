# HBG Event Manager Integration

This plugin is a [Municipio LTS](https://github.com/municipio-se/municipio-lts)
version of Helsingborg stad's
[API Event Manager Integration plugin](https://github.com/helsingborg-stad/api-event-manager-integration).

## Fork Base

This LTS fork is based on upstream tag
[`2.0.18`](https://github.com/helsingborg-stad/api-event-manager-integration/tree/2.0.18),
commit
[`abb5c2c4`](https://github.com/helsingborg-stad/api-event-manager-integration/commit/abb5c2c4c9efa53e44af97e130cde148907203a4).

## Typesense event import (opt in)

The legacy API remains the default. Enable the new reader in site code, with the
key supplied by the server environment (never browser code or Git):

```php
add_filter("EventManagerIntegration/typesense", static function () {
  return [
    "endpoint" =>
      "https://events.municipio.tech/collections/Event/documents/search",
    "api_key" => getenv("HBG_EVENTS_API_KEY") ?: "",
    "legacy_api_url" => "https://api.helsingborg.se/event/json/wp/v2",
  ];
});
```

Keep the existing API URL and selected publishing groups in site options.
`legacy_api_url` explicitly authorizes adopting IDs from that old source; omit
it for an independent source. Test in an isolated LTS copy before activation.
Removing the filter restores the legacy importer, including its original cleanup
behavior. This is not a database rollback.

The adapter preserves fields absent from the transformer and does not delete
missing events or run global expiry cleanup. Unsupported geographic, internal,
category/tag or multilingual selections and unexpanded recurring schedules stop
the import. It does not replace event submission or editorial tools. The
occasions table must use InnoDB so a failed replacement can roll back.

Run the offline regression checks with `php tests/typesense.php`. The same
command accepts a decoded database snapshot and a JSON array of schema events as
two optional file arguments for the Höör comparison. These private fixtures must
stay outside Git. Tests simulate WordPress persistence; a real WordPress import,
media download and frontend check remain separate deployment gates.
