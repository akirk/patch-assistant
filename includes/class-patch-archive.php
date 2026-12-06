<?php
namespace AI_Assistant;

/**
 * Durable, append-only patch journal shared by WordPress and the standalone
 * file endpoint. No database or WordPress bootstrap is required.
 */
class Patch_Archive {
    private const PREFIX = '<?php exit; /*';
    private string $directory;

    public function __construct(?string $directory = null) {
        $this->directory = $directory ?? WP_CONTENT_DIR . '/uploads/patch-assistant-archive';
    }

    /** Keep each history generation: an update must never overwrite old intent. */
    public function save(Git_Tracker $tracker): bool {
        if (!$tracker->has_ai_changes()) {
            return true;
        }
        $root = $tracker->get_work_tree();
        $relative = $this->relative_root($root);
        if ($relative === null) {
            return true;
        }
        $head = $tracker->get_recent_commits(1)[0] ?? null;
        if (!$head) {
            return false;
        }
        $id = hash('sha256', $relative . ':' . $head['sha']);
        if ($this->get($id) !== null) {
            return true;
        }
        $state = $tracker->export_patch_state();
        $state['root'] = $relative;
        $state['saved_at'] = time();
        $state['id'] = $id;
        $state['head'] = $head['sha'];
        // Per-commit diffs retain the individual steps as well as the full patch.
        foreach ($state['commits'] as &$commit) {
            $commit['diff'] = $tracker->get_commit_diff($commit['sha']);
        }
        unset($commit);
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            return $this->failed();
        }
        $state['diff'] = base64_encode($state['diff']);
        foreach ($state['commits'] as &$commit) {
            $commit['diff'] = base64_encode($commit['diff']);
        }
        unset($commit);
        $json = json_encode($state);
        if ($json === false) {
            return $this->failed();
        }
        // Encode the whole payload: source code in a diff must never execute.
        $data = self::PREFIX . base64_encode($json) . ' */';
        $temp = tempnam($this->directory, 'pending-');
        if ($temp === false) {
            return $this->failed();
        }
        $written = file_put_contents($temp, $data, LOCK_EX) === strlen($data);
        if (!$written || !@rename($temp, $this->directory . '/' . $id . '.php')) {
            @unlink($temp);
            return $this->failed();
        }
        return true;
    }

    public function get(string $id): ?array {
        if (!preg_match('/^[a-f0-9]{64}$/D', $id)) {
            return null;
        }
        $file = $this->directory . '/' . $id . '.php';
        if (!is_file($file)) {
            return null;
        }
        $data = file_get_contents($file);
        if (!is_string($data) || strpos($data, self::PREFIX) !== 0 || substr($data, -3) !== ' */') {
            return null;
        }
        $json = base64_decode(substr($data, strlen(self::PREFIX), -3), true);
        $record = $json === false ? null : json_decode($json, true);
        if (!is_array($record) || ($record['id'] ?? '') !== $id) {
            return null;
        }
        $record['diff'] = base64_decode($record['diff'], true);
        foreach ($record['commits'] as &$commit) {
            $commit['diff'] = base64_decode($commit['diff'], true);
        }
        unset($commit);
        return $record;
    }

    public function records(): array {
        $records = [];
        foreach (glob($this->directory . '/*.php') ?: [] as $file) {
            $record = $this->get(basename($file, '.php'));
            if ($record !== null) {
                $records[] = $record;
            }
        }
        usort($records, static fn($a, $b) => $b['saved_at'] <=> $a['saved_at']);
        return $records;
    }

    /** This detects lost history and drift, not proof of an upstream update. */
    public function status(array $record): string {
        $root = $this->absolute_root($record['root']);
        if ($root === null || !is_dir($root)) {
            return 'app_missing';
        }
        $tracker = new Git_Tracker($root);
        if (!$tracker->has_ai_changes()) {
            return 'history_missing';
        }
        $head = $tracker->get_recent_commits(1)[0]['sha'] ?? null;
        if ($head !== $record['head']) {
            return 'other_history';
        }
        foreach ($record['files'] as $path => $expected) {
            if (strpos($path, '..') !== false || $path === '' || $path[0] === '/') {
                return 'files_changed';
            }
            $file = $root . '/' . $path;
            $actual = is_file($file) ? hash_file('sha256', $file) : null;
            if ($actual !== $expected) {
                return 'files_changed';
            }
        }
        return 'present';
    }

    private function relative_root(string $root): ?string {
        foreach (['plugins' => WP_PLUGIN_DIR, 'themes' => get_theme_root()] as $type => $base) {
            if (dirname($root) === rtrim($base, '/')) {
                return $type . '/' . basename($root);
            }
        }
        return null;
    }

    private function absolute_root(string $relative): ?string {
        if (!preg_match('~^(plugins|themes)/([^/.][^/]*)$~D', $relative, $match) || strpos($match[2], '..') !== false) {
            return null;
        }
        return ($match[1] === 'plugins' ? WP_PLUGIN_DIR : get_theme_root()) . '/' . $match[2];
    }

    private function failed(): bool {
        error_log('Patch Assistant: could not retain patch archive in ' . $this->directory);
        return false;
    }
}
