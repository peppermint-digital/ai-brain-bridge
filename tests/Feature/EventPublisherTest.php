<?php

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Peppermint\AiBrainBridge\Auth\OAuthTokenProvider;
use Peppermint\AiBrainBridge\Events\Event;
use Peppermint\AiBrainBridge\Events\EventPublisher;

/*
 * pm Bug #1599 / AI Brain Task #11338: AI Brain antwortet mit 422 „no_subscriber“,
 * wenn für ein Ereignis niemand eingetragen ist. Das ist kein Fehler des Senders —
 * es darf weder ERROR loggen noch wiederholt werden. Andere 4xx werden ebenfalls
 * nicht wiederholt; 5xx und Netzfehler verhalten sich wie bisher.
 */

const EREIGNIS_ENDPUNKT = 'https://brain.test/api/v1/events';

function ereignisSender(): EventPublisher
{
    Cache::put('ai_brain_bridge.oauth_token', 'test-token');

    return new EventPublisher(
        ['endpoint' => EREIGNIS_ENDPUNKT, 'secret' => 'geheim', 'retry' => ['times' => 3, 'sleep_ms' => 0]],
        new OAuthTokenProvider(['cache_key' => 'ai_brain_bridge.oauth_token']),
        'pm',
    );
}

function kontaktGeaendert(): Event
{
    return new Event(type: 'contact.changed', payload: ['id' => 1], source: 'pm');
}

it('loggt no_subscriber als info, ohne ERROR und ohne Wiederholung', function () {
    Http::fake([EREIGNIS_ENDPUNKT => Http::response(['ok' => false, 'error' => 'no_subscriber'], 422)]);
    Log::spy();

    expect(ereignisSender()->publish(kontaktGeaendert()))->toBeFalse();

    Http::assertSentCount(1);
    Log::shouldNotHaveReceived('error');
    Log::shouldNotHaveReceived('warning');
    Log::shouldHaveReceived('info')
        ->once()
        ->withArgs(fn (string $nachricht, array $kontext) => $nachricht === 'ai-brain-bridge: no subscriber'
            && $kontext['type'] === 'contact.changed');
});

it('wiederholt andere 4xx nicht und meldet sie als warning', function (int $status) {
    Http::fake([EREIGNIS_ENDPUNKT => Http::response(['ok' => false, 'error' => 'invalid'], $status)]);
    Log::spy();

    expect(ereignisSender()->publish(kontaktGeaendert()))->toBeFalse();

    Http::assertSentCount(1);
    Log::shouldNotHaveReceived('error');
    Log::shouldHaveReceived('warning')
        ->once()
        ->withArgs(fn (string $nachricht, array $kontext) => $nachricht === 'ai-brain-bridge: event publish non-success'
            && $kontext['status'] === $status);
})->with([400, 401, 403, 404, 422]);

it('wiederholt 5xx und meldet am Ende ERROR wie bisher', function () {
    Http::fake([EREIGNIS_ENDPUNKT => Http::response(['ok' => false], 500)]);
    Log::spy();

    expect(ereignisSender()->publish(kontaktGeaendert()))->toBeFalse();

    Http::assertSentCount(3);
    Log::shouldHaveReceived('error')->once()->with('ai-brain-bridge: event publish failed', Mockery::type('array'));
});

it('wiederholt Netzfehler und meldet am Ende ERROR wie bisher', function () {
    $versuche = 0;
    Http::fake(function () use (&$versuche) {
        $versuche++;

        throw new ConnectionException('Verbindung abgelehnt');
    });
    Log::spy();

    expect(ereignisSender()->publish(kontaktGeaendert()))->toBeFalse()
        ->and($versuche)->toBe(3);

    Log::shouldHaveReceived('error')->once()->with('ai-brain-bridge: event publish failed', Mockery::type('array'));
});

it('meldet Erfolg ohne Log', function () {
    Http::fake([EREIGNIS_ENDPUNKT => Http::response(['ok' => true], 202)]);
    Log::spy();

    expect(ereignisSender()->publish(kontaktGeaendert()))->toBeTrue();

    Http::assertSentCount(1);
    Log::shouldNotHaveReceived('error');
    Log::shouldNotHaveReceived('warning');
});
