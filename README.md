# Zunera backend

Laravel API for Zunera's personal finance app. It serves authentication, accounts, transactions, transfers, budgets, credit cards, goals, reports, notifications, and account data. The Vue client lives in [`zunera-frontend`](https://github.com/edersondev/zunera-frontend); feature specifications and API contracts live in [`zunera-specs`](https://github.com/edersondev/zunera-specs).

## Local setup

Requires Docker with Compose. The development stack runs PHP-FPM, Nginx, MySQL, a scheduler, an auth-mail queue worker, and Mailpit. Nginx serves the frontend build and API together at `http://localhost:8001`. Mailpit is bound to loopback at `http://localhost:8026`; its SMTP port is `127.0.0.1:1026`.

```bash
cp .env.example .env
cp docker/.env.example docker/.env
```

In `docker/.env`, add `MYSQL_DATABASE`, `MYSQL_USER`, `MYSQL_PASSWORD`, and `MYSQL_ROOT_PASSWORD` with local values. Compose reads these `MYSQL_*` names; the committed `docker/.env.example` currently lists `DB_*` names instead. In the root `.env`, set `APP_URL=http://localhost:8001`, `DB_CONNECTION=mysql`, and `DB_HOST=dbmysql`. Set `DB_DATABASE`, `DB_USERNAME`, and `DB_PASSWORD` to match the corresponding `MYSQL_*` values. For local auth mail, use the example's `MAIL_HOST=mailpit` and `MAIL_PORT=1025`; check the active `.env` before registering fixture accounts. Keep both `.env` files out of Git.

```bash
./start.sh
docker exec zunera-backend-app-1 composer install
docker exec zunera-backend-app-1 php artisan key:generate
docker exec zunera-backend-app-1 php artisan migrate --seed
```

`./start.sh` starts the main and test database services; `./stop.sh` stops the stack. The project root is mounted into the app container, so source edits do not require a rebuild.

Build the sibling frontend with `npm run build` so Nginx can serve `../zunera-frontend/dist`. Local API and CSRF calls use relative paths. The Vite dev server at `http://localhost:5173` and preview server at `http://localhost:4173` proxy both paths to this gateway while preserving the browser Host.

For temporary external HTTPS access, run `./scripts/run-access-tunnel.sh` after starting the stack. It requires an installed, configured ngrok agent, confirms the live HTTPS endpoint, and renews the public-origin trust lease. Stop it to clear trust. Only gateway port `8002` is tunneled; Mailpit remains local. See the [feature quickstart](../zunera-specs/specs/025-support-local-external-access/quickstart.md) for the operator and second-device checks.

## Development and checks

Run Laravel commands in the live app container. Run tests as `www-data` so application logs remain writable, and disable PHPUnit's result cache on the bind mount.

```bash
docker exec -u www-data zunera-backend-app-1 php artisan test --do-not-cache-result
docker exec -u www-data zunera-backend-app-1 php artisan test --do-not-cache-result --filter=CreditCards
docker exec zunera-backend-app-1 vendor/bin/pint --format=agent
```

API routes are in [`routes/api.php`](routes/api.php) under `/api/v1`; protected routes use Sanctum session authentication. Business logic lives in `app/Services`, with requests and resources under `app/Http`. Tests live in `tests/Feature` and `tests/Unit`. Operational notes are in [`docs/`](docs/).
