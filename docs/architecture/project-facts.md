# Project facts
Approval targets for the Software Factory agents. Changed only with the owner's agreement.
The rest of the project facts (product, constraints, repository, preferences) are kept locally in
`docs/factory/project-facts-local.md` (git-ignored); agents read that file next.

## Preferences
- Approvals: prod-only
- Prod targets: branch:main, branch:master, branch:trunk, branch:prod, branch:production, branch:live, branch:deploy, branch:gh-pages, branch:release/*, branch:release-*, branch:hotfix/*, tag:*, cmd:`./scripts/upgrade.sh --prod`
- Non-prod targets: branch:develop
