# GasFlow development shortcuts. Run "make" to list them.

DC   := docker compose --profile dev
PROD := docker compose -f compose.prod.yaml
# The owner's sealed license signing keys: outside the project, never committed.
LICENSE_KEYS ?= $(HOME)/.config/gasflow/license-keys
APP  := $(DC) exec app
SECRETS := DB_SUPERUSER_PASSWORD DB_OWNER_PASSWORD DB_APP_PASSWORD DB_OPERATOR_PASSWORD DB_TEST_PASSWORD REDIS_PASSWORD

.DEFAULT_GOAL := help
.PHONY: help env setup build up down restart ps logs shell artisan composer npm \
        migrate fresh demo db-roles tinker test lint check psql redis-cli queue-restart geoip \
        license-keygen license \
        prod-env prod-up prod-ps prod-logs prod-artisan prod-admin prod-license backup backup-check backup-list \
        prod-restore prod-restore-env

help: ## List the available commands
	@grep -hE '^[a-z-]+:.*## ' $(MAKEFILE_LIST) | awk -F':.*## ' '{printf "  \033[36m%-14s\033[0m %s\n", $$1, $$2}'

env: ## Create .env from .env.example with random passwords and your user id
	@if [ -f .env ]; then echo ".env already exists, nothing changed"; exit 1; fi
	@cp .env.example .env
	@for v in $(SECRETS); do sed -i.bak "s|^$$v=$$|$$v=$$(openssl rand -hex 24)|" .env; done
	@sed -i.bak "s|^HOST_UID=.*|HOST_UID=$$(id -u)|; s|^HOST_GID=.*|HOST_GID=$$(id -g)|" .env
	@rm -f .env.bak
	@echo ".env created"

setup: ## First run: env, images, containers, dependencies, app key, migrations
	@[ -f .env ] || $(MAKE) --no-print-directory env
	$(DC) build
	$(DC) up -d
	$(APP) composer install
	@grep -q '^APP_KEY=$$' .env && $(APP) php artisan key:generate || true
	$(APP) php artisan migrate --database=pgsql_migrations
	$(APP) php artisan audit:change-log-partitions
	@echo "GasFlow is running on http://localhost:$$(grep '^APP_PORT=' .env | cut -d= -f2)"

build: ## Build the images
	$(DC) build

up: ## Start every service (including Vite and Mailpit)
	$(DC) up -d

down: ## Stop and remove the containers (data volumes are kept)
	$(DC) down

restart: ## Restart every service
	$(DC) restart

ps: ## Show the service status
	$(DC) ps

logs: ## Follow logs (one service: make logs s=queue-default)
	$(DC) logs -f --tail=100 $(s)

shell: ## Open a shell in the app container
	$(APP) sh

artisan: ## Run artisan (make artisan a="route:list")
	$(APP) php artisan $(a)

composer: ## Run composer (make composer a="require vendor/package")
	$(APP) composer $(a)

npm: ## Run npm in the node container (make npm a="run build")
	$(DC) exec node npm $(a)

migrate: ## Run the database migrations (as the owner role) and prepare the trail partitions
	$(APP) php artisan migrate --database=pgsql_migrations
	$(APP) php artisan audit:change-log-partitions

fresh: ## Drop every table and migrate again (development only)
	$(APP) php artisan migrate:fresh --database=pgsql_migrations
	$(APP) php artisan audit:change-log-partitions

demo: fresh ## Fresh database with demo data (development only; see database/seeders/DemoSeeder.php)
	$(APP) php artisan db:seed

db-roles: ## Create or update the integrity and test database roles on an existing volume
	$(DC) up -d --wait postgres
	$(DC) exec -T postgres sh /docker-entrypoint-initdb.d/02-gasflow-rls-roles.sh

tinker: ## Open tinker
	$(APP) php artisan tinker

test: ## PHP checks: Pint, PHPStan and the test suite
	$(APP) composer test

lint: ## Format PHP code with Pint
	$(APP) vendor/bin/pint --parallel

check: ## Frontend lint, format and type checks
	$(DC) exec node npm run check
	$(DC) exec node npm run types:check

psql: ## Open psql on the app database as the superuser
	$(DC) exec postgres psql -U postgres -d $$(grep '^DB_DATABASE=' .env | cut -d= -f2)

redis-cli: ## Open redis-cli
	$(DC) exec redis redis-cli

queue-restart: ## Restart the queue workers after code changes
	$(APP) php artisan queue:restart

geoip: ## Download the DB-IP City Lite database (IP → city lookups)
	$(APP) php artisan audit:geoip-update

