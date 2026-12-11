<?php

namespace Peppermint\AiBrainBridge\Mcp;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Peppermint\AiBrainBridge\Auth\OAuthTokenProvider;
use Peppermint\AiBrainBridge\Exceptions\AiBrainBridgeException;
use Peppermint\AiBrainBridge\Exceptions\McpAufrufGescheitert;

/**
 * Minimaler MCP-Client (Streamable-HTTP, JSON-RPC) für AI Brain (/mcp/brain).
 *
 * Schiene 1 (synchrone Daten/Aktionen). Auth via OAuth-Bearer.
 *
 * Hinweis v0.1: Der Initialize-Handshake + Session-Header sind hier bewusst
 * schlank gehalten; in P2 gegen den echten laravel/mcp-HTTP-Transport
 * verifizieren (siehe Wiki „Kommunikationslayer v1").
 *
 * ## Nicht selbst bauen — der Weg zu einem anderen PRODUKT fuehrt nicht hier durch
 *
 * @internal Diese Klasse wird von {@see \Peppermint\AiBrainBridge\AiBrainManager::brain()}
 * gebaut und sonst von niemandem. Sie nimmt eine BELIEBIGE Adresse, und genau
 * das ist der Grund fuer diesen Hinweis: Wer sie selbst baut und auf ein
 * anderes Produkt richtet, schickt ihm das AI-Brain-Token dieses Produkts samt
 * signierter Personenangabe. Beides ist fuer AI Brain bestimmt.
 *
 * `AiBrainManager::mcp(string $url)` war die bequeme Form davon und ist am
 * 12.11.2026 entfallen (Aufgabe #9882, null Aufrufer, gemessen). Der Hinweis
 * steht deshalb HIER und nicht nur im Wiki: Wer die Abkuerzung wieder bauen
 * will, kommt an dieser Klasse vorbei, nicht an einem Artikel.
 *
 * **Was dieser Hinweis NICHT ist: ein Riegel.** Die Klasse ist nicht `final`,
 * ihr Konstruktor ist oeffentlich, und `@internal` ist eine Bitte, die kein
 * Werkzeug erzwingt. Den Konstruktor zu schliessen waere eine brechende
 * Aenderung an einem veroeffentlichten Paket und ist eine eigene
 * Entscheidung — sie liegt als Idee vor und gehoert Bastian.
 *
 * Die drei Wege, zum Vergleich:
 *
 * | Gegenstelle | Weg |
 * |---|---|
 * | ein anderes PRODUKT | direkt, ueber dessen eigene Schnittstelle und mit dessen Schluessel (#11303) — nicht ueber dieses Paket |
 * | die NABE | `AiBrain::call('<werkzeug>')` / `AiBrain::brain()` |
 * | die AUSSENWELT | direkt, nicht ueber diese Klasse |
 */
class McpClient
{
    /**
     * Header, mit dem das Produkt den handelnden End-User behauptet
     * (Acting-User-Delegation, Connector Phase 4.1).
     */
    public const ACTING_USER_HEADER = 'X-AI-Brain-Acting-User';

    /**
     * Optionale HMAC-Signatur der Acting-User-Assertion (Phase 4.2,
     * Defense-in-depth). sha256=<hex> über die E-Mail, mit dem Event-Secret.
     */
    public const ACTING_SIG_HEADER = 'X-AI-Brain-Acting-Sig';

    protected ?string $sessionId = null;

    /**
     * @param  (callable(): array<string, string>)|null  $actingHeaders  Liefert die
     *         fertigen Acting-User-Header für den aktuellen Call (leeres Array =
     *         ausdrücklicher Systemaufruf ohne handelnde Person).
     *
     *         Bewusst fertige Header statt einer E-Mail: wer die Person bestimmt
     *         und wie die Assertion signiert wird, entscheidet ausschliesslich
     *         {@see \Peppermint\AiBrainBridge\AiBrainManager::actingUserHeaders()}.
     *         Vorher stand dieselbe Logik hier ein zweites Mal — zwei Stellen,
     *         die auseinanderlaufen konnten, ohne dass es auffällt.
     */
    public function __construct(
        protected string $endpoint,
        protected OAuthTokenProvider $tokens,
        protected int $timeout = 30,
        protected $actingHeaders = null,
    ) {}

