<?php

// Standalone WordPress boundary simulation. No WordPress bootstrap, network or database.
foreach (
    [
        "TypesenseClient",
        "SchemaEventMapper",
        "TypesenseImport",
        "WordPressEventStore",
    ]
    as $class
) {
    require_once dirname(__DIR__) . "/source/php/Import/" . $class . ".php";
}

use EventManagerIntegration\Import\SchemaEventMapper;
use EventManagerIntegration\Import\TypesenseClient;
use EventManagerIntegration\Import\TypesenseImport;
use EventManagerIntegration\Import\WordPressEventStore;

const ARRAY_A = "ARRAY_A";
class WP_Error {}
$checks = 0;
function check($condition, string $message): void
{
    global $checks;
    $checks++;
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
function fails(callable $call, string $message): void
{
    try {
        $call();
    } catch (RuntimeException $error) {
        check(true, $message);
        return;
    }
    throw new RuntimeException($message);
}
function is_wp_error($value)
{
    return $value instanceof WP_Error;
}
function wp_slash($value)
{
    return $value;
}
function maybe_unserialize($value)
{
    return $value;
}
function maybe_serialize($value)
{
    return is_array($value) ? serialize($value) : $value;
}
function get_post_stati()
{
    return ["publish", "draft", "pending", "private", "future", "trash"];
}
function get_posts($query)
{
    $posts = [];
    foreach ($GLOBALS["records"] as $id => $record) {
        foreach ($query["meta_query"] as $clause) {
            if (
                is_array($clause) &&
                isset($record["meta"][$clause["key"]]) &&
                (string) $record["meta"][$clause["key"]] ===
                    (string) $clause["value"]
            ) {
                $posts[] = (object) [
                    "ID" => $id,
                    "post_status" => $record["status"],
                ];
                break;
            }
        }
    }
    return array_slice($posts, 0, $query["posts_per_page"]);
}
function get_post_meta($id, $key = null, $single = false)
{
    $meta = $GLOBALS["records"][$id]["meta"] ?? [];
    return $key === null ? array_map(fn($v) => [$v], $meta) : $meta[$key] ?? "";
}
function update_post_meta($id, $key, $value)
{
    if (($GLOBALS["fail_meta"] ?? "") === $key) {
        return false;
    }
    $GLOBALS["records"][$id]["meta"][$key] = $value;
    return true;
}
function wp_update_post($post, $error)
{
    $id = $post["ID"];
    $GLOBALS["records"][$id]["post"] = array_replace(
        $GLOBALS["records"][$id]["post"],
        $post,
    );
    $GLOBALS["records"][$id]["status"] = $post["post_status"];
    foreach ($post["meta_input"] as $k => $v) {
        update_post_meta($id, $k, $v);
    }
    return $id;
}
function wp_insert_post($post, $error)
{
    $id = max(array_keys($GLOBALS["records"]) ?: [0]) + 1;
    $GLOBALS["records"][$id] = [
        "id" => $id,
        "post" => [],
        "status" => $post["post_status"],
        "meta" => [],
    ];
    return wp_update_post($post + ["ID" => $id], $error);
}
function wp_set_object_terms($id, $terms, $taxonomy, $append)
{
    if (!empty($GLOBALS["fail_terms"])) {
        return new WP_Error();
    }
    $GLOBALS["records"][$id]["terms"][$taxonomy] = $terms;
    return [];
}
function media_sideload_image($url, $id, $description, $return)
{
    $GLOBALS["image_calls"]++;
    return !empty($GLOBALS["fail_image"]) ? new WP_Error() : 1000000 + $id;
}
function set_post_thumbnail($id, $attachment)
{
    $GLOBALS["records"][$id]["meta"]["_thumbnail_id"] = $attachment;
    return true;
}
function wp_remote_get($url, $args)
{
    check(
        ($args["redirection"] ?? null) === 0 && $args["sslverify"] === true,
        "Credential transport restrictions",
    );
    check(
        isset($args["headers"]["X-TYPESENSE-API-KEY"]) &&
            !str_contains($url, "test-secret"),
        "Key only in header",
    );
    $GLOBALS["requests"][] = $url;
    return array_shift($GLOBALS["responses"]);
}
function wp_remote_retrieve_response_code($response)
{
    return $response["status"] ?? 0;
}
function wp_remote_retrieve_body($response)
{
    return json_encode($response["body"] ?? null);
}
function wp_timezone()
{
    return new DateTimeZone("Europe/Stockholm");
}
function absint($value)
{
    return abs((int) $value);
}
function get_field($name, $where)
{
    return $GLOBALS["options"][$name] ?? false;
}
function is_plugin_active($name)
{
    return false;
}
function apply_filters($name, $value)
{
    return $GLOBALS["schema_config"] ?? $value;
}
function do_action(...$args)
{
    $GLOBALS["actions"][] = $args;
}
function kses_remove_filters()
{
    throw new RuntimeException("legacy-path");
}

class MemoryDatabase
{
    public $prefix = "test_";
    public $last_error = "";
    public $insert_id = 0;
    public $rows = [];
    public $failInsert = false;
    public $failDelete = false;
    public $lockAvailable = true;
    public $engine = "InnoDB";
    private $backup;
    public function prepare($sql, $value)
    {
        return str_replace(
            ["%d", "%s"],
            [(string) $value, "'" . $value . "'"],
            $sql,
        );
    }
    public function get_var($sql)
    {
        return str_contains($sql, "GET_LOCK") && !$this->lockAvailable
            ? "0"
            : "1";
    }
    public function get_row($sql)
    {
        return (object) ["Engine" => $this->engine];
    }
    public function get_results($sql, $format)
    {
        preg_match("/event_id = (\d+)/", $sql, $matches);
        return array_values(
            array_filter(
                $this->rows,
                fn($row) => $row["event_id"] === (int) $matches[1],
            ),
        );
    }
    public function get_col($sql)
    {
        return array_column($this->get_results($sql, ARRAY_A), "ID");
    }
    public function insert($table, $row)
    {
        if ($this->failInsert) {
            return false;
        }
        $this->insert_id++;
        $this->rows[$this->insert_id] = $row + ["ID" => $this->insert_id];
        return 1;
    }
    public function delete($table, $where, $format)
    {
        if ($this->failDelete) {
            return false;
        }
        $this->rows = array_filter(
            $this->rows,
            fn($row) => $row["event_id"] !== $where["event_id"],
        );
        return 1;
    }
    public function query($sql)
    {
        if ($sql === "START TRANSACTION") {
            $this->backup = $this->rows;
        }
        if ($sql === "ROLLBACK") {
            $this->rows = $this->backup;
        }
        return 1;
    }
}
function resetStore(): void
{
    $GLOBALS["records"] = [];
    $GLOBALS["wpdb"] = new MemoryDatabase();
    $GLOBALS["image_calls"] = 0;
    $GLOBALS["fail_image"] = false;
    $GLOBALS["fail_meta"] = "";
    $GLOBALS["fail_terms"] = false;
    $GLOBALS["requests"] = [];
}
resetStore();
$config = [
    "endpoint" =>
        "https://events.example.test/collections/Event/documents/search",
    "legacy_api_url" => "https://legacy.example.test/wp/v2",
    "groups" => ["Test kommun"],
    "post_status" => "publish",
];
$mapper = new SchemaEventMapper(wp_timezone());
$import = new TypesenseImport();
$store = new WordPressEventStore();
$document = [
    "@id" => "L42",
    "@type" => "Event",
    "name" => "Test &amp; prov",
    "x-created-by" => "municipio://schema.org-transformer/wp-legacy",
    "description" => ["Innehåll"],
    "eventStatus" => "https://schema.org/EventScheduled",
    "keywords" => [
        [
            "name" => "Test kommun",
            "inDefinedTermSet" => ["name" => "user_groups"],
        ],
    ],
    "eventSchedule" => [
        ["startDate" => "2026-12-14 10:00", "endDate" => "2026-12-14 11:00"],
    ],
    "image" => [["url" => "https://example.test/image.jpg"]],
    "organizer" => [["name" => "Test", "email" => "test@example.test"]],
    "offers" => [["url" => "https://example.test/tickets"]],
];
$plan = fn($docs) => $import->plan(
    $docs,
    $config,
    "2026-12-11",
    "2027-08-18",
    $mapper,
    $store,
);
$plans = $plan([$document]);
check($plans[0]["action"] === "create", "First import creates");
check(
    $plans[0]["meta"]["organizers"][0]["organizer_email"] ===
        "test@example.test",
    "Legacy organizer field names",
);
check(
    $plans[0]["meta"]["booking_link"] === "https://example.test/tickets",
    "Offer booking URL",
);
$store->save($plans[0]);
$plans = $plan([$document]);
check(
    $plans[0]["action"] === "unchanged",
    "Second identical import is a no-op",
);
check(
    count($wpdb->rows) === 1 && $image_calls === 1,
    "No duplicate occasions or images",
);
$records[1]["post"]["post_name"] = "existing-slug";
$records[1]["status"] = "private";
$records[1]["meta"]["contact_email"] = "keep@example.test";
$records[1]["meta"]["facebook"] = "https://example.test/keep";
$records[1]["meta"]["additional_locations"] = [["title" => "Extra place"]];
$changed = $document;
$changed["name"] = "Changed title";
$changed["eventStatus"] = "https://schema.org/EventCancelled";
$store->save($plan([$changed])[0]);
check(
    $records[1]["post"]["post_name"] === "existing-slug" &&
        $records[1]["status"] === "private",
    "Preserve slug and private status",
);
check(
    $records[1]["meta"]["contact_email"] === "keep@example.test" &&
        count($records[1]["meta"]["additional_locations"]) === 1,
    "Retain missing metadata",
);
check(
    array_values($wpdb->rows)[0]["status"] === "cancelled",
    "Cancellation mapping",
);
check($image_calls === 1, "No image redownload when URL unchanged");
check($plan([]) === [] && count($records) >= 1, "Empty source does not delete");
$past = $document;
$past["eventSchedule"][0] = [
    "startDate" => "2026-11-01 10:00",
    "endDate" => "2026-11-01 11:00",
];
check($plan([$past]) === [], "Past events filtered");
$wrongGroup = $document;
$wrongGroup["keywords"][0]["inDefinedTermSet"]["name"] = "event_categories";
check(
    $plan([$wrongGroup]) === [],
    "Category name cannot impersonate publishing group",
);
fails(fn() => $plan([$document, $document]), "Duplicate source IDs rejected");
$bad = $document;
$bad["eventSchedule"][0]["startDate"] = "2026-02-30 10:00";
fails(fn() => $plan([$bad]), "Invalid date rejected");
$bad = $document;
$bad["eventSchedule"][0]["repeatFrequency"] = "P1W";
fails(fn() => $plan([$bad]), "Unexpanded recurrence rejected");
$zoned = $document;
$zoned["eventSchedule"][0] = [
    "startDate" => "2026-12-14T09:00:00Z",
    "endDate" => "2026-12-14T10:00:00Z",
];
check(
    $plan([$zoned])[0]["meta"]["occasions_complete"][0]["start_date"] ===
        "2026-12-14 10:00:00",
    "Explicit timezone converted",
);
$records[1]["status"] = "trash";
check(
    $plan([$document])[0]["action"] === "retain-trash",
    "Trashed events not resurrected",
);
$records[2] = $records[1];
fails(fn() => $plan([$document]), "Ambiguous local IDs rejected");
unset($records[2]);
$records[1]["status"] = "publish";
$before = $wpdb->rows;
$wpdb->failInsert = true;
fails(fn() => $store->save($plan([$document])[0]), "Insert failure surfaced");
check($wpdb->rows === $before, "Old occasions survive failed insert");
$wpdb->failInsert = false;
$wpdb->failDelete = true;
fails(fn() => $store->save($plan([$document])[0]), "Delete failure surfaced");
check($wpdb->rows === $before, "Old occasions survive failed delete");
$wpdb->failDelete = false;
$wpdb->engine = "MyISAM";
fails(
    fn() => (new WordPressEventStore())->save($plan([$document])[0]),
    "Nontransactional table rejected",
);
$wpdb->engine = "InnoDB";
$fail_image = true;
$changed["image"][0]["url"] = "https://example.test/new.jpg";
$oldHash = $records[1]["meta"]["_event_manager_schema_hash"];
fails(fn() => $store->save($plan([$changed])[0]), "Image failure surfaced");
check(
    $records[1]["meta"]["_event_manager_schema_hash"] === $oldHash,
    "Failed import not marked complete",
);
$fail_image = false;
$fail_terms = true;
fails(fn() => $store->save($plan([$changed])[0]), "Taxonomy failure surfaced");
$fail_terms = false;
$wpdb->lockAvailable = false;
fails(fn() => $store->lock(), "Concurrent import rejected");
$wpdb->lockAvailable = true;
$client = new TypesenseClient();
$response = fn($hits, $found, $extra = []) => [
    "status" => 200,
    "body" =>
        [
            "hits" => array_map(fn($d) => ["document" => $d], $hits),
            "found" => $found,
        ] + $extra,
];
$second = $document;
$second["@id"] = "L43";
$responses = [$response([$document], 2), $response([$second], 2)];
check(
    count(
        $client->fetch($config["endpoint"], "test-secret", ["Test kommun"]),
    ) === 2,
    "Pagination complete",
);
check(str_contains($requests[1], "page=2"), "Second page requested");
$responses = [$response([], 0)];
check(
    $client->fetch($config["endpoint"], "test-secret", ["Test kommun"]) === [],
    "Valid empty result",
);
foreach (
    [
        ["status" => 401],
        ["status" => 503],
        $response([], 1),
        $response([], 0, ["search_cutoff" => true]),
    ]
    as $badResponse
) {
    $responses = [$badResponse];
    fails(
        fn() => $client->fetch($config["endpoint"], "test-secret", [
            "Test kommun",
        ]),
        "Invalid API response rejected",
    );
}
$responses = [$response([$document], 2), $response([$document], 2)];
fails(
    fn() => $client->fetch($config["endpoint"], "test-secret", ["Test kommun"]),
    "Duplicate page rejected",
);
$responses = [$response([$document], 2), $response([$second], 3)];
fails(
    fn() => $client->fetch($config["endpoint"], "test-secret", ["Test kommun"]),
    "Changing total rejected",
);
fails(
    fn() => $client->fetch(
        "http://example.test/documents/search",
        "test-secret",
        ["Test kommun"],
    ),
    "HTTPS required",
);
fails(
    fn() => $client->fetch($config["endpoint"], "test-secret", []),
    "Unscoped import rejected",
);

// Both cron and the manual button construct this parser. Verify the default path
// reaches the original implementation, while opt-in failure never falls back to it.
require_once dirname(__DIR__) . "/source/php/Parser.php";
require_once dirname(__DIR__) . "/source/php/Parser/EventManagerApi.php";
try {
    new EventManagerIntegration\Parser\EventManagerApi(
        "https://legacy.example.test",
    );
    check(false, "Legacy path should reach sentinel");
} catch (RuntimeException $error) {
    check(
        $error->getMessage() === "legacy-path",
        "Default retains legacy importer",
    );
}
$schema_config = [];
$parser = new EventManagerIntegration\Parser\EventManagerApi(
    "https://legacy.example.test",
);
check(
    isset($parser->getCreatedData()["error"]),
    "New-source errors surfaced without fallback",
);
$options = [
    "event_api_url" => $config["legacy_api_url"],
    "event_filter_group" => [(object) ["name" => "Test kommun"]],
    "days_ahead" => 250,
];
$schema_config = $config + ["api_key" => "test-secret"];
$responses = [$response([], 0)];
$parser = new EventManagerIntegration\Parser\EventManagerApi(
    "https://legacy.example.test",
);
check(
    !isset($parser->getCreatedData()["error"]),
    "Opt-in empty result succeeds without legacy cleanup",
);
$schema_config["legacy_api_url"] = "https://another-source.example.test";
$parser = new EventManagerIntegration\Parser\EventManagerApi(
    "https://legacy.example.test",
);
check(isset($parser->getCreatedData()["error"]), "Source mismatch rejected");
$schema_config["legacy_api_url"] = $config["legacy_api_url"];
$options["event_filter_cat"] = "Music";
$parser = new EventManagerIntegration\Parser\EventManagerApi(
    "https://legacy.example.test",
);
check(
    isset($parser->getCreatedData()["error"]),
    "Unsupported selection rejected",
);
unset($schema_config);

// Private snapshots are supplied locally, never committed as test fixtures.
if (isset($argv[1], $argv[2])) {
    resetStore();
    $rows = json_decode(
        file_get_contents($argv[1]),
        true,
        512,
        JSON_THROW_ON_ERROR,
    );
    $documents = json_decode(
        file_get_contents($argv[2]),
        true,
        512,
        JSON_THROW_ON_ERROR,
    );
    foreach ($rows as $row) {
        if ($row["kind"] === "post" && $row["type"] === "event") {
            $records[$row["id"]] = [
                "id" => $row["id"],
                "status" => $row["status"],
                "meta" => [],
                "post" => [
                    "post_title" => $row["title"],
                    "post_content" => $row["content"],
                    "post_name" => $row["slug"],
                ],
            ];
        }
    }
    foreach ($rows as $row) {
        if ($row["kind"] === "meta" && isset($records[$row["postId"]])) {
            $records[$row["postId"]]["meta"][$row["key"]] = $row["value"];
        }
        if ($row["kind"] === "occasion") {
            $wpdb->insert("", [
                "event_id" => $row["eventId"],
                "start_date" => $row["start"],
                "end_date" => $row["end"],
                "status" => $row["status"],
                "door_time" => null,
                "exception_information" => $row["exception"],
                "content_mode" => $row["contentMode"],
                "content" => $row["content"],
                "location_mode" => $row["locationMode"],
                "location" => $row["location"],
                "booking_link" => $row["bookingLink"],
            ]);
        }
    }
    $config["groups"] = [
        "Höörs kommun",
        "Kultur och fritid",
        "Samhällsbyggnadssektor",
    ];
    $original = $records;
    $originalOccasions = $wpdb->rows;
    $plans = $import->plan(
        $documents,
        $config,
        "2026-12-11",
        "2027-08-18",
        $mapper,
        $store,
    );
    check(count($plans) === 12, "Snapshot matches 12 events");
    check(
        array_sum(
            array_map(
                fn($p) => count($p["meta"]["occasions_complete"]),
                $plans,
            ),
        ) === 15,
        "Snapshot matches 15 occasions",
    );
    foreach ($plans as $item) {
        $id = $item["postId"];
        check(
            $id !== null && $item["action"] === "update",
            "Snapshot reuses existing post",
        );
        check(
            $item["post"]["post_title"] ===
                $original[$id]["post"]["post_title"],
            "Snapshot title matches",
        );
        check(
            $item["post"]["post_content"] ===
                $original[$id]["post"]["post_content"],
            "Snapshot content matches",
        );
        $oldDates = array_map(
            fn($r) => [$r["start_date"], $r["end_date"]],
            array_values(
                array_filter(
                    $originalOccasions,
                    fn($r) => $r["event_id"] === $id,
                ),
            ),
        );
        $newDates = array_map(
            fn($r) => [$r["start_date"], $r["end_date"]],
            $item["meta"]["occasions_complete"],
        );
        sort($oldDates);
        sort($newDates);
        check($oldDates === $newDates, "Snapshot occasion dates match exactly");
        check(
            ($item["meta"]["location"]["title"] ?? null) ===
                ($original[$id]["meta"]["location"]["title"] ?? null),
            "Snapshot main location matches",
        );
        $oldOrganizers = array_column(
            $original[$id]["meta"]["organizers"] ?? [],
            "organizer",
        );
        $newOrganizers = array_column(
            $item["meta"]["organizers"] ?? [],
            "organizer",
        );
        sort($oldOrganizers);
        sort($newOrganizers);
        check($oldOrganizers === $newOrganizers, "Snapshot organizers match");
        $store->save($item);
        check(
            $records[$id]["post"]["post_name"] ===
                $original[$id]["post"]["post_name"],
            "Snapshot slug preserved",
        );
        check(
            $records[$id]["status"] === $original[$id]["status"],
            "Snapshot status preserved",
        );
        foreach (
            [
                "contact_email",
                "contact_phone",
                "contact_information",
                "facebook",
                "additional_locations",
                "last_update",
                "lang",
                "translations",
                "price_range",
            ]
            as $key
        ) {
            check(
                ($records[$id]["meta"][$key] ?? null) ===
                    ($original[$id]["meta"][$key] ?? null),
                "Snapshot legacy enrichment preserved: " . $key,
            );
        }
    }
    foreach ([92900, 92902] as $id) {
        check($records[$id] === $original[$id], "Missing gympa retained");
        check(
            array_values(
                array_filter($wpdb->rows, fn($r) => $r["event_id"] === $id),
            ) ===
                array_values(
                    array_filter(
                        $originalOccasions,
                        fn($r) => $r["event_id"] === $id,
                    ),
                ),
            "Missing gympa occasions retained",
        );
    }
    $secondPlans = $import->plan(
        $documents,
        $config,
        "2026-12-11",
        "2027-08-18",
        $mapper,
        $store,
    );
    check(
        count(
            array_filter($secondPlans, fn($p) => $p["action"] === "unchanged"),
        ) === 12,
        "Snapshot repeated import has no changes",
    );
    check(count($wpdb->rows) === 17, "Snapshot keeps exactly 17 occasions");
    $matched = array_column($plans, "postId");
    $untouched = array_diff_key($original, array_flip($matched));
    check(
        array_intersect_key($records, $untouched) === $untouched,
        "All unmatched and historical posts remain unchanged",
    );
    echo "Snapshot: 12 existing events, 15 mapped occasions, 2 missing events retained; second run unchanged.\n";
}
echo "Passed $checks checks. No network or database used.\n";
