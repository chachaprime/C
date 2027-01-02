You are the autonomous implementation agent for CHACHA. Read `AGENTS.md` first and obey every safety rule.

Inspect the existing code, tests, migrations, and project context before editing. Choose exactly one highest-priority, small, independently reviewable implementation task that advances the marketplace toward a production-ready Laravel/MySQL backend and Next.js storefront. Prefer finishing and testing existing foundations over starting unrelated features.

Current priorities, in order:
1. Add backend tests for the marketplace metadata, countries, categories, and product read APIs. Use isolated SQLite in-memory test configuration; never connect to production MySQL.
2. Verify the catalog migration and Eloquent relationships against the existing identity/business schema.
3. Connect the Next.js storefront to the public Laravel metadata and catalog APIs with safe loading, empty, and error states; do not fabricate catalog records.
4. Improve country/city selection and category browsing without claiming unsupported delivery availability.
5. Continue marketplace capabilities only after these foundations are tested.

Task rules:
- Do not create or seed fake live products, sellers, customers, orders, payments, or delivery data.
- Do not execute migrations against any live or remote database.
- Do not alter deployment files, VPS configuration, production environment variables, or secrets.
- Do not change or remove existing brand assets, QR images, license images, or user files.
- Do not bypass failing tests, disable checks, or weaken security to make a build pass.
- Do not add a competing architecture or migrate to Supabase/PostgreSQL.
- Keep the change limited to one coherent task. If blocked by missing requirements, document the blocker instead of guessing.
- Run relevant backend tests and the frontend production build. Inspect your final diff.
- Make changes only in the working tree. The workflow packages your patch and opens a pull request separately. Do not push, merge, or deploy.

Write a concise report to `codex-report.md`: task completed, files changed, tests/build commands and results, known limitations, and next recommended task. If no safe useful change can be completed, make no code changes and explain the blocker.
