=== MazeSMTP ===
Contributors: mazewp
Tags: smtp, email, mailgun, email log, wp mail
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 1.4.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Send WordPress email through SMTP, Google Workspace, Microsoft 365, Mailgun or PHP mail, with a delivery log, retries and a fallback.

== Description ==

MazeSMTP takes over the email your site sends with `wp_mail()` and delivers it through a connection you choose. Every message is logged with its headers, body and each attempt.

**Connections**

* **SMTP**: any SMTP server, with STARTTLS, SSL/TLS or no encryption, with or without a login.
* **Google Workspace**: Gmail through the Gmail API, or SMTP with an app password.
* **Microsoft 365**: Outlook and Microsoft 365 mail through Microsoft Graph, with your own Entra app.
* **Mailgun**: Mailgun's HTTP API, US or EU region. Useful where the host blocks SMTP ports.
* **PHP mail**: the server's own `mail()` function, as WordPress uses by default.

Each connection sends as one sender address. A message whose From matches a connection's sender uses that connection; anything else uses the default connection.

**Delivery you can rely on**

* A temporary failure (the server cannot be reached, a login is refused, a rate limit) is tried up to three more times: on the fallback connection at once, then after 5 and 15 minutes (without a fallback: after 1, 5 and 15 minutes). No message gets more than four tries.
* Refused recipients and rejected content fail at once, because trying again would not help.
* A message is never lost because a page request stopped mid-send: the next run of WP-Cron picks it up.
* Simulation mode logs every message and sends nothing, for staging sites and tests.

**Email log**

* Search and filter by status, connection and date.
* Each message shows its sender, recipients, the plugin or theme that sent it, masked MIME headers, the HTML body (in a sandbox that blocks scripts and remote images) and every attempt, with the SMTP or Mailgun reply.
* Delete one message, a selection, everything matching a filter, or everything. Old messages are deleted after the number of days you choose.

**AI abilities (optional, off by default)**

On WordPress 6.9 or later, MazeSMTP can register its tools with the WordPress Abilities API for compatible AI integrations. Turn it on under MazeSMTP → Settings → "Enable AI abilities".

* Read-only abilities list your connections and their health (no credentials), the email log with masked recipients, and why a message failed.
* A separate switch, "Allow test emails", adds one action: a test email through a connection, limited to one per connection per minute.
* Every ability requires a signed-in user with the `manage_options` capability. While the setting is off, nothing is registered with the Abilities API.

== External services ==

MazeSMTP sends email only through your connections and contacts only the services below. It has no tracking, usage statistics, or remote fonts or scripts.

**Sending services**:

