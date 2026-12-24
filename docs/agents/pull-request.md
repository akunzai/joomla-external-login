# Pull requests

**This file is English throughout**, sample blocks included, whatever
language the repo chose for its requests.

Write PR titles, descriptions, and comments in **English**.
**Git commit messages are English**, imperative, subject under 72
characters — they live in history and get searched by tooling.

## Preparing

- Work on a feature branch. Never prepare a request from the default branch.
- Use a concise descriptive title with no Conventional Commit prefix, because one request may carry more than one kind of change.
- Link a tracked issue with `Closes #<n>` only when merge should auto-close it. Put it at the end of the
  opening. If there is no tracked issue, never leave an unlinked `Closes #` or
  an empty Related Issue heading in the description.
- **Do not open a request, draft included, without the developer asking.**
- A request built on another one that has not merged yet targets that
  request's branch, says in its opening which request merges first, and is
  retargeted to the default branch once that one merges.

## Description shape

In this order, so a reviewer finds each part in the same place:

1. A plain-language opening, without a heading: what changed and why, as a reviewer who did
   not write it would need it.
2. A visual the forge renders inline, chosen by what changed:

   | Change | Visual |
   | --- | --- |
   | Flow or state transition | Mermaid `flowchart` / `stateDiagram` |
   | Cross-service or API interaction | Mermaid `sequenceDiagram` |
   | Data model | Mermaid `erDiagram` |
   | Appearance | Before/after screenshots |
   | Multi-step interaction | Short recording |
   | Backend or library only | None; test output instead |
   | Build, packaging or dependencies | None; a before/after inventory of the built output instead |

   Pair before and after. At most one diagram unless it is such a pair.

   In a Mermaid label, write a path parameter as `:id`, not `{id}` — `{}`
   opens a rhombus node and fails the parse — and break lines with `<br/>`,
   not `\n`, which is not a line break inside a quoted label.

   Upload the file with the repeatable `--attach` flag —
   `gh pr create --attach './after.png#After'`.
   Alt text follows the path after `#`, and a path the body already
   references as `![alt](./after.png)` is rewritten to point at the
   uploaded asset. Only when capture is genuinely impossible, leave a
   named placeholder comment.

   After opening the request, read the description back and check that no
   local path is left.
3. `## Risk`: the risk tier and its reason, and for some changes what covers
   the risk (Risk section, below).
4. `## Verification`: what was verified and the result, in a few lines or one
   table, then what was not verified and why. The commands go in the trailer.
5. A collapsed technical trailer holding implementation notes, the commands
   behind the verification, and lessons learned. A recording or screenshot
   stays in the visual above, even when it is the verification evidence.
   Skip affected paths — the forge's own diff view already shows those.

```markdown
<what changed and why>

Closes #<n>

<visual, when the table above asks for one>

## Risk

**Medium** — <what the change touches that sets the tier>

## Verification

<what was verified, and the result>

Not verified: <what, and why; leave the line out when nothing is missing>

<details>
<summary>Technical details</summary>

<implementation notes, commands, lessons learned>

</details>
```

**No personally identifiable information in any attachment**, whatever
you end up attaching. `verification.md`'s capture rules say what that
means here.

## Risk section

### Risk tier

Every request has a `## Risk` section. Its first line is the tier and the
reason, set by what the change touches, not by who wrote it, such as
`**Low** — fixes a typo in docs/agents/verification.md`. For most requests
that line is the whole section. With one
maintainer there is no second reviewer to give a higher tier a meaning.

| Tier | The change touches |
| --- | --- |
| Low | Documentation or tests only |
| Medium | Any other behaviour, any always-human path, or what a plain `git revert` would not undo, which also states what covers the risk when the part below asks for it |

**Always-human paths**: `.github/workflows/`, `.github/release-drafter.yml`, and dependency versions (`composer.lock`, `e2e/bun.lock`). A change touching one is
never Low.

**Enforced by the forge**: nothing yet. There is no `CODEOWNERS`, and the
default branch has no protection rule. The tier names the risk; it does not
add a required approval.

An agent's or bot's approval never counts as a person's. On a request an
agent wrote, the person who directed the agent is its accountable author.

### What covers the risk

Only when a plain `git revert` would not undo the change or an external
consumer is affected, add these three points under the tier line, not in a
section of their own. A known risk is mergeable when evidence and a
mitigation cover it:

- **Impact**: what could go wrong and who notices — which users, consumers, or
  downstream systems — and how soon.
- **Evidence**: the tests, CI jobs, smoke output, or staging check that
  exercise the risky path. Confirm a CI job actually ran on this change; a
  job skipped by a path filter is no evidence.
- **Mitigation**: what limits the damage — a backup and restore path, a
  feature flag, a staged rollout, or written confirmation from whoever runs
  an external dependency.

With neither evidence nor mitigation, say so and keep the request a draft.

## Tests land with the behaviour

- **Product logic**: `src/`. A change here lands with its tests in the
  same request.
- **Exempt**: `docs/`, `*.md`, `.github/`, `.devcontainer/`, `bundle.sh`, `composer.json`, `package.json`, and
  dependency bumps with no behaviour change.
- **Structurally untestable** code — configuration classes, all-static
  factories — is declared in the description, naming what covers it instead.

No coverage threshold. The reviewer judges whether the new behaviour is
actually exercised.

## Review readiness

Nothing unverified enters review: verify locally per `verification.md`,
then open the request with the evidence.

The description's `## Verification` section states which paths were verified and which were not,
with the reason.
