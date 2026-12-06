# Patch Assistant

Patch Assistant is the local development companion for [AI Assistant](../ai-assistant).

[Try Patch Assistant with AI Assistant in WordPress Playground](https://playground.wordpress.net/?blueprint-url=https://raw.githubusercontent.com/akirk/patch-assistant/refs/heads/main/blueprint.json)

It adds the tools that should not ship in a WordPress.org directory plugin:

- **File tools**: Read, search, list, create, edit, and delete files inside `wp-content`, with path restrictions, protected-file checks, PHP linting, and change tracking.
- **PHP execution**: Run PHP in the WordPress environment with the same permission and confirmation flow as other dangerous tools.
- **Plugin tools**: Download, install, activate, recover, and inspect WordPress plugins.
- **AI Changes**: Review, diff, export, revert, reapply, combine, rename, and check out tracked file changes through the Tools > AI Changes screen.
- **File abilities**: Expose approved file operations as `ai/read-file`, `ai/write-file`, `ai/edit-file`, and `ai/delete-file` abilities for external agents.
- **WpApp abilities**: Create and convert WordPress apps, including the supporting files needed by a self-contained app.
- **Recovery and access checks**: Emergency plugin recovery and file-access health checks help recover from a broken plugin edit.

Install and activate `AI Assistant` first. This plugin is recommended for WordPress
Playground or trusted local development environments, not ordinary production
sites.

Pull requests automatically include Playground links that install the exact PR
commit, including contributions from forks. AI Assistant stays on its stable
`dist/main` build. Only pushes to `main` produce a distribution branch; PR link
generation reads blueprint JSON without checking out or running PR code.

### Durable patch archive

Patch Assistant keeps `.git` inside modified plugins and themes for portability, and backs up the same Git files in `wp-content/uploads/patch-assistant-archive/`. Each app has one archive directory, identified by a hash of its plugin/theme path. A marker in the live `.git` identifies its history generation. Further edits and commit-message changes update that generation; a newly created `.git` gets a new generation and preserves the earlier one. Messages, conversation references, original files, and modifications remain in Git. Small metadata files identify the app and current generation; diffs and file hashes are derived when needed.

**Tools → AI Changes → Saved patches** shows one entry per app, with authenticated `.diff` downloads and earlier histories available inside that entry. Existing histories are backed up when opening this page, during daily checks, and before WordPress installs an update. Open the page once after upgrading Patch Assistant to protect existing customizations before manually replacing app directories.

After a WordPress plugin or theme update, the update-completion hook checks only the affected archived apps and caches their status. Admin notices and status labels read that cache; normal admin visits do not scan archives or hash plugin files. A daily WP-Cron task checks for external deployments and manual changes. **Check saved patches now** runs the same check immediately. WP-Cron depends on site traffic and may run late; the event is removed when Patch Assistant is deactivated. If Patch Assistant itself is updated, the next daily/manual check covers changes its previously loaded code did not observe.

Missing history or different files request review rather than proving an upstream update removed a patch. Reverts and older checkouts can also change the files. Review the saved intent and patch against the updated app with AI before reapplying; automatic reapplication is not included. Saved Git history is not automatically copied back over an updated app.

The archive contains private source code and Git configuration. Apache and IIS access-denial files are included; nginx and static upload hosts must deny HTTP access to `/wp-content/uploads/patch-assistant-archive/` in their server configuration. Include this directory in site backups. Backup failures are logged in the PHP error log. The standalone file endpoint writes the same backups without loading WordPress or depending on a custom post type.
