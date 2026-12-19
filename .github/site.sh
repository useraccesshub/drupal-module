#!/bin/sh
# Builds the Drupal site the module's tests run in, in ./drupal, the way
# the operations repo's local-sites/build.sh builds the test sites, with
# drupal/core-dev added.
#
#   .github/site.sh <core> <php> [more dev packages...]
#
# <php> is the PHP the tests run on: Composer resolves for it, though it
# runs on a newer one. Composer's security-advisory block is off, as these
# are old cores on purpose.
set -eu
core=$1
php=$2
shift 2

case "$core" in
  8.[0-8].*)
    # Drupal 8.8 and earlier: the release tarball. Its Composer scaffold
    # plugins need Composer 1, so they're dropped; the tarball has the
    # files they would scaffold.
    curl -fsSL "https://ftp.drupal.org/files/projects/drupal-$core.tar.gz" | tar -xz
    mv "drupal-$core" drupal
    cd drupal
    composer config --no-plugins allow-plugins true
    composer config --no-plugins platform.php "$php"
    composer config --no-plugins audit.block-insecure false
    composer config --no-plugins policy.advisories.block false
    composer remove --no-update --no-plugins drupal/core-composer-scaffold drupal/core-project-message drupal/core-vendor-hardening
    composer require --no-update "composer/installers:^1.12" "drupal/core-recommended:$core"
    ;;
  *)
    composer create-project --no-install --no-interaction "drupal/recommended-project:$core" drupal
    cd drupal
    composer config --no-plugins allow-plugins true
    composer config --no-plugins platform.php "$php"
    composer config --no-plugins audit.block-insecure false
    composer config --no-plugins policy.advisories.block false
    # The recipe allows any later core of its major version: pin it.
    composer require --no-update "drupal/core-recommended:$core" "drupal/core-composer-scaffold:$core" "drupal/core-project-message:$core"
    ;;
esac
composer require --no-update --dev "drupal/core-dev:$core" "$@"
composer update --no-interaction --no-progress -W
