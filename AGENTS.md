# Working on NOVA for Craft

## Public contributions

- Write issues, pull requests, commit messages and release notes for developers installing the integration. Describe the CMS behavior and use synthetic examples.
- Keep customer identities, domains, site exports, screenshots of customer systems, support conversations and internal tracker links out of the repository. Use local fixture URLs and fictional entries in tests.
- Keep credentials in the environment or ignored local files. Check staged files, test output, CI logs and the release archive for tokens, signing secrets, private configuration and identifying data. If sensitive material has already been committed, notify a maintainer privately before pushing or opening a public issue.
- Use the existing `feature/` or `fix/` branch conventions. In pull requests, explain why the change is needed, what existing behavior it affects and how it was verified. Respond to review feedback with the rationale for the resolution.

## Publishing changes

- Use an authorized local fixture to verify CMS changes. For a new field type, check discovery, preview selection and highlighting, mapping, omission, sync and the rendered result in an unpublished channel entry.
- For delivery changes, exercise the signed ready notification, native permissions, destination and locale, receipt, update and replay. Verify that a replay keeps the same native ID and that unrelated editor changes survive.
- Check existing saved layouts and run the relevant regression tests. Document the CMS, PHP and extension versions used when extending compatibility.
- Tag releases as `vX.Y.Z` and title them `X.Y.Z`. Start the release notes with the changes. Verify the downloadable ZIP and SHA-256 checksum without GitHub credentials.
