# Frontend dependency security

The frontend CI gate runs the audit-wrapper tests, vendor merge regression,
live npm audit and production build. Keep the audit fail-closed: an unavailable
registry or a newly discovered advisory is not a clean result. The existing
named, expiring advisory exception is not permission to allow other findings.

## Development process and local server dependencies

The npm and Yarn locks use `cross-spawn` 7.1.2 (the patched 7.1 line) and the
existing `engine.io` override pins 6.6.13. These address the Windows batch-file
argument escaping and unhandled upgrade-error advisories, respectively. They
are development-tool dependencies; the Socket.IO audit finding is resolved by
its patched Engine.IO dependency. Keep the existing audit exception unchanged.
Validate a clean install, both security regression suites, live audit and the
production build. Review emitted assets separately rather than assuming every
generated difference belongs to a development-only package update.

The frontend gate uses Node 22 (22.13 or later on that line).
Laravel Mix's HTML template loader uses
`html-loader` 5.1.0 and patched `parse5` 8.1.1. Mix's CSS optimizer retains
SVGO and uses `css-select` 7.0.0 with patched `domutils` 4.1.2. The scoped
overrides keep CSS and HTML processing enabled. Verify a clean install and the
complete frontend gate after changing these chains, since the new parser and
selector dependencies use ES modules. Update both lockfiles when the pins change.

For HTML templates, `html-loader` 5 requires a CommonJS module and awaits its
`minify` result. The local adapter in `tools/npm-compat/html-minifier-terser`
forwards that call to the ES module `html-minifier`. Keep the adapter and both
lockfiles aligned until the loader supports a patched minifier directly.
Run `npm run test:vendor-security` to exercise the loader after a clean install.

## Shepherd's embedded merge helper

Shepherd 12.0.6 retains its MIT license and published browser distribution.
It embeds an older `deepmerge-ts` implementation, so overriding the npm
dependency alone does not patch the browser code. The npm override and Yarn
resolution pin the patched helper to 8.0.0; the scoped webpack loader replaces
the embedded helper's sole entry point with an import from that patched helper.
All three tour merge call sites use this entry point. Unknown distribution
shapes fail the build for explicit review instead of silently skipping the fix.

Keep the package-root import so webpack selects the ESM distribution matched
by the loader. Include Shepherd and its patched helper in Babel processing.
When changing either package, verify the actual published files, merge behavior
and generated bundle, not just an empty audit report. Regression coverage is in
`tests/Frontend/shepherd-safe-merge.test.cjs` and
`tests/Frontend/vendor-bundles.test.cjs`.

## Release assets

Deployment synchronizes checked-in public assets without running npm. Update
the affected generated bundles, styles/fonts and their manifest entries after
a verified production build. An isolated build proves compilation but does not
by itself replace the browser code served in production. Preserve unrelated
public assets and test the emitted tour, KaTeX and translation entry points.
Local dependency work never authorizes a commit, deployment or live operation.

A full Mix build can also overwrite maintained public-first scripts from older
resource copies. Review every generated difference before staging: a successful
build alone does not establish behavioral parity. In particular, preserve
reviewed round-robin scoring, fixture-reset protections and bracket sizing when
the build's source copy lacks them. A development-only dependency repair does
not require publishing those unrelated differences. Reconcile source ownership
in a separately reviewed scope; do not silently promote stale generated code or
discard unrelated user edits. Verify the retained security-sensitive vendor
bundles with the emitted-bundle smoke after excluding task-owned build drift.

## Verified local checks

On 2026-11-16 the scoped dependency changes produced a clean npm audit without
expanding its exception, and the full isolated production build completed.
Audit-wrapper tests passed (6); the pinned Shepherd merge regressions passed
(2), covering callbacks/arrays, prototype safety, recursive inputs and unknown
distribution rejection. The emitted bundle smoke exercises real tour navigation,
KaTeX inherited-trust protection and local-resource translation initialization.
Public vendor files match their updated manifest hashes. Repair-library
validation passed 3 tests and 418 assertions.

The related bracket/governance CI failures were invalid success-path fixtures:
score mutations need the reviewed revision after fixture setup, and scheduling
needs the owning Event. Their corrected fixtures and score-revision regressions
passed together: 50 tests and 230 assertions on PHP 8.5 with isolated SQLite.
No application authorization or stale-write protection was relaxed.

## i18next inherited built-in protection

The direct i18next dependency is pinned to 26.3.4, the first patched release for
[GHSA-6jcc-5g8w-32mx](https://github.com/advisories/GHSA-6jcc-5g8w-32mx)
(CVE-2026-63402). Earlier core versions could recurse into inherited built-ins
when deeply merging resource bundles with overwrite enabled, corrupting shared
functions and causing denial of service. Keep the security audit fail-closed;
this finding must not be added to its temporary exception.

The emitted i18n bundle regression initializes the existing language detector and
HTTP backend with local resources, checks interpolation, and deeply merges keys
matching inherited built-ins. Shared `hasOwnProperty`, `toString` and `valueOf`
functions must remain intact. The test restores built-in descriptors even when
checking a vulnerable historical bundle. A lockfile update alone is insufficient:
production serves the checked-in bundle and its matching manifest entry.

This is a major upgrade from the previous 21.9.2 pin. The existing import/export
entry point remains; no application custom initialization, legacy plural resources
or removed formatting API was found in the owning source. Review the upstream
[migration guide](https://www.i18next.com/misc/migration-guide) when adding such
features. i18next 24 and later require `Intl` and modern JSON plural formats;
26 removes the old `interpolation.format` and `initImmediate` options. The modern
Edge emitted-bundle smoke does not establish compatibility with every legacy
browser named in the repository's existing browserslist. No browser polyfill or
unrelated dependency change is included in this security fix.

Verified locally on 2026-11-25: the unchanged audit-wrapper and Shepherd merge
checks passed (8 tests total), and live npm audit reported zero vulnerabilities.
A fresh isolated full production build completed successfully. The emitted-bundle
harness reproduced the built-in corruption against the retained vulnerable
21.9.2 build, then passed against the patched build with the same attack and
plugin/interpolation checks. Only the affected i18n bundle and its matching
manifest value were copied to the checked-in public assets. These checks do not
establish a deployment or extend the legacy-browser compatibility claim above.
