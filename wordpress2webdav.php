<?php
/**
 * Plugin Name: WordPress2WebDAV
 * Description: Creates versioned WordPress file and database backups with AJAX progress, split ZIP archives and WebDAV upload.
 * Version: 1.0.0
 * Author: Christian Quecke / Gordge80 on GitHub
 * License: GPL-2.0-or-later
 * Text Domain: wordpress2webdav
 */

if (!defined('ABSPATH')) {
    exit;
}

final class WordPress2WebDAV
{
    private const OPTION_KEY = 'wp2webdav_settings';
    private const LOG_OPTION = 'wp2webdav_last_log';
    private const JOB_OPTION = 'wp2webdav_job';
    private const CRON_HOOK = 'wp2webdav_daily_backup';
    private const WORKER_HOOK = 'wp2webdav_worker_backup';
    private const AJAX_NONCE = 'wp2webdav_ajax';
    private const ADMIN_SLUG = 'wordpress2webdav';

    private const DEFAULT_REMOTE_DIR = 'wordpress-backups';
    private const KEEP_BACKUPS = 14;
    private const DEFAULT_SPLIT_MB = 500;
    private const MAX_SECONDS_PER_STEP = 18;
    private const MAX_LOG_LINES = 300;
    private const JOB_STALE_SECONDS = 12 * 3600;
    private const LOCK_TTL = 300;

    public function __construct()
    {
        add_action('admin_menu', [$this, 'admin_menu']);
        add_action('admin_init', [$this, 'register_settings']);
        add_action(self::CRON_HOOK, [$this, 'cron_start_backup']);
        add_action(self::WORKER_HOOK, [$this, 'cron_process_backup']);
        add_filter('cron_schedules', [$this, 'cron_schedules']);

        add_action('wp_ajax_wp2webdav_start_backup', [$this, 'ajax_start_backup']);
        add_action('wp_ajax_wp2webdav_process_backup', [$this, 'ajax_process_backup']);
        add_action('wp_ajax_wp2webdav_cancel_backup', [$this, 'ajax_cancel_backup']);
    }

    public static function activate(): void
    {
        $settings = wp_parse_args(get_option(self::OPTION_KEY, []), [
            'schedule_enabled' => 0,
            'backup_time' => '03:00',
        ]);

        if (!empty($settings['schedule_enabled']) && !wp_next_scheduled(self::CRON_HOOK)) {
            $hourMinute = (string)($settings['backup_time'] ?? '03:00');
            wp_schedule_event(self::next_daily_timestamp_static($hourMinute), 'daily', self::CRON_HOOK);
        }
    }

    public static function deactivate(): void
    {
        wp_clear_scheduled_hook(self::CRON_HOOK);
        wp_clear_scheduled_hook(self::WORKER_HOOK);
    }

    public function cron_schedules(array $schedules): array
    {
        $schedules['wp2webdav_every_two_minutes'] = [
            'interval' => 120,
            'display' => 'Every 2 minutes for WordPress2WebDAV Worker',
        ];

        return $schedules;
    }

    public function admin_menu(): void
    {
        add_management_page(
            'WordPress2WebDAV',
            'WordPress2WebDAV',
            'manage_options',
            self::ADMIN_SLUG,
            [$this, 'render_admin_page']
        );
    }

    public function register_settings(): void
    {
        register_setting('wp2webdav_settings_group', self::OPTION_KEY, [$this, 'sanitize_settings']);
    }

    public function sanitize_settings(array $input): array
    {
        $old = get_option(self::OPTION_KEY, []);

        $settings = [];
        $settings['base_url'] = esc_url_raw(trim((string)($input['base_url'] ?? '')));
        $settings['username'] = sanitize_text_field(trim((string)($input['username'] ?? '')));
        $settings['schedule_enabled'] = !empty($input['schedule_enabled']) ? 1 : 0;
        $settings['exclude_cache'] = !empty($input['exclude_cache']) ? 1 : 0;
        $settings['content_only'] = !empty($input['content_only']) ? 1 : 0;
        $settings['store_media'] = !empty($input['store_media']) ? 1 : 0;
        $settings['split_mb'] = max(50, min(2048, (int)($input['split_mb'] ?? self::DEFAULT_SPLIT_MB)));
        $settings['remote_dir'] = $this->sanitize_remote_dir((string)($input['remote_dir'] ?? self::DEFAULT_REMOTE_DIR));
        $settings['backup_time'] = preg_match('/^([01]?[0-9]|2[0-3]):[0-5][0-9]$/', (string)($input['backup_time'] ?? '03:00'))
            ? (string)$input['backup_time']
            : '03:00';

        if (!empty($input['password'])) {
            $settings['password'] = $this->encrypt_secret((string)$input['password']);
        } else {
            $settings['password'] = $old['password'] ?? '';
        }

        wp_clear_scheduled_hook(self::CRON_HOOK);
        if ($settings['schedule_enabled']) {
            wp_schedule_event($this->next_daily_timestamp($settings['backup_time']), 'daily', self::CRON_HOOK);
        }

        return $settings;
    }

    public function render_admin_page(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('Keine Berechtigung.');
        }

        if (isset($_POST['wp2webdav_test']) && check_admin_referer('wp2webdav_test')) {
            $result = $this->test_connection();
            $this->notice($result['success'], $result['message']);
        }

        $settings = wp_parse_args(get_option(self::OPTION_KEY, []), [
            'base_url' => '',
            'username' => '',
            'password' => '',
            'schedule_enabled' => 1,
            'backup_time' => '03:00',
            'remote_dir' => self::DEFAULT_REMOTE_DIR,
            'exclude_cache' => 1,
            'content_only' => 1,
            'store_media' => 1,
            'split_mb' => self::DEFAULT_SPLIT_MB,
        ]);

