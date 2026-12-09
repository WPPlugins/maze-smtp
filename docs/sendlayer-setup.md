# Send WordPress email with SendLayer

MazeSMTP offers a **SendLayer API** connection and a **SendLayer** preset under **SMTP**. Use an API key for the first route and the separate SMTP credentials for the second.

## Set up SendLayer API

1. [Authorize your sending domain](https://sendlayer.com/docs/authorizing-your-domain/) in SendLayer and wait for verification. Choose a From address on that domain.
2. In SendLayer, open **Settings → API Keys** and copy a key for the domain. [SendLayer API keys](https://sendlayer.com/docs/managing-api-keys/)
3. In WordPress, open **MazeSMTP → Connections** and add a connection. Choose **SendLayer API**, enter the **From email**, and paste the key into **API key**.
4. Save the connection. Open it again and select **Check Connection**. MazeSMTP sends the configured API key to `console.sendlayer.com` to check it. The check sends no email.
5. Select **Send a test**, choose the connection, and use an inbox you control as the recipient. For a live delivery test, turn off **Simulation mode** in MazeSMTP first. Check the inbox and **Email log**.

Leave **API key** blank when editing a connection to keep its saved key. To manage the active key in `wp-config.php`, set `MAZE_SMTP_SENDLAYER_API_KEY`. The constant takes precedence over keys saved in MazeSMTP until you remove it.

## Set up SendLayer SMTP

1. In SendLayer, open **Settings → SMTP Credentials** and copy the username and password for the authorized domain. [SendLayer SMTP setup](https://sendlayer.com/docs/connecting-your-site-with-smtp/)
2. In **MazeSMTP → Connections**, add an **SMTP** connection and choose **SendLayer** under **Server**. The preset fills in `smtp.sendlayer.net`, port `587` and **STARTTLS**.
3. Enter the From address and the SMTP username and password. Save and send a test through this connection.

To keep both connections active, use a distinct From address for each. To test both with one From address, configure and test them in sequence.

## Check delivery and attachments

- A successful **Check Connection** verifies the API key. Send a test email to check the configured sender and look for the message in your inbox.
- **Accepted by SendLayer** in **Email log** means SendLayer accepted the request. Use its message ID and the [SendLayer email log](https://sendlayer.com/docs/checking-the-email-log/) to investigate delivery.
- **Outcome unknown** means MazeSMTP could not establish whether SendLayer accepted the message. MazeSMTP stops automatic retries and fallback for that message. Check the provider log and the recipient inbox before sending it again.
- The API route supports up to 10 To, 10 CC and 5 BCC addresses per message. SendLayer's developer guide lists a 10 MB combined body and attachment limit. Use that figure for planning. SendLayer may reject an oversized request. [SendLayer limits](https://developers.sendlayer.com/api-reference/rate-limit)
- An unreadable regular attachment stops the API send and names the file in the delivery log. Replace the missing file before trying again.
- The API route sends ordinary file attachments and omits embedded images. The attempt shows how many inline images were omitted. If your email relies on an embedded image, test the received message through the SMTP connection before relying on that route.

## Opt in to a custom header

Integrations can allow eligible custom headers already present in the WordPress message. The filter receives header names. Add the value through your existing WordPress mail hook.

```php
add_filter('maze_smtp_sendlayer_allowed_headers', static function (array $names): array {
    $names[] = 'X-Order-Reference';

    return $names;
});
```

MazeSMTP forwards the first valid value for an eligible name. Envelope, MIME, credential and provider-control headers are reserved. WordPress BCC recipients use SendLayer's dedicated BCC field.

[SendLayer terms](https://sendlayer.com/terms-of-service/) · [SendLayer privacy policy](https://sendlayer.com/privacy-policy/)
