<?php

use AI_Assistant\Git_Tracker;
use AI_Assistant\Patch_Archive;
use AI_Assistant\Patch_Archive_Monitor;
use AI_Assistant\Changes_Admin;
use AI_Assistant\Git_Tracker_Manager;
use PHPUnit\Framework\TestCase;

final class PatchArchiveTest extends TestCase {
    private string $root;
    private string $archiveDirectory;

    protected function setUp(): void {
        $this->root = WP_PLUGIN_DIR . '/archive-test-' . bin2hex(random_bytes(6));
        $this->archiveDirectory = WP_CONTENT_DIR . '/uploads/patch-assistant-archive';
        mkdir($this->root, 0700, true);
    }

    protected function tearDown(): void {
        foreach ((new Patch_Archive())->records() as $record) {
            if ($record['root'] === 'plugins/' . basename($this->root)) {
                $this->remove($this->archiveDirectory . '/' . $record['id']);
            }
        }
        $this->remove($this->root);
    }

    public function test_patch_and_intent_survive_app_replacement_and_new_changes(): void {
        file_put_contents($this->root . '/app.php', "<?php echo 'patched';\n");
        $tracker = new Git_Tracker($this->root);
        $tracker->track_change('app.php', 'modified', "<?php echo 'original';\n", 'Make the greeting accessible', 42);
        $archive = new Patch_Archive();
        $records = array_values(array_filter($archive->records(), fn($r) => $r['root'] === 'plugins/' . basename($this->root)));
        $this->assertCount(1, $records);
        $saved = $records[0];
        $this->assertSame('Make the greeting accessible', $saved['commits'][0]['message']);
        $this->assertSame(42, $saved['commits'][0]['conversation_id']);
        $this->assertStringContainsString("+<?php echo 'patched';", $saved['diff']);
        $this->assertSame('present', $archive->status($saved));

        // Simulate an update that replaces the entire plugin, including .git.
        $this->remove($this->root);
        $this->assertSame('app_missing', $archive->status($saved));
        mkdir($this->root, 0700, true);
        file_put_contents($this->root . '/app.php', "<?php echo 'upstream';\n");
        $this->assertSame('history_missing', $archive->status($saved));
        $this->assertSame($saved, $archive->get($saved['id']));

        file_put_contents($this->root . '/app.php', "<?php echo 'adapted';\n");
        (new Git_Tracker($this->root))->track_change('app.php', 'modified', "<?php echo 'upstream';\n", 'Adapt greeting to the new app', 43);
        $this->assertSame('other_history', $archive->status($saved));
        $old = $archive->get($saved['id'] . '_' . $saved['generation']);
        $this->assertSame($saved['diff'], $old['diff']);
        $this->assertSame('Make the greeting accessible', $old['commits'][0]['message']);
        $records = array_filter($archive->records(), fn($r) => $r['root'] === $saved['root']);
        $this->assertCount(1, $records);
        $current = $archive->get($saved['id']);
        $this->assertCount(1, $current['previous']);
        $this->assertSame('Adapt greeting to the new app', $current['commits'][0]['message']);
    }

    public function test_further_changes_and_message_edits_update_the_same_git_backup(): void {
        file_put_contents($this->root . '/app.txt', "first patch\n");
        $tracker = new Git_Tracker($this->root);
        $tracker->track_change('app.txt', 'modified', "original\n", 'First intent', 42);
        $archive = new Patch_Archive();
        $id = hash('sha256', 'plugins/' . basename($this->root));
        $first = $archive->get($id);
        file_put_contents($this->root . '/app.txt', "second patch\n");
        $tracker->track_change('app.txt', 'modified', "first patch\n", 'Second intent', 43);
        $record = $archive->get($id);
        $this->assertSame($first['generation'], $record['generation']);
        $this->assertSame([], $record['previous']);
        $this->assertStringContainsString("+second patch\n", $record['diff']);
        $tracker->update_commit_message($record['head'], 'Clarified intent');
        $record = $archive->get($id);
        $this->assertSame('Clarified intent', $record['commits'][0]['message']);
        $git = $this->archiveDirectory . '/' . $id . '/generations/' . $record['generation'] . '/.git';
        $this->assertSame(file_get_contents($this->root . '/.git/index'), file_get_contents($git . '/index'));
        $this->assertSame(file_get_contents($this->root . '/.git/refs/heads/ai-changes'), file_get_contents($git . '/refs/heads/ai-changes'));
        $sha = $record['head'];
        $object = '/objects/' . substr($sha, 0, 2) . '/' . substr($sha, 2);
        $this->assertSame(file_get_contents($this->root . '/.git' . $object), file_get_contents($git . $object));
    }

