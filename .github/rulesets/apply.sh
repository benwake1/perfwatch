#!/usr/bin/env bash
# Applies the rulesets in this folder to the GitHub repository, creating or
# updating each one by name. GitHub only allows rulesets on a private repository
# with a paid plan, so run this right after making the repository public:
#
#   .github/rulesets/apply.sh            # the repository of the current checkout
#   .github/rulesets/apply.sh owner/repo
#
# Also turns on secret scanning, push protection and Dependabot alerts, which
# are free on public repositories. Needs gh, signed in as a repository admin.
set -euo pipefail
cd "$(dirname "$0")"
repo="${1:-$(gh repo view --json nameWithOwner --jq .nameWithOwner)}"

for file in *.json; do
  name=$(jq -r .name "$file")
  id=$(gh api "repos/$repo/rulesets" --jq ".[] | select(.name == \"$name\") | .id")
  if [ -n "$id" ]; then
    gh api -X PUT "repos/$repo/rulesets/$id" --input "$file" --silent && echo "Updated ruleset \"$name\""
  else
    gh api -X POST "repos/$repo/rulesets" --input "$file" --silent && echo "Created ruleset \"$name\""
  fi
done

gh api -X PATCH "repos/$repo" --silent --input - <<'JSON'
{ "security_and_analysis": {
    "secret_scanning": { "status": "enabled" },
    "secret_scanning_push_protection": { "status": "enabled" } } }
JSON
gh api -X PUT "repos/$repo/vulnerability-alerts" --silent
echo "Secret scanning, push protection and Dependabot alerts are on for $repo"