license-keygen: ## Create a license signing key (make license-keygen a="--id=kdev-2026")
	@mkdir -p $(LICENSE_KEYS) && chmod 700 $(LICENSE_KEYS)
	$(DC) run --rm --no-deps -v $(LICENSE_KEYS):/license-keys app php artisan license:keygen --dir=/license-keys $(a)

license: ## Sign a license (make license a="--licensee='Your name' --days=30")
	$(DC) run --rm --no-deps -v $(LICENSE_KEYS):/license-keys:ro app php artisan license:issue --keys=/license-keys $(a)

# A server (docs/server.md)

prod-env: ## Server: create .env for a domain (make prod-env d=gas.example.com)
	@[ -n "$(d)" ] || { echo "name the domain: make prod-env d=gas.example.com"; exit 1; }
	@$(MAKE) --no-print-directory env
	@sed -i.bak "s|^APP_ENV=.*|APP_ENV=production|; s|^APP_DEBUG=.*|APP_DEBUG=false|; s|^APP_URL=.*|APP_URL=https://$(d)|; \
		s|^APP_KEY=.*|APP_KEY=base64:$$(openssl rand -base64 32)|; s|^LOG_STACK=.*|LOG_STACK=json|; s|^LOG_LEVEL=.*|LOG_LEVEL=info|; \
		s|^SITE_ADDRESS=.*|SITE_ADDRESS=$(d)|; s|^BACKUP_PASSPHRASE=.*|BACKUP_PASSPHRASE=$$(openssl rand -hex 24)|; \
		s|^MAIL_HOST=.*|MAIL_HOST=|; s|^DB_OPERATOR_PASSWORD=.*|DB_OPERATOR_PASSWORD=|; s|^DB_TEST_PASSWORD=.*|DB_TEST_PASSWORD=|; \
		s|^SESSION_DOMAIN=.*|SESSION_DOMAIN=null\nSESSION_SECURE_COOKIE=true|" .env
	@rm -f .env.bak && chmod 600 .env
	@echo "Now set MAIL_* and BACKUP_OFFSITE in .env, and keep a copy of BACKUP_PASSPHRASE away from this server."

prod-up: ## Server: build, back up, migrate and start; also for a new version
	$(PROD) build app nginx backup
	$(PROD) up -d --wait postgres redis
	$(PROD) run --rm backup backup run
	$(PROD) stop app queue-default queue-critical scheduler
	$(PROD) run --rm migrate
	$(PROD) up -d --remove-orphans
	$(PROD) up -d --wait caddy
	$(PROD) run --rm backup backup first

prod-ps: ## Server: show the service status
	$(PROD) ps

prod-logs: ## Server: follow logs (make prod-logs s=app)
	$(PROD) logs -f --tail=100 $(s)

prod-artisan: ## Server: run artisan (make prod-artisan a="about")
	$(PROD) exec app php artisan $(a)

prod-admin: ## Server: create the first platform super admin (make prod-admin e=you@example.com n="Your name")
	$(PROD) run --rm migrate php artisan identity:create-super-admin $(e) --name="$(n)"

prod-license: ## Server: install a license file (make prod-license f=license.json)
	$(PROD) exec -T app sh -c 'cat > storage/app/license/license.json' < $(f)

backup: ## Server: back up now
	$(PROD) run --rm backup backup run

backup-check: ## Server: prove that the latest backup can be restored
	$(PROD) run --rm backup backup check

backup-list: ## Server: list the backups (make backup-list from=offsite)
	$(PROD) run --rm --no-deps backup backup list $(from)

prod-restore: ## Server: put a backup back (make prod-restore from=offsite id=1a2b3c4d)
	@printf "This replaces the data of this server with a backup. Type RESTORE: "; read answer; [ "$$answer" = RESTORE ]
	$(PROD) up -d --wait postgres redis
	$(PROD) stop app queue-default queue-critical scheduler
	$(PROD) run --rm backup backup restore $(or $(from),local) $(or $(id),latest)
	$(PROD) exec -T redis redis-cli FLUSHALL
	$(PROD) run --rm migrate
	$(PROD) up -d --remove-orphans
	$(PROD) up -d --wait caddy
	$(PROD) run --rm backup backup run

prod-restore-env: ## New server: take the .env of a backup (make prod-restore-env from=offsite)
	$(PROD) build backup
	$(PROD) run --rm --no-deps -T backup backup env $(or $(from),local) $(or $(id),latest) > .env.restored
	@chmod 600 .env.restored && mv .env.restored .env && echo "Restored .env. Now run: make prod-restore from=$(or $(from),local)"
