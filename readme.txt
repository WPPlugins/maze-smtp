=== MazeSMTP ===
Contributors: mazewp
Tags: smtp, email, mailgun, email log, wp mail
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.5.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Send WordPress email through SMTP, Google Workspace, Microsoft 365, Mailgun or PHP mail, with a delivery log, retries and a fallback.

== Description ==

MazeSMTP delivers WordPress email through a connection you choose and logs its headers, body and delivery attempts.

**Connections**

* **SMTP**: any SMTP server, with STARTTLS, SSL/TLS or no encryption, with or without a login.
* **Google Workspace**: Gmail through the Gmail API, or SMTP with an app password.
* **Microsoft 365**: Outlook and Microsoft 365 mail through Microsoft Graph, with your own Entra app.
* **Mailgun**: Mailgun's HTTP API, US or EU region. Useful where the host blocks SMTP ports.
* **Cloudflare Email Sending**: Cloudflare's Email Sending API, with an API token that may send from a domain onboarded in Cloudflare.
* **Elastic Email**: Elastic Email's API, with an API key that may send. Messages with embedded images need the Elastic Email SMTP server, which is a separate connection.
* **Brevo**: transactional email through the Brevo API or SMTP preset.
* **SendLayer**: transactional email through the SendLayer API or SMTP preset.
* **PHP mail**: the server's own `mail()` function, as WordPress uses by default.

Each connection sends as one sender address. A message whose From matches a connection's sender uses that connection; anything else uses the default connection.

**Delivery you can rely on**

* Temporary failures (connection, login or rate limit) get up to three more tries: the fallback at once, then after 5 and 15 minutes. Without a fallback, retries run after 1, 5 and 15 minutes. The retry schedule allows four attempts. Uncertain Elastic Email API sends retry on the same connection. Uncertain SendLayer API sends stop to avoid duplicates.
* Refused recipients and rejected content fail at once.
* WP-Cron picks up interrupted attempts when it runs.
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

**Sending services**

Sends, tests and retries use the sending host shown for the connection. A complete email includes the sender, recipients including Bcc, subject, headers, body and attachments.

* **Mailgun** (only when you add a Mailgun connection): `api.mailgun.net` (US) or `api.eu.mailgun.net` (EU). What is sent: the complete email and your API key. Mailgun Technologies, Inc.: [Terms](https://www.mailgun.com/legal/terms/), [Privacy](https://www.mailgun.com/legal/privacy-policy/).
* **Amazon SES** (only when you add an Amazon SES connection): `email.<region>.amazonaws.com` or `email-smtp.<region>.amazonaws.com`. What is sent: the complete email with your access key ID and request signature (API) or your SES SMTP username and password (SMTP). The check is read-only. [AWS Service Terms](https://aws.amazon.com/service-terms/), [Privacy](https://aws.amazon.com/privacy/).
* **Cloudflare Email Sending** (only when you add a Cloudflare connection): `api.cloudflare.com`. What is sent: the complete email and your API token. The connection check sends the token to the same host and sends no mail. [Cloudflare Terms](https://www.cloudflare.com/terms/), [Privacy](https://www.cloudflare.com/privacypolicy/).
* **Elastic Email** (only when you add an Elastic Email connection): `api.elasticemail.com`. Timeout retries stay on this connection. What is sent: the complete email, except embedded images counted as omitted in the log, and your API key. Open and click tracking stay off. The connection check reads the account with the key on the same host and sends no mail. Elastic Email’s terms govern copies of sent mail. [Terms](https://elasticemail.com/resources/usage-policies/terms-of-use), [Privacy](https://elasticemail.com/resources/usage-policies/privacy-policy). MazeSMTP is not made by or affiliated with Elastic Email.
* **Brevo** (only when you add a Brevo connection): `api.brevo.com` (API key) or `smtp-relay.brevo.com` (SMTP login and key) receives the email. The API omits embedded images and sends opted-in headers. The connection check uses the API key in sandbox mode without delivering mail. Brevo settings govern tracking and retention. [Terms](https://www.brevo.com/legal/termsofuse/), [Privacy](https://www.brevo.com/legal/privacypolicy/).
* **SendLayer** (only when you add a SendLayer connection): `console.sendlayer.com` (API key) or `smtp.sendlayer.net` (SMTP credentials) receives the email. The API omits embedded images and sends opted-in headers. The connection check sends the API key to `console.sendlayer.com` and sends no mail. [Terms](https://sendlayer.com/terms-of-service/), [Privacy](https://sendlayer.com/privacy-policy/).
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
* SMTP passwords, API credentials, client secrets and sign-in tokens are encrypted with secret material from `wp-config.php`. If the material is missing or a placeholder, define a random `MAZE_SMTP_SECRET_KEY` of at least 32 characters before saving credentials.
* When the plugin is deleted, its data is kept.

== Installation ==

1. Install and activate MazeSMTP from Plugins → Add New.
2. Open MazeSMTP → Connections and add your provider.
3. Use "Send a test" to check that it works.

Until you add a connection, email keeps going out through PHP mail as before, and it is logged.

== Frequently Asked Questions ==

= Does MazeSMTP replace wp_mail()? =

No. It uses WordPress's `pre_wp_mail` filter, so `wp_mail()` stays WordPress's own, and the `wp_mail_from`, `wp_mail_content_type`, `phpmailer_init` and related hooks still run for every message.

= Why does it say "delivered" when the email never arrived? =

"Delivered" means the mail server or API accepted the message. Check the provider log and recipient inbox for delivery. With PHP mail, it means the server's `mail()` function accepted it.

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

= 1.5.0 =
* Added Cloudflare Email Sending, Elastic Email, Brevo and SendLayer connections, with SMTP presets for Elastic Email, Brevo and SendLayer.
* Improved dashboard analytics, provider logos, and email-log filters and bulk deletion.

= 1.4.0 =
* Added Amazon SES connections, through the SES API or as an SMTP server.

= 1.3.0 =
* Added Microsoft 365 connections through Graph, with app checks, shared mailboxes and sender warnings.
* Added each mailer's logo to the Add a connection dialog.

= 1.2.0 =
* Added Google Workspace connections, sent through the Gmail API or SMTP, signed in from the connection screen.
* Redesigned the test email: the subject names the connection, and the message includes a plain-text part.

= 1.1.0 =
* Improved dashboard metrics with a review prompt, responsive admin shell, and compact email-log details.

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