        $log = (string)get_option(self::LOG_OPTION, 'Noch kein Log vorhanden.');
        $nonce = wp_create_nonce(self::AJAX_NONCE);
        ?>
        <div class="wrap">
            <h1>WordPress2WebDAV</h1>
            <p>Erstellt versionierte WordPress-Datei- und Datenbank-Backups, teilt große Backups in ZIP-Archive auf und lädt sie per WebDAV hoch.</p>

            <?php if (!function_exists('curl_init')) : ?>
                <div class="notice notice-error"><p><strong>PHP cURL fehlt.</strong> Ohne cURL kann WebDAV nicht genutzt werden.</p></div>
            <?php endif; ?>

            <?php if (!class_exists('ZipArchive')) : ?>
                <div class="notice notice-error"><p><strong>PHP ZipArchive fehlt.</strong> Ohne ZipArchive können keine ZIP-Backups erstellt werden.</p></div>
            <?php endif; ?>

            <form method="post" action="options.php">
                <?php settings_fields('wp2webdav_settings_group'); ?>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="base_url">WebDAV Basis-URL</label></th>
                        <td>
                            <input id="base_url" name="<?php echo esc_attr(self::OPTION_KEY); ?>[base_url]" type="url" class="regular-text" value="<?php echo esc_attr((string)$settings['base_url']); ?>" placeholder="https://example.com/remote.php/dav/files/user">
                            <p class="description">Die Basis-URL deines WebDAV-Ziels. Der Backup-Ordner wird separat unten angegeben.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="username">Benutzername</label></th>
                        <td><input id="username" name="<?php echo esc_attr(self::OPTION_KEY); ?>[username]" type="text" class="regular-text" value="<?php echo esc_attr((string)$settings['username']); ?>"></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="password">Passwort</label></th>
                        <td>
                            <input id="password" name="<?php echo esc_attr(self::OPTION_KEY); ?>[password]" type="password" class="regular-text" value="" autocomplete="new-password">
                            <p class="description">Leer lassen, um das gespeicherte Passwort beizubehalten.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="remote_dir">Remote-Ordner</label></th>
                        <td>
                            <input id="remote_dir" name="<?php echo esc_attr(self::OPTION_KEY); ?>[remote_dir]" type="text" class="regular-text" value="<?php echo esc_attr((string)$settings['remote_dir']); ?>">
                            <p class="description">Standard: <code>wordpress-backups</code>, ohne führenden Slash.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="split_mb">Split-Größe</label></th>
                        <td>
                            <input id="split_mb" name="<?php echo esc_attr(self::OPTION_KEY); ?>[split_mb]" type="number" min="50" max="2048" value="<?php echo esc_attr((string)$settings['split_mb']); ?>"> MB pro ZIP-Teil
                            <p class="description">Empfehlung bei Shared Hosting: 250–500 MB.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="backup_time">Automatische Uhrzeit</label></th>
                        <td>
                            <input id="backup_time" name="<?php echo esc_attr(self::OPTION_KEY); ?>[backup_time]" type="time" value="<?php echo esc_attr((string)$settings['backup_time']); ?>">
                            <p class="description">Die Uhrzeit nutzt die in WordPress eingestellte Zeitzone.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Optionen</th>
                        <td>
                            <label><input name="<?php echo esc_attr(self::OPTION_KEY); ?>[schedule_enabled]" type="checkbox" value="1" <?php checked((int)$settings['schedule_enabled'], 1); ?>> Tägliches automatisches Backup aktivieren</label><br>
                            <label><input name="<?php echo esc_attr(self::OPTION_KEY); ?>[content_only]" type="checkbox" value="1" <?php checked((int)$settings['content_only'], 1); ?>> Nur <code>wp-content</code> sichern, WordPress-Core ausschließen</label><br>
                            <label><input name="<?php echo esc_attr(self::OPTION_KEY); ?>[store_media]" type="checkbox" value="1" <?php checked((int)$settings['store_media'], 1); ?>> Bereits komprimierte Dateien ohne erneute ZIP-Kompression speichern</label><br>
                            <label><input name="<?php echo esc_attr(self::OPTION_KEY); ?>[exclude_cache]" type="checkbox" value="1" <?php checked((int)$settings['exclude_cache'], 1); ?>> Cache- und Backup-Ordner ausschließen</label>
                        </td>
                    </tr>
                </table>
                <?php submit_button('Einstellungen speichern'); ?>
            </form>

            <hr>

            <form method="post" style="display:inline-block; margin-right:8px;">
                <?php wp_nonce_field('wp2webdav_test'); ?>
                <?php submit_button('Verbindung testen', 'secondary', 'wp2webdav_test', false); ?>
            </form>

            <button id="wp2webdav-start" class="button button-primary">Backup mit Fortschritt starten</button>
            <button id="wp2webdav-cancel" class="button">Backup abbrechen</button>

            <h2>Fortschritt</h2>
            <div style="max-width:700px;background:#ddd;height:24px;border-radius:4px;overflow:hidden;">
                <div id="wp2webdav-bar" style="height:24px;width:0%;background:#2271b1;"></div>
            </div>
            <p id="wp2webdav-status">Bereit.</p>
            <pre id="wp2webdav-live-log" style="background:#fff;border:1px solid #ccd0d4;padding:10px;max-width:100%;height:220px;overflow:auto;"></pre>

            <h2>Letztes gespeichertes Log</h2>
            <textarea readonly rows="16" style="width:100%;font-family:monospace;"><?php echo esc_textarea($log); ?></textarea>
        </div>

