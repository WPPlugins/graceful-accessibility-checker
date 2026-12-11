# Rebuilding Graceful Accessibility Checker

The readable sources are in `src/` (JavaScript and CSS). The compiled files in `build/` and the axe rule data in `assets/data/axe-rules.json` are generated from them.

Requirements: Node.js 20 or later and npm.

```
cd source-build
npm ci
npm run build
```

`build.mjs` bundles `src/runner`, `src/editor` and `src/admin` with esbuild (not identifier-minified), and builds `build/scanner.js` by placing axe-core 4.14.1 (`axe.min.js`, unchanged, with its Mozilla Public License 2.0 header) in front of the bundled `src/scanner` code. It also copies the axe-core licence files to `build/licenses/axe-core/` and writes `assets/data/axe-rules.json` from `axe.getRules()`.

axe-core source code: https://github.com/dequelabs/axe-core (version 4.14.1).

Tests and release tools from the development checkout are not part of this distribution.
