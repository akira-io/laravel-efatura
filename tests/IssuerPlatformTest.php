<?php

declare(strict_types=1);

use Akira\Efatura\Contracts\AccessTokenProvider;
use Akira\Efatura\Contracts\RefreshTokenRepository;
use Akira\Efatura\Enums\ReadinessCheck;
use Akira\Efatura\Enums\ReadinessStatus;
use Akira\Efatura\Facades\Efatura;
use Akira\Efatura\Issuer;
use Akira\Efatura\Tests\Support\InMemoryRefreshTokens;
use Akira\Efatura\Tests\Support\IssuerFixtures as I;
use Akira\Efatura\Tests\Support\OAuthFixtures as O;
use Akira\Efatura\Tests\Support\RecordingAccessTokens;
use Akira\Efatura\Tests\Support\StorageFixtures;
use Akira\Efatura\Transport\PlatformTransport;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function platformIssuer(string $name, string $environment): Issuer
{
    return Efatura::forIssuer(I::config($name, [
        'driver'      => 'platform',
        'environment' => $environment,
        'transmitter' => ['oauth' => ['client_id' => O::CLIENT_ID, 'client_secret' => 'synthetic-client-secret']],
    ]));
}

function answerThePlatform(): void
{
    $date = CarbonImmutable::now()->utc()->format('D, d M Y H:i:s \G\M\T');

    Http::fake([
        O::DISCOVERY_URL => O::discovery(),
        O::TOKEN_URL     => fn (Request $request): mixed => O::grant($request->data()['refresh_token'] === 'first-refresh' ? 'first-access' : 'second-access'),
        '*'              => Http::response('', 404, ['Date' => $date]),
    ]);
}

beforeEach(function (): void {
    config()->set('app.key', 'base64:' . base64_encode(random_bytes(32)));
    $this->refreshTokens = new InMemoryRefreshTokens([I::FIRST => 'first-refresh', I::SECOND => 'second-refresh']);
    app()->instance(RefreshTokenRepository::class, $this->refreshTokens);
    $this->first  = platformIssuer('first', 'test');
    $this->second = platformIssuer('second', 'production');
});

it('looks the documents of each issuer up with its own access token', function (): void {
    answerThePlatform();
    $firstIud  = StorageFixtures::iud(3, emitter: I::FIRST);
    $secondIud = StorageFixtures::iud(1, emitter: I::SECOND);

    expect($this->first->transport())->toBeInstanceOf(PlatformTransport::class)
        ->and($this->first->reconcile($firstIud)->authorized())->toBeFalse()
        ->and($this->second->reconcile($secondIud)->authorized())->toBeFalse()
        ->and($this->first->reconcile($firstIud)->authorized())->toBeFalse();

    $lookups = Http::recorded(fn (Request $request): bool => str_contains($request->url(), '/dfe/xml/'))
        ->map(fn (array $exchange): array => [basename($exchange[0]->url()), $exchange[0]->header('Authorization')[0] ?? null])
        ->values()
        ->all();

    expect($lookups)->toBe([
        [$firstIud, 'Bearer first-access'],
        [$secondIud, 'Bearer second-access'],
        [$firstIud, 'Bearer first-access'],
    ])
        ->and(Http::recorded(fn (Request $request): bool => $request->url() === O::TOKEN_URL))->toHaveCount(2);
});

it('checks the readiness of each issuer with its own emitter, certificate and token', function (): void {
    answerThePlatform();
    $this->refreshTokens = new InMemoryRefreshTokens([I::FIRST => 'first-refresh']);
    app()->instance(RefreshTokenRepository::class, $this->refreshTokens);

    $first  = $this->first->readiness(remote: true);
    $second = $this->second->readiness(remote: true);

    expect($first->of(ReadinessCheck::Credentials)[0]->status)->toBe(ReadinessStatus::Passed)
        ->and($first->of(ReadinessCheck::Certificate)[0]->status)->toBe(ReadinessStatus::Passed)
        ->and($second->of(ReadinessCheck::Configuration)[0]->code)->toBe('oauth.refresh_token_missing')
        ->and($second->of(ReadinessCheck::Credentials)[0]->status)->toBe(ReadinessStatus::Failed)
        ->and($second->of(ReadinessCheck::Credentials)[0]->code)->toBe('oauth.refresh_token_missing');
});

it('keeps using an access token provider the application bound', function (): void {
    $tokens = new RecordingAccessTokens('application');
    app()->instance(AccessTokenProvider::class, $tokens);
    Http::fake(['*' => Http::response('', 404)]);

    $this->second->reconcile(StorageFixtures::iud(1, emitter: I::SECOND));

    expect($tokens->calls)->toBe([['token', I::SECOND, ['cv_ef_dfe_read_iud']]]);
});
