# Getting started

## Requirements

- `@escalated-dev/escalated` 0.12.16 or later for the shared agent and admin pages
- PHP 8.2+
- Symfony 6.4 or 7.x
- Doctrine ORM 2.17+ / 3.x
- Doctrine Migrations Bundle

## Installation

The package is not on Packagist. Add the GitHub repository to your app's
`composer.json` as a VCS repository, then require a tagged release:

```bash
composer config repositories.escalated-symfony vcs https://github.com/escalated-dev/escalated-symfony.git
composer require escalated-dev/escalated-symfony:^0.3.18
```

`composer update` then picks up later 0.3.x releases from the same repository.
Once the package is published to Packagist, the repository entry is no longer
needed and `composer require escalated-dev/escalated-symfony` is enough.

### 1. Register the bundle

If Symfony Flex is installed, the bundle is registered automatically. Otherwise, add it to `config/bundles.php`:

```php
return [
    // ...
    Escalated\Symfony\EscalatedBundle::class => ['all' => true],
];
```

### 2. Configure the bundle

Create `config/packages/escalated.yaml`:

```yaml
escalated:
    user_class: App\Entity\User
    route_prefix: /support
    ui_enabled: true
    table_prefix: escalated_
    tickets:
        allow_customer_close: true
        default_priority: medium
    sla:
        enabled: true
        business_hours_only: false
        business_hours:
            start: '09:00'
            end: '17:00'
            timezone: UTC
            days: [1, 2, 3, 4, 5]
```

### Import the routes

Create `config/routes/escalated.yaml`:

```yaml
escalated:
    resource: '@EscalatedBundle/config/routes.yaml'
```

The bundle cannot register routes from its container extension, so this import
is required. The file hands off to the bundle's `escalated` route loader, which
applies your configuration when the router loads it: the JSON API is always
registered; the customer, agent, admin and widget UI only when `ui_enabled` is
true; the newsletter routes only when `enable_newsletters` is true as well.
Every route is mounted under `route_prefix`.

The widget and the guest portal are public, unauthenticated routes. An install
that does not use them can leave them out entirely:

```yaml
escalated:
    widget:
        enabled: false          # or ESCALATED_WIDGET_ENABLED=false; no {route_prefix}/widget/api/... route
    guest:
        routes_enabled: false   # or ESCALATED_GUEST_ROUTES=false; no {route_prefix}/guest/... route
```

Both default to true, so existing installs keep their routes. While the routes
exist, the `WidgetSettings` service still switches the widget and guest tickets
on or off at runtime (the routes answer 404 while they are off). The env vars
are read when the router is built: clear the cache after changing them.

### Staff-only installs

When only your staff use Escalated, any signed-in user of your app could still
open the customer portal and raise tickets. Add security attributes that every
customer portal and customer knowledge base route (`escalated.customer.*`)
also requires, on top of the signed-in check they already make, and switch
off the public routes:

```yaml
escalated:
    routes:
        customer_guards: [ESCALATED_AGENT]   # any roles or voter attributes; default []
    widget:
        enabled: false
    guest:
        routes_enabled: false
```

