# Repository rules

GitHub rulesets for this repository, kept here so they're reviewed like code. They take effect once the repository is public (GitHub Free doesn't allow rulesets on private repositories). Apply or update them with `.github/rulesets/apply.sh`.

- **`main.json`**: `main` only changes through a pull request, and the CI checks must pass before it merges. No approving review is required, so a sole maintainer can merge their own pull request. Review threads must be resolved, merges are merge commits or squash, and `main` can't be force-pushed or deleted. Repository admins can merge a pull request whose checks failed, but can't push to `main` directly.
- **`release-tags.json`**: `v*` tags can't be moved or deleted once pushed, because releases and the container images point at them. Admins can still fix a bad tag.

The repository settings (not rulesets, so already applied) allow merge commits and squash merges, not rebase merges, and delete a branch once its pull request merges.

If you rename a CI job, rename it in `main.json` too and run `apply.sh`, or pull requests wait for a check that never comes.
