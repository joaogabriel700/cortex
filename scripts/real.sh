#!/usr/bin/env bash
# Manages the stack that holds the owner's real data. Only the owner runs this, from a separate
# checkout (for example ~/cortex-real). There is deliberately no command that deletes data.
#
# Overrides, meant for throwaway tests: CORTEX_REAL_PROJECT (cortex-real or cortex-rt-*),
# CORTEX_REAL_PORT, CORTEX_BACKUP_DIR.
set -euo pipefail
# Bash drops `set -e` inside $(...) unless told otherwise, and inside any function called on
# the left of `||` no matter what. Steps whose failure matters are checked explicitly.
shopt -s inherit_errexit
umask 077
export LC_ALL=C
# Used only by build() for its temporary tag: a value inherited from the shell would make
# every command run other images.
unset CORTEX_REAL_TAG

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd -P)"
export CORTEX_REAL_PROJECT="${CORTEX_REAL_PROJECT:-cortex-real}"
export CORTEX_REAL_PORT="${CORTEX_REAL_PORT:-8090}"
BACKUP_DIR="${CORTEX_BACKUP_DIR:-$HOME/cortex-backups/$CORTEX_REAL_PROJECT}"
MARKER="$ROOT/.cortex-real"
VOLUMES=(db_data app_files secrets_runtime secrets_owner secrets_maintenance secrets_superuser)
APP_SERVICES=(web api worker scheduler)

die() { echo "erro: $*" >&2; exit 1; }
say() { echo "== $*"; }

case "$CORTEX_REAL_PROJECT" in
    cortex-real | cortex-rt-*) ;;
    *) die "CORTEX_REAL_PROJECT deve ser cortex-real ou cortex-rt-*" ;;
esac
[[ "$CORTEX_REAL_PORT" =~ ^[0-9]+$ ]] || die "CORTEX_REAL_PORT invalida"
case "$CORTEX_REAL_PORT" in 8080 | 3000) die "a porta $CORTEX_REAL_PORT pertence a demo ou ao desenvolvimento" ;; esac

# -p and -f are explicit, so COMPOSE_PROJECT_NAME or COMPOSE_FILE cannot redirect a command.
dc() {
    docker compose -p "$CORTEX_REAL_PROJECT" --project-directory "$ROOT" \
        -f "$ROOT/compose.yaml" -f "$ROOT/compose.real.yaml" "$@"
}

# psql and pg tools run inside the database container (local socket, bootstrap superuser).
pg() { dc exec -T db "$@"; }
sql() { pg psql -X -v ON_ERROR_STOP=1 -U postgres -d "$1" -Atqc "$2" </dev/null; }

require_installed() {
    [ -f "$MARKER" ] || die "este checkout nao e o da pilha real (falta .cortex-real). Veja o README."
    [ "$(cat "$MARKER")" = "$CORTEX_REAL_PROJECT" ] || die "este checkout pertence a outro projeto: $(cat "$MARKER")"
    docker volume inspect "${CORTEX_REAL_PROJECT}_db_data" >/dev/null 2>&1 \
        || die "o volume do banco nao existe. Nada foi criado; verifique o Docker antes de continuar."
}

