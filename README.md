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

Patch Assistant saves a patch journal in `wp-content/uploads/patch-assistant-archive/`, outside plugin and theme directories. Each saved Git head retains its cumulative diff, per-commit diffs, commit messages, conversation IDs, and expected file hashes. New history after an app update creates a separate record; it does not replace the earlier patch. Existing Git histories are archived when you open **Tools → AI Changes**, and before WordPress installs an update. Open that page once after upgrading Patch Assistant to archive existing customizations before replacing app directories manually.

The **Saved patches** section provides authenticated `.diff` downloads and reports missing apps, missing AI Git history, and files that differ from their saved state. Missing history can indicate a replaced app directory; file differences can also result from manual edits, reverting files, or checking out an earlier commit. These signals request review rather than proving that an upstream update removed a patch. Review the saved intent and diff against the updated app with AI before reapplying; automatic reapplication is not included.

Journal payloads use PHP-guarded files rather than publicly downloadable plain diffs, so the standalone file endpoint can save them without bootstrapping WordPress or depending on a custom post type. The upload directory must execute PHP normally (or deny HTTP access to this archive); if uploads are served as static source, configure the web server to deny this directory. Include the archive directory in site backups. Archive failures are logged in the PHP error log; deleting the archive or restoring uploads from an older backup removes its recovery information.
