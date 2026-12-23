<?php

namespace App\Upstream;

/**
 * Turns an upstream profile body into a validated ParsedProfile.
 *
 * Accepts both shapes the upstream has used:
 *   old: {"likes": 120000, "revision": 10}
 *   new: {"profile": {"likes": 121000}, "revision": 11}
 *
 * Throws InvalidPayload for anything we must not store. A missing likes
 * value is invalid (it is NOT defaulted to zero); an explicit 0 is valid.
 */
final class ProfilePayloadParser
{
    public function parse(string $body): ParsedProfile
    {
        if (trim($body) === '') {
            throw new InvalidPayload('empty_body', 'Upstream returned an empty body.');
        }

        try {
            $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException $e) {
            throw new InvalidPayload('malformed_json', 'Body is not valid JSON.');
        }

        if (! is_array($data)) {
            throw new InvalidPayload('not_an_object', 'Body is not a JSON object.');
        }

        $revision = $data['revision'] ?? null;
        if (! is_int($revision) || $revision < 0) {
            throw new InvalidPayload('invalid_revision', 'Revision is missing or not a non-negative integer.');
        }

        [$likes, $format] = $this->extractLikes($data);

        return new ParsedProfile(likes: $likes, revision: $revision, format: $format);
    }

    /**
     * @return array{0:int,1:string}
     */
    private function extractLikes(array $data): array
    {
        if (isset($data['profile']) && is_array($data['profile']) && array_key_exists('likes', $data['profile'])) {
            return [$this->validLikes($data['profile']['likes']), 'nested'];
        }

        if (array_key_exists('likes', $data)) {
            return [$this->validLikes($data['likes']), 'top_level'];
        }

        throw new InvalidPayload('missing_likes', 'No likes value at the top level or inside profile.');
    }

    private function validLikes(mixed $value): int
    {
        // A JSON integer beyond PHP's 64-bit range arrives as a digit string
        // (json_decode's JSON_BIGINT_AS_STRING), because it does not fit a
        // native int. A small digit string, by contrast, can only mean the
        // payload actually quoted it as a JSON string ("likes": "120000"),
        // since json_decode would have given us a native int otherwise.
        // Only the first case is a valid number PHP cannot hold exactly;
        // the second must still be rejected as non-numeric below.
        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            $negative = $value[0] === '-';
            $digits = ltrim($value, '-');
            $max = (string) PHP_INT_MAX;

            $exceedsIntRange = strlen($digits) > strlen($max)
                || (strlen($digits) === strlen($max) && strcmp($digits, $max) > 0);

            if ($exceedsIntRange) {
                if ($negative) {
                    throw new InvalidPayload('negative_likes', 'Likes is negative.');
                }

                $value = PHP_INT_MAX;
            }
        }

        if (! is_int($value)) {
            throw new InvalidPayload('non_numeric_likes', 'Likes is not an integer.');
        }

        if ($value < 0) {
            throw new InvalidPayload('negative_likes', 'Likes is negative.');
        }

        return $value;
    }
}
