# Zunera backend

Laravel API for Zunera's personal finance app. It serves authentication, accounts, transactions, transfers, budgets, credit cards, goals, reports, notifications, and account data. The Vue client lives in [`zunera-frontend`](https://github.com/edersondev/zunera-frontend); feature specifications and API contracts live in [`zunera-specs`](https://github.com/edersondev/zunera-specs).

## Local setup

Requires Docker with Compose. The development stack runs PHP-FPM, Nginx, MySQL, a scheduler, an auth-mail queue worker, and Mailpit. It exposes the API at `http://localhost:8001` and Mailpit at `http://localhost:8026`.

```bash
cp .env.example .env
cp docker/.env.example docker/.env
```

In `docker/.env`, add `MYSQL_DATABASE`, `MYSQL_USER`, `MYSQL_PASSWORD`, and `MYSQL_ROOT_PASSWORD` with local values. Compose reads these `MYSQL_*` names; the committed `docker/.env.example` currently lists `DB_*` names instead. In the root `.env`, set `APP_URL=http://localhost:8001`, `DB_CONNECTION=mysql`, and `DB_HOST=dbmysql`. Set `DB_DATABASE`, `DB_USERNAME`, and `DB_PASSWORD` to match the corresponding `MYSQL_*` values. Keep `FRONTEND_URL`, `SANCTUM_STATEFUL_DOMAINS`, and `AUTH_CORS_ALLOWED_ORIGINS` aligned with the frontend origin (`http://localhost:5173` by default). Keep both `.env` files out of Git.

```bash
./start.sh
docker exec zunera-backend-app-1 composer install
docker exec zunera-backend-app-1 php artisan key:generate
docker exec zunera-backend-app-1 php artisan migrate --seed
```

`./start.sh` starts the main and test database services; `./stop.sh` stops the stack. The project root is mounted into the app container, so source edits do not require a rebuild.

## Development and checks

Run Laravel commands in the live app container. Run tests as `www-data` so application logs remain writable, and disable PHPUnit's result cache on the bind mount.

```bash
docker exec -u www-data zunera-backend-app-1 php artisan test --do-not-cache-result
docker exec -u www-data zunera-backend-app-1 php artisan test --do-not-cache-result --filter=CreditCards
docker exec zunera-backend-app-1 vendor/bin/pint --format=agent
```

API routes are in [`routes/api.php`](routes/api.php) under `/api/v1`; protected routes use Sanctum session authentication. Business logic lives in `app/Services`, with requests and resources under `app/Http`. Tests live in `tests/Feature` and `tests/Unit`. Operational notes are in [`docs/`](docs/).
