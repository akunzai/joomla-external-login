# Dev Containers

## Requirements

- [Podman](https://podman.io/) (recommended) or [Docker Engine](https://docs.docker.com/install/)
- `podman-compose` or [Docker Compose](https://docs.docker.com/compose/cli-command/)
- [mkcert](https://github.com/FiloSottile/mkcert)
- DevContainer-compatible IDE or CLI
- Bash

## Getting Started

`scripts/setup.sh` (from the repository root) walks through every step below: the
toolchain, the container engine, the opt-in Apereo CAS, ports, the certificate, starting the
stack, and Playwright. It saves the choices to the git-ignored `mise.local.toml` and
`.devcontainer/.env`. `scripts/setup.sh --check` runs the same checks without prompting.

By hand:

```sh
# set up TLS certs on the host (no sudo; see Local TLS below)
mkdir -p .secrets
mkcert -cert-file .secrets/cert.pem -key-file .secrets/key.pem '*.dev.localhost' localhost
cp "$(mkcert -CAROOT)/rootCA.pem" .secrets/ca.pem

# starting container (Joomla 6, default)
# (use `docker compose` instead if using Docker)
podman compose up -d

# starting container (Joomla 5)
JOOMLA_VERSION=5.4.5 PHP_VERSION=8.3 podman compose build && podman compose up -d

# starting container for debug
# > attach to running joomla container for Xdebug
podman compose -f compose.yml -f compose.debug.yml up -d

# install or update the Joomla extension
./joomla/install.sh

# force re-install the Joomla extension
./joomla/install.sh --force
```

## Apereo CAS (opt-in)

[Apereo CAS](https://apereo.github.io/cas/), the reference CAS server, runs next to Keycloak's CAS extension under the compose profile `apereo`. The stock `apereo/cas` image is configured only by the files in [`cas/`](./cas/) and serves `https://cas.dev.localhost:8443/cas` through Traefik.

```sh
# in mise.local.toml [env], or exported: read by install.sh and the E2E suite
export CAS_E2E_SERVERS=apereo
podman compose --profile apereo up -d
./joomla/install.sh
```

`install.sh` then adds an `Apereo CAS` server (CAS 3.0) and lists it last in the site login module. The `apereo` Playwright project runs only while `CAS_E2E_SERVERS` names `apereo`. Apereo CAS takes a minute or two to start and needs about 1 GB of memory.

## Local TLS

The stack is served at `https://www.dev.localhost:8443` and `https://auth.dev.localhost:8443` (the port is `DEV_HTTPS_PORT`, see [Running next to another stack](#running-next-to-another-stack)).

Names under `.localhost` resolve to loopback on macOS, Windows, and current Linux ([RFC 6761](https://datatracker.ietf.org/doc/html/rfc6761#section-6.3)). Nothing is written to `/etc/hosts`, and that step does not need administrator rights. The certificate is the two-label wildcard `*.dev.localhost`. Chrome and Safari reject a one-label `*.localhost` wildcard.

Issuing the certificate creates `rootCA.pem` under `$(mkcert -CAROOT)` when that CA does not exist yet. Certificate generation does not need `sudo`.

Trust that CA once per machine.

### Machines where `mkcert -install` can write the system trust store

```sh
mkcert -install
```

### macOS without `sudo`

`mkcert -install` tries to write `/Library/Keychains/System.keychain` and fails without `sudo`. Import the CA into the personal login keychain instead. macOS asks for the login password or Touch ID. Chrome and Safari honor that user trust setting.

```sh
# Omit -d so the cert is trusted in the user domain, not the admin domain.
# https://github.com/FiloSottile/mkcert#supported-root-stores
security add-trusted-cert -r trustRoot -k ~/Library/Keychains/login.keychain-db "$(mkcert -CAROOT)/rootCA.pem"
```

Quit Chrome or Safari with `Cmd + Q` if either was already open, then start it again.

### One request, without changing the keychain

```sh
curl --cacert "$(mkcert -CAROOT)/rootCA.pem" 'https://www.dev.localhost:8443'
```

Containers trust `.secrets/ca.pem` (a copy of `rootCA.pem`). `generate-certs.sh` uses `mkcert` when it is on `PATH`, and `openssl` otherwise. It never runs `mkcert -install`. Delete the pem files in `.secrets` before regenerating; the script keeps an existing set.

curl 7.85 and later resolves any name ending in `.localhost` to loopback and ignores DNS, including the Traefik aliases in `compose.yml`. A socat sidecar shares the Joomla container's network namespace and forwards `127.0.0.1:8443` (`DEV_HTTPS_PORT`) to Traefik, so Joomla's HTTP client still reaches Keycloak over TLS. `getent` and PHP `gethostbyname` use the aliases directly. Keycloak's `KC_HOSTNAME` is `auth.dev.localhost`, and the imported realm allows redirects back to `www.dev.localhost`.

## URLs

- [Joomla!](https://www.dev.localhost:8443/administrator/)
- [Keycloak](https://auth.dev.localhost:8443)
- [Apereo CAS](https://cas.dev.localhost:8443/cas) (opt-in)

## Running next to another stack

Every host port can be changed, so this stack can run while another one holds the defaults. Set them in `.devcontainer/.env` (git-ignored), which both compose and `joomla/install.sh` read:

```sh
DEV_HTTPS_PORT=18443     # default 8443
DEV_HTTP_PORT=18080      # default 8080, redirects to HTTPS
DEV_MYSQL_PORT=13306     # default 3306
DEV_DASHBOARD_PORT=19090 # default 9090, Traefik dashboard
```

`DEV_HTTPS_PORT` is part of every URL the browser, Joomla, and Keycloak exchange, so it is the same inside the containers as on the host: Traefik listens on it, the socat sidecar forwards it, the realm import fills it into the client's redirect URIs, and `install.sh` writes it into the CAS and OIDC server settings. Choose it before the first start:

- Keycloak imports the realm only once. To change the port of an existing stack, remove the `keycloak_data` volume, or edit the redirect URIs of the `joomla-oidc` client in the Keycloak admin console.
- `install.sh` adds the server definitions only once. Edit the servers in Joomla, or reinstall into a fresh `joomla_data` and `mysql_data`.
- The E2E suite reads `DEV_HTTPS_PORT` from `.devcontainer/.env` unless the shell exports one.

Traefik reads only the containers of its own compose project, so two stacks on one engine do not load each other's routers.

## Credentials

### Joomla! admin

- Username: `admin`
- Password: `ChangeTheP@ssw0rd`

### Keycloak admin

- realm: `master`
- Username: `admin`
- Password: `admin`

### Keycloak user

- realm: `demo`
- Username: `test` or `test2`
- Password: `test` or `test2`

### Apereo CAS user

- Username: `test`
- Password: `test`
- Attributes: `cn` = `Apereo Test User`, `email` = `apereo@example.org`

## Setup

- [Joomla!](./joomla/)

## Rootless Container Engines (e.g. Podman)

When using rootless Podman:

- Point Traefik to the Podman socket **as the container engine sees it**:
  - Linux: `export CONTAINER_SOCKET_PATH="${XDG_RUNTIME_DIR:-/run/user/$(id -u)}/podman/podman.sock"`
  - macOS (Podman machine): the socket path inside the VM, e.g. `/run/user/501/podman/podman.sock` (`podman info --format '{{.Host.RemoteSocket.Path}}'` without `unix://`). The macOS-side API socket from `podman machine inspect` cannot be mounted into a container.
- Keep `CONTAINER_COMPOSE` and `CONTAINER_SOCKET_PATH` on the same engine. A socket from another engine (e.g. Kiri's or Docker Desktop's) makes Traefik fail with `statfs <path>: operation not supported`, and `podman-compose` then waits for Traefik forever with only MySQL running. Start the stack with `$CONTAINER_COMPOSE up -d` rather than typing an engine's command; to use Podman while another engine is running, stop that engine or set both variables in `mise.local.toml`.
- Configure your DevContainer-compatible IDE (e.g., set container engine path to `podman`).
- When running helper scripts: `CONTAINER_COMPOSE="podman compose" ./joomla/install.sh` (or `podman-compose`).

### Using mise for local environment override

You can configure your local container engine settings in `mise.local.toml`:

```toml
[env]
CONTAINER_COMPOSE = "podman compose"
# macOS (Podman machine): the socket path inside the VM
CONTAINER_SOCKET_PATH = "{{exec(command='podman info --format \"{{.Host.RemoteSocket.Path}}\" | sed \"s|^unix://||\"')}}"
# Linux (rootless):
# CONTAINER_SOCKET_PATH = "{{env.XDG_RUNTIME_DIR}}/podman/podman.sock"
```

## Troubleshooting

### [Exporting Keycloak](https://www.keycloak.org/server/importExport)

```sh
podman compose exec keycloak /opt/keycloak/bin/kc.sh export --dir /opt/keycloak/data/export/ --realm demo
```
