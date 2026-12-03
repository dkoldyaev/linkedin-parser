# @parser-as-service/parsers (synced copy)

`src/` is a **generated copy** of [`parser-api/src/lib`](https://github.com/dkoldyaev/parser-api) used by the
browser extension, which parses vacancy pages locally so that page HTML (user data, session tokens) never
leaves the browser.

Do not edit `src/` here. To change a parser:

1. Change it in `parser-api` (`src/lib`), test, commit, tag (`git tag v1.x.y && git push --tags`).
2. In this repo: `npm run parsers:sync -- --ref v1.x.y` (expects `../parser-api` or `PARSER_API_DIR`).
3. Rebuild the extension: `npm run extension:build`.

`parser-api.lock.json` records the source ref/commit and file hashes; `npm run parsers:check` (also run by
`extension:build` and `test:parsers`) fails if `src/` was edited by hand.
