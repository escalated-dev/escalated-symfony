# Changelog

## [Unreleased]

### Fixed

- Tickets can be assigned, and API tokens given, to staff with a ULID key when `ESCALATED_USER_KEY_TYPE` is `uuid`. The staff check refused them. A key that the host's own key column cannot hold, such as a ULID in a native UUID column on PostgreSQL, counts as no such user.
- Automations, escalation rules and workflows assign tickets to staff only, as the ticket pages do. An action that names someone else changes nothing: the workflow log shows it as failed, and automations and escalation rules log a warning.
- The widget's ticket and reply endpoints and the rating endpoint answer 422 when a field is not text or a number, or the subject or name is too long. They answered 500, or stored a rating of 1.
- A new install with `ESCALATED_USER_KEY_TYPE` set to `uuid`, `string` or `bigint` gets user columns of that type, and `doctrine:schema:validate` passes. Most were created as integers. Existing installs: run `doctrine:migrations:diff` if `schema:validate` reports a difference.
- Saved views made through `/agent/views` and the activity of a ticket split are stored under the agent's user key instead of the login name, which PostgreSQL refuses. Light agents get the light agent pages. Installs with UUID or string user keys, or on SQLite: move existing saved views to the new key as [docs/getting-started.md](docs/getting-started.md#upgrading-saved-views-from-0318-or-earlier) describes.
- Linking and splitting tickets, side conversations and attaching a subject read a JSON body, which the shared pages send. Before, only form fields worked. Numbers are read as text, as in a form, and a list is refused with 400. Splitting answers 422 when `reply_id` is not a whole number.
- The workflow log marks a run as failed, with the error, when one of its actions failed. Before, the run showed as a success.
- The workflow log shows what became of an action that waited for a delay, under the event that started it, and marks the run as failed with the error if it failed. Before, it showed only the delay.
- Splitting a ticket with a long subject shortens the subject of the new ticket to fit, and answers 422 when the subject given is longer than 255 characters. PostgreSQL and MySQL refused both with an error.
- Creating or changing a ticket through the API answers 422 when the subject is missing or a field has the wrong type. It answered 500.
- A saved view with a filter value the ticket list cannot apply, such as a department that is not an id, is refused with 422. One that is already stored no longer makes the agent's ticket list fail on PostgreSQL: the value is ignored.
- `/agent/views/{id}/tickets` lists the tickets the agent inbox counts for the view. It ignored filters such as `open`, `unassigned` and `following`, and listed snoozed tickets.
- Saving or reordering agent views and sending a chat message answer 422 when a field has the wrong type or the body of a view is not a JSON object. They answered 500, or saved a view with default values.
- The customer, guest and admin ticket forms no longer offer a file field, because the bundle does not store files from them. Before, the files were dropped without a message. This needs the `@escalated-dev/escalated` release after 0.12.16; older ones ignore the setting.

## [0.3.18] - 2026-12-30

### Security

- API tokens can only be given to staff. With roles and permissions on, a token is refused when its owner has permissions the admin creating it does not have. The same check applies when abilities are added to an existing token.
- Only draft and scheduled newsletters can be changed. Changing a scheduled one needs the permission to send.
- SAML sign-in finishes in the browser that started it. The identity provider's answer is handed to the new page `{route_prefix}/sso/complete`, which signs the user in. The signed assertion must name the sign-in request it answers, unless the whole response is signed.
- `escalated:purge-expired` also deletes the attachment files of what it removes. A file another attachment still uses stays, and so does the attachment of a reply that was merged into another ticket.
- HTML from inbound email is reduced to ordinary formatting before it is stored: known elements, attributes, styles and link types only.
- Newsletter click links are signed and lead only to the address that was mailed. Links in newsletters already sent keep working while the newsletter contains that address and its template has not changed since. Previews and "view in browser" link directly.
- Tickets and chats can only be assigned to staff, also with ticket visibility set to `all`.
- With roles and permissions on, a macro is refused, and changes nothing, when the user lacks the permission for one of its actions. A macro that assigns the ticket to someone who cannot have it is refused too.
- Changing a ticket to a custom status in the solved category needs `ticket.close`, as resolving it does: on one ticket, in bulk, through the staff API and in macros. The staff API checks the status whatever the request's `Content-Type`.
- A personal macro can be applied only by the agent it belongs to.
- Customers and guests can only open tickets in active departments.
- The sender of a Mailgun or SES message is the one address in its From header. A From header with several addresses, or one that differs from what SES received, names no sender. Mailgun's envelope sender is used only when there is no From header.
- Text in CSV report exports that a spreadsheet would read as a formula starts with an apostrophe.

### Fixed

- Newsletters, lists, templates, deliveries and a contact's opt-out can be saved on Doctrine DBAL 4. Their dates are `DateTimeImmutable` when read.
- Newsletters are sent on Doctrine DBAL 4. The dispatch command failed as soon as there was a delivery to send.
- Sending newsletters, setting the default email channel, listing skills and reading the audit log work with a `table_prefix` other than `escalated_`.
- A newsletter mail that fails in the run that started the newsletter is tried again after 1 minute, not 10.
- Overlapping runs of the dispatch command mail each delivery once, and a paused newsletter sends nothing.
- A scheduled newsletter is started only while it is still scheduled and due, and by one run of the dispatch command when two overlap.
- A newsletter that cannot be planned no longer stops `escalated:newsletters:dispatch`: the others are sent, and the command exits with an error.
- Merging a ticket moves the attachments of its replies too. The chat widget does not list the attachments of internal notes.
- A waiting chat accepted by two agents at the same moment goes to one of them. The other gets HTTP 409.
- A ticket link can be removed only through one of the tickets it connects.

### Upgrading

- If you use SAML and your firewall or access rules list the SSO paths one by one, make `GET {route_prefix}/sso/complete` public as well, under the same firewall as the other SSO routes.
- If your identity provider leaves `InResponseTo` out of the assertion, have it sign the whole response.
- A custom attachment storage must implement `RemovableAttachmentStorageInterface` for the purge to delete its files. Otherwise the files stay and the command says how many.
- `LocalFileAttachmentStorage` with an absolute root that has `..` in it now stores the resolved path. Files stored under such a path before are left by the purge, which says how many. With a relative root the purge looks for the files in the working directory, the project directory and its `public` directory.
- Run the Doctrine migrations: `Version20261230000001` adds an index on `path` to `escalated_attachments`, which the purge uses.
- API tokens that already belong to someone who is not staff are not removed. Review them under Admin > API tokens.
- Automations, workflows and escalation rules still assign to the user they name, so check that it is a member of staff.

## [0.3.17] - 2026-12-29

### Security

- The chat widget keeps only known-safe HTML elements and attributes in replies and knowledge base articles. The bundle is built from `@escalated-dev/escalated` 0.12.16.
- Turning two-factor off needs an authenticator or recovery code. The attempts count towards the same limit as the challenge, 5 per minute per user, also for simultaneous requests and when the host rolls its own transaction back. An unfinished setup is still removed without a code.
- Two-factor throttling and other 429 or 503 answers keep their `Retry-After` header on Inertia requests.
- An authenticator or recovery code can be used only once, also by two sign-ins at the same moment.
- Confirming a two-factor setup that was removed or replaced at the same moment no longer reports that two-factor is on. A user has one enrolment at most: a second setup started at the same moment, or while the earlier one is confirmed, is refused and shows no secret.

### Fixed

- Read the SES S3 settings (`ESCALATED_SES_S3_*`, `AWS_*`) from `.env` as well as the process environment. Log a warning when SES stores a message in S3 but no bucket is configured, or the notification names a different bucket.
- Read inline SES mail sent with UTF-8 encoding, or with no encoding as in the SES sample notification, as raw MIME. Only base64 content is decoded, so these messages no longer arrive without a body.
- Keep stored SES mail with more than 100 attachments or over 40 MiB of attachments. Extra attachments are dropped and logged instead of failing the webhook with HTTP 500.
- Staff API `POST /tickets/{reference}/macro` now answers `Macro "<name>" applied.` as staff API contract v1 says. An unknown macro, or one that is neither shared nor yours, is 404 instead of 422. A missing or non-integer `macro_id` is still 422.

### Documentation

- The quick start and getting started guide add the GitHub repository as a Composer VCS repository before `composer require`, because the package is not on Packagist.

### Upgrading

- Run the Doctrine migrations before deploying: `Version20261228000001` adds the table `escalated_two_factor_attempts`, which counts the attempts to enter a two-factor code, and makes `user_id` unique in `escalated_two_factors`. Of several rows of a user the confirmed one stays (the one with the lowest ID), else the newest unfinished setup; the others are deleted, and rolling back does not restore them. With text user keys it stops, before changing anything, when two keys differ only in a way the collation ignores, such as `AgentA` and `agenta`, which MySQL's default collation does: give `user_id` a binary collation first (`utf8mb4_bin` on MySQL). Migrate while no one is setting up two-factor: a setup confirmed at that moment can be deleted with the other rows. Until the new code is deployed, starting an unfinished setup again fails. Update all servers together: an old one still turns two-factor off without a code.
- If your application runs whole requests in a database transaction, a two-factor code now needs a second database connection for a moment. SQLite cannot count while that transaction is open, so codes are refused there; leave the two-factor routes out of the transaction.
- For code that uses the bundle's classes directly: the service `escalated.two_factor.limiter` and the `$limiter` argument of `TwoFactorChallengeController` are gone. `TwoFactorService::confirm()` returns whether the setup was confirmed. `begin()` throws a `\DomainException` when the user has a confirmed enrolment or another request changed the setup, and replaces an unfinished setup: an enrolment read before that no longer matches. `begin()`, `confirm()`, `verifyAndConsume()` and `useRecoveryCode()` no longer save other pending changes, and `begin()` no longer triggers Doctrine's entity events.
- Update the published `@escalated-dev/escalated` UI assets together with this version. Older ones do not send the code that turning two-factor off now needs.

## [0.3.16] - 2026-12-19

### Added

