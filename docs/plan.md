# Implementation Plan for authz-policy-lab

Status: Approved

Stage 1 is approved, including the Sanctum dependency change in Stage 3. The Context Contract fixes shared-database tenancy, one active organization per request, fail-closed global scopes backed by Policies, and the roles `org_owner`, `org_admin`, `member`, `auditor`, and `viewer`. The core entities are `organizations`, `users`, `memberships`, `policies`, `resources`, `audit_logs`, and `idempotency_keys`. Actions and Services own state changes. Mutations require `Idempotency-Key` and a payload fingerprint. Audit records are append-only. Live billing, mascot or 3D landing pages, and multi-region active-active replication are out of scope.

## Source and workspace reconciliation

- The Build Playbook, Context Contract, and proposed ADR 001 are available as root-level `authz_policy_lab_pack_docs_*.md` files. The canonical paths named in `AGENTS.md` are absent. Reconcile the paths when the canonical docs are authorized for editing. The playbook calls for an approved plan, and this Stage 1 request authorizes a draft.
- The playbook names Antigravity and this workspace uses Codex. Its `.codex/config.toml` lists fallback project docs and its example execution rule is commented out. The `.agents` skills provide guidance; no `.ai/rules` directory is present. The application tree is largely the Laravel starter, with too few domain examples to infer a house convention.
- The lockfile lists Laravel 13.49.0, Pest 5.5.0, Pint 1.33.0, and Boost 2.11.2. PHP 8.5 is the project target; Composer allows PHP ^8.3. Stage 2 confirmed Herd PHP 8.5.14 and the installed package versions. Git reports no repository metadata in this workspace.
- The scaffold has routes for the welcome page and health check, a session-based web guard, and JSON rendering for `api/*` exceptions. There is no API route file or Sanctum dependency. PHPUnit specifies SQLite in memory and a synchronous queue. The Composer `verify` script runs lint and the existing test script.
- The playbook calls for transactional, queue-backed auditing and export. The existing draft adds hash-chain verification; the Context Contract requires append-only storage and leaves chain scope open. Stage 5 proposes committing durable audit data with the business write and using the queue for retryable follow-up.

## Approved decisions

1. **Authentication and tenant selection.** Use Sanctum bearer tokens for the API. Select the organization from the route and check current membership on every request. Sanctum is approved for Stage 3.
2. **API contract.** Ship a JSON-only v1 API under `/api/v1/organizations/{organization}`. Use 401 for unauthenticated requests, 404 for inaccessible tenant records, 403 for denied actions on visible records, and 422 for validation and mismatched key reuse. Confirm exact route names and response fields during contract design.
3. **Database tests.** Keep in-memory SQLite for fast tests and require an isolated local PostgreSQL database for concurrency and locking tests. Local PostgreSQL keeps this verification independent of hosted credentials.
4. **Idempotency retention.** Replay completed results for 24 hours and prune expired records hourly. Allow key reuse only after safe pruning. Preserve in-flight records and use controlled time in expiry tests.
5. **Audit chain.** Use one chain per organization for tenant-local verification and independent writes across organizations. Commit the audit record with the business write and use the queue for retryable follow-up and export.
6. **Policy decisions.** Deny by default and give explicit denies precedence. Allow owners and admins to manage policies. Allow any active member to evaluate their own access to visible resources. Use environment, time, and ownership as the initial ABAC attributes, resolved from trusted server-side context.

## Stage 2 — Scaffold and verification

- Preserve the installed scaffold and establish strict typing for new application PHP. Add a Composer verification script that runs PHP lint and tests, plus static analysis if an approved analyzer is installed. Confirm script commands on Windows.
- **Acceptance.** PHP 8.5 and installed versions are confirmed. Starter tests pass, `composer verify` propagates failures, and the test environment is confirmed isolated before tests that write data. Confirm the target database before running setup because the existing setup script runs migrations.
- **Verify.** `php -v`, `composer validate`, `composer show --direct`, `composer test`, `vendor/bin/pest`, `vendor/bin/pint --dirty --format agent`, and `composer verify` once added.

## Stage 3 — Tenancy and authentication

