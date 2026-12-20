<?php

use App\Logging\RedactSecretsProcessor;
use Monolog\Level;
use Monolog\LogRecord;

function recordWith(array $context): LogRecord
{
    return new LogRecord(
        datetime: new DateTimeImmutable,
        channel: 'refresh',
        level: Level::Info,
        message: 'refresh.attempt.started',
        context: $context,
    );
}

it('masks a secret at any depth', function () {
    $processor = new RedactSecretsProcessor;

    $record = $processor(recordWith([
        'api_token' => 'secret-value',
        'request' => ['headers' => ['Authorization' => 'Bearer secret-value', 'Accept' => 'application/json']],
        'account_id' => 7,
    ]));

    expect($record->context['api_token'])->toBe(RedactSecretsProcessor::MASK)
        ->and($record->context['request']['headers']['Authorization'])->toBe(RedactSecretsProcessor::MASK)
        ->and($record->context['request']['headers']['Accept'])->toBe('application/json')
        ->and($record->context['account_id'])->toBe(7);
});

it('keeps the path of a URL and drops the query string', function () {
    $processor = new RedactSecretsProcessor;

    $record = $processor(recordWith([
        'url' => 'https://upstream.example.test/profiles/example?sign=abc123&time=99',
    ]));

    expect($record->context['url'])->toBe('https://upstream.example.test/profiles/example');
});

it('leaves ordinary values alone', function () {
    $processor = new RedactSecretsProcessor;

    $record = $processor(recordWith(['username' => 'example_creator', 'likes' => 121000]));

    expect($record->context['username'])->toBe('example_creator')
        ->and($record->context['likes'])->toBe(121000);
});
