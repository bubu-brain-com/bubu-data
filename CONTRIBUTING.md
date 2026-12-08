# Contributing

Thanks for taking a look. Small, understandable improvements are welcome: clear bug reports, documentation fixes, focused tests and simpler workflows all help.

Use four spaces, readable blocks and a target width of 100 characters in first-party PHP, JavaScript and CSS. Keep HTML dialogs on readable lines and preserve form identifiers and field values. Limit routine formatting changes to the code being worked on. Keep third-party minified assets in their upstream format.

Before a larger change, discuss the problem and intended behavior with the maintainers. Prefer one focused change and explain why it helps. Keep the existing PHP/SQLite approach and avoid adding services or frameworks for a small task.

Describe how to reproduce a bug, the version and deployment mode, and what you expected. Use synthetic examples and remove private information. Security-sensitive findings belong in the private reporting process described in `SECURITY.md`.

Run the relevant checks from `docs/TESTING.md` in a disposable checkout. State which checks actually ran and which did not. Never include a live configuration, token, database, conversation archive or private media in a contribution.