- Read inbound SES messages from a configured S3 bucket. Failed reads return HTTP 500 so SNS can retry. See [setup](https://github.com/escalated-dev/escalated-symfony/blob/v0.3.16/docs/agent-email-replies.md#ses-mail-stored-in-s3).

### Fixed

- Keep chat openings and replies out of ticket email while a chat is active. Requesters receive follow-up replies after it ends.

### Upgrading

- This patch adds no database migrations.
- Use `@escalated-dev/escalated` 0.12.14 or later for shared pages.
- The relay must verify SNS signatures before forwarding the inbound secret. Staff mentions and ticket email follow ticket visibility, and internal notes stay out of notification mail. MCP requests require a current staff owner, and MCP credentials cannot download attachments. Revoke bearer credentials when deactivating a host account.
- `notify_agents_by_email` and `notify_requesters_by_email` control delivery. The Symfony workflow engine does not implement Laravel's `send_notification` mail action.
- S3 retrieval stays off unless you configure a bucket. Allow the reader to access only the mail prefix.
- AI assist (`ai_enabled`), the MCP server (`mcp_enabled`) and agent replies by email (`agent_replies_enabled`) remain off by default. Each has its own admin setting.

## [0.3.15] - 2026-12-14

### Added

- Connect a browser extension through agent consent, a single-use PKCE code and a revocable token.
- Check staff API requests, mail retries, MCP and admin pages against the shared compatibility suite in CI.

### Fixed

- Keep the opening message visible in MCP ticket conversations with more than 100 replies and notes.
- Reserve staff reply addresses even when email replies are disabled. A rejected reply cannot open a new customer ticket.
- Apply host staff permissions to REST and MCP actions when built-in roles are off.
- Prevent duplicate tickets and replies when an inbound provider retries the same delivery.
- Limit AI provider responses to 8 MiB.
- Stop following redirects on inbound attachment downloads. Verify the origin or host session token on admin submissions.

### Upgrading

- Run Doctrine migrations `Version20261214000001` and `Version20261214000002`.
- Use `@escalated-dev/escalated` 0.12.14 or later for the shared admin and agent pages.
- For IMAP, install `ext-imap` on the worker and schedule the inbound `ImapPoller`.
- AI assist (`ai_enabled`), the MCP server (`mcp_enabled`) and agent replies by email (`agent_replies_enabled`) remain off by default. Enable each separately in admin settings.
- The relay must verify SNS signatures before forwarding the inbound secret. Staff mentions and ticket email follow ticket visibility, and internal notes stay out of notification mail. MCP requests require a current staff owner, and MCP credentials cannot download attachments. Revoke bearer credentials when deactivating a host account.
- `notify_agents_by_email` and `notify_requesters_by_email` control delivery. The Symfony workflow engine does not implement Laravel's `send_notification` mail action.

## [0.3.14] - 2026-12-12

AI assist (`ai_enabled`), the MCP server (`mcp_enabled`) and agent replies by email (`agent_replies_enabled`) are off by default. Enable each separately in the admin settings.

The shared agent and admin pages require `@escalated-dev/escalated` 0.12.14 or later. Run Doctrine migrations `Version20261210000001` and `Version20261211000001`.

The relay must verify SNS signatures before forwarding the inbound secret. Staff mentions and ticket email follow ticket visibility, and internal notes stay out of notification mail. MCP requests require a current staff owner, and MCP credentials cannot download attachments. Revoke bearer credentials when deactivating a host account.

The two ticket-mail switches below control delivery. The Symfony workflow engine does not implement Laravel's `send_notification` mail action.

### Upgrading
- Run the migrations: `Version20261210000001` adds `{table_prefix}ai_connections` and `{table_prefix}ai_requests`. Nothing reads them while AI assist is off, which is the default.
- Run the migrations: `Version20261211000001` adds a nullable `kind` column to `{table_prefix}api_tokens`. Existing tokens keep a null kind and work as before.
- Ticket notification email needs no change and no migration: it is off until an admin turns it on (email settings page) or the host sets `escalated.notifications.agents_by_email` / `requesters_by_email`. Before turning it on, set `escalated.mail_domain` to your inbound domain and check that `framework.mailer` is configured.
- Agent replies by email are off by default, and with the defaults every notification keeps the Reply-To and body it had, and emailed replies are handled as before. To use them, see docs/agent-email-replies.md.

### Added
- AI assist for agents (docs/ai-assist.md): Suggest reply, Summarize and Rewrite on the agent ticket page, using an OpenAI-compatible or Anthropic connection an admin adds under Admin > Settings > AI assist (`Escalated/Admin/Settings/AiAssist`). Off by default (`escalated.ai.enabled`, `ESCALATED_AI_ENABLED`); while off the routes answer 404 and nothing is sent anywhere. API keys are sealed at rest and never sent to the browser. The agent ticket page gets an `ai` prop (null while off). Provider calls use curl with timeouts and no redirects; no new Composer dependency.
- MCP server: agents can connect an AI assistant (Claude Code, Claude Desktop, Cursor, VS Code and other MCP clients) to work tickets as themselves, at `{route_prefix}/api/v1/mcp` (`escalated.api.mcp`; Streamable HTTP, stateless JSON-RPC 2.0, protocol revisions 2025-06-18 and 2025-03-26). Tools: `list_tickets`, `get_ticket`, `search_knowledge_base`, `list_canned_responses`, `add_internal_note`, `update_ticket` and, only when an admin allows it, `reply_to_customer`. Tools respect ticket visibility, department scoping, the ticket voters and roles & permissions, and write through the same services as the agent UI; replies and notes made this way carry `metadata.source = "mcp"`. Off by default: until an admin turns it on (Admin > Settings > MCP server, `Escalated/Admin/Settings/Mcp`; config fallback `escalated.mcp.*`, `ESCALATED_MCP_ENABLED`), the endpoint and the new agent routes answer 404. The endpoint needs a bearer token, refuses browser origins other than the app's own and `mcp.allowed_origins`, and allows `mcp.requests_per_minute` (default 60) requests a minute per token. See docs/mcp.md.
- "Connect an AI assistant" agent page (`Escalated/Agent/ConnectAiAssistant`, `GET {route_prefix}/agent/ai-assistants`, `escalated.agent.mcp.*`): creates a token (kind `mcp`, ability `agent`, named `MCP: <name>`) shown once, lists the agent's connections with last-used times and revokes them. Its URL is shared to agents as `escalated.mcp_connect_url` while MCP is on. `Escalated/Admin/Settings` gets a `setting_pages` prop linking to the MCP settings.
- `TicketService::addReply()` takes optional reply metadata, set before the reply is saved and its events fire. `ApiTokenService::createToken()` takes an optional token kind.
- **Ticket notification email**, as escalated-laravel sends it (docs/getting-started.md, "Ticket notification email"). With `notify_agents_by_email` on: a new ticket's assignee, the assignee and followers of a public reply, a newly assigned agent, and followers when the status changes. With `notify_requesters_by_email` on: the requester (guest email or requester user) about their new ticket, agents' public replies and status changes, resolved included. Each recipient gets their own message with the ticket's threading headers and signed Reply-To; staff are mailed only about tickets they can see (department visibility and account scoping apply, as for mentions); nobody is mailed about their own action; internal notes are never emailed to anyone (as in escalated-laravel, they only reach webhooks, plugins and workflows). The bundle sent no ticket mail before.
- `escalated.mail_domain` (default `escalated.localhost`) for the `Message-ID` and signed Reply-To domain, and `escalated.notifications` (`agents_by_email`, `requesters_by_email`, `from_address`).
- `Escalated/Admin/Settings/EmailSettings` gets the props `notifyAgentsByEmail` and `notifyRequestersByEmail`, saved from `notify_agents_by_email` / `notify_requesters_by_email` when the form sends them. The shared frontend page does not show them yet.
- `ThreadingHeadersService::applyAnchor()` / `applyThread()`, which take the recipient (`TicketMailRecipient`), and `buildSignedReplyTo()` accepts one.
- **Agent replies by email**, as escalated-laravel (docs/agent-email-replies.md). With `inbound_email.agent_replies.enabled` (or the `agent_replies_enabled` setting) on, a staff member's notifications carry a Reply-To bound to them, `reply+{ticketId}.a{userId}.{mac16}@{mail_domain}`, and their emailed answer posts on the ticket as them through `TicketService::addReply()`, so the customer is emailed as for an app reply. It is accepted only when the signed address verifies, `From` is their stored email, they are staff who can see the ticket, the domain is allowed and sender authentication passes (SES verdicts, or an `Authentication-Results` header from a listed `trusted_authserv_ids` server; fails closed otherwise). A rejected reply never opens a ticket; the webhook answers `status: rejected` with a `reason`, and the staff member is emailed at their stored address (at most 3 an hour). A first line of `#note` saves an internal note. Quoted history is cut from staff replies (`Mail\QuotedReply`), and an automatic answer to a staff address is ignored.
- `inbound_email.reopen_on_reply.requester` (default `always`, as before) and `.agent` (default `never`): `always`, `resolved_only` or `never`. `inbound_email.strip_quoted_requester_replies` (default false) cuts quoted history from requesters' emailed replies.
- `Escalated/Admin/Settings` lists the eight reply-by-email settings in `supported_settings` and `settings` while `inbound_secret` is set (saved values win over the configuration), and sends an `agent_replies_notice` prop when it is not, as escalated-laravel does for the shared page.
- `InboundMessage::$authentication`, filled by the Postmark, Mailgun and SES parsers; the Mailgun parser also keeps `To`, `Delivered-To`, `X-Original-To` and the auto-reply headers from `message-headers`.

### Changed
- **An inbound email reply now behaves like a reply in the portal**, as in escalated-laravel. `TicketService::addInboundEmailReply()` dispatches `reply.created` (context `reply_id`, `author_id`), so workflows with that trigger, webhooks, plugins and the assignee's and followers' in-app reply notifications now fire for emailed replies. A requester's emailed reply to a resolved or closed ticket reopens it (`ticket.status_changed` and `ticket.reopened`, caused by the requester user, or no one for a guest); a transition the ticket refuses is logged and the reply is kept. Nothing else about inbound mail changes.
- API tokens of kind `mcp` are refused (403) on every JSON API route but the MCP endpoint. No existing token has that kind.

## [0.3.13] - 2026-11-25

### Upgrading
- No change is needed: every new option defaults to today's behaviour. The admin settings and reports pages now warn while the recurring jobs are not running (see below); schedule them, or set `escalated.scheduling.auto_register: true`, to clear it.

### Added
- `widget.enabled` (`ESCALATED_WIDGET_ENABLED`) and `guest.routes_enabled` (`ESCALATED_GUEST_ROUTES`), both default true: set false and no widget (`{route_prefix}/widget/api/...`) or guest portal (`{route_prefix}/guest/...`) route is registered, and the widget CORS listener answers no preflights. The `WidgetSettings` runtime switches still apply while the routes exist.
- `routes.customer_guards` (default `[]`): security attributes every `escalated.customer.*` route (customer portal and customer knowledge base) also requires, as escalated-laravel's `escalated.routes.customer_middleware`. With the two switches above it makes an install staff-only (docs/getting-started.md, "Staff-only installs").
- `escalated:check-sla-breaches` records a heartbeat (`scheduler_heartbeat_at` in the settings table). `Escalated/Admin/Settings`, `Escalated/Admin/Reports` and `Escalated/Admin/Reports/Dashboard` get a `scheduler` prop (`{ healthy, last_run_at, message, commands: [{ command, interval }] }`), unhealthy while the heartbeat is missing or older than 15 minutes; null when the settings table is not migrated.
- `scheduling.auto_register` (default false): registers the recurring commands as the `escalated` Symfony Scheduler schedule (`messenger:consume scheduler_escalated`). Needs `symfony/scheduler` and `symfony/messenger`; turning it on without them fails the container build with a message saying so.
- `escalated:doctor`: checks `escalated.user_class` (exists, implements `UserInterface`, mapped by Doctrine), agents, seeded permissions and assigned roles while roles & permissions are on, and the recurring jobs. Exits 1 on a problem that breaks staff actions.
- A "Required: schedule the recurring jobs" section in the README and docs/getting-started.md, listing each command and interval.

### Fixed
- The JSON API ticket detail now includes `subjects` (and its other detail-only keys: `chat_messages`, `related_tickets`, `created_at_human` on activities). `TicketNormalizer` read only the first character of the `'ticket:detail'` group the API passes, so it never serialised a detail. The agent and admin ticket pages already sent `ticket.subjects`.
- A staff action by a signed-in user Escalated cannot key (not a Doctrine entity) stored the user's identifier as the reply author or snoozer, or failed in the database; it now raises `HostUserNotConfiguredException`, which names what the host user must be. A `user_class` that is not a Doctrine user entity raises the same on the admin users screen instead of a Doctrine mapping error.

## [0.3.12] - 2026-11-07

### Upgrading
- No host changes: the bundle's code and `composer.json` are unchanged.

### Changed
- Dependabot no longer runs for the Docker demo host app's Composer file, which it cannot resolve outside the Docker image (#157).

## [0.3.11] - 2026-11-05

### Upgrading
- **`escalated:check-sla-breaches` now also fires `sla.warning`**, as escalated-laravel's `escalated:check-sla`: on every run, for each open ticket whose first-response or resolution deadline is due within 30 minutes and not yet missed (context `warning_type`/`type` and `minutes_remaining`). Webhooks, workflows and plugins receive it, the workflow and webhook forms now offer it, and the assignee gets the `sla_warning` notification. Like Laravel, a deadline is warned about on each run until it is met or missed.
- **Live chat goes only to agents who are online.** Chat routing and the widget's chat availability now read the agent's own status (the agent profile's `chat_status`, set through `escalated.agent.status` or the admin chat status route), as escalated-laravel does: only `online` agents in a routing rule get new chats; `away` and `offline` agents, and agents with no profile, are skipped. Agents must set themselves Online to receive chats.
- **Run the migration `Version20261105000001`** (the agent panel's data, ADR 2026-11-05-agent-panel-data): it adds `tickets.last_customer_activity_at`, `agent_profiles.chat_status` (default `offline`) and the `ticket_reads`, `customer_presence` and `notifications` tables, on SQLite, MySQL/MariaDB and PostgreSQL. Existing tickets get no customer activity, so none turn unread on upgrade.
- **Agents get in-app notifications** (`escalated.agent_notifications`, on by default). As escalated-laravel now does, an agent is never notified of their own action: **assigning a ticket to yourself sends no notification**, and **the in-app reply notification is only for customer-side replies** (not agents' replies, internal notes or workflow replies). This bundle sent no assignment or reply emails before, so no email changes. Set `escalated.agent_notifications: false` to switch the feed off.
- **`inbox` gains `unread`** and the agent ticket rows gain `is_unread`, `requester_online` and `requester_last_seen_at`; the 0.3.10 "Not sent" note no longer applies. Older frontends ignore them.
- **`escalated.agent_inbox.cache_seconds` now takes effect.** The bundle never copied it into the container, so the inbox was always cached for 10 seconds whatever it was set to.
- **Optional: embed the admin in your own admin panel (off by default; no change unless configured).** With no `escalated.ui.embed` configuration (and no `ESCALATED_EMBED` env var) every route, page, shared prop, header and gate is unchanged; a test compares the whole route table with a snapshot taken before this change. See docs/embedding-admin.md.

### Added
- **@mention notifications**, as escalated-laravel: an agent mentioned in an agent's reply or internal note (`@{Full Name}`, what the composer's picker inserts, or `@name`; matched to agents by name or email, ignoring case) gets a `mention` notification in the feed ("X mentioned you on ESC-..."), and a row in the host's `escalated_mentions` table when it has one. Nobody is notified of their own mention; a customer's reply mentions nobody. The composer's mention picker searches agents at `GET /admin/agents/search?q=` (`escalated.admin.agents.search`, admin gate, `ticket.view`): up to 10 `{ id, name, email }`. `MentionService::searchAgents()` now lists agents through the user directory instead of querying a `users` table.
- **The agent panel's data** (ADR 2026-11-05-agent-panel-data; docs/agent-panel.md):
  - agent status: `PUT`/`POST /agent/status` (`escalated.agent.status`), shared `escalated.agent_status` and `escalated.agent_statuses`. The status is stored on the agent profile, and chat routing reads it (only `online` agents get new chats);
  - knowledge-base search for agents: `GET /agent/kb/search` (`escalated.agent.kb.search`, `kb.view`), published articles, title matches first, `%`/`_` taken literally. The customer KB and API searches now escape `%`/`_` too and match case-insensitively on every database;
  - unread tickets: `ticket_reads`, `escalated.agent.tickets.read` / `.unread`, bulk `mark_read` / `mark_unread`, `is_unread` on list rows and the ticket page (one query per page), `inbox.unread` `{ mine, unassigned, all }`;
  - customer presence: the customer portal and the widget record when the customer was last seen (throttled to 30 s); agent pages only show `requester_online` (within `escalated.presence.online_window_seconds`, default 120) and `requester_last_seen_at`;
  - notifications: `escalated.agent.notifications.index` / `.read` / `.read-all`, shared `escalated.notifications.unread_count`, types `ticket_assigned`, `ticket_reply`, `sla_breached`, `sla_warning`, `chat_transferred`; notifications about tickets the agent can no longer see are redacted; with broadcasting on, `notification.created` on `escalated.agents.{id}`.
- Replies written by a workflow carry `metadata.workflow_id`, so they never count as customer activity.
- **Embedding the admin in your own admin panel** (optional; ADR 2026-11-05-embeddable-admin). The `escalated.ui.embed` bundle configuration (`enabled`, `mode`, `prefix`, `guards`, `replace_admin_gate`, `layout`, `root_view`, `frame_ancestors`; env vars `ESCALATED_EMBED`, `ESCALATED_EMBED_MODE`, `ESCALATED_EMBED_PREFIX`, `ESCALATED_EMBED_FRAME_ANCESTORS`), or `EmbedConfig::embedAdmin()` for PHP config files:
  - the admin routes under `{route_prefix}/admin` (admin screens and settings, plugin admin and plugin pages, API tokens, import) move under the host's prefix with the same route names and controllers; the old URLs answer 404. `guards` (security attributes) run first, then Escalated's feature switches, two-factor, route permissions and admin gate; `replace_admin_gate` (needs `guards`) drops only the admin gate, only there. The agent panel, customer, guest, KB, widget, API, plugin endpoints, SSO, the two-factor enrolment page and challenge, and the newsletter admin do not move;
  - the shared `escalated` data gains `embed` (`enabled`, `mode`, `layout`, `route`, `base_url`, `allowed_origins`) and `navigation` (the admin menu, filtered by the admin gate, feature switches and route permissions, with plugin admin items); `AdminNavigation::adminNavigation()` and the Twig functions `escalated_admin_navigation()` / `escalated_embed()` give the same to host templates. While embedding is on, `InertiaUiRenderer` shares it with the Inertia service as `escalated`;
  - `root_view` renders embedded admin pages in the host's Twig template;
  - iframe mode sends `Content-Security-Policy: frame-ancestors 'self' <origins>` and drops `X-Frame-Options` on embedded responses only, after every other response listener.

### Not sent
- Notification titles are English (the bundle wires no translator for its pages).

## [0.3.10] - 2026-11-04

### Upgrading
- **The agent ticket pages send the agent panel's optional `inbox` and `queue` props** (shared frontend `docs/agent-panel.md`). Each page view runs a few extra count queries (3 counts, 5 built-in views, 4 stats and one per saved view, up to 50 views), cached in `cache.app` per agent and queue for `escalated.agent_inbox.cache_seconds` (default 10; 0 turns the cache off), so counts can lag a change by that long. Older frontends ignore the props.
- **The agent ticket list (`Agent/TicketIndex`) now leaves snoozed tickets out**, as escalated-laravel's list does, so a list and the counts that label it agree. `snoozed=1` lists only snoozed tickets and `include_snoozed=1` lists both.
- **A list row's `latest_reply` is now the latest public reply, and carries its `body`.** It used to be the latest reply of any kind, so a list could show an internal note's author and time (and `last_reply_at` / `last_reply_author` with it). Internal notes are never used.

### Added
- **`inbox` on `Escalated/Agent/TicketIndex` and `Escalated/Agent/TicketShow`**: `{ counts: { mine, unassigned, all }, views: [{ id, name, count, filters }], stats: { open, urgent, sla_at_risk, resolved_today } }`. Every number is a count through the ticket list's own filters and the ticket visibility scope (department visibility, account scoping), so it is what the agent sees by opening that list.
  - `counts` and view counts are of unresolved (not resolved or closed), unsnoozed tickets, unless a view's filters name a status.
  - `views` are the built-in views `urgent` (`priority=urgent&open=1`), `sla_at_risk` (`sla_at_risk=1`), `waiting_on_me` (assigned to the agent, `status=waiting_on_agent`), `waiting_on_customer` (assigned to the agent, `status=waiting_on_customer`) and `recently_updated` (`open=1&updated_within_hours=24&sort_by=updated_at`), then the agent's own and shared saved views, by position.
  - `stats` are for the current queue: the queue's filters plus `status=open`; `priority=urgent` (unresolved); `sla_at_risk=1`; `status=resolved&resolved_today=1`.
- **`queue` on both pages:** `{ key, title }`, with `key` `mine` (`assigned_to=<agent>`, or `assigned=me` / `assigned_to=me`), `unassigned` (`unassigned=1`), `all`, or `view:<id>` for a view picked with `view=<id>` or by sending exactly its filters. An unknown view id, or another agent's private view, selects nothing. The ticket page gets the queue last opened in the list (kept in the session), or `all`.
- New ticket list filters: `sla_at_risk=1` (unresolved, with an SLA breached or a first response still unsent or resolution due within 60 minutes), `resolved_today=1` (resolved since the start of today), `open=1` (not resolved or closed), `updated_within_hours=<1..8760>`, `assigned=me` and `view=<id>`. On the agent list, a malformed value sends a page visit (Inertia or browser) back to the referring page (else the list) with the field errors flashed as `errors`, which the agent ticket pages read back into their `errors` prop, as escalated-laravel's `$request->validate()` does; a JSON client (`Accept: application/json`, no `X-Inertia`) gets a 422 with `message` and `errors`. A raw 422 is what the Inertia client shows as an error modal.
- The queue and built-in view names are English; the bundle wires no translator for its pages yet.
- **`agents` on `Escalated/Agent/TicketShow`:** `[{ id, name }]`, the agents and admins the ticket can be assigned to (users with an agent profile, as the admin pages' `agents` list, filtered through department visibility and account scoping), so the agent panel can reassign a ticket and not only take it. Older frontends ignore the prop.
- **`requester_tickets` on the agent ticket page's `ticket`:** the requester's five most recent other tickets (`id`, `reference`, `subject`, `status`, `created_at`, `updated_at`), newest first, matched as `requester_ticket_count` is (the requester, or a guest's email) and through the ticket visibility scope. The agent panel's customer panel lists them as previous conversations. `related_tickets` is unchanged.
- The agent snooze routes (`escalated.agent.tickets.snooze` / `unsnooze`) the shared snooze button posts to were already in place and mapped to `ticket.edit`; they are now covered by tests for future dates only, status restore, customer 403 and department 404.

### Not sent
- `is_unread` and `requester_online`: Escalated tracks no per-agent read state or customer presence, so the list rows carry neither. Live chat tickets are still marked through `is_live_chat`.

### Changed
- The bundled widget is now `@escalated-dev/escalated` 0.12.8. The widget's source did not change in 0.12.8; the bundle is rebuilt with Vue 3.5.44, so it behaves as before.

## [0.3.9] - 2026-10-30

### Upgrading
- **An Inertia visit to an Escalated route that ends in 403, 404, 419, 429,
  500 or 503 now gets the shared `Escalated/Error` page** (props `status` and
  a generic `message`, as Rails and Laravel send them) instead of Symfony's
  HTML error page or a controller's JSON error, which the Inertia client
  could only show in a modal. Both thrown errors (after the security
  listener; a host `kernel.exception` listener with a priority above -64
  still answers first) and returned error responses are covered. Full page
  loads, JSON requests (no `X-Inertia`), the API, widget and inbound email
  routes, responses that are already Inertia pages and the host's own routes
  are untouched. An exception's or controller's own text never reaches the
  page. While `kernel.debug` is on, a 500 is left to Symfony's exception
  page. Does nothing while `ui_enabled` is false. No configuration change.

## [0.3.8] - 2026-10-30

### Upgrading
- **Single sign-on is an install-level switch, off by default, and signs
  users in when on** (`escalated.access.sso`, or `ESCALATED_SSO` when the key
  is unset; ADR 2026-10-29-configurable-access-features). This bundle had no
  SSO screen or route before; off, the new ones answer 404.
  - Run the migrations (`Version20261101000001`): it adds
    `escalated_sso_message_ids` (with your `table_prefix`), the single-use
    request IDs, assertion IDs and JWT `jti`s.
  - New dependencies: `onelogin/php-saml`, `league/oauth2-client` and
    `firebase/php-jwt`.
  - With the switch on, `Admin/Settings/SsoSettings`
    (`{route_prefix}/admin/settings/sso`, admins, `settings.view` /
    `settings.manage` with roles on) picks the provider (`none`, `saml`,
    `oauth`, `jwt`) and its fields; stored secrets reach the page only as
    `********`, and the page gets read-only `endpoints` (login, SP entity ID,
    metadata, ACS, OAuth redirect, JWT callback) to give the IdP. Sign-in starts
    at `{route_prefix}/sso/login`:
    - SAML (`onelogin/php-saml`, strict): the IdP certificate must be set; the
      assertion must be signed by it (a signed Response alone is refused);
      Issuer, Audience (`escalated.sso.sp_entity_id`, default the metadata URL),
      Destination, Recipient and validity windows are checked; InResponseTo must
      name a request this install issued in the last 10 minutes (single use;
      IdP-initiated only with `escalated.sso.allow_idp_initiated`); an assertion
      is accepted once; encrypted assertions are refused.
    - OAuth 2 / OIDC (`league/oauth2-client`): session-bound single-use `state`,
      PKCE S256, server-to-server code exchange and userinfo;
      `email_verified: false` is refused.
    - JWT (`firebase/php-jwt`): the configured algorithm only (no `none`, no
      switching), `exp` required, `aud` must be `escalated.sso.jwt_audience`
      (default: the request's scheme and host, so set it), and `jti` is single use.
    - Users are matched by email (case-insensitive). `escalated.sso.create_users`
      (default off) creates unknown ones (`escalated.sso.user_provisioner` for
      user entities the default cannot build); `escalated.sso.sync_roles`
      (default off, needs roles on) replaces their roles with the asserted role
      slug. SSO never grants the admin or agent gate.
    - Sign-in goes through `Security::login()` on the host firewall, so
      `LoginSuccessEvent` fires, the session is migrated and the two-factor
      challenge still applies. A firewall with several authenticators needs
      `escalated.sso.authenticator`. Refusals answer a generic 403 and log why.
  - Shared `features.sso` now follows the switch.

  To turn it on: run the migrations, set `ESCALATED_SSO=true`, choose the
  provider in Admin > Settings > SSO and give the IdP the endpoints shown there
  (a SAML install needs the IdP certificate), decide on
  `escalated.sso.create_users` / `sync_roles`. See `docs/access-control.md`.
- **Two-factor authentication is an install-level switch, off by default, and
  is now enforced when on** (`escalated.access.two_factor`, or
  `ESCALATED_TWO_FACTOR` when the key is unset; ADR
  2026-10-29-configurable-access-features). Off is how every install already
  behaved: nobody is challenged, and the new routes answer 404.
  - Run the migrations (`Version20261031000001`): it adds
    `escalated_two_factors.last_used_step`, turns `recovery_codes` into a TEXT
    column holding the encrypted codes, and **removes existing rows**. Those
    were written by the old `TwoFactorService`, which no route used, stored the
    secret and codes in plain text and checked codes with `crc32()` rather than
    RFC 6238, so no authenticator app could have passed it.
  - `Service\TwoFactorService` is rewritten on `pragmarx/google2fa` (new
    dependency, as is `symfony/rate-limiter`): `enable()`, `findByUser()` and
    `regenerateRecoveryCodes()` are gone (use `begin()`, `confirm()`,
    `confirmedFor()`, `remove()`), and `Entity\TwoFactor` holds only sealed
    values (`getSealedSecret()`, `getSealedRecoveryCodes()`).
  - With the switch on: staff enrol at `{route_prefix}/admin/settings/two-factor`
    (`Admin/Settings/TwoFactor`); a staff user with an enrolment is sent to
    `{route_prefix}/two-factor/challenge` (`Auth/TwoFactorChallenge`) after each
    sign-in before any admin or agent route (JSON: 403 with
    `two_factor_required: true`); codes cannot be replayed, recovery codes work
    once, and verification is limited to 5 attempts per minute per user.
    `escalated.two_factor.required` / `ESCALATED_TWO_FACTOR_REQUIRED` (or the
    `two_factor_required` setting, which wins once saved) makes every staff user
    enrol. `bin/console escalated:two-factor:reset <user>` clears an enrolment.
  - Shared props: `features.two_factor` follows the switch, and
    `two_factor_required` is new.

  To turn it on: run the migrations, then set `ESCALATED_TWO_FACTOR=true`. Set
  `ESCALATED_TWO_FACTOR_REQUIRED=true` only after telling staff. See
  `docs/access-control.md`.
- **Roles & permissions is an install-level switch, off by default**
  (`escalated.access.roles_permissions`, or `ESCALATED_ROLES_PERMISSIONS`
  when the key is unset; ADR 2026-10-29-configurable-access-features). Off is
  how every install already behaved, with these visible differences:
  - Run the migrations (`Version20261030000001`): it adds `escalated_roles`,
    `escalated_permissions`, `escalated_role_permission` and
    `escalated_role_user` (with your `table_prefix`).
  - While it is off, the new roles screens (`{route_prefix}/admin/roles*`) and
    `PUT {route_prefix}/admin/users/{user}/roles` answer 404.
  - The newsletter screens now follow the admin gate (`ROLE_ESCALATED_ADMIN`)
    alone while it is off. The `ROLE_ESCALATED_NEWSLETTERS_MANAGE` and
    `ROLE_ESCALATED_NEWSLETTERS_SEND` host roles no longer grant access to
    non-admins; with the switch on, admins also need `newsletters.manage` /
    `newsletters.send` from their Escalated roles.
  - The shared `permissions` is `['*']` for staff while the switch is off (it
    listed the newsletter slugs), and `features` carries `roles_permissions`,
    `two_factor` and `sso`.

  To enforce roles: run the migrations, `bin/console escalated:permissions:seed`,
  give every staff user a role (`bin/console escalated:roles:assign you@example.com admin`),
  then turn the switch on. Passing the admin gate grants no permission by
  itself, so an admin without a role is refused everywhere. See
  `docs/access-control.md`.
- To run plugins' cron schedules (native and SDK), run `php bin/console escalated:plugins:cron`
  every minute (from cron or Symfony Scheduler).
- Run the migrations (`Version20261029000001`): it adds the
  `escalated_plugins` and `escalated_plugin_store` tables (with your
  `table_prefix`). Nothing else changes until an admin activates a plugin.
- New routes: `{route_prefix}/admin/plugins` (Admin > Plugins and plugin
  pages, with the UI), and, always, `{route_prefix}/api/plugins/{slug}/...`
  (plugin endpoints, admins only) and `{route_prefix}/webhooks/plugins/{slug}/...`
  (plugin webhooks, no authentication: an inactive or unknown plugin is a
  404). If your firewall or access control covers those paths, let them
  through as you do the rest of the bundle's routes.
- Every Escalated page's shared data (`_escalated_shared`) now carries
  `plugins`: `{}` until a plugin is active.
- SDK plugins are off by default. To run them, install
  `@escalated-dev/plugin-runtime` with npm and set
  `escalated.plugins.sdk.enabled: true`; see docs/plugins.md.

### Added
- **Roles & permissions**, as escalated-laravel: `Role`, `Permission` and
  `RoleUser` entities, `escalated:permissions:seed` (Laravel's slugs and the
  system roles `admin`, `agent`, `light_agent`), `escalated:roles:assign
  {user} {role=admin}`, **Admin > Roles** (`Escalated/Admin/Roles/Index` and
  `Form`) and `PUT {route_prefix}/admin/users/{user}/roles`. With the switch
  on, every admin, agent and staff API route also needs its permission
  (`RoutePermissionSubscriber`, map in `src/Security/RoutePermissions.php`;
  unmapped staff routes are refused and a test checks every route is mapped).
  Status changes to `resolved`/`closed`/`reopened` also need `ticket.close`,
  bulk actions need each action's permission, applying a macro needs
  `macro.view` and `ticket.edit`, and the staff API checks the token owner's
  permissions. Failing answers 403.
- `#[RequiresFeature('...')]` on a controller or action answers 404 while that
  access feature is off (`FeatureGateSubscriber`, `Security\AccessFeatures`).
- Native plugins get cron schedules and widget badges like SDK plugins:
  implement `CronPluginInterface::handleCron()` (schedules listed in the
  manifest's `cronSchedules`, run by `escalated:plugins:cron` while active,
  as no user) and `WidgetBadgePluginInterface::widgetBadge()` (asked as the
  viewer for `hasBadge: true` widgets; a throw is `null`).
- SDK plugin cron schedules run: `escalated:plugins:cron` (every minute) sends
  the due five-field (UTC) schedules of active SDK plugins to the runtime as
  `cron`, as no user. SDK plugin widgets with a `badge` function carry its
  answer in `escalated.plugins.dashboardWidgets[].badge`, asked as the viewer
  within 5 s (`null` when it fails).
- **Plugins**, per the shared plugin contract
  (escalated-developer-context `domain-model/plugin-contract.md`):
  - **Native plugins**: services implementing
    `Escalated\Symfony\Plugin\PluginInterface` (extend `AbstractPlugin`),
    autoconfigured with the `escalated.plugin` tag and listed as `registered`.
  - **SDK plugins** (`@escalated-dev/plugin-sdk`) through the plugin runtime
    bridge, ported from escalated-laravel: JSON-RPC 2.0 over stdio, started on
    first use, handshake and HTTP contract 1, `activate`/`deactivate` sent on
    the lifecycle, the active plugins passed on every action and filter,
    restarts with backoff, and 503s rather than failures when the runtime is
    down. Listed as `composer` (installed by npm), so they cannot be
    uninstalled from the screen.
  - **Admin > Plugins** (`Escalated/Admin/Plugins/Index`): every registered
    plugin, with activate, deactivate and uninstall (303 and a flash; 404 for
    an unknown slug on JSON). `can_upload` is false and there is no upload
    route. Each transition runs in the contract's order, is idempotent, and a
    throwing plugin never undoes it. Uninstalling forgets the activation and
    keeps the plugin's stored data.
  - **Plugin pages** (`Escalated/Plugin/Page`) with the props of the plugin's
    own `GET /{component}` endpoint, **endpoints** behind the admin guard and
    the declared capability, and unauthenticated **webhooks**; `:param` path
    segments, credentials stripped from the headers, the `httpResponse()`
    envelope, and a 500 that never shows the error.
  - **Events**: the canonical events reach active plugins' actions after the
    request (on terminate), with the subject flat and under `ticket`/`reply`.
    `plugin.activated`, `plugin.deactivated` and `plugin.uninstalling` go to
    every active plugin. A failing plugin never fails the request.
  - **Filters**: `PluginRegistry::applyFilter()`, by priority, skipping a
    filter that throws.
  - **`ctx`**: config (merged), store (query operators evaluated in PHP, field
    names checked), tickets and replies through `TicketService` with only the
    contract's fields and filters, contacts, tags, departments, agents,
    broadcast, log, emit (host event names dropped) and the current user. Every
    call is scoped to the plugin being served.
  - **`escalated.plugins`** shared on every Escalated page: active plugins'
    `menuItems`, `pageComponents` and `dashboardWidgets`, filtered by
    capability, admin menu items for admins only.

### Fixed
- **Admin > Users roles picker validation now answers like escalated-laravel.**
  A bad `role_ids` on `PUT {route_prefix}/admin/users/{user}/roles` used to
  flash one generic `role_ids` message; it now flashes Laravel's errors keyed
  `role_ids` (missing / not an array) or `role_ids.N` (not an integer / not a
  role), and the users page hands them back as `errors` so the screen shows
  them.

## [0.3.7] - 2026-10-28

### Upgrading
- `POST /widget/api/chat/start` now answers exactly as escalated-laravel:
  `201 { id, session_id, expires_at, ticket_reference, status, agent_name }`,
  where `id` and `session_id` are both the chat token (plus `reference`,
  `messages`, `agent` and `data`). `data.session_id` is now the token too: the
  numeric session id is no longer returned. Use `id` for the widget chat
  routes and `ticket_reference` to name the ticket.
- Run the migrations (`Version20261028000001`): it adds nullable
  `visitor_token_hash` and `visitor_token_expires_at` to the chat sessions
  table. Chats already in progress keep working: the next widget request with
  their token (still the chat ticket's `guest_token`) moves the token's hash to
  the session with a full lifetime and clears the ticket's copy.
- Widget chat tokens now expire `escalated.guest_access.ttl_minutes` after the
  chat starts (default 1440, clamped to 5 minutes .. 7 days), as in
  escalated-laravel. After that every `/widget/api/chat/{id}/...` route, and
  `/chat/sessions/{reference}/...` with that `X-Guest-Token`, answers 404 and
  the visitor starts a new chat.
- `ChatSessionService::startSession()` returns the token once as
  `visitor_token`; new chat tickets no longer carry it as their `guest_token`.

### Security
- **Widget chat tokens are stored hashed and expire.** The token returned by
  `POST /widget/api/chat/start` (`id`, `data.guest_token`) was the chat
  ticket's plain `guest_token`, never expired, and (with legacy tokens on)
  also opened the ticket's guest routes. It is now kept only as a SHA-256 on
  the chat session, the start answer carries `expires_at`, and an unknown or
  expired token is a 404 on every chat route.

### Added
- **Mobile guest API** (escalated-developer-context
  [`domain-model/mobile-guest-api.md`](https://github.com/escalated-dev/escalated-developer-context/blob/main/domain-model/mobile-guest-api.md)):
  `POST {route_prefix}/api/v1/mobile/guest/verification`, `/lookup` and
  `/tickets`, `GET /tickets/{token}` and `POST /tickets/{token}/replies`, where
  `{token}` is the guest grant. They run on the codes, grants and per-IP guest
  limits the widget and the guest portal use, so a grant from one surface opens
  the others; a bad, expired or chat grant is a 404, and every answer is sent
  `Cache-Control: private, no-store` and `Referrer-Policy: no-referrer`. The
  JSON API is always registered in this bundle, so the routes are too (also
  with `ui_enabled: false`). See docs/guest-access.md.
- `escalated.guest_rate_limit.requests_per_minute` (default 60): per-IP limit
  over every mobile guest route, on top of the ticket and reply limits.
- `TicketService::create()` takes an optional `channel`.

### Changed
- `rate` on a chat that has not ended answers 422 before the rating is
  validated, as in escalated-laravel.

## [0.3.6] - 2026-10-22

### Added
- Live chat transfer (escalated-laravel `ChatController::transfer`): `POST /agent/chat/{session}/transfer`, named `escalated.admin.chat.transfer` as in Laravel, so the shared `Agent/TicketShow` transfer menu (which passes the ticket's `chat_session_id`) now reaches it. Agents can transfer, like the rest of the chat console. The body is `{agent_id, department_id}` (either or both); the shared `ChatActionBar`'s `{type: "agent"|"department", id}` is accepted too. With an agent, the session and ticket are reassigned to them. With only a department, the ticket moves there and the chat goes back to the queue (unassigned, waiting) and routing re-runs for the new department. A missing target, an unknown department, an ended chat, or an agent who cannot access the ticket (under restricted visibility) is a 422; an unknown session is a 404. New `ChatSessionService::transferChat()`.
- `chat.transferred` is sent to outbound webhooks, runs workflows and is offered in the webhook form and workflow builder. Its payload adds `from_agent_id`, `to_agent_id` and `to_department_id` to the chat event fields (no visitor chat token). The realtime ticket channel gets `chat.transferred` too.

### Fixed
- End Chat on the shared `Agent/TicketShow` page now works. The page POSTs `{}` to `route('escalated.admin.chat.end', ticket.chat_session_id)`, a chat SESSION id, but the only end endpoint (`escalated.agent.chat.end`, `POST /agent/chat/sessions/{id}/end`) looks the chat up by TICKET id and the Laravel route name did not exist. New `POST /agent/chat/{session}/end`, named `escalated.admin.chat.end` as in escalated-laravel, ends the chat by session id for agents: 200 `{message: "Chat ended."}`, 422 `{message: "Chat is already ended."}` for an ended or abandoned chat (as Laravel), 404 for an unknown session. The ticket-id route, its name and its responses are unchanged.

## [0.3.5] - 2026-10-22

### Upgrading
- **Behaviour change:** `GET /admin/reports/sla-trends` and `/admin/reports/agent-ranking` now render the shared `Reports/SlaTrends` and `Reports/AgentRanking` pages for browsers and Inertia visits. A client that sends `Accept: application/json` (without `X-Inertia`) still gets the JSON it got before.
- **Behaviour change:** creating an automation (`POST /admin/automations`) now validates like escalated-laravel: a name of at most 255 characters, at least one condition and at least one action are required, and `active` must be a boolean. An update checks the fields it sends. Invalid saves go back with the errors (Inertia) or answer 422 (JSON) instead of saving an automation that can never run. A new automation without a `position` goes last.

### Added
- The analytics report screens: `Admin/Reports/SlaTrends`, `ResponseTimes`, `ResolutionTimes`, `AgentRanking` and `Cohorts`, at escalated-laravel's paths and route names (`escalated.admin.reports.sla-trends`, `response-times`, `resolution-times`, `agent-ranking`, `cohorts`), with the props its Admin\ReportController passes: breach trends, breach rates by department and priority, the tickets due within eight hours, first response and resolution summaries (average, median, p90, share within 4h/24h), histograms, daily trends, per-agent, per-department, per-priority and per-channel times, the composite agent ranking, and cohorts by tag, department, channel, type and priority.
- `Admin/AuditLog/Index` at `/admin/audit-log` (`escalated.admin.audit-log`), with escalated-laravel's props: `logs` (50 a page, newest first, Laravel's paginator, each row with `user`, `action`, `auditable_type`, `auditable_id`, `old_values`, `new_values`, `ip_address`), `filters`, `users`, `actions` and `resourceTypes`, filtered by user, action, resource type and date range. It lists what `AuditLogService` records; the bundle itself does not write entries yet.
- `Admin/Automations/Form` at `/admin/automations/create` and `/admin/automations/{id}/edit` (`escalated.admin.automations.create`, `edit`), plus the `escalated.admin.automations.destroy` name the index page calls (`delete` is kept).
- Automations run the `set_ticket_type` action the shared form offers.
- `Admin/Reports/AgentDetail` at `/admin/reports/agent/{id}/detail` (`escalated.admin.reports.agent-detail`), the per-agent screen the agent ranking links to, admins only, with the props the shared page declares: `period_days`, `agent {id, name, email}`, `total_tickets`, `resolved_tickets`, `avg_frt`, `avg_resolution`, `csat_score` (null without ratings), `response_percentiles {p50..p99}`, `productivity` (per day `{label, value, values: [public replies, resolved]}`), `workload` (tickets created per day), `csat_breakdown` (`N stars` counts), and `prev_*` for the same number of days before. It reads `days` (or `period`, default 30).

## [0.3.4] - 2026-10-22

### Upgrading
- Run the migrations: `Version20261025000101` adds the `import_jobs` and `import_source_maps` tables.
- **Behaviour change:** saving `Admin/Settings/PublicTickets` now validates like escalated-laravel (mode one of `unassigned`, `guest_user`, `prompt_signup`; `guest_policy_user_id` an integer of at least 1 and required for `guest_user`; template at most 500 characters) and goes back with the errors instead of silently falling back to `unassigned`. It answers with a 303, and the page's `guest_policy_user_id` prop is now the stored string (or `null`), not an integer.
- To apply the new data retention settings, schedule `php bin/console escalated:purge-expired` daily (see the README's cron list). Every retention setting defaults to `never`, which purges nothing; the command also permanently removes tickets soft-deleted more than 30 days ago and expired guest verification codes, as escalated-laravel's does, so only add it to cron if that is what you want.
- Run the migrations: `Version20261022000001` adds a nullable `business_schedule_id` (foreign key, `ON DELETE SET NULL`) to `sla_policies` and `departments`. Nothing changes until a business schedule exists: with no schedule, policies with `business_hours_only` keep counting in the configured `escalated.sla.business_hours`, exactly as before.
- Custom ticket statuses need the migrations `Version20261024000001` (the `ticket_statuses` table and a nullable `tickets.ticket_status_id`) and `Version20261024000002` (one system row per built-in status). Run `doctrine:migrations:migrate`. Existing tickets keep their status and get no custom status; nothing else changes until an admin adds one.
- **Behaviour change:** the customer portal (`/customer/tickets`) now identifies the requester by the host user's primary key and class, as the `ESCALATED_TICKET_REQUESTER` voter and the API already did. Tickets the portal created before stored `getUserIdentifier()` (usually the email) as `requester_id`; set those rows' `requester_id` to the user's key to keep them visible to their requester. Before, the portal listed every ticket to every signed-in customer, and refused to open any.
- `Controller\Agent\TicketSnoozeController` is folded into `Controller\Agent\TicketController`; the routes (`escalated.agent.tickets.snooze`, `unsnooze`) are unchanged.
- Set `escalated.user_class` to the host user entity so pages show names: requesters, assignees, reply authors and the agent picker read `getName()` (else the email) from it.
- **Behaviour change:** saving a webhook with the secret left blank (or not sent) now keeps the stored secret, because the form no longer receives it. Send `clear_secret: true` to remove it; a non-blank `secret` still replaces it. Creating a webhook is unchanged. (This bundle has no SSO settings page, so there is no SSO mask to post back.)
- The import pages' job rows (`Admin/Import/Index` `jobs`, `Admin/Import/Progress` `job`) no longer carry `user_id` and `updated_at`, and `error_log` holds the last 50 entries, as escalated-laravel's `ImportJob::toPageProps()`.

### Security
- **Stored secrets stay out of serialization.** The admin pages already sent no stored secret: webhook pages send `has_secret`, the import pages leave the sealed credentials out, and the API token page sends no token hash. This is now locked in by a test that seeds distinctive secrets and checks every import, webhook and API token page and JSON response for them through the router, and the entities themselves hide their secrets from the Symfony serializer (`#[Ignore]` on `Webhook::getSecret()`, `ImportJob::getSealedCredentials()`, `TwoFactor::getSecret()` and `getRecoveryCodes()`, `ApiToken::getToken()`), so a host that serializes them does not leak them either. The import page rows are now built from an explicit field list.
- Saving a webhook form, which never shows the stored secret, used to erase it when the secret field was left blank. A blank secret now keeps it (see Upgrading).

### Fixed
- `Admin/Users/Index` failed on PostgreSQL: the user count kept the listing's `ORDER BY`, which PostgreSQL rejects beside an aggregate.
- An API token created from the admin page without a `user_id` was owned by the admin's login name (usually the email) instead of their user key, so it authenticated as no one. It is now owned by the key.
- The ticket pages received the `Ticket` entity itself, which reaches Inertia as `{}` (or camelCase getters including the guest token), so every ticket screen rendered empty. `Agent/TicketIndex`, `Agent/TicketShow`, `Agent/Dashboard`, `Admin/Tickets/Index`, `Admin/Tickets/Show`, `Customer/Index`, `Customer/Show` and `Customer/Create` now get escalated-laravel's props, built from an allowlist by `Rendering\TicketPresenter`:
  - queues are Laravel's paginator (`data`, `links`, `current_page`, `total`, ...) of snake_case rows with `requester`, `assignee`, `department`, `tags` and `latest_reply`;
  - the staff ticket carries `replies` (latest first, with `author`, `is_internal_note`, `is_pinned`, `attachments`), `pinned_notes`, `activities` (with `description` and `created_at_human`), `satisfaction_rating`, `subjects`, the chat fields, `requester_ticket_count` and `related_tickets`; the pages also get `departments`, `tags`, `cannedResponses`, `macros`, `is_following` and `followers_count`, plus `agents`, `savedViews` and `is_snoozed` on the admin pages;
  - the requester's ticket is CustomerTicketPayload's allowlist: no internal notes, staff by display name only, no assignee, metadata or guest credentials;
  - the dashboard gets `stats`, `recentTickets`, `needsAttention` and `myPerformance`.
- The customer queue showed every ticket, because the `requester_id` filter it passed was ignored. It now lists only the requester's own tickets.
- Ticket writes read Inertia's JSON bodies (they read only form fields before) and go back to the page with the errors flashed under `errors` when input is invalid.

### Added
- The admin Import wizard, as escalated-laravel's Admin\ImportController, on its routes and props: `Escalated/Admin/Import/Index` (`GET {route_prefix}/admin/import`: `adapters` and the 20 newest `jobs`), `Connect` (`GET /admin/import/{platform}/connect`, with `POST .../test-connection` answering `{success[, error]}`, 422 when the source throws), `Mapping` (`GET .../mapping`: `mappings` per entity type with `defaults` and `source_fields`), `Review` (`POST .../review`, which writes nothing), `start` (`POST .../start`) and `Progress` (`GET /admin/import/progress/{jobId}`, polled through `GET /admin/import/status/{jobId}`, with `POST /admin/import/{pause,resume,cancel}/{jobId}`). Route names are Laravel's (`escalated.admin.import.*`). Admin only.
  - Sources are services implementing `Contract\ImportAdapterInterface` (autoconfigured with the `escalated.import_adapter` tag); the bundle ships none, so a Zendesk or Freshdesk adapter comes from a host or plugin bundle. Records are normalized as Laravel's adapters return them.
  - The import framework: `ImportJob` (status machine, per-entity progress and cursors, error log, credentials sealed with a key derived from `kernel.secret`) and `ImportSourceMap`, and `Import\ImportService`, which walks the entity types, skips what is already mapped (so a paused, failed or interrupted run resumes without duplicates), resolves references through the map, and stops between batches when the job is paused or cancelled. Contacts the host already has as users are imported as those users; others become Escalated contacts on guest tickets.
  - Tested credentials wait in the session, sealed, until the import starts, and are never sent to the browser; a completed or cancelled job drops them.
  - The run happens after the response (`kernel.terminate`) by default. A host with a queue aliases `Import\ImportDispatcherInterface` to its own and runs `escalated:import:run <job>` (or `Import\ImportRunner`) in the worker.
  - Import mode (`Import\ImportContext`) holds back the `ticket.created` webhook and workflows, SLA policy attachment and breach checks, escalation rules and automations while a run writes.
- Admin settings pages, as escalated-laravel's (`tests/Kernel/Ui/SettingsPagesTest.php`):
  - `Escalated/Admin/Settings/CsatSettings` at `{route_prefix}/admin/settings/csat` (`escalated.admin.settings.csat`, `.update`): `settings.csat_question_text`, `csat_scale` (`1-3`/`1-5`), `csat_delivery_trigger` (`on_resolve`/`delayed`/`manual`) and `csat_delay_hours` (0-168), kept in the settings store. Stored only; the rating flow does not read them yet.
  - `Escalated/Admin/Settings/DataRetention` at `/admin/settings/data-retention` (`escalated.admin.settings.data-retention`, `.update`): `settings` (`retention_closed_tickets`, `retention_attachments`, `retention_audit_logs`, `retention_user_data_gdpr`) and `purgePreview` (`tickets`, `attachments`, `audit_logs`: what a purge would remove now).
  - New console command `escalated:purge-expired [--dry-run] [--force]` (`DataRetentionService`): closed tickets past their retention are soft-deleted (`--force` deletes them for good, with their replies, attachments, activities, followers, custom field values and delayed actions); attachment rows and audit log rows past theirs are deleted; tickets soft-deleted more than 30 days ago are deleted for good; expired guest verification codes are deleted. Attachment files live in the host's storage and are not touched.
  - `Escalated/Admin/Settings/DatabaseConnection` at `/admin/settings/database` (`escalated.admin.settings.database`, `.test`, `.update`), read-only: `connections` (every Doctrine connection with `name`, `driver`, `database` (no credentials), `is_current`, `is_host_default`, `reachable`, `migrated`, `ticket_count`, `error`), `current` (the connection behind the `entity_manager` option), `hostDefault`, `pinnedByConfig: true` and `tablePrefix`. `test` returns one connection's description as JSON; `update` changes nothing and goes back with an error, because the connection is configuration here.
  - `Escalated/Admin/Settings/EmailSettings` at `/admin/settings/email` (`escalated.admin.settings.email`, `.update`): `addresses` (`email`, `display_name`, `department_id`, `dkim_status`) and `defaultReplyAddress`, stored as the `email_addresses` and `default_reply_address` settings. Stored only, as in Laravel: outbound mail keeps its configured sender and DKIM is not checked.
- Custom fields and custom objects, as escalated-laravel's:
  - Admin pages `Escalated/Admin/CustomFields/Index` and `Form` under `{route_prefix}/admin/custom-fields` (`escalated.admin.custom-fields.index`, `create`, `store`, `edit`, `update`, `destroy`, `reorder`). Fields serialise with Laravel's names (`type`, `context`, `required`, `active`, ...); the existing columns keep their names. A blank slug is generated from the name with `_` and de-duplicated (`_2`, `_3`, ...); renaming keeps the slug. Select and multi-select fields need at least one option.
  - Admin pages `Escalated/Admin/CustomObjects/Index`, `Form` and `Records` under `{route_prefix}/admin/custom-objects` (`escalated.admin.custom-objects.*`, `records`, `records.store`, `records.update`, `records.destroy`). The schema is `fields_schema` (stored in the existing `field_definitions` column) and record `data` is checked against it: required fields, numbers, `YYYY-MM-DD` dates, select options, no unknown keys (errors keyed `data.<name>`). Deleting an object deletes its records.
  - Ticket values through a `custom_fields` object keyed by field slug, on the customer create form (`POST /customer/tickets`), the admin ticket update (`PATCH /admin/tickets/{reference}`) and the JSON API create and update. Only active `ticket` fields count; unknown or inactive keys, a missing required field on create, and values that do not fit the type are rejected (errors keyed `custom_fields.<slug>`, flashed or a 422) before the ticket is written. A blank optional value removes the stored one; leaving `custom_fields` out changes nothing.
  - `Customer/Create` gets `custom_fields` (the active ticket field definitions, by position); `Customer/Show`, `Agent/TicketShow` and `Admin/Tickets/Show` get `custom_fields` with each field's decoded `value`, and the API ticket detail carries a `custom_fields` key.
  - Not yet: the guest and widget ticket forms do not take custom field values.
- Upgrade note: run the new migration (`Version20261023000001`); it adds `placeholder`, `validation_rules` and `conditions` to the custom fields table. With no custom fields defined, ticket requests behave as before.
- Business hours and holidays, as escalated-laravel's `BusinessSchedule`, `Holiday` and `BusinessHoursCalculator`:
  - Admin pages `Escalated/Admin/BusinessHours/Index` and `Form` under `{route_prefix}/admin/business-hours` (`escalated.admin.business-hours.index`, `create`, `store`, `edit`, `update`, `destroy`), with Laravel's props: `schedules` (each with `schedule` as `{monday: {start, end}, ...}` and `holidays` as `{id, schedule_id, name, date, recurring}`) and `timezones`. Writes validate as Laravel's; saving a default schedule unsets the others, and the holidays sent replace the old ones. Deleting a schedule clears it from the policies and departments that used it.
  - SLA deadlines of a `business_hours_only` policy are counted in a schedule: the policy's own, else the ticket department's, else the default one (inactive schedules are passed over). Hours are wall-clock times in the schedule's time zone; holidays (one-off or recurring every year) close the day; `24:00` is the next midnight and an end before the start is an overnight window; time is counted in real minutes across daylight-saving changes.
  - SLA policy and department writes take an optional `business_schedule_id`; it is changed only when sent. Both now carry it in their props. The `Admin/SlaPolicies/Form` and `Admin/Departments/Form` pages receive a `schedules` prop (`[{id, name}]`, by name) for the shared frontend's **Business hours schedule** picker.
  - The existing `BusinessSchedule` rows' `hours` (with `enabled` flags) are read as they are; schedules saved from the page store `{start, end}` per day, an empty pair being a closed day. `BusinessSchedule::isWithinBusinessHours()` now uses the calculator: the end time is exclusive and the overnight part of yesterday's window counts.
- Custom ticket statuses (`Entity\TicketStatus`): admin-defined sub-statuses of five categories, `new`, `open`, `pending`, `on_hold` and `solved`. All lifecycle logic keys off the category: giving a ticket a custom status sets its built-in `status` to the category's anchor (`open`, `open`, `waiting_on_customer`, `in_progress`, `resolved`) and records the custom one in `ticket_status_id`, through `TicketService::changeStatus()`, so the transition check, `resolved_at`/`closed_at`, SLA, activity and `ticket.status_changed` (plus `ticket.resolved` etc.) all follow the anchor. A move between custom statuses with the same anchor skips the transition check but is still saved and announced, without a second `ticket.resolved`. Setting any built-in status (snooze, merge, chat, reopen...) clears the custom status.
  - The status inputs (agent/admin `status` and `bulk`, `POST /api/v1/tickets/{reference}/status`, workflow and automation `change_status`, macro `set_status`) accept a custom status's slug as well as a built-in status. Workflow, automation and macro actions keep writing the status directly, as before, so a workflow still cannot trigger itself.
  - `ticket.status_changed` context gains `old_custom_status`, `new_custom_status`, `old_category` and `new_category`; `old_status`/`new_status` are unchanged.
  - Staff ticket props and API JSON gain `custom_status` (`{id, label, slug, color, category}` or null) and `status_category`. The customer and guest views show the built-in status only.
  - `Escalated/Admin/Statuses/Index` and `Form` under `{route_prefix}/admin/statuses` (`escalated.admin.statuses.index`, `create`, `store`, `edit`, `update`, `destroy`), admin-only, with Laravel's validation. The slug is generated from the label (`_`-separated, `_2`, `_3`... when taken). `is_default` is exclusive per category. The built-in statuses are listed as system rows: their label, colour, description, position and default flag can be edited, their slug and category cannot, and they cannot be deleted.
  - Deleting a custom status leaves its tickets in their built-in status with no custom status. Changing a custom status's category does not move tickets already in it; tickets given it afterwards take the new category's anchor.
- Report screens, with escalated-laravel's props (`Rendering\ReportPages`): `Escalated/Admin/Reports/Dashboard`, `AgentMetrics`, `SlaReport`, `CsatReport` and `Comparison` under `{route_prefix}/admin/reports/` `dashboard`, `agents`, `sla`, `csat`, `comparison` (`escalated.admin.reports.*`). They take `days` (or `period`; 1 to 90, default 30). The overview `Escalated/Admin/Reports` now also gets the figures its page reads (`total_tickets`, `resolved_tickets`, `avg_first_response_hours`, `sla_breach_count`, `by_status`, `by_priority`, `csat`); the earlier keys are still sent. It is also named `escalated.admin.reports`, the name the pages link it by.
- Upgrade note: `ReportController`'s routes are declared under the class name prefix `escalated.admin.` with `reports.` method names, so every existing name (`escalated.admin.reports.index`, `reports.sla_trends`, ...) is unchanged.
- Knowledge base pages:
  - `Escalated/Admin/KnowledgeBase/Articles/Form` (`escalated.admin.kb-articles.create`, `edit`). Article writes validate as Laravel's: title required, status `draft` or `published`, an existing category, a unique slug. The author is the admin's user key.
  - `Articles/Index` now gets Laravel's paginator (`articles.data`, `links`, ...). It got a plain list before, so the table was empty. Rows carry `category`.
  - Reader pages `Escalated/Customer/KnowledgeBase/Index` and `Article` under `{route_prefix}/kb` (`escalated.customer.kb.index`, `show`, `feedback`): published articles only, categories with `articles_count`, search and category filters, related articles, view counts and helpful votes. A disabled knowledge base answers 404; a non-public one needs a signed-in user.
  - The admin pages' route names `escalated.admin.kb-articles.*` and `kb-categories.*`; the `kb_articles.*` / `kb_categories.*` names are kept.
- `Escalated/Admin/ApiTokens/Index` gets what the page reads: `users` (the agents, for the owner picker), `api_enabled` (always `true`; the JSON API is always mounted) and each token's `user_name` and `user_email`.
- Admin configuration pages, against what the shared pages read and post:
  - `Escalated/Admin/SlaPolicies/Index` and `Form`: a new SLA policy admin under `{route_prefix}/admin/sla-policies` (`escalated.admin.sla-policies.index`, `create`, `store`, `edit`, `update`, `destroy`), with hours per priority, `business_hours_only`, `is_default`, `is_active`, and the targeting fields. Deleting a policy detaches its tickets.
  - `Escalated/Admin/Departments/Form` (`escalated.admin.departments.create`, `edit`), and `Departments/Index` rows with `tickets_count` and `agents_count`. It rendered the entities before.
  - `Escalated/Admin/EscalationRules/Form` (`escalated.admin.escalation-rules.create`, `edit`).
  - `Tags/Index` rows with `tickets_count` (it rendered the entities before). `Macros/Index` and `CannedResponses/Index` rows name their `creator`.
  - Department and tag writes read Inertia's JSON bodies and go back with `errors`.
- The route names the shared pages call: `escalated.admin.escalation-rules.*`, `escalated.admin.canned-responses.*`, and `destroy` for departments, tags, macros and webhooks. The previous names (`escalation_rules.*`, `canned_responses.*`, `*.delete`) are kept, so host links keep working.
- The browser guest portal: `Escalated/Guest/Create` and `Escalated/Guest/Show` under `{route_prefix}/guest` (`escalated.guest.verification`, `lookup`, `tickets.create`, `tickets.store`, `tickets.show`, `tickets.reply`, `tickets.rate`), on the verified guest access of 0.3.3. A guest proves the mailbox with an emailed code before a ticket is opened or looked up; the ticket page's address is an expiring grant, never the permanent token; the page gets the requester-facing allowlist plus `guest_access_expires_at`. See `docs/guest-access.md`.
- Upgrade note: with `ui_enabled`, the portal is public while guest tickets are allowed (`WidgetSettings::isAllowGuestTickets()`, default `true`); turn that off to keep it closed. Guest replies are stored with no author (`TicketService::addReply()` now takes a null author id).
- The ticket writes the shared pages post, on both desks (`escalated.agent.tickets.*` and `escalated.admin.tickets.*`): `reply`, `note`, `status`, `priority`, `assign`, `tags`, `department`, `macro`, `follow`, `presence`, `pin` (`/replies/{id}/pin`), `snooze`, `unsnooze` and `bulk` (status, priority, assign, tags, department, and delete for admins; a ticket an action cannot apply to is skipped). The admin desk also gets `reply` and `note`, which it lacked.
- `TicketService::changePriority()` and `changeDepartment()`, which record activity; the department change dispatches `ticket.department_changed`.
- `tests/PageNameParityTest.php` keeps a `NOT_YET_RENDERED` ledger of shipped pages no controller renders yet, and the page manifest fixture is refreshed to `@escalated-dev/escalated` 0.12.3.

## [0.3.3] - 2026-10-21

### Upgrading
- Run the migrations (`Version20261021000001`: four nullable `tickets` columns and the `guest_verifications` table; `Version20261021000002`: `tickets.merged_into_id` for ticket merge).
- Configure `symfony/mailer` with a From address (`framework.mailer.headers.From` or `escalated.guest_access.from_address`), and keep `kernel.secret` the same on every server.
- Embedders need the code step: the bundled widget (`@escalated-dev/escalated` 0.12.3) does it. Custom clients must call `/verification` first.
- Permanent guest tokens of existing tickets keep working on the widget's ticket routes while `guest_access.accept_legacy_tokens` is `true` (default), until a grant is issued for the ticket. Set it to `false` to require grants everywhere.
- **Behaviour change:** a workflow saved as `ticket.tagged` used to run when tags were added *and* removed. It is now read as `ticket.tag_added`, as the ADR says, and runs on additions only. Re-save it as `ticket.tag_removed` (or add a second workflow) if it should also run on removals.
- Host listeners for `TicketWorkflowEvent` that matched `triggerName === 'ticket.tagged'` should match `ticket.tag_added` / `ticket.tag_removed`, or use `EventNames::forEvent($event)`.
- `ChatSessionService` takes an optional event dispatcher as its last constructor argument; autowired hosts need no change.

### Added
- Ticket merge, like escalated-laravel's `TicketMergeService`, for the shared `TicketMergeDialog`:
  - `POST {route_prefix}/admin/tickets/{reference}/merge` with `target_reference` (`escalated.admin.tickets.merge`).
  - `GET {route_prefix}/admin/tickets/merge-search?q=` (`escalated.admin.tickets.merge-search`) returns up to 10 unmerged tickets by reference or subject.
  - Both are admin only.
  - `Service\TicketMergeService::merge()` moves the source's replies and notes to the target in one transaction, adds a system note to both tickets, and closes the source with the new `tickets.merged_into_id`. It announces the close as `ticket.status_changed` / `ticket.closed` to webhooks and workflows.
  - A ticket cannot be merged into itself, merged twice, or merged into a merged ticket.
- Upgrade note: run the migrations (`Version20261021000002` adds the nullable `merged_into_id` column and its index).
- Verified guest access for the widget, after escalated-laravel `docs/guest-access.md` (see `docs/guest-access.md`):
  - `POST {route_prefix}/widget/api/verification` emails an eight-digit code (purpose `ticket`, `chat` or `lookup`). Codes expire after 10 minutes, allow 5 guesses, are used once, and are bound to the normalised email and purpose. They are stored as keyed digests in the new `guest_verifications` table.
  - Code delivery is budgeted per mailbox and client IP and per mailbox (`guest_access.codes_per_client_per_hour`, `codes_per_mailbox_per_hour`), with 429 and `Retry-After`.
  - `POST /widget/api/lookup` returns `{data: [{reference, subject, guest_access_token, expires_at}]}` for the verified guest's tickets with that reference, rotating their grants.
  - `Security\GuestAccess` issues expiring, encrypted grants (`guest_access.ttl_minutes`, default 24 h). The ticket stores only a nonce digest. Changing the guest email, issuing a new grant or `GuestAccess::revoke()` invalidates earlier grants.
  - `/config` returns `guest_verification_required: true` and `status_lookup_enabled: true`.
- Workflow admin, per escalated-developer-context `domain-model/workflow-admin-contract.md`: `{route_prefix}/admin/workflows` routes (`escalated.admin.workflows.index`, `create`, `store`, `edit`, `update`, `destroy`, `toggle`, `reorder`, `logs`) rendering the shared `Escalated/Admin/Workflows/Index`, `Form` and `Logs` pages. Create and update accept the shared builder's body (top-level `trigger_event`, conditions `{all|any: [...]}`, actions `[{type, value}]`), store a legacy trigger name as its canonical name, and on a validation failure redirect back with the errors flashed under `errors` (a request without `X-Inertia` that asks for JSON gets a 422). The Form page gets `trigger_events`, `action_types` and `operators` listing exactly what the engine fires, runs and evaluates.
- Workflow conditions on `ticket_type`, `channel`, `tags`, `hours_since_created` and `hours_since_updated`.

### Changed
- **Behaviour change (security):** `POST /widget/api/tickets` and `POST /widget/api/chat/start` need `verification_id` and `verification_code`. Without them the answer is 422. A ticket answers with an expiring grant as `guest_access_token` (and `data.guest_token`) plus `expires_at`, instead of the permanent guest token. `GET /tickets/{reference}` and replies accept the grant. Guest responses send `Cache-Control: no-store` and `Referrer-Policy: no-referrer`.
- Webhooks and workflows use the shared event vocabulary (escalated-developer-context `decisions/2026-10-21-event-vocabulary.md`), defined once in `Escalated\Symfony\Event\EventNames`:
  - Tags are dispatched as `ticket.tag_added` and `ticket.tag_removed` (was `ticket.tagged` with an `action` context). A `ticket.tag_added` or `ticket.tag_removed` workflow now runs; before, only `ticket.tagged` did.
  - Workflows also fire on `ticket.resolved`, `ticket.closed`, `ticket.escalated` and `ticket.unassigned`, the events webhooks already received.
  - Live chat emits `chat.started`, `chat.assigned`, `chat.message` and `chat.ended` to webhooks and workflows. The payload carries the ticket and `chat_session_id`, never the visitor's chat token. Realtime broadcast names are unchanged.
  - The webhook admin offers exactly the canonical names the bundle emits, and stores a legacy name posted by an older form as its canonical name.
- Legacy names keep working on read: a webhook subscribed to `internal_note.added`, `ticket.tagged`, `ticket.replied`, `chat.session_started` and the like receives the canonical event, and a workflow saved as `ticket.replied`, `ticket.tagged` or `chat.session_started` still fires.

### Fixed
- Workflow actions `add_tag`, `remove_tag`, `set_department` and `insert_canned_reply` did nothing: a workflow built with the core action catalog ran, logged success and left the ticket unchanged. They now act (`add_tag` creates a missing tag; `insert_canned_reply` posts an authorless public reply that does not re-trigger reply workflows). `delay` now holds back the actions after it until `escalated:process-delayed-actions` runs them; before, it was skipped and the later actions ran at once. Unknown action types are logged as `skipped` instead of `executed`, and failed actions carry their error in the log.
- `WorkflowEngine::ACTION_TYPES` is deprecated: it listed `send_webhook` and `send_notification`, which the engine never ran. Use `OFFERED_ACTIONS` or `HANDLED_ACTIONS`.

## [0.3.2] - 2026-10-20

### Changed
- The bundled widget is now `@escalated-dev/escalated` 0.12.3. It keeps its script settings when `embed.js` is placed in the page `<head>`, and Enter no longer picks a stale mention suggestion.

### Fixed
- Agent live chat accept, message and end no longer answer 500. The agent's primary key is resolved with `UserKeyResolver`, and chat sessions and routing keep UUID and string agent ids.
- Personal macros and canned responses list and apply for agents whose identifier is an email, and macro replies are authored by the real agent instead of user 0. Macros, canned responses, mentions, 2FA, agent broadcast channels and skill assignments accept `int|string` user keys.
- A custom `table_prefix` now applies to every bundle migration, including generated index and foreign key names, so a fresh migrate and `doctrine:schema:validate` work with a prefix.
- The widget no longer shows a requester's email reply as written by support. `is_agent` is true only for replies an agent wrote.

## [0.3.1] - 2026-10-19

### Changed
- The bundled widget is now `@escalated-dev/escalated` 0.12.2. It hides its Check Status tab when `/config` returns `status_lookup_enabled: false`.

- Add opt-in department/account visibility across ticket queries, services, policies, reports, widget and API access, with guarded assignments and delivery hooks.
- Add nullable ticket account identities, resolver hooks, account/type routing conditions, and opt-in targeted SLAs.
- Add cross-database regression coverage for visibility, custom prefixes, separate host databases, migration upgrade/rollback and UUID memberships.
- Correct the SLA report query field names.
- Keep UUID/ULID agent ids in escalation-rule, macro, automation and workflow assign actions; they were cast to int and stored as 0 or the id's leading digits (#97).
- Add cross-origin widget embedding: `GET {route_prefix}/widget/api/embed.js` serves the standalone widget bundle (`@escalated-dev/escalated` 0.12.1), and the widget API answers CORS preflights and grants CORS only to origins on the allow list (`WidgetSettings` `$allowedOrigins`, e.g. from `ESCALATED_WIDGET_ALLOWED_ORIGINS`, plus the new admin setting `widget_allowed_origins`; `https://*.example.com` wildcards). Allowed cross-site requests always run as a guest. See `docs/embedding-the-widget.md`.
- Widget tickets and live chats store sanitised host parameters sent as `metadata` (tickets keep `source: widget`; chats store them in `chat_metadata`), with `embedded_on` set by the server. `/config` returns `accepts_metadata: true`. Chat start no longer passes the raw request body to `ChatSessionService::startSession()`.
- Align the widget API with the shared widget (`@escalated-dev/escalated` 0.12.1), keeping every existing route and field: `/config` adds top-level `color`, `position`, `greeting`, `departments`, `kb_enabled`, `guest_tickets_enabled` and `status_lookup_enabled: false` next to `data` (no `guest_verification_required`, since there is no `/verification` or `/lookup`); new `GET /articles?q=` and `GET /articles/{slug}`; `/tickets` and `/chat/start` accept `name`/`email` as well as `guest_name`/`guest_email`, and `department_id`; ticket creation returns top-level `reference` and `guest_access_token`; `/tickets/{reference}` accepts `Authorization: Bearer` and returns the status at the top level; `/chat/availability` returns top-level `available`; chat start returns `id` (the random guest token), and `/chat/{id}/messages` (GET, POST), `/typing`, `/end` and `/rate` address the chat by that token. Errors carry `message` next to `error`.
- Fix the original `/chat/sessions/{reference}/messages` and `/end` routes, which always answered 500 (the controller looked up `doctrine` from its service locator).
- **Behaviour change (security):** an empty `WidgetSettings` `$allowedOrigins` list used to allow every site, and the widget routes echoed any request `Origin` back as `Access-Control-Allow-Origin` without checking it. An empty list now allows no other site, unlisted origins get normal answers without CORS headers, and `/config` no longer answers 403 for an unlisted `Origin`. Hosts that embed the widget on another site must list that site. `WidgetSettings::isOriginAllowed()` follows the same rules.

All notable changes to `escalated-symfony` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

### Security
- Rate-limit `POST {route_prefix}/widget/api/chat/start`. It creates a ticket and chat session per request but had no limit; it now shares the guest ticket limit (`escalated.guest_rate_limit.tickets_per_minute`, default 5 per client IP per minute) with `POST /widget/api/tickets`, checked before validation, and answers 429 with `Retry-After`. Allowed embedding origins still get CORS headers on the 429.

## [0.3.0] - 2026-10-08

This release changes how inbound email is matched to tickets. Read
**Upgrading** before deploying.

### Upgrading
- **Inbound replies come only from the ticket's requester, through the signed
  Reply-To address.** `In-Reply-To` / `References` headers and subject
  references no longer link an inbound email to a ticket; only the signed
  Reply-To address that outbound notifications carry does. A matched email is
  a reply only when `From` is the ticket's guest email or the requester user's
  email. Every other email, including an agent answering a notification by
  email, opens a new ticket for its sender. Agents should reply in the app.
- `escalated.inbound_secret` must be set for the inbound webhook to work at all
  (it is also the key that signs Reply-To addresses). Replies to mail sent
  before a secret was configured carry no signed address and open new tickets.
- **Guest widget endpoints are rate-limited per client IP** (5 tickets and 10
  replies per minute by default). Configure `escalated.guest_rate_limit`
  (`enabled`, `tickets_per_minute`, `replies_per_minute`, `cache_pool`). Set
  `framework.trusted_proxies` behind a reverse proxy, or every guest shares the
  proxy's budget, and name a shared PSR-6 cache pool when running more than one
  server.

### Added
- **Per-IP rate limit on guest widget tickets and replies.** The widget ticket
  endpoint allows 5 tickets and the widget reply endpoint 10 replies per client
  IP per minute, with separate counters. Over the limit the request gets `429`
  with `Retry-After`. Replies are counted before the guest token is checked, so
  wrong-token guesses count too.
  - Configure under `escalated.guest_rate_limit`: `enabled`,
    `tickets_per_minute`, `replies_per_minute`, and `cache_pool` (a PSR-6 pool
    service id, default `cache.app`; name a shared pool on multiple servers).
  - Behind a reverse proxy, set `framework.trusted_proxies`, or every guest
    shares the proxy's address.

### Security
- **Inbound email replies were accepted from any sender.** An email that
  matched a ticket by `In-Reply-To` / `References` or a subject reference was
  added as a reply whoever sent it.
  - Only the signed Reply-To address now links an inbound email to a ticket.
  - A matched email is a reply only when `From` is the ticket's guest email or
    the requester user's email, and a requester user is recorded as the
    reply's author. Any other sender gets a new ticket of their own.

## [0.2.1] - 2026-09-13

### Security
- **Webhooks could target the server's own network.** A webhook URL only had
  to be syntactically valid. An admin, or anyone holding an admin session, could
  point it at a local service, a private address or the cloud metadata endpoint,
  including over non-HTTP schemes curl supports. The server then sent a request
  there on every ticket event and stored the response in the delivery log.
  - URLs must now use `http`/`https` and resolve to public addresses. This is
    checked on save and on every delivery.
  - Deliveries connect only to the address that passed the check and never
    follow redirects.
  - `escalated.webhooks.allow_private_networks` re-enables internal receivers
    deliberately.

### Fixed
- **Required packages were not declared.** The bundle uses these packages at
  runtime but did not require them:
  - `symfony/serializer` (API controllers and normalizers)
  - `symfony/mailer` and `twig/twig` with `symfony/twig-bundle` (newsletters)
  - `symfony/yaml` (its own service and routing configuration)

  A host that had not installed them could not build its container. They are
  now in `require`.
- **SLA breaches and delayed workflow actions never ran.**
  `SlaService::checkBreaches()` and `WorkflowEngine::processDelayedActions()` had
  no caller. Two new console commands run them, `escalated:check-sla-breaches`
  and `escalated:process-delayed-actions`; schedule both every minute (see the
  README).
- **Workflows saved against several triggers never ran.**
  - Replies were dispatched as `ticket.replied`, while the trigger list and the
    workflow contract call the event `reply.created`. Replies now dispatch
    `reply.created`, and workflows saved as `ticket.replied` still run.
  - `ticket.reopened` and `ticket.department_changed` are now dispatched: on
    reopen, and when an escalation rule moves a ticket.
  - `reply.agent_reply` and `sla.warning` had no code path and are no longer
    offered.
- **The webhook admin offered events nothing sent.** `ticket.unassigned`,
  `note.created`, `ticket.department_changed` and `ticket.tag_removed` are now
  emitted. `sla.warning` is no longer offered.
- **On PostgreSQL, workflows never ran and new tickets were lost.**
  `WorkflowEngine` and `EmailChannelService` compared boolean columns to integer
  literals in raw SQL (`is_active = 1`, `executed = 0`, `SET executed = 1`,
  `SET is_default = 0`), which PostgreSQL rejects. The trigger subscriber
  swallowed the error, so no workflow ran and delayed actions were never picked
  up. `ticket.created` runs inside the flush that inserts the ticket, where the
  failed statement aborted the transaction, so the ticket itself was rolled back.
  Changing the default email channel also failed. The statements now bind
  booleans with their DBAL types, and CI runs every kernel test on PostgreSQL.
- **Inbound email could not be received.**
  - No routing file imported the webhook controller.
  - Nothing tagged the Postmark, Mailgun and SES parsers, so every adapter was "unknown".
  - Nothing supplied the shared secret, so the controller refused every request.

  The webhook is now registered under `route_prefix`, even with the UI disabled.
  The parsers are tagged through their interface. A new `inbound_secret` option
  feeds the webhook check and Reply-To signing; leaving it empty keeps the
  webhook disabled.
- **The default configuration broke the container build.** With `ui_enabled: true`
  the bundle imported `config/routes.yaml` through the service-container loader,
  which failed with `There is no extension able to load the configuration for
  "escalated_customer"`. Routes now come from an `escalated` route loader behind
  `@EscalatedBundle/config/routes.yaml`: the API always, the UI only when
  `ui_enabled` is true, the newsletter routes only when `enable_newsletters` is
  also true, all under `route_prefix`. Hosts must import that file (README,
  "Import the routes"); hosts that already import it need no change.
- **The JSON API answered requests with no credentials.** Without an
  `Authorization` header the token listener stepped aside and no ticket endpoint
  checked the caller: the ticket list returned every ticket, and create, update,
  status, rating and subject changes went through anonymously. Every `/api/v1`
  route except the knowledge base now requires a bearer token or a signed-in
  session (`401` otherwise), and the ticket endpoints require agent access
  (`403`). Rating is also open to the ticket's requester.
- **Valid API tokens never authenticated.** The token listener ran before the
  host firewall, which reset the token storage from the session and discarded
  the token. It now runs after the firewall, and a bearer token is no longer
  written into the session.
- **Migrations could not build the schema.**
  - Only one of the shipped migrations was discoverable: one used
    `Escalated\Symfony\Migrations` and the rest `DoctrineMigrations`, and a
    migrations path maps a single namespace.
  - Most of them were raw MySQL (`AUTO_INCREMENT`, inline `COMMENT`, `ENGINE`),
    which SQLite and PostgreSQL reject.

  All migrations now live in `Escalated\Symfony\Migrations`, the bundle
  registers them itself, and they use Doctrine's schema API. An install that ran
  them as `DoctrineMigrations\Version…` records the new names without running
  anything again (see the README's upgrade notes).
- **Three features had no tables.** `escalated_automations`, `escalated_macros`
  and `escalated_saved_views` were mapped but never migrated; a new migration
  creates them where they are missing.
- **Workflow runs could not be logged.** `WorkflowEngine` inserted a `status`
  column the `WorkflowLog` entity does not have. The engine now writes
  `conditions_matched`, `started_at` and `completed_at`, and two migrations move
  existing rows over and add the log table's foreign keys.
- **The entities and the migrated schema disagreed.** Names, defaults and
  constraints differed, so `doctrine:schema:validate` failed on every install.
  - Entities now declare the index names, column defaults and delete rules the
    migrations create.
  - Chat routing rules get their department foreign key, and chat sessions are
    unique per ticket.
  - A schema listener keeps the newsletter tables' foreign keys, which cascade
    deletes, in Doctrine's view of the schema.
  - `doctrine:schema:validate` now passes after migrating an empty SQLite,
    PostgreSQL or MySQL database, and CI checks all three.
- **Four screens rendered blank.** The bundle asked for page names that
  `@escalated-dev/escalated` does not ship:

  | rendered | the frontend ships |
  |---|---|
  | `Escalated/Admin/Settings/Index` | `Escalated/Admin/Settings` |
  | `Escalated/Agent/Tickets/Index` | `Escalated/Agent/TicketIndex` |
  | `Escalated/Agent/Tickets/Show` | `Escalated/Agent/TicketShow` |
  | `Escalated/Admin/CannedResponses/Form` | *(no such page — the list edits inline)* |

  Inertia resolves a page name with nothing behind it to nothing, so each
  returned 200 and rendered an empty panel.

  The canned-response `/new` and `/{id}/edit` routes now redirect to the list,
  which is where the form actually is: the frontend creates and edits inline and
  has no separate form page, as the Laravel package already reflected.

### Added
- **Kernel test harness** (`tests/Kernel/`) that boots the bundle in a minimal
  host with its real configuration, services and routes, so wiring faults fail a
  test instead of an install.
- **`tests/PageNameParityTest.php`**, asserting every page name this bundle
  renders resolves to a component. The comparison runs against the manifest the
  frontend publishes, vendored at `tests/Fixtures/escalated-pages.json` — no
  single repo's tests can see this on their own, because a controller test
  asserts a status and the frontend never hears the name.

## [0.2.0] - 2026-09-12

### Added
- **Configurable database connection.** `escalated.entity_manager` names the Doctrine entity manager Escalated's own entities live on. Null uses the default manager, which is the historical behaviour and leaves an unconfigured host unchanged.

  Repositories already followed the host's mapping — `ServiceEntityRepository` resolves through `ManagerRegistry::getManagerForClass()`. The gap was everywhere else: sixty-two services in this bundle autowire `EntityManagerInterface`, which resolves the *default* manager regardless of mapping, so they would all have kept writing to the primary database silently and without error. The option is aliased to `escalated.entity_manager` and bound **by type** in the bundle's `services.yaml`, so every one of them follows the host's choice with no signature change — and a service added later cannot reach the default manager by accident.

  Your user entity is deliberately not moved: it belongs to the host and stays on whichever manager maps it.

### Added

- Central translations are now sourced from the `escalated-dev/locale`
  Composer package. The bundle prepends the package's `translations/`
  directory onto `framework.translator.paths`; the plugin-local
  `translations/` directory and any host app `translations/` continue to
  override individual keys.

## [0.1.0] - 2026-04-18

Initial tagged release.

### Added

- Full Symfony bundle: `Ticket`, `Reply`, `Department`, `Tag`, `SlaPolicy`, `AgentProfile`, `EscalationRule`, `CannedResponse`, `Macro`, `ChatSession`, `Workflow` etc. as Doctrine entities; controllers under `Customer`, `Agent`, `Admin`, `Api`, `Widget`; voters; mailers; broadcasting; saved views; SLA engine; chat routing; import service.
- Docker dev/demo environment under `docker/` (excluded from the Composer dist). `docker compose up --build` boots a Postgres-backed Symfony 7 host with the bundle registered, Doctrine migrations + fixtures, and a Twig `/demo` click-to-login picker. (#23)

### Fixed

- **Symfony 7 / Doctrine 3 compatibility** (#22):
  - `EnsureAdminVoter` / `EnsureAgentVoter` updated to match Symfony 7's `voteOnAttribute(string, mixed, TokenInterface, ?Vote $vote = null)` signature; previously crashed with `Declaration ... must be compatible with Voter::voteOnAttribute(...)`.
  - `EscalatedBundle::configure()` now declares the configuration tree via the existing `Configuration` class. Previously every `escalated:` option in user config was rejected as `Unrecognized options`.
  - `config/services.yaml` typo'd two service IDs (`EscalatedSymfonyCommandWakeSnoozedTicketsCommand`, `EscalatedSymfonySecurityKnowledgeBaseGuard`) — namespace separators stripped — failing container compilation. Fixed and added a wildcard `Escalated\Symfony\:` resource autoregistration so newly added services are picked up automatically.
- **`EnsureAgentVoter` integer PK lookup** (#25, fixes #24) — voter previously called `findOneBy(['userId' => $user->getUserIdentifier()])`, querying an `INTEGER` column with the user's email and hitting `SQLSTATE[22P02] Invalid text representation` on Postgres. Now resolves the user's PK via Doctrine metadata.
