# Security policy

## Supported versions

Each major version gets security fixes for **three years from its first stable release** (for example, 2.x from the
release of 2.0.0). Fixes go into the latest release of that major version, so upgrade within it to receive them.

Until 2.0.0 is released, only the latest `2.0.0` prerelease of `components-web-app/api-components-bundle` gets security
fixes. Older alphas are not patched: upgrade to the latest release.

The bundle, the Nuxt module and the template are released together, and follow the same policy.
See [Versions and support](https://cwa.rocks/getting-started/releases#versions-and-support) for the full policy.

Vulnerabilities in the Nuxt module or the template can be reported the same way, on
[cwa-nuxt-module](https://github.com/components-web-app/cwa-nuxt-module) or
[components-web-app](https://github.com/components-web-app/components-web-app).

## Reporting a vulnerability

Please don't open a public issue, pull request or discussion for a security problem. Report it privately:

- on GitHub: **Security** tab → **Report a vulnerability** (private vulnerability reporting), or
- by email to **hello@cwa.rocks**.

Include:

- the bundle version (and the module and template versions, if relevant),
- what is affected and how it could be exploited,
- steps to reproduce, or a proof of concept,
- any fix or mitigation you have in mind.

## What to expect

We aim to acknowledge a report within 3 working days, keep you updated while we look into it, and credit you when a fix
is released, unless you'd rather stay anonymous.

## Fixing vulnerabilities

The same time frames apply to a vulnerability reported to us and to a published advisory for one of our dependencies,
counted from when we confirm it affects the bundle:

| Severity (CVSS) | Fix released within |
|---|---|
| Critical | 7 days |
| High | 30 days |
| Medium | 90 days |
| Low | the next planned release |

Dependabot checks the Composer dependencies and GitHub Actions every week, and Composer's audit refuses to install a
dependency with a published advisory.

These are our aims, not a guarantee: this is a small open-source project with no bug bounty, and the software is
provided "as is", without warranty, under the [MIT licence](LICENSE).
