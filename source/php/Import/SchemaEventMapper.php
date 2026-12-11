<?php

namespace EventManagerIntegration\Import;

/** Pure mapping shared by the importer and the offline snapshot verification. */
class SchemaEventMapper
{
    private $timezone;

    public function __construct(\DateTimeZone $timezone)
    {
        $this->timezone = $timezone;
    }

    public function map(
        array $document,
        array $groups,
        string $from,
        string $to,
    ): ?array {
        if (
            ($document["@type"] ?? null) !== "Event" ||
            empty($document["@id"]) ||
            !is_string($document["name"] ?? null) ||
            trim($document["name"]) === ""
        ) {
            throw new \RuntimeException("Unsupported Schema.org event.");
        }
        $terms = [];
        foreach ($document["keywords"] ?? [] as $term) {
            if (!is_string($term["name"] ?? null)) {
                throw new \RuntimeException("Invalid event keyword.");
            }
            $terms[$term["inDefinedTermSet"]["name"] ?? ""][] = $this->text(
                $term["name"],
            );
        }
        // The API filter searches all keyword sets. Check publishing groups again locally.
        if (!array_intersect($groups, $terms["user_groups"] ?? [])) {
            return null;
        }
        $status =
            [
                "https://schema.org/EventScheduled" => "scheduled",
                "https://schema.org/EventCancelled" => "cancelled",
                "https://schema.org/EventRescheduled" => "rescheduled",
            ][
                $document["eventStatus"] ?? "https://schema.org/EventScheduled"
            ] ?? null;
        if (
            $status === null ||
            empty($document["eventSchedule"]) ||
            !is_array($document["eventSchedule"])
        ) {
            throw new \RuntimeException(
                "Unsupported event status or missing event schedule.",
            );
        }
        $occasions = [];
        foreach ($document["eventSchedule"] as $schedule) {
            // Recurrence needs expansion, not a single misleading occurrence.
            if (
                array_intersect(
                    [
                        "repeatFrequency",
                        "repeatCount",
                        "byDay",
                        "byMonth",
                        "byMonthDay",
                        "exceptDate",
                    ],
                    array_keys($schedule),
                )
            ) {
                throw new \RuntimeException(
                    "Recurring schema schedules must be expanded before import.",
                );
            }
            $start = $this->date($schedule["startDate"] ?? "");
            $end = $this->date($schedule["endDate"] ?? "");
            if ($end < $start) {
                throw new \RuntimeException("Event ends before it starts.");
            }
            if (substr($end, 0, 10) < $from || substr($start, 0, 10) > $to) {
                continue;
            }
            $occasion = ["start_date" => $start, "end_date" => $end];
            // The legacy UI uses its own status vocabulary, not Schema.org URLs.
            $occasion["status"] = $status;
            if (array_key_exists("description", $schedule)) {
                $occasion["content"] = $this->text($schedule["description"]);
                $occasion["content_mode"] = "custom";
            }
            if (isset($occasions[$start . "/" . $end])) {
                throw new \RuntimeException("Duplicate event schedule dates.");
            }
            $occasions[$start . "/" . $end] = $occasion;
        }
        if (!$occasions) {
            return null;
        }
        ksort($occasions);
        $meta = ["occasions_complete" => array_values($occasions)];
        if (array_key_exists("keywords", $document)) {
            // A missing term set is not an explicit empty set in the transformer contract.
            if (isset($terms["event_categories"])) {
                $meta["categories"] = $terms["event_categories"];
            }
            if (isset($terms["event_tags"])) {
                $meta["tags"] = $terms["event_tags"];
            }
            $meta["groups"] = array_map(
                fn($name) => ["name" => $name],
                $terms["user_groups"] ?? [],
            );
        }
        // Empty/missing enrichment fields are not evidence of deletion in the legacy transformer.
        if (!empty($document["url"])) {
            $meta["event_link"] = $this->url($document["url"]);
        }
        if (
            count($document["offers"] ?? []) === 1 &&
            !empty($document["offers"][0]["url"])
        ) {
            $meta["booking_link"] = $this->url($document["offers"][0]["url"]);
        }
        $places = [];
        foreach ($document["location"] ?? [] as $place) {
            if (empty($place["name"])) {
                continue;
            }
            $mapped = ["title" => $this->text($place["name"])];
            if (isset($place["address"]) && is_string($place["address"])) {
                $mapped["address"] = $this->text($place["address"]);
            }
            foreach (["latitude", "longitude"] as $coordinate) {
                $value =
                    $place[$coordinate] ?? ($place["geo"][$coordinate] ?? null);
                if ($value !== null && is_numeric($value)) {
                    $mapped[$coordinate] = (string) $value;
                }
            }
            $places[] = $mapped;
        }
        if ($places) {
            $meta["location"] = $places[0];
            foreach (["latitude", "longitude"] as $coordinate) {
                if (isset($places[0][$coordinate])) {
                    $meta[$coordinate] = $places[0][$coordinate];
                }
            }
            if (count($places) > 1) {
                $meta["additional_locations"] = array_slice($places, 1);
            }
        }
        if (!empty($document["organizer"])) {
            $meta["organizers"] = [];
            foreach ($document["organizer"] as $organizer) {
                if (empty($organizer["name"])) {
                    throw new \RuntimeException("Missing organizer name.");
                }
                $mapped = ["organizer" => $this->text($organizer["name"])];
                foreach (
                    [
                        "email" => "organizer_email",
                        "telephone" => "organizer_phone",
                        "url" => "organizer_link",
                    ]
                    as $source => $target
                ) {
                    if (!empty($organizer[$source])) {
                        $mapped[$target] =
                            $source === "url"
                                ? $this->url($organizer[$source])
                                : $this->text($organizer[$source]);
                    }
                }
                $meta["organizers"][] = $mapped;
            }
        }
        // isAccessibleForFree is unreliable in wp-legacy (paid events can be marked free).
        // Do not infer price, booking semantics, contact fields or translations from it.
        $legacyId = null;
        if (
            ($document["x-created-by"] ?? "") ===
                "municipio://schema.org-transformer/wp-legacy" &&
            preg_match('/^L([1-9][0-9]*)$/D', $document["@id"], $match)
        ) {
            $legacyId = $match[1];
        }
        $post = ["post_title" => strip_tags($this->text($document["name"]))];
        if (array_key_exists("description", $document)) {
            $description = $document["description"];
            $post["post_content"] = $this->text(
                is_array($description)
                    ? implode("\n", $description)
                    : $description,
            );
        }
        $image = $document["image"][0]["url"] ?? null;
        return [
            "sourceId" => $document["@id"],
            "legacyId" => $legacyId,
            "post" => $post,
            "meta" => $meta,
            "image" => $image ? $this->url($image) : null,
        ];
    }

