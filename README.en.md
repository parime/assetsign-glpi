# AssetSign: Handover, return, donation and sale of equipment with electronic signature

[![License: GPLv3](https://img.shields.io/badge/license-GPLv3-blue)](LICENSE) [![PHP 8.2+](https://img.shields.io/badge/PHP-8.2%2B-777bb4)](composer.json) [![GLPI 11 | 12](https://img.shields.io/badge/GLPI-11%20%7C%2012-green)](setup.php) [![CI](https://img.shields.io/github/actions/workflow/status/parime/assetsign-glpi/ci.yml?branch=main&label=CI)](https://github.com/parime/assetsign-glpi/actions/workflows/ci.yml) [![Version](https://img.shields.io/github/v/release/parime/assetsign-glpi?label=version)](https://github.com/parime/assetsign-glpi/releases/latest) [![Downloads](https://img.shields.io/github/downloads/parime/assetsign-glpi/total?label=downloads)](https://github.com/parime/assetsign-glpi/releases) [![PHPStan level 6](https://img.shields.io/badge/PHPStan-level%206-brightgreen)](phpstan.neon.dist) [![Quality Gate](https://sonarcloud.io/api/project_badges/measure?project=parime_assetsign-glpi&metric=alert_status)](https://sonarcloud.io/summary/new_code?id=parime_assetsign-glpi) [![Coverage](https://sonarcloud.io/api/project_badges/measure?project=parime_assetsign-glpi&metric=coverage)](https://sonarcloud.io/summary/new_code?id=parime_assetsign-glpi) [![Security](https://sonarcloud.io/api/project_badges/measure?project=parime_assetsign-glpi&metric=security_rating)](https://sonarcloud.io/summary/new_code?id=parime_assetsign-glpi) [![Reliability](https://sonarcloud.io/api/project_badges/measure?project=parime_assetsign-glpi&metric=reliability_rating)](https://sonarcloud.io/summary/new_code?id=parime_assetsign-glpi) [![Maintainability](https://sonarcloud.io/api/project_badges/measure?project=parime_assetsign-glpi&metric=sqale_rating)](https://sonarcloud.io/summary/new_code?id=parime_assetsign-glpi) [![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/parime/assetsign-glpi/badge)](https://scorecard.dev/viewer/?uri=github.com/parime/assetsign-glpi)

<p align="center"><img src="docs/banner.png" alt="AssetSign : Signature, suivi, traçabilité" width="180"></p>

<p align="center"><strong>Written proof of every equipment handover: no paper, no spreadsheet, no extra effort. And every device tracked from arrival to end of life.</strong></p>

Created by **Vincent GUILLOTTE**.

[🇫🇷 Français](README.md) | 🇬🇧 **English**

## Table of contents

- [What is this plugin?](#what-is-this-plugin)
- [What sets it apart](#what-sets-it-apart)
- [Installation](#installation)
- [Screenshots](#screenshots)
- [Documentation](#documentation)
- [License](#license)

## What is this plugin?

When a computer, monitor, phone or any other piece of equipment is handed over to someone in the company, a written trace is often needed: that the recipient acknowledges receiving that equipment, in that condition, on that date, and accepts the terms of use (IT charter, terms and conditions...). In practice this step is often skipped, done on paper and never archived, or handled by hand in a spreadsheet: until the day a dispute or an audit asks for it, and it exists nowhere.

This plugin automates it entirely from GLPI, the tool your technicians already use to manage assets: no new screen to learn, no external service to pay for:

1. A technician assigns equipment to a user in GLPI (as they already normally do).
2. The plugin detects it automatically and generates a **handover sheet as a PDF** (equipment, recipient, accessories, terms and conditions, IT charter).
3. The recipient gets an **e-mail** with a link to that sheet.
4. They log in to GLPI with their own account, **review the PDF and sign on screen** (mouse, finger or stylus).
5. The **signed PDF** is automatically archived: on the equipment record **and** on the user's record, viewable at any time.
6. If the recipient doesn't sign, the plugin **sends automatic reminders**, then marks the document as expired after a configurable delay.

The same mechanism also works in reverse: when equipment is **returned** (unassigned), a return sheet can be generated and signed the same way. Two more workflows are also available for a **Donation** or a **Sale** of equipment, including to a person or association outside the company: see the [user guide](USER_GUIDE.md) for the full feature list.

**Security**: the signature page is never reachable via a plain anonymous link: you must be logged in to GLPI, and the link only works for the actual recipient of the document. Another authenticated user who obtained the link by mistake (forwarded e-mail, etc.) is denied access.

> This plugin was designed and **validated end-to-end** in a real GLPI environment (Docker): assignment → detection → PDF generation → e-mail → login → review → signature → attachment: every step was tested with real requests against a GLPI instance, including access-denial cases.

## What sets it apart

- **Each asset's complete life passport**, not just today's handover: a new **Asset Passport** tab automatically rebuilds: retroactively too, on an already-existing fleet, with no re-entry: the timeline of everything that happened to it (handovers, returns, donations, sales, maintenance, purchase, warranty, linked tickets), with a **health score out of 100** computed from age, incidents, physical condition and the number of successive holders: weights you can tune yourself. The same view exists on the user side ("what has this person received since they joined?").
- **Zero cost, zero external dependency**: the on-screen signature is built in (native canvas, no third-party service, no subscription), and every signature produces real, viewable proof: signer, IP address, document SHA-256 fingerprint, timestamp.
- **Built for multi-site and multi-brand setups**: settings, logo, charter and terms and conditions are independent per entity with automatic inheritance: a single GLPI instance can serve several companies without them seeing each other.
- **Beyond the handover**: equipment donation and sale (beneficiary internal or external to the company), maintenance/preparation sheets with a fully configurable checklist, visual condition report with damage markers clickable directly on an equipment diagram.
- **Attested data wiping**: before a donation, sale, destruction or reassignment, the technician records and signs a data wiping attestation (method, NIST SP 800-88 level, drives taken from the inventory, tool report with its SHA-256 fingerprint); the entity can require it (warning or blocking): evidence expected in ISO 27001 audits (A.7.14, A.8.10).
- **Departures and two-way inventory**: when an employee leaves, a single grouped return form for all their equipment, signed once (triggered manually, on account deactivation or as the account end date approaches); **annual holding attestation** campaigns where everyone confirms by signing the list of equipment they hold or reports a discrepancy (automatic ticket): evidence expected in ISO 27001 audits (A.5.9, A.5.11). **Office confirmation** campaigns: everyone checks their location, shown on the floor plan, and a manager applies the corrections.
- **Complete handover document, no re-typing**: monitors, docking stations, phones… already inventoried in GLPI are added to the handover with their model, serial number and inventory number; those connected to the computer (Connections tab) are suggested, or added automatically. On assignment, a window lets you complete and edit the form (with a preview), then send it now, later or not at all; a fully manual mode and an "ignore automatic inventory" option prevent any unwanted sending.
- **CSR dashboard**: manufacturing footprint of the fleet, impact avoided through reuse, age and actual lifetime, end-of-life channels (donations, sales, destructions): only from data actually entered, with its coverage rate.
- **Installs without breaking anything**: works immediately with your existing custom assets, respects native GLPI rights, no data duplicated beyond what the signature workflow genuinely requires.
- **IT charter, physical inventory, renewal**: charter signing campaigns (a new signature is asked when it changes) and specific terms by equipment type (vehicle, phone, badge...) frozen on each handover sheet; room-by-room physical inventory, QR labels scanned with the browser camera and a report of found, missing, misplaced or unknown items; equipment reaching the end of its depreciation with a forecast budget per year, CSV export and a grouped change ticket; monthly calendar of deadlines (loan returns, expiring links, campaigns, departures, account ends, warranty ends).
- **Expected and found equipment**: an allocation profile by job or by type of room ("one laptop and one phone"), chosen for a person or a location; a page shows who complies, what is missing and what is extra, with CSV export. A justified, time-limited exemption covers the exceptions.
- **Floor plans**: the image of a floor in the location record, equipment placed on it with the mouse or the keyboard, open tickets highlighted, and search for a person or an item. The offices of the floor show this plan and draw their clickable outline on it. Optional for each plan: flag locations whose equipment is not compliant or not defined, and color locations by grouping. Disabled by default.
- **Mobile app that works offline**: the technician installs AssetSign on their phone, takes the inventories and sheets they choose, scans and fills in condition reports (notes, checkpoints, damage markers, photos) without a network, prepares handover or return sheets and checks returns, then sends the entries to GLPI. No duplicates after a dropped connection, conflicts are reported, data on the device is erased at sign-out. Disabled by default, HTTPS required.
- **Groupings**: divisions, departments or projects on several levels, with a manager, chosen for each location and person; a page shows for each one its locations, people, number and value of assets by type, with CSV export. Disabled by default.
- **Access badges**: handed over and returned with a signature, with their access profiles on the signed PDF; on departure, loss or theft, a reminder to remove the access, confirmed by a person, and the list of badges to deactivate as CSV. Disabled by default.
- **Self-service for every user**: "My equipment", "My documents to sign" and "My signed documents" (sheets, attestations, charters, departure summaries), with no particular right in GLPI. Optional "My team": a manager sees the equipment and signed documents of their direct reports and declares a departure.
- **Interface in 8 languages** (French, English, Spanish, German, Italian, Polish, Portuguese, Russian), detected automatically from the recipient's account language.

## Installation

**Requirements**: GLPI 11.0.8+ (recommended: fixes several critical vulnerabilities in GLPI core itself) **or GLPI 12** (same package), PHP 8.2+ (8.3+ with GLPI 12), MariaDB/MySQL, an SMTP server configured in GLPI. The **release archive** already contains the dependencies (`vendor/`, Dompdf): no Composer needed. From the sources (`git clone`), `vendor/` is not versioned: Composer installs the production dependencies (`composer install --no-dev`).

**1. Get the code** into GLPI's `plugins/` folder, named **`assetsign`** (GLPI derives the plugin key from that folder name):

```bash
cd /path/to/glpi/plugins
git clone https://github.com/parime/assetsign-glpi.git assetsign
cd assetsign
composer install --no-dev --optimize-autoloader
```

Or, without Git or Composer: download `assetsign-glpi-X.Y.Z.zip` from the [releases](https://github.com/parime/assetsign-glpi/releases) and extract it into `plugins/` (it already contains an `assetsign/` folder: nothing to rename).

**2. Install and activate**, either from the UI (**Configuration > Plugins**, "Assetsign & signature") or from the command line:

```bash
php bin/console plugin:install assetsign
php bin/console plugin:activate assetsign
```

**3. Grant rights**: right after a fresh install, only administrator profiles have access (Super-Admin and any profile with the GLPI "Setup" update right, whatever its name). Admin and Technician automatically get everyday usage rights (enough to process handovers day-to-day). For any other profile, or to adjust what Admin/Technician get by default: **Administration > Profiles** > the profile > the **"Assetsign & signature"** tab.

Staff arrivals and departures: on top of the AssetSign rights, the profile needs the GLPI **"Users: Read"** right (as the Technician profile has) and access to an entity where the person is authorized. The person's default entity may stay the root entity: the record is created in the person's entity that the technician can see. No GLPI setup right is needed.

**4. Configure**: the **Setup > Plugins > AssetSign** page (click the plugin name) holds every setting, one form tab per sheet type (live PDF preview): shipping address, managed equipment types, triggers (by assignment or by Status). Configuration is independent per entity, with automatic inheritance.

**Data backup**: before an uninstall and before every update, the plugin backs up its tables, settings, rights and document links under `files/_plugins/assetsign/backups/` (if the backup fails, nothing is deleted or migrated). Signed PDFs and attachments are not in this file: they are GLPI documents, kept by the uninstall and backed up with GLPI. Restore from the console, always simulated first: `php bin/console plugins:assetsign:backup:restore <file> [--apply]`. Details: [INSTALLATION.md](INSTALLATION.md#sauvegarde-des-données-du-plugin) (French).

📖 Full detail (diagrams, screenshots, every setting, the `update.sh` update script, Twig/OPcache caching pitfalls) is in **[INSTALLATION.md](INSTALLATION.md)** (French).

## Screenshots

**A handover record, technician side** - observations and visual condition report with damage markers:

![Handover record: observations and visual condition report](docs/screenshots/assetsign-fiche.png)

**The signature page, recipient side** - PDF review, free-text remark, signature drawn or typed on screen:

![Signature page, recipient side](docs/screenshots/sign-page.png)

All other screenshots (settings, dashboard, lists, tabs, dropdowns...) are in the [user guide](USER_GUIDE.md#screenshots).

## Documentation

Rules shared by all parime plugins, to read before contributing: [common plugin charter](https://github.com/parime/glpi-plugin-template/blob/main/CHARTE.md) (in French).

| Document | For whom / for what |
|---|---|
| **[INSTALLATION.md](INSTALLATION.md)** | Prerequisites, installation, first-time setup, updating the plugin. |
| **[USER_GUIDE.md](USER_GUIDE.md)** | Day-to-day use: detailed behavior, full feature list, dashboard, FAQ. |
| **[ARCHITECTURE.md](ARCHITECTURE.md)** | For developers: code structure, subsystems, repository security, automated test suite. |
| **[TROUBLESHOOTING.md](TROUBLESHOOTING.md)** | Pitfalls encountered and non-obvious decisions made under real conditions. |
| **[CONTRIBUTING.md](CONTRIBUTING.md)** | Contribution workflow, checks before pushing, how to publish a release. |
| **[ROADMAP.md](ROADMAP.md)** | What's under consideration, not yet committed to a specific date. |
| **[SECURITY.md](SECURITY.md)** | How to report a vulnerability. |
| **[docs/ACCESSIBILITY.en.md](docs/ACCESSIBILITY.en.md)** | Findings of the accessibility review and known limits. |
| **[CHANGELOG.md](CHANGELOG.md)** | History of published releases. |

## Translations

The plugin is translated into French, English, German, Spanish, Italian, Polish, Russian and Portuguese
(Brazil). **Translation contributions are welcome on [Hosted Weblate](https://hosted.weblate.org/engage/assetsign-glpi/)**: fixing a term,
improving domain vocabulary or adding a language is done directly in the browser, without Git.
Weblate then proposes the translations through a Pull Request, reviewed before being merged.

The source language of the strings is French. To translate from English instead, add English as a
secondary language in your Weblate profile (Preferences > Languages): its translation is then shown
next to each French source string.

## Reuse and citation

This project is licensed under **GPL-3.0-or-later**. If you reuse code, even partially and without
forking the repository: keep the copyright headers and the [NOTICE](NOTICE) file, keep the same
licence with the source code, state your changes and credit the original project
(https://github.com/parime/assetsign-glpi). To cite the project, see [CITATION.cff](CITATION.cff) (GitHub "Cite this repository"
button). Coding assistants will find these rules in [AGENTS.md](AGENTS.md).

## License

[GPL-3.0-or-later](LICENSE) (GNU GPL version 3 or later), in line with GLPI plugin conventions.
