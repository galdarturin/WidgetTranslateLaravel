# Architecture and Product Decisions

## DEC-20261202-001: Keep complete alternates on translated pages

- Status: accepted
- Date: 2026-12-02
- Context: Live integration testing showed that package SEO injection removed remote language alternates and retained only locally cached language variants.
- Decision: Complete translated pages include one self-canonical and alternates for all configured target languages, the source language and x-default. Source-page and sitemap readiness rules remain snapshot-based. Format only direct head children and retain original body and raw-element content.
- Rationale: This implements the requested service-wide alternate set without letting local request order change translated-page metadata or rewriting sensitive body whitespace.
- Alternatives considered: Only advertise cached targets; rewrite the entire document; preserve stale plugin metadata.
- Consequences: Enabled targets may be advertised before a local snapshot exists. Existing cached snapshots require refresh during rollout.
- Affected modules and features: MOD-DELIVERY, FEAT-SEO
- Related files: `src/NewtxtManager.php`, `src/Html/SeoMetadataInjector.php`, `tests/Feature/SeoMiddlewareIntegrationTest.php`, `tests/Unit/SeoMetadataInjectorTest.php`
- Supersedes: none
- Superseded by: none

## DEC-20261206-001: Rebrand without changing integration identities

- Status: accepted
- Date: 2026-12-06
- Context: The service owner requested a new domain and visible TranslateSEO name.
- Decision: Switch service origins and visible branding, preserve package/plugin identifiers, public headers, namespaces, keys and storage identities. Advance the cache policy and publish a new package version after the new service is live.
- Rationale: Installed sites must remain upgradeable without re-registering credentials or losing stored content.
- Alternatives considered: Rename package and storage keys; require every site to reconnect.
- Consequences: Old service hosts must remain available until consumers upgrade. Host CSP/configuration and provider settings require a coordinated rollout.
- Affected modules and features: FEAT-DOMAIN-MIGRATION
- Related files: `PROJECT_MAP.md`, `.ai/PROJECT_STATE.md`
- Supersedes: none
- Superseded by: none
