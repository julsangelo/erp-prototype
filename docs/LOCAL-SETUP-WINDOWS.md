# Local setup on Windows

This checkout is running locally with PHP 8.4, SQLite, and the dependencies already in `vendor/` and `node_modules/`. The included `compose.yaml` still provides the Docker setup, but Docker Desktop and WSL 2 are not installed on this computer. The commands below use SQLite so you can start learning the app without changing Windows features.

## Start the app

From PowerShell in the repository folder:

```powershell
php artisan serve --host=127.0.0.1 --port=8000
```

Open <http://127.0.0.1:8000>. The local demo administrator is `system.admin@example.com` / `strongpassword`. These are demo credentials; do not reuse them outside this local database.

## First-time setup (already completed in this checkout)

The checked-out `.env` is local and ignored by Git. To recreate it:

```powershell
Copy-Item .env.example .env
```

Edit the local `.env` values to use SQLite and file-backed local services:

```dotenv
APP_ENV=local
APP_DEBUG=true
APP_URL=http://127.0.0.1:8000
DB_CONNECTION=sqlite
DB_DATABASE=storage/app/erp-local.sqlite
SESSION_DRIVER=file
CACHE_STORE=file
QUEUE_CONNECTION=sync
```

Then initialize the key, local database, schema, UI build, and demo data:

```powershell
New-Item -ItemType File -Force storage/app/erp-local.sqlite
php artisan key:generate --no-interaction
php artisan migrate --no-interaction
php artisan db:seed --no-interaction
php artisan db:seed --class=EmployeeSeeder --no-interaction
php artisan db:seed --class=EmploymentAssignmentSeeder --no-interaction
php artisan db:seed --class=PayrollStatutoryRuleVersionSeeder --no-interaction
php artisan db:seed --class=PayrollRunShellDemoSeeder --no-interaction
npm run build
```

The demo data is disposable. Avoid putting real employee, payroll, supplier, or financial information in this local database.

## Stop and reset

Stop the server with `Ctrl+C`. To reset the local database, stop the app and delete `storage/app/erp-local.sqlite`, then repeat the initialization commands. This reset deletes all local demo records.

## Docker option

For the project’s intended MySQL and queue-worker environment, follow the Docker/WSL setup in the repository `README.md` and use `docker compose` from the project root. The current machine lacks WSL 2 and Docker Desktop, and enabling/installing them requires an elevated Windows session. The SQLite local run does not validate MySQL-only behavior or container networking.
