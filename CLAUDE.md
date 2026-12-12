# SurgicalHub — CLAUDE.md

## Project overview

SurgicalHub is a surgical management platform with:
- **Backend**: Symfony PHP (`backend/`)
- **Frontend**: React/TypeScript (`frontend/`)
- **Docs**: `docs/` — sources of truth for the project

## Sources of truth

Always consult these documents before making architectural or API decisions:

| File | Purpose |
|------|---------|
| `docs/api.md` | API contract — endpoints, request/response shapes |
| `docs/architecture.md` | System architecture and component responsibilities |
| `docs/decisions.md` | Architecture Decision Records (ADRs) |

When in doubt, the docs take precedence over inferred conventions.

## Backend conventions (Symfony PHP)

- **Authorization**: Strict RBAC via Symfony Voters. Never bypass or duplicate authorization logic outside of Voters.
- **Status transitions**: All entity status transitions go through dedicated endpoints — never inline state mutation in generic CRUD endpoints.
- **No business fallbacks**: Business rules are enforced server-side; the frontend must not implement fallback business logic.

## Frontend conventions (React/TypeScript)

- **No business fallbacks**: The frontend reflects server state. Do not implement client-side fallbacks that compensate for missing or ambiguous server responses.
- **Status transitions**: Trigger status changes via the dedicated backend endpoints; never derive or mutate status locally.

## Key rules summary

1. Read `docs/` before proposing API changes or new endpoints.
2. Authorization always goes through Symfony Voters — no ad-hoc permission checks.
3. Every status transition has its own endpoint.
4. The frontend trusts the backend; no business logic duplication on the client.

## Backlog governance (mandatory for every agent and contributor)

Roles of the documents (decision BL-110, 2026-12-12):

- **`docs/BACKLOG.md`** is the functional and operational reference for every chantier, across
  every module: status, priority, evidence, next action.
- **`docs/work-registry.json`** (D-169) is the structured technical register read by automated
  checks (release inventory). It does not repeat the backlog; the backlog links to it through
  its table « Correspondance avec le registre D-169 », one row per link, marked `livraison` or
  `suite`.
- **`CLAUDE.md`** (this section) sets the maintenance rules for both.
- **Specialized roadmaps** (`docs/planning-v2-roadmap.md`, `docs/history-and-notifications-roadmap.md`,
  deploy plans…) keep technical detail only. They are **never a source of truth for statuses**.

`node deploy/work-inventory/backlog-check.mjs` checks consistency on the shared entries:
- unique BL IDs, and every referenced BL defined;
- statuses valid for their section;
- every open registry item linked to a BL;
- compatible statuses for `livraison` links;
- open/closed alignment for `suite` links.

It runs in the required CI job `inventory`, so an inconsistent PR cannot be merged. Run it
together with `node deploy/work-inventory/inventory.mjs --check-registry` before pushing.

1. **Read the backlog first.** Consult `docs/BACKLOG.md` before starting any development.
2. **Register before implementing.** Add every newly validated chantier to the backlog before
   implementation starts.
3. **Use stable IDs.** Every chantier has a stable ID `BL-NNN`: never reused, never renumbered,
   kept when the item changes section. Reference it in branch names, commits, PRs and ADRs.
   Existing IDs (`D-xxx`, registry ids, GitHub `#n`) are listed alongside it, not replacing it.
4. **Track every anomaly and every postponed task.** Each one gets a backlog entry. A task
   that was deferred stays in the backlog with its reason and status (`BLOCKED`, `TODO`…).
   Nothing is dropped silently.
5. **Nothing lives only in a conversation.** Any decision, finding or follow-up from a session
   must end up in the backlog, an ADR, a GitHub issue or a document in Git.
6. **Use only these statuses:** `DONE`, `DEPLOYED`, `IMPLEMENTED_NOT_DEPLOYED`, `PARTIAL`,
   `IN_PROGRESS`, `TODO`, `BLOCKED`, `PROPOSED`, `OBSOLETE`, `UNKNOWN`. Each entry carries a
   priority P0–P3, its evidence (files, commit/PR, tests) and its next action.
7. **Prove every closure.** Moving an item to `DONE` / `DEPLOYED` / `OBSOLETE` must cite the
   evidence: commit or PR, tests run, and for `DEPLOYED` the production proof described below.
   An old document is not evidence; check the code.
8. **"Deployed" requires production proof.** The commit must be an ancestor of the release
   actually served (`readlink /opt/stack/apps/surgicalhub/current`, read-only). A tag, a merged
   PR or a document is not enough.
9. **Keep ideas separate from approved work.** Unvalidated ideas go to the backlog's "Propositions
   en attente de validation" section with status `PROPOSED`, and are never implemented without
   explicit validation (and an ADR when they change architecture or behaviour).
10. **Update the backlog with the work.** The PR that delivers, defers or reclassifies a chantier
    also updates `docs/BACKLOG.md`, plus `docs/work-registry.json` and the correspondence table
    when a registry item is added, reopened or closed.
