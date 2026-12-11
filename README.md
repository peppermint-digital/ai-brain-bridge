# peppermint/ai-brain-bridge

Einheitlicher Kommunikationslayer zwischen den Peppermint-Produkten
(Manager, CRM, Verwaltung, Crewtex Shop) und **AI Brain** — als
Laravel-Composer-Paket.

Vertrag/Architektur: Wiki **„Peppermint ↔ AI Brain — Einheitlicher
Kommunikationslayer (v1)"** in AI Brain.

## Modell — zwei Schienen, AI Brain als Hub

| Schiene | Wofür | Mechanismus |
|---|---|---|
| **MCP** | synchrone Daten & Aktionen (beide Richtungen) | MCP-Tool-Calls über OAuth |
| **Events** | asynchrone Benachrichtigungen (beide Richtungen) | signierter Event-Bus |

Beide Schienen verbinden ein Produkt mit AI Brain. Untereinander reden die
Produkte direkt, ohne dieses Paket.

## Identitäts-Modi — Service vs. User

Jeder Call läuft unter einer von zwei Identitäten (Wahl **pro Call**, ein Produkt
nutzt meist beide):

- **Service** (userlos) — für Monitoring, Health-Checks, Background/Infra. Kein
  Acting-User, die Identität ist der Client selbst. Automatisch in Konsole/Queue,
  explizit via `AiBrain::asService(fn () => …)`.
- **User** (Delegation) — für Aktionen echter End-Nutzer. Das SDK schickt den
  aktuellen Nutzer (signiert), AI Brain handelt in dessen Namen.

📖 **Ausführlich mit Beispielen, Entscheidungsbaum und der „asService()-Goldregel":
[`docs/identity-modes.md`](docs/identity-modes.md).**

## Installation

```bash
composer require peppermint/ai-brain-bridge
php artisan vendor:publish --tag=ai-brain-bridge-config
```

`.env`:
```dotenv
AI_BRAIN_URL=https://brain.proxy.peppermint-digital.com
AI_BRAIN_PRODUCT_SLUG=peppermint-verwaltung
AI_BRAIN_CLIENT_ID=…
AI_BRAIN_CLIENT_SECRET=…
AI_BRAIN_EVENT_SECRET=…           # HMAC-Secret für den Event-Bus
# optional: AI_BRAIN_MCP_URL, AI_BRAIN_EVENTS_URL, AI_BRAIN_WEBHOOK_ROUTE
```

## Nutzung

### MCP — Daten & Aktionen (synchron)
```php
use Peppermint\AiBrainBridge\Facades\AiBrain;

// Ein AI-Brain-Tool aufrufen
$tasks = AiBrain::call('list-tasks-tool', ['project' => 'peppermint-verwaltung']);
AiBrain::call('create-task-tool', ['project' => '…', 'title' => 'Aus Mail erstellt']);
```

### Ein anderes Produkt ansprechen? Nicht hier

