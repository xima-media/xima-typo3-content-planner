<div align="center">

![Extension icon](Resources/Public/Icons/Extension.png)

# TYPO3 extension `xima_typo3_content_planner`

[![Latest Stable Version](https://typo3-badges.dev/badge/xima_typo3_content_planner/version/shields.svg)](https://extensions.typo3.org/extension/xima_typo3_content_planner)
[![Supported TYPO3 versions](https://typo3-badges.dev/badge/xima_typo3_content_planner/typo3/shields.svg)](https://extensions.typo3.org/extension/xima_typo3_content_planner)
[![Supported PHP Versions](https://img.shields.io/packagist/dependency-v/xima/xima-typo3-content-planner/php?logo=php)](https://packagist.org/packages/xima/xima-typo3-content-planner)
[![Coverage](https://coveralls.io/repos/github/xima-media/xima-typo3-content-planner/badge.svg?branch=main)](https://coveralls.io/github/xima-media/xima-typo3-content-planner)
[![CGL](https://img.shields.io/github/actions/workflow/status/xima-media/xima-typo3-content-planner/cgl.yml?label=cgl&logo=github)](https://github.com/xima-media/xima-typo3-content-planner/actions/workflows/cgl.yml)
[![Tests](https://img.shields.io/github/actions/workflow/status/xima-media/xima-typo3-content-planner/tests.yml?label=tests&logo=github)](https://github.com/xima-media/xima-typo3-content-planner/actions/workflows/tests.yml)
[![License](https://poser.pugx.org/xima/xima-typo3-content-planner/license)](LICENSE.md)

</div>

This TYPO3 extension adds a status, responsible editors and comments with todos to pages and other records in the backend.

![Page](./Documentation/Images/page.jpg)

TYPO3 has no built-in way to see which pages are still in progress, who is responsible and what is left to do, so teams track this in spreadsheets or tickets outside the backend. This extension keeps that information on the record itself and shows it in the page tree, the record list and the file list, which fits content migrations and editorial workflows.

## ✨ Features

**[Status](https://docs.typo3.org/p/xima/xima-typo3-content-planner/main/en-us/Configuration/Status.html)** — Colorful, customizable status labels for pages and records
* [Change status](https://docs.typo3.org/p/xima/xima-typo3-content-planner/main/en-us/Usage/StatusChange.html) via page tree, module header, record list or edit form
* Bulk update multiple records at once or via [console command](https://docs.typo3.org/p/xima/xima-typo3-content-planner/main/en-us/Usage/Command.html)

**[Assignee](https://docs.typo3.org/p/xima/xima-typo3-content-planner/main/en-us/Usage/Assignee.html)** — Assign responsible editors to records
* Quick actions: "Assign to me" / "Unassign" shortcuts
* Optional auto-assignment on status change

**[Comments](https://docs.typo3.org/p/xima/xima-typo3-content-planner/main/en-us/Usage/Comments.html)** — Discuss records directly in the backend
* [Todos](https://docs.typo3.org/p/xima/xima-typo3-content-planner/main/en-us/Usage/Comments.html#todos) and [resolution](https://docs.typo3.org/p/xima/xima-typo3-content-planner/main/en-us/Usage/Comments.html#resolution) tracking within comments
* [Threaded replies](https://docs.typo3.org/p/xima/xima-typo3-content-planner/main/en-us/Usage/Comments.html#threaded-replies) and [shareable links](https://docs.typo3.org/p/xima/xima-typo3-content-planner/main/en-us/Usage/Comments.html#share-link)

**[Dashboard](https://docs.typo3.org/p/xima/xima-typo3-content-planner/main/en-us/Usage/Dashboard.html)** — Ready-to-use dashboard preset with dedicated widgets
* Overview, status, updates, key figures, comments widgets
* [Configurable widget](https://docs.typo3.org/p/xima/xima-typo3-content-planner/main/en-us/Usage/Dashboard.html#configurable-widget) with custom filters (TYPO3 v14+)

**[Notifications](https://docs.typo3.org/p/xima/xima-typo3-content-planner/main/en-us/DeveloperCorner/Notifications.html)** — Stay informed about records you watch
* Eye-icon watch/unwatch toggle in the record header: mute records you're done with, watch records you never touched — a mute is sticky and survives future auto-watch triggers
* Backend toolbar badge with an unread count and a dropdown of recent updates
* Periodic email digest via the schedulable `content-planner:notification:digest` console command, opt-out per backend user in the user settings; override the default `Resources/Private/Templates/Mail/NotificationDigest.html`/`.txt` templates by registering your own path (at a higher array key) in `$GLOBALS['TYPO3_CONF_VARS']['MAIL']['templateRootPaths']`
* Retention and orphan cleanup via the schedulable `content-planner:notification:cleanup` console command (configurable read/unread thresholds, `--dry-run`); see the recommended scheduler setup below

**Extensibility** — Works beyond pages
* Extend [additional database records](https://docs.typo3.org/p/xima/xima-typo3-content-planner/main/en-us/DeveloperCorner/AdditionalRecords.html) with status behavior
* Built-in support for content elements and [files/folders](https://docs.typo3.org/p/xima/xima-typo3-content-planner/main/en-us/Usage/Filelist.html)
* Register custom [notification channels](https://docs.typo3.org/p/xima/xima-typo3-content-planner/main/en-us/DeveloperCorner/Notifications.html) via a DI tag
* [Pagetree Facets](https://docs.typo3.org/p/xima/xima-typo3-content-planner/main/en-us/Usage/PagetreeFacets.html) filter facet for the optional `konradmichalik/typo3-pagetree-facets` extension (TYPO3 v13+)

## 🔥 Installation

### Requirements

* TYPO3 13.4 LTS or 14.3 LTS
* PHP 8.2, 8.3, 8.4, 8.5, or 8.6

### Compatibility

| **Version** | **TYPO3** | **PHP** |
|-------------|-----------|---------|
| 2.x         | 13-14     | 8.2-8.6 |
| 1.x         | 12-13     | 8.1-8.5 |

### Composer

[![Packagist](https://img.shields.io/packagist/v/xima/xima-typo3-content-planner?label=version&logo=packagist)](https://packagist.org/packages/xima/xima-typo3-content-planner)
[![Packagist Downloads](https://img.shields.io/packagist/dt/xima/xima-typo3-content-planner?color=brightgreen)](https://packagist.org/packages/xima/xima-typo3-content-planner)

``` bash
composer require xima/xima-typo3-content-planner
```

### TER

[![TER downloads](https://typo3-badges.dev/badge/xima_typo3_content_planner/downloads/shields.svg)](https://extensions.typo3.org/extension/xima_typo3_content_planner)

Download the zip file from [TYPO3 extension repository (TER)](https://extensions.typo3.org/extension/xima_typo3_content_planner).

### Setup

After the installation, update the database schema and setup the extension:

``` bash
vendor/bin/typo3 database:updateschema
vendor/bin/typo3 extension:setup --extension=xima_typo3_content_planner
```

### Recommended scheduler setup

If notifications are enabled, schedule both the email digest and the retention cleanup command —
digest first, cleanup afterwards — via TYPO3 scheduler ("Execute console commands" task) or an
external cron, e.g. daily:

``` bash
0 6 * * *  vendor/bin/typo3 content-planner:notification:digest
15 6 * * * vendor/bin/typo3 content-planner:notification:cleanup
```

`content-planner:notification:cleanup` deletes read notifications older than 30 days and unread
ones older than 90 days by default (both configurable in the extension configuration), plus
watcher/notification rows for deleted records or deleted/disabled backend users. Add `--dry-run`
to either command to preview its effect without changing anything.

## 🚀 Quick start

After the setup, open a page in the **Page** module and pick a status in the status dropdown of the module header. The status then shows in the page tree, and the same dropdown is available for records in the **List** module.

## 📚 Documentation

Please have a look at the
[official extension documentation](https://docs.typo3.org/p/xima/xima-typo3-content-planner/main/en-us/Index.html).

## 🧑‍💻 Contributing

Please have a look at [`CONTRIBUTING.md`](CONTRIBUTING.md).

## 💎 Credits

Relax icons by Chattapat
from <a href="https://thenounproject.com/browse/icons/term/relax/" target="_blank" title="relax Icons">
Noun Project</a> (CC BY 3.0)

Thanks to [move:elevator](https://www.move-elevator.de/) and [XIMA](https://www.xima.de/) for supporting the development of this extension.

## ⭐ License

This project is licensed
under [GNU General Public License 2.0 (or later)](LICENSE.md).
