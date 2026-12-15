# Threat model: Joomla External Login

<!-- threat-model-format: 1 -->

> Last checked against the code: 2026-12-15.

## System

A Joomla 5/6 extension package (`pkg_externallogin`): a component (admin + site), two modules, a shared
authentication bridge plugin, CAS and OIDC protocol plugins, a system plugin that guards native logins and
password changes, and a Community Builder user plugin. Site operators install it on their own Joomla site
and point it at their own CAS servers or OIDC providers. Each site is single-tenant. Every site is treated
as reachable from the internet, so P1 can be anyone; an intranet deployment is a narrower case of it. Only `src/` ships; `tests/`, `e2e/`, `.devcontainer/`, `bundle.*` and
`.github/` do not, but `.github/workflows/` builds and publishes the release package.

## Principals

- P1 Anonymous visitor: any browser. Controls: every request parameter on the site and administrator
  entry points, including the CAS/OIDC callback parameters (`ticket`, `server`, `code`, `state`, `error`,
  `redirect`), cookies it holds, and the timing of requests. Trusted for: nothing.
- P2 IdP-authenticated user: a person who holds an account at a configured CAS server or OIDC provider.
  Controls: the identity the IdP asserts for them, and any claim or attribute the IdP lets them edit
  (display name, email, sometimes username). Which claims a user can edit depends on the IdP's
  configuration; a finding that relies on it states what the IdP must assert (V2). Trusted for: logging in to the
  Joomla account that the server's binding rules select for that identity, and nothing else.
- P3 Configured IdP (CAS server / OIDC provider): Controls: ticket validation responses, discovery
  documents, JWKS, ID tokens, UserInfo. Trusted for: the identities and claims it asserts for its own
  server only, after signature, issuer, audience and nonce checks. Not trusted to name another server's
  accounts.
- P4 Network between the site and the IdP: Controls: nothing when TLS is verified. Trusted for: nothing.
- P5 Delegated administrator: a Joomla backend user with `core.manage` on `com_externallogin` and less than
  Super User rights in `com_users`. Controls: the component's admin tasks and forms. Trusted for: the
  component actions their `com_users` rights also allow.
- P6 Super User / site operator: Controls: server configuration, plugin settings, ACL. Trusted for:
  everything on the site.
- P7 Upstream projects and release tooling: Joomla and Keycloak image tags, Composer and npm packages,
  GitHub Actions. Controls: data that the update workflows read. Trusted for: their own content only.

## Assets

- A1 Joomla accounts, above all Super User and Administrator accounts: takeover gives control of the site.
- A2 Group memberships of an account: a stale or forged group grants backend rights.
- A3 Account-to-server bindings (`#__externallogin_users`: `server_id`, `issuer`, `subject`): they decide
  which IdP identity reaches which account.
- A4 OIDC client secrets and other server parameters stored in `#__externallogin_servers`.
- A5 Personal data in claims, login logs and CSV exports (usernames, emails, names).
- A6 The release package and its download URL in the update manifest.

## Wanted

- W1 An IdP identity logs in to an account it does not own: another user's account, an account bound to
  another server, or an account whose binding rules should deny it. Where: S1, S2, S3.
- W2 A login, autologin or token is accepted without the checks it needs: ticket or ID-token validation,
  state/nonce/PKCE, issuer and audience, published server, `email_verified`. Where: S1, S2.
- W3 A login keeps or gains Joomla groups that the IdP and the server's mapping no longer grant. Where: S3.
- W4 A delegated administrator (P5) changes accounts, passwords, groups or bindings beyond their
  `com_users` rights, or grants a group through server configuration. Where: S4.
- W5 An account that the operator made external-only is reached through a native Joomla login path.
  Where: S5.
- W6 An open redirect, stored script, or spreadsheet formula that reaches another user or an administrator.
  Where: S2, S4, S6.
- W7 A workflow lets untrusted upstream data run code or write to the repository or a release. Where: S7.

