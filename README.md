<p align="center"><sub>
  <a href="docs/translations/README.ar.md">العربية</a> ·
  <a href="docs/translations/README.de.md">Deutsch</a> ·
  <b>English</b> ·
  <a href="docs/translations/README.es.md">Español</a> ·
  <a href="docs/translations/README.fr.md">Français</a> ·
  <a href="docs/translations/README.it.md">Italiano</a> ·
  <a href="docs/translations/README.ja.md">日本語</a> ·
  <a href="docs/translations/README.ko.md">한국어</a> ·
  <a href="docs/translations/README.nl.md">Nederlands</a> ·
  <a href="docs/translations/README.pl.md">Polski</a> ·
  <a href="docs/translations/README.pt-BR.md">Português (BR)</a> ·
  <a href="docs/translations/README.ru.md">Русский</a> ·
  <a href="docs/translations/README.tr.md">Türkçe</a> ·
  <a href="docs/translations/README.zh-CN.md">简体中文</a>
</sub></p>

<p align="center">
  <a href="https://escalated.dev"><img src="https://raw.githubusercontent.com/escalated-dev/escalated/main/docs/assets/readme/logo.png" width="72" height="72" alt="Escalated"></a>
</p>

<h1 align="center">Escalated for Symfony</h1>

<p align="center">
  Add a complete helpdesk to your Symfony app.<br>
  Tickets, SLAs, escalation rules, an agent inbox and a customer portal, running on your own database.
</p>

<p align="center">
  <a href="https://escalated.dev"><b>Website</b></a> ·
  <a href="https://escalated.dev/docs"><b>Docs</b></a> ·
  <a href="https://escalated.dev/cloud"><b>Cloud</b></a> ·
  <a href="CHANGELOG.md"><b>Changelog</b></a>
</p>

<br>

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/escalated-dev/escalated/main/docs/assets/readme/inbox-dark.png">
  <img src="https://raw.githubusercontent.com/escalated-dev/escalated/main/docs/assets/readme/inbox-light.png" alt="The Escalated agent inbox: saved views with counts, SLA countdowns and priorities on every ticket" width="100%">
</picture>

## What it does

<table>
  <tr>
    <td width="40%">
      <h3>An inbox your agents can work in all day</h3>
      Conversation, internal notes, canned replies and SLA timers on one screen. Tickets also arrive by email through Postmark, Mailgun or SES.
    </td>
    <td width="60%">
      <picture>
        <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/escalated-dev/escalated/main/docs/assets/readme/ticket-dark.png">
        <img src="https://raw.githubusercontent.com/escalated-dev/escalated/main/docs/assets/readme/ticket-light.png" alt="A ticket open in the agent workspace with the reply composer">
      </picture>
    </td>
  </tr>
  <tr>
    <td width="60%">
      <picture>
        <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/escalated-dev/escalated/main/docs/assets/readme/dashboard-dark.png">
        <img src="https://raw.githubusercontent.com/escalated-dev/escalated/main/docs/assets/readme/dashboard-light.png" alt="The admin reports page with response times, CSAT and SLA breaches">
      </picture>
    </td>
    <td width="40%">
      <h3>SLAs and escalation rules you can see</h3>
      Response and resolution targets per priority with business hours, rules that escalate or reassign when they slip, and reports on breaches.
    </td>
  </tr>
</table>

## Features

<table>
<tr>
<td width="33%" valign="top">

**Tickets**
- Create, assign, reply, resolve, reopen
- Configurable status transitions
- Split a reply into a new ticket
- Snooze with automatic wake
- Tags, attachments, activity timeline

</td>
<td width="33%" valign="top">

**Agent workspace**
- Queue with filters and saved views
- Internal notes and canned responses
- Departments with auto-assignment
- Real-time updates via Mercure

</td>
<td width="33%" valign="top">

**SLAs and escalation**
- Response and resolution targets per priority
- Business hours
- Automatic breach detection
- Escalation rules and automations

</td>
</tr>
<tr>
<td width="33%" valign="top">

**Customers**
- Self-service portal: open, reply, track
- Verified guest access by emailed code
- Embeddable widget with KB search
- Rate limits on guest endpoints
- Knowledge base, on or off

</td>
<td width="33%" valign="top">

**Email**
- Inbound via Postmark, Mailgun, SES
- Per-event notifications
- Correct threading in mail clients
- Branded templates

</td>
<td width="33%" valign="top">

**Admin and access**
- Departments, SLA policies, tags, reports
- Roles, permissions, two-factor, SSO
- Admin inside your own admin panel
- Outbound webhooks and plugins

</td>
</tr>
</table>

<p align="center"><sub><a href="docs/features.md">Every feature in detail</a></sub></p>

