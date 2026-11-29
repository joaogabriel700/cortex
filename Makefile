# Every call names its project, so COMPOSE_PROJECT_NAME cannot redirect it (above all `down -v`).
DEMO = docker compose -p cortex-demo -f compose.yaml
DEV  = HOST_UID=$(shell id -u) HOST_GID=$(shell id -g) docker compose -p cortex-dev -f compose.yaml -f compose.dev.yaml
TEST = docker compose -p cortex-test -f compose.yaml -f compose.test.yaml
# Real data: separate checkout, run by the owner only. There is no target that deletes it.
REAL = ./scripts/real.sh

.PHONY: help demo down reset dev dev-down migrate migrate-status test test-api test-web logs real-install real-start real-stop real-status real-user real-reset-password real-backup real-restore real-update real-rebuild

help: ## List the available targets
	@grep -E '^[a-z-]+:.*##' $(MAKEFILE_LIST) | sed -E 's/:.*## /\t/'

demo: ## Build and start the local demo on http://localhost:8080
	$(DEMO) up -d --build --wait

down: ## Stop the demo (data is kept)
	$(DEMO) down

reset: ## Stop the demo and DELETE all demo data
	$(DEMO) down -v

dev: ## Development with hot reload on http://localhost:3000
	$(DEV) up --build

dev-down: ## Stop development (data is kept)
	$(DEV) down

migrate: ## Run pending migrations in development (as app_owner)
	$(DEV) run --rm migrate

migrate-status: ## Show migration status in development (as app_owner)
	$(DEV) run --rm migrate php artisan migrate:status

test: test-api test-web ## Run all tests

test-api: ## Pest against a real PostgreSQL (isolated project)
	$(TEST) build api-test
	$(TEST) run --rm api-test; status=$$?; $(TEST) down -v; exit $$status

test-web: ## Type check and Vitest
	docker build --target test -t cortex-web:test ./web
	docker run --rm cortex-web:test sh -c "npm run typecheck && npm run test"

logs: ## Follow the demo logs
	$(DEMO) logs -f

real-install: ## REAL DATA: create the stack (separate checkout)
	$(REAL) install

real-start: ## REAL DATA: start
	$(REAL) start

real-stop: ## REAL DATA: stop (everything is kept)
	$(REAL) stop

real-status: ## REAL DATA: show containers
	$(REAL) status

real-user: ## REAL DATA: create your user
	$(REAL) user

real-reset-password: ## REAL DATA: reset a password (EMAIL=...)
	$(REAL) reset-password "$(EMAIL)"

real-backup: ## REAL DATA: back up the database
	$(REAL) backup

real-restore: ## REAL DATA: restore a backup (FILE=...)
	$(REAL) restore "$(FILE)"

real-update: ## REAL DATA: back up, pull and apply a new version
	$(REAL) update

real-rebuild: ## REAL DATA: back up and rebuild the checked-out version (rollback)
	$(REAL) rebuild
