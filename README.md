# Cortex

A personal system for finances, tasks, habits, studies, goals and career, built as an installable, offline-capable web app (PWA).

> **Status:** project scaffold. No product features or screens yet.

**Stack:** Laravel API · Nuxt (Vue, TypeScript, PWA) · PostgreSQL 18 · Docker Compose

## Run the demo

Requirement: Docker with a recent Docker Compose.

```bash
git clone https://github.com/joaogabriel700/cortex.git
cd cortex
docker compose up
```

Open <http://localhost:8080>. API health check: <http://localhost:8080/api/health>.

No `.env` file is needed: random secrets are created on the first run and kept in Docker volumes. The demo listens on `127.0.0.1` only. A demo account with sample data will arrive with the first module.

`docker compose down -v` removes the demo **and deletes all its data**.

## Development

Keep the repository in the Linux file system when using WSL 2 (not under `/mnt/c`).

| Command | What it does |
|---|---|
| `make dev` | Hot reload: web on <http://localhost:3000>, mail catcher on <http://localhost:8025>, PostgreSQL on `127.0.0.1:5432` |
| `make migrate` / `make migrate-status` | Run or list migrations as `app_owner`. The `api` container cannot, on purpose |
| `make test` | API tests (Pest on PostgreSQL 18) and web type check and tests (Vitest) |
| `make demo` / `make down` | Start or stop the demo |

Other commands run inside the API container, for example `docker compose -f compose.yaml -f compose.dev.yaml exec api php artisan make:controller Name`.

If port 5432 is taken by another project, set `DEV_DB_PORT` (for example `DEV_DB_PORT=5433 make dev`).

After changing `composer.lock` or `package-lock.json` in development, install the new dependencies in the running containers (`composer install`, `npm ci`), because the dependency volumes are not rebuilt automatically.

## Git workflow

| Branch | Role |
|---|---|
| `main` | Stable version. Changes arrive only through a pull request from `develop` |
| `develop` | Integration branch. Feature pull requests target it |
| `feature/*`, `fix/*` | Short-lived branches created from `develop` |

1. Branch from `develop` and open a pull request back into `develop`.
2. To publish a version, open a pull request from `develop` into `main`.
3. Merge `develop` into `main` with a merge commit, not a squash, so the two branches do not drift apart.
4. An urgent fix may branch from `main`; merge it back into `develop` as well.

CI runs on pull requests and pushes for both branches.

## Layout

| Path | Content |
|---|---|
| `api/` | Laravel API (Sanctum, Pest) |
| `web/` | Nuxt single-page PWA (pt-BR and English), served by Caddy |
| `docker/` | PostgreSQL bootstrap script |
| `docs/` | Operations notes |
| `compose*.yaml` | Demo, development, test and production setups |

## Services and database roles

`web` serves the app and forwards `/api` and `/sanctum` to `api`. `worker` runs the queue, `scheduler` runs scheduled tasks and `migrate` applies migrations before they start. All PHP services use the same image.

The PostgreSQL superuser is used only to bootstrap the database. The API and the worker connect as `app_runtime` (no superuser, no `BYPASSRLS`), migrations run as `app_owner`, and only the scheduler also gets the `app_maintenance` credentials. The API refuses to start with a role that could bypass row level security.

The bootstrap script runs only on an empty database volume.

## Security at the edge

Caddy sends the security headers, `Cache-Control: no-store` on `/api` and `/sanctum`, no CORS, and per-route request body limits (21 MiB restore, 6 MiB import upload, 1 MiB sync, 512 KiB import confirmation, 64 KiB otherwise). The app's Content-Security-Policy is generated at build time with the hashes of Nuxt's inline scripts; `CSP_HEADER=Content-Security-Policy-Report-Only` switches it to report only. `/up` is internal to the containers. The development server on port 3000 does not apply these edge rules.

## Hosting

Hosting is not decided yet. The image keeps no state that must survive on local disk when `FILESYSTEM_DISK=s3`; sessions, cache and queue live in PostgreSQL. For hosts without always-on processes, the `tick` command runs the due recurring tasks and drains the queue once. It catches up on late or missed triggers, so register business tasks in `RecurringTaskServiceProvider`, not with `Schedule::`. If the host can only call HTTP, set `TICK_SECRET` (or `CRON_SECRET`), 32 characters or more, and send `POST /api/internal/tick` with `Authorization: Bearer <secret>`. Without a secret the endpoint returns 404.

Production on a single server uses `compose.prod.yaml` and `.env.example`. Read [backup and log retention](docs/backup-and-retention.md) before storing real data.

---

## Resumo em português

O Cortex é um sistema pessoal (finanças, tarefas, hábitos, estudos, objetivos e carreira) instalável como PWA e preparado para uso offline. Por enquanto existe só a estrutura do projeto.

Para rodar a demo, com Docker instalado:

```bash
docker compose up
```

Abra <http://localhost:8080>. Não é preciso criar `.env`: os segredos são gerados na primeira execução. Para desenvolver com recarga automática use `make dev`; para os testes, `make test`. Atenção: `docker compose down -v` apaga todos os dados da demo.

