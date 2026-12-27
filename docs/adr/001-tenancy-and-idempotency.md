# ADR 001 — Shared-database tenancy, idempotent writes, and audit integrity

## Status

Accepted

## Context

The Laravel API serves multiple organizations from a shared database. Resource and policy writes must stay within the selected organization, tolerate client retries, and leave a verifiable audit history.

## Decision

### Tenant isolation and authorization

Sanctum bearer authentication and a current membership check establish the organization from the route before tenant-owned models are bound. Tenant-owned models use a fail-closed `organization_id` scope, and policies enforce access at the HTTP boundary. The database enforces tenant ownership of policy-to-resource references with a composite foreign key.

Form Requests validate input, actions coordinate writes and evaluate policy rules, and controllers handle HTTP responses. Evaluation denies by default and gives explicit denies precedence. It uses the caller's current role, server environment and time, and persisted ownership. Owners and admins manage resources and policies. Owners, admins, and auditors can request and download audit exports for their organization.

### Idempotency and transaction boundaries

Mutation keys are stored as digests scoped to the organization, actor, and operation. A fingerprint covers the canonical JSON payload and route target. The mutation action locks the organization row and the actor's membership, checks current authorization, and then checks for a replay. A matching request receives the original status and body for 24 hours. A different payload or target returns `422`. Expired keys return `409` until hourly pruning removes them.

The domain write, replay response, audit append, and database queue inserts share one transaction on the same database connection. A rollback discards all four. Queue workers can see the inserted jobs after commit. PostgreSQL sessions use UTC so policy windows and expiry timestamps agree with the application's clock.

### Audit integrity and exports

Each organization has its own sequence and hash chain. Audit entries contain the action, subject identifier, actor role, UTC timestamp, and previous hash. SQLite and PostgreSQL triggers enforce append-only history at the database boundary. Database administrators remain in the trust boundary for trigger and schema changes.

The audit queue verifies committed entries and generates private NDJSON exports from a fixed snapshot. Export generation verifies sequence continuity and hashes before publishing the file. Jobs can retry and safely handle duplicate delivery. Run the audit worker with `php artisan queue:work audit --queue=audit --no-interaction` and enable the Laravel scheduler for hourly key pruning.

## Consequences

On PostgreSQL, resource creation takes a shared organization lock so different actors can create resources concurrently. The actor's membership lock serializes that actor's submissions, and a transaction-scoped advisory lock keyed by organization serializes the audit append and verification-job insert. Other mutations and key pruning take the exclusive organization lock, including membership changes and audit export snapshots. Separate organizations progress independently. Replay storage retains response bodies temporarily. Audit exports record actor roles and identifiers for the affected subjects while omitting request bodies and credentials.

The in-memory SQLite suite provides fast feedback. The isolated PostgreSQL suite exercises row-lock contention across independent processes, authorization boundaries, transactional rollback, queue retry, and database audit protections.
