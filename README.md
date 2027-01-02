![Latest version](https://img.shields.io/github/v/release/fisharebest/webtrees?sort=semver)
![Licence](https://img.shields.io/github/license/fisharebest/webtrees)
[![Translation status](translate.webtrees.net/widget/webtrees/svg-badge.svg)](https://translate.webtrees.net/projects/webtrees/)

# webtrees — online collaborative genealogy

**webtrees** is a web application for recording, viewing and sharing your family history.
It imports and exports standard GEDCOM files, making it compatible with every major
desktop genealogy application.

You host it on your own web server, so you stay in control of your data. Multiple
family members can collaborate on the same tree at the same time, and you decide
who can see what through fine-grained privacy rules.

Key features:

* Full editing of individuals, families, sources, media and other GEDCOM records
* Interactive charts — pedigree, fan, descendants, relationships
* Privacy controls per record, per user, per tree
* Multi-language interface (70+ translations)
* Theming support with several built-in themes
* Module system for extending functionality
* Multiple family trees in one installation

For user documentation, screenshots and demos visit **<https://webtrees.net/>**.

This software is licensed under the GNU General Public License v3 or later.
See [LICENSE.md](LICENSE.md) for the full text.

---

## Improvements in this fork

This is a fork of [fisharebest/webtrees](https://github.com/fisharebest/webtrees). It contains the
improvements below. Each one is a single commit, so it can be offered upstream as a separate pull request.
Changes that were needed to combine them with newer versions of upstream are in the merge commits.

These numbers are missing, because upstream can do the same now: 2, the protection against submitting a form twice
(`e6a98c8722`), 17, the fix of the search for duplicates on MariaDB, 58, the names in the index (`7326612a74`), and 63, the
relationships in large trees (`1b9b4919f8`).

| # | Improvement | Commit | Applies to upstream on its own |
|---|-------------|--------|--------------------------------|
| 1 | **Dates in the user's language.** Fields accept dates as webtrees shows them, e.g. `13. März 1955` or `zwischen 1900 und 1910`. Unknown dates are rejected, instead of being saved without a warning. Fixes the shortcut for Hebrew dates. | `2b6d67c75e` | yes |
| 3 | **Warning before unsaved changes are lost** in the edit forms, messages, news, stories and FAQ. | `97ed789853` | small conflict in `edit-record.phtml` |
| 4 | **Confirmation before adding an individual with no details.** | `37779040ca` | no, needs 3 |
| 5 | **Search.** The quick search suggests individuals, `Surname, given name` works, and similar names are shown if nothing was found. Escapes the autocomplete results, which were inserted as HTML. | `3163203dc4` | small conflicts in `SearchService.php` and its test ¹ |
| 6 | **Simpler form for adding individuals.** The important sections are open, the other fields are behind a "More fields" button. | `892ad8e028` | no, touches the same lines as 3, 4 and the optional fields of upstream |
| 7 | **Add relatives from the edit menu** of an individual, not only at the end of the families tab. | `0a01048630` | small conflict in `individual-page-menu.phtml` |
| 8 | **Small screens.** Menu button, smaller header (105 instead of 253 pixels), scrollbars for wide tables. | `3e201eb285` | yes |
| 9 | **Charts.** The menu describes each chart, and a chart updates when an option changes. | `2cc7c31520` | small conflict in `init.js` ² |
| 10 | **Home page** starts with an individual and their close family. Existing home pages keep their blocks. | `26d41dafcd` | yes |
| 11 | **Media.** The upload dialog opens immediately when adding a media object to a record. | `ed12693c1f` | small conflicts in `init.js` ² and `edit-fact.phtml` |
| 12 | **Control panel** uses the color mode of the theme, and the list of modules has a filter. | `194344db67` | yes |
| 13 | **Accessibility.** Names for buttons and fields, valid ARIA attributes, larger targets, and a confirmation dialog that names the action. | `ccc25429b0`, `6438a3235f`, `13e40e4b6a` | small conflicts in the styles, `misc.js`, `new-individual.phtml` and `user-messages.phtml` |
| 14 | **German translation.** All messages are translated, and buttons have consistent labels. | `92afdb92d0` | yes ³ |
| 15 | **Relationship to the user** on the page of an individual, with a link to the chart. | `06bf399da8` | small conflict in `individual-page.phtml` |
| 16 | **History.** Shows the changes of a record, restores previous versions and deleted records. | `7fef1b5f33` | translations only ¹ |
| 18 | **Research overview.** A work list for editors: implausible data, possible duplicates and missing data. | `82c60ff9a6` | translations only ¹ |
| 19 | **Places.** Finds different spellings of the same place, and missing coordinates. | `5a21406d72` | no, needs 18 |
| 20 | **Simpler page for an individual.** A summary at the top, empty tabs are hidden, and there is one menu for each event. | `237eee8a68` | no, touches the same lines as 8 and 15 |
| 21 | **Life story.** A tab with a short introduction, a timeline, pictures and a map. | `d29716996d` | translations only ¹ |
| 22 | **On the phone.** webtrees can be installed as an app, and photos of a document are saved as a source in one step. | `9ef6c662f4` | small conflict in `individual-page-menu.phtml` |
| 23 | **Contributions from relatives** without an account. Editors send a link, and check the photos and memories that they receive. | `f1153d6512` | no, needs 22 |
| 24 | **People on photos.** Mark faces, and link them to individuals (GEDCOM 7 `CROP`). | `b4875ddfed` | small conflicts in the lists of imports ² |
| 25 | **Show only a part of the tree to some users.** Restrict a user to the relatives or the descendants of one individual. Everything else is hidden, including names. Also fixes the autocomplete for surnames. | `9e2ecb37a8` | no, upstream moved the queries for surnames to `SurnameService` ¹ |
| 26 | **Fix: pages failed when two visitors opened them at the same time.** The hit counter gave a duplicate key, and an error 500. | `5c85e41295` | yes |
| 27 | **Missing files of photos.** Pages show the silhouette instead of an error image. | `5969b6f44d` | small conflict in `SlideShowModuleTest.php` |
| 28 | **Warning before saving implausible data**, such as a death before the birth. | `1dfb1d48e5` | no, needs 18 and 25 |
| 29 | **Suggestions while entering data.** Shows individuals who may already exist, and the places and sources used last. | `cd07d98b05` | no, needs 28 |
| 30 | **Chart first.** The options of a chart are in a small toolbar. | `325639b0ab` | no, needs 9 |
| 31 | **Zoom and move charts** with the mouse or the fingers. The chart starts at the selected individual. | `1ee16b416f` | no, needs 30 |
| 32 | **New fan chart.** Sharp, with complete names. A click moves to that individual. Colours for sex, place of birth or missing data. | `555eb3045a` | translations only ¹ |
| 33 | **Fix: could not add individuals to the lifespans and timeline charts.** | `4ea3b69e18` | small conflict in `TimelineChartModuleTest.php` |
| 34 | **Lifespans and timeline start with the close family**, not with one individual. | `073319fd63` | no, needs 33 |
| 35 | **Map of the migration of a family**, with a slider for the year. Needs coordinates in the geographic data. | `e9733420a2` | small conflict in `pages/index.js` ¹ |
| 36 | **Print a chart as a poster**, from A4 to A0, or save it as a PDF. | `a43d571b9c` | no, needs 31 |
| 37 | **Edit next to the chart.** A panel at the side edits an individual, without leaving the chart. | `b0a711b631` | small conflicts in the lists of imports, `AddNewFact.php` and `unsaved.js` ¹ |
| 38 | **Add a whole family in one step.** One table for the parents and the children. | `8d2cde91f7` | no, needs 28 and 29 |
| 39 | **Broken custom modules do not break the website.** Modules that were written for another version of webtrees are switched off, and the administrators get a message. | `f28a5a5002` | translations only ¹ |
| 40 | **Coordinates for many places in one go.** Only certain results are selected, the others are marked. Each result has a link to a map. | `4bb816fa84` | no, needs 19 |
| 41 | **Emails on days with anniversaries.** Users can ask for them in their account. Run `php index.php anniversary-emails` once a day. | `e847bd2496` | translations only ¹ |
| 42 | **Fix: scripts in the tabs of custom modules were not executed.** The page of an individual loads tabs in the same way as other content. | `940a5bdb23` | yes |
| 43 | **One source for several individuals.** Select a source and tick births, deaths, etc. of a close family, of ancestors or of descendants. Editors see at each fact if it has no source. | `4f3958764a` | no, needs 18, 20 and 34 |
| 44 | **Family book to print.** Life stories, pictures and a fan chart of the ancestors or descendants of an individual, for the printer or as a PDF. Each individual has a number, so references also work on paper. | `c386537eb0` | no, needs 21, 32 and 43 |
| 45 | **Fix: pages failed when two visitors opened a new place at the same time.** Both requests added the same place, and one of them gave an error 500. | `3691d5fd1a` | yes |
| 46 | **Faster pages with many individuals: cache.** Items of the current request are in a plain array instead of a library that took a third of the time. | `b703f00355` | yes |
| 47 | **Faster pages with many individuals: privacy.** The privacy check of a fact no longer loads the relatives that it links to. | `4b5764cda0` | yes |
| 48 | **Links to a hidden tree lead to the login page**, and then to the page that was wanted. Before, guests got an error. | `b11a72d177` | small conflicts in `Router.php` and its test |
| 49 | **Stay signed in.** A checkbox in the login form keeps the session for 90 days after the last visit. | `ae917ffd1d` | translations only ¹ |
| 50 | **Faster list of places.** The places of a level, their coordinates and the number of records are loaded with a few queries, instead of six for each place. | `8b112ff39c` | yes |
| 51 | **Faster pages with many links.** The request is validated only once when creating URLs. | `6210027f08` | yes |
| 52 | **Clearer page of an individual on phones.** The label of a fact is above its value, all the tabs are visible, and links are big enough for a finger. One line shows how many events have no source. | `53a334fde7` | no, needs 20 and 43 |
| 53 | **Fewer queries for modules.** The settings of a module are loaded with one query, instead of one for each setting. | `d268091f30` | yes |
| 54 | **Faster research tasks.** The individuals that need to be checked are loaded with one query. | `4105d66c89` | no, needs 18 |
| 55 | **Faster lists and searches.** Records are split into facts only when these are needed. | `e677b5f265` | yes |
| 56 | **Fix: places lost their individuals.** If a record was updated twice in one request, the list of places no longer found it. | `39012d4656` | yes |
| 57 | **One spelling for each place.** Asks before saving a new place, if the tree already contains it with a different spelling, or with more or fewer levels. | `35de28a5da` | no, needs 19, 28 and 29 |
| 59 | **Fix: large pages froze the browser.** Font Awesome searched the page again for each added element, so a map or chart with thousands of individuals never finished. | `ee09b895a3` | yes |
| 60 | **Charts with up to 99 generations.** Also the printed book, and the reports with all generations. A branch that occurs in many places is only shown once from generation 10 on, and large fan charts leave out unknown ancestors. All charts have the same form for their options. | `3c45da3210` | no, needs the other improvements of the charts |
| 61 | **Consistent user interface.** Print icon, dark mode of the printed book and the lifespans, overlapping labels in the timeline, alignment of numbers in tables, and German labels. | `b7ec89d8e8` | conflicts in the styles, and in the pages of other improvements |
| 62 | **Faster charts that are easier to use.** Smooth zoom with the mouse wheel, also in large charts. Diagrams start with the whole chart, and can fill the screen. Drag the fan chart at any individual, and click to see the next fan without a new page. | `0c2cfacfa3` | no, needs 31, 32, 37 and 60 |
| 64 | **Complete sentences in the descendancy report.** | `8f10fb258b` | yes |
| 65 | **Readable pedigree report.** No duplicate places or empty lines, and text does not overlap. | `af3a4691c3` | yes |
| 66 | **No empty rows in the reports** of births, deaths and marriages. An option shows events without a date and a place. | `caa779981c` | yes |
| 67 | **Lists on phones.** Individuals and families are cards. Lists have 50 rows, and filters with clear names. | `ef3ad65391` | no, needs the other improvements of the lists |
| 68 | **Lists start with content.** The most common surnames, and all media objects. | `5afe8a4982` | no, needs 67 |
| 69 | **Find places in long lists.** A filter, the most important places first, and a link to the different spellings. | `d817ee7ac3` | no, needs 19 |
| 70 | **Birth and death in every chart box.** Long places do not hide the death any more. Editors can add an unknown spouse in its box. | `7cff778890` | conflicts in the styles |
| 71 | **Zoom the interactive tree** with the mouse wheel or buttons. It does not jump any more when it loads more individuals. | `7d2a825c16` | no, needs 62 |
| 72 | **Groups in the menus of charts and reports.** Reports also have a description. | `f133b531fd` | no, needs the descriptions of the charts |
| 73 | **Missing places on the pedigree map** are explained. | `3df42ce23e` | yes |
| 74 | **Simple options for reports.** One button for each kind of output, and dates in the language of the user. | `66813fd353` | yes |
| 75 | **Colors with enough contrast** in the webtrees theme. The dark mode is part of upstream now. | `0464a4b8f8` | conflicts in the styles |
| 76 | **Fix: the list of all places failed on MariaDB and MySQL** if the full name of a place was long. | `dbbb059c57` | yes |
| 77 | **Fix: the page for media objects at the wrong level was empty** (error 405). | `f0033f916e` | yes |
| 78 | **The buttons of a chart do not hide its last boxes** any more. | `183ff9f89e` | no, needs 31 |

¹ New German messages are at the end of `resources/lang/de/messages.po`, so these commits conflict there. Keep both sides.<br>
² Several commits add a line to the same list of imports or calls. Keep both sides.<br>
³ Upstream manages translations at [translate.webtrees.net](https://translate.webtrees.net/projects/webtrees/), so submit them there instead of in a pull request.

The most suitable ones to start with are the bug fixes (26, 45, 59, 76 and 77), and then 1, 3, 7 and 8. The home page (10) and the open
sections (6) change the defaults for everybody, so discuss them upstream first.

To prepare a pull request:

```bash
git remote add upstream https://github.com/fisharebest/webtrees.git
git fetch upstream
git switch -c fix/hit-counter upstream/main
git cherry-pick 5c85e41295
```

The compiled files in `public/` are **not** updated by these commits, because every one of them would conflict.
After a checkout, run `npm ci`, `npm run build` and `php index.php build:compile-po-files`.
The tests for the scripts are run with `npm test`.

---

## Getting started

### Download

Download the latest stable release from
[github.com/fisharebest/webtrees/releases/latest](https://github.com/fisharebest/webtrees/releases/latest).

### Server requirements

| Component | Requirement |
|-----------|-------------|
| PHP | 8.3 – 8.6 |
| Database | MySQL (recommended), PostgreSQL, SQLite, or SQL Server |
| Web server | Apache, NGINX, IIS or similar (URL rewriting needed for pretty URLs) |
| Disk space | ~100 MB for application files, plus space for media and database |

Required PHP extensions: `ctype`, `curl`, `gd`, `iconv`, `intl`, `json`, `mbstring`,
`pcre`, `pdo`, `session`, `xml`.

Recommended PHP extensions: `exif` (auto-rotate images), `zip` (compress downloads
and use the upgrade wizard), `zlib` (compress HTTP responses).

PHP memory and execution time should be scaled to your tree size:

| Tree size | Memory | Max execution time |
|-----------|--------|--------------------|
| Small (500 individuals) | 16–32 MB | 10–20 s |
| Medium (5 000 individuals) | 32–64 MB | 20–40 s |
| Large (50 000 individuals) | 64–128 MB | 40–80 s |

### Installation

1. Upload and extract the release archive to an empty folder on your web server.
2. Navigate to the URL in your browser — the setup wizard starts automatically.
3. Create your first family tree and optionally import a GEDCOM file.

If the setup detects an existing webtrees database (or a PhpGedView installation),
the wizard will recover/upgrade it.

PhpGedView imports include accepted GEDCOM records, accounts, tree privacy settings,
favourites, news and messages. Recognised home-page blocks retain their layout and
supported settings, including HTML content and titles. Unsupported blocks are
skipped; media files must be moved separately.

Full installation and upgrade guides are available at <https://webtrees.net/>.

---

## Technical architecture

### Project structure

```
app/                        Application source (PSR-4 root: Fisharebest\Webtrees\)
├── Cli/Commands/           CLI commands (extend AbstractCommand)
├── Contracts/              Interfaces (*Interface suffix)
├── Enums/                  PHP enumerations
├── Factories/              Object creation (Registry pattern)
├── Http/
│   ├── RequestHandlers/    HTTP controllers (one class per route action)
│   ├── Middleware/         HTTP controllers (one class per route action)
│   └── Routes/             Route definitions
├── Module/                 Modules (charts, reports, sidebars, tabs, themes…)
├── Services/               Domain services
└── …                       Domain classes (Individual, Family, Tree, etc.)

resources/
├── css/                    Stylesheets (compiled by webpack)
├── js/                     JavaScript (compiled by webpack)
├── lang/                   Language files (*.po and *.pot, compiled for release)
└── views/                  View templates (*.phtml)

tests/
├── Unit/                   Unit tests
└── Feature/                Feature/integration tests

public/                     Web-accessible assets (compiled CSS/JS, images, fonts)
data/                       Runtime data (config, GEDCOM files, cache — not in VCS)
modules_v4/                 Third-party module directory
```

Run `php index.php dev:update-po-files` after adding translatable messages to refresh the
POT templates and PO catalogs.
Run `php index.php build:compile-po-files` to generate .php and .js files used by the application.

### Namespace and autoloading

| Namespace | Directory | Standard |
|-----------|-----------|----------|
| `Fisharebest\Webtrees\` | `app/` | PSR-4 |
| `Fisharebest\Webtrees\Tests\` | `tests/` | PSR-4 |

Global helper functions are in `app/Helpers/functions.php` (loaded via composer
`autoload.files`).

### Coding standards

webtrees follows [PSR-12](https://www.php-fig.org/psr/psr-12) with these additional rules:

* Abstract classes are named `Abstract*`.
* Interfaces are named `*Interface`.
* Traits are named `*Trait`.
* Local variables and parameters use `$snake_case`.
* Nullable types are written `Type|null`, not `?Type`.
* PHP function/constant calls never use named arguments.
* Variable names are full English words (`$variables`, not `$vars`).
* Comments and identifiers use US English (`$color`, not `$colour`).
* All PHP functions and constants are imported with `use`; unused imports are removed.
* No two consecutive blank lines.
* Unit test method names are `camelCase`, not `snake_case`.

For javascript, we use [semistandard](https://github.com/standard/semistandard).

PSR standards applied:

| PSR | Topic |
|-----|-------|
| PSR-4 | Autoloading |
| PSR-6 | Caching |
| PSR-7 | HTTP messages |
| PSR-11 | Dependency injection container |
| PSR-12 | Coding style |
| PSR-15 | HTTP request handlers and middleware |
| PSR-17 | HTTP factories |
| PSR-18 | HTTP client |
| PSR-20 | Clock |

### Dependencies

All dependencies are pinned to exact version numbers (no ranges).

**Main PHP dependencies** (via Composer):

* `fisharebest/collection`, `fisharebest/database`
* `symfony/cache`, `symfony/console`, `symfony/mailer`, `symfony/http-client`
* `league/flysystem`
* `league/commonmark`
* `aura/router`

**Main JavaScript dependencies** (via npm / webpack):

* Bootstrap 5
* Font Awesome
* LeafletJs
* DataTables
* Chart.js, Tom Select, Sortable.js

### Building from source

Prerequisites: PHP 8.3+, [Composer](https://getcomposer.org/),
[Node.js](https://nodejs.org/) with npm.

```bash
# Install PHP dependencies
composer install

# Install JS dependencies and compile assets
npm ci
npm run build

# Compile language files
composer compile-po-files

# Create a .ZIP file containing a release
composer create-release
```

### Quality and CI

Run the full local CI suite:

```bash
composer ci
```

This executes, in order:

| Tool | Purpose | Config file |
|------|---------|-------------|
| PHP_CodeSniffer | PSR-12 style enforcement | `phpcs.xml.dist` |
| PHPUnit | Unit and feature tests | `phpunit.xml.dist` |
| PHPStan (level 6) | Static analysis | `phpstan.neon.dist` |

Individual commands:

```bash
# Coding style (fix automatically)
vendor/bin/phpcbf

# Tests with coverage
vendor/bin/phpunit

# Static analysis
vendor/bin/phpstan
```

### Testing

Tests live in `tests/Unit/` and `tests/Feature/`. Run a subset with:

```bash
vendor/bin/phpunit --filter=testMethodName
vendor/bin/phpunit tests/Feature/SomeTest.php
```

### HTTP architecture

The application uses PSR-15 middleware and request handlers:

1. `index.php` boots the application and dispatches the request.
2. Routes are defined declaratively in `app/Http/Routes/`.
3. Each route maps to a request handler in `app/Http/RequestHandlers/`.
4. Middleware provides cross-cutting concerns (authentication, CSRF, etc.).

### Module system

Most user-visible features are implemented as modules in `app/Module/`. Modules
implement one or more interfaces (e.g. `ModuleChartInterface`,
`ModuleReportInterface`, `ModuleThemeInterface`) and are auto-discovered by the
`ModuleService`.

Third-party modules can be placed in `modules_v4/`.

### Database

webtrees uses `fisharebest/database` for queries and schema synchronisation.
Supported drivers:

* MySQL / MariaDB
* SQLite
* PostgreSQL
* SQL Server
* Firebird

Table names use a configurable prefix so multiple instances can share a database.

CLI tools `database-export` and `database-import` will copy the application tables to
an SQLite database.  Use this for backup/restore, moving databases between servers, etc.
