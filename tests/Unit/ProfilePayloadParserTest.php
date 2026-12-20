<?php

use App\Refresh\MalformedPayload;
use App\Refresh\ProfilePayloadParser;

beforeEach(function () {
    $this->parser = new ProfilePayloadParser;
});

it('reads the legacy format', function () {
    $parsed = $this->parser->parse(upstreamFixture('legacy_ok.json'));

    expect($parsed->likes)->toBe(120_000)
        ->and($parsed->revision)->toBe(10)
        ->and($parsed->format)->toBe('legacy')
        ->and($parsed->fields['name'])->toBe('Example Creator')
        ->and($parsed->fields['posts_count'])->toBe(812);
});

it('reads the nested format', function () {
    $parsed = $this->parser->parse(upstreamFixture('nested_ok.json'));

    expect($parsed->likes)->toBe(121_000)
        ->and($parsed->revision)->toBe(11)
        ->and($parsed->format)->toBe('nested')
        ->and($parsed->fields['subscribers_count'])->toBe(9450);
});

it('accepts both formats when the two values agree', function () {
    $parsed = $this->parser->parse(upstreamFixture('both_formats_equal.json'));

    expect($parsed->likes)->toBe(121_000)
        ->and($parsed->format)->toBe('nested');
});

it('keeps the optional fields it understands and drops the rest', function () {
    $parsed = $this->parser->parse(upstreamFixture('optional_fields_wrong_type.json'));

    expect($parsed->likes)->toBe(121_000)
        ->and($parsed->fields)->not->toHaveKey('name')
        ->and($parsed->fields)->not->toHaveKey('about')
        ->and($parsed->fields)->not->toHaveKey('posts_count')
        ->and($parsed->warnings)->toEqualCanonicalizing(['name', 'about', 'posts']);
});

it('refuses a payload', function (string $fixture, string $code) {
    expect(fn () => $this->parser->parse(upstreamFixture($fixture)))
        ->toThrow(fn (MalformedPayload $e) => expect($e->errorCode)->toBe($code));
})->with([
    ['nested_missing_likes.json', 'malformed_missing_likes'],
    ['likes_as_string.json', 'malformed_invalid_likes'],
    ['negative_likes.json', 'malformed_invalid_likes'],
    ['float_likes.json', 'malformed_invalid_likes'],
    ['missing_revision.json', 'malformed_missing_revision'],
    ['revision_zero.json', 'malformed_invalid_revision'],
    ['both_formats_conflict.json', 'malformed_conflicting_likes'],
    ['top_level_array.json', 'malformed_not_json'],
    ['not_json.txt', 'malformed_not_json'],
]);

it('refuses an empty body', function () {
    expect(fn () => $this->parser->parse(''))
        ->toThrow(fn (MalformedPayload $e) => expect($e->errorCode)->toBe('malformed_not_json'));
});

it('never turns a missing value into zero', function () {
    try {
        $this->parser->parse(upstreamFixture('nested_missing_likes.json'));
        $this->fail('The parser accepted a payload with no likes.');
    } catch (MalformedPayload $e) {
        expect($e->errorCode)->toBe('malformed_missing_likes');
    }
});