Dieses Paket verbindet ein Produkt mit **AI Brain**, nicht Produkte
untereinander. Die reden seit dem 11.12.2026 direkt miteinander (#11303): über
die Schnittstelle des Ziels, mit einem Schlüssel, den das Ziel ausstellt.

`AiBrain::gateway()`, `providers()` und `anbieterMitGrund()` sind deshalb
entfallen, `AiBrain::mcp($beliebigeUrl)` schon am 12.11.2026 (#9882).

### Channels — „ein Chat pro Channel"
Läuft über den **einheitlichen MCP-Weg** (`/mcp/brain`, OAuth `mcp:use`) — dieselbe
Schiene wie alle anderen Tools.
```php
// Welche Channels darf ich ansprechen?
$channels = AiBrain::channels();                 // ['price-research', 'offer-extraction']

// Anfrage in den Channel-Chat (payload und/oder Freitext)
$r = AiBrain::channel('price-research')->message(
    ['product' => 'Hoodie STSU177', 'menge' => 23],
    ref: 'product-1234',
);
$chatId = $r['chat_id'];

// Status + Thread pollen (status: queued|running|needs_input|done|failed)
$thread = AiBrain::channel('price-research')->thread($chatId);

// Auf eine needs_input-Rückfrage antworten
AiBrain::channel('price-research')->reply($chatId, 'EK 23 €');
```
Der Agent schreibt Ergebnisse direkt per Produkt-MCP zurück; Rückfragen kommen als
`channel.reply`-Event oder per Poll (`status == 'needs_input'`).

> `invoke()`/`messages()` bleiben als deprecated Aliase erhalten; neuer Code nutzt
> `message()`/`thread()` und das Feld `chat_id` (nicht mehr `invocation_id`).

### Events — asynchron (beide Richtungen)
```php
// raus an AI Brain (signiert, idempotent, retried)
AiBrain::emit('offer.created', ['id' => $offer->id, 'total' => 99.0], entityRef: "offer:{$offer->id}");

// rein (in einem ServiceProvider::boot)
AiBrain::on('task.completed', function ($event) {
    // $event->payload, $event->entityRef …
});
// …oder klassisch auf Peppermint\AiBrainBridge\Events\AiBrainEventReceived lauschen.
```

Eingehende Webhooks landen auf `POST /webhooks/ai-brain` (konfigurierbar),
signaturgeprüft (HMAC-SHA256) + idempotent.

## MCP-Server dieses Produkts exponieren
Dieses Paket setzt auf `laravel/mcp` auf. Definiere deine Tools dort; AI Brain
(bzw. der Agent) ruft sie über den Produkt-MCP-Endpoint auf. Eintrag in der
AI-Brain-„ConnectedProduct"-Registry (URLs, OAuth-Client, Secret).

## App-Health melden

Seit K7 (AI Brain #5239) meldet dieses Paket auch den Gesundheitszustand der App
an AI Brain — alle fünf Minuten, über denselben MCP-Weg wie alles andere. Kein
eigenes Secret, keine eigene Adresse.

```bash
php artisan ai-brain:push-health --dry-run   # zeigt den Schnappschuss, sendet nicht
```

Erfasst werden Queue-Rückstand, fehlgeschlagene Jobs, Datenbank-Erreichbarkeit,
aggregierte Fehler (Klasse, Ort, Häufigkeit — **keine** Stacktraces, **keine**
Nutzlasten) und langsame Abfragen nach normalisiertem SQL (**ohne** Bindings).

### Umstieg vom Paket `ai-brain/laravel-connector`

Das Paket ist abgelöst; sein Inhalt wohnt jetzt hier. Der Umstieg ist ein
Handgriff und braucht **keine** Änderung an der `.env` — die Variablennamen
(`AI_BRAIN_CONNECTOR_*`) sind absichtlich dieselben geblieben:

```bash
composer remove ai-brain/laravel-connector
```

Solange das alte Paket installiert ist, **tritt dieses hier zurück** und meldet
nichts. So kann jedes Produkt zu seinem eigenen Deploy umsteigen, ohne dass die
Meldung zwischenzeitlich doppelt läuft.

## Rechte zentral — Rollen und Zuständigkeiten aus AI Brain

Alle Rechte einer Person in einem Produkt werden in AI Brain gesetzt. Das Produkt
meldet, was es zu vergeben hat, und setzt es auf Zuruf; die Riegel bleiben hier.

**Rollen** (AI Brain #5245/#5314) — `ListRolesTool` + `AssignRoleTool` am
MCP-Server registrieren. Ohne eigenen Resolver liest `RoleCatalog` die Rollen von
`spatie/laravel-permission`.

**Zuständigkeiten** (#9007) — das, woran jemand arbeitet: im CRM Mandant und
darunter Bereich. Zwei Werkzeuge, zwei Resolver, keine Vorgabe:

```php
// MCP-Server des Produkts
protected array $tools = [
    \Peppermint\AiBrainBridge\Mcp\Tools\ListScopesTool::class,
    \Peppermint\AiBrainBridge\Mcp\Tools\AssignScopeTool::class,
];

// ServiceProvider
ScopeCatalog::resolveUsing(fn () => [
    ['schluessel' => 'mandant', 'beschriftung' => 'Mandant',
     'alle_moeglich' => true, 'alle_beschriftung' => 'Alle Mandanten',
     'werte' => [['id' => '3', 'label' => 'Schülerferienpass']]],
    ['schluessel' => 'bereich', 'beschriftung' => 'Bereich', 'eltern' => 'mandant',
     'werte' => [['id' => '12', 'label' => 'NRW', 'eltern_id' => '3']]],
]);

ScopeCatalog::resolvePersonUsing(fn (string $email) => [
    'zugewiesen' => ['mandant' => [3], 'bereich' => [12]],
    'alle' => ['mandant' => false],
]);

ScopeAssignment::handleUsing(function (string $email, string $ebene, array $ids, ?bool $alle) {
    // Hier liegen die Riegel: Gehoert der Bereich zu einem zugewiesenen
    // Mandanten? Ist der Mandant noch aktiv? AI Brain weiss das nur aus
    // zweiter Hand.
    return ['ok' => true, 'message' => 'Bereiche gesetzt.', 'zugewiesen' => [...], 'alle' => [...]];
});
```

`ids` trägt immer die **vollständige** Liste einer Ebene — wie `sync()`. Eine
leere Liste entzieht; es gibt bewusst kein zuweisen/entziehen wie bei Rollen.

**Ohne Resolver gibt es die Fähigkeit nicht.** Ein Produkt ohne
Zuständigkeiten meldet eine leere Ebenenliste, und in AI Brain erscheint nichts.
Der Schalter ist die Registrierung.

## Nutzerverwaltung: zentral ODER lokal, nie beides

Ist das Produkt an AI Brain angebunden, werden Konten, Rollen, Mandanten und
Bereiche **dort** vergeben — die lokale Maske zeigt nur noch, was gilt.

```env
# auto (Vorgabe): angebunden => brain, sonst lokal
AI_BRAIN_USER_ADMIN=auto
```

Die Vorgabe ergibt sich aus der Anbindung und nicht aus einer Zeile je Site:
Vergisst man sie bei einem Produkt, bliebe dort unbemerkt eine zweite Wahrheit
über dieselben Rechte stehen. Anders als beim Anmelde-Riegel sperrt hier nichts
aus — es verschiebt nur, WO man die Rechte setzt.

Das Produkt hängt den Riegel an seine Verwaltungsroute (Lesen bleibt offen):

```php
Route::resource('users', UserController::class)->middleware('ai-brain.user-admin');
```

Und noch einmal in der Policy, denn ein Riegel vor der Tür sagt nichts über die
Fenster:

```php
public function create(User $nutzer): bool
{
    return Nutzerverwaltung::lokal() && $nutzer->isAdmin();
}
```

Für die Oberfläche: `Nutzerverwaltung::fuerOberflaeche()` liefert `zentral`,
`modus`, `url` und einen Hinweissatz — als geteilte Inertia-Prop oder
View-Variable.

**Nicht betroffen:** der Notzugang (`AI_BRAIN_LOCAL_LOGIN`), das eigene Profil
und die Mitarbeiterdaten des Managers (Urlaub, Stundenlisten, Personalstamm,
Offboarding). Die Grenze ist nicht „hängt an einem Nutzer", sondern
„entscheidet, wer was darf oder sieht".

Wo beides auf **derselben Route** liegt — im Manager trägt `admin/users/{user}`
die Rolle *und* den Urlaubsanspruch —, läuft der Schnitt über die Felder:

```php
[$validated, $entfernt] = Nutzerverwaltung::ohneRechtefelder($validated, [
    'name', 'email', 'password', 'role', 'is_active',
]);

// Still weglassen waere die schlechteste Rueckmeldung von allen.
if ($entfernt !== []) {
    session()->flash('warning', Nutzerverwaltung::abweisung());
}
```

## Konto mit AI Brain verbinden — ohne Anmeldung

Meldet ein Produkt seine Personen selbst an, braucht es trotzdem die
Verbindung zur Person in AI Brain: Daran haengt, in wessen Namen KI-Funktionen
handeln. Eine **angemeldete** Person verbindet ihr Konto ueber denselben
Anmelde-Client und dieselbe Rueckruf-Adresse (`/auth/brain/callback`) — in AI
Brain ist nichts neu einzutragen.

```env
AI_BRAIN_CONNECT_LOGIN=true                  # Vorgabe false
AI_BRAIN_CONNECT_LOGIN_AFTER=/settings/ai-brain
```

Der Schalter ist unabhaengig von `AI_BRAIN_LOGIN`. Steht nur er an, gibt es
keinen Anmeldestart, und der Rueckruf meldet niemanden an. Was mit der
Kennung geschieht, entscheidet das Produkt:

```php
BrainLogin::verbindeUsing(function (User $user, array $person): ?string {
    // $person = ['id' => …, 'name' => …, 'email' => …] aus /api/v1/me
    if (User::where('ai_brain_user_id', $person['id'])->whereKeyNot($user->id)->exists()) {
        return 'Dieses AI-Brain-Konto ist schon mit einer anderen Person verbunden.';
    }

    $user->forceFill(['ai_brain_user_id' => $person['id']])->save();

    return null; // verbunden
});
```

Start: `route('ai-brain-bridge.login.connect')` (natives `<a>`, der Weg fuehrt
aus der Anwendung heraus). Verbunden wird nur, wenn beim Rueckruf noch dieselbe
Person angemeldet ist, die begonnen hat. AI Brain laesst den Weg nur zu, wenn
die Person im Verzeichnis fuer das Produkt freigeschaltet ist
(`may_sign_in`) — beim Abschalten der Anmeldung den Client und die Haken
also stehen lassen.

## Umschaltleiste zwischen den Systemen

Ein Griff am oberen Bildschirmrand: Maus dagegen, und die Systeme fahren aus, in
die sich diese Person anmelden darf. Wer dort steht, entscheidet ausschliesslich
das Verzeichnis in AI Brain — dieses Produkt fragt nur.

```env
AI_BRAIN_SWITCHER=true
```

Eine Zeile im Layout (`resources/views/app.blade.php`), vor `</body>`:

```blade
@aiBrainSwitcher
```

Das war alles. Die Leiste selbst liefert das Paket aus; sie laeuft in React- und
Blade-Anwendungen gleich, weil sie ein Web-Component in reinem JavaScript ist —
ohne Bauschritt in der einbindenden Anwendung.

**Ohne `AI_BRAIN_LOGIN`** zeigt sie die eigenen Eintraege des Produkts (siehe
unten) und die Favoriten des Produkts. Die Systeme aus AI Brain (heute: der Weg zu
AI Brain selbst) erscheinen nur fuer ein **verbundenes Konto** (siehe naechster
Abschnitt). Keine Postfach-Kachel. `/auth/brain/go` fuehrt ohne Sitzung auf die
eigene Anmeldemaske des Produkts, mit dem Ziel als „intended" (AI Brain #10249;
bis dahin gab es die Route nicht, und der Knopf in AI Brain endete auf einer 404).
Bis pm #10190 blieb die Leiste ohne Anmeldeweg ganz weg, bis pm #10219 ohne
Favoriten und ohne AI Brain.

### Mit Inertia: nach An- und Abmelden voll neu laden

Die Leiste steht im Blade-Layout, und Inertia schreibt das Layout nach einer
XHR-Weiterleitung nicht neu. Ohne weiteres Zutun fehlt sie deshalb nach dem
Anmelden, bis man neu laedt, und nach dem Abmelden steht sie noch ueber der
Anmeldemaske (pm Bug #1621). Eine Zeile in `bootstrap/app.php`:

```php
$middleware->web(append: ['ai-brain.leiste-nach-anmeldewechsel']);
```

Wechselt eine Inertia-Anfrage die angemeldete Person und antwortet mit einer
Weiterleitung, wird daraus ein `409` mit `X-Inertia-Location`, und der Browser
laedt das Ziel ganz. Gilt fuer jeden Weg (Passwort, zweiter Faktor, Einladung,
Abmelden, Impersonate). Anfragen ohne `X-Inertia` bleiben unveraendert `302`.

### Am Telefon: Ausloeser in der Kopfleiste des Produkts

Ohne weiteres Zutun sitzt die Leiste am Telefon (bis 767 px) als runder Knopf
unten links. Liegen dort Bedienelemente der Seiten, legt das Produkt einen
eigenen Ausloeser in seine Kopfleiste (pm #10219):

```html
<button type="button" data-peppermint-switcher-ausloeser hidden aria-label="Anwendung wechseln">…</button>
```

Die Leiste blendet ihn ein, sobald sie etwas zu zeigen hat, schaltet beim Tippen
auf und zu, pflegt `aria-expanded` und klappt am Telefon unter ihm auf; der Knopf
unten links entfaellt. Wichtig bei Tailwind: Eine `display`-Klasse schlaegt das
Attribut `hidden`, also `[&[hidden]]:hidden` dazuschreiben. Ohne ein solches
Element bleibt alles wie bisher. Programmatisch: `element.umschalten()` oder
`document.dispatchEvent(new Event('peppermint-switcher:umschalten'))`.

### Favoriten (Stern) — im Produkt

Seit pm #10219 haelt jedes System seine Favoriten selbst, in der Tabelle
`switcher_pins` (Migration im Paket), fuer jede angemeldete Person:

```env
AI_BRAIN_SWITCHER_PINS_STORE=local   # Vorgabe: local ohne AI_BRAIN_LOGIN, brain mit
AI_BRAIN_SWITCHER_PINS_MAX=12
AI_BRAIN_SWITCHER_FARBE="#10b981"    # Punkt; ohne Angabe aus dem Produkt-Slug. Anfuehrungszeichen: sonst liest dotenv # als Kommentar
```

Nur Adressen dieses Produkts (`APP_URL`), jede nur einmal je Person, Symbol aus
der Liste der Leiste. Endpunkt und Antworten sind dieselben wie in AI Brain; die
Leiste merkt keinen Unterschied. Fehlt die Tabelle (Deploy vor `migrate`),
erscheinen keine Favoriten — die Seite laedt trotzdem. Nach dem Umstellen auf
`local` also `php artisan migrate`.

**Uebernahme aus AI Brain:** `php artisan ai-brain:favoriten-uebernehmen` zaehlt
(Trockenlauf). Mit `--ausfuehren` schreibt er: je verbundener Person, in ihrem
Namen gelesen, nur Adressen dieses Produkts, mit Name, Symbol und Reihenfolge;
danach Gegenprobe Quelle = Ziel. Antwortet AI Brain fuer eine Person nicht, wird
nichts geschrieben. Die neuen Zeilen stehen in `storage/app/ai-brain-favoriten/`,
`--zuruecknehmen=<datei>` entfernt genau sie. AI Brain selbst bleibt unveraendert.

## Konto mit AI Brain verbunden — ein Schalter fuer alle Pakete

Funktionen, die es nur mit AI Brain gibt, fragen an **einer** Stelle. Ohne
Verbindung gibt es sie nicht (pm #10219). Der erste Nutzer ist die Leiste: Nur
ein verbundenes Konto sieht dort AI Brain.

```php
Gate::allows('ai-brain.verbunden');      // jedes Paket, ohne Abhaengigkeit auf die Bruecke
$person->can('ai-brain.verbunden');
AiBrain::istVerbunden($person);          // ohne Angabe: die angemeldete Person
```

```blade
@can('ai-brain.verbunden') … @endcan
```

Ohne Bruecke ist die Faehigkeit nicht definiert, und Laravel antwortet `false`.
Wer Persoenliches aus AI Brain zeigt, fragt **vor** dem Abruf: Ohne handelnde
Person ruft die Bruecke als Dienstkonto auf.

**Vorgabe** (`SpaltenKontoverbindung`): Mit `AI_BRAIN_LOGIN` ist jede angemeldete
Person verbunden — sie kommt aus AI Brain. Sonst entscheidet die Spalte
`ai_brain_user_id` (`AI_BRAIN_VERBINDUNG_SPALTE`), gesetzt beim Verbinden (siehe
oben). Eine verbundene Person tritt in AI Brain mit `ai_brain_email`
(`AI_BRAIN_VERBINDUNG_ADRESSE_SPALTE`) auf, wenn vorhanden — das ist auch die
Vorgabe fuer die handelnde Person aller Aufrufe. Eigene Regel:

```php
$this->app->bind(\Peppermint\AiBrainBridge\Kontoverbindung::class, MeineRegel::class);
```

Gate, Fassade, handelnde Person und Leiste folgen dann alle dieser Bindung.

**Was beim Klick passiert.** Der Knopf zeigt auf `/auth/brain/go` des Ziels:
Sitzung vorhanden → sofort weiter, sonst → durch den Anmeldeweg. Wohin es geht,
bestimmt das Zielprodukt ueber `AI_BRAIN_LOGIN_AFTER` — nicht AI Brain.

**Wenn AI Brain ausfaellt**, erscheint keine Leiste. Sie ist Beiwerk und darf nie
der Grund sein, dass eine Seite nicht laedt.

### Eigene Eintraege des Produkts (Module)

Ein Produkt kann der Leiste eigene Eintraege beisteuern — der Manager seine
Module (Manager, Personal, Betriebsmittel). Dafuer bindet es den Vertrag
`Peppermint\AiBrainBridge\Switcher\LokaleEintraege`:

```php
$this->app->bind(LokaleEintraege::class, ModulEintraege::class);
```

Die Eintraege stehen in der Antwort unter `lokal` und nehmen in der Leiste den
Platz des eigenen Systems ein. Sie werden bei **jedem** Aufruf frisch erfragt
und nie mit der Liste von AI Brain zwischengespeichert — ein entzogenes Modul
verschwindet beim naechsten Laden. Welches aktiv ist, sagt `aktuell`; eine
Inertia-Anwendung setzt beim Navigieren zusaetzlich `lokal-aktiv="<schluessel>"`
am Element `<peppermint-app-switcher>`.

Ohne Bindung bleibt alles wie vorher — kein `lokal` in Antwort und Markup.

### Die Postfach-Kachel

In der Leiste sitzt eine Kachel mit der Zahl des Posteingangs. Sie erscheint
nur, wenn das Produkt eine Posteingangs-Seite **und** eine Zahl dazu
registriert hat — ein Symbol, das auf einen 404 führt, ist schlimmer als
keines. Dieselbe Frage beantwortet `SwitcherController::zeigtPostfach()` dem
Produkt, das seine eigene Glocke genau dann weglässt.

Gewählt wird in dieser Reihenfolge:

| | Seite | Zahl |
|---|---|---|
| **1. Vorzug** | `posteingang` — der gemeinsame Posteingang | `inbox.ungelesen` — global, alle Arten und Systeme |
| **2. Rückfall** | `notifications.inbox` — die produkteigene Meldungsseite | `inbox.api.unread-count` — nur die Meldungen dieses Systems |

Bis zum 29.10.2026 stand hier fest der Rückfall. Die Kachel führte damit auf
einen Ausschnitt, während das Posteingangs-Symbol in der Kopfzeile desselben
Produkts auf den gemeinsamen Posteingang ging: zwei Briefkästen mit
verschiedenem Inhalt in derselben Kopfzeile (AI Brain #1152).

Der Rückfall bleibt aus zwei Gründen: Ein Produkt ohne `peppermint/inbox` hat
keine gemeinsame Seite — und zwischen dem Ziehen dieses Pakets und dem Ziehen
des Inbox-Pakets liegt in jedem Produkt eine Lücke, in der die Kachel
stehenbleiben soll statt zu verschwinden.

### Landet man auf der richtigen Seite?

Zeigt `/` im Produkt eine Willkommensseite, landet man beim Umschalten dort —
und muss ein zweites Mal klicken. Angemeldete gehoeren aufs Dashboard:

```php
Route::get('/', function () {
    if (auth()->check()) {
        return redirect()->route('dashboard');
    }

    return redirect()->route('login');
})->name('home');
```

### Anzeige „verbunden" im Personen-Menue (pm #10265)

`Peppermint\AiBrainBridge\Verbund\Verbindungsstand` liefert fuer die angemeldete
Person eine Liste — ein Eintrag je anderem System, fertig fuer die Oberflaeche:

```php
// HandleInertiaRequests::share()
'verbund' => fn () => app(Verbindungsstand::class)->fuer($request->user()),
// [['system' => 'AI Brain', 'verbunden' => true, 'text' => 'Mit AI Brain verbunden', 'url' => '/settings/ai-brain']]
```

- Produkt: Vorgabe `BrueckenVerbindungsstand` — fragt `Kontoverbindung`, also dieselbe
  Stelle wie Gate und Leiste. Ohne eingerichtete Bruecke: leere Liste, die Oberflaeche
  zeigt nichts. Name und Ziel-Route: `verbindung.anzeige_name`,
  `verbindung.einstellungen_route` (Vorgabe `settings.ai-brain`; fehlt sie, `url` null).
- Hub (AI Brain): bindet seine eigene Umsetzung (`bindIf`), dort liegen die Produkte.

**Die Wahrheit ist die Spalte im Produkt.** AI Brain misst sie ueber `users.list`
(Feld `ai_brain_user_id`). Damit es nicht bis zur naechsten Messung nachlaeuft, meldet
`Verbund\Kontomeldung::melden($person)` das Ereignis `konto.verbindung`
(`{product_user_id, brain_user_id|null}`) nach der Antwort. Das Verbinden ueber
`/auth/brain/verbinden` ruft es selbst; das Trennen liegt im Produkt und ruft es dort.

## Status
v0.1.

✅ **MCP-Transport gegen das echte `/mcp/brain` (laravel/mcp) verifiziert**:
`initialize` → 200 `application/json` + `MCP-Session-Id`; `tools/call`
liefert `result.content[].text`. OAuth client-credentials (`mcp:use`)
funktioniert. (laravel/mcp akzeptiert `tools/call` auch ohne Session.)

Offen (P2): Outbox für garantierte Event-Zustellung; Tool-/Event-Katalog-
Generierung; AI-Brain-Seite `/api/v1/events` (Event-Bus, AI-Brain Task #2116).
