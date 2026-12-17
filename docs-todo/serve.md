# Try SightPress on your computer: `bin/sightpress serve`

Notes for the laptop guide in the docs (*Run SightPress on a server → Try it on your computer*, H-3.7). Who it's for:
anyone trying SightPress, or writing a theme or a module. **Not for production.** Decisions: ADR-0110.

- `bin/sightpress serve [--host=127.0.0.1] [--port=8000]` starts PHP's built-in server on the project's `public/`
  folder and runs until Ctrl+C. `--host=0.0.0.0` lets other devices on the network open it (it warns).
- It reads the project's `.env` for the variables the environment doesn't set (there's no Docker Compose to read it),
  and uses `APP_ENV=dev` when neither sets it. Other commands (`site:create`, `schedule:run`) don't read `.env`: in
  their terminal, run `set -a; . ./.env; set +a` first, or export `APP_SECRET`.
- The upload and input limits come from `.env` (`UPLOAD_MAX_SIZE`, `INPUT_MAX_SIZE`, `INPUT_MAX_VARS`,
  `MAX_FILE_UPLOADS`, `PHP_MEMORY_LIMIT`, `UPLOAD_TIMEOUT`), with the same defaults and rules as Docker.
- Scheduled pages: run `bin/sightpress schedule:run` in a second terminal (once a minute while needed).
- Like the nginx config, it refuses dotfiles (except `/.well-known/`), PHP files other than `index.php`, and `sites/`,
  `config/`, `var/`, `vendor/`; everything that isn't a file in `public/` goes to SightPress.
- Four PHP workers by default (`PHP_CLI_SERVER_WORKERS`), so chunked uploads and the page can load together.
- Windows: through WSL or Docker Desktop.
