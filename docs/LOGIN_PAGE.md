# Login page / Login-Seite

Die Login-Seite baut die Schule selbst mit Core-Mitteln (Login-Seiten-Editor + Inhaltsstil); das Plugin schreibt nicht in die Login-Seite. Der Stil liegt unter `resources/style/xsa_login_style.zip` (Core-Export, Inhaltsstil „Login (Karten)“ auf Basis des ILIAS-Standardstils). / The school builds the login page itself with core means (login page editor + content style); the plugin does not write to it. The style is `resources/style/xsa_login_style.zip` (core export, content style "Login (Karten)" based on the ILIAS standard style).

Stil-Klassen / style classes: Abschnitt/section `LoginCardBlue`, `LoginCardGreen` (weiß, 1px grauer Rahmen, 5px farbiger linker Rand / white, 1px grey border, 5px coloured left border), Absatz/paragraph `LoginHint` (klein, grau / small, grey), `Headline2`, `Headline3`, serifenlos / sans-serif; Farben mit WCAG-AA-Kontrast / colours with WCAG AA contrast.

**Deutsch**
1. Vorher sichern: Administration › Authentifizierung / Neuanmeldung › Login-Seite gestalten › Sprache wählen › Seite bearbeiten – Inhalt kopieren oder Screenshot; ILIAS hat keinen Export der Login-Seite.
2. Stil importieren: Administration › Layout › Inhaltsstile › „Importieren“ › `xsa_login_style.zip`. In der Liste „Aktiv“ anhaken.
3. Stil wählen: Administration › Authentifizierung / Neuanmeldung › Login-Seite gestalten › Unterreiter „Style“ › „Login (Karten)“ › Speichern.
4. Seite bearbeiten (Deutsch), unter dem Bild:
   - Absatz „Überschrift 2“: „Willkommen“, Absatz „Standard“: „Wählen Sie, wie Sie sich anmelden.“
   - „Spaltenlayout“ mit 2 Spalten (50/50; auf dem Handy untereinander).
   - Linke Spalte: Abschnitt Stil `LoginCardBlue`, darin „Überschrift 3“ „Schüler:innen und Lehrkräfte“, Absatz `LoginHint` „Mit Ihrem IServ-Konto“, Login-Element `[list-openid-connect-login]`.
   - Rechte Spalte: Abschnitt Stil `LoginCardGreen`, darin „Überschrift 3“ „Betriebe und Eltern“, Absatz `LoginHint` „Mit Benutzername und Passwort aus unserem Brief“, Login-Elemente `[list-login-form]` und `[list-registration-link]`.
   - Alte Login-Kästen, Akkordeon „Spezial-Login“ und alte Login-Hinweise löschen; der Rest der Seite bleibt.
5. Englisch genauso: „Welcome“ / „Choose how to sign in.“, „Students and teachers“ / „With your IServ account“, „Companies and parents“ / „With the user name and password from our letter“.
6. Administration › Authentifizierung / Neuanmeldung › OpenID Connect: Login-Element „Text“, Text „Mit IServ anmelden“ (gilt für alle Sprachen).
7. Administration › Authentifizierung / Neuanmeldung › Einstellungen: „Passwort-Unterstützung aktivieren“.
8. Abgemeldet auf dem Handy prüfen (`login.php?cmd=force_login`).
9. Rollback: Login-Seiten-Editor für die Sprache ausschalten (ILIAS zeigt sofort die Standard-Login-Seite) oder die Sicherung zurückspielen; Stil unter „Style“ wieder auf „Kein Stil“.

**English**
1. Back up first: Administration › Authentication and Registration › Login page › choose the language › edit – copy the content or take a screenshot; ILIAS has no export of the login page.
2. Import the style: Administration › Layout › Content styles › "Import" › `xsa_login_style.zip`. Tick "Active" in the list.
3. Choose the style: Administration › Authentication and Registration › Login page › sub tab "Style" › "Login (Karten)" › Save.
4. Edit the page (German), below the picture:
   - paragraph "Heading 2" "Willkommen", paragraph "Standard" "Wählen Sie, wie Sie sich anmelden."
   - "Column layout" with 2 columns (50/50; stacked on phones).
   - Left column: section style `LoginCardBlue` with "Heading 3" "Schüler:innen und Lehrkräfte", paragraph `LoginHint` "Mit Ihrem IServ-Konto", login element `[list-openid-connect-login]`.
   - Right column: section style `LoginCardGreen` with "Heading 3" "Betriebe und Eltern", paragraph `LoginHint` "Mit Benutzername und Passwort aus unserem Brief", login elements `[list-login-form]` and `[list-registration-link]`.
   - Delete old login boxes, the "Spezial-Login" accordion and old login hints; the rest of the page stays.
5. English the same: "Welcome" / "Choose how to sign in.", "Students and teachers" / "With your IServ account", "Companies and parents" / "With the user name and password from our letter".
6. Administration › Authentication and Registration › OpenID Connect: login element "Text", text "Mit IServ anmelden" (one text for all languages).
7. Administration › Authentication and Registration › Settings: switch on "Password assistance".
8. Check logged out on a phone (`login.php?cmd=force_login`).
9. Rollback: switch off the login page editor for the language (ILIAS shows the standard login page at once) or restore the backup; set "Style" back to "No style".

**Grenzen des Inhaltsstils / limits of the content style:** Der IServ-Button, das Anmeldeformular (Felder, Button „Anmelden“, Überschrift „Bei ILIAS anmelden“, „* Erforderliche Angabe“) und die Links von `[list-registration-link]` kommen aus dem ILIAS-Skin bzw. UI-Framework, nicht aus dem Inhaltsstil. Die Überschrift „Bei ILIAS anmelden über OpenID Connect“ ist die Sprachvariable `auth_oidc_login_element_info` (Sprachen › lokale Änderungen). Runde Ecken und Schatten gäbe es nur über „Eigene Parameter“ im Stileditor. / The IServ button, the login form (fields, "Login" button, its heading and "* Required") and the links of `[list-registration-link]` come from the ILIAS skin / UI framework, not from the content style. The heading "Login to ILIAS via OpenID Connect" is the language variable `auth_oidc_login_element_info` (Languages › local changes). Rounded corners and shadows would only be possible via "custom parameters" in the style editor.