## Not wanted

- N1 Trust on first use when an account with no stored subject is bound to a subject-mode OIDC server
  (switching a server to subject mode, enabling or rebinding an account, CSV import).
  Reason: accepted design until verified `iss` + `sub` import exists.
  Source: `docs/adr/0002-oidc-accounts-bind-to-issuer-and-subject.md` (option 3).
- N2 `regex_email` judging an email that the IdP did not verify, when the username claim is not the email.
  Reason: documented operator responsibility. Source: `docs/known-limitations.md`
  ("OIDC `username_claim` default").
- N3 Personal data written to the logs by `log_claims` or CAS XML analysis.
  Reason: opt-in debugging option, documented. Source: `docs/known-limitations.md` ("OIDC claims logging").
- N4 A login through a second server being refused for an account bound to the first.
  Reason: intended. Source: `docs/adr/0001-one-account-binds-one-external-login-server.md`.
- N5 Deleting the component's own logs with `core.manage`.
  Reason: log management is part of the component manager role. Source: owner decision, 2026-12 audit.
- N6 Defects that need the Super User (P6) to act against the site.
  Reason: the Super User and site operator are fully trusted principals; code they install, such as a
  login plugin answering `onGetLoginUrl`, is trusted too (I29). Source: owner decision, 2026-12-15.

## Validation

- V1 A finding names the principal (P1-P7) that sends the input, the entry point, and the code path to the
  account, group, binding or data it changes.
- V2 A finding that depends on IdP behaviour states what the IdP must assert, and whether common IdPs
  (Keycloak, Entra ID, Google) do so.
- V3 A finding that depends on Joomla core behaviour (ACL defaults, collation, input filters, `Uri`) names
  the core file and symbol, read from the supported Joomla 5/6 versions.
- V4 Unit checks: `composer test` (PHPUnit). Login, ACL and redirect checks: the Playwright suite in `e2e/`
  against the dev stack with Keycloak (`cd e2e && bun run --bun test`; see `docs/agents/verification.md`).

## Surfaces

### S1 CAS login and logout

- paths: `src/plugins/system/caslogin/**`
- reached by: P1, P2, P3, P4
- input: `ticket`, `server` and `cas_nonce` request parameters, the CAS `serviceValidate` XML response, logout
  requests.
- invariants:
  - I1 A login is accepted only through a server that exists, belongs to `system.caslogin`, and is
    published. Enforced: `src/plugins/system/caslogin/src/Extension/Caslogin.php` `onAfterInitialise`.
  - I2 A ticket is validated with the CAS server's `serviceValidate` for the same service URL before any
    identity is used. Enforced: `Caslogin.php` `verifyServiceTicket`.
  - I3 When `email_verified_xpath` is set and resolves to false, the login is denied. Enforced:
    `Caslogin.php` `onExternalLogin`.
  - I4 A username that contains a character Joomla rejects is denied, not stripped. Enforced:
    `Caslogin.php` `onExternalLogin`.
  - I30 A ticket is accepted only in the browser session that started the login: every service URL the
    plugin sends carries the session's random `cas_nonce`, and a callback without it is refused before the
    ticket is validated. A request that carries the nonce but does not complete a login is redirected
    to the same URL without it, so the nonce does not stay in a URL a visitor can share. Enforced:
    `Caslogin.php` `onGetLoginUrl`, `onAfterInitialise` (`withNonce`, `nonceMatches`,
    `withoutLoginParams`).
- sinks: the identity handed to the bridge (S3); outbound HTTP to the CAS server; log entries.

### S2 OIDC login, autologin and logout

- paths: `src/plugins/system/oidclogin/**`
- reached by: P1, P2, P3, P4
- input: `code`, `state`, `error` and `server` parameters; discovery document, JWKS, token and UserInfo
  responses; the ID token used at logout.
