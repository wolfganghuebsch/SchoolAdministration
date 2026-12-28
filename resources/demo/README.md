# Demo-Datensatz / Demo data set

**Deutsch** · [English](#english)

Alles hier ist erfunden: Schule, Namen, Betriebe, Adressen, Telefonnummern und Brieftexte. Die Mailadressen enden auf `.example` und kommen nie an.

> **Nur für eine Testinstallation.** `demo_settings.zip` schaltet alle Module ein, hinterlegt Vorlagen und ersetzt einen vorhandenen Briefkopf der Klassenlehrkraft. Gelöscht wird nichts.

| Datei | Inhalt | Wohin damit |
|---|---|---|
| `demo_settings.zip` | Bildungsgänge „Demo: Berufsfachschule“ und „Demo: Berufsschule“, Word-Briefe (Absentismus, Gefährdung der Versetzung, Sprechtag, Briefkopf), Listenformat, Notenskala, Zettel „Klassenfahrt“ | Plugin-Konfiguration › System › Einstellungen sichern |
| `demo_class_fulltime.xlsx` | Vollzeitklasse DEMO-BFS1, 20 Schüler*innen, bei Minderjährigen mit Eltern | Schüler*innen › Liste einlesen |
| `demo_class.xlsx` | Berufsschulklasse DEMO11A, 18 Auszubildende in 10 Betrieben | Schüler*innen › Liste einlesen |
| `demo_subjects.xlsx` | Fächer einer Klasse | Fächer |
| `demo_timetable.xlsx` | Stundenplan für eine Woche | Klassenbuch › Einrichten › Stundenplan |

## In wenigen Minuten zur fertigen Klasse

1. **Administration › Plugins › SchoolAdministration › Konfigurieren › System › Einstellungen sichern:** `demo_settings.zip` hochladen, „Prüfen“, dann „Übernehmen“.
2. Ein leeres Objekt „Schulias“ im Magazin anlegen und den Bildungsgang **Demo: Berufsfachschule** wählen. Fehlt der Eintrag unter „Neues Objekt hinzufügen“ (so ist es bei einer neuen Installation), vorher in der Konfiguration unter **Allgemein › Bereiche** „Beides“ einstellen.
3. In den Einstellungen des Objekts unter „Demodaten“ auf **Mit Demodaten füllen** klicken.

Danach gibt es eine Klasse mit 20 Schüler*innen und in jedem Modul ein Beispiel. Aus dieser Klasse gehen keine Mails hinaus, und es entstehen keine ILIAS-Konten. „Demodaten löschen“ leert das Objekt wieder.

## Selbst einlesen

Statt Schritt 3 die Excel-Listen selbst hochladen, so wie später die Listen der eigenen Schule. `demo_class_fulltime.xlsx` passt zu „Demo: Berufsfachschule“, `demo_class.xlsx` zu „Demo: Berufsschule“. In beiden Listen fehlen absichtlich einzelne Angaben, damit „Lücken finden“ etwas zeigt.

Eine selbst eingelesene Klasse ist eine gewöhnliche Klasse: Sie verschickt Mails und legt Konten an, wenn man es auslöst.

---

## English

Everything here is invented: school, names, companies, addresses, phone numbers and the text of the letters. The mail addresses end in `.example` and never arrive. The data are in German.

> **For a test installation only.** `demo_settings.zip` switches on all modules, adds templates and replaces an existing letterhead of the class teacher. Nothing is deleted.

| File | Content | Where to use it |
|---|---|---|
| `demo_settings.zip` | education programmes "Demo: Berufsfachschule" (full-time) and "Demo: Berufsschule" (vocational school), Word letters, list format, grade scale, a sheet for a class trip | plugin configuration › System › Back up settings |
| `demo_class_fulltime.xlsx` | full-time class DEMO-BFS1, 20 students, minors with parents | Students › Read in a list |
| `demo_class.xlsx` | vocational class DEMO11A, 18 trainees in 10 companies | Students › Read in a list |
| `demo_subjects.xlsx` | subjects of a class | Subjects |
| `demo_timetable.xlsx` | timetable of one week | class book › Set up › Timetable |

**A complete class in a few minutes:**

1. **Administration › Plugins › SchoolAdministration › Configure › System › Back up settings:** upload `demo_settings.zip`, check it, then "Apply".
2. Create an empty "Schulias" object in the repository and choose the programme **Demo: Berufsfachschule**. If it is missing under "Add new item" (as on a new installation), first choose "Both" in the configuration under **General › Areas**.
3. In the settings of the object, under "Demo data", click **Fill with demo data**.

You get a class of 20 students with one example in every module. It sends no mails and creates no ILIAS accounts. "Delete demo data" empties the object again.

**To practise reading in lists,** upload the Excel files yourself instead of step 3. A few values are missing on purpose, so "Find gaps" has something to show. A class read in this way is an ordinary class: it sends mails and creates accounts when you tell it to.
