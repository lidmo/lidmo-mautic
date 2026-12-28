# lidmo-mautic

Native WhatsApp channel for **Mautic 7.3 LTS** over the [Lidmo](https://lidmo.com.br) BSP API.

- **Send** approved WhatsApp templates from campaigns (`Send WhatsApp template` action), with per-contact
  parameter mapping (tokens such as `{contactfield=firstname}`) and header media.
- **Track** delivery: `sent` / `delivered` / `read` / `failed` statuses from Lidmo webhooks, stored per message.
- **React** to inbound replies with the `Replies to WhatsApp` campaign decision (wildcard pattern match).
- **Suppress** contacts (Do Not Contact, WhatsApp channel) by opt-out keyword or on the delivery error codes you
  choose. Both are off until you configure them.

License: GPL-3.0-or-later.

## Requirements

- Mautic 7.x (tested on 7.3), PHP 8.2+
- A Lidmo account with an API key and a WhatsApp number (asset)
- A publicly reachable Mautic URL (Lidmo calls your webhook endpoint)

## Install

Via Composer (plugin type `mautic-plugin` installs into `plugins/`):

```bash
composer require lidmo/mautic-whatsapp
```

Or manually, from the Mautic root:

```bash
git clone https://github.com/lidmo/lidmo-mautic.git plugins/LidmoWhatsAppBundle
# (or symlink an existing checkout to plugins/LidmoWhatsAppBundle)
php bin/console cache:clear
php bin/console mautic:plugins:reload
```

The directory name must be exactly `LidmoWhatsAppBundle` (PSR-4 namespace `MauticPlugin\LidmoWhatsAppBundle\`).
Installing runs the schema migration (message/stat tables) and creates the contact custom fields the plugin needs.

## Upgrading to 0.3.0

**Read this before updating an existing install.**

1. **Breaking: the webhook requires `X-Lidmo-Signature`.** The legacy body-only `X-Lidmo-Signature-256` header is no
   longer accepted and there is no fallback. The Lidmo API (`lidmo-bsp`) you connect to must already emit
   `X-Lidmo-Signature` when you deploy this release (deploy it before or together with the plugin). Otherwise every
   delivery is rejected with `401`, and replies and statuses are lost once the API stops retrying.
2. **Hard-bounce suppression is now opt-in.** Earlier releases added Do Not Contact for error `131026` when the
   **Hard-bounce error codes** field was blank or had never been saved (0.2.0 behaviour). Such installs **stop
   suppressing `131026`** after the update. To keep it, enter `131026` in that field and save. Do Not Contact entries
   that already exist are not removed. (0.1.0 also suppressed on `131021`, a sender configuration error that you should
   not add back.)
3. **Unknown-contact creation defaults to No in the form.** A form you never touched now shows **No**, so saving it
   no longer turns creation on by accident. A previously saved value is kept: if you saved the form while **Yes** was
   preselected, check the setting. Upgrading from 0.1.0, creation was **on** when the setting had never been saved or was
   blank; it is now **off**, so replies from unknown senders (opt-out keywords included) are ignored. To keep creating
   contacts, select **Yes** and save.

After updating the files, run `php bin/console cache:clear` and `php bin/console mautic:plugins:reload`.

## Configure

Mautic -> Settings -> Plugins -> **Lidmo WhatsApp** -> Enabled (Published), then fill in:

| Field | Meaning |
|---|---|
| Lidmo API base URL | Base URL of the Lidmo BSP API |
| API key | Your Lidmo API key (stored encrypted by Mautic) |
| Asset "from" | WhatsApp number / sender id used for outbound messages and to scope inbound events |
| Default phone region | ISO country code (e.g. `BR`) used to normalise contact phone numbers to E.164 |
| Hard-bounce error codes (WhatsApp DNC) | Optional, **empty by default**. See [Suppression](#suppression-do-not-contact) |
| Create a contact when a reply comes from an unknown sender | **No (default)** / Yes |
| Opt-out keywords (comma-separated) | Optional, **empty by default**, e.g. `STOP, SAIR, PARAR` |
| Download and store media from inbound replies | **Yes (default)** / No |
| Mautic public base URL | Public origin of this Mautic (e.g. `https://mautic.example.com`), used to register the webhook |

Saving a valid configuration registers (or updates) the webhook endpoint at Lidmo and stores its id and signing
secret automatically (`webhook_endpoint_id`, `webhook_secret` are managed by the plugin; do not edit them).

### Webhook URL

```
POST {public base URL}/whatsapp/lidmo/webhook
```

The endpoint is public (no Mautic login) and authenticated by the signature Lidmo attaches to each delivery:

```
X-Lidmo-Signature: t=<unix seconds>,v1=<lowercase hex HMAC-SHA256 of "<t>.<raw body>">
```

- The HMAC key is the endpoint's signing secret, and it covers both the timestamp and the exact raw body.
- `t` must be within **300 seconds** of the Mautic server clock (either direction), so keep the clock synchronised.
- The legacy body-only `X-Lidmo-Signature-256` header is **not accepted**.
- Missing, malformed, stale or mismatching signatures get `401`.

Events handled: `message.received`, `message.status`; other signed event types are acknowledged and ignored.
Deliveries are de-duplicated for one day by the `id` in the signed body (by a hash of the body when there is no
`id`). The unsigned `X-Lidmo-Event-Id` header is not used. If processing fails, the plugin answers `500` and forgets
the id, so a retry is processed.

While the plugin is unpublished (disabled) it sends nothing, and the webhook answers `200` without processing the
delivery: events received in that period are discarded.

## Usage

1. Build a campaign. Add the action **Send WhatsApp template**, pick an approved template and map its placeholders
   to contact fields/tokens.
2. Optionally add the decision **Replies to WhatsApp** (with an optional wildcard pattern such as `sim*`) to branch
   on inbound replies.
3. Optional housekeeping: schedule the stale-pending sweep, which marks messages still `pending` after N hours
   (default 24) as `stale` when a status webhook never arrived:

   ```bash
   php bin/console lidmo:whatsapp:sweep-pending --hours=24
   ```

## Inbound replies

### Unknown senders

A sender is matched to a contact by phone (`mobile`, then `phone`) or by `lidmo_wa_id`. When nothing matches, the
reply is ignored unless **Create a contact when a reply comes from an unknown sender** is set to **Yes**
(default **No**).

### Concurrent replies

Find-or-create is serialised per sender with a MySQL named lock (`GET_LOCK`, 10 second wait), which also works across
several app servers sharing one database. If the lock is not acquired, nothing is looked up or created: the webhook
answers `500` so Lidmo retries the delivery, instead of risking a duplicate contact. This applies to known contacts
too. Retries are finite, so a reply is lost if the lock stays unavailable through all of them.

The lock is keyed on the sender's canonical identity — phone numbers normalised to E.164, BSUID senders by id — so
the same number reaching its first reply in different spellings (e.g. a Brazilian number with and without the mobile
`9`) shares one lock and cannot create a duplicate.

### Media

With **Download and store media** on (default), reply media is saved as an **unpublished** Mautic asset.

- Size cap: **32 MiB**. The download is aborted beyond it.
- Stored types: `image/*`, `video/*`, `audio/*`, PDF, Word, Excel, PowerPoint, plain text and CSV. Anything else,
  including a missing content type, is skipped.
- Media is fetched only from the configured API origin (same scheme, host and port); redirects are not followed, so
  the API key is not sent elsewhere.

Skipped or failed media never drops the reply: its text and the campaign decision are still processed.

## Suppression (Do Not Contact)

Contacts marked Do Not Contact on the WhatsApp channel receive no further templates from this plugin.

### Opt-out keywords

No keyword is configured by default. To enable, enter a comma-separated list in **Opt-out keywords** and save. A reply
whose whole text (or media caption) equals a keyword, ignoring case and surrounding spaces, marks the contact as
unsubscribed. `stop` matches `STOP`, but not `please stop`. No campaign is needed. The reply is still logged and
still reaches the reply decision. It only applies to replies that resolve to a contact (see
[Unknown senders](#unknown-senders)).

For wildcard patterns (e.g. `sair*`), use a campaign: the decision **Replies to WhatsApp** with that pattern, then
**Add to Do Not Contact** (channel **WhatsApp**) on its **Yes** branch.

### Hard bounces

**Opt-in, empty by default:** no delivery failure adds Do Not Contact unless you list its error code in
**Hard-bounce error codes** (comma or space separated, e.g. `131026`). Failures are recorded on the message stat
either way. Confirm each code against Meta's documentation before relying on it; do not list `131021` (sender and
recipient are identical), which is a sender configuration error.

## Limits

- The inbound reply is processed and written to the contact's event log, but the **reply timeline entry is not yet
  rendered** in the contact timeline UI.
- Labels and messages are **English-only**.

## Development

Run inside a Mautic 7.x checkout with the plugin at `plugins/LidmoWhatsAppBundle`:

```bash
# tests (needs the Mautic test database)
php -d memory_limit=2G bin/phpunit --configuration app/phpunit.xml.dist --testsuite "Plugin tests" \
    --filter 'MauticPlugin\\LidmoWhatsAppBundle' --no-coverage

# static analysis (PHPStan needs the debug container)
APP_DEBUG=1 php bin/console cache:warmup --env=test
bin/phpstan analyse -c plugins/LidmoWhatsAppBundle/phpstan.neon.dist plugins/LidmoWhatsAppBundle

# code style
bin/php-cs-fixer fix --config=plugins/LidmoWhatsAppBundle/.php-cs-fixer.dist.php --dry-run --diff
```

CI (`.github/workflows/ci.yml`) does exactly this on every push and pull request.

## Changelog

### 0.3.2

* Concurrent-reply lock now keys on the sender's canonical number (E.164) instead of the raw spelling. A Brazilian
  number reaching its first reply with and without the mobile `9` at the same moment can no longer create a duplicate
  contact, because both spellings now contend on one lock.

### 0.3.1

* Fixed the plugin configuration form failing to build under the isolated test harness (and hardened it for any
  environment without Mautic's `tooltip` form extension): the *Hard-bounce error codes* hint now uses the
  Symfony-core `help` option instead of `tooltip`, and its `e.g. 131026` placeholder is no longer dropped.

### 0.3.0 — review round 2

* **Webhook signature hardening (breaking).** The inbound webhook now requires the timestamp-bound
  `X-Lidmo-Signature` header (HMAC-SHA256 over `"<timestamp>.<raw body>"`, 300-second freshness window) and
  deduplicates events by their signed `id`. The legacy body-only `X-Lidmo-Signature-256` header is no longer
  accepted — there is no fallback. The connected `lidmo-bsp` must emit the new header. See
  [Upgrading to 0.3.0](#upgrading-to-030).
* **Concurrency-safe contact creation.** Resolving an unknown sender now acquires a per-sender MySQL `GET_LOCK`
  before creating a contact; if the lock cannot be acquired the delivery is retried rather than racing to create
  duplicate contacts.
* **Hard-bounce suppression is now opt-in.** The *Hard-bounce error codes* field is empty by default; Do Not Contact
  is applied only for codes you explicitly configure. A failed send is still always recorded on the stat.
* **Unknown-contact creation defaults to No.** An untouched configuration form no longer turns contact creation on by
  accident.
* Added admin-visible help/tooltips for the suppression and contact-creation settings, and expanded upgrade/README
  documentation.

### 0.2.0 — marketplace review hardening

* Addressed the Mautic marketplace review feedback (allowlist submission hardening).

### 0.1.0 — first public release

* First public release: outbound WhatsApp channel for Mautic 7.3, inbound replies, delivery/status handling,
  template catalog and media download.

## License

GNU General Public License v3.0 or later (GPL-3.0-or-later), matching Mautic core. See [LICENSE](LICENSE) and [NOTICE](NOTICE).
