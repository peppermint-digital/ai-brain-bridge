<?php

namespace Peppermint\AiBrainBridge\Events;

use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Peppermint\AiBrainBridge\Auth\OAuthTokenProvider;

/**
 * Publiziert Events an AI Brain (Schiene 2). Signiert (HMAC), idempotent,
 * mit Retry/Backoff. Fail-safe: ein fehlgeschlagenes Event wirft nicht in
 * den Produkt-Flow, sondern wird geloggt (Retry später / via Outbox).
 */
class EventPublisher
{
    /**
     * @param  array<string, mixed>  $config  Der 'events'-Block.
     */
    public function __construct(
        protected array $config,
        protected OAuthTokenProvider $tokens,
        protected string $source,
        protected string $baseUrl = '',
    ) {}

    public function publish(Event $event): bool
    {
        $endpoint = (string) ($this->config['endpoint'] ?? '')
            ?: rtrim($this->baseUrl, '/').'/api/v1/events';
        $secret = (string) ($this->config['secret'] ?? '');

        if ($endpoint === '') {
            Log::warning('ai-brain-bridge: events.endpoint not configured', ['type' => $event->type]);

            return false;
        }

        $rawBody = json_encode($event->toArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $retry = $this->config['retry'] ?? ['times' => 3, 'sleep_ms' => 250];

        try {
            $response = Http::withToken($this->tokens->token())
                ->timeout((int) ($this->config['timeout'] ?? 10))
                ->withHeaders([
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                    EventSignature::HEADER => EventSignature::sign($rawBody, $secret),
                    'X-Idempotency-Key' => $event->idempotencyKey,
                ])
                ->retry(
                    (int) $retry['times'],
                    (int) $retry['sleep_ms'],
                    // 4xx wiederholen bringt nichts: dieselbe Anfrage bekommt dieselbe Antwort.
                    when: fn (\Throwable $e): bool => ! ($e instanceof RequestException && $e->response->clientError()),
                    throw: false,
                )
                ->withBody($rawBody, 'application/json')
                ->post($endpoint);

            if ($response->successful()) {
                return true;
            }

            // Fuer das Ereignis ist in AI Brain kein Empfaenger eingetragen (pm Bug #1599).
            // Niemand hoert zu — das ist kein Fehler des Senders.
            if ($response->status() === 422 && $response->json('error') === 'no_subscriber') {
                Log::info('ai-brain-bridge: no subscriber', ['type' => $event->type]);

                return false;
            }

            // 5xx nach allen Versuchen: wie bisher als Ausnahme in den ERROR-Zweig.
            $response->throwIf($response->serverError());

            Log::warning('ai-brain-bridge: event publish non-success', [
                'type' => $event->type,
                'status' => $response->status(),
            ]);

            return false;
        } catch (\Throwable $e) {
            Log::error('ai-brain-bridge: event publish failed', [
                'type' => $event->type,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }
}