- invariants:
  - I5 A callback is accepted only for a published `system.oidclogin` server. Enforced:
    `src/plugins/system/oidclogin/src/Extension/Oidclogin.php` `onAfterInitialise`.
  - I6 A callback must match a stored login transaction (state), which is consumed once and carries the
    nonce, PKCE verifier and redirect URI, and with a fixed callback also the client and the start page.
    A callback on the other client than the transaction's is rejected. Enforced:
    `src/plugins/system/oidclogin/src/Session/LoginTransactions.php` `consume`; `Oidclogin.php`
    `buildAuthorizationUrl`, `onAfterInitialise`.
  - I7 The ID token is signed with RS256/384/512 by a JWKS key and has the configured issuer, the client ID
    as audience, a valid time window and the stored nonce. Enforced: `Oidclogin.php` `verifyIdToken`,
    `getSigner`; `src/plugins/system/oidclogin/src/Claims/IdTokenClaimsValidator.php` `validate`.
  - I8 UserInfo claims are used only when their `sub` equals the ID token's `sub`. Enforced:
    `IdTokenClaimsValidator.php` `validateUserInfoSubject`.
  - I9 The issuer and every discovered endpoint use https, the discovery `issuer` equals the configured
    one, and endpoints live on the issuer host or a trusted host. Enforced:
    `src/plugins/system/oidclogin/src/Discovery/DiscoveryValidator.php` `validate`.
  - I10 `email_verified: false` is always denied; with the email as username, `true` is required unless
    the server allows unverified email. Enforced: `Oidclogin.php` `onExternalLogin`.
  - I26 In username mode, a username that contains a character Joomla rejects is denied, not stripped.
    Enforced: `Oidclogin.php` `onExternalLogin`.
  - I11 The client secret is never rendered back into the server form. Enforced:
    `src/plugins/system/oidclogin/src/Field/SecretField.php` `getLayoutData`.
  - I27 With a fixed callback, the browser is sent only to the start page of a consumed transaction, after
    or instead of the login, and only when that page has the site's scheme, host and port, lies under the
    installation path, belongs to the callback's client, and has no credentials, traversal, encoded
    separator or control character. A forged or stale state redirects nowhere. Enforced:
    `src/plugins/system/oidclogin/src/Session/CallbackTarget.php` `validate`; `Oidclogin.php`
    `onAfterInitialise`.
  - I28 A redirect URI never carries a previous provider response (`code`, `state`, `error`,
    `error_description`, `session_state`, `iss`). Enforced: `Oidclogin.php` `withoutCallbackParams`.
- sinks: the identity and claims handed to the bridge (S3); outbound HTTP to the provider; session state;
  redirects issued to the browser.

### S3 Account matching, provisioning and group sync (bridge)

- paths: `src/plugins/authentication/externallogin/**`, `src/administrator/components/com_externallogin/src/Authentication/**`
- reached by: P2, P3 (through S1, S2)
- input: the `ExternalAuthenticationResponse` (server, username, email, name, groups, issuer, subject).
- invariants:
  - I12 An account bound to another server is never logged in through this one. Enforced:
    `src/plugins/authentication/externallogin/src/Extension/Externallogin.php` `onUserAuthenticate`,
    `isActivatedForServer`.
  - I13 In subject mode the verified `iss` + `sub` choose the account, and a mismatch with the stored pair
    is denied. Enforced: `src/administrator/components/com_externallogin/src/Authentication/SubjectBinding.php`
    `resolve`; `Externallogin.php` `loginBySubject`.
  - I14 The server's user and email patterns deny a login before any account is created or updated.
    Enforced: `Externallogin.php` `isUserBlocked`.
  - I15 With Auto-update and a group mapping, the groups a login grants replace the account's groups; a
    login that grants none leaves only the server's default group. Enforced: `Externallogin.php` `updateUser`.
- sinks: `#__users`, `#__user_usergroup_map`, `#__externallogin_users`.

### S4 Administrator component

