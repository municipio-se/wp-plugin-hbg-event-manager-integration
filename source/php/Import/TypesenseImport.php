<?php

namespace EventManagerIntegration\Import;

class TypesenseImport
{
    public function run(array $config): int
    {
        $config = $this->configuration($config);
        $mapper = new SchemaEventMapper(wp_timezone());
        $store = new WordPressEventStore();
        $store->lock();
        try {
            $documents = (new TypesenseClient())->fetch(
                $config["endpoint"],
                $config["api_key"],
                $config["groups"],
            );
            $today = new \DateTimeImmutable("today", wp_timezone());
            $days = absint(get_field("days_ahead", "options")) ?: 30;
            $plans = $this->plan(
                $documents,
                $config,
                $today->format("Y-m-d"),
                $today->modify("+" . $days . " days")->format("Y-m-d"),
                $mapper,
                $store,
            );
            $created = 0;
            foreach ($plans as $plan) {
                if (
                    $plan["action"] !== "unchanged" &&
                    $plan["action"] !== "retain-trash"
                ) {
                    $store->save($plan);
                    $created += $plan["action"] === "create" ? 1 : 0;
                }
            }
            // Deliberately no missing-source deletion or global expiry cleanup. Missing data
            // is not a tombstone; legacy/private events and other sources must remain intact.
            return $created;
        } finally {
            $store->unlock();
        }
    }

    /** Complete validation/planning precedes writes; also usable without booting WordPress. */
    public function plan(
        array $documents,
        array $config,
        string $from,
        string $to,
        SchemaEventMapper $mapper,
        $store,
    ): array {
        $plans = [];
        $seen = [];
        $targets = [];
        foreach ($documents as $document) {
            $mapped = $mapper->map($document, $config["groups"], $from, $to);
            if ($mapped === null) {
                continue;
            }
            $identity =
                rtrim($config["endpoint"], "/") . "#" . $mapped["sourceId"];
            if (empty($config["legacy_api_url"])) {
                $mapped["legacyId"] = null;
            }
            if (isset($seen[$identity])) {
                throw new \RuntimeException("Duplicate event identity.");
            }
            $seen[$identity] = true;
            $existing = $store->find(
                $identity,
                !empty($config["legacy_api_url"]) ? $mapped["legacyId"] : null,
            );
            if ($existing && isset($targets[$existing["id"]])) {
                throw new \RuntimeException(
                    "Multiple source events match one local post.",
                );
            }
            if ($existing) {
                $targets[$existing["id"]] = true;
            }
            $mapped = $mapper->merge(
                $mapped,
                $existing["meta"] ?? [],
                $existing["occasions"] ?? [],
            );
            $mapped["identity"] = $identity;
            $mapped["postId"] = $existing["id"] ?? null;
            $mapped["post"]["post_status"] =
                $existing["status"] ?? ($config["post_status"] ?? "draft");
            // Existing slugs and publication dates are deliberately absent from the write payload.
            if (
                !$existing &&
                isset($config["unpublish_limit"]) &&
                $config["unpublish_limit"] >= 0
            ) {
                foreach ($mapped["meta"]["occasions_complete"] as $occasion) {
                    if (
                        (new \DateTimeImmutable($occasion["end_date"]))->diff(
                            new \DateTimeImmutable($occasion["start_date"]),
                        )->days > $config["unpublish_limit"]
                    ) {
                        $mapped["post"]["post_status"] = "draft";
                    }
                }
            }
            $mapped["hash"] = hash(
                "sha256",
                json_encode(
                    [$mapped["post"], $mapped["meta"], $mapped["image"]],
                    JSON_THROW_ON_ERROR,
                ),
            );
            $mapped["action"] = !$existing
                ? "create"
                : (($existing["meta"]["_event_manager_schema_hash"] ?? "") ===
                $mapped["hash"]
                    ? "unchanged"
                    : "update");
            if (($existing["status"] ?? "") === "trash") {
                $mapped["action"] = "retain-trash";
            }
            $plans[] = $mapped;
        }
        return $plans;
    }

    private function configuration(array $config): array
    {
        foreach (["endpoint", "api_key"] as $field) {
            if (empty($config[$field]) || !is_string($config[$field])) {
                throw new \RuntimeException(
                    "Missing Typesense configuration: " . $field,
                );
            }
        }
        // Adopting numeric IDs is only safe against the explicitly identified old source.
        if (
            !empty($config["legacy_api_url"]) &&
            rtrim($config["legacy_api_url"], "/") !==
                rtrim((string) get_field("event_api_url", "option"), "/")
        ) {
            throw new \RuntimeException(
                "Legacy source does not match; refusing to adopt existing event IDs.",
            );
        }
        if (
            in_array(
                get_field("event_import_from_location", "option"),
                ["point", "area"],
                true,
            ) ||
            get_field("event_internal_events", "option") ||
            get_field("event_filter_cat", "options") ||
            get_field("event_filter_tag", "options") ||
            is_plugin_active("polylang-pro/polylang.php")
        ) {
            throw new \RuntimeException(
                "Typesense import does not yet support geographic, internal, taxonomy or multilingual selections.",
            );
        }
        // Reuse the site's selected groups, never silently widen to the whole collection.
        $groups = get_field("event_filter_group", "option");
        $config["groups"] = [];
        foreach (is_array($groups) ? $groups : [] as $group) {
            $name = is_object($group)
                ? $group->name ?? null
                : $group["name"] ?? null;
            if (!is_string($name) || $name === "") {
                throw new \RuntimeException(
                    "Publishing groups must be configured as taxonomy term objects.",
                );
            }
            $config["groups"][] = html_entity_decode(
                $name,
                ENT_QUOTES | ENT_HTML5,
                "UTF-8",
            );
        }
        if (!$config["groups"]) {
            throw new \RuntimeException(
                "Select at least one publishing group before Typesense import.",
            );
        }
        $config["post_status"] =
            get_field("event_post_status", "option") ?: "publish";
        $limit = get_field("event_unpublish_limit", "option");
        $config["unpublish_limit"] = is_numeric($limit) ? (int) $limit : null;
        return $config;
    }
}
