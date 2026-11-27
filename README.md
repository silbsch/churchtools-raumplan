# ChurchTools-Raumbelegung für PHP und Plesk

Die Anwendung zeigt eine öffentliche Wochenübersicht bestätigter Raumbelegungen. Bei den freigegebenen Räumen können Gäste ohne Konto eine Anfrage stellen. ChurchTools erhält die Anfrage mit dem Status **Wartet auf Bestätigung**. Die zuständige Person bearbeitet sie dort.

Der PHP-Server greift per HTTPS mit `Authorization: Login …` auf ChurchTools zu. Der Browser erhält die eingestellten Raumnamen, die belegten Zeiten und den Hinweis „Belegt“. Titel, Buchungsdetails und der Token bleiben serverseitig.

## Installation auf einer bestehenden Subdomain

Vorausgesetzt sind **PHP 8.2 oder neuer** und die PHP-Erweiterung **cURL**. Wenn diese Voraussetzungen auf der Subdomain bereits erfüllt sind, könnt ihr die Einstellungen für die vorhandenen PHP-Anwendungen weiterverwenden.

1. Das ZIP lokal entpacken. In Plesk unter **Websites & Domains → Hosting-Einstellungen** der Subdomain das aktuelle **Dokumentenstammverzeichnis** nachsehen und es als Ziel für den öffentlichen Ordner verwenden.
2. Den Ordner `httpdocs` direkt **in** das Dokumentenstammverzeichnis kopieren. Den Ordner `raumbelegung` neben das Dokumentenstammverzeichnis legen, außerhalb aller öffentlich erreichbaren Webverzeichnisse:

   ```text
   /var/www/vhosts/example.org/
   ├── httpdocs/
   │   ├── index.php
   │   ├── api.php
   │   ├── app.css
   │   └── view.js
   └── raumbelegung/
       ├── config.php
       ├── app.php
       ├── churchtools.php
       ├── check.php
       ├── storage.php
       └── web.php
   ```

```text
   /var/www/vhosts/example.org/
   ├── httpdocs/
   │   ├── omoc-sync
   │   |   ├── index.php
   │   |   ├── api.php
   │   |   ├── app.css
   │   |   └── view.js
   │   ├── raumbelegung
   │   |   ├── index.php
   │   |   ├── api.php
   │   |   ├── app.css
   │   |   └── view.js
   |   └── termine
   |       ├── index.php
   │       ├── api.php
   │       ├── app.css
   │       └── view.js
   └── churchtools/
       ├── config.php
       ├── app.php
       ├── churchtools.php
       ├── check.php
       ├── storage.php
       └── web.php
```

   Falls der Nachbarordner ebenfalls im Web erreichbar ist, einen anderen privaten Pfad wählen und `$privateDir` in `raumbelegung/api.php` entsprechend anpassen. Wenn `open_basedir` den Zugriff begrenzt, den konkreten privaten Pfad in den PHP-Einstellungen zulassen. PHP muss in diesem Ordner den Unterordner `runtime` erstellen und beschreiben können. Der Cache und die Dateisperren verwenden diesen Ordner.
3. Die Seite unter `https://subdomain.example.org/raumbelegung/` aufrufen. Alternativ funktioniert der direkte Aufruf von `/raumbelegung/index.php`. Bei einer bestehenden Rewrite-Regel, die alle URLs an eine andere Anwendung umleitet, muss diese die vorhandenen Dateien und den Ordner `/raumbelegung/` durchlassen.

Das Paket verwendet direkte PHP-Dateiaufrufe. Es bringt keine Rewrite-Regeln, Composer-Pakete oder Datenbank mit.

## ChurchTools verbinden

1. In ChurchTools einen eigenen Integrationsbenutzer einrichten. Er braucht Leserechte für die vorgesehenen Räume und das Recht, für die anfragbaren Räume Buchungsanfragen zu stellen. Genehmigungsrechte sind dafür entbehrlich. Den Login-Token aus seinem Profil abrufen.
2. In `raumbelegung/config.php` die Dummy-Adresse `https://gemeinde.example.org` durch eure ChurchTools-Basisadresse ohne `/api` ersetzen und den Token in `token` eintragen.
3. In `rooms` die Beispielräume durch eure Ressourcen-IDs, öffentlichen Namen und eindeutigen Schlüssel ersetzen. Die IDs stehen in der Antwort von `GET /api/resource/masterdata` oder lassen sich mit `php check.php --rooms` ausgeben. `requestable` steuert, ob der Raum im Formular angeboten wird. Bei Bedarf `siteName`, `timeZone` und `privacyUrl` anpassen.
4. Für online anfragbare Räume in ChurchTools die automatische Bestätigung ausschalten und eine zuständige Person eintragen. Das Formular erstellt Einzelanfragen für Räume ohne Pflicht-Kalendertermin. Räume mit Pflicht-Kalendertermin lassen sich mit `requestable => false` in der Wochenansicht anzeigen.

## Prüfen und freischalten

1. Im privaten Ordner per SSH mit der für die Subdomain vorgesehenen PHP-Version `php check.php` ausführen. Der Befehl prüft Verbindung, Raum-IDs, Leserechte und das OpenAPI-Schema für Buchungsanfragen. Dabei entsteht kein Eintrag in ChurchTools. Je nach Plesk-Installation steht die passende CLI etwa unter `/opt/plesk/php/8.3/bin/php` zur Verfügung.
2. Auf der Website eine bekannte Belegung vergleichen. Falls ihr Serien oder Vor- und Nachlaufzeiten verwendet, auch dafür einen Termin prüfen. Die Wochenübersicht zeigt bestätigte Belegungen. Offene Anfragen werden während der serverseitigen Konfliktprüfung berücksichtigt. Bei einem Verbindungsfehler nach Ablauf der 30 Sekunden Cachezeit meldet die Seite, dass die Belegung nicht geladen werden konnte.
3. In der privaten `config.php` `requestsEnabled` auf `true` setzen. Eine Testanfrage senden und in ChurchTools prüfen, ob sie als **Wartet auf Bestätigung** ankommt. Die zuständige Person antwortet den Anfragenden über die angegebene E-Mail-Adresse. Wenn der Schreibtest scheitert, hilft die Swagger-Oberfläche eurer Instanz unter `/api` beim Abgleich des Endpunkts `POST /bookings`.
