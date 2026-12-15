#!/usr/bin/env bash
# Deploy 45s to https://wkapp.com/45/ by hand.
#
# Normally you don't need this: pushing to main deploys through GitHub
# Actions (.github/workflows/deploy.yml). This script runs the same thing
# directly. It deploys what is on GitHub's main branch, not your working
# tree, so push first.
#
# Needs an ssh alias "wkapp" (wkappc5@wkapp.com, port 2222).
set -euo pipefail
ssh wkapp '~/bin/deploy-45'
