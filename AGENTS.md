# AGENTS.md - Development Guidelines for OPBX

This document provides essential information for AI coding agents working in this repository.

## Project Overview

OPBX is an open-source business PBX platform built on Laravel (PHP 8.5) and React (TypeScript).
- **Backend**: Laravel 13 API with MySQL + Redis (composer requires PHP ^8.4; the image runs 8.5)
- **Frontend**: React 19 SPA with Vite, TanStack Query, shadcn/ui
- **Dialer Worker**: Go-based service for outbound campaigns
- **AMD Worker**: Java (Vert.x 5) service for stream-based voicemail detection
- **ACD Worker**: Java (Vert.x 5) service for stateful call queues (FIFO, agent states)
- **MCP Server**: Node.js 26 / TypeScript (Fastify) MCP facade over the REST API (`mcp-server/`)
- **Installer**: Node.js 26 guided installer run in a container by `./install.sh` (`installer/`); `./opbx.sh` starts/stops/upgrades the stack
- **Architecture**: Multi-tenant, uses Cloudonix CPaaS for VoIP

## Project Memory

The `/.my_agent/memory/` directory contains per-module source maps documenting every file, route,
model, service, and component. **Read `.my_agent/memory/_index.md` first** to find which module
file(s) to consult before working on any feature. Update memory files after making changes.

### Agent Workspace Structure

The `/.my_agent/` directory is the agent's workspace and is gitignored:

- **`/.my_agent/memory/`** — Per-module source maps and technical documentation.
  Read `_index.md` first to orient. Update after making changes.
- **`/.my_agent/specifications/`** — Technical specifications for features under development.
  Move completed specs to `specifications/completed/`.
- **`/.my_agent/workplans/`** — Implementation workplans with actionable steps.
  Move completed workplans to `workplans/completed/`.
- **`/.my_agent/platform/`** — Product-level documentation (features, architecture, roadmap).
- **`/.my_agent/cold-storage/`** — **DISREGARD THIS FOLDER**. Contains obsolete, outdated, and superseded markdown files that have been moved from their original locations. These files are not maintained and should not be referenced for current development.

**Legacy**: The old `/memory/` directory has been moved to `/.my_agent/cold-storage/memory/` and is deprecated. Use `/.my_agent/memory/` going forward. All files in `cold-storage/` are obsolete and should be disregarded.

## Build / Test / Lint Commands

### PHP (Laravel)
```bash
./run-tests.sh                             # All tests (runs inside Docker)
./run-tests.sh --filter=TestClassName      # Single test class
./run-tests.sh --filter=test_method_name   # Single test method
scripts/run-tests-isolated.sh "$PWD" [--filter=Foo]  # In a git worktree, THE test command (not ./run-tests.sh, which tests the main checkout)
#   throwaway MySQL 8.4 + Redis 7, never the dev stack; needs docker or podman + openssl + git; first run builds an image (minutes)

vendor/bin/pint                            # Lint/fix all PHP (PSR-12)
vendor/bin/pint --dirty                    # Fix only changed files

composer dev                               # Dev server + queue + logs + frontend Vite (outside Docker)
php artisan serve                          # API only
php artisan queue:listen                   # Queue worker
```

### Frontend (React)
```bash
cd frontend
npm run dev                  # Vite dev server on :3000
npm test                     # Vitest unit tests
npm run build                # Production build (tsc + vite build)
npm run lint                 # ESLint (max 0 warnings)
npm run type-check           # TypeScript check only (tsc --noEmit)
```

### Dialer Worker (Go)
```bash
cd dialer-worker
make build                   # Build binary
make run                     # Run locally
# Local Go older than 1.27? Its go commands rewrite go.mod/go.sum. Use Docker instead:
docker run --rm -v "$PWD/dialer-worker":/src -w /src golang:1.27-alpine sh -c 'go build ./... && go vet ./... && go test ./...'
```

### AMD Worker (Java)
```bash
cd amd-worker
mvn compile                  # Compile
mvn package -DskipTests -B   # Build shaded JAR
# Docker image is built from amd-worker/Dockerfile
```

### ACD Worker (Java)
```bash
cd acd-worker
mvn compile                  # Compile (local JDK must be 21)
mvn package -DskipTests -B   # Build shaded JAR
# Docker image is built from acd-worker/Dockerfile
# Local JDK 17? Run via Docker instead:
docker run --rm -v "$PWD/acd-worker":/build -w /build maven:3.9-eclipse-temurin-21 mvn -B test
```

### MCP Server (Node.js)
```bash
cd mcp-server
npm ci && npm test           # Unit + contract + security tests (local Node must be 26)
npm run validate:opbx-api    # OpenAPI drift check against docs/opbx-openapi
```

### Installer (Node.js)
```bash
docker run --rm --user "$(id -u):$(id -g)" -e HOME=/tmp -v "$PWD":/repo -w /repo/installer node:26-alpine sh -c 'npm ci && npm test'
```

### Docker
```bash
./opbx.sh start                             # Full stack startup in order (SafeLine first when the WAF is on); waits for health
./opbx.sh stop                              # Stop (never `docker compose down`: it deletes the network)
docker compose up -d                        # Plain compose startup
docker compose logs -f [service]            # View logs
docker compose exec app php artisan migrate # Run migrations
# IMPORTANT: Wait 120 seconds after restart before testing.
```

## Code Style Guidelines