    public function test_export_uses_committed_content_when_working_files_drift_or_are_reverted(): void {
        file_put_contents($this->root . '/app.txt', "patched\n");
        $tracker = new Git_Tracker($this->root);
        $tracker->track_change('app.txt', 'modified', "original\n", 'Improve greeting');
        file_put_contents($this->root . '/app.txt', "external change\n");
        $state = $tracker->export_patch_state();
        $this->assertStringContainsString("+patched\n", $state['diff']);
        $this->assertStringNotContainsString('external change', $state['diff']);
        $this->assertSame(hash('sha256', "patched\n"), $state['files']['app.txt']);
        $archive = new Patch_Archive();
        $records = array_values(array_filter($archive->records(), fn($r) => $r['root'] === 'plugins/' . basename($this->root)));
        $this->assertSame('files_changed', $archive->status($records[0]));
        file_put_contents($this->root . '/app.txt', "patched\n");
        $tracker->revert_file('app.txt');
        $this->assertSame($state['diff'], $tracker->export_patch_state()['diff']);
    }

    public function test_saved_diff_applies_created_deleted_and_modified_files_exactly(): void {
        file_put_contents($this->root . '/changed.txt', "one\nTWO\nthree\n");
        file_put_contents($this->root . '/created.txt', 'new without newline');
        file_put_contents($this->root . '/empty.txt', '');
        $tracker = new Git_Tracker($this->root);
        $tracker->track_changes([
            ['path' => 'changed.txt', 'change_type' => 'modified', 'original_content' => "one\ntwo\nthree\n"],
            ['path' => 'created.txt', 'change_type' => 'created'],
            ['path' => 'empty.txt', 'change_type' => 'created'],
            ['path' => 'deleted.txt', 'change_type' => 'deleted', 'original_content' => 'old without newline'],
        ], 'Update files');
        $patch = $tracker->export_patch_state()['diff'];
        file_put_contents($this->root . '/changed.txt', "one\ntwo\nthree\n");
        file_put_contents($this->root . '/deleted.txt', 'old without newline');
        unlink($this->root . '/created.txt');
        unlink($this->root . '/empty.txt');
        $process = proc_open(['git', 'apply', '--unsafe-paths', '-'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->root);
        fwrite($pipes[0], $patch);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), $output);
        $this->assertSame("one\nTWO\nthree\n", file_get_contents($this->root . '/changed.txt'));
        $this->assertSame('new without newline', file_get_contents($this->root . '/created.txt'));
        $this->assertSame('', file_get_contents($this->root . '/empty.txt'));
        $this->assertFileDoesNotExist($this->root . '/deleted.txt');
    }

    public function test_update_checks_only_affected_apps_and_notices_use_cached_results(): void {
        $other = $this->root . '-other';
        mkdir($other, 0700, true);
        try {
            file_put_contents($this->root . '/app.txt', "patched\n");
            (new Git_Tracker($this->root))->track_change('app.txt', 'modified', "original\n", 'Improve greeting');
            file_put_contents($other . '/app.txt', "other patched\n");
            (new Git_Tracker($other))->track_change('app.txt', 'modified', "other original\n", 'Improve other greeting');
            $monitor = new Patch_Archive_Monitor();
            $previous = $monitor->cached();
            $monitor->refresh_all();
            $before = $monitor->cached();
            $this->remove($this->root . '/.git');
            file_put_contents($other . '/app.txt', "external change\n");
            $monitor->after_update(null, ['action' => 'update', 'type' => 'plugin', 'plugins' => [basename($this->root) . '/app.php']]);
            $cached = $monitor->cached();
            foreach ($cached as $id => $state) {
                if ($state['root'] === 'plugins/' . basename($this->root)) {
                    $this->assertSame('history_missing', $state['status']);
                    $this->assertSame('wordpress_update', $state['reason']);
                } elseif ($state['root'] === 'plugins/' . basename($other)) {
                    $this->assertSame($before[$id], $state);
                    $this->assertSame('present', $state['status']);
                }
            }
            // Cached notices must work even when archive storage is unavailable.
            $hidden = $this->archiveDirectory . '-temporarily-unavailable';
            rename($this->archiveDirectory, $hidden);
            try {
                ob_start();
                (new Changes_Admin(new Git_Tracker_Manager()))->archive_notice();
                $notice = ob_get_clean();
            } finally {
                rename($hidden, $this->archiveDirectory);
            }
            $this->assertStringContainsString('Review saved patches', $notice);
            $this->assertSame($cached, $monitor->cached());
            $monitor->refresh_all();
            $otherStates = array_values(array_filter($monitor->cached(), fn($r) => $r['root'] === 'plugins/' . basename($other)));
            $this->assertSame('files_changed', $otherStates[0]['status']);
        } finally {
            update_option('patch_assistant_archive_status', $previous ?? []);
            foreach ((new Patch_Archive())->records() as $record) {
                if ($record['root'] === 'plugins/' . basename($other)) {
                    $this->remove($this->archiveDirectory . '/' . $record['id']);
                }
            }
            $this->remove($other);
        }
    }

    private function remove(string $directory): void {
        if (!is_dir($directory)) {
            return;
        }
        foreach (array_diff(scandir($directory), ['.', '..']) as $file) {
            $path = $directory . '/' . $file;
            is_dir($path) ? $this->remove($path) : unlink($path);
        }
        rmdir($directory);
    }
}
