# Context Contract — authz-policy-lab (Laravel)

Fill in exact names once `docs/plan.md` is approved. Treat these as canonical across prompts.

- **Repo / App:** `authz-policy-lab` (Multi-Tenant RBAC/ABAC Policy Engine & Immutable Audit Trail)
- **Framework:** Laravel (PHP) — [VERIFY IN DOCS for exact Laravel/PHP minor version in workspace]
- **Tenancy Model:** Shared DB with `organization_id` scoping + Laravel global scopes + Policies (fail-closed)
- **Roles Enum:** `org_owner | org_admin | member | auditor | viewer` (single active org context per request)
- **Core Entities:** `organizations`, `users`, `memberships`, `policies`, `resources`, `audit_logs`, `idempotency_keys`
- **State / Mutation Rules:**
  - All state changes go through Actions/Services (thin controllers)
  - Mutating endpoints require `Idempotency-Key` header + payload hash check
  - Audit records are append-only (no update/delete paths)
- **Env Var Names:** `APP_KEY`, `DB_CONNECTION`, `DB_DATABASE`, `QUEUE_CONNECTION`, `CACHE_STORE`
- **Out of Scope v1:** Live card billing/Stripe payouts, mobile mascot/3D landing pages, multi-region active-active replication
