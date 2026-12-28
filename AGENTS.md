# lidmo-mautic — Contexto do Repositório

> Plugin nativo do **Mautic 7 LTS** (`lidmo/mautic-whatsapp`, GPL-3.0-or-later,
> PHP ≥8.2, diretório `LidmoWhatsAppBundle`). Zero mudança no `lidmo-bsp`.

## Estado real (2026-12-28)

- **`main`, tag `v0.3.2`** (review round 2 + hotfix do form de config + lock de
  contato chaveado na forma canônica do número; matriz CI **Mautic 7.0.0 + 7.3** verde).
- **Distribuição:** publicado no Packagist (`lidmo/mautic-whatsapp`); **aguarda
  merge do PR #27** em `mautic/marketplace-allowlist` (os 6 pontos do mantenedor
  foram resolvidos em `v0.2.0`).
- **`0.3.0` (review round 2)** entregue: webhook exige `X-Lidmo-Signature`
  (sem fallback body-only) com dedup pelo `id` do corpo; criação de contato
  desconhecido com lock `GET_LOCK` (retry em contenção); DNC por hard-bounce
  opt-in (**vazio por padrão**); criação de contato opt-in (default OFF);
  keywords de opt-out (vazias por padrão). Mantém de `v0.2.0`: bearer restrito
  à origem BSP (`max_redirects=0`), cap (32 MiB)/allowlist de mídia inbound,
  bloqueio quando despublicado.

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
