#!/usr/bin/env bash

# Set default compose file relative to this script's location
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
export COMPOSE_FILE="${COMPOSE_FILE:-${SCRIPT_DIR}/../compose.yml}"
# Disable TTY if stdin or stdout is not a terminal
TTY_FLAG=""
if [[ ! -t 0 ]] || [[ ! -t 1 ]]; then
  TTY_FLAG="-T"
fi

# Helper function for docker compose exec
CONTAINER_COMPOSE="${CONTAINER_COMPOSE:-${DOCKER_COMPOSE:-docker compose}}"
dc_exec() {
  # shellcheck disable=SC2086
  ${CONTAINER_COMPOSE} exec ${TTY_FLAG} "$@"
}

# shellcheck disable=1091
[[ -f "${SCRIPT_DIR}/.env" ]] && source "${SCRIPT_DIR}/.env"

ADMIN_USERNAME="${ADMIN_USERNAME:-admin}"
ADMIN_PASSWORD="${ADMIN_PASSWORD:-ChangeTheP@ssw0rd}"
ADMIN_EMAIL="${ADMIN_EMAIL:-admin@example.com}"
JOOMLA_DB_HOST="${JOOMLA_DB_HOST:-mysql}"
JOOMLA_DB_NAME="${JOOMLA_DB_NAME:-joomla}"
JOOMLA_DB_PREFIX="${JOOMLA_DB_PREFIX:-jos_}"
JOOMLA_DB_PASSWORD="${JOOMLA_DB_PASSWORD:-${MYSQL_ROOT_PASSWORD:-secret}}"
JOOMLA_DB_USER="${JOOMLA_DB_USER:-root}"
JOOMLA_COOKIE_DOMAIN="${JOOMLA_COOKIE_DOMAIN:-}"
DEV_HTTPS_PORT="${DEV_HTTPS_PORT:-8443}"
# Space- or comma-separated opt-in CAS servers next to Keycloak's (see .devcontainer/README.md).
CAS_E2E_SERVERS="${CAS_E2E_SERVERS:-}"
if [[ ! "${DEV_HTTPS_PORT}" =~ ^[0-9]+$ ]]; then
  echo "DEV_HTTPS_PORT must be a port number, got: ${DEV_HTTPS_PORT}" >&2
  exit 1
fi

# Helper function for MySQL operations
joomla_mysql() {
  # Always use -T for MySQL operations (no TTY needed)
  # shellcheck disable=SC2086
  ${CONTAINER_COMPOSE} exec -T -e MYSQL_PWD="${JOOMLA_DB_PASSWORD}" mysql mysql -u"${JOOMLA_DB_USER}" "${JOOMLA_DB_NAME}" "$@"
}

echo "Waiting for Joomla container to initialize ..."
for i in $(seq 1 60); do
  if dc_exec joomla test -f index.php && dc_exec joomla test -f libraries/src/Version.php; then
    echo "Joomla files are ready (attempt ${i})"
    break
  fi
  if [[ "${i}" -eq 60 ]]; then
    echo "ERROR: Joomla container initialization timed out after 60 seconds"
    exit 1
  fi
  sleep 1
done

# Install CA certificate for SSL connections (for Joomla to trust Keycloak)
if dc_exec joomla test -f /run/secrets/ca.pem; then
  echo "Installing CA certificate for SSL connections ..."
  dc_exec joomla cp /run/secrets/ca.pem /usr/local/share/ca-certificates/dev-ca.crt
  dc_exec joomla update-ca-certificates
fi

echo "Checking database ..."
for _ in $(seq 1 20); do
  # Always use -T for MySQL operations (no TTY needed)
  # shellcheck disable=SC2086,SC2312
  ${CONTAINER_COMPOSE} exec -T -e MYSQL_PWD="${MYSQL_ROOT_PASSWORD:-secret}" mysql mysql -uroot -e 'show databases;' 2>/dev/null | grep -qF 'joomla' && break
  sleep 1
done

if ! dc_exec joomla test -f configuration.php && dc_exec joomla test -f installation/joomla.php; then
  # https://docs-next.joomla.org/docs/command-line-interface/joomla-cli-installation
  dc_exec --user www-data joomla php installation/joomla.php install \
    --site-name DEMO \
    --admin-user ADMIN  \
    --admin-username "${ADMIN_USERNAME}" \
    --admin-password "${ADMIN_PASSWORD}" \
    --admin-email "${ADMIN_EMAIL}" \
    --db-host "${JOOMLA_DB_HOST}" \
    --db-name "${JOOMLA_DB_NAME}" \
    --db-user "${JOOMLA_DB_USER}" \
    --db-pass "${JOOMLA_DB_PASSWORD}" \
    --db-prefix "${JOOMLA_DB_PREFIX}" \
    --no-interaction
