# filestead_reader - Markdown- und HTML-Leseansicht für Nextcloud

Name seit der Umbenennung unter die Dachmarke Filestead: **Filestead Reader** (deutsch
"Filestead Leseansicht"), Kennung `filestead_reader`, Autor Razluhk. Davor, seit 1.0.0
(2026-10-23): **Markdown and HTML Reader** (deutsch "Markdown- und HTML-Leseansicht"),
Kennung `html_viewer`. Die App ist eine Leseansicht, kein Universalbetrachter: Markdown und HTML
werden auf dem Server gesetzt und ohne Skripte gezeigt.

Nextcloud liefert HTML-Dateien bewusst nur als Download aus. Würde eine
`.html`-Datei inline unter der Nextcloud-Origin gerendert, liefe fremdes
JavaScript mit Session-Cookie, Request-Token und WebDAV-Zugriff des angemeldeten
Nutzers. Eine geteilte Datei wäre damit eine Ein-Klick-Kontoübernahme.

Diese App macht die Datei ansehbar, ohne diese Schutzschicht zu öffnen.

Seit 0.3.0 gilt derselbe Weg für **Markdown**: die Datei wird serverseitig
gesetzt und als reine Leseansicht gezeigt. Siehe [Markdown-Ansicht](#markdown-ansicht).

## Integration

Die App hat **keinen eigenen Menüpunkt und keine eigene Seite**. Sie registriert
sich als Handler bei Nextclouds Viewer (`OCA.Viewer.registerHandler`) für
`text/html`, `application/xhtml+xml` und `text/markdown`. Ein Klick auf eine
solche Datei öffnet sie dadurch genau wie ein PDF, überall wo der Viewer benutzt
wird: Dateien, Favoriten, Mit mir geteilt, Talk.

Das Skript wird auf `BeforeTemplateRenderedEvent` geladen, also auf jeder
gerenderten Seite, nicht nur in der Dateien-App.

**Warum es zusätzlich eine eigene Dateiaktion gibt:** die Text-App beansprucht
`text/html` ebenfalls (ihr Klartext-Leser, siehe `text/js/text-viewer.mjs`) und
registriert ihren Handler vor uns. Die Viewer-eigene Aktion `view` nimmt den
Handler, der den Mimetype zuerst beansprucht hat, also Text. Deshalb registriert
die App eine eigene Standardaktion mit `order: -100`: die Dateien-App sortiert
die Aktionen nach `order` und nimmt die erste mit `default`, und die
Viewer-Aktion trägt gar keine Ordnung (zählt als 0). Die Aktion ruft
`OCA.Viewer.openWith('filestead_reader', …)` und nagelt den Handler damit fest,
statt sich auf die Registrierungsreihenfolge zu verlassen.

**Bekannte Enge dabei:** `registerHandler()` in Viewer 6.0.0 überspringt jeden
Mimetype, den ein anderer Handler zuerst beansprucht hat, und meldet das nur als
Konsolenfehler. Weil die Text-App `text/html` vor uns beansprucht, gehört uns
faktisch nur der Platz für `application/xhtml+xml`. Das reicht, weil `openWith()`
den Handler über alle Plätze hinweg per ID auflöst. Beansprucht aber irgendwann
eine App auch `application/xhtml+xml`, ist unser Handler nicht mehr auffindbar
und der Klick fällt stillschweigend auf den fremden Handler zurück. Wenn HTML
plötzlich wieder im Klartext-Leser landet, ist das die erste Stelle zum
Nachsehen.

**Standardaktion abschaltbar (seit 1.0.0):** Wer den Klick bei der Text-App
lassen will, setzt

```bash
occ config:app:set filestead_reader default_action --value=no
```

Dann bleibt "In Leseansicht öffnen" ein Menüpunkt ohne Standard (order 50),
der Klick läuft wie ohne die App. `LoadViewerScriptListener` liefert den
Schalter als Initial State `default_action` auf jeder Seite, `src/main.js`
liest ihn mit `loadState` (Vorgabe: an). Zurück mit `--value=yes` oder
`occ config:app:delete filestead_reader default_action`.

## Abgrenzung zu anderen Viewern (gemessen 2026-10-24 auf :8082)

Der **Universal File Viewer** (`fileviewer` 0.5.9, Flyfish, 200+ Formate)
beansprucht `text/markdown` und `text/html` ebenfalls, kommt auf einer Instanz
mit der Text-App aber nie an eine Markdown-Datei: der Viewer überspringt belegte
Mimetypes, und `fileviewer` registriert keine eigene Dateiaktion. Erzwungen per
`openWith('fileviewer')` zeigt er Markdown ohne Inhaltsverzeichnis, ohne
Fußnoten (`[^1]` bleibt Text), ohne Hinweiskästen (`[!WARNING]` bleibt Text),
ohne Diagramme und ohne Kopfdaten; sein Rahmen läuft mit `allow-scripts`, und
er fordert externe Bilder an (gestoppt nur durch die CSP). Paket 102 MB, 280 MB
entpackt (WASM und Schriften). Diese App: unter 1 MB, keine Skripte im Rahmen,
keine externe Anfrage, Inhaltsverzeichnis, Fußnoten, Hinweiskästen, Graphviz,
Kopfdaten, Übergabe an die Text-App. Die Text-App selbst rendert Markdown im
Editor, ohne Härtung, Inhaltsverzeichnis oder Diagramme.

## Zwei Modi

**Original** zeigt das Dokument unverändert, in einem `<iframe>` mit
`sandbox`-Attribut und zusätzlich mit einer `sandbox`-CSP auf der Antwort selbst.
Das Dokument landet dadurch in einer opaken Origin: keine Skriptausführung, kein
Cookie, kein `localStorage`, kein Zugriff auf die einbettende Seite. Layout und
CSS bleiben erhalten.

**Bereinigt** baut das Dokument serverseitig aus einer Positivliste neu auf
(`lib/Service/HtmlSanitizer.php`): erlaubte Elemente, erlaubte Attribute je
Element, `href` nur mit http/https/mailto, `src` nur als eingebettetes
Rasterbild, `style` nur ohne `url()`/`@import`/`expression`. Alles andere wird
entfernt oder ausgepackt.

Beide Schichten sind unabhängig; keine wird für sich als vollständig
vorausgesetzt.

## Markdown-Ansicht

Nextclouds Text-App rendert Markdown durchaus, aber im Editor-Rahmen und mit
ihrer eigenen, editorseitigen Behandlung von eingebettetem HTML. Diese App macht
zwei andere Dinge: sie setzt den Text als **Leseansicht**, und sie schickt das
Ergebnis durch **dieselbe Positivliste wie eine fremde HTML-Datei**.

Der Weg ist festgelegt und hat keinen Vorbeiweg am Filter:

```
Markdown -> CommonMark -> Nachbearbeitung -> HtmlSanitizer -> fertige Seite
```

**Was gerendert wird:** CommonMark plus Tabellen, Durchstreichungen, Autolinks
und Aufgabenlisten, dazu Fußnoten, Definitionslisten und YAML-Frontmatter als
Kopfblock. Ab drei Überschriften entsteht ein Inhaltsverzeichnis. Codeblöcke mit
Sprachkennung werden **serverseitig** eingefärbt (`scrivo/highlight.php`), damit
im Dokument kein Skript nötig ist.

**Bilder aus der Instanz** werden eingebettet: ein relativer Pfad wird relativ
zur `.md`-Datei im Ordner des angemeldeten Nutzers aufgelöst und als `data:`-URI
eingesetzt (`InlineImageResolver`, Pfadlogik in `DocumentPath`). Ein führender
Schrägstrich meint die Wurzel der eigenen Dateien. Grenzen: 2 MB je Bild, 12 MB
je Dokument, nur PNG/JPEG/GIF/WebP, **kein SVG** (kann Skript tragen), und kein
Ausbruch aus dem Nutzerordner.

Damit funktionieren auch die Bilder, die beim Bearbeiten in der Text-App
eingefügt wurden: die landen in `.attachments.<fileId>/` neben dem Dokument
(`AttachmentService.php`) und werden als gewöhnliche relative Referenz
geschrieben.

Was sich nicht auflösen lässt, hinterlässt keine leere Fläche, sondern einen
Hinweis: bei einer lokalen Referenz **mit dem Pfad**, der nicht gefunden wurde,
damit man weiß, welche Datei wohin gehört. Bei einer externen URL steht nur, dass
sie nicht geladen wurde: der fremde Hostname hat im Dokument nichts verloren, und
"absichtlich abgelehnt" ist die ganze Information.

**Zwei Modi:** *Gerendert* und *Quelltext* (unverändert, mit Zeilennummern).
Die HTML-Modi `original`/`clean` gelten nur für HTML-Dateien und umgekehrt; eine
falsche Kombination beantwortet der Endpunkt mit 400.

**Bearbeiten** ist bewusst *kein* dritter Modus, sondern ein Weg hinaus: der
Knopf ruft `OCA.Viewer.openWith('text', {path})` und übergibt den offenen Viewer
an die Text-App. Damit hängt die App an einer Handler-ID, die die Text-App
ohnehin registriert, statt an deren Einbett-API `OCA.Text.createEditor`. Diese
hätte einen fremden Vue-Editor samt Sitzung und Lebenszyklus in unsere
Komponente geholt, und aus einer Anwendung, die fremde Inhalte abgeschottet
*anzeigt*, eine gemacht, die auch einen schreibenden Editor beherbergt. Der
Preis der kleinen Lösung: es gibt keinen Knopf zurück in die Leseansicht, man
schließt und öffnet die Datei erneut.

Der Knopf erscheint nur, wenn er auch funktionieren kann: Markdown,
Schreibrecht (`mayEdit` liest die WebDAV-Buchstaben oder die Zahl), absoluter
Pfad (der Viewer weist alles andere ab) und eine geladene Text-App. Unser
Skript läuft auf jeder Seite, ihres nicht.

**Hell/Dunkel:** das Dokument liegt in einer opaken Origin und erbt **keine**
CSS-Variablen von Nextcloud. Die Komponente liest deshalb draußen Nextclouds
`--color-main-background`, entscheidet daraus hell oder dunkel und hängt das als
`theme` an die URL; der Server liefert die passende Palette mit. Ein
`prefers-color-scheme` im Dokument wäre falsch: es würde eine feste Auswahl
("immer hell") des Nutzers überstimmen.

### Diagramme aus Text

Ein Codeblock mit der Sprache `dot` oder `graphviz` wird **serverseitig** zu
einem PNG gezeichnet und wie jedes andere Bild als `data:`-URI eingebettet
(`lib/Service/DiagramRenderer.php`). Damit gibt es Diagramme, ohne die Sandbox
anzufassen: im Dokument läuft weiterhin kein Skript.

````markdown
```dot
digraph { rankdir=LR; Anfrage -> Pruefung -> Ausgabe }
```
````

**Mermaid wird nicht unterstützt**, weil es eine JavaScript-Bibliothek ist. Sie
im Dokument laufen zu lassen hieße `allow-scripts` in der Sandbox, also die
zweite Schutzschicht aufzugeben - gerade bei Markdown mit eingebettetem
Fremd-HTML.

**Graphviz ist eine optionale Systemabhängigkeit.** Ist `dot` nicht vorhanden,
bleibt der Block ein hervorgehobener Codeblock; die App funktioniert
unverändert weiter.

Welche Systempakete die App erwartet, steht in `filestead_reader/requirements.txt` -
eine Zeile je Paket, mit dem Vermerk, ob es Pflicht oder optional ist. Die
Datei ist die eine Liste, aus der sowohl der Mensch als auch das Skript liest:

```bash
wsl -d Ubuntu -- bash -lc 'docker cp scripts/install_requirements.sh nextcloud-test-app:/tmp/ && docker exec -u root nextcloud-test-app sh /tmp/install_requirements.sh'
```

Mit `--check` installiert es nichts, sondern meldet nur, was fehlt, und endet
dann mit einem Fehlercode - damit lässt es sich in einen Deploy hängen.

**Das bleibt ein Notnagel:** ein Paket, das in einen laufenden Container
installiert wird, ist nach dessen Neubau wieder weg. Dauerhaft gehört es ins
Image oder in die Compose-Datei; `requirements.txt` ist die Liste, aus der man
beides speist.

**Der Diagrammquelltext ist fremder Text, der an ein externes Programm geht.**
Deshalb:

- Der Prozess wird **ohne Shell** gestartet (`proc_open` mit Argumentliste), es
  gibt also keine Befehlszeile, in die sich etwas einschleusen ließe.
- Nach 8 Sekunden wird er hart beendet, damit ein pathologischer Graph keinen
  Worker belegt. stderr wird mitgelesen, sonst blockiert eine volle Pipe.
- Attribute, mit denen Graphviz **Dateien von der Platte liest** (`image`,
  `shapefile`, `imagepath`, `fontpath`, `stylesheet` …), führen dazu, dass das
  Diagramm **abgelehnt** wird. Nicht bereinigt, sondern abgelehnt: an einer
  Quelle, die man nur halb versteht, wird nicht herumgeschnitten. Der Leser
  sieht "Diagramm konnte nicht gezeichnet werden".
- Die Ausgabe wird nur eingebettet, wenn sie wirklich mit der PNG-Signatur
  beginnt, und ist auf 4 MB begrenzt (Quelltext auf 32 KB).
- Der Prozess bekommt eine leere Umgebung bis auf `PATH`, damit `GV_FILE_PATH`
  die Dateitür nicht wieder öffnet.

Abbildungen dürfen im Layout **breiter sein als die Lesespalte** (bis 68rem,
begrenzt auf die Fensterbreite), weil ein Flussdiagramm in Textbreite gequetscht
unlesbar wird.

**Entscheidungen, die man kennen sollte:**

- Die Sammelerweiterung `GithubFlavoredMarkdownExtension` wird **nicht** benutzt.
  Sie enthält `DisallowedRawHtml`, das Tags wie `<script>` in sichtbaren Text
  umschreibt: der Quelltext des Skripts stünde dann vor dem Leser, und der
  Sanitizer, der das Element samt Inhalt entfernt hätte, bekäme es nie zu sehen.
  Die GFM-Teile werden deshalb einzeln eingehängt.
- Aufgabenlisten werden zu ausgezeichnetem Text umgeschrieben. Ein
  Formularelement hat in einer Leseansicht nichts verloren, deshalb kommt aus
  dem Renderer nie ein `<input>` heraus.
- Klassen und Ids überleben den Filter nur mit unseren eigenen Präfixen
  (`md-`, `hljs`, `language-`, `footnote`), siehe `SanitizerProfile`. Umlaute in
  Anker-Ids sind erlaubt, weil deutsche Überschriften sonst ein
  Inhaltsverzeichnis erzeugen würden, dessen Links ins Leere zeigen.
- Ein Link auf ein Fragment (`#kapitel`) bekommt **kein** `target="_blank"`,
  sonst öffnet jeder Sprung aus dem Inhaltsverzeichnis ein leeres Fenster.

## Sicherheitsentscheidungen, die man nicht umdrehen darf

- `allow-scripts` und `allow-same-origin` dürfen **nie zusammen** in der Sandbox
  stehen: gemeinsam kann sich das Dokument selbst aus der Sandbox nehmen. Die
  Tokens stehen an genau zwei Stellen und müssen synchron bleiben:
  `SandboxPolicy::SANDBOX_TOKENS` und `IFRAME_SANDBOX` in
  `src/FilesteadReaderComponent.js`.
- Die CSP wird als **roher Header** gesetzt, nicht über Nextclouds Policy-Objekt.
  Das Objekt kennt `sandbox` nicht, und `CSPMiddleware::afterController`
  verschmilzt jede Policy, die nicht exakt `EmptyContentSecurityPolicy` ist, mit
  der Standard-Policy und würde unsere damit aufweichen.
  `Response::getHeaders()` legt explizit gesetzte Header über den generierten,
  deshalb funktioniert der rohe Header.
- Die Datei-ID wird ausschließlich über den Benutzerordner des angemeldeten
  Nutzers aufgelöst. Fremde IDs ergeben 404.
- Auch die Fehlerseiten des Endpunkts tragen die Sandbox-CSP, weil die Route als
  Top-Level-Navigation erreichbar ist.

## Bewusste Grenzen

- Externe Bilder, Schriften und Stylesheets werden **nicht** geladen. Die
  Darstellung kann von der in einem normalen Browser-Tab abweichen. Das ist
  gewollt: ein Remote-Request würde IP und Referrer des Lesers an Dritte geben.
- Kein JavaScript, auch nicht im Original-Modus. Für Dokumente, die ihren Inhalt
  erst per Skript aufbauen, ist diese App der falsche Weg. Dafür bräuchte es
  eine eigene Content-Origin (siehe unten).
- Dateien über 5 MB werden abgelehnt.

### Wenn irgendwann echtes JavaScript nötig wird

Dann führt kein Weg an einer **separaten Origin** vorbei: eigener Hostname,
auf den der Session-Cookie nicht gescoped ist, Auslieferung über kurzlebige
signierte Token-URLs statt über die Session, und weiterhin Einbettung im
Sandbox-iframe. Erst dann darf ein Dokument Skripte ausführen, weil auf dieser
Origin nichts Angreifbares liegt. Das kostet DNS, Zertifikat, Reverse-Proxy-Regel
und ein Token-Konzept, und ist für eine Einzelinstanz meist überdimensioniert.

## Aufbau

```
filestead_reader/
  appinfo/            info.xml, routes.php
  lib/AppInfo/        Application.php (App-ID, Mime-Listen, Größenlimit)
  lib/Controller/     DocumentController.php (Auslieferung, Modus je Dateityp)
  lib/Http/           SandboxPolicy.php (die CSP)
  lib/Service/        HtmlSanitizer.php (Positivliste)
                      SanitizerProfile.php (was ein Lauf zusätzlich zulässt)
                      MarkdownRenderer.php (Markdown -> Seite)
                      MarkdownStylesheet.php (die zwei Paletten)
                      DiagramRenderer.php (dot-Bloecke zu Bildern)
                      InlineImageResolver.php (Bilder einbetten)
                      DocumentPath.php (Pfadauflösung, reine Zeichenkettenarbeit)
  lib/Listener/       LoadViewerScriptListener.php (lädt das Skript überall)
  src/                main.js (Viewer-Registrierung),
                      FilesteadReaderComponent.js (Vue-2-Komponente),
                      urls.js, theme.js
  js/                 Build-Ergebnis, wird ausgeliefert
  composer/           mitgelieferte PHP-Abhängigkeiten (siehe unten)
  requirements.txt    erwartete Systempakete (siehe unten)
  tests/php/          HtmlSanitizerTest.php, MarkdownRendererTest.php
                      (beide ohne PHPUnit lauffähig)
  tests/frontend/     urls.test.js, register.test.js, theme.test.js (vitest)
scripts/
  smoke_teststation.sh      End-to-End-Prüfung gegen eine echte Instanz
  check_script_loading.sh   prüft, ob das Skript auf allen Seiten geladen wird
  install_requirements.sh   installiert die Systempakete aus requirements.txt
```

## Mitgelieferte Abhängigkeiten

Nextcloud bringt keinen Markdown-Parser mit, deshalb liegen `league/commonmark`,
`scrivo/highlight.php` und `symfony/yaml` im Ordner `composer/` (rund 4,6 MB).
Dazu kommt Graphviz als **optionale Systemabhängigkeit**, siehe
[Diagramme aus Text](#diagramme-aus-text).

Zwei Fallen dabei:

- Der Ordner muss **`composer/`** heißen, nicht `vendor/`: Nextcloud lädt
  ausschließlich `<app>/composer/autoload.php` (`OC_App::registerAutoloading`).
  Deshalb steht `"vendor-dir": "composer"` in der `composer.json`.
- Sobald diese Datei existiert, registriert Nextcloud **keinen PSR-4-Fallback
  mehr** für den App-Namespace. Die `composer.json` muss `OCA\FilesteadReader\`
  deshalb selbst auf `lib/` legen, sonst antwortet jede Route mit 500 und
  `Class "OCA\FilesteadReader\Controller\DocumentController" does not exist`.

Aktualisieren (im Container, weil auf dem Host kein PHP liegt):

```bash
wsl -d Ubuntu -- bash -lc 'docker exec nextcloud-test-app sh -c "cd /tmp/app && php /tmp/composer update --no-interaction"'
```

Die Komponente ist im **Vue-2-Stil** (`render(h)`) geschrieben, weil der Viewer
auf Nextcloud 33 ein Vue-2-Build ist (`_plugin-vue2_` in seinen Chunks). Bei
einem Sprung auf einen Vue-3-Viewer muss sie umgeschrieben werden.

## Bauen

```bash
cd filestead_reader
npm install
npm run build   # erzeugt js/main.js
npm test
```

Nach jeder Änderung an ausgelieferten Dateien die `<version>` in
`appinfo/info.xml` hochziehen, sonst liefert Nextcloud die alte, mit der
App-Version gecachte JS/CSS-Datei aus.

## Auf der Teststation ausrollen (:8082, Docker CE in WSL)

```bash
wsl -d Ubuntu -- bash -lc 'rm -rf /tmp/hvdep && mkdir -p /tmp/hvdep && cp -r /mnt/f/Programme/html-viewer/filestead_reader /tmp/hvdep/filestead_reader && rm -rf /tmp/hvdep/filestead_reader/node_modules && docker exec nextcloud-test-app rm -rf /var/www/html/custom_apps/filestead_reader && docker cp /tmp/hvdep/filestead_reader nextcloud-test-app:/var/www/html/custom_apps/filestead_reader && docker exec nextcloud-test-app chown -R www-data:www-data /var/www/html/custom_apps/filestead_reader && docker exec -u www-data nextcloud-test-app php occ app:enable filestead_reader'
```

`custom_apps` ist Pflicht, `apps` ist nicht beschreibbar. Nach einer geänderten
`<version>` verlangt Nextcloud einmal ein Update, sonst antworten alle Seiten mit
dem Upgrade-Hinweis und laden keine App-Skripte mehr:

```bash
wsl -d Ubuntu -- bash -lc 'docker exec -u www-data nextcloud-test-app php occ upgrade'
```

Wird nur **eine einzelne PHP-Datei** nachgeschoben, statt die App neu zu
kopieren, hält der Opcache die alte Fassung noch bis zu eine Minute fest. Die
Antwort sieht dann unverändert aus, obwohl die Datei im Container schon neu ist.
Deterministisch wird es mit einem Neustart:

```bash
wsl -d Ubuntu -- bash -lc 'docker restart nextcloud-test-app'
```

Mehrzeilige Befehle nicht inline an `wsl` übergeben: die Zeilenumbrüche gehen
verloren und die Variablen der zweiten Zeile sind leer. Entweder mit `&&`
verketten oder als Datei hineinkopieren.

Danach der Smoke-Test:

```bash
wsl -d Ubuntu -- bash -lc 'docker cp /mnt/f/Programme/html-viewer/scripts/smoke_teststation.sh nextcloud-test-app:/tmp/smoke.sh && docker exec nextcloud-test-app sh /tmp/smoke.sh'
```

## Prüfstand

- `tests/php/HtmlSanitizerTest.php`: 35 Prüfungen, im Container mit
  `php tests/php/HtmlSanitizerTest.php`
- `tests/php/MarkdownRendererTest.php`: 146 Prüfungen (Rendering, rohes
  HTML im Markdown, Hervorhebung, Fußnoten, Inhaltsverzeichnis, Frontmatter
  inklusive kaputtem YAML und Datumswerten (seit 1.0.0 bleibt `2026-10-24`
  ein Datum, vorher machte Symfonys YAML-Parser einen Zeitstempel daraus;
  eigener `DatedFrontMatterParser`), Themes, Quelltextmodus mit Verstärkungs- und
  Kappungsgrenze, Graphviz-Dateisperre über HTML-Labels, Pfadauflösung,
  Meldung bei fehlenden Bildern, plus der Wächter, der jede vom Renderer
  ausgegebene CSS-Klasse durch das Sanitizer-Profil schickt). Die
  Graphviz-Prüfungen laufen nur, wo `dot` vorhanden ist. Braucht `composer/`,
  läuft deshalb dort, wo die Abhängigkeiten liegen.
- `tests/php/InlineImageResolverTest.php`: 15 Prüfungen der Größenbudgets
  (2 MB je Bild, 12 MB je Dokument), entschieden auf den tatsächlich
  gelesenen Bytes, inklusive der Budget-Nachbelastung wiederholter Bilder;
  läuft ohne Nextcloud, die OCP-Typen sind gefakt.
- `npm test`: 51 Prüfungen auf URL-Bau, Themeerkennung, Registrierung (gegen die
  Validierungsregeln des Viewers, inklusive des Schalters `default_action`),
  Lade-Meldung an den Viewer, die gerenderte
  Komponente, die Bedingungen des Bearbeiten-Knopfes und den Gleichstand der
  doppelt gepflegten PHP/JS-Konstanten (Mimes, Modi, Themes, Sandbox-Tokens)
- `scripts/smoke_teststation.sh`: 69 Prüfungen gegen die laufende Instanz
  (Header, alle Modi, Bildeinbettung inklusive Text-App-Anhang, 5-MB-Grenze,
  Diagramm-Budget, Quelltextansicht bei sehr vielen Zeilen, Graphviz-HTML-Label
  abgewiesen, ETag/304-Revalidierung, 404/400, anonymer Zugriff). Räumt bei
  Abbruch per `trap` auf; Zugangsdaten über `SMOKE_USER`/`SMOKE_PASS`/`SMOKE_BASE`
  überschreibbar.
- `scripts/check_script_loading.sh`: prüft Dateien, Talk, Dashboard, Favoriten
  und Einstellungen auf das eingebundene Skript
- `scripts/verify_review_findings.sh`: Stichproben gegen die laufende Instanz
  (CSP-Header, Verhalten bei kaputtem `mode`, anonymer Zugriff)

## Für den App Store packen

`scripts/package_appstore.sh` baut `dist/filestead_reader-<version>.tar.gz` über
eine Einschlussliste (appinfo, lib, l10n, js, css, img, composer) - Quell- und
Testdateien können so nie versehentlich mitreisen. Das Skript verweigert die
Arbeit, wenn `js/main.js` älter ist als `src/`. Vor dem ersten Upload müssen
in `appinfo/info.xml` die auskommentierten Store-URLs (`website`, `bugs`,
`repository`, `screenshot`) auf das öffentliche Repo zeigen; signiert wird mit
dem Zertifikat aus dem Store-Entwicklerkonto (Befehl gibt das Skript aus).
Die Prüfung auf diese Einträge entfernt Kommentare seit 1.0.0 als Ganzes
(mehrzeilig), vorher übersah sie die inneren Zeilen des Platzhalter-Kommentars.

Store-Bildschirmfotos (1280 x 860) liegen in `docs/screenshots/`:
`leseansicht-hell.png`, `leseansicht-dunkel.png` (Markdown-Leseansicht mit
Kopfdaten, Inhaltsverzeichnis, Tabelle, Aufgaben) und `html-original.png`
(HTML im Original-Modus). Stand 1.0.0 (2026-10-24): Tarball
`dist/html_viewer-1.0.0.tar.gz` (688 KB), frisch auf :8082 installiert, Smoke
69/69, PHP 35 + 146 + 15, vitest 51.

Die Oberflächentexte sind seit der Store-Vorbereitung englische Quellstrings
mit Übersetzungen in `l10n/` (aktuell Deutsch); neue Texte gehören in beide
`l10n/de*`-Dateien.
