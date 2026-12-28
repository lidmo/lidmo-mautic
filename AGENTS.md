# lidmo-mautic — Contexto do Repositório

> Plugin nativo do **Mautic 7 LTS** (`lidmo/mautic-whatsapp`, GPL-3.0-or-later,
> PHP ≥8.2, diretório `LidmoWhatsAppBundle`). Zero mudança no `lidmo-bsp`.

## Estado real (2026-12-22)

- **`main`, tag `v0.2.0`** (review hardening mergeado, matriz CI **Mautic 7.0.0
  + 7.3** verde).
- **Distribuição:** publicado no Packagist (`lidmo/mautic-whatsapp`); **aguarda
  merge do PR #27** em `mautic/marketplace-allowlist` (os 6 pontos do mantenedor
  foram resolvidos em `v0.2.0`).
- **Drift conhecido no `README.md`:** a seção `v1 limits` (e o default de criação
  de contato) ainda descrevem comportamentos da `v0.1.0`. Em `v0.2.0` já existem:
  bearer restrito à origem BSP (`max_redirects=0`), cap/allowlist de mídia
  inbound, bloqueio quando despublicado, hard-bounce configurável (default
  `{131026}`), criação de contato opt-in (default OFF) com lock `GET_LOCK` e
  keywords de opt-out.

## Contrato com o `lidmo-bsp`

- Envio: ação de campanha `Send WhatsApp template` (`client_reference`:
  `lidmo-mautic:log_<id>`).
- Webhook assinado (`X-Lidmo-Signature: t=…,v1=…`, HMAC-SHA256 sobre
  `<t>.<raw body>`, sem fallback body-only; dedup pelo `id` do corpo):
  `message.received`, `message.status`.
- Decisão de campanha `Replies to WhatsApp` (wildcard) + DNC canal WhatsApp.
- Housekeeping: `php bin/console lidmo:whatsapp:sweep-pending --hours=24`.

## Desenvolvimento (dentro de checkout Mautic 7.x)

```bash
php -d memory_limit=2G bin/phpunit --configuration app/phpunit.xml.dist --testsuite "Plugin tests" --filter 'MauticPlugin\\LidmoWhatsAppBundle' --no-coverage
APP_DEBUG=1 php bin/console cache:warmup --env=test
bin/phpstan analyse -c plugins/LidmoWhatsAppBundle/phpstan.neon.dist plugins/LidmoWhatsAppBundle
bin/php-cs-fixer fix --config=plugins/LidmoWhatsAppBundle/.php-cs-fixer.dist.php --dry-run --diff
```

## Manutenção

- Em nova release ou atualização do PR #27, atualize
  `../lidmo-bsp/docs/delivery-plan.md` (§16) e
  `../lidmo-bsp/docs/integration-channels-map.md`.
- `CLAUDE.md` contém apenas `@AGENTS.md`; edite sempre este arquivo.
