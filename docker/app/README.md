# App dev container

Runs the Laravel app in Docker for machines without PHP. It uses PHP 8.5, Node 22, MySQL from the root `docker-compose.yml`, and `php artisan serve`.

```bash
docker compose -f docker/models/compose.yaml up -d      # models + gateway (127.0.0.1:5190) + lab (:5180)
docker compose --profile app up -d                      # mysql + app → http://localhost:8000/chat
APP_PORT=8010 docker compose --profile app up -d        # when port 8000 is taken
docker compose logs -f app                              # boot log, then the request log
```

On every start, the container:

1. runs `composer install` (into a named volume, not your `vendor/`),
2. creates `.env` from `.env.example` if it's missing and generates `APP_KEY`,
3. runs `migrate`, and seeds the single owner user if there is none,
4. runs `npm ci` and `npm run build` (into a named volume, not your `node_modules/`),
5. starts `schedule:work` and `queue:work` in the background (each restarts if it dies), so the 15-minute sweeps and pushes to the phone run; set `SKYNET_WORKERS=0` to skip them,
6. serves on port 8000 with 4 workers.

The container's environment overrides `.env` for the hosts that differ inside Docker: MySQL, the model gateway (`host.docker.internal:5190`), Ollama and OpenCode on the host. Reverb is off (`BROADCAST_CONNECTION=log`), so realtime notification toasts don't arrive; chat and voice don't need them.

PHP changes apply on the next request. After frontend changes, run `docker compose exec app npm run build`. Set `SKYNET_SKIP_ASSETS=1` to skip the build at boot.

