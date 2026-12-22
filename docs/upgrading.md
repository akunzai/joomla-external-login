# Upgrading

Release-specific steps, newest first. Upload `pkg_externallogin.zip` over the existing package, or use Joomla Update, then check the notes for every version you skipped.

## 5.4.3 (uninstalling)

Uninstalling the **External Login package** now removes everything it installed. Before, its plugins stayed behind, and any enabled one stopped the site and administrator with HTTP 500 because the component was gone.

- **Update to 5.4.3 before you uninstall**: Joomla uses the installed package's manifest.
- **The component, modules and plugins can no longer be uninstalled one by one.** Disable the ones you do not use.
- **A site already stopped by an earlier uninstall**: in the database, set `enabled` to `0` in `#__extensions` for the plugins `externallogin` (folders `authentication` and `system`), `caslogin` and `oidclogin` (folder `system`), and `cbexternallogin` (folder `user`). Then install 5.4.3, and either enable the plugins again or uninstall the package.

## 5.4.3 (sites first installed before 3.2.2)

Releases before 3.2.2 installed the component manifest as `externallogin.xml`. If that file was still in `administrator/components/com_externallogin/`, Joomla ignored the current manifest and the External Login pages returned HTTP 500 on 5.x. The update now removes it.

- **No action is needed**: installing 5.4.3 over the existing package repairs an affected site.

## 5.4.2 (server settings need a Super User)

Only Super Users can create, edit, delete, publish or unpublish External Login servers. Before, `core.admin` on Users was enough, and Joomla's default Administrator group holds it. A server decides which identity logs in to the accounts bound to it and which groups they get, Super Users included, so changing one is as powerful as being a Super User.

- **Administrators who maintained servers** can still open the list but must ask a Super User to change a server.
- Binding and unbinding accounts and the CSV import are unchanged: they still follow the Users permissions.

## 5.4.2 (usernames must match the account)

When a server binds accounts by username, the username the login server sends must now equal the Joomla account's username, apart from letter case. Before, the database comparison also ignored accents and trailing spaces, so `évé`, or `eve` followed by a space, reached the account `eve`. Such a login is now refused with a message and an always-on warning in the External Login log.

- **No change for case:** `Bob` still reaches `bob`.
- **Accounts whose Joomla username differs from the login server's in more than case** (for example an accent added on one side) must be renamed in Joomla to match before their next login.

## 5.4.2 (Disable for all users)

**External Login → Users → Enable/Disable Global → Disable for all users** now keeps the accounts that have no Joomla password bound to the server, as the per-account **Disable External Login** already did. Unbound, such an account could log in through a remember-me cookie or a passkey without the identity provider. To unbind one, enable its Joomla login first.

## 5.4.1 (CAS service URL)

Every CAS login now sends a service URL with an extra `cas_nonce` query parameter, for example `https://example.org/administrator/index.php?server=1&cas_nonce=…`. Joomla accepts the returning ticket only in the browser session that started the login. It applies to every CAS server; there is no option to turn it off.

- **CAS servers whose service registry matches service URLs exactly** reject these logins until the entry allows the extra parameter. Use a pattern or prefix match instead.
- **No change is needed** where the service is already matched by a pattern, such as an Apereo CAS `serviceId` regular expression like `^https://example\.org/.*`, or a Keycloak client whose valid redirect URIs end in `*`, such as `https://example.org/*`.

## 5.4.1 (CAS autologin)

The CAS **Autologin** option now works with CAS servers that answer their base URL with a 4xx status, such as Keycloak's CAS protocol (405). Before, such a server always looked down and the option had no effect. Any answer below 500 now counts as up.

- **A Keycloak-backed CAS server that already had Autologin on** starts sending guests through the CAS gateway after the upgrade. Turn the option off if that is not wanted.

## 5.4.0 (login modules under a strict script policy)

The site and administrator login modules no longer use inline click handlers, so they keep working on a site that enforces `script-src 'self'`.

- With more than one server, the selector script now loads from `media/com_externallogin/js/login.js`. Without it, each server shows as its own link.
- **Template overrides** of the modules' `alone.php` or `form.php` keep their old inline handlers until you update them from the new layouts.

## 5.4.0 (fixed OIDC callback)

OIDC servers have a new **Fixed login callback** option (Client tab), off by default. Servers that leave it off behave as before.

