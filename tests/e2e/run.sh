#!/usr/bin/env bash
# Parcours navigateur du tableau de bord contre une instance `stack` du profil
# vactory_starter_kit (docs/dev-stack.md du profil).
#
#   tests/e2e/run.sh <instance> [options de playwright test]
#
# 1. Copie le module (cet arbre de travail) à la place de vactory_dashboard
#    dans le site de l'instance (E2E_SKIP_INSTALL=1 pour garder celui du site).
# 2. Prépare le site (fixtures/setup.php : thème vactory_admin, module, type de
#    contenu, vocabulaire, contenus, termes, compte qui peut seulement créer des
#    termes) ; fixtures/cleanup.php à la fin (E2E_KEEP=1 pour garder).
# 3. Demande deux liens de connexion à usage unique (`stack uli`, compte
#    administrateur stack_editor et compte créateur de termes), passés à
#    Playwright par variables d'environnement : ni affichés ni écrits.
#
# Variables :
#   STACK            commande stack (défaut : `stack` du PATH, sinon
#                    $VACTORY_STARTER_KIT/scripts/stack/stack)
#   E2E_OUTPUT_DIR   traces, captures, vidéos (défaut : tests/e2e/test-results)
#   E2E_REPORT_DIR   rapport HTML (défaut : tests/e2e/playwright-report)
set -euo pipefail

here="$(cd "$(dirname "$0")" && pwd)"
repo="$(cd "$here/../.." && pwd)"

inst="${1:-}"
if [[ -z "$inst" || "$inst" == -* ]]; then
  echo "usage : $0 <instance> [options de playwright test]" >&2
  exit 2
fi
shift

if [[ -z "${STACK:-}" ]]; then
  if command -v stack >/dev/null 2>&1; then
    STACK="$(command -v stack)"
  elif [[ -n "${VACTORY_STARTER_KIT:-}" && -x "$VACTORY_STARTER_KIT/scripts/stack/stack" ]]; then
    STACK="$VACTORY_STARTER_KIT/scripts/stack/stack"
  else
    echo "commande stack introuvable : STACK=<chemin>/scripts/stack/stack ou VACTORY_STARTER_KIT=<dépôt du profil>" >&2
    exit 2
  fi
fi

drush() { "$STACK" drush "$inst" "$@" </dev/null; }

base_url="$("$STACK" url "$inst" </dev/null)"
[[ "$base_url" == http* ]] || { echo "stack url $inst : adresse introuvable" >&2; exit 1; }
drupal_root="$("$STACK" info "$inst" --json </dev/null | python3 -c 'import json,sys; print(json.load(sys.stdin)["drupal"]["path"])')"
[[ -d "$drupal_root" ]] || { echo "site de l'instance introuvable : $drupal_root" >&2; exit 1; }

# Chemin du module dans le site (relatif à la racine Drupal), installé ou non.
module_path="$(drush php:eval 'echo \Drupal::service("extension.list.module")->getPath("vactory_dashboard");' | tail -n 1)"
[[ "$module_path" == */vactory_dashboard && "$module_path" != /* && "$module_path" != *..* ]] \
  || { echo "chemin du module inattendu : $module_path" >&2; exit 1; }

if [[ "${E2E_SKIP_INSTALL:-}" != 1 ]]; then
  rsync -a --delete \
    --exclude .git --exclude node_modules --exclude test-results --exclude playwright-report \
    "$repo/" "$drupal_root/$module_path/"
  drush cr >/dev/null
fi

setup_json="$(drush php:script "$module_path/tests/e2e/fixtures/setup.php" | tail -n 1)"
[[ "$setup_json" == '{'* ]] || { echo "préparation du site en échec : $setup_json" >&2; exit 1; }

cleanup() {
  if [[ "${E2E_KEEP:-}" != 1 ]]; then
    drush php:script "$module_path/tests/e2e/fixtures/cleanup.php" >/dev/null || echo "nettoyage en échec" >&2
  fi
}
trap cleanup EXIT

cd "$here"
if [[ ! -x node_modules/.bin/playwright ]]; then
  npm ci --no-audit --no-fund >/dev/null
fi
npx playwright install chromium >/dev/null

# Liens de connexion : variables d'environnement du seul processus Playwright.
admin_login="$("$STACK" uli "$inst" stack_editor </dev/null | tail -n 1)"
creator_login="$("$STACK" uli "$inst" e2e_dashboard_term_creator </dev/null | tail -n 1)"
[[ "$admin_login" == http* && "$creator_login" == http* ]] || { echo "stack uli $inst : pas de lien de connexion" >&2; exit 1; }

status=0
E2E_BASE_URL="$base_url" \
E2E_LOGIN_URL_ADMIN="$admin_login" \
E2E_LOGIN_URL_TERM_CREATOR="$creator_login" \
E2E_SETUP="$setup_json" \
E2E_DRUSH="$STACK drush $inst" \
  npx playwright test "$@" || status=$?
exit "$status"