### PHP (PSR-12 + Laravel Conventions)
- `declare(strict_types=1)` at the top of **every** file
- 4-space indentation, LF line endings, UTF-8
- PSR-4 autoloading: `App\` -> `app/`
- Import order: built-in PHP -> Laravel/Illuminate -> App namespace
- Classes: `PascalCase` | Methods: `camelCase` | Constants: `UPPER_SNAKE_CASE`
- Enums: `PascalCase` class, `UPPER_SNAKE_CASE` cases, backed by `string` values
- Use `match` expressions over `switch`; use constructor property promotion
- Controllers: thin logic, delegate to services; CRUD controllers extend `AbstractApiCrudController`
- Validation: use dedicated FormRequest classes in `app/Http/Requests/`
- API responses: use Resource classes in `app/Http/Resources/`
- Error handling: structured JSON errors; log with context (`call_id` for webhooks)

### TypeScript / React
- 2-space indentation for TSX/TS files
- `@/` path alias for imports from `src/` (configured in frontend/tsconfig.json)
- TypeScript strict mode is **off** (`strict: false` in frontend/tsconfig.json)
- Components: `PascalCase` filenames (e.g., `BusinessHoursForm.tsx`)
- Hooks: `camelCase` starting with `use` (e.g., `useAuth()`)
- Types/Interfaces: `PascalCase` (e.g., `BusinessHoursConfig`)
- Functional components only; use hooks for state and side effects
- Server state: TanStack Query (`useQuery`, `useMutation`)
- Client state: React Context (Auth, Config)
- Forms: Zod schemas + react-hook-form
- UI components: shadcn/ui (Radix primitives + Tailwind CSS)

### Go (Dialer Worker)
- `gofmt` for formatting
- Package names: lowercase, single word (e.g., `executor`, `limiter`)
- Variables: `camelCase` | Constants: `UPPER_SNAKE_CASE`
- Import order: standard library -> third-party -> internal
- HTTP client: `DisableKeepAlives: true` (required for DNS freshness with nginx)

### Database / Migrations
- Table names: `snake_case`, plural (e.g., `ring_groups`, `did_numbers`)
- Column names: `snake_case`
- Foreign keys: `{singular_table}_id` (e.g., `organization_id`)
- Always include `created_at` and `updated_at` timestamps
- Use PHP enums for fixed value sets; back with string columns

## Testing Conventions

- Tests in `tests/Unit/` and `tests/Feature/`; extend `Tests\TestCase`
- Method names: `test_descriptive_snake_case()` with `: void` return type
- **MySQL only**: All tests run against the MySQL `opbx_test` database (configured in `phpunit.xml`). SQLite is not used because its semantics can mask MySQL-specific failures.
- Use `RefreshDatabase` trait for feature tests
- Use `Database\Factories\` for model factories

## Architecture Patterns

### Multi-Tenancy
- All models scoped by `organization_id` via `#[ScopedBy([OrganizationScope::class])]`
- Bypass pattern: `OrganizationScope::bypass(fn() => ...)` (for webhooks, platform admin)
- Middleware `tenant.scope` validates org exists and is active on all API routes

### Webhook Handling
- Idempotency keys in Redis: `idem:webhook:{event_id}`
- Distributed locks: `Cache::lock` (e.g. `cdr:create:{organization_id}:{call_id}` for CDR creation)
- Webhook auth: `VerifyCloudonixSignature` middleware: the organization's `domain_requests_api_key` as Bearer token (no HMAC); keyless orgs rejected when `CLOUDONIX_WEBHOOK_REQUIRE_AUTH=true`. Voice routing uses `VerifyVoiceWebhookAuth` (Bearer always required)
- Voice webhooks return **CXML** (not JSON) on error

### Voice Routing
- Strategy pattern: one strategy per destination type in `app/Services/VoiceRouting/Strategies/`
- CXML generation: `app/Services/CxmlBuilder/CxmlBuilder.php` (DOMDocument-based)
- Cache-aside pattern via `VoiceRoutingCacheService` with Redis

### Frontend State Management
- TanStack Query for server state (queries + mutations)
- React Context for global client state (Auth, Config)
- Form validation: Zod schemas + react-hook-form + @hookform/resolvers

## Pre-Commit Checklist

```bash
vendor/bin/pint --dirty                          # PHP lint
cd frontend && npm run lint && npm run type-check # Frontend lint + types
./run-tests.sh                                   # All tests (in a worktree: scripts/run-tests-isolated.sh "$PWD")
```

## Environment Variables

Key variables (see `.env.example`):
- Cloudonix API credentials and webhook keys are per organization (Settings → Cloudonix), not in `.env`
- `CLOUDONIX_API_BASE_URL` - Cloudonix API base URL
- `CLOUDONIX_WEBHOOK_REQUIRE_AUTH` - `true` rejects webhooks from organizations without a webhook key
- `NGROK_AUTHTOKEN` - Local webhook testing
- `DIALER_WORKER_API_TOKEN` - Dialer worker authentication
- `AMD_WORKER_API_TOKEN` - AMD worker authentication
- `ACD_WORKER_API_TOKEN` - ACD (call queue) worker authentication

Never commit `.env` files or secrets to git.

## Documentation References

- **Cloudonix Docs**: https://developers.cloudonix.com/
- **Cloudonix REST API**: https://developers.cloudonix.com/cloudonixRestOpenAPI
- **OPBX Docs**: https://developers.cloudonix.com/opbx
- **OPBX REST API**: https://developers.cloudonix.com/opbxRestOpenAPI
- **Laravel Docs**: https://laravel.com/docs/13.x
- **shadcn/ui**: https://ui.shadcn.com/

---

**Last Updated**: 2026-11-22
**Agent Instructions Version**: 3.0