## User accounts

There is no public sign up. With the stack running, create your account in a terminal
(the password is asked in a hidden prompt, 12 to 72 characters):

```sh
docker compose exec api php artisan cortex:user:create
docker compose exec api php artisan cortex:user:reset-password you@example.com
```

In development, add `-f compose.yaml -f compose.dev.yaml` after `docker compose`.
Resetting a password signs the account out of every device.

## Dados reais (uso local)

A demo e o desenvolvimento são recriados com frequência. Seus dados de verdade ficam em uma pilha separada, `cortex-real`, em <http://localhost:8090>, acessível só neste computador. Ela tem containers, imagens e volumes próprios, e nenhum comando do projeto apaga esses dados. Só você deve rodar os comandos `make real-*`.

**Instalar** (uma vez, no WSL, com o Docker ligado). Use um clone separado do de desenvolvimento, em uma branch que já tenha `scripts/real.sh` e que você já revisou:

```bash
git clone git@github.com:joaogabriel700/cortex.git ~/cortex-real
cd ~/cortex-real            # git switch <branch>, se necessário
make real-install           # pede que você digite "instalar"
```

**Criar seu usuário** (a senha é digitada sem aparecer, de 12 a 72 caracteres):

```bash
make real-user
make real-reset-password EMAIL=voce@exemplo.com   # se esquecer a senha
```

**Dia a dia:** `make real-start`, `make real-stop`, `make real-status`.

**Backup:** `make real-backup` grava um `pg_dump` em `~/cortex-backups/cortex-real/` (pasta `700`, arquivos `600`). O script recusa pastas em `/mnt` (disco do Windows e OneDrive) ou dentro de um repositório. O arquivo tem todos os seus dados e os hashes de senha e **não é criptografado**: não o envie para nuvem. Não há backup automático. A cópia fica no mesmo disco virtual do WSL: ela protege contra erro e atualização ruim, não contra perda do computador ou da distro. O backup cobre o banco; arquivos temporários de importação não entram. Pela [política de retenção](docs/backup-and-retention.md), apague manualmente cópias com mais de 30 dias.

**Restaurar** (o app fica fora do ar por alguns instantes):

```bash
ls ~/cortex-backups/cortex-real/
make real-restore FILE=~/cortex-backups/cortex-real/ARQUIVO.dump   # pede que você digite "restaurar"
```

Antes de restaurar, o script faz uma cópia do estado atual. O banco anterior é renomeado para `cortex_before_<data>`, não apagado. Se o backup for mais antigo que o código, as migrations pendentes são aplicadas.

**Atualizar** (só quando você quiser):

```bash
cd ~/cortex-real && make real-update
```

O comando para o app, faz o backup, executa `git pull --ff-only` na branch atual, reconstrói, aplica as migrations e sobe. Ele só termina com `pronto` se tudo der certo.

- Se o backup, o `git pull` ou o build falhar, as imagens em uso não mudam e nenhuma migration roda. `make real-start` volta para a versão anterior.
- Se falhar ao subir (por exemplo, numa migration), a atualização **não** está pronta e o app pode ficar parado. Anote o caminho do backup mostrado e volte para a versão anterior.

**Voltar para a versão anterior** (voltar o código não desfaz migrations, por isso o banco também é restaurado). O que foi registrado depois do backup `antes-de-atualizar` não volta:

```bash
cd ~/cortex-real
git log --oneline -5                 # escolha o commit em que o app funcionava
git switch --detach <commit>
make real-rebuild                    # faz outro backup e reconstrói; não sobe o app
make real-restore FILE=~/cortex-backups/cortex-real/ARQUIVO-antes-de-atualizar.dump
```

Para atualizar de novo depois, volte à branch com `git switch <branch>`. Isso vale para versões que já têm `real-rebuild`.

**Reconectar um banco existente** (por exemplo, se você apagou a pasta `~/cortex-real`, mas os volumes continuam). `make real-install` recusa um volume com banco, porque aplicaria migrations sem backup. No clone novo:

```bash
echo cortex-real > .cortex-real
make real-update                     # faz o backup antes de construir e migrar
```

**Se as imagens sumirem** (`make real-start` reclama de `cortex-api:cortex-real` ou `cortex-web:cortex-real`, por exemplo com `No such image`): os dados continuam nos volumes. Com o Docker ligado e acesso à internet:

```bash
cd ~/cortex-real
make real-rebuild     # sobe só o banco, faz backup e reconstrói as imagens da versão do checkout
make real-start
```

Não use `make real-install` para isso.

**Cuidados:** não rode `docker system prune -a` com a pilha real instalada: com ela parada e os containers já removidos, ou se o comando remover containers parados, as imagens dela são apagadas. Também não rode `docker volume rm`, `docker volume prune -a` ou `docker system prune --volumes`, e não use "Reset to factory defaults" nem "Clean / Purge data" no Docker Desktop: isso apaga volumes. A demo (porta 8080) e a pilha real compartilham o cookie `XSRF-TOKEN` do `localhost`; se um salvamento falhar logo depois de usar as duas, recarregue a página.
