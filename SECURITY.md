# Security policy

## Supported versions

Only the latest release receives security fixes. Updating is done by replacing the plugin folder and
running the plugin installation again (see the README).

## Reporting a vulnerability

Please do not describe a vulnerability in a public issue.

1. Open an issue at https://github.com/maguiar72/glpi-azurecost/issues titled "Security contact request",
   **without technical details**. The author answers with a private way to send the report.
2. If GitHub shows "Report a vulnerability" under the Security tab of the repository, you can use it instead.

Useful information: the plugin and GLPI versions, what can be done, and how to reproduce it.
You will get an answer, and the fix is published in a new release with a note in the changelog.

## What the plugin does with secrets

- The client secret of the Azure application is stored encrypted with the GLPI key, is never shown again,
  and can be replaced by the `AZURECOST_CLIENT_SECRET` environment variable.
- The Azure token is sent only to `management.azure.com`; redirections are not followed.
- The only outgoing call that is not set up by an administrator is the check of the latest release on GitHub
  (settings, "Check for new versions on GitHub"); it can be turned off.
