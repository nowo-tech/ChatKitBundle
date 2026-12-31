# Installation

## Table of contents

- [Requirements](#requirements)
- [Install with Composer](#install-with-composer)
- [Register the bundle (without Flex)](#register-the-bundle-without-flex)
- [Configuration file](#configuration-file)
- [Your user entity](#your-user-entity)
- [Routes](#routes)
- [Database](#database)
- [Contracts to implement](#contracts-to-implement)
- [Render the dock](#render-the-dock)
- [Publish assets](#publish-assets)
- [Icons](#icons)
- [Realtime (Mercure)](#realtime-mercure)
- [Retention purge](#retention-purge)
- [FrankenPHP](#frankenphp)

## Requirements

- PHP `>=8.3 <8.7`. The floor is **8.3**, above the Nowo minimum of 8.2 (REQ-SF-001), because the bundle uses
  **typed class constants** (`public const int MAX_LENGTH = 4000;`, `private const int PAGE_SIZE = 30;`, …), a PHP 8.3
  feature that is a parse error on 8.2. Rector (`withPhpVersion(PHP_83)`) targets the same floor.
- Symfony 7.4, 8.0 or 8.1+: FrameworkBundle, SecurityBundle (CSRF), TwigBundle, Doctrine ORM, Symfony UX Icons
- Twig Extra (`twig/extra-bundle`, `twig/string-extra`) — installed as dependencies; register `Twig\Extra\TwigExtraBundle\TwigExtraBundle` when Flex does not.
- Optional: `symfony/mercure-bundle` (realtime), Symfony Messenger (asynchronous Web Push), a Web Push library behind
  `ChatPushSenderInterface`

## Install with Composer

```bash
composer require nowo-tech/chat-kit-bundle
```

With **Symfony Flex**, the recipe registers the bundle and copies `config/packages/nowo_chat_kit.yaml` (with `user_class: App\Entity\User` — adjust it) and `config/routes/nowo_chat_kit.yaml`.

## Register the bundle (without Flex)

```php
// config/bundles.php
return [
    // ...
    Nowo\FormKitBundle\NowoFormKitBundle::class => ['all' => true], // required dependency: forms are FormKit Types
    Nowo\ChatKitBundle\NowoChatKitBundle::class => ['all' => true],
];
```

## Configuration file

```yaml
# config/packages/nowo_chat_kit.yaml
nowo_chat_kit:
    profiles:
        default:
            user_class: App\Entity\User
```

`user_class` is required (it becomes the target of the chat tables' user foreign keys). Every other key is optional —
see [CONFIGURATION.md](CONFIGURATION.md).

## Your user entity

The entity implements `Nowo\ChatKitBundle\Model\ChatUserInterface`:

```php
use Nowo\ChatKitBundle\Model\ChatUserInterface;

class User implements UserInterface, ChatUserInterface
{
    public function getChatPublicId(): string { return $this->uuid; }     // never the numeric id
    public function getChatDisplayName(): string { return $this->name; }
    public function getChatInitials(): string { return mb_substr($this->name, 0, 1); }
    public function getChatEmail(): ?string { return $this->email; }       // null hides it
    public function getChatLocale(): ?string { return $this->locale; }     // Web Push texts
}
```

The public id appears in URLs, the JSON API and realtime topics: use a UUID (or another unguessable id).

## Routes

```yaml
# config/routes/nowo_chat_kit.yaml
nowo_chat_kit:
    resource: '@NowoChatKitBundle/Resources/config/routes.php'
    prefix: /chat
```

The JSON API answers under `/chat/api/…` (route names `nowo_chat_api_*`). Every endpoint checks the signed-in user
itself (401 for guests); you can also cover `^/chat` in `access_control` (when your firewall redirects to a login page, the dock treats the redirect as an expired session and clears its browser storage).

## Database

The bundle maps its entities (`nowo_chat_conversation`, `nowo_chat_participant`, `nowo_chat_message`,
`nowo_chat_reaction`, `nowo_chat_user_settings`). Generate and run a migration:

```bash
php bin/console doctrine:migrations:diff
php bin/console doctrine:migrations:migrate
```

## Contracts to implement

| Interface | Required | Default | Role |
| --- | --- | --- | --- |
| `ChatDirectoryInterface` | yes | — | Find users by public id / ids, the people picker contacts, the support agents |
| `ChatAccessPolicyInterface` | yes | — | Reachable accounts, support agents, who may message whom |
| `ChatContextDirectoryInterface` | no | none (client API `contacts` / `direct` answer 404 in a context) | 2.28: people of a client API context |
| `ChatChannelSourceInterface` | no | no channels | Group conversations of your application (e.g. one per project) |
| `ChatRealtimeTransportInterface` | no | Mercure when a hub is configured, else polling only | Realtime transport |
| `ChatParticipantResolverInterface` | no | the security user when it implements `ChatUserInterface` | Maps the signed-in user to the chat participant |
| `ChatPushSenderInterface` | no | no push | Web Push delivery |
| `ChatLinkPreviewProviderInterface` | no | no cards | Previews of links to your application, checked per viewer |
| `ChatDigestSenderInterface` | no | no email | Email of the conversations still unread |
| `RetentionPolicyProviderInterface` | no | configured `retention_days` | Retention days read at run time on every purge |

Alias them in `config/services.yaml`:

```yaml
services:
    Nowo\ChatKitBundle\Contract\ChatDirectoryInterface: '@App\Chat\MyDirectory'
    Nowo\ChatKitBundle\Contract\ChatAccessPolicyInterface: '@App\Chat\MyPolicy'
```

See [USAGE.md](USAGE.md#contracts) for what each method must answer.

## Render the dock

Once, in the layout of signed-in pages:

```twig
{{ include('@NowoChatKitBundle/dock.html.twig') }}
```

Guests and unreachable accounts get nothing. The template loads `css/nowo-chat.css` and `js/nowo-chat.js` from the
`nowo_chat_kit` asset package (`symfony/asset`, a dependency of the bundle, maps it to `/bundles/nowochatkit`); the
script mounts the dock after first paint (and again after Turbo visits). These are the exact tags the bundle templates
(`dock.html.twig`, `page.html.twig`) emit — use the same ones if you load the assets yourself (e.g. after emptying the
`nowo_chat_assets` block):

```twig
<link rel="stylesheet" href="{{ asset('css/nowo-chat.css', 'nowo_chat_kit') }}">
<script src="{{ asset('js/nowo-chat.js', 'nowo_chat_kit') }}" defer></script>
```

## Publish assets

```bash
php bin/console assets:install
```

## Icons

The dock draws its icons with **Symfony UX Icons** (`icon_set: ux_icon`, Tabler names by default). Import them so they
are served locally (no Iconify request at runtime):

```bash
php bin/console ux:icons:import tabler:message-circle tabler:edit tabler:chevron-up tabler:chevron-down tabler:arrow-bar-to-right tabler:x \
    tabler:send tabler:arrow-left tabler:arrow-down tabler:search tabler:hash tabler:lifebuoy tabler:refresh \
    tabler:bolt tabler:mood-smile tabler:check tabler:pencil tabler:trash tabler:link tabler:external-link
```

An icon UX Icons cannot find falls back to the built-in SVG; `icon_set: svg_inline` uses only the built-in set.

## Realtime (Mercure)

With `symfony/mercure-bundle` configured (FrankenPHP's built-in hub works), messages, typing, presence and read
receipts arrive live; without it, the dock polls (every `pollMs`, slower when the tab is hidden). Topics are private
(`/nowo-chat/users/<public id>`); the dock receives a 15-minute subscriber token for its own topic only.

## Retention purge

Schedule the purge daily (Scheduler, cron…):

```bash
php bin/console nowo:chat:purge --no-interaction
```

It deletes messages older than `retention_days` (minimum 30) in bounded batches. With a
`RetentionPolicyProviderInterface` (1.31) the window is read from your application on every run; `retention_days` is the
fallback. Watch its exit code: with a [legal hold](USAGE.md#ending-your-holds) (2.51) whose service is missing it deletes
nothing and exits with 1.

## FrankenPHP

The bundle is designed for FrankenPHP worker mode: per-request memoization is reset between requests
(`ResetInterface`). See [FRANKENPHP-WORKER-AUDIT.md](FRANKENPHP-WORKER-AUDIT.md) and the demo in
[DEMO-FRANKENPHP.md](DEMO-FRANKENPHP.md).
