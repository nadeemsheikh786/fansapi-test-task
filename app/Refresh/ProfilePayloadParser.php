<?php

namespace App\Refresh;

use JsonException;

/**
 * Turn an upstream body into values that are safe to store.
 *
 * The parser never guesses. A missing or unusable "likes" value raises
 * MalformedPayload, so the stored number stays as it was. Defaulting to 0 is
 * what erased the real counts during the incident.
 */
class ProfilePayloadParser
{
    /** @var array<string, string> upstream key => profile column */
    private const OPTIONAL_STRINGS = [
        'name' => 'name',
        'about' => 'about',
        'avatar_url' => 'avatar_url',
    ];

    /** @var array<string, string> upstream key => profile column */
    private const OPTIONAL_COUNTS = [
        'posts' => 'posts_count',
        'photos' => 'photos_count',
        'videos' => 'videos_count',
        'subscribers' => 'subscribers_count',
    ];

    public function parse(string $body): ParsedProfile
    {
        $json = $this->decode($body);

        [$likes, $format, $container] = $this->findLikes($json);

        if (! is_int($likes)) {
            throw new MalformedPayload(
                'malformed_invalid_likes',
                'The likes value is '.get_debug_type($likes).', not an integer.',
            );
        }

        if ($likes < 0) {
            throw new MalformedPayload('malformed_invalid_likes', 'The likes value is negative.');
        }

        return new ParsedProfile(
            likes: $likes,
            revision: $this->findRevision($json, $container),
            format: $format,
            fields: $this->optionalFields($container, $warnings),
            warnings: $warnings,
        );
    }

    /** @return array<mixed> */
    private function decode(string $body): array
    {
        if (trim($body) === '') {
            throw new MalformedPayload('malformed_not_json', 'The response body is empty.');
        }

        try {
            $json = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new MalformedPayload('malformed_not_json', 'The response body is not JSON: '.$e->getMessage());
        }

        if (! is_array($json) || array_is_list($json)) {
            throw new MalformedPayload('malformed_not_json', 'The response body is not a JSON object.');
        }

        return $json;
    }

    /**
     * The nested format wins, because it is the format the upstream moved to.
     * Two different values mean the response cannot be trusted at all.
     *
     * @param  array<mixed>  $json
     * @return array{0: mixed, 1: string, 2: array<mixed>}
     */
    private function findLikes(array $json): array
    {
        $nested = is_array($json['profile'] ?? null) ? $json['profile'] : null;

        $hasNested = $nested !== null && array_key_exists('likes', $nested);
        $hasLegacy = array_key_exists('likes', $json);

        if ($hasNested && $hasLegacy && $nested['likes'] !== $json['likes']) {
            throw new MalformedPayload(
                'malformed_conflicting_likes',
                'The response carries two different likes values.',
            );
        }

        if ($hasNested) {
            return [$nested['likes'], 'nested', $nested];
        }

        if ($hasLegacy) {
            return [$json['likes'], 'legacy', $json];
        }

        throw new MalformedPayload('malformed_missing_likes', 'The response has no likes value.');
    }

    /**
     * @param  array<mixed>  $json
     * @param  array<mixed>  $container
     */
    private function findRevision(array $json, array $container): int
    {
        $revision = $json['revision'] ?? $container['revision'] ?? null;

        if ($revision === null) {
            throw new MalformedPayload('malformed_missing_revision', 'The response has no revision.');
        }

        if (! is_int($revision) || $revision <= 0) {
            throw new MalformedPayload('malformed_invalid_revision', 'The revision is not a positive integer.');
        }

        return $revision;
    }

    /**
     * Optional fields never fail a refresh. A wrong type is dropped and
     * reported, so the upstream change is visible without losing the counts.
     *
     * @param  array<mixed>  $container
     * @param  list<string>|null  $warnings
     * @return array<string, string|int>
     */
    private function optionalFields(array $container, ?array &$warnings): array
    {
        $warnings = [];
        $fields = [];

        foreach (self::OPTIONAL_STRINGS as $key => $column) {
            if (! array_key_exists($key, $container) || $container[$key] === null) {
                continue;
            }

            if (is_string($container[$key])) {
                $fields[$column] = $container[$key];
            } else {
                $warnings[] = $key;
            }
        }

        foreach (self::OPTIONAL_COUNTS as $key => $column) {
            if (! array_key_exists($key, $container) || $container[$key] === null) {
                continue;
            }

            if (is_int($container[$key]) && $container[$key] >= 0) {
                $fields[$column] = $container[$key];
            } else {
                $warnings[] = $key;
            }
        }

        return $fields;
    }
}
