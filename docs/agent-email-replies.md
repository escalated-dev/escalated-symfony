# Agent reply by email

Staff can answer a ticket notification from their own mailbox. The reply
posts on the ticket as them, and the customer is emailed as for a reply
typed in the app. Off by default. escalated-laravel is the reference for
this feature; the address format, the checks and the rejection codes are the
same in every Escalated backend.

## Turning it on

It needs the inbound webhook and ticket notification email (both in
[getting-started.md](getting-started.md)):

```yaml
# config/packages/escalated.yaml
escalated:
    inbound_secret: '%env(ESCALATED_INBOUND_SECRET)%'   # signs the reply addresses
    mail_domain: 'support.example.com'                  # the domain your inbound provider receives
    notifications:
        agents_by_email: true
    inbound_email:
        agent_replies:
            enabled: true
```

The inbound secret signs the reply addresses, so without it no agent address
is issued and the options are hidden on the Settings page with a note. Every
option can be set in the bundle configuration or on **Admin > Settings >
Replies by Email**; a value saved there wins over the configuration. Once the
page has been saved, changing the configuration has no effect until the
setting is changed back on the page.

| Setting key | Configuration key (`escalated.inbound_email.`) | Default |
|---|---|---|
| `agent_replies_enabled` | `agent_replies.enabled` | `false` |
| `agent_replies_require_authentication` | `agent_replies.require_authentication` | `true` |
| `agent_replies_allowed_domains` | `agent_replies.allowed_domains` | `[]` (any domain) |
| `agent_replies_notify_on_rejection` | `agent_replies.notify_on_rejection` | `true` |
| `agent_replies_trusted_authserv_ids` | `agent_replies.trusted_authserv_ids` | `[]` (no header trusted) |
| `reopen_on_requester_reply` | `reopen_on_reply.requester` | `always` |
| `reopen_on_agent_reply` | `reopen_on_reply.agent` | `never` |
| `strip_quoted_requester_replies` | `strip_quoted_requester_replies` | `false` |

`allowed_domains` and `trusted_authserv_ids` take a list, or a string
separated by commas (so `'%env(...)%'` works). The reopen values are
`always` (reopen a resolved or closed ticket), `resolved_only` (reopen a
resolved one, leave a closed one closed) and `never`.

## What changes in outgoing mail

While the option is on, every ticket notification sent to a staff member who
is not the ticket's requester carries a Reply-To bound to that person:

```
reply+{ticketId}.a{userId}.{mac}@{mail_domain}
mac = first 16 hex characters of HMAC-SHA256("{ticketId}|{userId}|agent", inbound_secret)
```

Staff means a user with an agent profile, or with `ROLE_ESCALATED_ADMIN`.
Customers, staff who are the requester, and anyone else keep the ticket's
Reply-To (`reply+{ticketId}.{hmac8}@{mail_domain}`), unchanged. With the
option off, every notification keeps exactly the Reply-To and body it had
before.

Notifications also start with a marker line, `##- Reply above this line -##`,
and staff copies with their own Reply-To add: "Reply to this email to answer
the customer, or start with #note for an internal note." The marker is added
only while agent replies or requester stripping are on. Hosts that override
`ticket_notification.html.twig` / `.txt.twig` get the `reply_marker` and
`agent_reply_hint` variables.

User ids are written into the address as they are, so they must match
`[A-Za-z0-9-]{1,64}`; a user whose id does not keeps the ticket's Reply-To.
With UUID ids the local part is about 70 characters, over the 64 that RFC
5321 allows. Many servers accept longer local parts, but this has not been
checked against each provider: send a test reply through your inbound
provider and your agents' mail clients before relying on it.

## What happens to an incoming reply

A message whose recipient (the provider's recipient field, then `To`,
`Delivered-To` and `X-Original-To`) has the agent address shape is handled
here and never opens a ticket. An automatic answer (`Auto-Submitted` other
than `no`, `Precedence: bulk|junk|auto_reply`, `X-Autoreply`,
`X-Autorespond`) is ignored, with no notice. Otherwise, in order:

