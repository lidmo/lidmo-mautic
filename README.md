# lidmo-mautic

Native WhatsApp channel for **Mautic 7.3 LTS** over the [Lidmo](https://lidmo.com.br) BSP API.

- **Send** approved WhatsApp templates from campaigns (`Send WhatsApp template` action), with per-contact
  parameter mapping (tokens such as `{contactfield=firstname}`) and header media.
- **Track** delivery: `sent` / `delivered` / `read` / `failed` statuses from Lidmo webhooks, stored per message.
- **React** to inbound replies with the `Replies to WhatsApp` campaign decision (wildcard pattern match).
- **Suppress** automatically on hard bounces (Do Not Contact, WhatsApp channel).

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

## Configure

Mautic -> Settings -> Plugins -> **Lidmo WhatsApp** -> Enabled (Published), then fill in:

| Field | Meaning |
|---|---|
| Lidmo API base URL | Base URL of the Lidmo BSP API |
| API key | Your Lidmo API key (stored encrypted by Mautic) |
| Asset "from" | WhatsApp number / sender id used for outbound messages and to scope inbound events |
| Default phone region | ISO country code (e.g. `BR`) used to normalise contact phone numbers to E.164 |
| Create a contact when a reply comes from an unknown sender | Yes (default) / No |
| Mautic public base URL | Public origin of this Mautic (e.g. `https://mautic.example.com`), used to register the webhook |

Saving a valid configuration registers (or updates) the webhook endpoint at Lidmo and stores its id and signing
secret automatically (`webhook_endpoint_id`, `webhook_secret` are managed by the plugin; do not edit them).

### Webhook URL

```
POST {public base URL}/whatsapp/lidmo/webhook
```

The endpoint is public (no Mautic login) and authenticated by the HMAC signature Lidmo attaches to each delivery;
unsigned or mismatching requests are rejected. Events handled: `message.received`, `message.status`. Deliveries are
de-duplicated, so retries are safe.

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

## Opt-out recipe (operator-built)

v1 does **not** ship automatic opt-out keyword handling. You build it with a campaign so you stay in control of the
words and the policy:

1. Create a campaign whose source is a segment of contacts that have received your WhatsApp messages (or "all contacts").
2. Add the decision **Replies to WhatsApp** and set the reply pattern to your opt-out words. Wildcards are allowed,
   e.g. `sair*` ; create one decision per word (`SAIR`, `STOP`, `PARAR`) or one per pattern you want to cover.
3. On the **Yes** branch of each decision, add the action **Add to Do Not Contact**, channel **WhatsApp**
   (optionally also remove from segments or send a confirmation template).
4. Publish the campaign. A contact that replies `SAIR` / `STOP` is added to Do Not Contact for WhatsApp, and the plugin
   will not send them further templates.

Test with a contact of your own before enabling it on a large segment.

## v1 limits

- Inbound replies are processed (decision fires, media stored) and a timeline log row is written, but the **reply
  timeline entry is not yet rendered** in the contact timeline UI.
- Hard-bounce Do Not Contact is **opt-in**: no error codes are suppressed by default. Configure the
  `hard_bounce_codes` list (e.g. `131026`) to enable automatic WhatsApp DNC; the codes must be confirmed against
  Meta semantics before relying on them for suppression.
- A status webhook that arrives **after the 24h stale sweep** has marked a message `stale` is not reconciled.
- Inbound media has **no size cap**.
- Labels and messages are **English-only**.
- **Opt-out is operator-built** (see recipe above); there is no built-in keyword handling.
- First reply from an unknown sender creates the contact without a lock; truly concurrent first replies can create
  duplicates.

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

## License

GNU General Public License v3.0 or later (GPL-3.0-or-later), matching Mautic core. See [LICENSE](LICENSE) and [NOTICE](NOTICE).
