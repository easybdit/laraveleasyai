# Security Policy

## Supported versions

Security fixes go into the latest release of the current major version.

| Version | Supported |
|---------|-----------|
| 2.x (latest minor) | ✅ |
| older 2.x minors | upgrade to the latest 2.x |
| 1.x | ❌ |

## Reporting a vulnerability

**Please do not open a public issue for a security problem.**

Report it privately on GitHub: open the repository's **Security** tab and click **Report a vulnerability**
(<https://github.com/easybdit/laraveleasyai/security/advisories/new>).

Please include:

- the package version and Laravel/PHP versions,
- what an attacker can do, and the steps to reproduce,
- any suggested fix, if you have one.

You will get a first answer within 7 days. Once a fix is released, the advisory is published with credit to you,
unless you prefer to stay anonymous.

## Scope

In scope: this package's code — the chat routes and UI, file uploads, the settings page, public share links,
access control, RAG ingestion, tool calling, webhooks.

Out of scope: problems in AI providers' own services, and an app's own configuration
(for example leaving `/ai-chat/settings` reachable without `AI_CHAT_MIDDLEWARE=auth`).
