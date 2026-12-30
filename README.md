# Schulias – Class Data Manager for ILIAS 10 (SchoolAdministration)

**English** · [Deutsch](README.de.md)

Repository object plugin for ILIAS 10 (ID `xsa`) for the everyday work of a school. A "Schulias" object holds modules; the first one is the **consultation day** (*Sprechtag*): read the class list, write letters with login data to the companies, and let the trainers book appointments with the teachers. The second module, **Brief schreiben** (*write a letter*, off by default), offers every letter that fits one student, e.g. about absence from school with the whole procedure: letters from Word templates, talks, notes with attachments, reminders and automatic deletion. The plugin works with native ILIAS objects (groups, booking pools, roles, local accounts, mail) and only puts a simpler interface on top. German and English.

Contents: [Quick install](#quick-install) · [ILIAS in Docker](#ilias-in-docker) · [Update](#update) · [Uninstall](#uninstall) · [Overview](#overview) · [Data protection](#data-protection) · [License](#license)

## Quick install

On Debian or Ubuntu, directly on the server, with `sudo`. For Docker see [ILIAS in Docker](#ilias-in-docker). Adjust only the first line, then copy the whole block at once:

```sh
ILIAS=/var/www/html/ilias                          # ILIAS root directory, adjust
P=$ILIAS/public/Customizing/global/plugins/Services/Repository/RepositoryObject
OWNER=$(stat -c '%U' "$ILIAS")                     # detect the owner of the ILIAS directory
[ "$OWNER" = root ] && OWNER=www-data              # never as root: then the web server user
sudo apt-get update
sudo apt-get install -y git
sudo apt-get install -y --no-install-recommends libreoffice-writer-nogui fonts-crosextra-carlito fonts-crosextra-caladea fonts-liberation
sudo mkdir -p "$P" && sudo chown "$OWNER": "$P"
sudo -u "$OWNER" git clone -b ilias10 https://github.com/wolfganghuebsch/SchoolAdministration.git "$P/SchoolAdministration"
cd "$ILIAS" && sudo -u "$(stat -c '%U' vendor)" env COMPOSER_ALLOW_SUPERUSER=1 composer du -n
```

- **Branch:** `ilias10` is the release for ILIAS 10 (`main` points to the same state).
- **Path:** in ILIAS 10 plugins live under `public/Customizing/…` (no longer under `Customizing/` in the root directory). The folder must be named `SchoolAdministration`.
- **`composer du` is required:** ILIAS 10 finds plugin classes through the Composer class map, and the same call rebuilds the artifacts from which ILIAS reads the plugin version. It runs as the owner of `vendor/`. The plugin needs no Composer packages of its own (PhpSpreadsheet comes with ILIAS).
- **Owner root:** if the ILIAS directory belongs to `root`, the plugin folder belongs to the web server user `www-data` (line 4). If the web server runs as another user (e.g. `apache`, `nginx`), enter that one.
- **LibreOffice** is optional: with it the letters are also offered as PDF, without it as Word file only.
- **PHP:** the extensions `zip` and `mbstring` (part of every usual ILIAS installation).

### Then in ILIAS

1. **Administration → Plugins → SchoolAdministration → Install**, then **Activate**.
2. **Configure → System** checks the server and the ILIAS settings (✓ found, ✗ missing) and shows the install command for exactly the missing packages.
3. **Administration → System Settings and Maintenance → Cron Jobs:** the jobs of the plugin ("Schulias – Class Data Manager: …") switch themselves on with the first run of the ILIAS cron; check here that they are active. They send mails and reminders and delete after the periods that are set. For mails to the outside also **Communication → Mail → External E-Mails**.
4. **Configure → General:** roles (teachers, externals …), areas and permissions (who may create the object, where), letter details (school name, ILIAS address in the letter). **Accounts & access:** start password (default 6 digits) and defaults of the trainer accounts. **Modules → Consultation day:** defaults, mails, letter templates.
5. **Try it out:** the invented [demo data set](resources/demo/README.md) sets up a test installation in a few minutes: read in `demo_settings.zip` under **Configure → System → Back up settings**, create a "Schulias" object, choose the programme "Demo: Berufsfachschule" and click "Fill with demo data". Excel lists for practice are included. All files together: **Configure → System → Download demo data set**.

## ILIAS in Docker

For the image `srsolutions/ilias:10` with a web and a cron container. The host folder `/var/www/html/ilias/public/Customizing` is mounted into the containers as `/var/www/html/public/Customizing`; paths and container names (`docker ps`) are examples, adjust them.

**1. Clone the plugin on the host** (Git of the host, as `www-data`):

```sh
cd /var/www/html/ilias/public/Customizing          # host path of Customizing, adjust
sudo -u www-data mkdir -p global/plugins/Services/Repository/RepositoryObject
cd global/plugins/Services/Repository/RepositoryObject
sudo -u www-data git clone -b ilias10 https://github.com/wolfganghuebsch/SchoolAdministration.git
sudo -u www-data git -C SchoolAdministration status -sb   # shows: ## ilias10...origin/ilias10
```

**2. Owner and `composer du`** in both containers (about one minute each):

```sh
for C in ilias10 ilias10-cron; do                   # web and cron container, adjust
  docker exec "$C" chown -R www-data:www-data /var/www/html/vendor/composer /var/www/html/artifacts /var/www/html/public
  docker exec "$C" su -s /bin/sh www-data -c 'cd /var/www/html && composer du'
done
```

**3. LibreOffice (optional, PDF letters)** in the web container:

```sh
docker exec ilias10 sh -c 'apt-get update && apt-get install -y --no-install-recommends libreoffice-writer-nogui fonts-crosextra-carlito fonts-crosextra-caladea fonts-liberation'
```

> **Run block 3 again after every rebuild of the container**, or put it as a `RUN` line into your Dockerfile.

**4. In ILIAS:** **Administration → Plugins → SchoolAdministration → Install** and **Activate**, then as in [Then in ILIAS](#then-in-ilias).

**Update:** on the host `sudo -u www-data git -C /var/www/html/ilias/public/Customizing/global/plugins/Services/Repository/RepositoryObject/SchoolAdministration pull --ff-only`, then block 2, then **Update** in the administration.

## Tab "Schulias" in groups and courses

Optional: the small extra plugin `SchoolAdministrationTab` shows teachers the tab "Schulias" in every group and course. It comes with the plugin and is copied once to its own folder, again after every update:

```sh
PLUGINS=/var/www/html/ilias/public/Customizing/global/plugins/Services     # adjust
sudo -u www-data mkdir -p "$PLUGINS/UIComponent/UserInterfaceHook"
sudo -u www-data cp -R "$PLUGINS/Repository/RepositoryObject/SchoolAdministration/companion/vendor/SchoolAdministrationTab" "$PLUGINS/UIComponent/UserInterfaceHook/"
```

Then `composer du` as above and **Administration → Plugins → SchoolAdministrationTab → Install** and **Activate**. What is still missing then stands on top of every page of the configuration of SchoolAdministration, each with a button. There **Create folder …** also makes the "Folder for Schulias objects": it holds what teachers make with the tab. You confirm place and roles first; the chosen roles get "visible" and "read" there. An existing category is chosen under **General → Areas**; then you set the permissions yourself. Nothing changes in the groups themselves. Assign existing objects to their group once under **General → Assignment**. **General → Areas** also sets where teachers make new objects: only with the tab (new installations), only in the repository, or both (after an update). With "only as a tab" this extra plugin is required.

## Update

Without Docker (with Docker: [ILIAS in Docker](#ilias-in-docker)):

```sh
ILIAS=/var/www/html/ilias                          # adjust
P=$ILIAS/public/Customizing/global/plugins/Services/Repository/RepositoryObject
OWNER=$(stat -c '%U' "$P/SchoolAdministration")
sudo -u "$OWNER" git -C "$P/SchoolAdministration" pull --ff-only
cd "$ILIAS" && sudo -u "$(stat -c '%U' vendor)" env COMPOSER_ALLOW_SUPERUSER=1 composer du -n
```

Then **Administration → Plugins → SchoolAdministration → Update**. Between `composer du` and this click the plugin is inactive for everyone (ILIAS reports "update required"). The data of the plugin stay.

Back up the database, the ILIAS data directory and the plugin folder first: the way back needs the old plugin folder **and** the database backup. After an update from 1.0.0 the automatic deletion of the companies' accounts is off; switch it on in **Configure → Modules → Consultation Day → Retention**.

## Uninstall

Uninstalling in ILIAS deletes **all Schulias objects** with everything that belongs to them: data sources, settings, teams, letters, the ILIAS groups and booking pools of the consultation days, and the trainer accounts the plugin created (they get a notice mail first if this is switched on under Accounts & access). Then all tables `xsa_…` and the settings of the plugin are deleted. Global roles, the start page rules of the roles, the login page and uploaded ILIAS files stay. To keep a consultation day, do not uninstall; deactivate the plugin instead.

## Overview

The consultation day is one workflow in five steps for teachers:

1. **Date:** day, times, length of a talk, who is invited (companies or parents), invitation by letter or by e-mail, teams (room, teachers, classes).
2. **Data:** the students of the object (tab "Students", missing or wrong values under "Find gaps"); choose who gets an invitation (trainer or company; for parents: only of minors or all).
3. **Access:** one ILIAS account per invitation (or a registration code); group and booking pool are created by the plugin.
4. **Letter:** Word/ODT template of the school with merge fields, preview, print (Word or PDF); start passwords are set when printing. "Mark as sent" locks the day, "Annul sending" opens it again. Or **E-mail:** mail text, preview and sending of the invitations.
5. **Bookings:** trainers or parents book in a simple timetable; overview, Excel/CSV export and door signs for the teachers; booking mails and a reminder mail.

Further modules, switched on one by one in the administration: **Brief schreiben** (single letters, also with procedures for absence from school), **Notenabfrage** (collect grades or assessments from the teachers of a class), **Klassenbuch** (class register: attendance, remarks, subject and content per lesson, statistics) and **Gefährdung der Versetzung** (promotion at risk: levels per subject in a matrix, notices as a mail merge from the Word template of the education programme, to parents or adult students).

**For everybody in ILIAS:** the button "To-dos" in the main bar shows what is open; teachers give tasks there to groups, courses or single persons. With "Feedback" on top of every page everybody who is logged in sends wishes, problems and praise; they are read in the configuration under **Feedback**, where the button can also be switched off. A help chat is possible, but off until it is switched on under **General → Help chat**; it needs the plugin LearningPageAssistant.

**Help:** every page has the buttons "Help" (explains this page, with search) and "Example scenarios" (typical tasks step by step, with pictures), in the administration too.

Details for administrators: [docs/FEATURES.md](docs/FEATURES.md). Recommended login page for companies and parents: [docs/LOGIN_PAGE.md](docs/LOGIN_PAGE.md).

## Data protection

The plugin stores the uploaded class lists in the ILIAS database and deletes them after a set number of days after the consultation day (cron job "Schulias – Class Data Manager: delete files", default 90 days). Feedback is stored with the account until somebody deletes it in the configuration. Start passwords are never stored. Mails only go through the ILIAS mail system. Details: [docs/PRIVACY.md](docs/PRIVACY.md). Schools are responsible for using the plugin in line with their data protection rules. The software is provided without warranty (see GPL-3.0).

## License

Copyright © 2026 Wolfgang Hübsch and contributors.

Schulias is distributed under the **GNU General Public License, version 3 or later** (SPDX: `GPL-3.0-or-later`). See [LICENSE](LICENSE). ILIAS and separately installed tools retain their own licenses.