    /** Merge only fields supplied by this source, including nested legacy enrichment. */
    public function merge(
        array $mapped,
        array $existingMeta,
        array $existingOccasions,
    ): array {
        $meta = $mapped["meta"];
        if (
            isset($meta["location"], $existingMeta["location"]) &&
            ($meta["location"]["title"] ?? null) ===
                ($existingMeta["location"]["title"] ?? null)
        ) {
            $meta["location"] = array_replace(
                $existingMeta["location"],
                $meta["location"],
            );
        }
        foreach (
            [
                "organizers" => "organizer",
                "additional_locations" => "title",
                "groups" => "name",
            ]
            as $field => $identity
        ) {
            if (isset($meta[$field])) {
                foreach ($meta[$field] as &$item) {
                    foreach ($existingMeta[$field] ?? [] as $old) {
                        if (($old[$identity] ?? null) === $item[$identity]) {
                            $item = array_replace($old, $item);
                            break;
                        }
                    }
                }
                unset($item);
            }
        }
        foreach ($meta["occasions_complete"] as &$occasion) {
            foreach ($existingOccasions as $old) {
                if (
                    $old["start_date"] === $occasion["start_date"] &&
                    $old["end_date"] === $occasion["end_date"]
                ) {
                    $occasion = array_replace($old, $occasion);
                    break;
                }
            }
            $occasion += array_fill_keys(
                [
                    "door_time",
                    "exception_information",
                    "content_mode",
                    "content",
                    "location_mode",
                    "location",
                    "booking_link",
                ],
                null,
            );
            ksort($occasion);
        }
        unset($occasion);
        $mapped["meta"] = $meta;
        return $mapped;
    }

    private function date(string $value): string
    {
        if (
            !preg_match(
                '/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?(Z|[+-]\d{2}:\d{2})?$/D',
                $value,
            )
        ) {
            throw new \RuntimeException("Invalid event date.");
        }
        $date = new \DateTimeImmutable($value, $this->timezone);
        $errors = \DateTimeImmutable::getLastErrors();
        if ($errors && ($errors["warning_count"] || $errors["error_count"])) {
            throw new \RuntimeException("Invalid event date.");
        }
        return $date->setTimezone($this->timezone)->format("Y-m-d H:i:s");
    }

    private function text(string $value): string
    {
        return html_entity_decode($value, ENT_QUOTES | ENT_HTML5, "UTF-8");
    }

    private function url(string $value): string
    {
        $value = preg_replace('/^\s+|\s+$/u', "", $this->text($value));
        $parts = parse_url($value);
        // Legacy event links include Unicode paths; FILTER_VALIDATE_URL rejects valid IRIs.
        if (
            !$parts ||
            empty($parts["host"]) ||
            !in_array($parts["scheme"] ?? "", ["http", "https"], true) ||
            preg_match('/[\x00-\x20\x7f]/', $value) ||
            isset($parts["user"]) ||
            isset($parts["pass"])
        ) {
            throw new \RuntimeException("Invalid event URL.");
        }
        return $value;
    }
}