prepare_backup_dir() {
    local resolved
    resolved="$(realpath -m "$BACKUP_DIR")"
    case "$resolved/" in
        /mnt/*) die "backup em /mnt (disco do Windows, possivelmente OneDrive) nao e permitido: $resolved" ;;
        "$ROOT"/*) die "o backup deve ficar fora do repositorio: $resolved" ;;
    esac
    mkdir -p "$resolved" || die "nao foi possivel criar a pasta de backup: $resolved"
    if git -C "$resolved" rev-parse --is-inside-work-tree >/dev/null 2>&1; then
        die "o backup nao pode ficar dentro de um repositorio git: $resolved"
    fi
    chmod 700 "$resolved" || die "nao foi possivel restringir a pasta de backup: $resolved"
    BACKUP_DIR="$resolved"
}

# --no-deps: the only dependency is the one-shot secrets job, which needs the API image. Backup
# and rebuild must keep working when the images are gone; the secrets already exist in volumes.
start_db() { dc up -d --no-deps --wait --wait-timeout 180 db >/dev/null || die "o banco nao subiu"; }

# Reads the whole archive and decompresses every table: `--list` would accept a truncated file.
readable_dump() { pg pg_restore --file=/dev/null <"$1"; }

# Prints the path of the new backup on stdout; messages go to stderr.
backup() {
    local label="${1:-manual}" file
    prepare_backup_dir
    start_db >&2
    file="$BACKUP_DIR/cortex-$(date -u +%Y%m%dT%H%M%SZ)-$label.dump"
    [ ! -e "$file" ] || die "ja existe: $file"
    pg pg_dump -U postgres -d cortex --format=custom </dev/null >"$file.partial" \
        || { rm -f "$file.partial"; die "pg_dump falhou; nenhum backup foi gravado"; }
    # A backup only counts if all of it can be read back.
    readable_dump "$file.partial" >&2 \
        || { rm -f "$file.partial"; die "o arquivo gerado nao e um backup legivel"; }
    chmod 600 "$file.partial" || die "nao foi possivel restringir o backup: $file.partial"
    mv "$file.partial" "$file" || die "nao foi possivel gravar o backup: $file"
    echo "$file"
}

# Builds under a temporary tag and replaces the images in use only if both builds succeed, so a
# failed build never leaves a new image for the next `start` to run its migrations.
build() {
    local next="$CORTEX_REAL_PROJECT-next" image
    say "construindo as imagens"
    if ! CORTEX_REAL_TAG="$next" dc build api web; then
        docker image rm "cortex-api:$next" "cortex-web:$next" >/dev/null 2>&1 || true
        return 1
    fi
    # From here on the images in use change, so a failure must not be reported as "unchanged".
    for image in cortex-api cortex-web; do
        docker tag "$image:$next" "$image:$CORTEX_REAL_PROJECT" \
            || die "falha ao trocar as imagens: parte delas pode ja ser a versao nova. NAO rode \
make real-start; rode make real-rebuild, que faz backup e reconstroi as duas."
    done
    # Leftover temporary tags are harmless: warn, the build itself succeeded.
    for image in cortex-api cortex-web; do
        docker image rm "$image:$next" >/dev/null \
            || echo "aviso: a etiqueta temporaria $image:$next nao foi removida" >&2
    done
}

up() {
    dc up -d --no-build --wait --wait-timeout 300 || return 1
    say "pronto em http://localhost:$CORTEX_REAL_PORT"
}

stop_app() { dc stop "${APP_SERVICES[@]}" >/dev/null || die "nao foi possivel parar o app; nada foi alterado"; }

# Prints "data" when the database volume already holds a PostgreSQL cluster, else "empty".
# Call it as state="$(database_state)": a failed inspection then stops the script.
database_state() {
    local volume="${CORTEX_REAL_PROJECT}_db_data" found names
    names="$(docker volume ls --format '{{.Name}}')" || die "nao foi possivel listar os volumes"
    if ! grep -qxF "$volume" <<<"$names"; then echo empty; return 0; fi
    found="$(docker run --rm --network none -v "$volume:/v:ro" postgres:18.7-trixie \
        find /v -name PG_VERSION -print -quit)" || die "nao foi possivel inspecionar o volume $volume"
    if [ -n "$found" ]; then echo data; else echo empty; fi
}

cmd_install() {
    if [ -f "$MARKER" ]; then die "ja instalado neste checkout; use start ou update"; fi
    [ ! -d "$ROOT/api/vendor" ] && [ ! -d "$ROOT/web/node_modules" ] \
        || die "este parece ser um checkout de desenvolvimento. Instale a partir de um clone separado."
    cat <<EOF
Isto cria a pilha de DADOS REAIS:
  projeto:  $CORTEX_REAL_PROJECT
  endereco: http://localhost:$CORTEX_REAL_PORT (somente neste computador)
  codigo:   $ROOT
  backups:  $BACKUP_DIR
EOF
    local answer=""
    read -r -p 'Digite "instalar" para continuar: ' answer || true
    [ "$answer" = "instalar" ] || die "cancelado"
    prepare_backup_dir
    local v state
    state="$(database_state)"
    [ "$state" = empty ] || die "o volume ${CORTEX_REAL_PROJECT}_db_data ja tem um banco. Nada foi alterado: \
instalar rodaria migrations sem backup. Veja o README, \"Reconectar um banco existente\"."
    # Nothing is created before the build works, so a failed install can simply be repeated.
    build || die "o build falhou; nenhum volume foi criado. Corrija e rode make real-install de novo."
    for v in "${VOLUMES[@]}"; do
        if docker volume inspect "${CORTEX_REAL_PROJECT}_$v" >/dev/null 2>&1; then
            say "volume ja existe e sera reaproveitado: ${CORTEX_REAL_PROJECT}_$v"
        else
            docker volume create --label cortex.real-data=true "${CORTEX_REAL_PROJECT}_$v" >/dev/null
        fi
    done
    echo "$CORTEX_REAL_PROJECT" >"$MARKER"
    # api, worker and scheduler share app_files. Started together on an empty volume, they race
    # while Docker copies the image content into it ("file exists"): fill it with one container.
    dc run --rm --no-deps -T --entrypoint true api </dev/null \
        || die "nao foi possivel preparar o volume de arquivos. Rode make real-start."
    up || die "a instalacao nao terminou de subir. Veja o erro acima e rode make real-start."
    say "crie seu usuario com: make real-user"
}

cmd_start() { require_installed; up; }

# `stop`, not `down`: the containers stay, so the volumes never look unused to a prune.
cmd_stop() { require_installed; dc stop; }

cmd_status() { require_installed; dc ps -a; }

cmd_user() { require_installed; dc exec api php artisan cortex:user:create; }

cmd_reset_password() {
    require_installed
    [ -n "${1:-}" ] || die "informe o e-mail"
    dc exec api php artisan cortex:user:reset-password "$1"
}

cmd_backup() {
    require_installed
    local file
    file="$(backup "${1:-manual}")"
    say "backup gravado: $file"
}

# The dump is loaded into a new database and only then swapped in. The previous database is
# renamed, never dropped.
cmd_restore() {
    require_installed
    local file="${1:-}" answer="" stamp safety
    [ -n "$file" ] && [ -f "$file" ] || die "informe um arquivo de backup existente"
    file="$(realpath "$file")"
    start_db
    readable_dump "$file" || die "arquivo de backup ilegivel ou incompleto: $file"
    echo "Restaurar $file em $CORTEX_REAL_PROJECT. O banco atual sera guardado com outro nome."
    read -r -p 'Digite "restaurar" para continuar: ' answer || true
    [ "$answer" = "restaurar" ] || die "cancelado"

    stamp="$(date -u +%Y%m%d%H%M%S)"
    stop_app
    safety="$(backup antes-de-restaurar)" \
        || die "sem backup do estado atual, nada foi restaurado. Rode make real-start para voltar."
    say "copia do estado atual: $safety"

    # Same database-level rules as docker/postgres/init/01-roles.sh (a dump does not carry them).
    pg psql -X -v ON_ERROR_STOP=1 -U postgres -d postgres -q <<SQL
CREATE DATABASE cortex_restore_$stamp OWNER app_owner TEMPLATE template0;
REVOKE ALL ON DATABASE cortex_restore_$stamp FROM PUBLIC;
REVOKE TEMPORARY ON DATABASE cortex_restore_$stamp FROM app_owner, app_auth, app_runtime, app_maintenance;
GRANT CONNECT ON DATABASE cortex_restore_$stamp TO app_runtime, app_maintenance;
SQL
    pg pg_restore -U postgres -d "cortex_restore_$stamp" --exit-on-error --single-transaction <"$file" \
        || die "a restauracao falhou. O banco atual nao foi alterado. Rode 'make real-start' para voltar."
    sql "cortex_restore_$stamp" 'REVOKE CREATE ON SCHEMA public FROM PUBLIC'
    [ "$(sql "cortex_restore_$stamp" "SELECT count(*) > 0 FROM migrations")" = "t" ] \
        || die "o backup nao tem o historico de migrations. O banco atual nao foi alterado."

    pg psql -X -v ON_ERROR_STOP=1 -U postgres -d postgres -q --single-transaction <<SQL
SELECT pg_terminate_backend(pid) FROM pg_stat_activity
 WHERE datname IN ('cortex', 'cortex_restore_$stamp') AND pid <> pg_backend_pid() \g /dev/null
ALTER DATABASE cortex RENAME TO cortex_before_$stamp;
ALTER DATABASE cortex_restore_$stamp RENAME TO cortex;
SQL
    say "banco restaurado; o anterior ficou como cortex_before_$stamp"
    # An older dump may need newer migrations: `up` runs the migrate service first.
    up || die "o banco foi restaurado, mas o app nao subiu. Copia do estado anterior: $safety"
}

cmd_update() {
    require_installed
    [ -z "$(git -C "$ROOT" status --porcelain)" ] || die "o checkout real tem alteracoes locais; nada foi atualizado"
    local file
    start_db
    # The app stops first, so nothing written after the backup can be lost in a rollback.
    stop_app
    file="$(backup antes-de-atualizar)" \
        || die "sem backup, nada foi atualizado. O app esta parado: rode make real-start para voltar."
    say "backup antes de atualizar: $file"
    git -C "$ROOT" pull --ff-only \
        || die "o git pull falhou. O app esta parado: rode make real-start para voltar. Backup: $file"
    # Run the rest from the freshly pulled version of this script.
    exec "$ROOT/scripts/real.sh" apply-update "$file"
}

cmd_apply_update() {
    require_installed
    [ -f "${1:-}" ] || die "apply-update so roda a partir de update, depois do backup"
    stop_app
    build || die "o build falhou; as imagens em uso nao mudaram e nenhuma migration rodou. \
make real-start volta para a versao anterior. Backup: $1"
    up || die "a atualizacao falhou ao subir (por exemplo, numa migration). NAO esta pronta. \
Backup anterior: $1 (veja o README, \"Voltar para a versao anterior\")"
}

# Rebuilds the images from the commit currently checked out. It does not migrate or start.
cmd_rebuild() {
    require_installed
    local file
    start_db
    stop_app
    file="$(backup antes-de-reconstruir)" || die "sem backup, nada foi reconstruido"
    say "backup antes de reconstruir: $file"
    build || die "o build falhou; as imagens em uso nao mudaram"
    say "imagens reconstruidas; o app esta parado"
}

main() {
    local command="${1:-}"
    [ $# -gt 0 ] && shift
    case "$command" in
        install) cmd_install ;;
        start) cmd_start ;;
        stop) cmd_stop ;;
        status) cmd_status ;;
        user) cmd_user ;;
        reset-password) cmd_reset_password "$@" ;;
        backup) cmd_backup "$@" ;;
        restore) cmd_restore "$@" ;;
        update) cmd_update ;;
        apply-update) cmd_apply_update "$@" ;;
        rebuild) cmd_rebuild ;;
        *) die "uso: scripts/real.sh install|start|stop|status|user|reset-password EMAIL|backup|restore ARQUIVO|update|rebuild" ;;
    esac
}

main "$@"; exit