| Check | Rejection reason | Notice |
|---|---|---|
| The address MAC verifies | `invalid_address` | no |
| The user it names exists | `unknown_user` | no |
| The ticket it names exists | `ticket_not_found` | yes |
| `From` equals the user's stored email (`getEmail()`, case-insensitive) | `sender_mismatch` | yes |
| The user is staff and can see the ticket (`visibility: department` and account scoping apply, as on the agent pages) | `no_access` | yes |
| The `From` domain is in `allowed_domains`, when the list is set | `domain_not_allowed` | yes |
| Sender authentication passes, when `require_authentication` is on | `not_authenticated`, or `authentication_not_configured` for header results with no trusted authserv-id set | yes |
| Text is left after the quoted history is cut | `empty_body` | yes |

Identity comes from the signed address. `From` and sender authentication only
confirm it.

Migration 20261214000001 adds delivery receipts. The configured service stores a
hash of the sender and Message-ID with the outcome and record IDs. The receipt
and ticket or reply commit together. Retries return the stored result without
repeating notices or attachment downloads. Deliveries without IDs remain
independent.

A rejected message is logged as a warning and the webhook answers `202` with
`{"status": "rejected", "outcome": "rejected", "reason": "<code>", ...}`.
The notice goes to the address stored on the user's account, never to the
`From` address, at most three per person per hour (counted in the
`guest_rate_limit.cache_pool`), and only while `notify_on_rejection` is on.
It is marked `Auto-Submitted: auto-generated` and has no signed Reply-To, so
answering it cannot post anything.

An accepted reply is posted with `TicketService::addReply()` as the staff
member, so `reply.created` fires and the requester is emailed as usual. The
webhook answers `matched` with the reply id, and provider-hosted attachments
come back in `pending_attachment_downloads`, as for a requester's reply. The
ticket's status then follows `reopen_on_reply.agent` (default `never`).

### Internal notes

If the first non-empty line of the reply is `#note` (on its own, any case),
that line is removed and the rest is saved as an internal note. A note raises
`note.created`, notifies no customer and never reopens the ticket.

### A staff member writing to the ticket's address

A staff member who replies to the ticket's own Reply-To (for example a copy
they received before the option was on) gets the behaviour from before: the
message opens a new ticket. Only the agent address posts.

## Sender authentication

