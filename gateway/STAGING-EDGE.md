# Staging-only edge (issue #309)

The staging Worker is checkout-only. It uses the existing authenticated core checkout contract and fixed `primary` and `seller` roles. It does not accept Telegram webhooks or notification requests and does not use a bot sender; bot credentials and the tester recipient policy stay on the staging host. The normal `worker.mjs` and production configuration are not selected by this profile.

Worker configuration still requires a staging-specific peer identity, shared gateway credential, and approved HTTPS core ingress. Do not copy production credentials or remove the staging access gate. The profile does not publish routes or preview URLs.

## Host-side notice delivery (not yet implemented)

Keep actual bot sending behind the existing staging Telegram Bridge recipient policy. A host-local dispatcher must use the existing persistent Notices pending/claim/ack contract, fixed role mapping and approved tester allowlist. It must not expose a new public notification endpoint; uncertain results remain review/sending, with no automatic duplicate delivery. Verify the isolated test tenant and credential identity before enabling it. This change is separate from the Worker candidate: its real integration and native tester evidence remain open.

## Local checks

`node --test gateway/worker.staging.test.mjs` uses synthetic fixtures only. It demonstrates fail-closed missing configuration and rejection of routes outside the checkout scope. This is not a real provider, PWA, or Telegram acceptance test.
