<?php
namespace AI_Assistant;

/** Git backups shared by WordPress and the standalone file endpoint. */
class Patch_Archive {
    private const PREFIX = '<?php exit; /*';
    private string $directory;

    public function __construct(?string $directory = null) {
        $this->directory = $directory ?? WP_CONTENT_DIR . '/uploads/patch-assistant-archive';
    }

    /** One archive per app, with a generation for each independently created .git. */
    public function save(Git_Tracker $tracker): bool {
        if (!$tracker->has_ai_changes()) {
            return true;
        }
        $root = $tracker->get_work_tree();
        $relative = $this->relative_root($root);
        if ($relative === null) {
            return true;
        }
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            return $this->failed();
        }
        // Git objects can contain private code. Deny direct access on Apache/IIS;
        // nginx/static upload hosts must deny this directory in their config.
        foreach ([
            '.htaccess' => "Require all denied\nDeny from all\n",
            'web.config' => '<configuration><system.webServer><security><authorization><remove users="*" roles="" verbs="" /><add accessType="Deny" users="*" /></authorization></security></system.webServer></configuration>',
            'index.php' => '<?php exit;',
        ] as $name => $contents) {
            if (!file_exists($this->directory . '/' . $name) && file_put_contents($this->directory . '/' . $name, $contents) === false) {
                return $this->failed();
            }
        }
        $id = hash('sha256', $relative);
        $app = $this->directory . '/' . $id;
        if (!is_dir($app) && !@mkdir($app, 0700, true) && !is_dir($app)) {
            return $this->failed();
        }
        $lock = fopen($app . '/lock.php', 'c+');
        if ($lock === false) {
            return $this->failed();
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                return $this->failed();
            }
            $source = $root . '/.git';
            $marker = $source . '/ai-archive-generation';
            $generation = is_file($marker) ? trim(file_get_contents($marker)) : '';
            if (!preg_match('/^[a-f0-9]{32}$/D', $generation)) {
                $generation = bin2hex(random_bytes(16));
                if (!$this->write($marker, $generation . "\n")) {
                    return $this->failed();
                }
            }
            $destination = $app . '/generations/' . $generation;
            if (!$this->copy_git($source, $destination . '/.git')) {
                return $this->failed();
            }
            $old = $this->read($destination . '/state.php');
            $state = [
                'root' => $relative,
                'generation' => $generation,
                'head' => $tracker->get_recent_commits(1)[0]['sha'],
                'saved_at' => $old['saved_at'] ?? time(),
            ];
            $data = self::PREFIX . base64_encode(json_encode($state)) . ' */';
            if (!$this->write($destination . '/state.php', $data) || !$this->write($app . '/current.php', $data)) {
                return $this->failed();
            }
            return true;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function get(string $id): ?array {
        if (!preg_match('/^([a-f0-9]{64})(?:_([a-f0-9]{32}))?$/D', $id, $match)) {
            return null;
        }
        $app = $this->directory . '/' . $match[1];
        if (!is_file($app . '/lock.php')) {
            return null;
        }
        $lock = fopen($app . '/lock.php', 'r');
        if ($lock === false) {
            return null;
        }
        try {
            if (!flock($lock, LOCK_SH)) {
                return null;
            }
            $state = $this->read(isset($match[2]) ? $app . '/generations/' . $match[2] . '/state.php' : $app . '/current.php');
            if ($state === null || !preg_match('/^[a-f0-9]{32}$/D', $state['generation'] ?? '')) {
                return null;
            }
            $root = $this->absolute_root($state['root']);
            if ($root === null) {
                return null;
            }
            $git = $app . '/generations/' . $state['generation'] . '/.git';
            $tracker = new Git_Tracker($root, $git);
            $record = $tracker->export_patch_state();
            if (!$record) {
                return null;
            }
            $record = array_merge($state, $record, ['id' => $id, 'previous' => []]);
            foreach (glob($app . '/generations/*/state.php') ?: [] as $file) {
                $previous = $this->read($file);
                if ($previous !== null && $previous['generation'] !== $state['generation']) {
                    $previous['id'] = $match[1] . '_' . $previous['generation'];
                    $record['previous'][] = $previous;
                }
            }
            return $record;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function records(?array $roots = null): array {
        $records = [];
        $files = $roots === null
            ? (glob($this->directory . '/*/current.php') ?: [])
            : array_map(fn($root) => $this->directory . '/' . hash('sha256', $root) . '/current.php', $roots);
        foreach ($files as $file) {
            $record = $this->get(basename(dirname($file)));
            if ($record !== null) {
                $records[] = $record;
            }
        }
        return $records;
    }

    private function read(string $path): ?array {
        if (!is_file($path)) {
            return null;
        }
        $data = file_get_contents($path);
        if (!is_string($data) || strpos($data, self::PREFIX) !== 0 || substr($data, -3) !== ' */') {
            return null;
        }
        $json = base64_decode(substr($data, strlen(self::PREFIX), -3), true);
        $state = $json === false ? null : json_decode($json, true);
        return is_array($state) ? $state : null;
    }

    /** Objects first, refs last; readers hold a shared lock while exporting. */
    private function copy_git(string $source, string $destination): bool {
        if (!is_dir($destination) && !@mkdir($destination, 0700, true) && !is_dir($destination)) {
            return false;
        }
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isLink()) {
                return false;
            }
            if ($file->isFile()) {
                $path = substr($file->getPathname(), strlen($source) + 1);
                $files[$path] = $file->getPathname();
            }
        }
        uksort($files, static fn($a, $b) => (strpos($a, 'refs/') === 0) <=> (strpos($b, 'refs/') === 0) ?: strcmp($a, $b));
        foreach ($files as $path => $file) {
            $target = $destination . '/' . $path;
            // Objects are content addressed and immutable. Retain old objects
            // and backup refs even after a history rewrite.
            if (strpos($path, 'objects/') === 0 && is_file($target)) {
                continue;
            }
            $contents = file_get_contents($file);
            if ($contents === false || !$this->write($target, $contents)) {
                return false;
            }
        }
        foreach (['ai-created', 'ai-checkout'] as $path) {
            if (!isset($files[$path]) && is_file($destination . '/' . $path) && !unlink($destination . '/' . $path)) {
                return false;
            }
        }
        return true;
    }

    private function write(string $path, string $contents): bool {
        $parent = dirname($path);
        if (!is_dir($parent) && !@mkdir($parent, 0700, true) && !is_dir($parent)) {
            return false;
        }
        $temp = tempnam($parent, 'pending-');
        if ($temp === false) {
            return false;
        }
        if (file_put_contents($temp, $contents) !== strlen($contents) || !rename($temp, $path)) {
            @unlink($temp);
            return false;
        }
        return true;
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
        error_log('Patch Assistant: could not retain Git backup in ' . $this->directory);
        return false;
    }
}