A signed-in user who is not granted every attribute gets 403 (a visitor who is
not signed in goes to your firewall's login). Staff routes are unaffected.

### Admin requests

Browser submissions to the standalone and embedded admin must come from the
same origin as the admin page. The bundle checks the browser's
`Sec-Fetch-Site`, `Origin` or `Referer` header. Configure Symfony's trusted
proxies if your proxy terminates HTTPS. If a client omits these headers, a host
with Symfony CSRF protection enabled can send a token for `escalated.admin`
in the `X-CSRF-TOKEN` header. Staff API integrations can use the staff REST
routes and their existing authentication.

### Inbound email (optional)

Replies and new tickets can arrive by email through your mail provider's inbound webhook. Set a shared secret:

```yaml
# config/packages/escalated.yaml
escalated:
    inbound_secret: '%env(ESCALATED_INBOUND_SECRET)%'
```

Then point the provider at:

```
POST {route_prefix}/escalated/webhook/email/inbound?adapter=postmark|mailgun|ses
X-Escalated-Inbound-Secret: <the secret>
```

The adapter can also be sent as an `X-Escalated-Adapter` header.

- With no secret configured, the webhook refuses every request.
- The same secret signs the Reply-To address on outbound mail (`reply+{id}.{hmac8}@domain`). Only that signed address links an inbound email to a ticket; `In-Reply-To` / `References` and a subject reference such as `[ESC-00001]` are not trusted, because they can be guessed.
- A matched email becomes a reply only when its `From` address (case-insensitive) is the ticket's requester: the guest email, or the requester user's email. The reply is posted as that requester. Identity is never taken from `From`, so an email naming an agent's address is not posted as that agent. Staff answer in the app or, with agent replies by email turned on, from their mailbox through a Reply-To signed for them ([agent-email-replies.md](agent-email-replies.md)).
- An emailed reply is handled like a reply in the portal: it raises `reply.created` (workflows, webhooks, plugins and the assignee's in-app notification see it), and a reply to a resolved or closed ticket reopens it, as escalated-laravel does (`inbound_email.reopen_on_reply` changes that; see [agent-email-replies.md](agent-email-replies.md)). The requester user is recorded as who reopened it; a guest reply has no causer.
- Anything else (no match, or a sender who is not the requester) becomes a new ticket, so mail is never dropped and the matched ticket is left untouched. `From` can still be forged for the requester's own address, so also have your provider enforce SPF/DKIM/DMARC.
- To support another provider, implement `Escalated\Symfony\Mail\Inbound\InboundEmailParser`. Autoconfigured services implementing it are registered automatically.

### Ticket notification email (optional)

Escalated can email agents and requesters about ticket activity, as escalated-laravel does. Nothing is sent until it is turned on: both switches default to off, so an existing install sends no new mail after upgrading.

```yaml
# config/packages/escalated.yaml
escalated:
    # The domain your inbound provider receives on, so the signed Reply-To
    # (reply+{id}.{hmac8}@domain) reaches the inbound webhook above.
    mail_domain: 'support.example.com'
    notifications:
        agents_by_email: false      # admin setting notify_agents_by_email wins
        requesters_by_email: false  # admin setting notify_requesters_by_email wins
        from_address: ~             # null: the mailer's default From
```

Admins change both switches on the email settings page (`{route_prefix}/admin/settings/email`, props `notifyAgentsByEmail` / `notifyRequestersByEmail`, fields `notify_agents_by_email` / `notify_requesters_by_email`). A saved setting wins over the configuration.

| Event | Agents switch | Requesters switch |
| --- | --- | --- |
| New ticket | its assignee, when it has one (not when the assignee is the requester) | the requester |
| Public reply | the assignee and the followers, never the author | an agent's or the system's reply, never the requester's own |
| Internal note | nobody | nobody |
| Assigned | the new assignee, unless they assigned it to themselves | |
| Status changed (resolved included) | the followers, not the requester and not who changed it | the requester, unless they changed it |

- The requester is the guest email when the ticket has one, else the requester user, else the ticket's contact. Host users' addresses come from `getEmail()` on `escalated.user_class` (or the requester's own class); a user without a valid address is skipped.
- Every recipient gets their own message, and an address gets one message per event. Each message carries the ticket's threading headers (the new-ticket message is the thread's `Message-ID`; the others point at it with `In-Reply-To` / `References`; a reply also has its own `Message-ID`) and, with `inbound_secret` set, the signed Reply-To. All but replies written by a person are marked `Auto-Submitted: auto-generated`, so out-of-office replies do not answer them.
- Internal notes are never emailed, as in escalated-laravel: a note raises `note.created` for webhooks, plugins and workflows only. Replies during an active live chat are not mailed, and nothing is sent while an import runs.
- Mail is sent on `kernel.terminate` / `console.terminate`, after the change is saved and the response sent, with `symfony/mailer` (`framework.mailer`). A failure is logged and never fails the action that caused it. Without a mailer nothing is sent.
- Ticket links are absolute URLs to the agent or customer ticket page, and for a guest the guest portal page where they prove their email. Set `framework.router.default_uri` so links built from console commands use your domain. Links are left out when those routes are not registered.
- The bodies are the Twig templates `@Escalated/email/ticket_notification.html.twig` and `ticket_notification.txt.twig`; override them in `templates/bundles/EscalatedBundle/email/`. Message bodies are shown as text, so no markup from a reply is rendered.

### Outbound webhooks

Webhook URLs must use `http` or `https` and point to a public address. This is checked when a webhook is saved and again on every delivery. Private, loopback, link-local and reserved addresses are refused, deliveries never follow redirects, and each request connects to the address that passed the check. To deliver to receivers on your own network on purpose:

```yaml
escalated:
    webhooks:
        allow_private_networks: true
```

### Plugins

Admins activate and deactivate plugins in **Admin > Plugins**. Native plugins are services implementing `Escalated\Symfony\Plugin\PluginInterface`; plugins built with `@escalated-dev/plugin-sdk` run in the Node plugin runtime once `escalated.plugins.sdk.enabled` is true. Active plugins get pages, endpoints, webhooks, the canonical events and the plugin `ctx`. See [docs/plugins.md](plugins.md).

### Roles & permissions

Off by default. Set `escalated.access.roles_permissions: true` (or `ESCALATED_ROLES_PERMISSIONS=true`) after running the migrations, `bin/console escalated:permissions:seed` and `bin/console escalated:roles:assign you@example.com admin`; every admin, agent and staff API route then needs its permission from the user's Escalated roles as well as the `ESCALATED_ADMIN` / `ESCALATED_AGENT` gate. While it is off, **Admin > Roles** answers 404 and the gates decide everything. See [docs/access-control.md](access-control.md).

### Two-factor authentication

Off by default. Set `escalated.access.two_factor: true` (or `ESCALATED_TWO_FACTOR=true`) after running the migrations. Staff then enrol in TOTP at `{route_prefix}/admin/settings/two-factor`, and a staff user with an enrolment must pass `{route_prefix}/two-factor/challenge` after each sign-in before any admin or agent page. `escalated.two_factor.required` (or `ESCALATED_TWO_FACTOR_REQUIRED`, or the `two_factor_required` admin setting) makes every staff user enrol. `bin/console escalated:two-factor:reset you@example.com` clears a lost device. See [docs/access-control.md](access-control.md#two-factor-authentication).

### Single sign-on

Off by default. Set `escalated.access.sso: true` (or `ESCALATED_SSO=true`) after running the migrations. Admins then choose SAML, OAuth 2 / OIDC or JWT at `{route_prefix}/admin/settings/sso`, which also lists the endpoints to give the identity provider, and users sign in at `{route_prefix}/sso/login`. Users are matched by email; `escalated.sso.create_users` and `escalated.sso.sync_roles` are off by default. See [docs/access-control.md](access-control.md#single-sign-on).

### Embedding the widget on other sites

Load the widget on another site with `<script src="https://help.example.com/support/widget/api/embed.js" async></script>` after listing that site's origin, either in the `WidgetSettings` service's `$allowedOrigins` argument (for example `'%env(csv:ESCALATED_WIDGET_ALLOWED_ORIGINS)%'`) or in the admin setting `widget_allowed_origins`. An empty list allows no other site. See [docs/embedding-the-widget.md](embedding-the-widget.md).

### Verified guest access

Widget tickets, live chats and status lookups need an eight-digit code emailed to the guest (`POST {route_prefix}/widget/api/verification`), and tickets are read with expiring grants. The same codes and grants serve the mobile guest API under `{route_prefix}/api/v1/mobile/guest`. Configure `symfony/mailer` with a From address, and run the migrations. See [docs/guest-access.md](guest-access.md).

### Guest widget rate limits

The unauthenticated widget endpoints are limited per client IP: 5 guest tickets a minute (new tickets and live chat starts share this counter) and 10 guest replies a minute (ticket replies, chat messages and chat ratings), each with its own counter. Over the limit a request gets `429` with `Retry-After`. A reply is counted before its guest token is checked, so wrong-token guesses count too.

```yaml
escalated:
    guest_rate_limit:
        enabled: true            # false only if you already throttle upstream
        tickets_per_minute: 5
        replies_per_minute: 10
        requests_per_minute: 60  # every mobile guest API route
        cache_pool: cache.app    # any PSR-6 pool service id; use a shared (Redis) pool on multiple servers
```

The client IP is `Request::getClientIp()`. Behind a reverse proxy or load balancer, set `framework.trusted_proxies` and `trusted_headers`, or every guest shares the proxy's address.

### Required: schedule the recurring jobs

SLA breaches, escalation rules, automations, snooze wake-ups and delayed
workflow actions run from console commands, not on a request. **Nothing runs
them unless you schedule them.** Until you do, the admin settings and reports
pages show a warning: `escalated:check-sla-breaches` records a heartbeat on
every run, and the warning appears while it is missing or older than 15
minutes.

| Command | Interval | What it does |
|---|---|---|
| `php bin/console escalated:check-sla-breaches` | every minute | marks overdue tickets, fires `sla.breached` and `sla.warning`, records the heartbeat |
| `php bin/console escalated:process-delayed-actions` | every minute | runs delayed workflow actions that are due |
| `php bin/console escalated:wake-snoozed-tickets` | every minute | reopens tickets whose snooze expired |
| `php bin/console escalated:escalations:run` | every 5 minutes | escalation rules |
| `php bin/console escalated:automations:run` | every 5 minutes | time-based automations |
| `php bin/console escalated:chat:close-idle` | every 5 minutes | closes idle live chats |
| `php bin/console escalated:plugins:cron` | every minute | plugins' cron schedules |
| `php bin/console escalated:purge-expired` | daily | data retention (Admin > Settings > Data retention) |
| `php bin/console escalated:newsletters:dispatch` | every minute | only with `enable_newsletters` |

Either way works:

- **Cron** (or your platform's job runner):

  ```cron
  * * * * *   php bin/console escalated:check-sla-breaches
  * * * * *   php bin/console escalated:process-delayed-actions
  * * * * *   php bin/console escalated:wake-snoozed-tickets
  */5 * * * * php bin/console escalated:escalations:run
  */5 * * * * php bin/console escalated:automations:run
  */5 * * * * php bin/console escalated:chat:close-idle
  * * * * *   php bin/console escalated:plugins:cron
  0 3 * * *   php bin/console escalated:purge-expired
  * * * * *   php bin/console escalated:newsletters:dispatch   # only with enable_newsletters
  ```

- **Symfony Scheduler** (opt-in): with `symfony/scheduler` and `symfony/messenger`
  installed, turn on auto-registration and the bundle registers every command
  above as the `escalated` schedule. Then keep one worker running:

  ```yaml
  escalated:
      scheduling:
          auto_register: true   # default false
  ```

  ```bash
  php bin/console messenger:consume scheduler_escalated
  ```

`php bin/console escalated:doctor` reports whether the jobs are running, along
with the rest of the setup.

### Host user key type (UUID / string users)

Escalated stores references to your app's users (ticket requester, assignee,
reply author, etc.). By default those columns are integers. If your `User`
entity's primary key is a **UUID or other string**, set the
`ESCALATED_USER_KEY_TYPE` environment variable so the Doctrine columns are
declared as `VARCHAR(255)` instead of `INTEGER` (and `getUserIdentifier()`
values are no longer cast to `int`):

```dotenv
# .env — one of: int (default) | bigint | uuid | string
ESCALATED_USER_KEY_TYPE=uuid
```

It is read from the environment (not the bundle config) because the Doctrine
type's SQL declaration is resolved outside the container. Existing integer-keyed
installs need no change — the default (`int`) produces the same schema and reads
ids back as `int`. Set it before the first `migrate`: the bundle's migrations
create the columns with this type. If the tables exist already, generate a
migration for the change with `php bin/console doctrine:migrations:diff`.

### 3. Run migrations

```bash
php bin/console doctrine:migrations:migrate
```

The bundle registers its own migrations, in the `Escalated\Symfony\Migrations` namespace, whenever DoctrineMigrationsBundle is enabled. You do not need a `migrations_paths` entry for them. They are written against Doctrine's schema API and run on MySQL/MariaDB, PostgreSQL and SQLite. Afterwards `php bin/console doctrine:schema:validate` reports the Escalated tables in sync with the entities.

#### Upgrading from 0.2.x or earlier

Earlier releases shipped one migration as `Escalated\Symfony\Migrations\Version20260406000001` and the rest as `DoctrineMigrations\Version…`. Doctrine could discover only one of the two groups, and most of them were MySQL-only SQL. They all now share the bundle namespace. Find your situation below:

- **You ran them as `DoctrineMigrations\Version…`** (by mapping that namespace to the bundle's `migrations/` directory, or by copying the files into your own). Nothing to do. On the next `migrate`, each of those migrations sees its old name in `doctrine_migration_versions`, records the new name without running again, and leaves the old row alone. Doctrine will list the old rows as "previously executed migrations that are not registered". Once the new names show as executed, you can remove the old rows with `php bin/console doctrine:migrations:version 'DoctrineMigrations\Version20260407000001' --delete` (one call per version). If you copied the files into your own migrations directory, delete the copies too.
- **You renamed Doctrine's metadata table** (`doctrine_migrations.storage.table_storage.table_name`). The automatic step reads the default table name. Record the versions you had already run under their new names instead: `php bin/console doctrine:migrations:version 'Escalated\Symfony\Migrations\Version20260407000001' --add`, and so on.
- **You created the tables some other way** (`doctrine:schema:update`, as the Docker demo used to). Record each already-applied bundle version with `doctrine:migrations:version 'Escalated\Symfony\Migrations\Version…' --add` before running `migrate`.
- **You mapped `Escalated\Symfony\Migrations` to `vendor/escalated-dev/escalated-symfony/migrations` yourself.** You can remove that entry; it is now redundant.

#### Upgrading saved views from 0.3.18 or earlier

Do this if your user keys are UUIDs or strings, or if you use SQLite, whatever the key type: SQLite also keeps a login name in an integer column. Installs with integer keys on PostgreSQL, or on MySQL in its default strict mode, need nothing, because the database refused to store those views. The exception is login names that are numbers, such as employee numbers: they fit an integer column, so check for them as below.

Agents' saved views were stored under the login name (`getUserIdentifier()`), and are now stored under the user's primary key. If the two differ in your app, agents no longer see the private views they made until you move them to the new key. Back up the table. Use your own user table, key and login columns in the statements below.

First check that no stored value is the key of one user and the login of another:

```sql
SELECT v.id, v.user_id
FROM escalated_saved_views v
JOIN app_user k ON k.id = v.user_id
JOIN app_user u ON u.email = v.user_id
WHERE u.id <> k.id;
```

The update leaves the views this lists as they are, because the value does not say whose they are. Note them now and, if needed, set their `user_id` by hand afterwards. Then move the others:

```sql
UPDATE escalated_saved_views
SET user_id = (SELECT u.id FROM app_user u WHERE u.email = escalated_saved_views.user_id)
WHERE (SELECT COUNT(*) FROM app_user u WHERE u.email = escalated_saved_views.user_id) = 1
  AND user_id NOT IN (SELECT id FROM app_user);
```

Views that already hold a key are left alone, so the update is safe to run again. So are views that match more than one login, which happens in an integer column with logins such as `0777` and `777`: set those by hand. Everywhere these statements read `id` from `app_user`, they must read the key as Escalated stores it, for example `BIN_TO_UUID(u.id)` for a `BINARY(16)` key on MySQL, or `u.id::text` for a `uuid` key on PostgreSQL. If `user_id` is an integer column on PostgreSQL or MySQL, compare it with the login as text: write `CAST(v.user_id AS text)` on PostgreSQL or `CAST(v.user_id AS CHAR)` on MySQL where a statement compares it with `email`, and the same for `escalated_saved_views.user_id` in the update.

### 4. Set up security

Escalated stores your users by primary key, so the user your firewall signs in must be a **Doctrine entity implementing `Symfony\Component\Security\Core\User\UserInterface`**, and `escalated.user_class` must name that class. If it is not, the first staff action fails with a `HostUserNotConfiguredException` that says what to change.

Add the `ROLE_ESCALATED_ADMIN` role to admin users in your user provider. Agent access is determined by the presence of an `AgentProfile` entity linked to the user.

Check the setup with:

```bash
php bin/console escalated:doctor
```

It reports a `user_class` that is missing, not a Doctrine entity or not a `UserInterface`; no agents; unseeded permissions or no assigned roles while roles & permissions are on; and recurring jobs that are not running. It exits 1 on a problem that breaks staff actions.

```yaml
# config/packages/security.yaml
security:
    role_hierarchy:
        ROLE_ESCALATED_ADMIN: ROLE_USER
```

### 5. (Optional) Install Inertia

For the built-in frontend UI, install an Inertia bundle:

```bash
composer require rompetomp/inertia-bundle
# or
composer require skipthedragon/inertia-bundle
```

Set `ui_enabled: false` if you want to use only the API and services with a custom frontend.

## Embedding the admin in your own admin panel (optional)

Escalated's admin is a standalone panel at `{route_prefix}/admin` by default, and nothing changes unless you configure this. If your app already has an admin panel, you can show Escalated's admin screens inside it instead: under your URL prefix and security, inside your Vue/Inertia layout or Twig template (or an allow-listed iframe), with its menu listed in your own sidebar.

```yaml
# config/packages/escalated.yaml
escalated:
    ui:
        embed:
            enabled: true             # or ESCALATED_EMBED=true
            prefix: admin/support     # the admin moves to /admin/support/...
            guards: [ROLE_ADMIN]      # checked before Escalated's own admin gate, which stays on
            layout: Layouts/AdminLayout
```

Route names do not change, and Escalated's admin gate, two-factor and route permissions stay in place. See [docs/embedding-admin.md](embedding-admin.md) for the Vue + Inertia, Twig and iframe setups.

## Testing

```bash
vendor/bin/phpunit
```
