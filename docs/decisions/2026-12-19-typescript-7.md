---
title: Typecheck with TypeScript 7.1, keep TypeScript 6 for ESLint's parser
description: The typecheck moves to TypeScript 7.1, the native compiler, with lint made type-aware on its tsgo backend and an es2025 target, while TypeScript 6 stays installed only because typescript-eslint's parser still needs the classic compiler API.
tags: [decision, tooling]
status: accepted
reviewed: 2026-12-19
code_refs:
  - package.json
  - eslint.config.js
  - tsconfig.json
  - vite.config.ts
  - .github/dependabot.yml
---

# Typecheck with TypeScript 7.1, keep TypeScript 6 for ESLint's parser

**Status:** Accepted (owner call in #2504, 2026-11-26; merge gate relaxed 2026-12-05; built in the `epic/ts-7` PR #2509, finished by #2738)

## Context

[[2026-09-30-audit-considered-and-rejected]] kept TypeScript on 6 until `typescript-eslint` accepted 7.x, because its parser is what resolves `typescript`. TypeScript 7.1.2, the first 7.1 stable, shipped on 2026-12-17. On 2026-12-19, `typescript-eslint` 8.76.0 still declares `typescript >=4.8.4 <6.1.0`, and TypeScript 7's root export is only `lib/version.cjs`, so the parser can't run on it yet. Its type-aware side can: `typescript-estree` has an optional `@typescript/native` peer for the `tsgo` backend, and 7.1.2 satisfies it.

## Decision

We moved to TypeScript 7.1 without waiting for the parser, running the two compilers side by side:

- `npm run typecheck` runs 7.1 from the `@typescript/native` alias in [package.json](../../package.json). The root `typescript` stays 6 for ESLint's parser.
- Lint is type-aware: `recommendedTypeChecked` through `projectService` with `EXPERIMENTAL_backend: 'tsgo'` in [eslint.config.js](../../eslint.config.js). Each finding is fixed or disabled inline with a reason.
- `target` and `lib` in [tsconfig.json](../../tsconfig.json) and the build target in [vite.config.ts](../../vite.config.ts) are `es2025`. The browser floor is Safari 26 / Chrome 136 / Firefox 138, and `es2026` waits until every current browser ships its APIs.

## Consequences

- The typecheck is about 10x faster in Sail (5.3 s to 0.54 s warm) with about 31% less peak memory, measured in #2509.
- Two compilers stay installed, and which one `node_modules/.bin/tsc` links to depends on npm's link order, so `typecheck` calls the 7.1 binary by path.
- The Dependabot ignore on `typescript` majors in [dependabot.yml](../../.github/dependabot.yml) stays, because the root `typescript` must remain 6 for the parser.
- TypeScript 6 is removed under #2563 when a `typescript-eslint` release accepts 7.x: the alias becomes plain `typescript` and `typecheck` goes back to `tsc`.

## See also

- [[2026-09-30-audit-considered-and-rejected]]
- [[2026-10-08-node-26]]
