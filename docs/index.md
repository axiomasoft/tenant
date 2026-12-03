---
layout: home

hero:
  name: Tenant
  text: One isolation runtime for PHP and Laravel
  tagline: The host selects a tenant, the runtime verifies and activates it, runs your code, and restores the previous frame. Every failure denies.
  actions:
    - theme: brand
      text: Get started
      link: /getting-started/introduction
    - theme: alt
      text: Quick start
      link: /getting-started/quick-start
    - theme: alt
      text: Development
      link: /development/

features:
  - title: Explicit contexts
    details: A context is missing, central or active. Missing never means central, and a stale reference is never redirected to the current tenant.
  - title: Nested frames that restore
    details: run() and enter()/restore() form a LIFO stack. Participants are cleaned up in reverse order, and a failed restore poisons the runtime instead of continuing.
  - title: Deterministic composition
    details: Facilities declare capabilities, exclusive slots, order and replacements. The composition is compiled once and frozen.
  - title: Laravel facilities
    details: Guarded database, cache, session and storage, a request boundary that covers streamed responses, and signed scalar queue jobs.
  - title: PostgreSQL ownership
    details: Template clones, pooled databases, binding markers, export and delete receipts, cancellation and operator-driven recovery.
  - title: Panels
    details: An optional bridge that admits Packman panel entry inside the same runtime.
---
