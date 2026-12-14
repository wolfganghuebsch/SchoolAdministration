# Schulverwaltung für ILIAS 10 (SchoolAdministration)

[English](README.md) · **Deutsch**

Magazin-Objekt-Plugin für ILIAS 10 (ID `xsa`) für den Schulalltag. Ein Objekt „Schulverwaltung“ enthält Module; das erste ist der **Ausbildungssprechtag**: Klassenliste einlesen, Briefe mit Zugangsdaten an die Betriebe schreiben und die Ausbilder Termine bei den Lehrkräften buchen lassen. Das Plugin arbeitet mit ILIAS-eigenen Objekten (Gruppen, Buchungspools, Rollen, lokale Konten, Mail) und legt nur eine einfachere Oberfläche darüber. Deutsch und Englisch.

Inhalt: [Schnellinstallation](#schnellinstallation) · [ILIAS in Docker](#ilias-in-docker) · [Aktualisieren](#aktualisieren) · [Deinstallieren](#deinstallieren) · [Überblick](#überblick) · [Datenschutz](#datenschutz) · [Lizenz](#lizenz)

## Schnellinstallation

Unter Debian oder Ubuntu, direkt auf dem Server, mit `sudo`. Für Docker siehe [ILIAS in Docker](#ilias-in-docker). Nur die erste Zeile anpassen, dann den ganzen Block auf einmal kopieren:

```sh
ILIAS=/var/www/html/ilias                          # ILIAS-Hauptverzeichnis, anpassen
P=$ILIAS/public/Customizing/global/plugins/Services/Repository/RepositoryObject
OWNER=$(stat -c '%U' "$ILIAS")                     # Besitzer des ILIAS-Verzeichnisses ermitteln
[ "$OWNER" = root ] && OWNER=www-data              # nie als root: dann der Webserver-Benutzer
sudo apt-get update
sudo apt-get install -y git
sudo apt-get install -y --no-install-recommends libreoffice-writer-nogui fonts-crosextra-carlito fonts-crosextra-caladea fonts-liberation
sudo mkdir -p "$P" && sudo chown "$OWNER": "$P"
sudo -u "$OWNER" git clone -b ilias10 https://github.com/wolfganghuebsch/SchoolAdministration.git "$P/SchoolAdministration"
cd "$ILIAS" && sudo -u "$(stat -c '%U' vendor)" env COMPOSER_ALLOW_SUPERUSER=1 composer du -n
```

- **Branch:** `ilias10` ist das Release für ILIAS 10 (`main` zeigt auf denselben Stand).
- **Pfad:** In ILIAS 10 liegen Plugins unter `public/Customizing/…` (nicht mehr unter `Customizing/` im Hauptverzeichnis). Der Ordner muss `SchoolAdministration` heißen.
- **`composer du` ist Pflicht:** ILIAS 10 findet Plugin-Klassen über die Composer-Classmap, und derselbe Aufruf baut die Artefakte neu, aus denen ILIAS die Plugin-Version liest. Er läuft als Besitzer von `vendor/`. Eigene Composer-Pakete braucht das Plugin nicht (PhpSpreadsheet kommt mit ILIAS).
- **Besitzer root:** Gehört das ILIAS-Verzeichnis `root`, bekommt der Plugin-Ordner den Webserver-Benutzer `www-data` (Zeile 4). Läuft der Webserver unter einem anderen Benutzer (z. B. `apache`, `nginx`), diesen eintragen.
- **LibreOffice** ist optional: Damit gibt es die Briefe auch als PDF, sonst nur als Word-Datei.
- **PHP:** die Erweiterungen `zip` und `mbstring` (bei jeder üblichen ILIAS-Installation dabei).

### Danach in ILIAS

1. **Administration → Plugins → SchoolAdministration → Installieren**, dann **Aktivieren**.
2. **Konfigurieren → System** prüft Server und ILIAS-Einstellungen (✓ vorhanden, ✗ fehlt) und zeigt den Installationsbefehl für genau die fehlenden Pakete.
3. **Administration → Systemeinstellungen und Wartung → Cron-Jobs:** die beiden Jobs des Plugins aktivieren („Schulverwaltung: Buchungs-Mails“ und „Schulverwaltung: Dateien löschen“). Für Mails nach außen außerdem **Kommunikation → Mail → Externe E-Mails**.
4. **Konfigurieren → Allgemein:** Rollen (Lehrkräfte, Betriebe …), Bereiche und Berechtigungen (wer das Objekt wo anlegen darf), Briefangaben (Name der Schule, ILIAS-Adresse im Brief). **Konten & Zugang:** Startpasswort (Standard 6 Ziffern) und Vorgaben für die Ausbilder-Konten. **Module → Ausbildungssprechtag:** Vorgaben, Mails, Briefvorlagen.
5. **Ausprobieren:** **Konfigurieren → System → Demo-Daten** bietet eine erfundene Klassenliste an (18 Auszubildende, 10 Betriebe, dieselben Spalten wie ein Schulexport). Ein Objekt „Schulverwaltung“ anlegen, einen Ausbildungssprechtag hinzufügen und die Datei in Schritt 1 hochladen. Eine Beispiel-Briefvorlage liegt in `resources/letters/` ([docs/LETTER_TEMPLATE.md](docs/LETTER_TEMPLATE.md)).

## ILIAS in Docker

Für das Image `srsolutions/ilias:10` mit Web- und Cron-Container. Der Host-Ordner `/var/www/html/ilias/public/Customizing` ist in den Containern als `/var/www/html/public/Customizing` eingebunden; Pfade und Containernamen (`docker ps`) sind Beispiele, bitte anpassen.

**1. Plugin auf dem Host klonen** (Git des Hosts, als `www-data`):

```sh
cd /var/www/html/ilias/public/Customizing          # Host-Pfad von Customizing, anpassen
sudo -u www-data mkdir -p global/plugins/Services/Repository/RepositoryObject
cd global/plugins/Services/Repository/RepositoryObject
sudo -u www-data git clone -b ilias10 https://github.com/wolfganghuebsch/SchoolAdministration.git
sudo -u www-data git -C SchoolAdministration status -sb   # zeigt: ## ilias10...origin/ilias10
```

**2. Besitzer und `composer du`** in beiden Containern (je etwa eine Minute):

```sh
for C in ilias10 ilias10-cron; do                   # Web- und Cron-Container, anpassen
  docker exec "$C" chown -R www-data:www-data /var/www/html/vendor/composer /var/www/html/artifacts /var/www/html/public
  docker exec "$C" su -s /bin/sh www-data -c 'cd /var/www/html && composer du'
done
```

**3. LibreOffice (optional, PDF-Briefe)** im Web-Container:

```sh
docker exec ilias10 sh -c 'apt-get update && apt-get install -y --no-install-recommends libreoffice-writer-nogui fonts-crosextra-carlito fonts-crosextra-caladea fonts-liberation'
```

> **Block 3 nach jedem Neuaufbau des Containers wiederholen**, oder als `RUN`-Zeile ins Dockerfile schreiben.

**4. In ILIAS:** **Administration → Plugins → SchoolAdministration → Installieren** und **Aktivieren**, dann weiter wie unter [Danach in ILIAS](#danach-in-ilias).

**Aktualisieren:** auf dem Host `sudo -u www-data git -C /var/www/html/ilias/public/Customizing/global/plugins/Services/Repository/RepositoryObject/SchoolAdministration pull --ff-only`, dann Block 2, dann **Aktualisieren** in der Administration.

## Aktualisieren

Ohne Docker (mit Docker: [ILIAS in Docker](#ilias-in-docker)):

```sh
ILIAS=/var/www/html/ilias                          # anpassen
P=$ILIAS/public/Customizing/global/plugins/Services/Repository/RepositoryObject
OWNER=$(stat -c '%U' "$P/SchoolAdministration")
sudo -u "$OWNER" git -C "$P/SchoolAdministration" pull --ff-only
cd "$ILIAS" && sudo -u "$(stat -c '%U' vendor)" env COMPOSER_ALLOW_SUPERUSER=1 composer du -n
```

Dann **Administration → Plugins → SchoolAdministration → Aktualisieren**. Zwischen `composer du` und diesem Klick ist das Plugin für alle inaktiv (ILIAS meldet „Aktualisierung erforderlich“). Die Daten des Plugins bleiben erhalten.

## Deinstallieren

Deinstallieren in ILIAS löscht **alle Schulverwaltungs-Objekte** mit allem, was dazugehört: Datenquellen, Einstellungen, Teams, Briefe, die ILIAS-Gruppen und Buchungspools der Sprechtage und die Ausbilder-Konten, die das Plugin angelegt hat (sie bekommen vorher eine Mail, wenn das unter Konten & Zugang eingeschaltet ist). Danach werden alle Tabellen `xsa_…` und die Einstellungen des Plugins gelöscht. Globale Rollen, die Startseiten-Regeln der Rollen, die Login-Seite und hochgeladene ILIAS-Dateien bleiben. Wer einen Sprechtag behalten will, deinstalliert nicht, sondern deaktiviert das Plugin.

## Überblick

Der Ausbildungssprechtag ist ein Ablauf in fünf Schritten für Lehrkräfte:

1. **Termin:** Tag, Uhrzeiten, Gesprächsdauer, Teams (Raum, Lehrkräfte, Klassen).
2. **Daten:** Klassenliste hochladen (CSV, XLSX, XLS, ODS) oder ILIAS-Dateien wählen; Spalten zuordnen; eine Plausibilitätsprüfung zeigt fehlende oder auffällige Werte (sie blockiert nie).
3. **Zugang:** ein ILIAS-Konto pro Betriebsbrief (oder ein Registrierungscode); Gruppe und Buchungspool legt das Plugin an.
4. **Brief:** Word-/ODT-Vorlage der Schule mit Seriendruckfeldern, Vorschau, Druck (Word oder PDF); Startpasswörter werden beim Drucken gesetzt. „Briefe sind versendet“ sperrt den Tag.
5. **Buchungen:** Ausbilder buchen in einem einfachen Zeitplan; Übersicht, Excel-/CSV-Export und Türschilder für die Lehrkräfte; Buchungs-Mails und eine Erinnerungsmail.

Details für Administratoren (Englisch): [docs/FEATURES.md](docs/FEATURES.md). Empfohlene Login-Seite für Betriebe und Eltern: [docs/LOGIN_PAGE.md](docs/LOGIN_PAGE.md).

## Datenschutz

Das Plugin speichert die hochgeladenen Klassenlisten in der ILIAS-Datenbank und löscht sie eine einstellbare Zahl von Tagen nach dem Sprechtag (Cron-Job „Schulverwaltung: Dateien löschen“, Standard 90 Tage). Startpasswörter werden nie gespeichert. Mails laufen nur über das ILIAS-Mailsystem. Details: [docs/PRIVACY.md](docs/PRIVACY.md). Für den datenschutzgerechten Einsatz ist die Schule verantwortlich. Die Software wird ohne Gewährleistung bereitgestellt (siehe GPL-3.0).

## Lizenz

Copyright © 2026 Wolfgang Hübsch und Mitwirkende.

Die Schulverwaltung steht unter der **GNU General Public License, Version 3 oder später** (SPDX: `GPL-3.0-or-later`). Siehe [LICENSE](LICENSE). ILIAS und separat installierte Programme behalten ihre eigenen Lizenzen.