* **Mailgun** (only when you add a Mailgun connection): every send, including tests and retries, goes to `api.mailgun.net` (US) or `api.eu.mailgun.net` (EU). What is sent: the complete email (sender, recipients including Bcc, subject, headers, body, attachments) and your Mailgun API key. Mailgun Technologies, Inc.: [Terms of Service](https://www.mailgun.com/legal/terms/), [Privacy Policy](https://www.mailgun.com/legal/privacy-policy/).
* **Amazon SES** (only when you add an Amazon SES connection): every send, including tests and retries, goes to `email.<region>.amazonaws.com` (API) or `email-smtp.<region>.amazonaws.com` (SMTP). What is sent: the complete email, with your access key ID and request signature (API), or your SES SMTP username and password (SMTP). The connection test is a read-only check. Amazon Web Services, Inc.: [Service Terms](https://aws.amazon.com/service-terms/), [Privacy Notice](https://aws.amazon.com/privacy/).
* **Your SMTP server** (only when you add an SMTP connection): the complete email and your login go to the server you configure, under the provider's own terms.

**Google and Microsoft**:

* **Google Workspace** (only when you add a Google Workspace connection): Gmail API mode sends the complete email to `gmail.googleapis.com`; SMTP mode sends it and your app password to `smtp.gmail.com`. Sign-in and token refresh go to `accounts.google.com` and `oauth2.googleapis.com`, with your client secret. Google LLC: [Terms of Service](https://policies.google.com/terms), [Privacy Policy](https://policies.google.com/privacy).
* **Microsoft 365** (only when you add a Microsoft 365 connection): the complete email goes to `graph.microsoft.com`. Sign-in and token requests go to `login.microsoftonline.com` with your app's Client ID and secret, and the account address is read from Graph. Microsoft Corporation: [Microsoft Services Agreement](https://www.microsoft.com/en-us/servicesagreement/), [Privacy Statement](https://privacy.microsoft.com/en-US/privacystatement).
* **The sign-in relay** (only with Google or Microsoft 365): Google and Microsoft return the sign-in to `oauth.mazesmtp.com`, which relays the code and state to your site, storing neither.

== Privacy ==

The email log is stored in your site's database. Message content goes only to the connection you configure, as listed under External services.

* The log keeps each message's sender, recipients, subject, headers and body, with password-reset links, activation keys and credential-like headers masked. The sent email is not changed.
* While a temporary failure waits for a retry, the original message is held in the database so it can be resent unchanged. That copy is removed at the final state; the stored log body is redacted.
* Logs are deleted after 30 days by default (Settings → Keep logs for). You can also delete them at any time from the Email log.
* SMTP passwords, Mailgun API keys, Google and Microsoft 365 client secrets and sign-in tokens are encrypted with secret material from `wp-config.php`, so a database-only dump cannot read them. If that material is missing or a default placeholder, define a random `MAZE_SMTP_SECRET_KEY` of at least 32 characters in `wp-config.php` before saving credentials.
* When the plugin is deleted, its data is kept.

== Installation ==

1. Install and activate MazeSMTP from Plugins → Add New.
2. Open MazeSMTP → Connections and add your SMTP server or Mailgun domain.
3. Use "Send a test" to check that it works.

Until you add a connection, email keeps going out through PHP mail as before, and it is logged.

== Frequently Asked Questions ==

= Does MazeSMTP replace wp_mail()? =

No. It uses WordPress's `pre_wp_mail` filter, so `wp_mail()` stays WordPress's own, and the `wp_mail_from`, `wp_mail_content_type`, `phpmailer_init` and related hooks still run for every message.

= Why does it say "delivered" when the email never arrived? =

"Delivered" means the server or Mailgun accepted the message. What happens after that (spam filtering, the recipient's mailbox) is outside your site. With PHP mail it means only that the server's `mail()` function accepted it.

= Retries do not run on my site. =

Retries run on WP-Cron, which runs when someone visits the site. If `DISABLE_WP_CRON` is set, make sure a real cron job calls `wp-cron.php`.

= I changed my site's security keys and a connection stopped working. =

Stored passwords and API keys are encrypted with those keys. Open the connection and enter the password or key again. To keep them readable across key changes, define `MAZE_SMTP_SECRET_KEY` in `wp-config.php` before you save them.

== Screenshots ==

1. The dashboard: delivery rate, failures, retries and emails per day.
2. The email log: search and filter every message by status, connection and date.
3. Open a logged email to read its body, headers and each delivery attempt.
4. Connections: one sender per connection, with a default and a fallback.
5. Settings: sending order, simulation mode, log retention and AI tools.

== Changelog ==

= 1.4.0 =
* Added Amazon SES connections, through the SES API or as an SMTP server.

= 1.3.0 =
* Added Microsoft 365 connections, sent through Microsoft Graph with your own Entra app.
* Added a check of the Microsoft 365 app details with Microsoft.
* Added a shared-mailbox option for Microsoft 365 connections.
* Added a warning when a Microsoft 365 From address differs from the signed-in account.
* Added each mailer's logo to the Add a connection dialog.

= 1.2.0 =
* Added Google Workspace connections, sent through the Gmail API or SMTP, signed in from the connection screen.
* Redesigned the test email: the subject names the connection, and the message includes a plain-text part.

= 1.1.0 =
* Improved the email dashboard with clearer delivery metrics and a WordPress.org review prompt.
* Improved the admin app shell, scrolling, and responsive navigation.
* Improved email-log detail review with a compact dialog and bounded, scrollable content tabs.

= 1.0.0 =
* Added SMTP delivery with STARTTLS, SSL/TLS or no encryption, and optional authentication.
* Added Mailgun HTTP API delivery for US and EU regions, plus PHP mail delivery.
* Added sender-based connection routing with configurable default and fallback connections.
* Added automatic retries for temporary failures, with WP-Cron recovery and up to four delivery attempts.
* Added simulation mode to log messages without sending them.
* Added searchable and filterable email logs with per-attempt details and a sandboxed HTML preview.
* Added controls to delete individual, selected, filtered, or all log entries, with configurable log retention.
* Added test email sending from the Connections screen.
* Added encrypted storage for SMTP passwords and Mailgun API keys.
* Added optional WordPress Abilities API integration (off by default), with a separate switch for the rate-limited test email.
