# ERP Prototype — Containerization Handover

For an end-user walkthrough, see the [English beginner's manual](docs/USER-MANUAL-EN.md). For the current Windows SQLite setup, see [Local setup](docs/LOCAL-SETUP-WINDOWS.md); reproduced issues and test limits are in [Local test findings](docs/LOCAL-TEST-FINDINGS.md). The functional cases and edge-case checklist are in the [QA test plan](docs/QA-TEST-PLAN.md).

This guide sets up the project for local development on Windows using Ubuntu through WSL 2 and Docker Desktop.

The application uses Laravel Sail's PHP 8.5 runtime. Sail provides the Dockerfile under `vendor/laravel/sail/runtimes/8.5`, so Composer dependencies must be installed before building the application image.

## 1. Install Ubuntu through WSL 2

Open **PowerShell as Administrator** and run:

```powershell
wsl --install -d Ubuntu
```

Restart Windows if prompted. Open Ubuntu and create your Linux username and password.

In PowerShell, update WSL and check the distribution:

```powershell
wsl --update
wsl --list --verbose
```

Ubuntu should show version `2`. If it shows version `1`, run:

```powershell
wsl --set-version Ubuntu 2
```

See [Microsoft's WSL installation instructions](https://learn.microsoft.com/en-us/windows/wsl/install).

## 2. Install Docker Desktop

Download and install [Docker Desktop for Windows](https://docs.docker.com/desktop/setup/install/windows-install/).

During installation, select the **WSL 2 backend**.

Start Docker Desktop, then:

1. Open **Settings → General** and enable the WSL 2 engine.
2. Open **Settings → Resources → WSL Integration**.
3. Enable integration with Ubuntu.
4. Apply the changes.

Keep Docker Desktop running while using the containers. See [Docker's WSL integration documentation](https://docs.docker.com/desktop/features/wsl/).

Open an **Ubuntu terminal** and verify:

```bash
docker version
docker compose version
```

`docker version` should show both client and server information.

**Run the remaining commands in Ubuntu**, unless a step explicitly says otherwise.

## 3. Install Git and download tools

```bash
sudo apt update
sudo apt install -y git curl unzip ca-certificates
```

## 4. Clone the repository inside Ubuntu

Keep the repository in Ubuntu's Linux filesystem for better Docker bind-mount performance. See [Docker's WSL best practices](https://docs.docker.com/desktop/features/wsl/best-practices/).

This guide uses:

```text
/var/www/html/erp-prototype
```

Create the project directory and make your Ubuntu user its owner:

```bash
sudo mkdir -p /var/www/html/erp-prototype

sudo chown "$(id -u):$(id -g)" \
  /var/www/html/erp-prototype
```

Clone the repository **without `sudo`**:

```bash
git clone --branch main \
  https://github.com/julsangelo/erp-prototype.git \
  /var/www/html/erp-prototype

cd /var/www/html/erp-prototype
```

GitHub access is required if the repository is private.

For an existing checkout, skip cloning and enter its directory.

### Fix ownership if files cannot be saved

From your regular Ubuntu account:

```bash
sudo chown -R "$(id -u):$(id -g)" \
  /var/www/html/erp-prototype
```

This makes your Ubuntu user own the project and its existing files.

`chown` changes ownership; `chmod` changes permissions. If a particular directory or file still needs permission changes:

```bash
chmod 755 /var/www/html/erp-prototype
chmod 644 path/to/file
```

Replace `path/to/file` with the affected file. These permissions allow the owner to write.

Avoid applying `chmod -R 755` to the entire repository because it also marks ordinary files as executable.

## 5. Install PHP 8.5 and Composer in Ubuntu

Use the installer documented by Laravel:

```bash
/bin/bash -c "$(curl -fsSL https://php.new/install/linux/8.5)"
```

Close and reopen the Ubuntu terminal, then verify:

```bash
php --version
composer --version
```

PHP should report version `8.5.x`.

See [Laravel's PHP installation instructions](https://laravel.com/docs/13.x/installation#installing-php).

## 6. Install Node.js through nvm

Sail already includes Node 24. Install Node in Ubuntu as well if you want to run npm commands directly from the Ubuntu terminal.

Install nvm as your regular user:

```bash
curl -o- \
  https://raw.githubusercontent.com/nvm-sh/nvm/v0.41.0/install.sh \
  | bash

source ~/.bashrc
```

Install and select Node 24:

```bash
nvm install 24
nvm alias default 24
nvm use 24

node --version
npm --version
```

npm is included with Node. See the [official nvm instructions](https://github.com/nvm-sh/nvm#installing-and-updating).

## 7. Configure the environment

Enter the repository:

```bash
cd /var/www/html/erp-prototype
```

For a fresh checkout, create `.env`:

```bash
cp .env.example .env
```

Preserve an existing `.env` rather than overwriting it.

Check these values:

```dotenv
APP_ENV=local
APP_DEBUG=true
APP_URL=http://localhost:8000
APP_PORT=8000

DB_CONNECTION=mysql
DB_HOST=mysql
DB_PORT=3306
DB_DATABASE=erp_prototype
DB_USERNAME=sail
DB_PASSWORD=password
DB_ROOT_PASSWORD=password
FORWARD_DB_PORT=3307

VITE_PORT=5173
CHOKIDAR_USEPOLLING=true

SESSION_DRIVER=database
CACHE_STORE=database
QUEUE_CONNECTION=database
```

The passwords above are example local development credentials. Keep `.env` out of Git.

Set the container user and group IDs to match your Ubuntu account:

```bash
sed -i "s/^WWWUSER=.*/WWWUSER=$(id -u)/" .env
sed -i "s/^WWWGROUP=.*/WWWGROUP=$(id -g)/" .env
```

This keeps files generated by Sail writable by your Ubuntu user.

Containers connect to MySQL using `mysql:3306`. A database client running on Windows connects using `127.0.0.1:3307`.

## 8. Install Composer dependencies

```bash
composer install
composer check-platform-reqs
```

Run Composer without `sudo`.

This installs `vendor`, including the Sail Dockerfile required by the next step.

## 9. Build and initialize the containers

The Ubuntu Compose configuration defines:

| Service | Purpose                                      |
| ------- | -------------------------------------------- |
| `app`   | Laravel application running PHP 8.5          |
| `mysql` | MySQL 8.4 with persistent database storage   |
| `vite`  | Frontend development server and live updates |
| `queue` | Processes background jobs                    |

Build the images:

```bash
docker compose build
```

Start MySQL and wait until it is ready:

```bash
docker compose up -d --wait mysql
```

For a **new `.env` with an empty application key**, generate the key:

```bash
docker compose run --rm app \
  php artisan key:generate --no-interaction
```

Preserve an existing application key.

Run database migrations:

```bash
docker compose run --rm app \
  php artisan migrate --no-interaction
```

Install the Node dependencies and build the frontend:

```bash
docker compose run --rm app npm ci
docker compose run --rm app npm run build
```

Start all services:

```bash
docker compose up -d --wait
```

If your environment requires elevated Docker access, prefix Docker commands with `sudo`. Composer and npm commands executed directly in Ubuntu should still run without `sudo`.

## 10. Verify the application

Check the containers:

```bash
docker compose ps
```

The application and MySQL services should be healthy. Vite and the queue worker should be running.

Open [http://localhost:8000](http://localhost:8000) in your Windows browser.

For startup errors:

```bash
docker compose logs --tail=100 app mysql vite queue
```

## 11. Choose how frontend assets are served

### Live updates with Vite

With the `vite` service running, frontend changes update automatically:

```bash
docker compose up -d vite
```

You do not need to run another `npm run dev` process.

### Compiled assets without a running Vite server

Stop Vite, build the frontend, and remove its development-server marker:

```bash
docker compose stop vite

docker compose run --rm app npm run build

rm -f public/hot
```

Only remove `public/hot` after the build succeeds.

Start the application, database, and queue without Vite:

```bash
docker compose up -d --wait app mysql queue
```

Run the build command again after frontend changes.

Running `docker compose up -d` without service names starts every configured service, including Vite.

## 12. Daily commands

Run these from the project directory.

Start all services:

```bash
docker compose up -d
```

Stop and remove the containers while preserving the database volume:

```bash
docker compose down
```

Run Artisan:

```bash
docker compose exec --user sail app php artisan <command>
```

Run tests:

```bash
docker compose exec --user sail app \
  php artisan test --compact
```

Install dependencies after lockfile changes:

```bash
docker compose exec --user sail app composer install
docker compose exec --user sail app npm ci
```

Restart the queue worker after application changes:

```bash
docker compose restart queue
```

MySQL data persists in the `sail-mysql` named volume. **`docker compose down -v` deletes that volume and its database data.**

## 13. Troubleshooting

### White page

Check whether the page expects a Vite server:

```bash
cat public/hot
docker compose ps
docker compose logs --tail=100 vite
```

If `public/hot` points to a stopped Vite server, either start Vite:

```bash
docker compose up -d vite
```

Or switch to compiled assets:

```bash
docker compose stop vite
docker compose run --rm app npm run build
rm -f public/hot
```

Refresh the browser with **Ctrl+Shift+R**.

If the page remains blank, check the browser's developer console for JavaScript errors.

### Permission denied when saving a file

Restore project ownership:

```bash
sudo chown -R "$(id -u):$(id -g)" \
  /var/www/html/erp-prototype
```

Confirm `.env` contains your Ubuntu user and group IDs:

```bash
id -u
id -g
```

Update `WWWUSER` and `WWWGROUP` if necessary, then rebuild and recreate the application services.

### Docker cannot connect

Start Docker Desktop and verify Ubuntu's WSL integration is enabled. Reopen the Ubuntu terminal and retry:

```bash
docker version
```

### MySQL connection fails

Check:

```bash
docker compose ps
docker compose logs --tail=100 mysql
```

Inside containers, use:

```dotenv
DB_HOST=mysql
DB_PORT=3306
```

MySQL initializes credentials when its data volume is first created. Changing passwords in `.env` later does not automatically change credentials already stored in MySQL.

### A port is already in use

Change the relevant host port in `.env`:

- `APP_PORT` for the application; update `APP_URL` to match.
- `FORWARD_DB_PORT` for host access to MySQL.
- `VITE_PORT` for the frontend development server.

Recreate the affected services after changing their port settings.
