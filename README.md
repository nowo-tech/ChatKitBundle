# Chat Kit Bundle

[![CI](https://github.com/nowo-tech/ChatKitBundle/actions/workflows/ci.yml/badge.svg)](https://github.com/nowo-tech/ChatKitBundle/actions/workflows/ci.yml) [![Packagist Version](https://img.shields.io/packagist/v/nowo-tech/chat-kit-bundle.svg?style=flat)](https://packagist.org/packages/nowo-tech/chat-kit-bundle) [![Packagist Downloads](https://img.shields.io/packagist/dt/nowo-tech/chat-kit-bundle.svg)](https://packagist.org/packages/nowo-tech/chat-kit-bundle) [![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE) [![PHP](https://img.shields.io/badge/PHP-8.3%2B-777BB4?logo=php)](https://php.net) [![Symfony](https://img.shields.io/badge/Symfony-7.4%20%7C%208.0%20%7C%208.1%2B-000000?logo=symfony)](https://symfony.com) [![GitHub stars](https://img.shields.io/github/stars/nowo-tech/ChatKitBundle.svg?style=social&label=Star)](https://github.com/nowo-tech/ChatKitBundle) [![Coverage](https://img.shields.io/badge/Coverage-99.93%25-brightgreen)](#tests-and-coverage)

> ⭐ **Found this useful?** [Install from Packagist](https://packagist.org/packages/nowo-tech/chat-kit-bundle) · Give it a **star** on [GitHub](https://github.com/nowo-tech/ChatKitBundle) so more developers can find it.

**Chat Kit Bundle** — floating chat dock for Symfony: direct messages, channels and a support inbox with realtime (Mercure), presence, read receipts, typing, Web Push, customizable Twig templates and theme tokens.

> 📋 **Compatible with Symfony 7.4+ and 8.0–8.1+** — PHP 8.3+ (Symfony 8.x requires PHP 8.4+).

![FrankenPHP Friendly Worker Mode](docs/images/frankenphp-friendly.png)

This bundle is **FrankenPHP worker mode friendly**, including worker mode with the kernel kept alive and **kernel reset false** (`FRANKENPHP_RESET_KERNEL=false`). It does not rely on the services resetter: it clears its own memos at every request, command and message boundary, so it also stays correct where `services_resetter` does not run (a host that bypasses it, `messenger:consume --no-reset`, long-running commands). See [docs/FRANKENPHP-WORKER-AUDIT.md](docs/FRANKENPHP-WORKER-AUDIT.md).

## Features

<table>
  <tr>
    <td align="center" width="50%">
      <img src="docs/images/demo/overview.webp" alt="The chat dock in the demo: the conversation list and an open conversation" />
      <br /><sub>Floating dock — list and an open conversation, host UiKit theme</sub>
    </td>
    <td align="center" width="50%">
      <img src="docs/images/demo/page.webp" alt="The full-page chat in the demo's UiKit host layout" />
      <br /><sub>Full-page chat — works without JavaScript, in the host's UiKit layout</sub>
    </td>
  </tr>
  <tr>
    <td align="center" width="50%">
      <img src="docs/images/demo/search-phone.webp" alt="The message search page on a phone: back link, title, the search field and button, folded filters and the results" width="280" />
      <br /><sub>Message search on a phone — UiKit page anatomy, filters folded</sub>
    </td>
    <td></td>
  </tr>
</table>

- **Direct messages** between people your application allows to talk (you decide: same team, same project, anyone…)
- **Channels**: one group conversation per resource of your application (project, room, team) — `project:<uuid>`-style keys from your own provider
- **Support tickets**: a support assistant greets users with topics (incident, billing, how do I…, account, other — configurable), opens numbered tickets (`SUP-000123`) with a topic-specific first reply, asks "continue or new?" after a quiet week, lists earlier tickets with Reopen; agents filter by topic, status and assignee
- **References** in messages: `/task`, `/issue` … commands and a `#` picker insert cards of your application's items, filtered by what everyone in the conversation may open and rendered per viewer (a neutral *Content not visible* chip otherwise)
- **Realtime** through **Mercure** (FrankenPHP's built-in hub or standalone) with private per-user topics — polling fallback when it is off
- **Presence** (online dot, reciprocal opt-out), **typing** indicator and **read receipts** (✓✓ / "Seen by")
- **Edit and delete** your own messages within 15 minutes ("You deleted this message" tombstone; nobody deletes someone else's), **relative times** today with the exact time on hover, **emoji reactions**, **buzz**, configurable **sounds**, **emoji picker**, light **Markdown** (sanitised on the server)
- **Host contexts** (2.24, optional): the web lists (sidebar, conversation list, Explore) narrowed to the account or workspace the person chose in your header, through the client API's context policy ([usage](docs/USAGE.md#chatwebcontextresolverinterface-optional-224))
- **Support inbox page data**, "report a problem" links with context (`data-nowo-chat-open`), moderation events
- **Full-page chat** (`/chat/`) that also works without JavaScript; "open in a page" from every window
- **Message search** (1.37, opt-in): database full-text search (MySQL / MariaDB FULLTEXT, PostgreSQL `tsvector`) filtered in SQL to the messages each viewer may read, a no-JavaScript search page, a JSON endpoint and an optional Ctrl/⌘+K palette group through `nowo-tech/search-kit-bundle` ([usage](docs/USAGE.md#message-search-137))
- **Link previews** of your own pages (checked per viewer) and an optional **email digest** of unread conversations
- **Web Push** only when the application is not open in any tab (your push stack, through one interface)
- **Floating dock**: windows that survive navigation and stay in step across browser tabs; full-screen sheet on phones
- **Customisable markup**: every piece of the UI is a Twig `<template>` the TypeScript clones — override any block
- **UiKit page contract** (REQ-UI-003, `nowo-tech/ui-kit-bundle` ^2.2): the full-page chat renders in the host's UiKit layout and the `--nowo-chat-*` tokens follow the UiKit theme ([templates](docs/TEMPLATES.md))
- **Theme tokens** (`--nowo-chat-*`, defaulting to the UiKit tokens, light / dark fallbacks) and **Symfony UX Icons** (Tabler by default, any set)
- Rate limits, CSRF, IDOR-safe (foreign UUID → 404), no-store responses, retention purge, GDPR export / erasure hooks
- **Runtime settings** (2.14, REQ-RUNTIME-004): retention, support windows, automatic-reply and digest windows, the notification links and (2.15) every limit, size and TTL from `.env` or from the database (InstanceSettings or your own provider), changed without a rebuild ([configuration](docs/CONFIGURATION.md#runtime-settings-214))
- **FrankenPHP worker mode** friendly; 7 locales (en, es, fr, de, it, pt, nl)

## Installation

```bash
composer require nowo-tech/chat-kit-bundle
```

With **Symfony Flex**, the recipe registers the bundle and creates `config/packages/nowo_chat_kit.yaml` (set `user_class`) and `config/routes/nowo_chat_kit.yaml` (prefix `/chat`). Without Flex, see [docs/INSTALLATION.md](docs/INSTALLATION.md).

```php
// config/bundles.php
return [
    Nowo\FormKitBundle\NowoFormKitBundle::class => ['all' => true], // required dependency: forms are FormKit Types
    Nowo\ChatKitBundle\NowoChatKitBundle::class => ['all' => true],
];
```

## Quick start

1. Configure the profile (your user entity implements `Nowo\ChatKitBundle\Model\ChatUserInterface`):

```yaml
# config/packages/nowo_chat_kit.yaml
nowo_chat_kit:
    profiles:
        default:
            user_class: App\Entity\User
```

2. Import the routes, create the tables (`doctrine:migrations:diff`), and implement the two required contracts —
   `ChatDirectoryInterface` (users and contacts) and `ChatAccessPolicyInterface` (who can talk to whom):

```yaml
# config/routes/nowo_chat_kit.yaml
nowo_chat_kit:
    resource: '@NowoChatKitBundle/Resources/config/routes.php'
    prefix: /chat
```

3. Render the dock once in your signed-in layout:

```twig
{{ include('@NowoChatKitBundle/dock.html.twig') }}
```

Full guide: [docs/INSTALLATION.md](docs/INSTALLATION.md) · options: [docs/CONFIGURATION.md](docs/CONFIGURATION.md) · contracts, templates, theme, JS: [docs/USAGE.md](docs/USAGE.md).

## Requirements

- PHP `>=8.3 <8.7` (8.3 floor: the code uses typed class constants, a PHP 8.3 feature)
- Symfony 7.4, 8.0, and 8.1+
- Doctrine ORM, SecurityBundle, TwigBundle, Form, Asset, Symfony UX Icons
- Optional: `symfony/mercure-bundle` (realtime), Symfony Messenger (async push), a Web Push library behind `ChatPushSenderInterface`

### Version information

| Version | PHP | Symfony | Status |
| --- | --- | --- | --- |
| 2.x | 8.3 – 8.5 | 7.4, 8.0, 8.1+ | Supported (bug and security fixes) |
| 1.x | 8.3 – 8.5 | 7.4, 8.0, 8.1+ | Security fixes (Moderate and above) until 6 months after 2.0.0 |

## Demo

A Symfony 8.2 demo runs on FrankenPHP (worker mode by default) with MySQL:

```bash
make -C demo up
# Demo started at: http://localhost:8147
```

`make -C demo/symfony8 setup-db` seeds the accounts **alice**, **bob**, **carol** and **support** (password
`password`); sign in with two of them in two browsers. See [docs/DEMO-FRANKENPHP.md](docs/DEMO-FRANKENPHP.md).

Playwright end-to-end tests and the README screenshots (WebP under `docs/images/demo/`): `make -C demo/symfony8 test-e2e`
and `make -C demo/symfony8 demo-screenshots` (see [docs/CONTRIBUTING.md](docs/CONTRIBUTING.md)).

## Documentation

- [Installation](docs/INSTALLATION.md)
- [Configuration](docs/CONFIGURATION.md)
- [Usage](docs/USAGE.md)
- [Contributing](docs/CONTRIBUTING.md)
- [Code of Conduct](CODE_OF_CONDUCT.md)
- [Changelog](docs/CHANGELOG.md)
- [Upgrading](docs/UPGRADING.md)
- [Release](docs/RELEASE.md)
- [Security](docs/SECURITY.md)
- [Engram](docs/ENGRAM.md)
- [Spec-driven development](docs/SPEC-DRIVEN-DEVELOPMENT.md)
- [GitHub Spec Kit](docs/SPEC-KIT.md)
- [Roadmap](docs/ROADMAP.md)

### Additional documentation

- [Client API v1](docs/API.md) ([OpenAPI](docs/openapi/chat-client-v1.yaml))
  - [Standard Symfony host](docs/USAGE.md#standard-symfony-host)
  - [Using it from a DDD / hexagonal application](docs/USAGE.md#using-it-from-a-ddd--hexagonal-application)
- [Templates (UiKit page contract)](docs/TEMPLATES.md)
- [Architecture](docs/ARCHITECTURE.md)
- [PSR evaluation](docs/PSR.md)
- [Coverage policy](docs/COVERAGE.md)
- [Demo FrankenPHP](docs/DEMO-FRANKENPHP.md)
- [FrankenPHP worker audit](docs/FRANKENPHP-WORKER-AUDIT.md)
- [Concurrency (REQ-RUNTIME-003)](docs/CONCURRENCY.md)
- [GitHub CI](docs/GITHUB_CI.md)
- [GitHub About](docs/GITHUB.md)

## Tests and coverage

- Tests: PHPUnit (unit, integration, functional), Vitest (TypeScript), Playwright (demo e2e)
- PHP: 99.93%
- TS/JS: 96.02%
- Python: N/A

PHP line coverage target: **100%** of includable `src/` (gate **≥ 99%**; last green CI on `main`: 99.93%, 15298/15309 lines). TypeScript coverage is the minimum of statements / branches / functions / lines (REQ-TEST-009): last green CI on `main`: statements 99.52%, branches 96.02%, functions 98.68%, lines 99.62%; gate **≥ 90%**.

```bash
make test
make test-coverage
make test-ts
make qa
```

## License

MIT © 2026 Héctor Franco Aceituno / Nowo.tech
