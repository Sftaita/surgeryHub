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

`docs/BACKLOG.md` is the central register of all remaining SurgicalHub work, across every
module. `docs/work-registry.json` (D-169) is the machine register used by the release inventory.
Keep both consistent: a delivery tracked in the registry must also appear in the backlog. Their
respective roles are open decision BL-110. Specialized roadmaps (e.g.
`docs/planning-v2-roadmap.md`) keep the technical detail; the backlog references them.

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
    also updates `docs/BACKLOG.md` (and `docs/work-registry.json` for deliveries).
