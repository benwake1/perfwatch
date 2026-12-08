# PerfWatch in CI

`perfwatch.sh` marks a release, or lab-tests a staging build and fails the job when a page misses the site's budgets or gets noticeably slower than production. It needs only `sh`, `curl` and `jq`.

| | How to run it | Result on the pull request | Token for that |
|---|---|---|---|
| GitHub | `benwake1/perfwatch/integrations/github-action@v1` | A comment, updated on each push, plus the job summary and error annotations | The workflow's own token, with `pull-requests: write` |
| Bitbucket | A step with `image: ghcr.io/benwake1/perfwatch-ci:1` | A Code Insights report and the Tests tab, with no token; a comment too if you add a token | `PERFWATCH_BITBUCKET_TOKEN` (optional) |
| Anything else | The image, or the script from `APP_URL/ci/perfwatch.sh` | `perfwatch-report/junit.xml` for your CI's test report | |

Site settings → Install in PerfWatch shows each config with your address and staging host filled in.

## How it fits your release

It's two steps, at two points in your pipeline:

1. **Before release: check staging.** On a pull request, your pipeline deploys the change to staging, then runs `perfwatch.sh check`. PerfWatch lab-tests whatever staging is serving at that moment and compares it with production. It doesn't deploy anything itself and can't tell which code staging is running, so run the check after your staging deploy has finished, and don't let another branch deploy to the same staging in between.
2. **On release: mark it.** When the change is merged to `main` (or `master`) and deployed to live, run `perfwatch.sh deploy`. That puts a release marker on PerfWatch's charts, and its release verdict then compares real visitors before and after. That is the measure of what the change did to live; the staging check is a lab prediction made before it.

## Setting it up

1. Copy the site's deploy token from Site settings → Install, and save it in your CI as a secret named `PERFWATCH_TOKEN`.
2. To check staging, list its host under **Staging checks** in the site's settings.
3. Add the config below, after the step that deploys to staging.

### GitHub

```yaml
# .github/workflows/perfwatch.yml
on:
  pull_request:
jobs:
  staging-check:
    runs-on: ubuntu-latest
    permissions:
      contents: read
      pull-requests: write
    steps:
      - uses: benwake1/perfwatch/integrations/github-action@v1
        with:
          url: https://perfwatch.example.com
          token: ${{ secrets.PERFWATCH_TOKEN }}
          mode: check
          base-url: https://staging.example.com
```

See [the action's README](../github-action/README.md) for every input.

### Bitbucket Pipelines

```yaml
# bitbucket-pipelines.yml
pipelines:
  pull-requests:
    '**':
      - step:
          name: PerfWatch staging check
          image: ghcr.io/benwake1/perfwatch-ci:1
          script:
            - export PERFWATCH_URL=https://perfwatch.example.com
            - export PERFWATCH_BASE_URL=https://staging.example.com
            - perfwatch check
```

- Add `PERFWATCH_TOKEN` under Repository settings → Repository variables, and tick **Secured**.
- The result shows in the pull request's **Reports** panel (Code Insights) and the step's **Tests** tab. Neither needs a token.
- For a comment on the pull request too, add one of these as a secured variable:
  - `PERFWATCH_BITBUCKET_TOKEN`: a repository or workspace access token with pull request write access.
  - Or, on plans without access tokens, an Atlassian API token with Bitbucket's `write:pullrequest` scope in `PERFWATCH_BITBUCKET_TOKEN`, and its account's email in `PERFWATCH_BITBUCKET_USER`.

### Other CI systems

```sh
curl -fsS https://perfwatch.example.com/ci/perfwatch.sh -o perfwatch.sh
PERFWATCH_URL=https://perfwatch.example.com PERFWATCH_BASE_URL=https://staging.example.com sh perfwatch.sh check
```

Point your CI's test report at `perfwatch-report/junit.xml`. It doesn't comment on pull requests outside GitHub and Bitbucket. GitLab support is planned.

## Variables

| Variable | Default | |
|---|---|---|
| `PERFWATCH_URL` | required | Your PerfWatch address |
| `PERFWATCH_TOKEN` | required | The site's deploy token. Without it the script skips and exits 0, as on pull requests from forks, which don't get secrets. |
| `PERFWATCH_RELEASE` | the commit SHA | Release name shown in PerfWatch |
| `PERFWATCH_BASE_URL` | | `check`: the staging address |
| `PERFWATCH_PATHS` | the site's lab pages | `check`: paths, separated by spaces |
| `PERFWATCH_DEVICES` | the site's lab devices | `check`: `mobile`, `desktop` or both |
| `PERFWATCH_A11Y` | `false` | `check`: `true` also fails on new serious or critical accessibility issues; `warn` reports them only |
| `PERFWATCH_TIMEOUT` | `20` | `check`: minutes to wait |
| `PERFWATCH_REPORT_DIR` | `perfwatch-report` | `check`: where `report.md`, `junit.xml` and `check.json` go |

Exit codes: 0 passed, 1 failed, 2 PerfWatch refused the request or the check timed out.

## Tests

`test/run.sh` runs the script against a stand-in for PerfWatch, GitHub and Bitbucket (`test/mock.php`). It needs `php`, `curl` and `jq`. Set `TEST_SH=dash` to try another shell.
