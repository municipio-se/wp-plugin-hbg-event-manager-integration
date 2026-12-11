<?php

namespace EventManagerIntegration\Import;

/** Fetch the entire selection before permitting any local writes. */
class TypesenseClient
{
    public function fetch(string $endpoint, string $key, array $groups): array
    {
        $parts = parse_url($endpoint);
        if (
            ($parts["scheme"] ?? "") !== "https" ||
            empty($parts["host"]) ||
            isset($parts["user"]) ||
            isset($parts["pass"]) ||
            isset($parts["query"]) ||
            isset($parts["fragment"]) ||
            !str_ends_with($parts["path"] ?? "", "/documents/search") ||
            $key === "" ||
            !$groups
        ) {
            throw new \RuntimeException(
                "Invalid Typesense endpoint, key or publishing groups.",
            );
        }
        foreach ($groups as $group) {
            if (
                !is_string($group) ||
                $group === "" ||
                preg_match('/[`\\\\\r\n]/', $group)
            ) {
                throw new \RuntimeException(
                    "Invalid Typesense publishing group.",
                );
            }
        }
        $documents = [];
        $found = null;
        for ($page = 1; $page <= 1000; $page++) {
            $url =
                $endpoint .
                "?" .
                http_build_query(
                    [
                        "q" => "*",
                        "filter_by" =>
                            "keywords.name:=[`" .
                            implode("`,`", $groups) .
                            "`]",
                        "per_page" => 250,
                        "page" => $page,
                    ],
                    "",
                    "&",
                    PHP_QUERY_RFC3986,
                );
            // Redirects must not forward the credential to another host.
            $response = wp_remote_get($url, [
                "headers" => ["X-TYPESENSE-API-KEY" => $key],
                "timeout" => 60,
                "redirection" => 0,
                "sslverify" => true,
            ]);
            if (
                is_wp_error($response) ||
                wp_remote_retrieve_response_code($response) !== 200
            ) {
                throw new \RuntimeException(
                    "Typesense request failed; import was not started.",
                );
            }
            $body = json_decode(wp_remote_retrieve_body($response), true);
            if (
                !is_array($body) ||
                !isset($body["hits"], $body["found"]) ||
                !is_array($body["hits"]) ||
                !is_int($body["found"]) ||
                $body["found"] < 0 ||
                !empty($body["search_cutoff"]) ||
                ($found !== null && $found !== $body["found"])
            ) {
                throw new \RuntimeException(
                    "Incomplete or changing Typesense result; retry import.",
                );
            }
            $found = $body["found"];
            foreach ($body["hits"] as $hit) {
                $document = $hit["document"] ?? null;
                if (
                    !is_array($document) ||
                    empty($document["@id"]) ||
                    isset($documents[$document["@id"]])
                ) {
                    throw new \RuntimeException(
                        "Invalid or duplicate Typesense document.",
                    );
                }
                $documents[$document["@id"]] = $document;
            }
            if (count($documents) === $found) {
                return array_values($documents);
            }
            if (!$body["hits"] || count($documents) > $found) {
                throw new \RuntimeException("Incomplete Typesense pagination.");
            }
        }
        throw new \RuntimeException("Typesense pagination limit exceeded.");
    }
}
