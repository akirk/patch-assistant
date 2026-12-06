<?php
namespace AI_Assistant;

/** Expensive filesystem checks run after updates, on cron, or on explicit request. */
class Patch_Archive_Monitor {
    private const OPTION = 'patch_assistant_archive_status';
    public const CRON_HOOK = 'patch_assistant_check_archives';
    private Patch_Archive $archive;

    public function __construct(?Patch_Archive $archive = null) {
        $this->archive = $archive ?? new Patch_Archive();
    }

    public function register(): void {
        add_action('upgrader_process_complete', [$this, 'after_update'], 10, 2);
        add_action(self::CRON_HOOK, [$this, 'refresh_all']);
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + 60, 'daily', self::CRON_HOOK);
        }
    }

    public static function deactivate(): void {
        wp_clear_scheduled_hook(self::CRON_HOOK);
    }

    public function after_update($upgrader, array $extra): void {
        if (($extra['action'] ?? '') !== 'update') {
            return;
        }
        $type = $extra['type'] ?? '';
        if ($type !== 'plugin' && $type !== 'theme') {
            return;
        }
        $items = $extra[$type . 's'] ?? (isset($extra[$type]) ? [$extra[$type]] : []);
        $roots = [];
        foreach ($items as $item) {
            if (!is_string($item) || $item === '' || strpos($item, '..') !== false || $item[0] === '/') {
                continue;
            }
            $roots[] = ($type === 'plugin' ? 'plugins/' : 'themes/') . explode('/', $item)[0];
        }
        if ($roots) {
            $this->refresh(array_unique($roots), 'wordpress_update');
        }
    }

    public function refresh_all(): void {
        // Discover existing customizations only during this scheduled/manual work.
        $manager = new Git_Tracker_Manager();
        foreach ($manager->get_active_trackers() as $tracker) {
            $this->archive->save($tracker);
        }
        $this->refresh(null, 'scheduled_or_manual');
    }

    public function cached(): array {
        $cached = get_option(self::OPTION, []);
        return is_array($cached) ? $cached : [];
    }

    private function refresh(?array $roots, string $reason): void {
        $cached = $roots === null ? [] : $this->cached();
        foreach ($this->archive->records($roots) as $record) {
            if ($roots !== null && !in_array($record['root'], $roots, true)) {
                continue;
            }
            $cached[$record['id']] = [
                'root' => $record['root'],
                'status' => $this->archive->status($record),
                'checked_at' => time(),
                'reason' => $reason,
            ];
        }
        update_option(self::OPTION, $cached, false);
    }
}