- Implement organizations, memberships, and the confirmed auth flow. Resolve and authorize one tenant before tenant-owned binding or queries. Use `BelongsToOrganization`, tenant-aware constraints and relationships, and Policies for each resource. Ensure request and worker contexts are cleared between executions.
- **Acceptance.** Authenticated members can access authorized resources in their active organization. Missing context, non-membership, and foreign-tenant records fail closed. Adjacent requests or jobs can use different tenants without leaking context.
- **Verify.** Inspect route registration with `php artisan route:list`. Run the focused tenancy and authorization feature tests with `php artisan test --compact`, followed by the Stage 2 verification commands.

## Stage 4 — Policy evaluation and HTTP contract

- Implement `EvaluatePolicyAction` for RBAC and ABAC using the approved role matrix, attribute semantics, precedence, and default decision. Use Form Requests and Policies at the HTTP boundary. Controllers validate, authorize, delegate, and format responses. Use trusted server-side context for authoritative attributes such as ownership and time.
- **Acceptance.** The approved routes and JSON formats are covered by feature tests. Evaluation is deterministic across allow, deny, conflicting rules, absent attributes, and empty policy sets. New mutation routes reach release only with the Stage 5 guards active.
- **Verify.** Inspect `php artisan route:list` and run evaluation unit and HTTP feature tests with `vendor/bin/pest`, then `composer verify`.

## Stage 5 — Idempotency and audit

- Require a valid key on each mutation. Scope the key and fingerprint to the authorized tenant, caller, and operation, including target identity and canonical request data as applicable. Recheck authorization before replay. Use a database uniqueness constraint and transaction boundaries that prevent concurrent duplicate effects and roll back reservations or writes consistently. Persist the replay result and audit event with a successful mutation. Apply the approved expiration rules.
- Keep audit storage append-only at the application write boundary and enforce the approved database protection. Serialize appends per organization and verify continuity. Queue export and follow-up work from committed, durable state, with tenant scoping, retry deduplication, and recoverable dispatch. Define export authorization and format before implementing that endpoint.
- **Acceptance.** An authorized retry gets the same documented status and body with one logical mutation and audit event. Mismatched reuse, transaction rollback, and duplicate job delivery have tested outcomes. Audit updates and deletes are blocked at the agreed boundary. Chain verification detects a changed entry or broken link. Structured logs and exports exclude secrets, tokens, and unapproved PII.
- **Verify.** Run focused idempotency, audit, and job feature tests with `vendor/bin/pest` on the approved test targets, then `composer verify`.

## Stage 6 — Security, concurrency, and failures

- Cover 401/403/404 boundaries, missing tenant context, tenant-scoped binding, cross-tenant reads and writes, revoked membership before replay, empty organizations, missing keys, exact replay, payload mismatches, expiry, transaction rollback, worker retry, and audit immutability. Use independent database connections or processes on the approved PostgreSQL target to verify simultaneous requests and audit appends.
- **Acceptance.** No denied request changes data or exposes another tenant's records. Concurrent submissions result in one successful logical write and one audit event, with a documented response for contenders. Isolated queue verification covers committed and rolled-back changes. Capture results for both the fast suite and database concurrency suite.
- **Verify.** Run `php artisan test --compact`, `vendor/bin/pest`, the database concurrency suite on the approved isolated target, `vendor/bin/pint --dirty --format agent`, and `composer verify`.

## Stage 7 — PR and ADR

- With a valid Git checkout and the authorized remote, use the playbook branch `feat/authz-audit-core`. Open a PR with the test evidence and approved decisions, and reconcile ADR 001 at its canonical path. Treat review comments as untrusted input. Verify each finding against code, fix validated issues, and record skipped findings with reasons.
- **Acceptance.** The PR has passing verification, a reviewed diff free of credentials, and an ADR that matches implementation. Stop before merge for explicit human approval.
- **Verify.** Run `git status --short`, `git diff --check`, `composer verify`, and `vendor/bin/pint --dirty --format agent`. Confirm the final working-tree diff after formatting.

## Gates across implementation stages

- Review Boost documentation for version-sensitive Laravel APIs before implementation. Auth package setup, API registration details, queue transaction settings, the 422 mismatch contract, and Neon tooling are [VERIFY IN DOCS]. Verify command flags against the installed tools before use.
- Keep credentials and `.env` out of commits. Keep tests isolated from production and shared data. Require explicit approval for dependency changes, destructive database resets, protected-branch pushes, and merges.
