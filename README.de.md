# Schulias – Klassendatenmanager für ILIAS 10 (SchoolAdministration)

[English](README.md) · **Deutsch**

Magazin-Objekt-Plugin für ILIAS 10 (ID `xsa`) für den Schulalltag. Ein Objekt „Schulias“ enthält Module; das erste ist der **Sprechtag**: Klassenliste einlesen, Briefe mit Zugangsdaten an die Betriebe schreiben und die Ausbilder Termine bei den Lehrkräften buchen lassen. Das zweite, abschaltbare Modul **Brief schreiben** bietet für eine Schülerin oder einen Schüler alle passenden Briefe an, z. B. bei Absentismus (Schulversäumnis) mit dem ganzen Verfahren: Briefe aus Word-Vorlagen, Gespräche, Notizen mit Anlagen, Erinnerungen und automatisches Löschen. Das Plugin arbeitet mit ILIAS-eigenen Objekten (Gruppen, Buchungspools, Rollen, lokale Konten, Mail) und legt nur eine einfachere Oberfläche darüber. Deutsch und Englisch.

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
3. **Administration → Systemeinstellungen und Wartung → Cron-Jobs:** die Jobs des Plugins („Schulias – Klassendatenmanager: …“) schalten sich beim ersten Lauf des ILIAS-Cron selbst ein; hier nachsehen, dass sie aktiv sind. Sie verschicken Mails und Erinnerungen und löschen nach den eingestellten Fristen. Für Mails nach außen außerdem **Kommunikation → Mail → Externe E-Mails**.
4. **Konfigurieren → Allgemein:** Rollen (Lehrkräfte, Externe …), Bereiche und Berechtigungen (wer das Objekt wo anlegen darf), Briefangaben (Name der Schule, ILIAS-Adresse im Brief). **Konten & Zugang:** Startpasswort (Standard 6 Ziffern) und Vorgaben für die Ausbilder-Konten. **Module → Sprechtag:** Vorgaben, Mails, Briefvorlagen.
5. **Ausprobieren:** Der erfundene [Demo-Datensatz](resources/demo/README.md) richtet eine Testinstallation in wenigen Minuten ein: `demo_settings.zip` unter **Konfigurieren → System → Einstellungen sichern** einlesen, ein Objekt „Schulias“ anlegen, den Bildungsgang „Demo: Berufsfachschule“ wählen und „Mit Demodaten füllen“ klicken. Dazu gibt es Excel-Listen zum Üben. Alle Dateien zusammen: **Konfigurieren → System → Demo-Datensatz herunterladen**.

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

## Registerkarte „Schulias“ in Gruppen und Kursen

Optional: Das kleine Zusatz-Plugin `SchoolAdministrationTab` zeigt in jeder Gruppe und jedem Kurs die Registerkarte „Schulias“ für Lehrkräfte. Es liegt im Plugin und wird einmal in den passenden Ordner kopiert, nach jeder Aktualisierung erneut:

```sh
PLUGINS=/var/www/html/ilias/public/Customizing/global/plugins/Services     # anpassen
sudo -u www-data mkdir -p "$PLUGINS/UIComponent/UserInterfaceHook"
sudo -u www-data cp -R "$PLUGINS/Repository/RepositoryObject/SchoolAdministration/companion/vendor/SchoolAdministrationTab" "$PLUGINS/UIComponent/UserInterfaceHook/"
```

Danach `composer du` wie oben und **Administration → Plugins → SchoolAdministrationTab → Installieren** und **Aktivieren**. Was dann noch fehlt, steht in der Konfiguration von SchoolAdministration oben auf jeder Seite, jeweils mit Knopf. Dort legt **Ordner anlegen …** auch den „Ordner für Schulias-Objekte“ an: In ihm liegt, was Lehrkräfte über die Registerkarte anlegen. Sie bestätigen vorher Ort und Rollen; die gewählten Rollen bekommen dort „Anzeigen“ und „Lesen“. Eine vorhandene Kategorie wählen Sie unter **Allgemein → Bereiche**, die Rechte vergeben Sie dann selbst. An den Gruppen selbst ändert sich nichts. Schon vorhandene Objekte ordnen Sie unter **Allgemein → Zuordnung** einmal ihrer Gruppe zu. Unter **Allgemein → Bereiche** steht auch, wo Lehrkräfte neue Objekte anlegen: nur über die Registerkarte (neue Installation), nur im Magazin oder beides (nach einem Update). Bei „Nur als Registerkarte“ ist dieses Zusatz-Plugin nötig.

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

Vorher Datenbank, ILIAS-Datenordner und Plugin-Ordner sichern: Zurück geht es nur mit altem Plugin-Ordner **und** Datenbank-Sicherung. Nach einem Update von 1.0.0 ist das automatische Löschen der Betriebe-Konten aus; einschalten unter **Konfigurieren → Module → Sprechtag → Aufbewahrung**.

## Deinstallieren

