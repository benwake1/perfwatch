# PerfWatch GitHub Action

Marks a release in PerfWatch, or lab-tests a staging build and fails the job when it misses the site's lab budgets. It only calls PerfWatch's API with `curl`, so you can also copy `action.yml` into any repository as `.github/actions/perfwatch/action.yml`.

Save the site's deploy token (Site settings → Install) as a repository secret named `PERFWATCH_TOKEN`.

## Mark a release

```yaml
- uses: ./.github/actions/perfwatch
  with:
    url: https://perfwatch.example.com
    token: ${{ secrets.PERFWATCH_TOKEN }}
    release: ${{ github.ref_name }}   # optional, defaults to the commit SHA
```

## Check staging before going live

The staging host must be listed under **Staging checks** in the site's settings.

```yaml
- uses: ./.github/actions/perfwatch
  id: perf
  with:
    url: https://perfwatch.example.com
    token: ${{ secrets.PERFWATCH_TOKEN }}
    mode: check
    base-url: https://staging.example.com
    paths: / /checkout/cart     # optional, defaults to the site's lab pages
    devices: mobile             # optional
    accessibility: true         # optional, also fail on new serious or critical accessibility issues
    timeout-minutes: 20         # optional
```

The job fails when any page misses a budget or gets noticeably slower than live, prints a line per page, adds the result to the job summary, and sets two outputs: `status` (`passed` or `failed`) and `report-url`.

## Inputs

| Input | Default | |
|---|---|---|
| `url` | required | Your PerfWatch address |
| `token` | required | The site's deploy token |
| `mode` | `deploy` | `deploy` or `check` |
| `release` | commit SHA | Release name shown in PerfWatch |
| `base-url` | | `check`: the staging address |
| `paths` | site's lab pages | `check`: paths separated by spaces |
| `devices` | site's lab devices | `check`: `mobile`, `desktop` or both |
| `accessibility` | `false` | `check`: also scan the pages on staging and production, and fail on serious or critical accessibility issues production doesn't have. `warn` reports them without failing. Issues a recent production scan found on other pages, or marked accepted or not a real problem, don't count. Guidance only, not legal advice. |
| `timeout-minutes` | `20` | `check`: how long to wait |

Site settings in PerfWatch also shows a ready-made workflow with your address filled in.
