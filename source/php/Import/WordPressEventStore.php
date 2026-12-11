<?php

namespace EventManagerIntegration\Import;

class WordPressEventStore
{
    private $lockName;
    private $transactionalTableChecked = false;

    public function lock(): void
    {
        global $wpdb;
        $this->lockName = "event-schema-" . hash("sha1", $wpdb->prefix);
        if (
            (string) $wpdb->get_var(
                $wpdb->prepare("SELECT GET_LOCK(%s, 0)", $this->lockName),
            ) !== "1"
        ) {
            throw new \RuntimeException(
                "Another schema import is already running.",
            );
        }
    }

    public function unlock(): void
    {
        global $wpdb;
        $wpdb->get_var(
            $wpdb->prepare("SELECT RELEASE_LOCK(%s)", $this->lockName),
        );
    }

    public function find(string $identity, ?string $legacyId): ?array
    {
        $query = [
            ["key" => "_event_manager_schema_source", "value" => $identity],
        ];
        if ($legacyId !== null) {
            $query[] = ["key" => "_event_manager_id", "value" => $legacyId];
            $query["relation"] = "OR";
        }
        $posts = get_posts([
            "post_type" => "event",
            "post_status" => array_values(get_post_stati()),
            "posts_per_page" => 2,
            "meta_query" => $query,
        ]);
        if (count($posts) > 1) {
            throw new \RuntimeException(
                "Ambiguous existing event identity; resolve duplicates before import.",
            );
        }
        if (!$posts) {
            return null;
        }
        $post = $posts[0];
        $meta = [];
        foreach (get_post_meta($post->ID) as $key => $values) {
            $meta[$key] = maybe_unserialize($values[0]);
        }
        if (
            !empty($meta["_event_manager_schema_source"]) &&
            $meta["_event_manager_schema_source"] !== $identity
        ) {
            throw new \RuntimeException(
                "Existing event belongs to another schema source.",
            );
        }
        global $wpdb;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}integrate_occasions WHERE event_id = %d",
                $post->ID,
            ),
            ARRAY_A,
        );
        if (!is_array($rows) || $wpdb->last_error) {
            throw new \RuntimeException(
                "Could not read existing event occasions.",
            );
        }
        $occasions = [];
        foreach ($rows as $row) {
            unset($row["ID"], $row["event_id"]);
            $occasions[] = $row;
        }
        return [
            "id" => $post->ID,
            "status" => $post->post_status,
            "meta" => $meta,
            "occasions" => $occasions,
        ];
    }

    public function save(array $plan): void
    {
        $this->requireTransactionalOccasions();
        $post = $plan["post"] + ["post_type" => "event"];
        // Establish identity with the post, so a failed later step cannot create a duplicate on retry.
        $post["meta_input"] = [
            "_event_manager_schema_source" => $plan["identity"],
        ];
        if ($plan["legacyId"] !== null) {
            $post["meta_input"]["_event_manager_id"] = $plan["legacyId"];
        }
        if ($plan["postId"]) {
            $post["ID"] = $plan["postId"];
            $id = wp_update_post(wp_slash($post), true);
        } else {
            $id = wp_insert_post(wp_slash($post), true);
        }
        if (is_wp_error($id) || !$id) {
            throw new \RuntimeException("Could not save schema event.");
        }
        foreach ($post["meta_input"] as $key => $value) {
            $this->meta($id, $key, $value);
        }
        $this->occasions($id, $plan["meta"]["occasions_complete"]);
        foreach ($plan["meta"] as $key => $value) {
            $this->meta($id, $key, $value);
        }
        foreach (
            [
                "categories" => "event_categories",
                "tags" => "event_tags",
                "groups" => "event_groups",
            ]
            as $field => $taxonomy
        ) {
            if (isset($plan["meta"][$field])) {
                $terms =
                    $field === "groups"
                        ? array_column($plan["meta"][$field], "name")
                        : $plan["meta"][$field];
                if (
                    is_wp_error(
                        wp_set_object_terms($id, $terms, $taxonomy, false),
                    )
                ) {
                    throw new \RuntimeException(
                        "Could not save event taxonomy.",
                    );
                }
            }
        }
        if (
            $plan["image"] &&
            get_post_meta($id, "_event_manager_schema_image", true) !==
                $plan["image"]
        ) {
            if (!function_exists("media_sideload_image")) {
                require_once ABSPATH . "wp-admin/includes/media.php";
                require_once ABSPATH . "wp-admin/includes/file.php";
                require_once ABSPATH . "wp-admin/includes/image.php";
            }
            $attachment = media_sideload_image($plan["image"], $id, null, "id");
            if (
                is_wp_error($attachment) ||
                !$attachment ||
                !set_post_thumbnail($id, $attachment)
            ) {
                throw new \RuntimeException(
                    "Could not import schema event image.",
                );
            }
            $this->meta($attachment, "event-manager-media", 1);
            $this->meta($id, "_event_manager_schema_image", $plan["image"]);
        }
        // No modified_gmt in the new source. Mark complete only after all persistence succeeds.
        $this->meta($id, "_event_manager_schema_hash", $plan["hash"]);
    }

    private function meta(int $id, string $key, $value): void
    {
        if (get_post_meta($id, $key, true) === $value) {
            return;
        }
        $result = update_post_meta($id, $key, wp_slash($value));
        // WordPress reads numeric scalars as strings and returns false for unchanged values.
        if ($result === false && get_post_meta($id, $key, true) != $value) {
            throw new \RuntimeException(
                "Could not save schema event metadata.",
            );
        }
    }

    private function occasions(int $id, array $occasions): void
    {
        global $wpdb;
        $table = $wpdb->prefix . "integrate_occasions";
        if ($wpdb->query("START TRANSACTION") === false) {
            throw new \RuntimeException(
                "Could not start event occasion transaction.",
            );
        }
        try {
            if ($wpdb->delete($table, ["event_id" => $id], ["%d"]) === false) {
                throw new \RuntimeException(
                    "Could not replace event occasions.",
                );
            }
            foreach ($occasions as $occasion) {
                $row = array_intersect_key(
                    $occasion,
                    array_flip([
                        "start_date",
                        "end_date",
                        "door_time",
                        "status",
                        "exception_information",
                        "content_mode",
                        "content",
                        "location_mode",
                        "location",
                        "booking_link",
                    ]),
                );
                $row["event_id"] = $id;
                if (isset($row["location"]) && is_array($row["location"])) {
                    $row["location"] = maybe_serialize($row["location"]);
                }
                if ($wpdb->insert($table, $row) === false) {
                    throw new \RuntimeException(
                        "Could not insert event occasion.",
                    );
                }
            }
            if ($wpdb->query("COMMIT") === false) {
                throw new \RuntimeException(
                    "Could not commit event occasions.",
                );
            }
        } catch (\Throwable $error) {
            $wpdb->query("ROLLBACK");
            throw $error;
        }
    }

    private function requireTransactionalOccasions(): void
    {
        if ($this->transactionalTableChecked) {
            return;
        }
        global $wpdb;
        $table = $wpdb->get_row(
            $wpdb->prepare(
                "SHOW TABLE STATUS WHERE Name = %s",
                $wpdb->prefix . "integrate_occasions",
            ),
        );
        // Never delete the previous timetable on a nontransactional legacy table.
        if (!$table || strcasecmp($table->Engine ?? "", "InnoDB") !== 0) {
            throw new \RuntimeException(
                "Schema import requires an InnoDB occasions table.",
            );
        }
        $this->transactionalTableChecked = true;
    }
}
