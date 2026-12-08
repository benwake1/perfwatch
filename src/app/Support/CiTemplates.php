<?php

namespace App\Support;

use App\Models\Site;

/**
 * Ready-made CI configs for Site settings → Install: each marks releases on
 * the main branch and, when the site has a staging host, checks staging on
 * pull requests and reports on them. The deploy token is never in them; each
 * says which secret to create.
 */
class CiTemplates
{
    /** @return array<string, string> provider => config file */
    public static function all(Site $site, string $base): array
    {
        return ['github' => self::github($site, $base), 'bitbucket' => self::bitbucket($site, $base)];
    }

    public static function github(Site $site, string $base): string
    {
        $staging = $site->staging_hosts[0] ?? null;
        $check = $staging ? <<<YAML

  # Before release: lab-tests staging and comments the result on the pull request.
  # It tests whatever staging serves, so it must run after the step that deploys
  # this pull request to staging (add that step, or a needs: on that job).
  staging-check:
    if: github.event_name == 'pull_request'
    runs-on: ubuntu-latest
    permissions:
      contents: read
      pull-requests: write
    steps:
      - uses: benwake1/perfwatch/integrations/github-action@v1
        with:
          url: $base
          token: \${{ secrets.PERFWATCH_TOKEN }}
          mode: check
          base-url: https://$staging
YAML : '';
        $on = $staging ? "\n  pull_request:" : '';

        return <<<YAML
# .github/workflows/perfwatch.yml
# Add the site's deploy token as a repository secret named PERFWATCH_TOKEN.
name: PerfWatch
on:
  push:
    branches: [main]$on
jobs:$check

  # On release: marks it in PerfWatch, whose release verdict then compares real
  # visitors before and after. Run it after your live deploy.
  release:
    if: github.event_name == 'push'
    runs-on: ubuntu-latest
    steps:
      - uses: benwake1/perfwatch/integrations/github-action@v1
        with:
          url: $base
          token: \${{ secrets.PERFWATCH_TOKEN }}

YAML;
    }

    public static function bitbucket(Site $site, string $base): string
    {
        $staging = $site->staging_hosts[0] ?? null;
        $check = $staging ? <<<YAML

  # Before release: lab-tests staging on each pull request. The result shows in the pull request's
  # Reports panel and Tests tab; with PERFWATCH_BITBUCKET_TOKEN it's a comment too.
  # It tests whatever staging serves, so it must run after the step that deploys
  # this pull request to staging.
  pull-requests:
    '**':
      - step:
          name: PerfWatch staging check
          image: ghcr.io/benwake1/perfwatch-ci:1
          script:
            - export PERFWATCH_URL=$base
            - export PERFWATCH_BASE_URL=https://$staging
            - perfwatch check
YAML : '';
        $comment = $staging ? "\n# Optional, for a comment on the pull request: PERFWATCH_BITBUCKET_TOKEN, an access\n# token with pull requests: write (secured too)." : '';

        return <<<YAML
# bitbucket-pipelines.yml
# Repository settings → Repository variables: add PERFWATCH_TOKEN, the site's
# deploy token, and tick Secured.$comment
pipelines:$check

  # On release: marks it in PerfWatch, whose release verdict then compares real
  # visitors before and after. Run it after your live deploy.
  branches:
    main:
      - step:
          name: Mark the release in PerfWatch
          image: ghcr.io/benwake1/perfwatch-ci:1
          script:
            - export PERFWATCH_URL=$base
            - perfwatch deploy

YAML;
    }
}