- paths: `src/administrator/components/com_externallogin/**`, `src/administrator/modules/**`
- reached by: P5, P6
- input: admin tasks on users, servers and logs; server forms and parameters; CSV import files.
- invariants:
  - I16 Every state-changing task checks the form token. Enforced: `Controller/UsersController.php`,
    `Controller/ServerController.php`, `Controller/LogsController.php` (`Session::checkToken`).
  - I17 Account changes need `com_users` `core.manage` and `core.edit` (import also `core.create`); server
    add, edit, delete and publish need `com_users` `core.admin`; only a Super User changes a Super User
    account or assigns a Super User group. Enforced: `src/Authentication/UserManagementAccess.php`
    (`canEditAccounts`, `canImportAccounts`, `canConfigureServers`, `mayChangeAccount`, `mayAssignGroup`).
  - I18 CSV exports neutralise values that a spreadsheet would run as a formula, and the import undoes it.
    Enforced: `src/Helper/ExternalloginHelper.php` (CSV neutralisation); `src/Model/ServerModel.php` `upload`.
  - I19 Server titles and other stored text are escaped in admin views. Enforced: `tmpl/**` (`$this->escape`).
- sinks: account, group, binding and server rows; files sent to the browser.

### S5 Native-login and password guard

- paths: `src/plugins/system/externallogin/**`, `src/plugins/user/cbexternallogin/**`
- reached by: P1, P2
- input: Joomla login events from other authentication plugins (cookie, passkey, API token); user saves.
- invariants:
  - I20 A bound account with no Joomla password logs in only through its server. Enforced:
    `src/plugins/system/externallogin/src/Extension/Externallogin.php` `refuseNativeLoginOfExternalOnlyAccount`.
  - I21 A bound account cannot set a Joomla password unless its server allows password changes. Enforced:
    `Externallogin.php` `onUserBeforeSave`.
- sinks: Joomla sessions; `#__users.password`.

### S6 Site component and login module

- paths: `src/components/com_externallogin/**`, `src/modules/mod_externallogin_site/**`,
  `src/media/com_externallogin/js/**` (also loaded by the administrator module in S4)
- reached by: P1
- input: `server`, `redirect` and `noredirect` parameters.
- invariants:
  - I22 Only published servers are listed or used to start a login. Enforced:
    `src/components/com_externallogin/src/Model/LoginModel.php` `getListQuery`.
  - I23 A `redirect` value that is not internal to the site is replaced by the configured default.
    Enforced: `src/components/com_externallogin/src/Model/ServerModel.php` `getItem` (`Uri::isInternal`).
  - I29 The site and administrator login modules run no inline script, so they work under a
    `script-src 'self'` policy, and escape every server title and login URL they render. The URLs are not
    filtered: they come from `Route::_()` and the login plugins' `onGetLoginUrl`, which is code the site
    operator (P6) installed. Enforced: `src/modules/mod_externallogin_site/tmpl/*.php`,
    `src/administrator/modules/mod_externallogin_admin/tmpl/*.php`, `src/media/com_externallogin/js/login.js`.
- sinks: redirects issued to the browser.

### S7 Build, release and update workflows

- paths: `.github/workflows/**`, `bundle.sh`, `bundle.php`, `manifest.xml`
- reached by: P7
- input: upstream release tags and image tags read by the update jobs; the tagged source.
- invariants:
  - I24 An upstream version read by an update job matches a plain version pattern before it is used in a
    command. Enforced: `.github/workflows/update-keycloak.yml`, `.github/workflows/update-joomla-docker.yml`.
  - I25 A tag publishes a release only after the E2E workflow passes for it. Enforced:
    `.github/workflows/release.yml` (`publish-release` `needs: e2e`).
- sinks: commits and pull requests by workflows; the release asset and the update manifest.

## Global invariants

- G1 No account, group or binding changes before the protocol plugin has verified the identity and the
  bridge has applied the server's rules. Enforced: `src/plugins/authentication/externallogin/src/Extension/Externallogin.php`
  `onUserAuthenticate`.
