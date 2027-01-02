# CHACHA repository instructions

## Product direction
CHACHA is a multi-country marketplace. The stack is Laravel 13 / PHP 8.3 with MySQL for the backend and Next.js 15 / React 19 for the storefront. Keep the storefront in `frontend/` and Laravel in `backend/`.

## Non-negotiable safety rules
- Default automated coding workflow is a separate short-lived `codex/` branch with a pull request against `main`. However, when the repository owner explicitly instructs that work must be performed directly on `main`, that explicit instruction authorizes direct commits to `main` for the requested scope. Do not create or switch branches in that case. Never force-push or rewrite shared history.
- Never deploy to the VPS or production from an AI workflow. Production deployment remains a separate, manually approved action.
- Never run destructive database commands, including `migrate:fresh`, `db:wipe`, dropping tables, deleting volumes, or resetting production data.
- Never edit, delete, rename, or overwrite existing logos, QR images, business-license images, credentials, `.env` files, storage files, or user-provided brand assets.
- Never expose secrets, tokens, database credentials, customer data, or private configuration in logs, commits, pull requests, or generated documentation.
- Do not change the existing production Compose stack or deployment scripts unless a task explicitly requires it and the change is independently reviewed.
- Do not invent product data, payment integrations, delivery promises, legal claims, or business credentials. Clearly represent unfinished integrations as unavailable.
- Use MySQL, not PostgreSQL or Supabase, unless the project owner explicitly changes this requirement.

## Engineering rules
- Inspect existing code and migrations before designing new tables, routes, or APIs. Prefer additive, reversible migrations.
- Keep business data tenant-aware. Never expose draft, disabled, private, or unapproved seller data through public APIs.
- Validate all request input, paginate collections, eager-load relationships, and avoid leaking internal fields.
- Add or update tests for every backend behavior and run the relevant frontend production build for frontend changes.
- Do not add dependencies without a clear need. Keep versions consistent with the existing project.
- Preserve responsive mobile behavior, accessibility, and the premium CHACHA visual direction.
- Keep changes small, focused, documented, and independently reviewable.

## Completion requirements
Before opening a pull request:
1. Run relevant automated tests and production builds.
2. Inspect the complete diff for secrets, unrelated changes, generated files, and asset modifications.
3. Report commands run, results, limitations, and any migrations proposed but not executed.
4. Open a pull request against `main`; never merge it automatically.
5. If checks fail, fix the issue within a bounded retry budget or report the blocker. Do not claim success without evidence.