- When it is on, every login on a client sends the same `redirect_uri`: the site root for site logins, and `administrator/index.php?server=SERVER_ID` under that root for administrator logins. The page the login started from is kept in the login session and restored afterwards, also after a failed or cancelled login.
- **Register both exact URLs with the provider before you turn it on**, for example `https://example.org/` and `https://example.org/administrator/index.php?server=2`. Otherwise the provider rejects the login.

## 5.3.1 (group sync)

On servers with **Auto-update** and a group mapping (OIDC **Groups claim**, CAS **Group xpath**), the groups a login grants now always replace the account's groups.

- **A login that grants no mapped group** (the claim or attribute is missing or empty, or none of its values matches a Joomla group) now puts the account in the server's **User group** only, or the com_users default for new users when the server sets none. Before, the account kept the groups it had.
- Check that your IdP actually sends the group claim before upgrading: a missing claim (for example Keycloak roles that are only in the access token, see [known limitations](known-limitations.md)) now moves every account on that server to the default group at its next login.
- Servers without a group mapping, or with Auto-update off, are unchanged.

## 5.3.1 (external-only accounts)

An account that is bound to a server and has its Joomla login disabled (no Joomla password, as every auto-registered account starts) now logs in through its identity provider only.

- Joomla's **remember-me cookie** and **passkey** logins are refused for such an account. Before, they kept working after the identity provider or an administrator had cut the account off.
- The same holds for every other login that does not come through the server, such as a **Joomla API token**. Enable Joomla login for an account that needs one (**External Login → Users → Enable Joomla**).
- A visitor who relied on remember-me is sent through the identity provider again. Accounts with Joomla login enabled are unchanged.

## 5.3.1 (usernames with characters Joomla rejects)

Joomla does not accept `<`, `>`, `"`, `'`, `%`, `;`, `(`, `)`, `&` or `\` in a username. CAS and OIDC logins used to remove those characters from the username the identity provider sent, so two different identities (`ad;min` and `admin`) could reach the same Joomla account.

- **CAS servers, and OIDC servers in username mode**, now deny a login whose username contains one of these characters. The visitor sees the reason; with the **User login** log option on it is also written to the External Login logs.
- **Affected users** are those whose username at the identity provider contains such a character, for example an email address with an apostrophe used as the username. They can no longer log in after the upgrade. Point the server's username at a value without these characters (CAS **Username xpath**, OIDC **Username claim**), or switch an OIDC server to [subject mode](server-binding.md#which-account-a-login-reaches), where the characters are still removed because the username no longer chooses the account.

## 5.3 (OIDC subject binding)

OIDC servers can bind accounts to the provider's verified issuer and subject (`iss` + `sub`) instead of the username claim, so a changed username or email at the provider no longer moves a person into another account. See [server binding](server-binding.md#which-account-a-login-reaches).

- **Existing OIDC servers stay in username mode**: the upgrade sets their new **Account binding** option to *Username claim (legacy)*, and they behave as in 5.2.1.
- **New OIDC servers default to subject mode.**
- **Switching an existing server to subject mode** is a trust-on-first-use step: each account already bound to it records its `iss` + `sub` on its next successful login. Until then, whoever presents that account's username claim is trusted once.
- **Enabling or rebinding an account** on a subject-mode server opens the same one-time window for that account ([details](server-binding.md#how-to-rebind-a-user-admin-ui)).
- Denied subject-mode logins are always written to the External Login logs.

## 5.2.1 (OIDC hardening)

OIDC servers that worked on 5.2.0 can be rejected after upgrading if their configuration relied on what 5.2.1 no longer accepts. The reason is always written to the External Login logs (`system-oidclogin-discovery`).

- The **Issuer URL** must use `https`, and the discovery document's `issuer` must equal it.
- Discovered endpoints must use `https` and live on the issuer's host. List any other hosts in **Trusted endpoint hosts** ([details](known-limitations.md#oidc-endpoint-hosts)).
- The **Client secret** is no longer shown in the server form; leave it blank to keep the stored value.

## 5.2

1. Upload `pkg_externallogin.zip` over the existing package (or use Joomla Update when available).
2. **Enable** the new plugin **System - OIDC Login** if you will use OpenID Connect (`System → Plugins`).
3. **PHP ≥ 8.3** is required (8.1/8.2 are no longer supported).
4. **OIDC only:** when `username_claim` is `email` (the default), the IdP must send `email_verified=true`, or enable **Allow unverified email** on the server. CAS behaviour is unchanged unless you set `email_verified_xpath`.
5. See **[known limitations](known-limitations.md)** for claim mapping (Keycloak roles, Azure AD groups) and related operator notes.
