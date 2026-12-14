# Browser extensions

Run migration Version20261214000002 before deploying the new code. It uses the configured table prefix. The new table holds hashed one-time grants, each valid for 60 seconds. Keep the record through expiry to detect replay. Expired records can be pruned on the host's schedule.

GET /support/api/v1/meta returns the consent URL when the UI is enabled. The URL follows the route prefix. Configure trusted hosts and proxy headers to match the external origin. Keep the three API routes and the initial GET to /support/agent/connect-extension reachable through the firewall. The controller sends guests to /login with return_to and stores the target for the main firewall. Hosts using another login path can bind $extensionLoginUrl. Preserve the query string after login. The session must be available on the agent routes.

Consent requires a matching Chrome identity callback, a PKCE S256 challenge, an agent account and a session CSRF token. Approval returns a code to the extension. POST /support/api/v1/auth/exchange consumes it and issues an agent-only bearer token. A replay revokes that token. Exchange is limited to ten requests per minute per IP, with separate 60-per-minute budgets for discovery and revocation. Use a shared guest rate-limit cache pool on multi-server hosts.

Use /support/agent/browser-extensions to manage your own connections. An extension can disconnect by posting its bearer token to /support/api/v1/auth/revoke. Admins can identify and revoke connections in API Tokens.
