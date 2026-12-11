<?php

use Illuminate\Support\Facades\Http;
use Peppermint\AiBrainBridge\AiBrainManager;
use Peppermint\AiBrainBridge\Events\AiBrainEventReceived;
use Peppermint\AiBrainBridge\Events\Event;
use Peppermint\AiBrainBridge\Events\EventSignature;
use Peppermint\AiBrainBridge\Facades\AiBrain;

/**
 * Kein Weg zu einem anderen Produkt ueber AI Brain (#11303).
 *
 * Bastian, 10.12.2026: „die tools sollen doch aber untereinander jetzt wieder
 * direkt kommunizieren nur ai kommunikation läuft noch über das ai brain". Die
 * Bruecke kannte dafuer `gateway()`, `providers()` und `anbieterMitGrund()`;
 * alle drei sind weg.
 *
 * Die zweite Haelfte haelt fest, was bleibt: alles zwischen Produkt und AI
 * Brain. Sie prueft Aufrufe, nicht nur Methodennamen.
 */
beforeEach(function () {
    config()->set('ai-brain-bridge.base_url', 'https://brain.test');
    config()->set('ai-brain-bridge.source', 'mein-produkt');
    config()->set('ai-brain-bridge.oauth.token_url', 'https://brain.test/oauth/token');
    config()->set('ai-brain-bridge.oauth.client_id', 'cid');
    config()->set('ai-brain-bridge.oauth.client_secret', 'csec');
    config()->set('ai-brain-bridge.events.secret', 'geteilt');

    Http::preventStrayRequests();
    Http::fake([
        'brain.test/oauth/token' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
        'brain.test/mcp/brain' => Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['structuredContent' => ['ok' => true]]]),
        'brain.test/api/v1/events' => Http::response(['ok' => true]),
    ]);
});

it('kennt keine Methode mehr, die ein anderes Produkt ueber AI Brain fragt', function (string $methode) {
    expect(method_exists(AiBrainManager::class, $methode))->toBeFalse();
    // Auch nicht durch die Hintertuer: Ein `__call` naehme jeden Namen an.
    expect(method_exists(AiBrainManager::class, '__call'))->toBeFalse();
})->with(['gateway', 'providers', 'anbieterMitGrund']);

it('kennt den GatewayClient nicht mehr', function () {
    expect(class_exists('Peppermint\\AiBrainBridge\\Gateway\\GatewayClient'))->toBeFalse();
});

it('ruft die Gateway-Adressen von AI Brain nirgends mehr', function () {
    // Nach der Adresse gefragt und nicht nach dem Namen: Unter einem neuen
    // Methodennamen kaeme derselbe Weg sonst unbemerkt zurueck.
    $quelle = dirname(__DIR__, 2).'/src';
    $gelesen = 0;
    $treffer = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($quelle, FilesystemIterator::SKIP_DOTS)) as $datei) {
        if ($datei->getExtension() !== 'php') {
            continue;
        }

        $gelesen++;

        if (preg_match('#api/v1/(gateway|capabilities)#', (string) file_get_contents($datei->getPathname()))) {
            $treffer[] = $datei->getFilename();
        }
    }

    expect($gelesen)->toBeGreaterThan(20)
        ->and($treffer)->toBe([]);
});

it('traegt weder eine Gateway- noch eine Peer-Einstellung', function () {
    expect(config('ai-brain-bridge'))->not->toHaveKeys(['gateway'])
        ->and(config('ai-brain-bridge'))->not->toHaveKeys(['peer']);
});

it('BLEIBT: ein Aufruf an AI Brain geht an /mcp/brain', function () {
    expect(AiBrain::call('list-projects-tool', ['limit' => 3]))->toMatchArray(['ok' => true])
        ->and(AiBrain::channel('preise')->message(['frage' => 1]))->toMatchArray(['ok' => true]);

    foreach (['list-projects-tool', 'channel-message-tool'] as $werkzeug) {
        Http::assertSent(fn ($a) => $a->url() === 'https://brain.test/mcp/brain'
            && ($a->data()['params']['name'] ?? null) === $werkzeug);
    }
});

it('BLEIBT: emit() und on() — Ereignisse von und zu AI Brain', function () {
    expect(AiBrain::emit('rechnung.bezahlt', ['id' => 7]))->toBeTrue();

    Http::assertSent(fn ($a) => $a->url() === 'https://brain.test/api/v1/events'
        && $a->data()['type'] === 'rechnung.bezahlt'
        && $a->data()['source'] === 'mein-produkt'
        && $a->header(EventSignature::HEADER)[0] === EventSignature::sign($a->body(), 'geteilt'));

    $gehoert = [];
    AiBrain::on('aufgabe.neu', function (Event $e) use (&$gehoert): void {
        $gehoert[] = $e->payload['id'];
    });

    foreach ([['aufgabe.neu', 1], ['anderes', 2]] as [$typ, $id]) {
        event(new AiBrainEventReceived(new Event(type: $typ, payload: ['id' => $id], source: 'ai-brain')));
    }

    expect($gehoert)->toBe([1]);
});