fi

echo "Checking composer dependencies ..."
if ! dc_exec -w /workspace joomla test -d vendor; then
  echo "Installing composer dependencies ..."
  dc_exec -w /workspace joomla composer install --quiet
fi

echo "Bundling extension ..."
dc_exec -w /workspace joomla ./bundle.sh >/dev/null

# https://docs-next.joomla.org/docs/command-line-interface/using-the-cli/
if dc_exec joomla test -f /var/www/html/cli/joomla.php; then

  if [[ "${1:-}" == "--force" ]]; then
    dc_exec joomla bash -c "php /var/www/html/cli/joomla.php extension:list | grep pkg_externallogin | awk '{print \$2}' | xargs -I{} php /var/www/html/cli/joomla.php extension:remove -n {}" || true
  fi

  dc_exec joomla php /var/www/html/cli/joomla.php extension:install --path /workspace/dist/pkg_externallogin.zip

  echo "Disabling Joomla Guided Tours and Statistics opt-in (modal overlays interfere with E2E tests) ..."
  joomla_mysql -e "
    UPDATE ${JOOMLA_DB_PREFIX}extensions SET enabled = 0
    WHERE type = 'plugin' AND folder = 'system' AND element IN ('guidedtours', 'stats');
  " 2>/dev/null

  echo "Enabling External Login plugins ..."
  # Enable Authentication - External Login
  joomla_mysql -e "UPDATE ${JOOMLA_DB_PREFIX}extensions SET enabled=1 WHERE element='externallogin' AND type='plugin' AND folder='authentication';"
  # Enable System - External Login
  joomla_mysql -e "UPDATE ${JOOMLA_DB_PREFIX}extensions SET enabled=1 WHERE element='externallogin' AND type='plugin' AND folder='system';"
  # Enable System - CAS Login
  joomla_mysql -e "UPDATE ${JOOMLA_DB_PREFIX}extensions SET enabled=1 WHERE element='caslogin' AND type='plugin' AND folder='system';"
  # Enable System - OIDC Login
  joomla_mysql -e "UPDATE ${JOOMLA_DB_PREFIX}extensions SET enabled=1 WHERE element='oidclogin' AND type='plugin' AND folder='system';"

  dc_exec joomla php /var/www/html/cli/joomla.php cache:clean || true

  echo "Adding CAS Server definition ..."
  # autologout: log out of the Keycloak CAS session too, so it doesn't linger as a Keycloak SSO
  # session that silently re-authenticates a later OIDC login attempt with the CAS identity (#249).
  # email_verified_xpath (#259): demonstrates the opt-in verified-email check against the
  # "email verified" CAS attribute mapper added below. The not(...) guard keeps a response that
  # omits the attribute entirely from being misread as an explicit false (XPath's empty-node-set
  # comparisons are always false) - only a present attribute holding a literal "false" denies.
  # The xpath's single-quoted 'true' string literal must be SQL-escaped (doubled) below before
  # interpolation into the single-quoted VALUES literal - unescaped, it closes that literal early
  # (a MySQL syntax error); backslash-escaping it instead corrupts the stored JSON, since MySQL's
  # own string-literal parser (not just JSON's) treats backslash as an escape character and
  # consumes it before Joomla ever sees the value (Registry::__construct() then throws
  # "Error decoding JSON data: Syntax error" on every request that loads this server's params).
  CAS_PARAMS="{\"autoregister\":\"1\",\"autoupdate\":\"1\",\"autologout\":\"1\",\"ssl\":\"1\",\"url\":\"auth.dev.localhost\",\"dir\":\"realms/demo/protocol/cas\",\"cas_v3\":\"1\",\"port\":\"${DEV_HTTPS_PORT}\",\"username_xpath\":\"string(cas:attributes/cas:email)\",\"name_xpath\":\"string(cas:attributes/cas:display_name)\",\"email_xpath\":\"string(cas:attributes/cas:email)\",\"email_verified_xpath\":\"boolean(not(cas:attributes/cas:emailVerified) or cas:attributes/cas:emailVerified = 'true')\"}"
  CAS_PARAMS_SQL="${CAS_PARAMS//\'/\'\'}"
  joomla_mysql -e "INSERT IGNORE INTO ${JOOMLA_DB_PREFIX}externallogin_servers (title, published, plugin, ordering, params) VALUES ('Keycloak CAS', 1, 'system.caslogin', 1, '${CAS_PARAMS_SQL}');"

  echo "Adding OIDC Server definition ..."
  # autologout: end the Keycloak OIDC session too (RP-Initiated Logout), mirroring the CAS
  # server's own autologout above (#249); post_logout_redirect sends the browser back to the
  # site so e2e can assert on the resulting page after the round trip.
  # username_claim: email, matching the CAS server's username_xpath above, so the same Keycloak
  # identity resolves to the same Joomla username across both protocols — letting the shared
  # isActivatedForServer cross-server binding check (#254) catch identity reuse uniformly instead
  # of falling through to a raw Joomla core "duplicate email" registration failure.
  # groups_claim: realm_access.roles, Keycloak's default location for realm-role claims, so a
  # fresh devcontainer already exercises OIDC group/role mapping (#239) out of the box.
  # binding_mode: username, matching what the 5.3.0 schema update writes into OIDC servers that
  # existed before it (ADR 0002), so this server keeps 5.2.1's username-claim binding.
  OIDC_PARAMS='{"autoregister":"1","autoupdate":"1","autologout":"1","post_logout_redirect":"https://www.dev.localhost:'"${DEV_HTTPS_PORT}"'/","issuer":"https://auth.dev.localhost:'"${DEV_HTTPS_PORT}"'/realms/demo","client_id":"joomla-oidc","client_secret":"dev-oidc-secret","binding_mode":"username","username_claim":"email","name_claim":"name","email_claim":"email","groups_claim":"realm_access.roles"}'
  joomla_mysql -e "INSERT IGNORE INTO ${JOOMLA_DB_PREFIX}externallogin_servers (title, published, plugin, ordering, params) VALUES ('Keycloak OIDC', 1, 'system.oidclogin', 2, '${OIDC_PARAMS}');"

  echo "Adding OIDC Server definition (subject binding) ..."
  # binding_mode: subject (#304, ADR 0002) - accounts bind to the verified iss + sub, so e2e can
  # change a Keycloak user's email and still reach the same Joomla account. Same Keycloak client
  # as above; no groups_claim, so subject-mode accounts keep the default group.
  OIDC_SUBJECT_PARAMS='{"autoregister":"1","autoupdate":"1","autologout":"1","post_logout_redirect":"https://www.dev.localhost:'"${DEV_HTTPS_PORT}"'/","issuer":"https://auth.dev.localhost:'"${DEV_HTTPS_PORT}"'/realms/demo","client_id":"joomla-oidc","client_secret":"dev-oidc-secret","binding_mode":"subject","username_claim":"email","name_claim":"name","email_claim":"email","log_autoupdate":"1","log_not_activated":"1"}'
  joomla_mysql -e "INSERT IGNORE INTO ${JOOMLA_DB_PREFIX}externallogin_servers (title, published, plugin, ordering, params) VALUES ('Keycloak OIDC (subject)', 1, 'system.oidclogin', 3, '${OIDC_SUBJECT_PARAMS}');"

  if [[ ",${CAS_E2E_SERVERS// /,}," == *",apereo,"* ]]; then
    echo "Adding Apereo CAS Server definition ..."
    # The native CAS server (compose profile apereo). CAS 3.0 by default; the e2e spec switches
    # cas_v3 off to cover CAS 2.0, where Apereo also releases attributes on /serviceValidate.
    # Its fixture identity has its own email, so it never meets the Keycloak servers' accounts.
    APEREO_PARAMS="{\"autoregister\":\"1\",\"autoupdate\":\"1\",\"autologout\":\"1\",\"ssl\":\"1\",\"url\":\"cas.dev.localhost\",\"dir\":\"cas\",\"cas_v3\":\"1\",\"port\":\"${DEV_HTTPS_PORT}\",\"username_xpath\":\"string(cas:attributes/cas:email)\",\"name_xpath\":\"string(cas:attributes/cas:cn)\",\"email_xpath\":\"string(cas:attributes/cas:email)\"}"
    joomla_mysql -e "INSERT IGNORE INTO ${JOOMLA_DB_PREFIX}externallogin_servers (title, published, plugin, ordering, params) VALUES ('Apereo CAS', 1, 'system.caslogin', 4, '${APEREO_PARAMS}');"
  fi

  echo "Configuring External Login module ..."
  # Get the server IDs for Keycloak CAS and Keycloak OIDC
  # shellcheck disable=2312
  SERVER_ID=$(joomla_mysql -sN -e "SELECT id FROM ${JOOMLA_DB_PREFIX}externallogin_servers WHERE title='Keycloak CAS' LIMIT 1;" | tr -d '\r')
  # shellcheck disable=2312
  OIDC_SERVER_ID=$(joomla_mysql -sN -e "SELECT id FROM ${JOOMLA_DB_PREFIX}externallogin_servers WHERE title='Keycloak OIDC' LIMIT 1;" | tr -d '\r')
  # shellcheck disable=2312
  OIDC_SUBJECT_SERVER_ID=$(joomla_mysql -sN -e "SELECT id FROM ${JOOMLA_DB_PREFIX}externallogin_servers WHERE title='Keycloak OIDC (subject)' LIMIT 1;" | tr -d '\r')
  # shellcheck disable=2312
  APEREO_SERVER_ID=$(joomla_mysql -sN -e "SELECT id FROM ${JOOMLA_DB_PREFIX}externallogin_servers WHERE title='Apereo CAS' LIMIT 1;" | tr -d '\r')
  # Update module params with server selection and show_logout (CAS listed first so it stays the default selection)
  MODULE_SERVERS="\"${SERVER_ID}\",\"${OIDC_SERVER_ID}\",\"${OIDC_SUBJECT_SERVER_ID}\""
  [[ -n "${APEREO_SERVER_ID}" ]] && MODULE_SERVERS+=",\"${APEREO_SERVER_ID}\""
  MODULE_PARAMS="{\"server\":[${MODULE_SERVERS}],\"cache\":\"0\",\"layout\":\"_:default\",\"show_logout\":\"1\"}"
  joomla_mysql -e "UPDATE ${JOOMLA_DB_PREFIX}modules SET published=1, position='sidebar-right', params='${MODULE_PARAMS}' WHERE module='mod_externallogin_site' AND client_id=0;"
  # Get module ID
  # shellcheck disable=2312
  MODULE_ID=$(joomla_mysql -sN -e "SELECT id FROM ${JOOMLA_DB_PREFIX}modules WHERE module='mod_externallogin_site' AND client_id=0 LIMIT 1;" | tr -d '\r')
  # Set module to show on all pages (menu assignment)
  joomla_mysql -e "DELETE FROM ${JOOMLA_DB_PREFIX}modules_menu WHERE moduleid=${MODULE_ID}; INSERT INTO ${JOOMLA_DB_PREFIX}modules_menu (moduleid, menuid) VALUES (${MODULE_ID}, 0);"

  echo "Configuring External Login administrator module ..."
  # Shown on the /administrator/ login page (com_login renders the "login" position), so e2e can
  # cover administrator SSO through both servers (#303).
  ADMIN_MODULE_PARAMS="{\"server\":[\"${SERVER_ID}\",\"${OIDC_SERVER_ID}\"],\"cache\":\"0\",\"layout\":\"_:default\"}"
  joomla_mysql -e "UPDATE ${JOOMLA_DB_PREFIX}modules SET published=1, position='login', params='${ADMIN_MODULE_PARAMS}' WHERE module='mod_externallogin_admin' AND client_id=1;"
  # shellcheck disable=2312
  ADMIN_MODULE_ID=$(joomla_mysql -sN -e "SELECT id FROM ${JOOMLA_DB_PREFIX}modules WHERE module='mod_externallogin_admin' AND client_id=1 LIMIT 1;" | tr -d '\r')
  joomla_mysql -e "DELETE FROM ${JOOMLA_DB_PREFIX}modules_menu WHERE moduleid=${ADMIN_MODULE_ID}; INSERT INTO ${JOOMLA_DB_PREFIX}modules_menu (moduleid, menuid) VALUES (${ADMIN_MODULE_ID}, 0);"

  echo "Configuring Joomla settings ..."
  dc_exec joomla php /var/www/html/cli/joomla.php config:set log_path=/var/www/html/administrator/logs
  dc_exec joomla php /var/www/html/cli/joomla.php config:set sef_rewrite=true
  if ! dc_exec joomla grep -q "log_everything" /var/www/html/configuration.php; then
    dc_exec joomla sed -i "s|^}$|\tpublic \$log_everything = 1;\n}|" /var/www/html/configuration.php
  fi

  if [[ -n "${JOOMLA_COOKIE_DOMAIN}" ]]; then
    echo "Configuring cookie domain ..."
    if ! dc_exec joomla grep -q "cookie_domain" /var/www/html/configuration.php; then
      dc_exec joomla sed -i "s|^}$|\tpublic \$cookie_domain = '${JOOMLA_COOKIE_DOMAIN}';\n}|" /var/www/html/configuration.php
    else
      dc_exec joomla sed -i "s|public \$cookie_domain = .*|public \$cookie_domain = '${JOOMLA_COOKIE_DOMAIN}';|" /var/www/html/configuration.php
    fi
  fi
fi

echo "Fixing permissions ..."
dc_exec joomla chown -R www-data:www-data /var/www/html