The rule: DMARC passes for the `From` domain, or SPF and DKIM both pass for
domains aligned with it. "Aligned" is taken as the `From` domain itself or a
subdomain of it (DMARC's relaxed mode without the public suffix list).

Which results count:

- **SES receipt verdicts** always count. They come in the SNS notification,
  which AWS signs. The bundle does not check that signature itself: the
  webhook trusts a request because it carries `X-Escalated-Inbound-Secret`.
  SNS cannot add that header, so whatever relays SNS to the webhook must
  verify the SNS signature (SignatureVersion 1 or 2, with the certificate
  fetched over https from `sns.<region>.amazonaws.com` only) before it
  forwards the notification, and confirm the subscription itself. Anyone who
  holds the inbound secret can post any verdict, and can sign agent reply
  addresses too, so keep it as private as a password.
- **An `Authentication-Results` header** (Postmark, Mailgun) counts only when
  its authserv-id, the name at the start of the header, is listed in
  `trusted_authserv_ids`. Only the first such header on the message is read.
  With the list empty no header counts: while `require_authentication` is on,
  those replies are rejected as `authentication_not_configured` and the agent
  is told an administrator has to finish the setup.

This fails closed on purpose. A provider that does not add an
`Authentication-Results` header of its own passes on the headers that came
with the message, so the first one can be one the sender wrote, saying
`dmarc=pass`.

| Parser | Source |
|---|---|
| SES | The receipt verdicts in the SNS notification (`receipt.spfVerdict`, `dkimVerdict`, `dmarcVerdict`). The SPF domain is the envelope sender (`mail.source`); a DKIM domain is known only when the message has exactly one `DKIM-Signature`, so in practice SES replies pass on DMARC. |
| Postmark | The first `Authentication-Results` in the payload's `Headers` list. |
| Mailgun | The first `Authentication-Results` in `message-headers`. |

### Setting up sender checks

- **SES:** works as it is, using the verdicts in the receipt. If a
  notification arrives with no SPF, DKIM or DMARC verdict at all, the reply
  is rejected as `authentication_not_configured`.
- **Postmark and Mailgun:** they may not add an `Authentication-Results`
  header that can be trusted. Postmark's documented inbound payload has
  `Received-SPF` and SpamAssassin headers but no `Authentication-Results`;
  Mailgun documents `X-Mailgun-Spf` and `X-Mailgun-Dkim-Check-Result` only
  when spam marking is on, and Escalated does not read those. Either put a
  receiving mail server of your own in front that writes
  `Authentication-Results` and list its authserv-id under Trusted mail
  servers, or keep `require_authentication` on and take agent replies through
  SES. Turning `require_authentication` off leaves the signed address and the
  `From` check as the only protection.

## Quoted history

An agent's emailed reply is always cut at the quoted message. A requester's
is cut when `strip_quoted_requester_replies` is on; new tickets are never cut,
so a forwarded message keeps its history.

The cut is made at the first of:

1. the marker line (any line between `##-` and `-##`, so a translated marker works);
2. `-----Original Message-----`;
3. `On <date>, <name> wrote:`, also wrapped over two or three lines or quoted with `>`;
4. Outlook's `From:` line followed within four lines by `Sent:` or `Date:`, with the `____` rule above it.

Items 2 to 4 are also recognised in German, French, Spanish, Dutch and
Italian. HTML-only replies are cut at Gmail's `gmail_quote`, Apple Mail's
`blockquote type="cite"`, Outlook's `divRplyFwdMsg` / `appendonsend` or
border-top header block, or text matching the lines above; markup above the
cut is kept. If nothing is left above the cut, a requester's reply is kept
whole and an agent's is rejected (`empty_body`).

## Where it lives

- `Mail\MessageIdUtil::buildAgentReplyTo()` / `verifyAgentReplyTo()` / `isAgentReplyTo()`: the address.
- `Mail\SenderAuthentication`: RFC 8601 parsing, the SES mapping and `evaluate()`.
- `Mail\QuotedReply`: the cut rules (tests use `tests/Fixtures/email-replies`).
- `Mail\InboundEmailSettings`: setting key, configuration key and default for every option.
- `Mail\Inbound\InboundEmailService::process()`: the checks in the order above; `Mail\AgentReplyRejectionNotifier` sends the notice.
- `Mail\ThreadingHeadersService::buildSignedReplyTo()`: which Reply-To each recipient gets.

## SES mail stored in S3

The relay must verify the SNS signature and configured topic before forwarding mail. Enable the PHP HTTPS stream wrapper on the application server.

For an SES receipt rule that stores raw MIME in S3, send its notifications to the
configured SNS topic. Restrict who can publish to that topic. Grant the reader
`s3:GetObject` only on the mail prefix. Use a dedicated bucket with no unrelated
files. The reader expects raw MIME and cannot decrypt SES client-side encryption.

Set `ESCALATED_SES_S3_BUCKET` to that exact bucket and `ESCALATED_SES_S3_REGION`
to its region. Use `ESCALATED_SES_S3_KEY`, `ESCALATED_SES_S3_SECRET` and optionally
`ESCALATED_SES_S3_SESSION_TOKEN`, or the standard `AWS_ACCESS_KEY_ID`,
`AWS_SECRET_ACCESS_KEY` and `AWS_SESSION_TOKEN`. These are read from `.env`
(through `$_ENV`) or the process environment. Keep credentials outside source control.

Inline content takes precedence. With no bucket or a different bucket, the
adapter makes no S3 request, logs a warning and processes the notification
without a body. For the configured bucket, a failed, incomplete, empty or
oversized read (over 40 MiB) returns HTTP 500 so SNS can retry before a ticket
is created. The ticket keeps the first 100 attachments, up to 40 MiB in total;
the rest are dropped and logged.