<p align="center">
  <a href="https://symfony.com"><img src="https://img.shields.io/badge/Symfony_6.4_or_7-000000?style=for-the-badge&logo=symfony&logoColor=white" alt="Symfony 6.4 or 7"></a>
  <a href="https://www.php.net"><img src="https://img.shields.io/badge/PHP_8.2+-777BB4?style=for-the-badge&logo=php&logoColor=white" alt="PHP 8.2+"></a>
  <a href="https://www.doctrine-project.org"><img src="https://img.shields.io/badge/Doctrine-FC6A31?style=for-the-badge&logo=doctrine&logoColor=white" alt="Doctrine"></a>
  <a href="https://inertiajs.com"><img src="https://img.shields.io/badge/Inertia-9553E9?style=for-the-badge&logo=inertia&logoColor=white" alt="Inertia"></a>
  <a href="https://vuejs.org"><img src="https://img.shields.io/badge/Vue_3-4FC08D?style=for-the-badge&logo=vuedotjs&logoColor=white" alt="Vue 3"></a>
  <a href="https://github.com/escalated-dev/escalated-symfony/releases/latest"><img src="https://img.shields.io/github/v/release/escalated-dev/escalated-symfony?label=GitHub%20release&color=24292F&style=for-the-badge&logo=github&logoColor=white" alt="Latest escalated-symfony release on GitHub"></a>
  <a href="https://www.npmjs.com/package/@escalated-dev/escalated"><img src="https://img.shields.io/badge/UI_on_npm-CB3837?style=for-the-badge&logo=npm&logoColor=white" alt="Shared Vue UI on npm"></a>
</p>

## Quick start

The shared agent and admin pages require `@escalated-dev/escalated` 0.12.14 or later.

The package is not on Packagist, so add the GitHub repository first (`composer update` follows later 0.3.x tags from it):

```bash
composer config repositories.escalated-symfony vcs https://github.com/escalated-dev/escalated-symfony.git
composer require escalated-dev/escalated-symfony:^0.3.16
composer require rompetomp/inertia-bundle
php bin/console doctrine:migrations:migrate
```

Before migrating, add `config/packages/escalated.yaml` and import the bundle's routes in `config/routes/escalated.yaml`. Needs PHP 8.2+ and Symfony 6.4 or 7.x. The [getting started guide](docs/getting-started.md) has both files, security roles and the scheduled commands. Run `php bin/console escalated:doctor` to check the setup. Once the package is published to Packagist, `composer require escalated-dev/escalated-symfony` works without the repository entry.

### Required: schedule the recurring jobs

SLA checks, escalation rules, automations and snooze wake-ups run only when something runs their commands: `escalated:check-sla-breaches`, `escalated:process-delayed-actions` and `escalated:wake-snoozed-tickets` every minute, `escalated:escalations:run`, `escalated:automations:run` and `escalated:chat:close-idle` every 5 minutes, `escalated:plugins:cron` every minute and `escalated:purge-expired` daily. Add them to cron, or set `escalated.scheduling.auto_register: true` and run `messenger:consume scheduler_escalated` (Symfony Scheduler). The admin settings and reports pages warn while they are not running. Details: [schedule the recurring jobs](docs/getting-started.md#required-schedule-the-recurring-jobs).

A staff-only install can switch off the public widget and guest routes and guard the customer portal: see [staff-only installs](docs/getting-started.md#staff-only-installs).

## Learn more

- [All features](docs/features.md) · [Getting started](docs/getting-started.md) · [Database connection](docs/configuration.md)
- [Architecture and status transitions](docs/architecture.md) · [Ticket subjects, actions and translations](docs/customization.md)
- [Access control](docs/access-control.md) · [Ticket access and routing](docs/ticket-access-and-routing.md)
- [Embedding the widget](docs/embedding-the-widget.md) · [Guest access](docs/guest-access.md)
- [Agent panel](docs/agent-panel.md) · [Embedding the admin](docs/embedding-admin.md) · [AI assistants (MCP)](docs/mcp.md)
- [Plugins](docs/plugins.md) · [Newsletters](docs/newsletters.md) · [AI assist](docs/ai-assist.md)

Escalated is also available for [Laravel](https://github.com/escalated-dev/escalated-laravel), [Rails](https://github.com/escalated-dev/escalated-rails), [Django](https://github.com/escalated-dev/escalated-django), [NestJS](https://github.com/escalated-dev/escalated-nestjs), [AdonisJS](https://github.com/escalated-dev/escalated-adonis), [Phoenix](https://github.com/escalated-dev/escalated-phoenix), [Go](https://github.com/escalated-dev/escalated-go), [.NET](https://github.com/escalated-dev/escalated-dotnet), [Spring](https://github.com/escalated-dev/escalated-spring), [WordPress](https://github.com/escalated-dev/escalated-wordpress) and [Filament](https://github.com/escalated-dev/escalated-filament). The UI lives in [escalated](https://github.com/escalated-dev/escalated).

## License

MIT. Copyright (c) Escalated.dev. See [LICENSE](LICENSE).