        <script>
        (function(){
            const ajaxurl = window.ajaxurl;
            const nonce = <?php echo wp_json_encode($nonce); ?>;
            const startBtn = document.getElementById('wp2webdav-start');
            const cancelBtn = document.getElementById('wp2webdav-cancel');
            const bar = document.getElementById('wp2webdav-bar');
            const status = document.getElementById('wp2webdav-status');
            const liveLog = document.getElementById('wp2webdav-live-log');
            let running = false;

            function setProgress(p, msg, log) {
                bar.style.width = Math.max(0, Math.min(100, p || 0)) + '%';
                status.textContent = msg || '';
                if (log) {
                    liveLog.textContent = log.join('\n');
                    liveLog.scrollTop = liveLog.scrollHeight;
                }
            }

            async function post(action) {
                const body = new URLSearchParams();
                body.append('action', action);
                body.append('nonce', nonce);
                const res = await fetch(ajaxurl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                    body
                });
                return await res.json();
            }

            async function loop() {
                if (!running) return;
                try {
                    const r = await post('wp2webdav_process_backup');
                    if (!r.success) {
                        setProgress(0, 'Fehler: ' + (r.data && r.data.message ? r.data.message : 'unbekannt'), r.data && r.data.log);
                        running = false;
                        return;
                    }
                    setProgress(r.data.progress, r.data.message, r.data.log);
                    if (r.data.done) {
                        running = false;
                        return;
                    }
                    setTimeout(loop, 700);
                } catch (e) {
                    setProgress(0, 'AJAX-Fehler: ' + e.message, null);
                    running = false;
                }
            }

            startBtn.addEventListener('click', async function(){
                setProgress(0, 'Starte...', []);
                const r = await post('wp2webdav_start_backup');
                if (!r.success) {
                    setProgress(0, 'Fehler: ' + r.data.message, r.data.log);
                    return;
                }
                running = true;
                setProgress(r.data.progress, r.data.message, r.data.log);
                loop();
            });

            cancelBtn.addEventListener('click', async function(){
                running = false;
                const r = await post('wp2webdav_cancel_backup');
                if (r.success) setProgress(r.data.progress, r.data.message, r.data.log);
            });
        })();
        </script>
        <?php
    }

    private function notice(bool $success, string $message): void
    {
        printf(
            '<div class="notice %s"><p>%s</p></div>',
            esc_attr($success ? 'notice-success' : 'notice-error'),
            esc_html($message)
        );
    }

    public function ajax_start_backup(): void
    {
        $this->ajax_guard();

        try {
            $job = $this->create_backup_job('Job angelegt.');
            update_option(self::JOB_OPTION, $job, false);
            wp_send_json_success($this->job_response($job, 'Backup gestartet.', 1));
        } catch (Throwable $e) {
            wp_send_json_error(['message' => $e->getMessage(), 'log' => []]);
        }
    }

    public function ajax_process_backup(): void
    {
        $this->ajax_guard();

        $job = get_option(self::JOB_OPTION, []);
        if (empty($job) || !is_array($job)) {
            wp_send_json_error(['message' => 'Kein aktiver Backup-Job gefunden.', 'log' => []]);
        }

        try {
            $settings = $this->settings();
            $this->validate_settings($settings);
            $this->requirements_or_fail();

            $start = time();
            while (time() - $start < self::MAX_SECONDS_PER_STEP && empty($job['done'])) {
                $job = $this->process_one_step($job, $settings);
            }

            $job['updated_at'] = time();
            $job['log'] = $this->trim_log($job['log'] ?? []);
            update_option(self::JOB_OPTION, $job, false);
            update_option(self::LOG_OPTION, implode("\n", $job['log'] ?? []), false);

            wp_send_json_success($this->job_response($job, $this->phase_message($job), $this->progress($job)));
        } catch (Throwable $e) {
            $job['log'][] = 'FEHLER: ' . $e->getMessage();
            $job['error'] = $e->getMessage();
            $job['updated_at'] = time();
            $job['log'] = $this->trim_log($job['log'] ?? []);
            update_option(self::JOB_OPTION, $job, false);
            update_option(self::LOG_OPTION, implode("\n", $job['log']), false);
            wp_send_json_error(['message' => $e->getMessage(), 'log' => $job['log'] ?? []]);
        }
    }

    public function ajax_cancel_backup(): void
    {
        $this->ajax_guard();

        $job = get_option(self::JOB_OPTION, []);
        if (is_array($job) && !empty($job['tmp_dir'])) {
            $this->delete_dir((string)$job['tmp_dir']);
        }
        delete_option(self::JOB_OPTION);

        wp_send_json_success([
            'message' => 'Backup abgebrochen.',
            'progress' => 0,
            'done' => true,
            'log' => ['Backup abgebrochen.'],
        ]);
    }

    private function process_one_step(array $job, array $settings): array
    {
        switch ($job['phase']) {
            case 'db':
                return $this->dump_database_step($job);

            case 'scan':
                $job['log'][] = 'Scanne WordPress-Dateien...';
                $job['files'] = $this->scan_files(
                    !empty($settings['exclude_cache']),
                    (string)$job['tmp_dir'],
                    !empty($settings['content_only'])
                );
                $job['log'][] = count($job['files']) . ' Dateien gefunden.';
                $job['phase'] = 'zip_open';
                return $job;

            case 'zip_open':
                $job = $this->open_new_zip($job);
                $job['phase'] = 'zip_add';
                return $job;

            case 'zip_add':
                return $this->zip_add_some_files($job, $settings);

            case 'upload':
                return $this->upload_one_zip($job, $settings);

            case 'cleanup':
                $job['log'][] = 'Remote-Aufbewahrung: behalte letzte ' . self::KEEP_BACKUPS . ' Backup-Sätze...';
                $deleted = $this->cleanup_remote_backups($settings, (string)$job['site_slug']);
                $job['log'][] = 'Gelöschte alte Dateien: ' . $deleted;
                $job['phase'] = 'done';
                return $job;

            case 'done':
                $job['done'] = true;
                $job['log'][] = 'Fertig: ' . current_time('mysql');
                if (!empty($job['tmp_dir'])) {
                    $this->delete_dir((string)$job['tmp_dir']);
                }
                return $job;
        }

        throw new RuntimeException('Unbekannte Phase: ' . ($job['phase'] ?? ''));
    }

    private function open_new_zip(array $job): array
    {
        $zip = $this->zip_filename($job);
        $archive = new ZipArchive();
        $zipStatus = $archive->open($zip, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        if ($zipStatus !== true) {
            throw new RuntimeException('ZIP konnte nicht geöffnet werden: ' . $zip . ', Status: ' . $zipStatus);
        }

        if ((int)$job['part'] === 1 && is_readable((string)$job['db_file'])) {
            $archive->addFile((string)$job['db_file'], 'database.sql');
        }

        $archive->close();

        $job['zip_path'] = $zip;
        $job['zip_size'] = filesize($zip) ?: 0;
        $job['log'][] = 'ZIP-Teil ' . $job['part'] . ' gestartet.';

        return $job;
    }

    private function zip_add_some_files(array $job, array $settings): array
    {
        $limitBytes = ((int)$settings['split_mb']) * 1024 * 1024;
        $maxFilesPerStep = 200;
        $added = 0;
        $root = realpath(!empty($settings['content_only']) ? WP_CONTENT_DIR : ABSPATH);

        if (!$root) {
            throw new RuntimeException('Backup-Pfad konnte nicht aufgelöst werden.');
        }

        $archive = new ZipArchive();
        $zipStatus = $archive->open((string)$job['zip_path'], ZipArchive::CREATE);

        if ($zipStatus !== true) {
            throw new RuntimeException('ZIP konnte nicht fortgesetzt werden. Datei: ' . basename((string)$job['zip_path']) . ', Status: ' . $zipStatus);
        }

        while ($job['file_index'] < count($job['files']) && $added < $maxFilesPerStep) {
            $path = $job['files'][$job['file_index']];
            $job['file_index']++;

            if (!is_readable($path) || !is_file($path)) {
                continue;
            }

            $relative = ltrim(str_replace($root, '', $path), DIRECTORY_SEPARATOR);
            $zipName = 'files/' . str_replace(DIRECTORY_SEPARATOR, '/', $relative);
            $archive->addFile($path, $zipName);

            if (!empty($settings['store_media']) && $this->is_precompressed_file($path)) {
                $archive->setCompressionName($zipName, ZipArchive::CM_STORE);
            }

            $job['zip_size'] += filesize($path) ?: 0;
            $added++;

            if ($job['zip_size'] >= $limitBytes) {
                break;
            }
        }

        $archive->close();

        if ($job['file_index'] >= count($job['files'])) {
            $job['created_zips'][] = $job['zip_path'];
            $job['log'][] = 'ZIP-Teil ' . $job['part'] . ' fertig: ' . basename((string)$job['zip_path']);
            $job['phase'] = 'upload';
        } elseif ($job['zip_size'] >= $limitBytes) {
            $job['created_zips'][] = $job['zip_path'];
            $job['log'][] = 'ZIP-Teil ' . $job['part'] . ' fertig: ' . basename((string)$job['zip_path']);
            $job['part']++;
            $job['phase'] = 'zip_open';
        }

        return $job;
    }

    private function upload_one_zip(array $job, array $settings): array
    {
        $remoteDir = $this->remote_dir($settings);
        $this->webdav_mkcol($settings, $remoteDir);

        $index = (int)$job['upload_index'];
        if ($index >= count($job['created_zips'])) {
            $job['phase'] = 'cleanup';
            return $job;
        }

        $zip = (string)$job['created_zips'][$index];
        $remote = $remoteDir . '/' . basename($zip);

        $job['log'][] = 'Upload ' . ($index + 1) . '/' . count($job['created_zips']) . ': ' . basename($zip);
        $this->webdav_upload($settings, $zip, $remote);
        @unlink($zip);

        $job['upload_index']++;
        if ($job['upload_index'] >= count($job['created_zips'])) {
            $job['phase'] = 'cleanup';
        }

        return $job;
    }

    private function zip_filename(array $job): string
    {
        return trailingslashit((string)$job['tmp_dir'])
            . $job['site_slug']
            . '-backup-'
            . $job['timestamp']
            . '-part'
            . str_pad((string)$job['part'], 3, '0', STR_PAD_LEFT)
            . '.zip';
    }

    private function scan_files(bool $excludeCache, string $tmpDir, bool $contentOnly = true): array
    {
        $root = realpath($contentOnly ? WP_CONTENT_DIR : ABSPATH);
        if (!$root) {
            throw new RuntimeException('Backup-Pfad konnte nicht aufgelöst werden.');
        }

        $excludeParts = [
            DIRECTORY_SEPARATOR . '.git' . DIRECTORY_SEPARATOR,
            DIRECTORY_SEPARATOR . 'node_modules' . DIRECTORY_SEPARATOR,
            $tmpDir,
        ];

        if ($excludeCache) {
            $excludeParts = array_merge($excludeParts, [
                DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR,
                DIRECTORY_SEPARATOR . 'wpvividbackups' . DIRECTORY_SEPARATOR,
                DIRECTORY_SEPARATOR . 'updraft' . DIRECTORY_SEPARATOR,
                DIRECTORY_SEPARATOR . 'backups' . DIRECTORY_SEPARATOR,
                DIRECTORY_SEPARATOR . 'ai1wm-backups' . DIRECTORY_SEPARATOR,
                DIRECTORY_SEPARATOR . 'wp2webdav-job-',
            ]);
        }

        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY
        );

        foreach ($iterator as $file) {
            if (!$file instanceof SplFileInfo || !$file->isFile() || !$file->isReadable()) {
                continue;
            }

            $path = $file->getRealPath();
            if (!$path) {
                continue;
            }

            $normalized = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);
            foreach ($excludeParts as $part) {
                if (strpos($normalized, $part) !== false) {
                    continue 2;
                }
            }

            $files[] = $path;
        }

        sort($files, SORT_STRING);
        return $files;
    }

    private function is_precompressed_file(string $path): bool
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        return in_array($ext, [
            'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'pdf', 'zip', 'gz', 'tgz', 'bz2', '7z', 'rar',
            'mp3', 'm4a', 'ogg', 'mp4', 'm4v', 'mov', 'webm', 'avi', 'woff', 'woff2', 'ttf', 'eot',
        ], true);
    }

    private function progress(array $job): int
    {
        $phase = $job['phase'] ?? '';

        if ($phase === 'db') {
            $total = max(1, count($job['db_tables'] ?? []));
            $done = min($total, (int)($job['db_table_index'] ?? 0));
            return 2 + (int)floor(($done / $total) * 6);
        }

        if ($phase === 'scan') {
            return 8;
        }

        if (in_array($phase, ['zip_open', 'zip_add'], true)) {
            $total = max(1, count($job['files'] ?? []));
            $done = min($total, (int)($job['file_index'] ?? 0));
            return 10 + (int)floor(($done / $total) * 55);
        }

        if ($phase === 'upload') {
            $total = max(1, count($job['created_zips'] ?? []));
            $done = min($total, (int)($job['upload_index'] ?? 0));
            return 70 + (int)floor(($done / $total) * 25);
        }

        if ($phase === 'cleanup') {
            return 96;
        }

        if ($phase === 'done' || !empty($job['done'])) {
            return 100;
        }

        return 0;
    }

    private function phase_message(array $job): string
    {
        return match ($job['phase'] ?? '') {
            'db' => 'Datenbank wird gesichert... Tabelle ' . ((int)($job['db_table_index'] ?? 0) + 1) . '/' . max(1, count($job['db_tables'] ?? [])) . ', Offset ' . (int)($job['db_offset'] ?? 0),
            'scan' => 'Dateien werden gescannt...',
            'zip_open', 'zip_add' => 'ZIP-Teile werden erstellt...',
            'upload' => 'ZIP-Teile werden hochgeladen...',
            'cleanup' => 'Alte Backups werden gelöscht...',
            'done' => 'Backup fertig.',
            default => 'Arbeite...',
        };
    }

    private function job_response(array $job, string $message, int $progress): array
    {
        return [
            'message' => $message,
            'progress' => $progress,
            'done' => !empty($job['done']) || ($job['phase'] ?? '') === 'done',
            'log' => $this->trim_log($job['log'] ?? []),
        ];
    }

    public function cron_start_backup(): void
    {
        $this->clear_stale_job_if_needed();

        if (get_option(self::JOB_OPTION, [])) {
            update_option(self::LOG_OPTION, 'Automatisches Backup übersprungen: Es läuft bereits ein Backup-Job.', false);
            return;
        }

        if (!$this->acquire_lock('start')) {
            update_option(self::LOG_OPTION, 'Automatisches Backup übersprungen: Start-Lock ist aktiv.', false);
            return;
        }

        try {
            $job = $this->create_backup_job('Automatischer Cron-Job angelegt.');
            update_option(self::JOB_OPTION, $job, false);
            update_option(self::LOG_OPTION, implode("\n", $job['log']), false);

            if (!wp_next_scheduled(self::WORKER_HOOK)) {
                wp_schedule_event(time() + 30, 'wp2webdav_every_two_minutes', self::WORKER_HOOK);
            }
        } catch (Throwable $e) {
            update_option(self::LOG_OPTION, 'FEHLER beim automatischen Backup-Start: ' . $e->getMessage(), false);
        } finally {
            $this->release_lock('start');
        }
    }

    public function cron_process_backup(): void
    {
        $this->clear_stale_job_if_needed();

        $job = get_option(self::JOB_OPTION, []);
        if (empty($job) || !is_array($job)) {
            wp_clear_scheduled_hook(self::WORKER_HOOK);
            return;
        }

        if (!$this->acquire_lock('worker')) {
            return;
        }

        try {
            $settings = $this->settings();
            $this->validate_settings($settings);
            $this->requirements_or_fail();

            $start = time();
            while (time() - $start < self::MAX_SECONDS_PER_STEP && empty($job['done'])) {
                $job = $this->process_one_step($job, $settings);
            }

            $job['updated_at'] = time();
            $job['log'] = $this->trim_log($job['log'] ?? []);
            update_option(self::JOB_OPTION, $job, false);
            update_option(self::LOG_OPTION, implode("\n", $job['log'] ?? []), false);

            if (!empty($job['done']) || ($job['phase'] ?? '') === 'done') {
                wp_clear_scheduled_hook(self::WORKER_HOOK);
                delete_option(self::JOB_OPTION);
            }
        } catch (Throwable $e) {
            $job['log'][] = 'FEHLER: ' . $e->getMessage();
            $job['updated_at'] = time();
            $job['log'] = $this->trim_log($job['log'] ?? []);
            update_option(self::JOB_OPTION, $job, false);
            update_option(self::LOG_OPTION, implode("\n", $job['log'] ?? []), false);
            wp_clear_scheduled_hook(self::WORKER_HOOK);
        } finally {
            $this->release_lock('worker');
        }
    }

    private function create_backup_job(string $message): array
    {
        $this->requirements_or_fail();
        $settings = $this->settings();
        $this->validate_settings($settings);

        $uploadDir = wp_upload_dir();
        if (!empty($uploadDir['error'])) {
            throw new RuntimeException($uploadDir['error']);
        }

        $tmpDir = trailingslashit($uploadDir['basedir']) . 'wp2webdav-job-' . wp_generate_password(8, false, false);
        if (!wp_mkdir_p($tmpDir)) {
            throw new RuntimeException('Temporärer Job-Ordner konnte nicht erstellt werden.');
        }

        $siteSlug = sanitize_title(parse_url(home_url(), PHP_URL_HOST) ?: 'wordpress');
        $timestamp = current_time('Y-m-d-His');

        return [
            'id' => $timestamp . '-' . wp_generate_password(5, false, false),
            'phase' => 'db',
            'tmp_dir' => $tmpDir,
            'site_slug' => $siteSlug,
            'timestamp' => $timestamp,
            'db_file' => $tmpDir . '/database.sql',
            'db_tables' => [],
            'db_table_index' => 0,
            'db_offset' => 0,
            'db_started' => false,
            'part' => 1,
            'files' => [],
            'file_index' => 0,
            'zip_path' => '',
            'zip_size' => 0,
            'created_zips' => [],
            'upload_index' => 0,
            'log' => ['Start: ' . current_time('mysql'), $message],
            'created_at' => time(),
            'updated_at' => time(),
            'error' => '',
            'done' => false,
        ];
    }

    private static function next_daily_timestamp_static(string $hhmm): int
    {
        [$hour, $minute] = array_map('intval', explode(':', $hhmm ?: '03:00'));
        $tz = wp_timezone();
        $now = new DateTimeImmutable('now', $tz);
        $next = $now->setTime($hour, $minute, 0);

        if ($next <= $now) {
            $next = $next->modify('+1 day');
        }

        return $next->getTimestamp();
    }

    private function next_daily_timestamp(string $hhmm): int
    {
        return self::next_daily_timestamp_static($hhmm);
    }

    private function ajax_guard(): void
    {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Keine Berechtigung.']);
        }

        check_ajax_referer(self::AJAX_NONCE, 'nonce');
    }

    public function test_connection(): array
    {
        try {
            $this->requirements_or_fail();
            $settings = $this->settings();
            $this->validate_settings($settings);

            $remoteDir = $this->remote_dir($settings);
            $this->webdav_mkcol($settings, $remoteDir);

            $tmp = wp_tempnam('wp2webdav-test');
            if (!$tmp) {
                throw new RuntimeException('Temporäre Testdatei konnte nicht erstellt werden.');
            }

            file_put_contents($tmp, 'test ' . gmdate('c'));
            $remote = $remoteDir . '/wp2webdav-test-' . time() . '.txt';
            $this->webdav_upload($settings, $tmp, $remote);
            $this->webdav_delete($settings, $remote);
            @unlink($tmp);

            return ['success' => true, 'message' => 'WebDAV-Verbindung und Schreibtest erfolgreich.'];
        } catch (Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    private function requirements_or_fail(): void
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('PHP cURL fehlt.');
        }

        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('PHP ZipArchive fehlt.');
        }
    }

    private function settings(): array
    {
        $settings = wp_parse_args(get_option(self::OPTION_KEY, []), [
            'base_url' => '',
            'username' => '',
            'password' => '',
            'schedule_enabled' => 1,
            'backup_time' => '03:00',
            'remote_dir' => self::DEFAULT_REMOTE_DIR,
            'exclude_cache' => 1,
            'content_only' => 1,
            'store_media' => 1,
            'split_mb' => self::DEFAULT_SPLIT_MB,
        ]);

        $settings['password_plain'] = $this->decrypt_secret((string)$settings['password']);
        $settings['base_url'] = rtrim((string)$settings['base_url'], '/');
        $settings['remote_dir'] = $this->sanitize_remote_dir((string)$settings['remote_dir']);

        return $settings;
    }

    private function validate_settings(array $settings): void
    {
        if (empty($settings['base_url']) || empty($settings['username']) || empty($settings['password_plain'])) {
            throw new RuntimeException('WebDAV URL, Benutzername und Passwort müssen gesetzt sein.');
        }

        if (!str_starts_with((string)$settings['base_url'], 'https://')) {
            throw new RuntimeException('Bitte HTTPS-URL verwenden.');
        }

        if (empty($settings['remote_dir'])) {
            throw new RuntimeException('Remote-Ordner fehlt.');
        }
    }

    private function remote_url(array $settings, string $path): string
    {
        return rtrim((string)$settings['base_url'], '/') . '/' . ltrim($path, '/');
    }

    private function remote_dir(array $settings): string
    {
        return $this->sanitize_remote_dir((string)($settings['remote_dir'] ?? self::DEFAULT_REMOTE_DIR));
    }

    private function sanitize_remote_dir(string $dir): string
    {
        $dir = trim($dir);
        $dir = trim($dir, '/');
        $dir = preg_replace('/[^A-Za-z0-9._\/-]/', '-', $dir) ?: self::DEFAULT_REMOTE_DIR;
        return trim($dir, '/');
    }

    private function is_safe_identifier(string $identifier): bool
    {
        return (bool)preg_match('/^[A-Za-z0-9_]+$/', $identifier);
    }

    private function quote_identifier(string $identifier): string
    {
        return '`' . str_replace('`', '``', $identifier) . '`';
    }

    private function trim_log(array $log): array
    {
        return array_slice(array_values(array_map('strval', $log)), -self::MAX_LOG_LINES);
    }

    private function acquire_lock(string $name): bool
    {
        $key = 'wp2webdav_lock_' . $name;
        if (get_transient($key)) {
            return false;
        }

        return set_transient($key, 1, self::LOCK_TTL);
    }

    private function release_lock(string $name): void
    {
        delete_transient('wp2webdav_lock_' . $name);
    }

    private function clear_stale_job_if_needed(): void
    {
        $job = get_option(self::JOB_OPTION, []);
        if (!is_array($job) || empty($job)) {
            return;
        }

        $updated = (int)($job['updated_at'] ?? $job['created_at'] ?? 0);
        if ($updated > 0 && time() - $updated > self::JOB_STALE_SECONDS) {
            if (!empty($job['tmp_dir'])) {
                $this->delete_dir((string)$job['tmp_dir']);
            }
            delete_option(self::JOB_OPTION);
            update_option(self::LOG_OPTION, 'Verwaister Backup-Job wurde nach mehr als 12 Stunden entfernt.', false);
            wp_clear_scheduled_hook(self::WORKER_HOOK);
        }
    }

    private function curl_request(array $settings, string $method, string $path, array $options = []): array
    {
        $ch = curl_init($this->remote_url($settings, $path));
        if (!$ch) {
            throw new RuntimeException('cURL konnte nicht initialisiert werden.');
        }

        $default = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_USERPWD => $settings['username'] . ':' . $settings['password_plain'],
            CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_TIMEOUT => 120,
        ];

        foreach ($options as $key => $value) {
            $default[$key] = $value;
        }

        curl_setopt_array($ch, $default);
        $response = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($errno) {
            throw new RuntimeException('cURL Fehler: ' . $error);
        }

        return ['status' => $status, 'body' => (string)$response];
    }

    private function webdav_mkcol(array $settings, string $dir): void
    {
        $result = $this->curl_request($settings, 'MKCOL', $dir, [CURLOPT_TIMEOUT => 60]);
        if (!in_array($result['status'], [200, 201, 204, 301, 302, 405], true)) {
            throw new RuntimeException('Remote-Ordner konnte nicht erstellt werden. HTTP ' . $result['status']);
        }
    }

    private function webdav_upload(array $settings, string $local, string $remote): void
    {
        $fh = fopen($local, 'rb');
        if (!$fh) {
            throw new RuntimeException('Lokale Datei konnte nicht gelesen werden.');
        }

        $result = $this->curl_request($settings, 'PUT', $remote, [
            CURLOPT_PUT => true,
            CURLOPT_INFILE => $fh,
            CURLOPT_INFILESIZE => filesize($local),
            CURLOPT_TIMEOUT => 3600,
        ]);

        fclose($fh);

        if (!in_array($result['status'], [200, 201, 204], true)) {
            throw new RuntimeException('WebDAV Upload fehlgeschlagen. HTTP ' . $result['status']);
        }
    }

    private function webdav_delete(array $settings, string $remote): void
    {
        $result = $this->curl_request($settings, 'DELETE', $remote, [CURLOPT_TIMEOUT => 60]);
        if (!in_array($result['status'], [200, 202, 204, 404], true)) {
            throw new RuntimeException('WebDAV DELETE fehlgeschlagen. HTTP ' . $result['status']);
        }
    }

    private function webdav_list(array $settings, string $dir): array
    {
        $xml = '<?xml version="1.0" encoding="utf-8" ?><d:propfind xmlns:d="DAV:"><d:prop><d:getlastmodified/><d:getcontentlength/><d:resourcetype/></d:prop></d:propfind>';
        $path = rtrim($dir, '/') . '/';

        $result = $this->curl_request($settings, 'PROPFIND', $path, [
            CURLOPT_HTTPHEADER => ['Depth: 1', 'Content-Type: application/xml'],
            CURLOPT_POSTFIELDS => $xml,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_FOLLOWLOCATION => true,
        ]);

        if ($result['status'] !== 207) {
            throw new RuntimeException('WebDAV Liste fehlgeschlagen. HTTP ' . $result['status']);
        }

        $files = [];
        if (preg_match_all('/<[^:>]*:?href>(.*?)<\/[^:>]*:?href>/i', $result['body'], $matches)) {
            foreach ($matches[1] as $href) {
                $name = basename(parse_url(html_entity_decode($href, ENT_QUOTES | ENT_XML1), PHP_URL_PATH) ?: '');
                if ($name !== '' && str_ends_with($name, '.zip')) {
                    $files[] = $name;
                }
            }
        }

        return array_values(array_unique($files));
    }

    private function cleanup_remote_backups(array $settings, string $siteSlug): int
    {
        $files = $this->webdav_list($settings, $this->remote_dir($settings));
        $prefix = $siteSlug . '-backup-';
        $sets = [];

        foreach ($files as $file) {
            if (preg_match('/^' . preg_quote($prefix, '/') . '(\d{4}-\d{2}-\d{2}-\d{6})-part\d+\.zip$/', $file, $matches)) {
                $sets[$matches[1]][] = $file;
            }
        }

        krsort($sets, SORT_NATURAL);
        $keep = array_slice(array_keys($sets), 0, self::KEEP_BACKUPS);
        $deleted = 0;

        foreach ($sets as $timestamp => $setFiles) {
            if (in_array($timestamp, $keep, true)) {
                continue;
            }

            foreach ($setFiles as $file) {
                $this->webdav_delete($settings, $this->remote_dir($settings) . '/' . $file);
                $deleted++;
            }
        }

        return $deleted;
    }

    private function dump_database_step(array $job): array
    {
        global $wpdb;

        $limit = 200;

        if (empty($job['db_started'])) {
            $tables = $wpdb->get_col('SHOW TABLES');
            if (!$tables) {
                throw new RuntimeException('Keine Datenbanktabellen gefunden.');
            }

            $job['db_tables'] = array_values(array_map('strval', $tables));
            $job['db_table_index'] = 0;
            $job['db_offset'] = 0;
            $job['db_started'] = true;

            $handle = fopen((string)$job['db_file'], 'w');
            if (!$handle) {
                throw new RuntimeException('Datenbank-Dump konnte nicht geschrieben werden.');
            }

            fwrite($handle, "-- WordPress database backup\n");
            fwrite($handle, '-- Created: ' . gmdate('c') . " UTC\n");
            fwrite($handle, "SET FOREIGN_KEY_CHECKS=0;\n\n");
            fclose($handle);

            $job['log'][] = 'Datenbank-Dump gestartet: ' . count($job['db_tables']) . ' Tabellen.';
            return $job;
        }

        $tables = $job['db_tables'] ?? [];
        $tableIndex = (int)($job['db_table_index'] ?? 0);

        if ($tableIndex >= count($tables)) {
            $handle = fopen((string)$job['db_file'], 'a');
            fwrite($handle, "SET FOREIGN_KEY_CHECKS=1;\n");
            fclose($handle);

            $job['log'][] = 'Datenbank-Dump fertig: ' . size_format(filesize((string)$job['db_file']));
            $job['phase'] = 'scan';
            return $job;
        }

        $table = (string)$tables[$tableIndex];
        if (!$this->is_safe_identifier($table)) {
            $job['log'][] = 'Überspringe Tabelle mit ungültigem Namen: ' . $table;
            $job['db_table_index'] = $tableIndex + 1;
            $job['db_offset'] = 0;
            return $job;
        }

        $quotedTable = $this->quote_identifier($table);
        $offset = (int)($job['db_offset'] ?? 0);

        $handle = fopen((string)$job['db_file'], 'a');
        if (!$handle) {
            throw new RuntimeException('Datenbank-Dump konnte nicht fortgesetzt werden.');
        }

        if ($offset === 0) {
            $job['log'][] = 'DB Tabelle: ' . $table;
            fwrite($handle, "DROP TABLE IF EXISTS {$quotedTable};\n");

            $row = $wpdb->get_row('SHOW CREATE TABLE ' . $quotedTable, ARRAY_N);
            if (!$row || empty($row[1])) {
                fclose($handle);
                throw new RuntimeException('CREATE TABLE konnte nicht gelesen werden für ' . $table);
            }

            fwrite($handle, $row[1] . ";\n\n");
        }

        $rows = $wpdb->get_results('SELECT * FROM ' . $quotedTable . ' LIMIT ' . intval($offset) . ', ' . intval($limit), ARRAY_A);

        foreach ($rows as $data) {
            $columns = array_map(static fn($column) => '`' . str_replace('`', '``', $column) . '`', array_keys($data));
            $values = array_map(static fn($value) => $value === null ? 'NULL' : "'" . esc_sql((string)$value) . "'", array_values($data));
            fwrite($handle, 'INSERT INTO ' . $quotedTable . ' (' . implode(',', $columns) . ') VALUES (' . implode(',', $values) . ");\n");
        }

        fclose($handle);

        $count = count($rows);
        if ($count < $limit) {
            $job['db_table_index'] = $tableIndex + 1;
            $job['db_offset'] = 0;
        } else {
            $job['db_offset'] = $offset + $limit;
        }

        return $job;
    }

    private function delete_dir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($items as $item) {
            if (!$item instanceof SplFileInfo) {
                continue;
            }

            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }

        @rmdir($dir);
    }

    private function encrypt_secret(string $plain): string
    {
        if ($plain === '') {
            return '';
        }

        if (function_exists('openssl_encrypt')) {
            $key = hash('sha256', wp_salt('auth'), true);
            $iv = random_bytes(16);
            $cipher = openssl_encrypt($plain, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
            if ($cipher !== false) {
                return 'enc:' . base64_encode($iv . $cipher);
            }
        }

        return 'plain:' . base64_encode($plain);
    }

    private function decrypt_secret(string $stored): string
    {
        if ($stored === '') {
            return '';
        }

        if (str_starts_with($stored, 'enc:') && function_exists('openssl_decrypt')) {
            $raw = base64_decode(substr($stored, 4), true);
            if ($raw !== false && strlen($raw) > 16) {
                $iv = substr($raw, 0, 16);
                $cipher = substr($raw, 16);
                $key = hash('sha256', wp_salt('auth'), true);
                $plain = openssl_decrypt($cipher, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
                return $plain === false ? '' : $plain;
            }
        }

        if (str_starts_with($stored, 'plain:')) {
            return (string)base64_decode(substr($stored, 6));
        }

        return '';
    }
}

register_activation_hook(__FILE__, ['WordPress2WebDAV', 'activate']);
register_deactivation_hook(__FILE__, ['WordPress2WebDAV', 'deactivate']);
new WordPress2WebDAV();