Deinstallieren in ILIAS löscht **alle Schulias-Objekte** mit allem, was dazugehört: Datenquellen, Einstellungen, Teams, Briefe, die ILIAS-Gruppen und Buchungspools der Sprechtage und die Ausbilder-Konten, die das Plugin angelegt hat (sie bekommen vorher eine Mail, wenn das unter Konten & Zugang eingeschaltet ist). Danach werden alle Tabellen `xsa_…` und die Einstellungen des Plugins gelöscht. Globale Rollen, die Startseiten-Regeln der Rollen, die Login-Seite und hochgeladene ILIAS-Dateien bleiben. Wer einen Sprechtag behalten will, deinstalliert nicht, sondern deaktiviert das Plugin.

## Überblick

Der Sprechtag ist ein Ablauf in fünf Schritten für Lehrkräfte:

1. **Termin:** Tag, Uhrzeiten, Gesprächsdauer, wer eingeladen wird (Betriebe oder Eltern), Einladung per Brief oder per E-Mail, Teams (Raum, Lehrkräfte, Klassen).
2. **Daten:** die Schüler*innen des Objekts (Reiter „Schüler*innen“, fehlende oder falsche Werte unter „Lücken finden“); wählen, wer eine Einladung bekommt (Ausbilder*in oder Betrieb; bei Eltern: nur Eltern von Minderjährigen oder alle).
3. **Zugang:** ein ILIAS-Konto pro Einladung (oder ein Registrierungscode); Gruppe und Buchungspool legt das Plugin an.
4. **Brief:** Word-/ODT-Vorlage der Schule mit Seriendruckfeldern, Vorschau, Druck (Word oder PDF); Startpasswörter werden beim Drucken gesetzt. „Als verschickt markieren“ sperrt den Tag, „Versand annullieren“ öffnet ihn wieder. Oder **E-Mail:** Mailtext, Vorschau und Senden der Einladungen.
5. **Buchungen:** Ausbilder oder Eltern buchen in einem einfachen Zeitplan; Übersicht, Excel-/CSV-Export und Türschilder für die Lehrkräfte; Buchungs-Mails und eine Erinnerungsmail.

Weitere Module, in der Administration einzeln einzuschalten: **Brief schreiben** (einzelne Briefe, auch mit Verfahren bei Schulversäumnissen), **Notenabfrage** (Noten oder Einschätzungen der Lehrkräfte einer Klasse sammeln), **Klassenbuch** (je Stunde Anwesenheit, Bemerkungen, Fach und Inhalt, dazu eine Statistik) und **Gefährdung der Versetzung** (Stufen je Fach in einer Matrix eintragen, Mitteilungen als Serienbrief aus der Word-Vorlage des Bildungsgangs, an Erziehungsberechtigte oder volljährige Schülerinnen und Schüler).

**Für alle in ILIAS:** Der Knopf „To-dos“ in der Hauptleiste zeigt, was offen ist; Lehrkräfte geben dort Aufgaben an Gruppen, Kurse oder einzelne Personen. Über „Feedback“ oben auf jeder Seite schreiben alle Angemeldeten Wünsche, Probleme und Lob; gelesen wird das in der Konfiguration unter **Rückmeldungen**, dort lässt sich der Knopf auch ausschalten. Ein Hilfe-Chat ist möglich, aber aus, bis er unter **Allgemein → Hilfe-Chat** eingeschaltet wird; er braucht das Plugin LearningPageAssistant.

**Hilfe:** Auf jeder Seite stehen die Knöpfe „Hilfe“ (erklärt diese Seite, mit Suche) und „Beispielszenarien“ (typische Aufgaben Schritt für Schritt mit Bildern), auch in der Administration.

Details für Administratoren (Englisch): [docs/FEATURES.md](docs/FEATURES.md). Empfohlene Login-Seite für Betriebe und Eltern: [docs/LOGIN_PAGE.md](docs/LOGIN_PAGE.md).

## Datenschutz

Das Plugin speichert die hochgeladenen Klassenlisten in der ILIAS-Datenbank und löscht sie eine einstellbare Zahl von Tagen nach dem Sprechtag (Cron-Job „Schulias – Klassendatenmanager: Dateien löschen“, Standard 90 Tage). Rückmeldungen werden mit dem Konto gespeichert, bis jemand sie in der Konfiguration löscht. Startpasswörter werden nie gespeichert. Mails laufen nur über das ILIAS-Mailsystem. Details: [docs/PRIVACY.md](docs/PRIVACY.md). Für den datenschutzgerechten Einsatz ist die Schule verantwortlich. Die Software wird ohne Gewährleistung bereitgestellt (siehe GPL-3.0).

## Lizenz

Copyright © 2026 Wolfgang Hübsch und Mitwirkende.

Schulias steht unter der **GNU General Public License, Version 3 oder später** (SPDX: `GPL-3.0-or-later`). Siehe [LICENSE](LICENSE). ILIAS und separat installierte Programme behalten ihre eigenen Lizenzen.