    /**
     * Ruft ein MCP-Tool auf und gibt das (geparste) Ergebnis zurück.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function callTool(string $name, array $arguments = []): array
    {
        $this->ensureInitialized();

        $result = $this->rpc('tools/call', [
            'name' => $name,
            'arguments' => $arguments,
        ]);

        return $this->parseToolResult($result);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listTools(): array
    {
        $this->ensureInitialized();

        return (array) ($this->rpc('tools/list')['tools'] ?? []);
    }

    protected function ensureInitialized(): void
    {
        if ($this->sessionId !== null) {
            return;
        }

        $response = $this->request()->post($this->endpoint, $this->envelope('initialize', [
            'protocolVersion' => '2025-06-18',
            'capabilities' => ['tools' => (object) []],
            'clientInfo' => ['name' => 'peppermint/ai-brain-bridge', 'version' => '0.1.0'],
        ]));

        $this->sessionId = $response->header('Mcp-Session-Id') ?: null;
    }

    /**
     * Geworfen wird {@see McpAufrufGescheitert} — eine UNTERKLASSE von
     * {@see AiBrainBridgeException}, nicht ein Ersatz dafuer.
     *
     * Der Grund steht in der Unterklasse: Der HTTP-Status stand hier bis zum
     * 12.11.2026 nur im Meldungstext, und ein Aufrufer, der eine ABSAGE
     * (401/403) von einer STOERUNG unterscheiden wollte, musste eine
     * Zeichenkette lesen. Jeder bestehende `catch` faengt die Unterklasse
     * unveraendert mit, und die Meldungstexte sind wortgleich geblieben.
     *
     * Eine ausgefallene VERBINDUNG kommt hier nicht als eigener Fall vor, und
     * das ist Absicht: Laravel wirft dafuer selbst
     * `Illuminate\Http\Client\ConnectionException` (es umschliesst den
     * Guzzle-Fehler in `PendingRequest`), und die ist schon ein eigener Typ.
     * Sie wird hier bewusst NICHT abgefangen — „die Nabe hat nicht
     * geantwortet" und „die Nabe hat abgelehnt" sind zwei Aussagen, und der
     * Aufrufer soll beide am TYP unterscheiden koennen statt am Text.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     *
     * @throws McpAufrufGescheitert wenn die Nabe geantwortet, aber abgelehnt hat
     * @throws \Illuminate\Http\Client\ConnectionException wenn sie gar nicht geantwortet hat
     */
    protected function rpc(string $method, array $params = []): array
    {
        $response = $this->request()->post($this->endpoint, $this->envelope($method, $params));

        if (! $response->successful()) {
            throw McpAufrufGescheitert::status($method, $response->status());
        }

        $body = $response->json();

        if (isset($body['error'])) {
            $msg = $body['error']['message'] ?? 'unknown error';
            throw McpAufrufGescheitert::nutzlast($method, (string) $msg);
        }

        return (array) ($body['result'] ?? []);
    }

    protected function request(): PendingRequest
    {
        $req = Http::timeout($this->timeout)
            ->withToken($this->tokens->token())
            ->acceptJson()
            ->withHeaders(['Content-Type' => 'application/json']);

        // Pro Request frisch ausgewertet: der eingeloggte User kann zwischen
        // zwei Calls wechseln, und ein asService()-Block gilt nur für seine Dauer.
        if (is_callable($this->actingHeaders) && ($headers = ($this->actingHeaders)()) !== []) {
            $req = $req->withHeaders($headers);
        }

        return $this->sessionId ? $req->withHeaders(['Mcp-Session-Id' => $this->sessionId]) : $req;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    protected function envelope(string $method, array $params): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => bin2hex(random_bytes(8)),
            'method' => $method,
            'params' => $params,
        ];
    }

    /**
     * MCP-Tool-Resultate sind ein content[]-Array; wir geben strukturiert
     * `structuredContent` zurück, sonst den zusammengefügten Text.
     *
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    protected function parseToolResult(array $result): array
    {
        if (isset($result['structuredContent']) && is_array($result['structuredContent'])) {
            return $result['structuredContent'];
        }

        $text = collect($result['content'] ?? [])
            ->where('type', 'text')
            ->pluck('text')
            ->implode("\n");

        $decoded = json_decode($text, true);

        return is_array($decoded) ? $decoded : ['text' => $text, 'isError' => (bool) ($result['isError'] ?? false)];
    }
}
